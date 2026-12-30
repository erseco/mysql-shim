// Shared pieces of the Omeka S Playground checks: one fresh browser site per
// call, requests made from inside the frame that the Service Worker controls,
// the observer module, and the network guard.
//
// Every script takes the same arguments:
//   --arm <built playground directory>   its node_modules provide Playwright
//   --base <http://127.0.0.1:PORT>       the arm, already served
//   --name <arm name>                    written into the results
//   --manifest <modules.json>            the inventory
//   --artifacts <directory of ZIPs>      private downloads
//   --out <directory>                    results (JSON, JSONL)
import { createHash } from "node:crypto";
import { appendFileSync, copyFileSync, existsSync, linkSync, mkdirSync, readFileSync, readdirSync, rmSync, statSync, writeFileSync } from "node:fs";
import { execFileSync } from "node:child_process";
import { createServer } from "node:http";
import { createRequire } from "node:module";
import { dirname, join, relative, resolve } from "node:path";
import { fileURLToPath } from "node:url";

const here = dirname(fileURLToPath(import.meta.url));
export const INPUTS = "dist/local-inputs";

export function options(defaults = {}) {
  const given = { ...defaults };
  const argv = process.argv.slice(2);
  for (let i = 0; i < argv.length; i += 1) {
    if (argv[i].startsWith("--")) {
      const next = argv[i + 1];
      given[argv[i].slice(2)] = next === undefined || next.startsWith("--") ? true : argv[(i += 1)];
    }
  }
  for (const key of ["arm", "base"]) {
    if (!given[key]) throw new Error(`--${key} is required`);
  }
  given.arm = resolve(given.arm);
  // --native <omeka directory>: the sites are native ones on a real database
  // server (native/setup.sh), not Playground sites of the arm.
  if (given.native) nativeDirectory = resolve(given.native);
  // --trace-file <file>: the arm's library is an instrumented copy that writes
  // every statement to /tmp/trace.jsonl inside PHP (tests/workload/instrument.php
  // of the bridge); append it here before PHP's memory is thrown away.
  if (given["trace-file"]) traceFile = resolve(given["trace-file"]);
  given.name ??= "arm";
  given.browser ??= "chromium";
  if (given.out) mkdirSync(given.out, { recursive: true });
  return given;
}

let nativeDirectory = null;
// For a script with options of its own.
export const useNative = (directory) => (nativeDirectory = resolve(directory));
let traceFile = null;
// PHP's /tmp lasts as long as the worker: take the file before a reload or the end.
async function takeTrace(site) {
  if (!traceFile) return;
  const taken = await site.probe({ do: "take", file: "/tmp/trace.jsonl" });
  if (taken.text) appendFileSync(traceFile, taken.text);
}

export const sha256 = (bytes) => createHash("sha256").update(bytes).digest("hex");
export const sleep = (ms) => new Promise((done) => setTimeout(done, ms));

// A promise that gives up: the browser side has no deadline of its own.
export function within(ms, promise, what) {
  let timer;
  const late = new Promise((_, reject) => {
    timer = setTimeout(() => reject(Object.assign(new Error(`timeout after ${ms} ms: ${what}`), { timeout: true })), ms);
  });
  return Promise.race([promise, late]).finally(() => clearTimeout(timer));
}

// Playwright from the arm's own node_modules, or from wherever Node finds the
// package for this script or the current directory (NODE_PATH included).
export function playwright(arm) {
  for (const from of [join(arm, "package.json"), join(here, "package.json"), join(process.cwd(), "package.json")]) {
    for (const name of ["@playwright/test", "playwright"]) {
      try {
        return createRequire(from)(name);
      } catch (error) {
        if (error.code !== "MODULE_NOT_FOUND") throw error;
      }
    }
  }
  throw new Error("Playwright was not found in the arm, beside this script, in the current directory or in NODE_PATH");
}

// Make the observer and the module archives reachable from the arm's own
// origin, where the playground fetches add-ons without its proxy.
// inside: { <module>: <ZIP of a newer release> }, carried by the observer
// module for the action "swap" of its probe.php.
export function prepareInputs(arm, { artifacts, files = [], inside = {} } = {}) {
  const target = join(arm, INPUTS);
  mkdirSync(target, { recursive: true });
  const { unzipSync, zipSync } = createRequire(join(arm, "package.json"))("fflate");
  const entries = {};
  const walk = (directory) => {
    for (const name of readdirSync(directory)) {
      const path = join(directory, name);
      if (statSync(path).isDirectory()) walk(path);
      else entries[`BridgeObserver/${relative(join(here, "BridgeObserver"), path)}`] = new Uint8Array(readFileSync(path));
    }
  };
  walk(join(here, "BridgeObserver"));
  for (const [name, archive] of Object.entries(inside)) {
    for (const [path, bytes] of Object.entries(unzipSync(new Uint8Array(readFileSync(archive))))) {
      if (!path.endsWith("/")) entries[`BridgeObserver/upgrade/${name}/${path.split("/").slice(1).join("/")}`] = bytes;
    }
  }
  writeFileSync(join(target, "BridgeObserver.zip"), zipSync(entries, { mtime: new Date("2026-01-01T00:00:00Z") }));
  for (const file of files) {
    const to = join(target, file);
    if (existsSync(to)) rmSync(to);
    try {
      linkSync(join(artifacts, file), to);
    } catch {
      copyFileSync(join(artifacts, file), to);
    }
  }
}

export const inputUrl = (base, file) => new URL(`/${INPUTS}/${file}`, base).href;
export const observer = (base) => ({ name: "BridgeObserver", source: inputUrl(base, "BridgeObserver.zip") });

export function loadManifest(path) {
  const manifest = JSON.parse(readFileSync(path, "utf8"));
  const byName = new Map(manifest.modules.map((module) => [module.name, module]));
  // A module after everything that it needs.
  const withDependencies = (name, seen = []) => {
    const module = byName.get(name);
    if (!module) throw new Error(`${name} is not in the inventory`);
    for (const dependency of [...module.dependencies, ...module.implicit_dependencies]) {
      if (!seen.includes(dependency)) withDependencies(dependency, seen);
    }
    if (!seen.includes(name)) seen.push(name);
    return seen;
  };
  return { manifest, byName, withDependencies };
}

// ---- network guard ----------------------------------------------------------

// Everything that is not the arm's own origin is refused and counted. The
// arm's add-on proxy would fetch from the internet on the server side, so it
// is refused too, unless a captured copy of the target was registered.
//
// Two things of the host are replaced, and reported with the results:
//  - the ICU data file, which the host downloads from a public CDN, is served
//    from the same version of @php-wasm/web in the arm's node_modules (the
//    host checks its hash);
//  - the error-monitoring address is removed from playground.config.json, so
//    that a failure of a test is never reported to the real service.
//
// Playwright does not see what a worker requests in WebKit. There the PHP
// worker's own code gets a fetch() in front of it that asks backstop() what
// the guard would say. In every browser, what neither of them sees goes to
// backstop() as the proxy, which refuses and counts it.
export async function guard(context, base, arm, captured = {}, browserName = "chromium") {
  const origin = new URL(base).origin;
  const blocked = new Map();
  const served = new Map();
  const count = (map, key) => map.set(key, (map.get(key) ?? 0) + 1);
  const icu = join(arm, "node_modules/@php-wasm/web/shared/icu.dat");
  // A registered copy is a file ({ path, type }) or a function of the target
  // address that gives { body, type }, for answers that depend on the query.
  const local = (target) => {
    const key = `${target.origin}${target.pathname}`;
    const copy = typeof captured[key] === "function" ? captured[key](target) : captured[key];
    if (copy) return { key: `${key}${typeof captured[key] === "function" ? target.search : ""}`, ...copy };
    if (/^\/(?:npm\/)?@php-wasm\/web@[^/]+\/shared\/icu\.dat$/u.test(target.pathname)) {
      return { key, path: icu, type: "application/octet-stream" };
    }
    return null;
  };
  if (browserName === "webkit") {
    const worker = workerGuard(await backstop((target, method) => {
      const copy = local(target);
      if (copy) count(served, copy.key);
      else count(blocked, `${method} ${target.origin}${target.pathname}`);
      return copy;
    }));
    await context.route(/\/dist\/php-worker\.bundle\.js(?:\?.*)?$/u, async (route) => {
      const response = await route.fetch();
      await route.fulfill({ response, body: worker + (await response.text()) });
    });
  }
  await context.route("**/*", async (route) => {
    if (/\/dist\/php-worker\.bundle\.js(?:\?.*)?$/u.test(route.request().url())) return route.fallback();
    const url = new URL(route.request().url());
    if (url.protocol === "data:" || url.protocol === "blob:") return route.continue();
    if (listening && url.origin === (await listening)) return route.continue(); // the worker asks backstop()
    if (url.origin === origin && url.pathname === "/playground.config.json") {
      const response = await route.fetch();
      const config = await response.json();
      delete config.sentry;
      count(served, "playground.config.json without the error-monitoring address");
      return route.fulfill({ response, json: config });
    }
    let target = url.origin === origin ? null : url;
    // The arm's add-on proxy and the host's public CORS proxy carry the real
    // address in their `url` parameter.
    const inner = url.searchParams.get("url");
    if (inner && /^https?:\/\//u.test(inner) && (url.origin !== origin || url.pathname.startsWith("/__addon_proxy__"))) {
      target = new URL(inner);
    }
    if (!target) return route.continue();
    const copy = local(target);
    if (copy) {
      count(served, copy.key);
      const headers = { "access-control-allow-origin": "*" };
      return copy.path
        ? route.fulfill({ status: 200, path: copy.path, contentType: copy.type, headers })
        : route.fulfill({ status: 200, body: copy.body, contentType: copy.type, headers });
    }
    count(blocked, `${route.request().method()} ${target.origin}${target.pathname}`);
    return route.abort("blockedbyclient");
  });
  return {
    blocked: () => Object.fromEntries(blocked),
    captured: () => Object.fromEntries(served),
  };
}

// One server on 127.0.0.1 for the whole process. As a proxy it refuses every
// address and keeps it; asked for /<id>?target=… it gives the guard's answer.
let listening = null;
const deciders = [];
export const refusedByProxy = {};
function backstopServer() {
  listening ??= new Promise((ready) => {
    const note = (address) => (refusedByProxy[address] = (refusedByProxy[address] ?? 0) + 1);
    const server = createServer((request, response) => {
      if (!request.url.startsWith("/")) {
        note(`${request.method} ${request.url.split("?")[0]}`);
        return response.writeHead(403).end();
      }
      const asked = new URL(request.url, "http://127.0.0.1");
      const headers = { "access-control-allow-origin": "*", "cross-origin-resource-policy": "cross-origin", "cache-control": "no-store" };
      const copy = deciders[Number(asked.pathname.slice(1))]?.(new URL(asked.searchParams.get("target")), asked.searchParams.get("method"));
      if (!copy) return response.writeHead(299, headers).end();
      response.writeHead(200, { ...headers, "content-type": copy.type }).end(copy.path ? readFileSync(copy.path) : copy.body);
    });
    server.on("connect", (request, socket) => {
      note(`CONNECT ${request.url}`);
      socket.end("HTTP/1.1 403 Forbidden\r\n\r\n");
    });
    server.listen(0, "127.0.0.1", () => {
      server.unref();
      ready(`http://127.0.0.1:${server.address().port}`);
    });
  });
  return listening;
}
const backstop = async (decide) => `${await backstopServer()}/${deciders.push(decide) - 1}`;
export const refusingProxy = async () => ({ server: await backstopServer(), bypass: "127.0.0.1" });

const workerGuard = (answers) => `{
  const original = globalThis.fetch;
  globalThis.fetch = async function (input, init) {
    let url;
    try {
      url = new URL(typeof input === "string" || input instanceof URL ? input : input.url, self.location.href);
    } catch {
      return original.call(this, input, init);
    }
    const own = url.origin === self.location.origin;
    const inner = url.searchParams.get("url");
    let target = own ? null : url;
    if (inner && (inner.startsWith("http://") || inner.startsWith("https://")) && (!own || url.pathname.startsWith("/__addon_proxy__"))) target = new URL(inner);
    if (!target || target.protocol === "data:" || target.protocol === "blob:") return original.call(this, input, init);
    const method = (init && init.method) || (input && input.method) || "GET";
    const answer = await original.call(this, ${JSON.stringify(answers)} + "?method=" + method + "&target=" + encodeURIComponent(target.href));
    if (answer.status === 299) throw new TypeError("refused by the harness");
    return answer;
  };
}
`;

// ---- one site ---------------------------------------------------------------

// In the frame that the Service Worker controls: one request to the site.
async function frameRequest({ path, method, headers, body, multipart, timeout, digest }) {
  // A Playground site lives under a path of its own; a native site at the root.
  const remote = document.querySelector("#remote-frame");
  const root = remote ? new URL(remote.getAttribute("src"), window.location.href).pathname.match(/^(.*\/playground\/[^/]+\/[^/]+)\//u)[1] : "";
  const init = { method, headers: { ...headers }, cache: "no-store", signal: AbortSignal.timeout(timeout) };
  if (multipart) {
    const data = new FormData();
    for (const [name, value] of multipart) {
      if (value && typeof value === "object") {
        data.append(name, new File([value.text ?? Uint8Array.from(atob(value.base64), (c) => c.charCodeAt(0))], value.filename, { type: value.type }));
      } else {
        data.append(name, value);
      }
    }
    init.body = data;
  } else if (body !== undefined && body !== null) {
    init.body = body;
  }
  const started = performance.now();
  const response = await fetch(root + path, init);
  let text = "";
  let sha256 = null;
  let bytes = null;
  if (digest) {
    // A file: its size and checksum instead of its text.
    const buffer = await response.arrayBuffer();
    bytes = buffer.byteLength;
    sha256 = [...new Uint8Array(await crypto.subtle.digest("SHA-256", buffer))].map((b) => b.toString(16).padStart(2, "0")).join("");
  } else {
    text = await response.text();
  }
  const final = new URL(response.url);
  return {
    sha256,
    bytes,
    total: response.headers.get("omeka-s-total-results"),
    status: response.status,
    path: final.pathname.startsWith(root) ? final.pathname.slice(root.length) + final.search : final.href,
    redirected: response.redirected,
    type: response.headers.get("content-type") ?? "",
    text,
    ms: Math.round(performance.now() - started),
  };
}

// In the frame: read a form of a page, with the values a browser would send.
async function frameForm({ path, select, timeout, first }) {
  // A Playground site lives under a path of its own; a native site at the root.
  const remote = document.querySelector("#remote-frame");
  const root = remote ? new URL(remote.getAttribute("src"), window.location.href).pathname.match(/^(.*\/playground\/[^/]+\/[^/]+)\//u)[1] : "";
  const init = { cache: "no-store", signal: AbortSignal.timeout(timeout) };
  if (first) {
    // A page that is reached by sending a form, such as a batch edit.
    init.method = "POST";
    init.body = new FormData();
    for (const [name, value] of first) init.body.append(name, value && typeof value === "object" ? new File([value.text], value.filename, { type: value.type }) : value);
  }
  const response = await fetch(root + path, init);
  const text = await response.text();
  const final = new URL(response.url);
  const page = { status: response.status, path: final.pathname.slice(root.length) + final.search, text };
  const document_ = new DOMParser().parseFromString(text, "text/html");
  const forms = [...document_.querySelectorAll(select ?? "form")];
  const form = forms.find((candidate) => candidate.querySelector('input[name$="csrf"]')) ?? forms[0];
  if (!form) return { page, form: null };
  const fields = [];
  for (const element of form.querySelectorAll("input, select, textarea")) {
    if (!element.name || element.disabled) continue;
    const type = (element.getAttribute("type") ?? "").toLowerCase();
    if (["submit", "button", "image", "file", "reset"].includes(type)) continue;
    if (["checkbox", "radio"].includes(type)) {
      if (element.hasAttribute("checked")) fields.push([element.name, element.getAttribute("value") ?? "on"]);
    } else if (element.tagName === "SELECT") {
      const chosen = [...element.querySelectorAll("option")].filter((option) => option.hasAttribute("selected"));
      const options = chosen.length || element.multiple ? chosen : [...element.querySelectorAll("option")].slice(0, 1);
      for (const option of options) fields.push([element.name, option.getAttribute("value") ?? option.textContent]);
    } else if (element.tagName === "TEXTAREA") {
      fields.push([element.name, element.textContent]);
    } else {
      fields.push([element.name, element.getAttribute("value") ?? ""]);
    }
  }
  const action = form.getAttribute("action");
  let target = page.path;
  if (action) {
    const resolved = new URL(action, final.href);
    target = resolved.pathname.startsWith(root) ? resolved.pathname.slice(root.length) + resolved.search : resolved.pathname + resolved.search;
  }
  return { page, form: { action: target, method: (form.getAttribute("method") ?? "get").toLowerCase(), fields } };
}

const ERROR_PAGE = /Omeka S (?:has )?encountered an error/u;
// What a response says went wrong, or null.
export function failure(response) {
  if (!response) return "no response";
  if (response.status >= 400) return `HTTP ${response.status}`;
  if (ERROR_PAGE.test(response.text)) return "Omeka error page";
  if (/<b>(?:Fatal error|Parse error)<\/b>|^(?:PHP )?Fatal error/mu.test(response.text)) return "PHP fatal error in the response";
  return null;
}
export const messages = (html) =>
  [...html.matchAll(/<li class="(success|error|warning|notice)[^"]*">([\s\S]*?)<\/li>/gu)].map(
    ([, kind, text]) => `${kind}: ${text.replace(/<[^>]+>/gu, "").trim()}`,
  );

// What a site answers to, whichever way it is reached. frame() gives the
// Playwright frame whose fetch reaches the site.
function siteMethods(frame, requestTimeout) {
  const site = {
    request: (path, { method = "GET", headers = {}, body, json, form, multipart, digest = false, timeout = requestTimeout } = {}) => {
      if (json !== undefined) {
        headers = { "content-type": "application/json", ...headers };
        body = JSON.stringify(json);
      } else if (form) {
        headers = { "content-type": "application/x-www-form-urlencoded", ...headers };
        body = new URLSearchParams(form).toString();
      }
      return within(timeout + 5000, frame().evaluate(frameRequest, { path, method, headers, body, multipart, timeout, digest }), `${method} ${path}`);
    },
    // The form of a page, read and not sent.
    form: (path, { select, first, timeout = requestTimeout } = {}) => within(timeout + 5000, frame().evaluate(frameForm, { path, select, timeout, first }), `GET ${path}`),
    // Fetch a page, fill its form as a browser would, and send it.
    submit: async (path, { select, set = {}, add = [], remove = [], files = [], first, timeout = requestTimeout } = {}) => {
      const read = await within(timeout + 5000, frame().evaluate(frameForm, { path, select, timeout, first }), `GET ${path}`);
      if (failure(read.page) || !read.form) return { page: read.page, form: read.form, sent: null };
      let fields = read.form.fields.filter(([name]) => !remove.some((pattern) => (pattern instanceof RegExp ? pattern.test(name) : pattern === name)));
      for (const [name, value] of Object.entries(set)) {
        fields = fields.filter(([existing]) => existing !== name);
        for (const one of Array.isArray(value) ? value : [value]) fields.push([name, String(one)]);
      }
      fields.push(...add, ...files);
      const sent = await site.request(read.form.action, { method: "POST", multipart: fields, timeout });
      return { page: read.page, form: read.form, sent };
    },
    probe: async (ask, timeout = requestTimeout) => {
      const response = await site.request("/modules/BridgeObserver/probe.php", { method: "POST", json: ask, timeout });
      try {
        return JSON.parse(response.text);
      } catch {
        throw new Error(`probe ${ask.do}: HTTP ${response.status} ${response.text.slice(0, 300)}`);
      }
    },
    sql: async (statements) => (await site.probe({ do: "sql", statements })).answers,
    // One statement, its rows; an error is thrown.
    rows: async (sql, params = []) => {
      const [answer] = await site.sql([{ sql, params }]);
      if (answer.error) throw new Error(`${sql}: ${answer.error.message}`);
      return answer.rows;
    },
    drain: (trace) => site.probe(trace === undefined ? { do: "drain" } : { do: "drain", trace }),
  };
  return site;
}

export async function launch(arm, browserName = "chromium") {
  // Lets the guard see what the Service Worker itself fetches.
  process.env.PW_EXPERIMENTAL_SERVICE_WORKER_NETWORK_EVENTS ??= "1";
  const browser = await playwright(arm)[browserName].launch();
  return browser;
}

// A native site on a real database server (--native): made new by
// native/site.php from the same blueprint, and reached with the same in-page
// fetch, from a page of the site where the administrator has logged in.
async function openNativeSite(browser, { arm, base, blueprint, captured, requestTimeout = 120_000 }) {
  const started = performance.now();
  const modules = (blueprint.modules ?? []).map((module) => ({ name: module.name, state: module.state ?? "activate", file: join(arm, INPUTS, new URL(module.source).pathname.split("/").pop()) }));
  const made = { sites: blueprint.sites ?? [], settings: { version_notifications: "0", ...blueprint.settings }, modules };
  // PHP may be a command with arguments: "docker exec -i <container> php" for a site in a container.
  const [php, ...before] = (process.env.PHP ?? "php").split(" ");
  execFileSync(php, [...before, join(here, "native/site.php"), nativeDirectory, JSON.stringify(made)], { stdio: ["ignore", "inherit", "inherit"] });

  const context = await browser.newContext({ baseURL: base });
  const guarded = await guard(context, base, arm, captured, browser.browserType().name());
  const page = await context.newPage();
  const consoleErrors = [];
  context.on("console", (message) => {
    if (message.type() === "error" && !/ERR_BLOCKED_BY_CLIENT/u.test(message.text())) consoleErrors.push(message.text().slice(0, 500));
  });
  page.on("pageerror", (error) => consoleErrors.push(`pageerror: ${String(error.message).slice(0, 500)}`));
  await page.goto("/login");
  await page.fill('input[name="email"]', "admin@example.com");
  await page.fill('input[name="password"]', "password");
  await Promise.all([page.waitForURL(/\/admin/u), page.press('input[name="password"]', "Enter")]);

  // PHP's own requests do not pass through the browser: the HTTP double of
  // the native site (native/CapturedHttp.php) reports them when drained.
  const outbound = { served: {}, refused: {} };
  const site = siteMethods(() => page.mainFrame(), requestTimeout);
  // Where a page or a warning names a file, give the path that the Playground
  // has, so that the two runs compare and no path of this computer is kept.
  const request = site.request;
  site.request = async (...given) => {
    const response = await request(...given);
    if (typeof response?.text === "string") response.text = response.text.replaceAll(nativeDirectory, "/www/omeka");
    return response;
  };
  const probe = site.probe;
  site.probe = async (ask, timeout) => {
    const answer = await probe(ask, timeout);
    for (const line of answer.outbound ?? []) for (const kind of ["served", "refused"]) if (line[kind]) outbound[kind][line[kind]] = (outbound[kind][line[kind]] ?? 0) + 1;
    return answer;
  };
  return Object.assign(site, {
    page,
    context,
    consoleErrors,
    sandboxBlocks: [],
    network: { blocked: () => ({ ...guarded.blocked(), ...outbound.refused }), captured: () => ({ ...guarded.captured(), ...outbound.served }) },
    shellLog: async () => "",
    // The database server keeps the data: nothing to save, only a page to load again.
    store: async () => {},
    reopen: () => page.reload(),
    reload: () => page.reload(),
    close: () => context.close(),
    bootStarted: started,
    bootMs: Math.round(performance.now() - started),
  });
}

export function openSite(browser, options) {
  return nativeDirectory ? openNativeSite(browser, options) : openPlaygroundSite(browser, options);
}

// contextOptions: more options of the browser context. prepare: called with
// the context after the guard is in place and before the site is opened.
async function openPlaygroundSite(browser, { arm, base, blueprint, captured, bootTimeout = 240_000, requestTimeout = 120_000, contextOptions = {}, prepare, query = "" }) {
  const context = await browser.newContext({ baseURL: base, proxy: await refusingProxy(), ...contextOptions });
  const network = await guard(context, base, arm, captured, browser.browserType().name());
  if (prepare) await prepare(context);
  const page = await context.newPage();
  const consoleErrors = [];
  const sandboxBlocks = [];
  context.on("console", (message) => {
    if (message.type() !== "error") return;
    const text = message.text();
    // The guard's own refusals are counted by the guard, not here.
    if (/ERR_BLOCKED_BY_CLIENT/u.test(text)) return;
    // The PHP info frame is sandboxed on purpose and refuses scripts.
    (/sandbox/iu.test(text) ? sandboxBlocks : consoleErrors).push(text.slice(0, 500));
  });
  page.on("pageerror", (error) => consoleErrors.push(`pageerror: ${String(error.message).slice(0, 500)}`));

  const ready = async () => {
    await page.waitForFunction(
      () =>
        document.querySelector("#runtime-id-value")?.textContent !== "-" &&
        document.querySelector("#address-input") &&
        !document.querySelector("#address-input").disabled &&
        /scope=/u.test(document.querySelector("#site-frame")?.getAttribute("src") ?? ""),
      null,
      { timeout: bootTimeout },
    );
    await page.frameLocator("#site-frame").frameLocator("#remote-frame").locator("body").waitFor({ timeout: bootTimeout });
  };
  const frame = () => {
    const found = page.frame({ url: /remote\.html/u });
    if (!found) throw new Error("the remote.html frame is not there");
    return found;
  };
  const shellLog = () => page.locator("#log-panel").textContent().catch(() => "");

  const site = Object.assign(siteMethods(frame, requestTimeout), {
    page,
    context,
    consoleErrors,
    sandboxBlocks,
    network,
    shellLog,
    frame: () => page.frameLocator("#site-frame").frameLocator("#remote-frame"),
    // Ask for the pending writes and wait until they are saved.
    store: async () => {
      const flushed = async () => (await shellLog()).split("Persistence journal flushed").length;
      const before = await flushed();
      await page.locator("#site-frame").evaluate((element) => element.contentWindow.postMessage({ kind: "flush-persistence" }, location.origin));
      const deadline = Date.now() + 60_000;
      while ((await flushed()) <= before) {
        if (Date.now() > deadline) throw Object.assign(new Error("timeout: persistence flush"), { timeout: true });
        await sleep(100);
      }
    },
    // Load the page again and wait for the site, without saving first.
    reopen: async () => {
      await takeTrace(site);
      await page.reload({ waitUntil: "commit" });
      await ready();
    },
    reload: async () => {
      await site.store();
      await site.reopen();
    },
    close: async () => {
      await takeTrace(site);
      await context.close();
    },
  });

  // Omeka's admin pages would ask api.omeka.org for the latest version.
  blueprint = { ...blueprint, settings: { version_notifications: "0", ...blueprint.settings } };
  const payload = Buffer.from(JSON.stringify(blueprint)).toString("base64url");
  const started = performance.now();
  await page.goto(`/?${query}blueprint=${payload}`);
  await ready();
  // From the navigation to the first usable page; bootStarted is on the clock
  // of performance.now() in this process.
  site.bootStarted = started;
  site.bootMs = Math.round(performance.now() - started);
  return site;
}

// Install, activate, deactivate or uninstall a module with the forms of the
// admin module page, as an administrator does.
export async function moduleAction(site, action, id) {
  const result =
    action === "uninstall"
      ? await site.submit(`/admin/module/uninstall-confirm?id=${id}`, { select: 'form[action*="uninstall"]' })
      : await site.submit("/admin/module", { select: `form[action*="/module/${action}?"][action$="id=${id}"]` });
  const [[state] = []] = await site.rows("SELECT is_active FROM module WHERE id = ?", [id]);
  return {
    form_found: Boolean(result.form),
    page_problem: failure(result.page),
    status: result.sent?.status ?? null,
    landed: result.sent?.path ?? null,
    problem: result.sent ? failure(result.sent) : "the form was not found",
    messages: result.sent ? messages(result.sent.text) : [],
    state: state === undefined ? "not installed" : Number(state) === 1 ? "active" : "not active",
    ms: result.sent?.ms ?? null,
  };
}

// The identity of the code that answered: driver class, Engine file, the
// checksum of the PHP files that are installed, and how many statements ran.
export async function libraryProof(site) {
  const info = await site.probe({ do: "info" });
  return {
    driver: info.driver,
    connection: info.wrapped,
    engine_file: info.library?.file ?? null,
    source: info.library?.source ?? null,
    installed_sha256: info.library?.sha256 ?? null,
    matches_source: Boolean(info.library && info.library.sha256 === info.library.source?.sha256),
    statements_executed: info.library?.statements ?? 0,
    stats: info.library?.stats ?? null,
    php: info.php,
    sqlite: info.sqlite,
    server_version: info.server_version,
    omeka: info.omeka,
    extensions: info.extensions,
  };
}

export function writeJson(path, value) {
  mkdirSync(dirname(path), { recursive: true });
  writeFileSync(path, `${JSON.stringify(value, null, 2)}\n`);
}
