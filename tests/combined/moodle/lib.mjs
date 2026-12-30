// What the Moodle runners share: a browser that cannot leave the machine, a server for the
// plugin archives, the blueprint of a disposable site, and the calls to probe.php in it.
//
// Nothing here stands in for the database or the library: the site is the real Playground
// build, in a real browser, and every statement goes through Moodle's own connection.

import { createReadStream, existsSync, readFileSync, statSync } from "node:fs";
import { createServer } from "node:http";
import { createRequire } from "node:module";
import { basename, delimiter, join } from "node:path";
import { fileURLToPath, pathToFileURL } from "node:url";

export const here = (file) => fileURLToPath(new URL(file, import.meta.url));
export const sleep = (ms) => new Promise((done) => setTimeout(done, ms));

const LOOPBACK = /^(https?|wss?):\/\/(127\.0\.0\.1|localhost|\[::1\])(:\d+)?(\/|$)/;
const CONTENT = ["main", "[role='main']", "#page-content", "input[name='username']", "#username"];
// What Moodle prints when a page fails, with debugging on.
export const FAILURE = /Exception - |Coding error detected|Error reading from database|Error writing to database|Fatal error|Parse error|Call to undefined|Uncaught |Debug info:|dmlreadexception|dmlwriteexception|ddlexecuteerror/;
export const NOTICE = /^(?:Warning|Notice|Deprecated): .*$/gm;

export function parseArgs(argv, defaults = {}) {
  const options = { ...defaults };
  for (let i = 0; i < argv.length; i++) {
    if (!argv[i].startsWith("--")) throw new Error(`unexpected argument ${argv[i]}`);
    options[argv[i].slice(2)] = argv[i + 1] && !argv[i + 1].startsWith("--") ? argv[++i] : true;
  }
  return options;
}

// Playwright comes from the Playground checkout, which has it installed and pinned; where
// the checkout was copied without it, from beside these files, the current directory or
// NODE_PATH. Either package will do: "playwright" or "@playwright/test".
export async function playwright(playground) {
  const places = [playground, here("."), process.cwd(), ...(process.env.NODE_PATH || "").split(delimiter).filter(Boolean)];
  for (const place of places) {
    for (const name of ["playwright", "@playwright/test"]) {
      try {
        const found = createRequire(join(place, "x.js")).resolve(name);
        const loaded = await import(pathToFileURL(found).href);
        return loaded.chromium ? loaded : loaded.default;
      } catch {
        // not there
      }
    }
  }
  throw new Error(`the playwright package was not found in: ${places.join(", ")}`);
}

// A browser that reaches no machine but its own, so that nothing leaves it: pages, workers
// and the Service Worker alike. Chromium resolves no other name. Firefox and WebKit send
// every other host to a proxy that is not there. What was asked for outside is recorded.
//
// "profile" is a directory: the browser then keeps in it what its sites store, as the one
// of a person does. Its first context starts it, and closing that context closes the whole
// browser; another launch on the same directory opens it again.
export async function launch(playground, { headless = true, allowHosts = [], browser: name = "chromium", profile = null } = {}) {
  process.env.PW_EXPERIMENTAL_SERVICE_WORKER_NETWORK_EVENTS = "1";
  const type = (await playwright(playground))[name];
  if (!type) throw new Error(`unknown browser ${name}`);
  const rules = ["MAP * ~NOTFOUND", "EXCLUDE 127.0.0.1", "EXCLUDE localhost", ...allowHosts.map((h) => `EXCLUDE ${h}`)].join(", ");
  const firefoxUserPrefs = {
    "network.proxy.type": 1, "network.proxy.http": "127.0.0.1", "network.proxy.http_port": 9,
    "network.proxy.ssl": "127.0.0.1", "network.proxy.ssl_port": 9,
    "network.proxy.no_proxies_on": "127.0.0.1, localhost", "network.proxy.allow_hijacking_localhost": false,
  };
  const proxy = { server: "http://127.0.0.1:9", bypass: "127.0.0.1,localhost" };
  const settings = { headless, ...(name === "chromium" ? { args: [`--host-resolver-rules=${rules}`] } : {}), ...(name === "firefox" ? { firefoxUserPrefs } : {}), ...(name === "webkit" ? { proxy } : {}) };
  if (profile) {
    const browser = { newContext: (context) => type.launchPersistentContext(profile, { ...settings, ...context }), browserType: () => type };
    return { browser, version: null, rules, name };
  }
  const browser = await type.launch(settings);
  return { browser, version: browser.version(), rules, name };
}

// WebKit only, in the PHP worker: Playwright cannot answer a worker's request there (it sees
// it, and lets it go). So the worker's own fetch is replaced before the runtime asks for
// the ICU file: that one request goes to the same file on the arm's server, with the
// integrity check that the host asked for. Any other request is left as it is.
const ICU_FROM_THE_ARM = ([local, version]) => {
  const real = self.fetch.bind(self);
  self.fetch = (input, init) => {
    const url = String(input?.url ?? input);
    const icu = /\/@php-wasm\/web@[^/]+\/shared\/icu\.dat$/.test(url) && url.includes(`@php-wasm/web@${version}/`);
    return icu ? real(local, { integrity: init?.integrity, cache: "no-store" }) : real(input, init);
  };
};

// One context is one storage scope: a fresh site.
//
// The runtime takes one file from a CDN, the ICU data of @php-wasm/web. It is answered
// here with the same file of the same version from the checkout's node_modules: a
// stand-in for the CDN, labelled as such in the results ("answeredLocally"). Every other
// request that would leave the machine fails, and is recorded ("blocked").
export async function newSite(browser, base, playground) {
  const context = await browser.newContext({ baseURL: base, viewport: { width: 1366, height: 900 } });
  // "navigations": the last pages that Moodle's frame asked for and got, with their moment,
  // to say what happened when one that a stage waited for did not come.
  const log = { blocked: new Set(), answeredLocally: new Set(), console: [], pageErrors: [], navigations: [] };
  const icu = join(playground, "node_modules/@php-wasm/web/shared/icu.dat");
  const version = JSON.parse(readFileSync(join(playground, "node_modules/@php-wasm/web/package.json"), "utf8")).version;
  await context.route(/^https:\/\/(unpkg\.com|cdn\.jsdelivr\.net)\/(npm\/)?@php-wasm\/web@[^/]+\/shared\/icu\.dat$/, (route) => {
    const url = route.request().url();
    if (!url.includes(`@php-wasm/web@${version}/`) || !existsSync(icu)) return route.abort();
    log.answeredLocally.add(`${url} <- node_modules/@php-wasm/web/shared/icu.dat (${version})`);
    return route.fulfill({ status: 200, path: icu, contentType: "application/octet-stream", headers: { "Access-Control-Allow-Origin": "*" } });
  });
  const webkit = browser.browserType().name() === "webkit";
  const local = `${base.replace(/\/$/, "")}/node_modules/@php-wasm/web/shared/icu.dat`;
  context.on("request", (request) => {
    const url = request.url();
    // In WebKit the ICU file of the CDN is never answered by the route above: a request
    // for it there is one that the proxy refused.
    if (!LOOPBACK.test(url) && /^(https?|wss?):/.test(url) && (webkit || !/\/shared\/icu\.dat$/.test(url))) log.blocked.add(url.split("?")[0]);
    if (webkit && url === local) log.answeredLocally.add(`https://unpkg.com/@php-wasm/web@${version}/shared/icu.dat <- node_modules/@php-wasm/web/shared/icu.dat (${version}) on the arm's server, by a fetch replaced in the PHP worker`);
  });
  const page = await context.newPage();
  if (webkit) page.on("worker", (worker) => worker.evaluate(ICU_FROM_THE_ARM, [local, version]).catch(() => {}));
  page.on("console", (message) => {
    if (message.type() === "error") log.console.push(message.text().slice(0, 500));
  });
  const site = (url) => /\/playground\/[^/]+\/[^/]+\//.test(url) && url.replace(/^.*?\/playground\/[^/]+\/[^/]+/, "").replace(/sesskey=[A-Za-z0-9]+/, "sesskey=…").slice(0, 200);
  const note = (...what) => {
    log.navigations.push(`${new Date().toISOString().slice(11, 23)} ${what.join(" ")}`);
    if (log.navigations.length > 40) log.navigations.shift();
  };
  page.on("request", (request) => request.isNavigationRequest() && site(request.url()) && note("asked", request.method(), site(request.url())));
  page.on("requestfailed", (request) => request.isNavigationRequest() && site(request.url()) && note("failed", request.method(), site(request.url()), request.failure()?.errorText));
  page.on("response", (response) => response.request().isNavigationRequest() && site(response.url()) && note("answered", response.status(), site(response.url())));
  page.on("framenavigated", (frame) => site(frame.url()) && note("shown", site(frame.url())));
  page.on("pageerror", (error) => log.pageErrors.push(String(error.message).slice(0, 500)));
  return { context, page, log };
}

// Serves the plugin archives on the machine itself, to the browser of another origin.
// "alias" lets one address give another file later: an upgrade is that.
// "files" gives a name to a file that is somewhere else (the probe, a helper of Moodle's).
export async function serveArtifacts(dir) {
  const alias = new Map();
  const files = new Map([["b8probe.php", here("./probe.php")]]);
  const served = [];
  const server = createServer((request, response) => {
    const name = basename(decodeURIComponent(new URL(request.url, "http://x").pathname));
    const file = files.get(name) || join(dir, alias.get(name) || name);
    response.setHeader("Access-Control-Allow-Origin", "*");
    if (!existsSync(file) || !statSync(file).isFile()) {
      response.writeHead(404).end("not found");
      return;
    }
    served.push(name);
    response.writeHead(200, { "Content-Type": "application/zip", "Content-Length": statSync(file).size, "Cache-Control": "no-store" });
    createReadStream(file).pipe(response);
  });
  await new Promise((done) => server.listen(0, "127.0.0.1", done));
  return { url: (name) => `http://127.0.0.1:${server.address().port}/${name}`, alias, files, served, close: () => (server.closeAllConnections(), server.close()) };
}

export const USERS = [
  ["avila", "Ñandú", "Ávila"],
  ["nunez", "María", "Núñez"],
  ["garcia", "Ana", "García"],
];

// A site with three students in a course, the probe, and the plugins in the order given.
// "plugins" are {type, name, url}; a type that installMoodlePlugin does not know is
// unpacked in place ("dir", relative to the web root) and registered through the probe.
// The probe comes from the archive server ("probeUrl"), which keeps the address short.
export function blueprint({ webRoot, probeUrl, plugins = [], steps = [], siteName = "Bridge smoke" }) {
  return {
    landingPage: "/my/",
    // Developer debugging, on the page: a failed statement shows with its SQL.
    runtime: { debug: 32767, debugdisplay: 1 },
    steps: [
      { step: "installMoodle", options: { siteName } },
      { step: "login", username: "admin" },
      {
        step: "createUsers",
        users: USERS.map(([username, firstname, lastname]) => ({ username, firstname, lastname, password: "Student1234!", email: `${username}@example.com` })),
      },
      { step: "createCourse", fullname: "Álgebra y más", shortname: "SMOKE" },
      { step: "enrolUsers", enrolments: USERS.map(([username]) => ({ username, course: "SMOKE", role: "student" })) },
      // No real mail: Moodle writes the messages nowhere.
      { step: "setConfig", name: "noemailever", value: "1" },
      { step: "writeFile", path: `${webRoot}/b8probe.php`, data: { url: probeUrl } },
      ...plugins.map((plugin) =>
        plugin.dir
          ? { step: "unzip", data: { url: plugin.url }, destination: `${webRoot}/${plugin.dir}` }
          : { step: "installMoodlePlugin", url: plugin.url, pluginType: plugin.type, pluginName: plugin.name },
      ),
      ...steps,
    ],
  };
}

export const encode = (payload) => Buffer.from(JSON.stringify(payload)).toString("base64url");

const moodleFrame = (page) =>
  page.frames().find((frame) => frame.parentFrame()?.url().includes("/remote.html")) ||
  page.frames().find((frame) => frame.name() === "remote-frame" && frame.parentFrame()?.name() === "site-frame") ||
  null;
export { moodleFrame };

class Stop extends Error {}

async function until(check, timeout, what) {
  const end = Date.now() + timeout;
  for (;;) {
    try {
      const value = await check();
      if (value) return value;
    } catch (error) {
      if (error instanceof Stop) throw new Error(error.message);
      // The frame is navigating.
    }
    if (Date.now() > end) throw new Error(`timeout after ${Math.round(timeout / 1000)} s waiting for ${what}`);
    await sleep(500);
  }
}

// The shell says the runtime is up, and Moodle has rendered inside it.
export async function ready(page, timeout = 240_000) {
  // The host asks for these diagnostics when its bootstrap has failed: no need to wait more.
  const failed = async () => {
    const log = await shellLog(page);
    if (!/Requesting PHP runtime diagnostics \(bootstrap-error\)/.test(log)) return;
    throw new Stop(`the host's bootstrap failed: ${(/\] (Error: [\s\S]*?)(?=\n\[\d{4}-|$)/.exec(log)?.[1] || log.slice(-1500)).slice(0, 6000)}`);
  };
  await until(async () => (await failed()) || ((await page.locator("#runtime-id-value").textContent()) !== "-" && (await page.locator("#address-input").isEnabled())), timeout, "the Playground shell");
  await until(
    async () => {
      await failed();
      const frame = moodleFrame(page);
      if (!frame) return false;
      for (const selector of CONTENT) if (await frame.locator(selector).first().isVisible()) return true;
      return false;
    },
    timeout,
    "Moodle to render",
  );
}

export async function open(page, query, timeout) {
  await page.goto(`/?${query}`, { waitUntil: "domcontentloaded" });
  await ready(page, timeout);
}

export const shellLog = async (page) => (await page.locator("#log-panel").textContent().catch(() => "")) || "";

// Chromium: lets a runner read the PHP runtime's table of open files. The browser gets the
// worker with one line added; no file of the arm changes. Call it before the site is opened.
export async function watchOpenFiles(context, page, playground) {
  const body = readFileSync(join(playground, "dist/php-worker.bundle.js"), "utf8");
  if (!body.includes("nextfd() {")) throw new Error("the worker has no nextfd() to add the line to");
  const changed = body.replaceAll("nextfd() {", "nextfd() {\n globalThis.__openFiles = () => FS.streams.filter(Boolean).map((s) => s.path || (s.node && s.node.name) || '?');");
  await context.route(/\/dist\/php-worker\.bundle\.js/, (route) => route.fulfill({ status: 200, contentType: "text/javascript", body: changed }));
  return async () => {
    for (const worker of page.workers()) {
      const list = await worker.evaluate(() => globalThis.__openFiles?.() ?? null).catch(() => null);
      if (list) return list;
    }
    return null;
  };
}

// The lines of the shell's log about the PHP runtime itself: crashes, restarts, recoveries.
export const hostSaid = (log) => log.split(/\n(?=\[\d{4}-)/).filter((line) => /\[runtime\]|\[cron\]|crash|recover|restart|fatal|out of memory|unreachable|stalled/i.test(line) && !/blueprint-perf/.test(line)).map((line) => line.slice(0, 600));

// On a site built from an instrumented copy of the library (tests/workload/instrument.php
// of the bridge): the tracer's names of the requests that were the probe's own.
export const traceRequests = new Set();

// Reads what an instrumented copy has written since the last call, and names what comes
// next (the tracer puts that name into each line). The file is in PHP's memory, which a
// reload of the page empties: call it before a reload, and after.
export function traceReader(page) {
  const state = { seen: 0, first: null, lines: [] };
  return {
    lines: state.lines,
    async read(step) {
      const ask = async (offset, length) => {
        const answer = await probe(page, { do: "trace", args: { offset, length, ...(step === undefined ? {} : { step }) } });
        if (!answer.ok) throw new Error(`the trace could not be read: ${JSON.stringify(answer.error || answer.raw).slice(0, 300)}`);
        return answer.trace;
      };
      const head = await ask(0, 400);
      if (!head) return null;
      // Another beginning: the file is a new one (the page was loaded again).
      const first = Buffer.from(head.chunk, "base64").toString("utf8").split("\n")[0];
      if (state.first !== null && first !== state.first) state.seen = 0;
      state.first = first;
      let text = "";
      for (let size = head.size; state.seen < size; ) {
        const piece = Buffer.from((await ask(state.seen, Math.min(4_000_000, size - state.seen))).chunk, "base64");
        if (!piece.length) break;
        text += piece.toString("latin1");
        state.seen += piece.length;
      }
      // Whole lines only: the bytes are joined before they are read as UTF-8.
      for (const line of Buffer.from(text, "latin1").toString("utf8").split("\n")) if (line) state.lines.push(line);
      return head.file;
    },
  };
}

// Posts to probe.php from remote.html, which the Service Worker controls, so that the
// request reaches the PHP worker like any other of the site.
export async function probe(page, body = {}, timeout = 300_000) {
  const frame = await until(() => page.frame({ url: /remote\.html/u }), 30_000, "remote.html");
  const text = await Promise.race([
    frame.evaluate(async (payload) => {
      const site = document.querySelector("#remote-frame").src;
      const base = new URL(site).pathname.match(/^.*\/playground\/[^/]+\/[^/]+/)[0];
      const response = await fetch(`${base}/b8probe.php`, { method: "POST", cache: "no-store", headers: { "Content-Type": "application/json" }, body: JSON.stringify(payload) });
      return `${response.status} ${response.url}\n${await response.text()}`;
    }, body),
    sleep(timeout).then(() => {
      throw new Error(`timeout after ${timeout / 1000} s in the probe (${body.do || "sql"})`);
    }),
  ]);
  // The answer starts at the probe's marker; what Moodle printed before it is kept apart.
  const at = text.lastIndexOf("@@B8@@");
  if (at < 0) return { ok: false, raw: `no answer from the probe: HTTP ${text.slice(0, 4000)}` };
  try {
    const answer = JSON.parse(text.slice(at + 6));
    const before = text.slice(text.indexOf("\n") + 1, at).trim();
    if (before) answer.printedBefore = before.slice(0, 2000);
    if (answer.traceRequest) traceRequests.add(answer.traceRequest);
    return answer;
  } catch {
    return { ok: false, raw: text.slice(0, 4000) };
  }
}

// Opens a path of the site in Moodle's own frame and says what the page shows.
export async function visit(page, path, timeout = 180_000) {
  // A navigation that the shell or the page started itself (a redirect after the boot or
  // after a form) aborts this one: wait for it and ask again.
  for (let attempt = 1; ; attempt++) {
    const frame = await until(() => moodleFrame(page), 30_000, "Moodle's frame");
    const base = frame.url().match(/^.*\/playground\/[^/]+\/[^/]+/)[0];
    try {
      await frame.waitForLoadState("load", { timeout: 30_000 }).catch(() => {});
      await frame.goto(base + path, { waitUntil: "load", timeout });
      return look(page);
    } catch (error) {
      if (attempt >= 4 || !/ERR_ABORTED|NS_BINDING_ABORTED|NS_ERROR_ABORT|Load request cancelled|interrupted by another navigation|frame was detached/i.test(String(error.message))) throw error;
      await sleep(1500);
    }
  }
}

// What the page in Moodle's frame shows: where it is, and the errors that Moodle or PHP print.
export async function look(page) {
  const frame = moodleFrame(page);
  await frame.waitForLoadState("load").catch(() => {});
  const text = await frame.locator("body").innerText({ timeout: 30_000 }).catch(() => "");
  const failed = FAILURE.exec(text);
  return {
    path: frame.url().replace(/^.*\/playground\/[^/]+\/[^/]+/, ""),
    title: await frame.title().catch(() => ""),
    text,
    failure: failed ? text.slice(Math.max(0, failed.index - 200), failed.index + 2500) : null,
    notices: [...new Set(text.match(NOTICE) || [])].slice(0, 20),
  };
}

// Asks the shell to store the pending writes, and waits until it has.
export async function storeNow(page, timeout = 120_000) {
  const stored = async () => (await shellLog(page)).split("Persistence journal flushed").length;
  const before = await stored();
  await page.locator("#site-frame").evaluate((frame) => frame.contentWindow.postMessage({ kind: "flush-persistence" }, location.origin));
  await until(async () => (await stored()) > before, timeout, "the persistence journal to be stored");
}

export async function reload(page, timeout) {
  await page.reload({ waitUntil: "domcontentloaded" });
  await ready(page, timeout);
}

// PHP's own error log of the site: Moodle writes there every exception that ends a request,
// with the statement of a database error. In the browser it is in memory, and a reload of
// the page empties it: read it before a reload, and at the end.
export async function phpLog(page) {
  const answer = await probe(page, { do: "code", args: { code: "$file = (string) ini_get('error_log'); return is_file($file) ? substr((string) file_get_contents($file), -400000) : null;" } }).catch(() => ({}));
  if (!answer.ok || typeof answer.result !== "string") return [];
  return [...new Set(answer.result.split("\n").map((line) => line.replace(/^\[[^\]]+\] /, "").slice(0, 1500)).filter((line) => /exception|error|fatal|data too long|truncated|out of range/i.test(line)))].slice(-60);
}

export const elapsed = (from) => Math.round((Date.now() - from) / 100) / 10;

// Where two answers differ, as "path: before => after".
export function differences(before, after, path = "") {
  if (JSON.stringify(before) === JSON.stringify(after)) return [];
  if (before && after && typeof before === "object" && typeof after === "object") {
    return [...new Set([...Object.keys(before), ...Object.keys(after)])].flatMap((key) => differences(before[key], after[key], `${path}/${key}`));
  }
  return [`${path}: ${JSON.stringify(before)} => ${JSON.stringify(after)}`];
}
