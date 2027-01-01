// One performance round of the FacturaScripts Playground on one built arm:
//
//   node perf-round.mjs --arm <built arm directory> --port <port> --browser chromium|firefox|webkit --out <file.json>
//
// It starts the arm's own server on 127.0.0.1:<port>, runs the flow list once in a new browser
// context with an empty profile, stops the server and exits: 0 when the round was measured
// (a flow that failed in the application is a result), 1 when the harness itself broke.
//
//   cold-start   from the navigation to the first usable page of a site that installs itself
//   customer     a customer, through its form
//   product      three products with their prices, through their forms
//   invoice      a sales invoice of three lines with a discount and three VAT rates
//   reload       the same site again, from the database that the browser kept
//
// A time is taken with performance.now() around the calls that do the flow, from its first
// action to the state it waits for, which is looked for every 16 ms. What is read back from
// the database after a flow, to say whether it did its work, is outside its time.
//
// More, which the contract of a round does not ask for:
//
//   --trace <file>   with an arm built from a copy of the library that its own
//                    tests/workload/instrument.php instrumented (never an arm that is timed):
//                    keep the statements of the round. `statements` is their number.
//   --sizes          no round: print what the arm takes on disk and stop.
//
// It needs Node, the `playwright` package, the files next to it and the arm. PERF.md says more.
import { spawn } from "node:child_process";
import { existsSync, mkdirSync, readdirSync, readFileSync, statSync, writeFileSync } from "node:fs";
import { dirname, join, resolve } from "node:path";
import { parseArgs } from "node:util";
import { buildProbe, INVOICE, launch, openSite, probe, probeText, remote, storeNow } from "./lib.mjs";

const { values: options } = parseArgs({ options: {
  arm: { type: "string" }, port: { type: "string" }, browser: { type: "string", default: "chromium" }, out: { type: "string" },
  trace: { type: "string" }, sizes: { type: "boolean", default: false },
} });
if (!options.arm || (!options.sizes && (!options.port || !options.out))) {
  console.error("usage: perf-round.mjs --arm <built arm directory> --port <port> --browser chromium|firefox|webkit --out <file.json> [--trace <file>]\n       perf-round.mjs --arm <built arm directory> --sizes");
  process.exit(1);
}
const arm = resolve(options.arm);
const browserName = options.browser;

// What the server gives to the browser in a round: the smallest part of an arm that serves
// the site (see PERF.md). The other PHP versions of dist/ are not asked for.
const SERVED = ["index.html", "remote.html", "sw.js", "sw.bundle.js", "php-worker.js", "playground.config.json", "favicon.ico", "favicon-32x32.png", "logo.png",
  "scripts/dev-server.mjs", "src", "lib", "assets", "dist/php-worker.bundle.js"];
const SERVED_FROM_DIST = /^php_8_3-[A-Z0-9]+\.wasm$/u;
function bytesOf(path) {
  if (!existsSync(path)) return 0;
  const stats = statSync(path);
  if (!stats.isDirectory()) return stats.size;
  return readdirSync(path, { recursive: true, withFileTypes: true }).filter((entry) => entry.isFile()).reduce((sum, entry) => sum + statSync(join(entry.parentPath, entry.name)).size, 0);
}
function sizes() {
  const served = [...SERVED, ...readdirSync(join(arm, "dist")).filter((name) => SERVED_FROM_DIST.test(name)).sort().map((name) => `dist/${name}`)];
  const files = served.map((path) => ({ path, bytes: bytesOf(join(arm, path)) }));
  const archives = existsSync(join(arm, "assets/facturascripts")) ? readdirSync(join(arm, "assets/facturascripts")).filter((name) => name.endsWith(".tar.zst")) : [];
  // The library as it was put into the archive: only where the arm was built.
  const staged = join(arm, ".cache/build-facturascripts/stage/facturascripts/mysql-shim");
  const php = existsSync(staged) ? readdirSync(staged, { recursive: true, withFileTypes: true }).filter((entry) => entry.isFile() && entry.name.endsWith(".php")).map((entry) => join(entry.parentPath, entry.name)) : null;
  return {
    servedBytes: files.reduce((sum, file) => sum + file.bytes, 0), served: files,
    coreArchives: archives.map((name) => ({ file: `assets/facturascripts/${name}`, bytes: statSync(join(arm, "assets/facturascripts", name)).size })),
    bridgePhpFiles: php ? php.length : null, bridgePhpBytes: php ? php.reduce((sum, file) => sum + statSync(file).size, 0) : null,
    bridgeSource: existsSync(join(staged, "SOURCE.json")) ? JSON.parse(readFileSync(join(staged, "SOURCE.json"), "utf8")) : null,
  };
}
if (options.sizes) {
  console.log(JSON.stringify(sizes(), null, 1));
  process.exit(0);
}

const port = Number(options.port);
const base = `http://127.0.0.1:${port}`;
const began = performance.now();
const result = {
  app: "facturascripts", browser: browserName, browserVersion: null,
  bridge: { checksum: null, files: null },
  flows: [],
  statements: null,
  memory: { jsHeapPeakBytes: null, wasmMemoryBytes: null, note: "" },
  storage: { databaseBytes: null, note: "" },
  harness: { ok: false, error: null, seconds: 0 },
  extra: {},
};
const HARNESS_LIMIT = 900_000;
const FLOW_WAIT = 90_000;
const START_WAIT = 300_000;
const firstLine = (error) => String(error?.message ?? error).split("\n")[0].slice(0, 400);
class HarnessError extends Error {}

// ---- the server of the arm -------------------------------------------------------------
let server = null;
let serverLog = "";
const answers = async () => fetch(`${base}/`, { signal: AbortSignal.timeout(2_000) }).then((response) => response.ok, () => false);
async function startServer() {
  if (!existsSync(join(arm, "scripts/dev-server.mjs"))) throw new HarnessError(`not a built arm: ${options.arm} has no scripts/dev-server.mjs`);
  // A server that is already there could be another build: it is never measured.
  if (await answers()) throw new HarnessError(`something already answers on ${base}: this round starts its own server`);
  server = spawn(process.execPath, ["scripts/dev-server.mjs"], { cwd: arm, env: { ...process.env, PORT: String(port) }, stdio: ["ignore", "pipe", "pipe"] });
  server.stdout.on("data", (chunk) => { serverLog += chunk; });
  server.stderr.on("data", (chunk) => { serverLog += chunk; });
  const limit = performance.now() + 30_000;
  while (!(await answers())) {
    if (server.exitCode !== null) throw new HarnessError(`the server stopped at once (exit ${server.exitCode}): ${serverLog.trim().slice(-300)}`);
    if (performance.now() > limit) throw new HarnessError(`the server did not answer on ${base} in 30 s: ${serverLog.trim().slice(-300)}`);
    await new Promise((done) => setTimeout(done, 100));
  }
}
async function stopServer() {
  if (!server || server.exitCode !== null) return;
  const gone = new Promise((done) => server.once("exit", done));
  server.kill("SIGTERM");
  const timer = setTimeout(() => server.kill("SIGKILL"), 5_000);
  await gone;
  clearTimeout(timer);
}

// ---- memory of the PHP worker -----------------------------------------------------------
// Runs in the worker as soon as the browser has made it, before PHP is loaded: it notes each
// WebAssembly memory that a module exports or that grows (not holding it) and the highest
// length of its buffer. What a module imports is left alone: reading it made PHP's own
// loader report an error.
const WATCH_MEMORY = () => {
  if (globalThis.__roundMemory) return;
  const Memory = WebAssembly.Memory;
  const seen = [];
  const keep = (value) => {
    if (value instanceof Memory && !seen.some((entry) => entry.memory.deref() === value)) seen.push({ memory: new WeakRef(value), peak: 0 });
  };
  const measure = () => {
    for (const entry of seen) {
      const memory = entry.memory.deref();
      if (memory) entry.peak = Math.max(entry.peak, memory.buffer.byteLength);
    }
  };
  for (const name of ["instantiate", "instantiateStreaming"]) {
    const original = WebAssembly[name];
    if (typeof original !== "function") continue;
    WebAssembly[name] = function watched(...parameters) {
      return original.apply(WebAssembly, parameters).then((made) => {
        try {
          keep((made.instance ?? made).exports.memory);
          measure();
        } catch {
          // a module without a memory of its own
        }
        return made;
      });
    };
  }
  const grow = Memory.prototype.grow;
  Memory.prototype.grow = function watched(...pages) {
    const before = grow.apply(this, pages);
    keep(this);
    measure();
    return before;
  };
  setInterval(measure, 250);
  globalThis.__roundMemory = () => {
    measure();
    return seen.map((entry) => entry.peak);
  };
};
// One entry for each PHP worker of the round: a reload makes a new one.
const memory = { workers: [], heap: 0, heapSamples: 0, heapError: null, shellHeap: 0 };
const isPhp = (url) => /php-worker/u.test(url);
function watchWorkers(page) {
  page.on("worker", (worker) => {
    if (!isPhp(worker.url())) return;
    const entry = { worker, peaks: [], hooked: false, error: null };
    memory.workers.push(entry);
    worker.evaluate(WATCH_MEMORY).then(() => { entry.hooked = true; }, (error) => { entry.error = firstLine(error); });
  });
}
// Chromium does not give performance.memory to a worker: the heap of the PHP worker is asked
// for through the DevTools protocol, four times a second. Elsewhere there is nothing to ask.
let askHeap = () => {};
async function watchHeap(page) {
  if (browserName !== "chromium") return;
  try {
    const client = await page.context().newCDPSession(page);
    const sessions = new Set();
    let id = 0;
    client.on("Target.attachedToTarget", ({ sessionId, targetInfo }) => {
      if (targetInfo.type === "worker" && isPhp(targetInfo.url)) sessions.add(sessionId);
    });
    client.on("Target.detachedFromTarget", ({ sessionId }) => sessions.delete(sessionId));
    client.on("Target.receivedMessageFromTarget", ({ message }) => {
      const used = JSON.parse(message).result?.usedSize;
      if (typeof used !== "number") return;
      memory.heap = Math.max(memory.heap, used);
      memory.heapSamples += 1;
    });
    await client.send("Target.setAutoAttach", { autoAttach: true, waitForDebuggerOnStart: false, flatten: false });
    askHeap = () => {
      for (const sessionId of sessions) client.send("Target.sendMessageToTarget", { sessionId, message: JSON.stringify({ id: (id += 1), method: "Runtime.getHeapUsage" }) }).catch(() => {});
    };
    setInterval(askHeap, 250).unref();
  } catch (error) {
    memory.heapError = firstLine(error);
  }
}
async function sampleMemory(page) {
  askHeap();
  for (const entry of memory.workers) {
    const peaks = await entry.worker.evaluate(() => globalThis.__roundMemory?.() ?? null).catch(() => null);
    if (peaks) entry.peaks = peaks;
  }
  const shell = await page.evaluate(() => performance.memory?.usedJSHeapSize ?? null).catch(() => null);
  if (typeof shell === "number") memory.shellHeap = Math.max(memory.shellHeap, shell);
}

// ---- the round -------------------------------------------------------------------------
const STEPS = {
  customer: ["SELECT codcliente, nombre, cifnif FROM clientes ORDER BY codcliente"],
  products: ["SELECT p.referencia, p.descripcion, p.codimpuesto, p.precio, v.precio FROM productos p JOIN variantes v ON v.idproducto = p.idproducto WHERE p.referencia IN ('0001', '1', '01') ORDER BY p.idproducto"],
  // The invoice form finds a product by its bar code.
  barcodes: ["UPDATE variantes SET codbarras = referencia"],
  invoice: INVOICE.statements,
  rows: ["clientes", "productos", "variantes", "facturascli", "lineasfacturascli", "recibospagoscli", "asientos", "partidas"].map((table) => `SELECT COUNT(*) FROM ${table}`),
};
const EXPECTED = {
  customer: [[["1", "José Muñoz", "12345678Z"]]],
  products: [INVOICE.products.map(([reference, description, price, tax]) => [reference, description, tax, price, price])],
  invoice: INVOICE.expected("1"),
};
const same = (a, b) => JSON.stringify(a) === JSON.stringify(b);

let browser = null;
let site = null;
let crashed = false;
async function round() {
  await startServer();
  const probeZip = buildProbe(arm, "perf-round", STEPS);
  // Chromium and Firefox refuse every host but loopback by themselves; WebKit cannot, so
  // there each request goes through Playwright, which lets only loopback pass.
  browser = await launch(arm, browserName, ["--enable-precise-memory-info"]);
  browser.on("disconnected", () => { crashed = true; });
  result.browserVersion = browser.version();
  site = await openSite(browser, base, { intercept: browserName === "webkit" });
  const { page } = site;
  page.on("crash", () => { crashed = true; });
  const outside = new Set();
  page.on("requestfailed", (request) => {
    const url = new URL(request.url());
    if (url.protocol.startsWith("http") && !["127.0.0.1", "localhost"].includes(url.hostname)) outside.add(url.origin);
  });
  // What the server of the arm did not have: a copy of the arm that lacks a file shows here.
  const missing = new Set();
  page.on("response", (response) => {
    if (response.status() >= 400 && !/\/playground\//u.test(response.url())) missing.add(`${response.status()} ${new URL(response.url()).pathname}`);
  });
  watchWorkers(page);
  await watchHeap(page);

  // The application's frame. A reload of the shell makes a new one.
  let frame = null;
  const findFrame = async () => {
    const element = await page.frameLocator("#site-frame").locator("#remote-frame").elementHandle({ timeout: START_WAIT });
    frame = await element.contentFrame();
  };
  const until = (where, test, argument, timeout = FLOW_WAIT) => where.waitForFunction(test, argument, { polling: 16, timeout });
  // The shell is ready and the application shows a whole page. A start that the shell reports
  // as failed ends the wait at once.
  const usable = async () => {
    let waiting = true;
    const failed = (async () => {
      while (waiting) {
        const log = await page.locator("#log-panel").textContent({ timeout: 2_000 }).catch(() => "");
        const reason = /Failed to (?:install|activate) plugin[^\n]*|Plugin blueprint execution failed[^\n]*|Bootstrap failed[^\n]*|Failed to fetch [^\n]*/u.exec(log ?? "");
        if (reason) throw new Error(`the site did not start: ${reason[0].slice(0, 300)}`);
        await new Promise((done) => setTimeout(done, 1_000));
      }
    })();
    try {
      await Promise.race([failed, (async () => {
        await until(page, () => {
          const address = document.querySelector("#address-input");
          const runtime = document.querySelector("#runtime-id-value")?.textContent.trim() ?? "";
          return Boolean(address) && !address.disabled && runtime !== "" && runtime !== "-";
        }, null, START_WAIT);
        await findFrame();
        await until(frame, () => document.readyState === "complete" && document.querySelector("nav.navbar, .navbar") !== null, null, START_WAIT);
      })()]);
    } finally {
      waiting = false;
      failed.catch(() => {});
    }
  };
  const form = (selector) => remote(site).locator(selector);
  // A page of the application, through the address bar of the shell: its answer, and then
  // the new document, whole, with what the flow needs in it.
  const go = async (path, selector) => {
    const target = path.split("?")[0];
    const old = await frame.evaluate(() => performance.timeOrigin);
    const answered = page.waitForResponse((response) => {
      const scoped = /\/playground\/[^/]+\/[^/]+(\/[^?]*)/u.exec(new URL(response.url()).pathname);
      return Boolean(scoped) && scoped[1] === target && response.request().method() === "GET";
    }, { timeout: FLOW_WAIT });
    await page.locator("#address-input").fill(path);
    await page.locator("#address-input").press("Enter");
    await answered;
    await until(frame, ([was, wanted]) => performance.timeOrigin !== was && document.readyState === "complete" && document.querySelector(wanted) !== null, [old, selector]);
  };
  // Something that saves: its request, and then the new document, whole, with the text of
  // the confirmation.
  const saved = async (action, text) => {
    const old = await frame.evaluate(() => performance.timeOrigin);
    const posted = page.waitForResponse((response) => response.request().method() === "POST" && /\/playground\//u.test(response.url()) && !response.url().includes("probe.php"), { timeout: FLOW_WAIT });
    await action();
    const response = await posted;
    await until(frame, ([was, source]) => performance.timeOrigin !== was && document.readyState === "complete" && new RegExp(source, "u").test(document.body?.innerText ?? ""), [old, text.source]);
    return response;
  };

  const tracing = { on: false, parts: [] };
  const keepTrace = async () => {
    if (tracing.on) tracing.parts.push(await probeText(site, { trace: "1" }));
  };
  // One flow: its time if it reached its state, its error if it did not. `check` reads the
  // database afterwards, outside the time, and may still say that the flow failed.
  const flow = async (name, body, check = null) => {
    if (tracing.on) await probe(site, { mark: name });
    if (frame) await findFrame();
    const entry = { name, ok: true, ms: 0 };
    const started = performance.now();
    try {
      await body();
      entry.ms = Math.round((performance.now() - started) * 10) / 10;
    } catch (error) {
      if (crashed || !browser.isConnected() || page.isClosed()) throw new HarnessError(`the browser stopped during ${name}: ${firstLine(error)}`);
      delete entry.ms;
      Object.assign(entry, { ok: false, error: firstLine(error) });
    }
    result.flows.push(entry);
    await sampleMemory(page);
    if (entry.ok && check) {
      const wrong = await check().catch((error) => `the database could not be read: ${firstLine(error)}`);
      if (wrong) {
        delete entry.ms;
        Object.assign(entry, { ok: false, error: wrong });
      }
    }
    console.error(`${name}: ${entry.ok ? `${entry.ms} ms` : `FAILED ${entry.error}`}`);
    return entry;
  };
  const stored = (step) => async () => {
    const rows = (await probe(site, { step })).answers;
    return same(rows, EXPECTED[step]) ? null : `the database does not have what the flow saved: ${JSON.stringify(rows).slice(0, 300)}`;
  };

  const payload = Buffer.from(JSON.stringify({ landingPage: "/", plugins: [new URL(probeZip, base).href] })).toString("base64url");
  const started = await flow("cold-start", async () => {
    await page.goto(`/?blueprint=${payload}`, { waitUntil: "commit", timeout: START_WAIT });
    await usable();
  });
  if (started.ok) {
    // Which library answers, as the fixture plugin sees it from inside the site.
    const seen = await probe(site, {});
    result.bridge = { checksum: seen.library?.sha256 ?? null, files: seen.library?.php_files ?? null };
    Object.assign(result.extra, { php: seen.php ?? null, sqlite: seen.library?.sqlite ?? null, serverInfo: seen.library?.server_info ?? null, sourceJson: seen.library?.source ?? null,
      checksumIsTheOneOfSourceJson: seen.library ? seen.library.sha256 === seen.library.source?.sha256 : null });
    tracing.on = !(await probeText(site, { trace: "1" })).startsWith('{"trace":null');

    await flow("customer", async () => {
      await go("/EditCliente", '#formEditCliente input[name="nombre"]');
      await form("#formEditCliente").locator('input[name="nombre"]').fill("José Muñoz");
      await form("#formEditCliente").locator('input[name="cifnif"]').fill("12345678Z");
      await saved(() => form("#formEditCliente").locator('input[name="nombre"]').press("Enter"), /Registro actualizado correctamente/u);
    }, stored("customer"));

    await flow("product", async () => {
      for (const [reference, description, price, tax] of INVOICE.products) {
        await go("/EditProducto", '#formEditProducto input[name="referencia"]');
        const product = form("#formEditProducto");
        await product.locator('input[name="referencia"]').fill(reference);
        await product.locator('textarea[name="descripcion"]').fill(description);
        await product.locator('select[name="codimpuesto"]').selectOption(tax);
        await product.locator('input[name="ventasinstock"]').check();
        const created = await saved(() => product.locator('input[name="referencia"]').press("Enter"), /Registro actualizado correctamente/u);
        const code = /code=(\d+)/u.exec(created.headers().refresh ?? created.headers().location ?? "")?.[1];
        if (!code) throw new Error(`the answer to the new product ${reference} does not say its code`);
        // The price belongs to the variant, on the second tab of the same page.
        await go(`/EditProducto?code=${code}&activetab=EditVariante`, '#formEditVariante0 input[name="precio"]');
        const variant = form("#formEditVariante0");
        await variant.locator('input[name="precio"]').fill(price, { force: true });
        await saved(() => variant.locator('button[type="submit"]').click({ force: true }), /Registro actualizado correctamente/u);
      }
    }, stored("products"));
    await probe(site, { step: "barcodes" });

    await flow("invoice", async () => {
      await go("/EditFacturaCliente?codcliente=1", 'form[name="salesForm"] input[name="fastli"]');
      const sales = form('form[name="salesForm"]');
      for (const [index, [code]] of INVOICE.products.entries()) {
        await sales.locator('input[name="fastli"]').fill(code);
        await sales.locator('input[name="fastli"]').press("Enter");
        await until(frame, (lines) => document.querySelectorAll('form[name="salesForm"] input[name^="cantidad_"]').length > lines, index);
      }
      // The server draws the lines again after each change: the amount with taxes tells that it has.
      const setLine = async (field, value, total) => {
        await sales.locator(`input[name="${field}"]`).fill("");
        await sales.locator(`input[name="${field}"]`).pressSequentially(value);
        await until(frame, ([name, wanted]) => document.querySelector(`form[name="salesForm"] input[name="${name}"]`)?.value === wanted, [`linetotal_${field.split("_").pop()}`, total]);
      };
      await setLine("cantidad_n1", "3", "72.56");
      await setLine("cantidad_n2", "7", "9.83");
      await setLine("cantidad_n3", "2", "27.94");
      await setLine("dtopor_n3", "10", "25.15");
      await saved(() => sales.getByRole("button", { name: "Guardar" }).last().click(), /F\d{4}A1/u);
    }, stored("invoice"));

    // What the browser keeps is written before the visit ends, as when a user leaves the page.
    await storeNow(site);
    await keepTrace();
    await flow("reload", async () => {
      await page.reload({ waitUntil: "commit", timeout: START_WAIT });
      await usable();
    }, async () => {
      await keepTrace();
      for (const step of ["customer", "products", "invoice"]) {
        const wrong = await stored(step)();
        if (wrong) return `after the reload, ${wrong}`;
      }
      return null;
    });

    const after = await probe(site, { step: "rows" });
    result.storage.databaseBytes = after.database?.bytes ?? null;
    result.storage.note = after.database ? `size of ${after.database.file} as PHP has it after the reload, which is the copy that the browser kept (${after.database.pages} pages of ${after.database.page_bytes} bytes)`
      : "the fixture plugin did not answer after the reload";
    Object.assign(result.extra, { rows: Object.fromEntries(STEPS.rows.map((sql, index) => [sql.split(" ").pop(), Number(after.answers?.[index]?.[0]?.[0])])),
      databaseOtherFiles: after.database?.other_files ?? null, libraryAfterReload: after.library?.sha256 ?? null });
    if (tracing.on) {
      const trace = tracing.parts.join("");
      result.statements = trace.split("\n").filter(Boolean).length;
      result.extra.statementsNote = "counted by an instrumented copy of the library, from the navigation to the usable page after the reload; it includes the few statements with which the harness reads the database back";
      if (options.trace) {
        mkdirSync(dirname(resolve(options.trace)), { recursive: true });
        writeFileSync(resolve(options.trace), trace);
      }
    } else result.extra.statementsNote = "the library does not count statements from one request to the next: only an arm built from an instrumented copy can (see PERF.md)";
  } else for (const name of ["customer", "product", "invoice", "reload"]) result.flows.push({ name, ok: false, error: "not run: the site did not start" });

  await sampleMemory(page);
  // The memory of PHP is the largest one of a worker; the workers of a round follow each other.
  const peaks = memory.workers.map((entry) => Math.max(0, ...entry.peaks));
  const seen = memory.workers.some((entry) => entry.peaks.length > 0);
  result.memory.wasmMemoryBytes = seen ? Math.max(...peaks) : null;
  result.memory.jsHeapPeakBytes = memory.heapSamples ? memory.heap : null;
  const late = memory.workers.find((entry) => entry.error)?.error;
  result.memory.note = [
    seen ? `WebAssembly memory of the PHP worker: highest length of the buffer of its largest WebAssembly.Memory, read in the worker at each growth and every 250 ms (${memory.workers.length} PHP worker(s) in the round, one after the other; the figure is the highest of them)`
      : `WebAssembly memory: not available in this browser (the harness could see no WebAssembly.Memory in ${memory.workers.length} PHP worker(s)${late ? `: ${late}` : ""})`,
    memory.heapSamples ? `JS heap of the PHP worker: highest usedSize of Runtime.getHeapUsage, asked through the DevTools protocol every 250 ms and after each flow (${memory.heapSamples} readings); performance.memory does not exist in a worker`
      : `JS heap of the PHP worker: not available in this browser (${browserName === "chromium" ? memory.heapError ?? "the DevTools protocol gave no reading" : "performance.memory does not exist in a worker and there is no DevTools protocol to ask"})`,
  ].join(". ");
  Object.assign(result.extra, { wasmMemoriesOfEachWorker: memory.workers.map((entry) => entry.peaks), shellJsHeapPeakBytes: memory.shellHeap || null });
  Object.assign(result.extra, { applicationPages: site.responses.length, network: site.network === "open" ? "open" : site.intercepted ? "loopback only, by Playwright" : "loopback only, by the browser",
    refusedHosts: [...new Set([...outside, ...site.blocked.map((entry) => new URL(entry.split(" ")[1]).origin)])].sort(), notServed: [...missing].sort(), pageErrors: [...new Set(site.pageErrors)].slice(0, 10) });
}

let timer = null;
try {
  await Promise.race([round(), new Promise((_, reject) => { timer = setTimeout(() => reject(new HarnessError(`harness timeout: the round did not end in ${HARNESS_LIMIT / 1000} s`)), HARNESS_LIMIT); })]);
  result.harness.ok = true;
} catch (error) {
  result.harness.error = error instanceof HarnessError || crashed ? firstLine(error) : `harness error: ${firstLine(error)}`;
} finally {
  clearTimeout(timer);
  await browser?.close().catch(() => {});
  await stopServer().catch(() => {});
  result.harness.seconds = Math.round((performance.now() - began) / 100) / 10;
  mkdirSync(dirname(resolve(options.out)), { recursive: true });
  writeFileSync(resolve(options.out), `${JSON.stringify(result, null, 1)}\n`);
}
console.log(`${options.out}: ${result.harness.ok ? `${result.flows.filter((entry) => entry.ok).length}/${result.flows.length} flows timed` : `HARNESS ${result.harness.error}`} in ${result.harness.seconds} s`);
process.exit(result.harness.ok ? 0 : 1);
