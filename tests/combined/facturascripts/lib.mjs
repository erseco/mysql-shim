// Shared steps of the FacturaScripts Playground runs: one fresh site in a real browser, the
// pages of the application through the Playground shell, and a probe plugin that reads the
// database back on FacturaScripts' own connection.
//
// Nothing here stands in for the database or the library. The browser only reaches loopback:
// every other request is aborted and listed in `site.blocked`.
import { cpSync, mkdirSync, readdirSync, readFileSync, rmSync, writeFileSync } from "node:fs";
import { createRequire } from "node:module";
import { dirname, join, relative, resolve } from "node:path";
import { fileURLToPath } from "node:url";
import { crc32 } from "node:zlib";
import { NATIVE, setUp, signIn } from "./native.mjs";

const here = dirname(fileURLToPath(import.meta.url));
// FS_NATIVE=<container> runs the same steps on a real server (see native.mjs): there is no
// shell around the application, so its pages are the page itself.
let hostDirectory = "";

// Playwright is the one that the host checkout locks. An arm that was copied without its
// node_modules uses the one that Node finds from these scripts (node_modules above them, or
// NODE_PATH).
export function playwright(host) {
  for (const from of [join(resolve(host), "package.json"), import.meta.url]) {
    try {
      return createRequire(from)("playwright");
    } catch (error) {
      if (error.code !== "MODULE_NOT_FOUND") throw error;
    }
  }
  throw new Error("The playwright package is neither in the arm's node_modules nor where Node looks from these scripts (node_modules above them, NODE_PATH)");
}

// A ZIP archive of a folder, with the files as they are (not compressed): enough for a
// fixture of a few kilobytes, and no tool of the machine is needed.
function zipFolder(folder, root) {
  const files = readdirSync(folder, { recursive: true, withFileTypes: true }).filter((entry) => entry.isFile())
    .map((entry) => join(entry.parentPath, entry.name)).sort();
  const local = [];
  const central = [];
  let offset = 0;
  for (const file of files) {
    const name = Buffer.from(`${root}/${relative(folder, file).split("\\").join("/")}`);
    const data = readFileSync(file);
    const fixed = Buffer.alloc(26);
    fixed.writeUInt16LE(20, 0); // version needed
    fixed.writeUInt16LE(0x0800, 2); // names in UTF-8
    fixed.writeUInt16LE(0, 4); // stored
    fixed.writeUInt32LE(0x00210000, 6); // 1980-01-01 00:00: the same bytes in every run
    fixed.writeUInt32LE(crc32(data), 10);
    fixed.writeUInt32LE(data.length, 14);
    fixed.writeUInt32LE(data.length, 18);
    fixed.writeUInt16LE(name.length, 22);
    const header = Buffer.concat([Buffer.from([0x50, 0x4b, 0x03, 0x04]), fixed, name]);
    const entry = Buffer.alloc(46);
    entry.writeUInt32LE(0x02014b50, 0);
    entry.writeUInt16LE(20, 4);
    fixed.copy(entry, 6);
    entry.writeUInt32LE(offset, 42);
    local.push(header, data);
    central.push(entry, name);
    offset += header.length + data.length;
  }
  const directory = Buffer.concat(central);
  const end = Buffer.alloc(22);
  end.writeUInt32LE(0x06054b50, 0);
  end.writeUInt16LE(files.length, 8);
  end.writeUInt16LE(files.length, 10);
  end.writeUInt32LE(directory.length, 12);
  end.writeUInt32LE(offset, 16);
  return Buffer.concat([...local, directory, end]);
}

// Make the probe ZIP with the statements of this run, where the host's server finds it.
// `csv` maps a name to { table, content }: the probe imports it with the core's CSV importer.
export function buildProbe(host, name, steps, csv = {}) {
  const directory = join(resolve(host), "dist/local-inputs", name);
  rmSync(directory, { recursive: true, force: true });
  mkdirSync(directory, { recursive: true });
  cpSync(join(here, "BridgeProbe"), join(directory, "BridgeProbe"), { recursive: true });
  const tables = Object.fromEntries(Object.entries(csv).map(([file, { table }]) => [file, table]));
  writeFileSync(join(directory, "BridgeProbe/statements.json"), JSON.stringify({ ...steps, "#csv": tables }));
  mkdirSync(join(directory, "BridgeProbe/csv"), { recursive: true });
  for (const [file, { content }] of Object.entries(csv)) writeFileSync(join(directory, `BridgeProbe/csv/${file}.csv`), content);
  writeFileSync(join(directory, "BridgeProbe.zip"), zipFolder(join(directory, "BridgeProbe"), "BridgeProbe"));
  return `dist/local-inputs/${name}/BridgeProbe.zip`;
}

// Copy a plugin ZIP next to it. Gives the path that the server serves.
export function stagePlugin(host, name, zip, file) {
  const directory = join(resolve(host), "dist/local-inputs", name);
  mkdirSync(directory, { recursive: true });
  cpSync(zip, join(directory, file));
  return `dist/local-inputs/${name}/${file}`;
}

const LOOPBACK = new Set(["127.0.0.1", "localhost", "[::1]"]);
// PLAYGROUND_OPEN_NETWORK=1 is the host's own test conditions: nothing is blocked, and the
// requests that leave loopback are listed in `site.external`. Only for the Firefox diagnosis:
// with it, Firefox leaves a blank page after a saved form; without it, it does not.
const OPEN_NETWORK = process.env.PLAYGROUND_OPEN_NETWORK === "1";

//
// With a `profile` directory the browser keeps its storage there, so that a site can be opened
// again after the browser was closed: one site for each launch.
export async function launch(host, browserName = "chromium", chromiumArgs = [], profile = null) {
  hostDirectory = resolve(host);
  const type = playwright(host)[browserName];
  // The browser itself also refuses other hosts, which covers the workers: Chromium does not
  // resolve them, and Firefox sends them to a proxy that is not there.
  const args = browserName === "chromium" ? ["--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE 127.0.0.1, EXCLUDE localhost", ...chromiumArgs] : [];
  if (OPEN_NETWORK) return type.launch();
  const firefoxUserPrefs = browserName === "firefox" ? {
    "network.proxy.type": 1, "network.proxy.http": "127.0.0.1", "network.proxy.http_port": 9,
    "network.proxy.ssl": "127.0.0.1", "network.proxy.ssl_port": 9,
    "network.proxy.no_proxies_on": "127.0.0.1, localhost", "network.proxy.allow_hijacking_localhost": false,
  } : undefined;
  if (profile) return { newContext: (options) => type.launchPersistentContext(profile, { args, firefoxUserPrefs, ...options }) };
  return type.launch({ args, firefoxUserPrefs });
}

// A new context is a new site: its own session storage, scope and stored journal.
export async function openSite(browser, base, { intercept = true } = {}) {
  const context = await browser.newContext({ baseURL: base, serviceWorkers: "allow" });
  const site = { context, base, blocked: [], console: [], pageErrors: [], responses: [], dialogs: [], assets: new Map() };
  // The path of a URL inside the application, or null when it is not one of its pages.
  const origin = new URL(base).origin;
  site.appPath = (url) => (NATIVE ? (url.origin === origin ? url.pathname : null) : /\/playground\/[^/]+\/[^/]+(\/.*)$/u.exec(url.pathname)?.[1] ?? null);
  // PLAYGROUND_NO_INTERCEPT=1 (or intercept: false) leaves the requests to the browser, which
  // blocks the outside network on its own in Chromium and Firefox (see launch): it showed that
  // Playwright's interception changes nothing. WebKit has no such setting and needs it.
  site.intercepted = intercept && process.env.PLAYGROUND_NO_INTERCEPT !== "1" && !OPEN_NETWORK;
  site.network = OPEN_NETWORK ? "open" : "loopback only";
  site.external = [];
  if (site.intercepted) await context.route("**/*", (route) => {
    const url = new URL(route.request().url());
    if (LOOPBACK.has(url.hostname) || url.protocol === "data:" || url.protocol === "blob:") return route.continue();
    site.blocked.push(`${route.request().method()} ${url.origin}${url.pathname}`);
    return route.abort("blockedbyclient");
  });
  const page = await context.newPage();
  site.page = page;
  page.on("request", (request) => {
    const url = new URL(request.url());
    if (OPEN_NETWORK && url.protocol.startsWith("http") && !LOOPBACK.has(url.hostname)) site.external.push(`${request.method()} ${url.origin}${url.pathname}`);
  });
  page.on("console", (message) => {
    if (message.type() === "error" || message.type() === "warning") site.console.push(`${message.type()}: ${message.text().slice(0, 500)}`);
  });
  page.on("pageerror", (error) => site.pageErrors.push(String(error).slice(0, 500)));
  page.on("dialog", (dialog) => { site.dialogs.push(`${dialog.type()}: ${dialog.message().slice(0, 200)}`); dialog.accept().catch(() => {}); });
  // The application's own pages, as the service worker answers them.
  page.on("response", (response) => {
    const url = new URL(response.url());
    const path = site.appPath(url);
    if (path === null) return;
    // The files that plugins add to the pages, with how the server answered each.
    if (path.startsWith("/Dinamic/Assets/") || path.startsWith("/Plugins/")) site.assets.set(path, response.status());
    if (/\.(?:css|js|png|jpe?g|gif|svg|ico|woff2?|ttf|map|json)$/iu.test(path)) return;
    if (path.startsWith("/node_modules/") || path.startsWith("/Dinamic/Assets/")) return;
    site.responses.push({ method: response.request().method(), path: path + url.search.replace(/multireqtoken=[^&]*/u, "multireqtoken=…"), status: response.status(), refresh: response.headers().refresh ?? null });
  });
  return site;
}

export const remote = (site) => (NATIVE ? site.page : site.page.frameLocator("#site-frame").frameLocator("#remote-frame"));

// Wait until the site answers. A start that the shell reports as failed ends the wait at once.
export async function ready(site, timeout = 240_000) {
  const { page } = site;
  let waiting = true;
  const failed = (async () => {
    while (waiting) {
      const log = await page.locator("#log-panel").textContent({ timeout: 2_000 }).catch(() => "");
      const reason = /Failed to (?:install|activate) plugin[^\n]*|Plugin blueprint execution failed[^\n]*|Bootstrap failed[^\n]*|Failed to fetch [^\n]*/u.exec(log ?? "");
      if (reason) throw new Error(`the site did not start: ${reason[0].slice(0, 300)}`);
      await new Promise((resolve) => setTimeout(resolve, 1_000));
    }
  })();
  try {
    await Promise.race([failed, (async () => {
      // The address box is enabled in the page as it is served, and disabled when the start
      // begins: on a busy machine, or with a stored profile, the page was seen in between.
      await page.waitForFunction(() => document.querySelector("#site-frame")?.src.includes("remote.html"), null, { timeout });
      await page.locator("#runtime-id-value").filter({ hasNotText: /^-$/u }).waitFor({ state: "attached", timeout });
      await page.locator("#address-input:enabled").waitFor({ state: "attached", timeout });
    })()]);
  } finally {
    waiting = false;
    failed.catch(() => {});
  }
}

// `runtime` picks another PHP of the Playground, such as "php84", as its Info panel would: the
// shell reads it from the session of the scope.
export async function boot(site, blueprint, runtime = null) {
  if (NATIVE) {
    const started = Date.now();
    site.setUp = await setUp(hostDirectory, site.base, blueprint);
    await signIn(site.page);
    return Date.now() - started;
  }
  const payload = Buffer.from(JSON.stringify(blueprint)).toString("base64url");
  const started = Date.now();
  let scope = "";
  if (runtime) {
    const id = crypto.randomUUID();
    scope = `&scope=${id}`;
    await site.page.addInitScript(([key, value]) => {
      if (window.top === window && !window.sessionStorage.getItem(key)) window.sessionStorage.setItem(key, value);
    }, [`facturascripts-playground:${id}:state`, JSON.stringify({ runtimeId: runtime })]);
  }
  await site.page.goto(`/?blueprint=${payload}${scope}`);
  await ready(site);
  return Date.now() - started;
}

// Go to a page of the application with the address bar of the shell, and wait for its answer.
export async function open(site, path, timeout = 120_000) {
  const { page } = site;
  if (NATIVE) {
    const answer = await page.goto(path, { waitUntil: "domcontentloaded", timeout });
    await page.waitForTimeout(150);
    return answer.status();
  }
  const target = path.split("?")[0];
  const answered = page.waitForResponse((response) => {
    const scoped = /\/playground\/[^/]+\/[^/]+(\/[^?]*)/u.exec(new URL(response.url()).pathname);
    return Boolean(scoped) && scoped[1] === target && response.request().method() === "GET";
  }, { timeout });
  await page.locator("#address-input").fill(path);
  await page.locator("#address-input").press("Enter");
  const response = await answered;
  await remote(site).locator("body").waitFor({ state: "attached", timeout });
  await page.waitForTimeout(150);
  return response.status();
}

// Ask the shell to store the pending writes, and wait until it has.
export async function storeNow(site) {
  const { page } = site;
  if (NATIVE) return;
  const stored = async () => (await page.locator("#log-panel").textContent()).split("Persistence journal flushed").length;
  const before = await stored();
  await page.locator("#site-frame").evaluate((frame) => frame.contentWindow.postMessage({ kind: "flush-persistence" }, location.origin));
  const limit = Date.now() + 60_000;
  while ((await stored()) <= before) {
    if (Date.now() > limit) throw new Error("The persistence journal was not flushed in 60 s");
    await page.waitForTimeout(100);
  }
}

export async function reload(site) {
  await storeNow(site);
  const started = Date.now();
  if (NATIVE) {
    await site.page.reload({ waitUntil: "domcontentloaded" });
    return Date.now() - started;
  }
  await site.page.reload({ waitUntil: "commit" });
  await ready(site);
  await remote(site).locator("body").waitFor({ state: "attached" });
  return Date.now() - started;
}

// Fetch the probe from inside remote.html, the frame that the service worker controls, so
// that the request reaches the PHP worker like any request of the site.
export async function probeText(site, query) {
  if (NATIVE) return (await site.context.request.get(`${site.base}/Plugins/BridgeProbe/probe.php?${new URLSearchParams(query)}`)).text();
  const frame = site.page.frame({ url: /remote\.html/u });
  if (!frame) throw new Error("No remote.html frame");
  return frame.evaluate(async (search) => {
    const inner = document.querySelector("#remote-frame");
    const scoped = new URL(inner.getAttribute("src"), window.location.href);
    const root = scoped.pathname.match(/^(.*\/playground\/[^/]+\/[^/]+)\//u);
    const response = await fetch(`${root[1]}/Plugins/BridgeProbe/probe.php?${search}`, { cache: "no-store" });
    return response.text();
  }, new URLSearchParams(query).toString());
}

export async function probe(site, query) {
  const text = await probeText(site, query);
  try {
    return JSON.parse(text);
  } catch {
    return { unparsed: text.slice(0, 2000) };
  }
}

// What the shell wrote in its log panel: boot steps and the errors of the runtime.
export async function shellLog(site) {
  if (NATIVE) return "";
  return (await site.page.locator("#log-panel").textContent().catch(() => "")) ?? "";
}

// What FacturaScripts shows after an action: its message boxes, and whether it is a crash page.
export async function messages(site) {
  const frame = remote(site);
  const texts = await frame.locator(".alert, .toast-body").allTextContents().catch(() => []);
  const clean = (list) => [...new Set(list.map((text) => text.replace(/\s+/gu, " ").trim()).filter(Boolean))].slice(0, 8);
  const errors = clean(await frame.locator(".alert-danger").allTextContents().catch(() => []));
  const warnings = clean(await frame.locator(".alert-warning").allTextContents().catch(() => []));
  const body = (await frame.locator("body").textContent({ timeout: 5_000 }).catch(() => "")) ?? "";
  const title = await frame.locator("title").textContent({ timeout: 2_000 }).catch(() => "");
  return {
    alerts: clean(texts), errors, warnings,
    crash: /Fatal error|Uncaught |Stack trace|Error fatal|crash_|Parse error|Call to undefined/u.test(body) ? body.replace(/\s+/gu, " ").slice(0, 700) : null,
    blank: body.trim() === "",
    title,
  };
}

// The rows that FacturaScripts logged after a known id, without the ones that only inform.
export async function newLogs(site, state) {
  const answer = await probe(site, { logs: state.lastLog ?? 0 });
  const rows = Array.isArray(answer.logs) ? answer.logs : [];
  if (rows.length) state.lastLog = Math.max(...rows.map((row) => Number(row.id)));
  const crashes = (answer.crashes ?? []).filter((crash) => !(state.crashes ??= new Set()).has(crash.message + crash.line));
  for (const crash of crashes) state.crashes.add(crash.message + crash.line);
  return {
    errors: rows.filter((row) => ["error", "critical"].includes(row.level)).map((row) => {
      // FacturaScripts stores the context as JSON with its quotes written as HTML entities.
      const raw = String(row.context ?? "").replace(/&quot;/gu, '"').replace(/&#0?39;/gu, "'").replace(/&lt;/gu, "<").replace(/&gt;/gu, ">").replace(/&amp;/gu, "&");
      let context = {};
      try { context = JSON.parse(raw) ?? {}; } catch {}
      return { channel: row.channel, level: row.level, message: row.message, sql: context.sql ?? (row.channel === "database" ? raw.slice(0, 2000) : null), uri: row.uri };
    }),
    warnings: rows.filter((row) => row.level === "warning").map((row) => `${row.channel}: ${row.message}`.slice(0, 300)),
    crashes,
    unreadable: Array.isArray(answer.logs) ? null : answer.logs ?? answer.unparsed ?? answer.thrown ?? null,
  };
}

// The sales invoice of the host's own test: three products whose codes are equal as numbers,
// three VAT rates and a discount. MySQL 8.4 stores 92.28 net, 15.26 VAT and 107.54 in total.
export const INVOICE = {
  products: [["0001", "Café molido", "19.99", "IVA21"], ["1", "Pan", "1.35", "IVA4"], ["01", "Queso", "12.7", "IVA10"]],
  statements: [
    "SELECT codcliente, nombrecliente, neto, totaliva, total FROM facturascli WHERE idfacturarect IS NULL",
    "SELECT referencia, cantidad, pvpunitario, dtopor, iva, pvptotal FROM lineasfacturascli WHERE idlinearect IS NULL ORDER BY idlinea",
    "SELECT r.importe, r.coddivisa, r.pagado FROM recibospagoscli r JOIN facturascli f ON f.idfactura = r.idfactura WHERE f.idfacturarect IS NULL",
    "SELECT p.codsubcuenta, p.debe, p.haber FROM partidas p JOIN facturascli f ON f.idasiento = p.idasiento WHERE f.idfacturarect IS NULL ORDER BY p.codsubcuenta",
  ],
  expected: (customer) => [
    [[customer, "José Muñoz", "92.28", "15.26", "107.54"]],
    [["0001", "3", "19.99", "0", "21", "59.97"], ["1", "7", "1.35", "0", "4", "9.45"], ["01", "2", "12.7", "10", "10", "22.86"]],
    [["107.54", "EUR", "0"]],
    [["4300000001", "107.54", "0"], ["4770000004", "0", "0.38"], ["4770000010", "0", "2.29"], ["4770000021", "0", "12.59"], ["7000000000", "0", "92.28"]],
  ],
};

// Fill the invoice in the sales form that is open. The caller saves it.
export async function fillInvoice(site) {
  const form = remote(site).locator('form[name="salesForm"]');
  // Each code has to find its own product.
  for (const [index, [code]] of INVOICE.products.entries()) {
    await form.locator('input[name="fastli"]').fill(code);
    await form.locator('input[name="fastli"]').press("Enter");
    await form.locator('input[name^="cantidad_"]').nth(index).waitFor({ state: "attached", timeout: 30_000 });
  }
  // The server draws the lines again after each change: the amount with taxes tells that it has.
  const setLine = async (field, value, total) => {
    await form.locator(`input[name="${field}"]`).fill("");
    await form.locator(`input[name="${field}"]`).pressSequentially(value);
    const line = form.locator(`input[name="linetotal_${field.split("_").pop()}"]`);
    const limit = Date.now() + 30_000;
    while ((await line.inputValue()) !== total) {
      if (Date.now() > limit) throw new Error(`${field}=${value}: the line shows ${await line.inputValue()}, not ${total}`);
      await site.page.waitForTimeout(100);
    }
  };
  await setLine("cantidad_n1", "3", "72.56");
  await setLine("cantidad_n2", "7", "9.83");
  await setLine("cantidad_n3", "2", "27.94");
  await setLine("dtopor_n3", "10", "25.15");
  return form;
}

// Do something that saves: wait for the request that it sends, then for the text that the
// confirmation page shows. The text alone is not enough: a page can have it before the save.
export async function save(site, action, text, timeout = 30_000) {
  const before = site.responses.length;
  const sent = site.page.waitForResponse((response) => response.request().method() === "POST" && site.appPath(new URL(response.url())) !== null && !response.url().includes("probe.php"), { timeout }).catch(() => null);
  await action();
  const posted = await sent;
  let ui = "pass";
  try {
    await remote(site).locator("body").filter({ hasText: text }).waitFor({ timeout: posted ? timeout : 3_000 });
  } catch {
    ui = "fail";
  }
  const shown = await messages(site);
  return { ui, blank_page: shown.blank, alerts: shown.alerts, errors: shown.errors, crash: shown.crash, sent: Boolean(posted),
    responses: site.responses.slice(before).filter((entry) => !entry.path.includes("probe.php")) };
}
