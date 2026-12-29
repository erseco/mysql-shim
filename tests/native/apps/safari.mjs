// Real Safari, one isolated automation window per case. Emit only checked facts.
import assert from "node:assert/strict";
import { execFileSync, spawn } from "node:child_process";
import { createHash } from "node:crypto";
import { once } from "node:events";
import { mkdirSync, mkdtempSync, readFileSync, realpathSync, rmSync, writeFileSync } from "node:fs";
import { createServer } from "node:http";
import { tmpdir } from "node:os";
import { dirname, extname, isAbsolute, join } from "node:path";
import { setTimeout as delay } from "node:timers/promises";
import { verifyRecovery } from "./stage.mjs";

const releases = new Map([
  ["omeka-s/4.3.0", "4.3.0"], ["facturascripts/2026.85", "2026.85"],
  ["moodle/4.5", "4.5.17+ (Build: 20261215)"], ["moodle/5.3", "5.3.2+ (Build: 20261215)"],
]);
const cases = [...releases.keys()].flatMap(key => [key + "/main", key + "/async"]);
const portable = [...releases.keys()].flatMap(key => [key + "/p1", key + "/p2"]);
const recoveryIds = new Set(["omeka-s/4.3.0/portable-guard-export", "omeka-s/4.3.0/allportable-export", "omeka-s/4.3.0/p1-export"]);
const hash = data => createHash("sha256").update(data).digest("hex");
const loopback = "127.0.0.1";
const mime = {
  ".js": "application/javascript", ".mjs": "application/javascript", ".css": "text/css", ".html": "text/html",
  ".json": "application/json", ".wasm": "application/wasm", ".zip": "application/zip", ".ico": "image/x-icon",
  ".svg": "image/svg+xml", ".png": "image/png", ".jpg": "image/jpeg", ".woff2": "font/woff2",
};

// Include only the staged test module, with a fixed SQL allowlist for FacturaScripts.
// The scratch directory is never a server root. Destroy it before opening Safari.
function archive(read, omeka) {
  const temp = mkdtempSync(join(tmpdir(), "shim-probe-"));
  try {
    const module = join(temp, "MysqlShimProbe");
    const files = omeka ? ["Module.php", "probe.php", "config/module.ini"] : ["facturascripts.ini", "probe.php"];
    for (const file of files) {
      mkdirSync(dirname(join(module, file)), { recursive: true });
      writeFileSync(join(module, file), read("tests/e2e/fixtures/MysqlShimProbe/" + file));
    }
    if (!omeka) writeFileSync(join(module, "statements.json"), JSON.stringify({
      library: ["SELECT nombre FROM clientes"], persistedCodes: ["SELECT codbarras FROM variantes"],
      barcodes: ["UPDATE variantes SET codbarras = referencia"],
    }));
    execFileSync("/usr/bin/zip", ["-qr", "MysqlShimProbe.zip", "MysqlShimProbe"], {
      cwd: temp, stdio: "ignore", env: { TZ: "UTC" },
    });
    return readFileSync(join(temp, "MysqlShimProbe.zip"));
  } finally {
    rmSync(temp, { recursive: true, force: true });
  }
}

function blueprint(app, version, source, spec, probe) {
  if (app === "omeka-s") return {
    settings: { version_notifications: "0" }, modules: [{ name: "MysqlShimProbe", source }],
    "x-playground": { landingPage: "/admin/module" },
  };
  if (app === "facturascripts") {
    const product = (referencia, descripcion, precio, codimpuesto) =>
      ({ referencia, descripcion, precio, codimpuesto, ventasinstock: true });
    return { landingPage: "/ListCliente", plugins: [source], seed: {
      suppliers: [], customers: [{ codcliente: "000001", nombre: "José Muñoz", cifnif: "12345678Z" }],
      products: [product("0001", "Café molido", 19.99, "IVA21"), product("1", "Pan", 1.35, "IVA4"), product("01", "Queso", 12.7, "IVA10")],
    } };
  }
  const students = [["zoido", "Andrés", "Zoido"], ["nunez", "María", "Núñez"], ["avila", "Ñandú", "Ávila"],
    ["munoz", "José Ángel", "Muñoz Peña"], ["garcia", "Ana", "García"]];
  const password = spec.toString().match(/password: "([^"]+)"/)[1];
  return { landingPage: "/my/", steps: [
    { step: "installMoodle", options: { siteName: "Shim E2E" } }, { step: "login", username: "admin" },
    { step: "createUsers", users: students.map(([username, firstname, lastname]) =>
      ({ username, firstname, lastname, password, email: username + "@example.com" })) },
    { step: "createCourse", fullname: "Álgebra", shortname: "SHIM" },
    { step: "enrolUsers", enrolments: students.map(([username]) => ({ username, course: "SHIM", role: "student" })) },
    { step: "writeFile", path: "/www/moodle" + (version === "4.5" ? "" : "/public") + "/shimprobe.php", data: probe.toString() },
  ] };
}

async function listen(server) {
  server.listen(0, loopback);
  await once(server, "listening");
  return server.address().port;
}

async function fixture(stages, row, run) {
  const [app, version, label] = row.id.split("/");
  const recovery = recoveryIds.has(row.id);
  const nd = label === "async", moodle = app === "moodle", omeka = app === "omeka-s";
  const dir = realpathSync(join(stages, row.id));
  assert(dir.startsWith(stages + "/"));
  const read = relative => {
    const path = realpathSync(join(dir, relative));
    assert(path.startsWith(dir + "/"));
    return readFileSync(path);
  };
  const meta = JSON.parse(read("bridge.json"));
  assert.equal(meta.app, app);
  assert.equal(meta.mode, "normal");
  assert(meta.instrumented === false && !meta.extension);
  if (label === "p2") {
    assert.equal(meta.expressions_revision, "a120913ec9a9e67216e28ea07350f9afc2293932");
    row.expressions_sha = meta.expressions_revision;
  } else assert(!meta.expressions_revision);
  assert.equal(meta.release, releases.get(app + "/" + version));
  assert.equal(meta.label, nd ? "static-asyncify" : label.replace(/-export$/u, ""));
  assert.equal(meta.backend, nd ? "mysqlnd-both" : "portable");
  assert.equal(meta.runtime, app === "facturascripts" ? "3.1.72" : "3.1.71");
  for (const sha of [meta.revision, meta.library_revision]) assert.match(sha, /^[a-f0-9]{40}$/);
  assert.equal(meta.installed_sha256, meta.override_sha256);
  assert.match(meta.installed_sha256, /^[a-f0-9]{64}$/);
  const checked = (file, expected) => {
    const data = read(file);
    assert.equal(hash(data), expected);
    return data;
  };
  const spec = checked("tests/e2e/mysql-shim.spec.mjs", meta.spec_sha256);
  let probe = checked("tests/e2e/" + (moodle ? "mysql-shim-probe.php" : "fixtures/MysqlShimProbe/probe.php"), meta.probe_sha256);
  let worker = checked("dist/php-worker.bundle.js", meta.worker_sha256).toString();
  const icu = readFileSync(join(dir, "node_modules/@php-wasm/web/shared/icu.dat"));
  assert.equal(hash(icu), "dc778b9ffe18ed319ad3fb70754f80e51cf7b6dbfff38fc0c0a5f27bb5463dad");
  const cdns = ["https://unpkg.com"];
  if (moodle || omeka) {
    cdns.push("https://cdn.jsdelivr.net/npm");
    assert(worker.includes("sha256-" + Buffer.from(hash(icu), "hex").toString("base64")));
  }
  for (const cdn of cdns) {
    const asset = cdn + "/@php-wasm/web@" + meta.runtime + "/shared/icu.dat";
    assert.equal(worker.split(asset).length, 2);
    worker = worker.replace(asset, "/dist/pinned-icu.dat");
  }
  const wasm = nd ? "/dist/asyncify/8_3_37/php_8_3.wasm" : "/dist/php_8_3-5HWO3D4F.wasm";
  const expected = nd ? meta.static.wasm.sha256 : "90d7ba00ddd53b26cb4e0c01e71f9dcc8d6ffe430352dca5d87a9f5c6123a00c";
  const intl = /\bwithIntl:\s*true/.test(read("src/runtime/php-loader.js").toString());
  assert.equal(intl, moodle || omeka);
  const assets = new Map([
    ["/dist/php-worker.bundle.js", Buffer.from(worker)],
    [wasm, checked(wasm.slice(1), expected)],
  ]);
  if (intl) assets.set("/dist/pinned-icu.dat", icu);
  if (nd) assets.set("/dist/asyncify/php_8_3.js", checked("dist/asyncify/php_8_3.js", meta.static.glue.sha256));
  const zip = "/dist/MysqlShimProbe.zip";
  if (recovery) {
    verifyRecovery(meta);
    const inputs = readFileSync(new URL("./inputs.json", import.meta.url));
    assert.equal(hash(inputs), meta.plugins.inputs_sha256);
    for (const name of ["Common.zip", "EasyAdmin.zip"]) {
      const file = "dist/local-inputs/" + name;
      assets.set("/" + file, checked(file, JSON.parse(inputs).find(([key]) => key === name)[2]));
    }
    const test = readFileSync(new URL("./restore.inc", import.meta.url), "utf8");
    const header = "header('Content-Type: application/json');";
    assert.equal(probe.toString().split(header).length, 2);
    probe = Buffer.from(probe.toString().replace(header, () => test.replace("INSTALLED_SHA", meta.installed_sha256) + "\n" + header));
    row.inputs_sha256 = hash(inputs);
    row.recovery_sha256 = hash(test);
  }
  if (!moodle) assets.set(zip, archive(file => file.endsWith("/probe.php") ? probe : read(file), omeka));
  Object.assign(row, {
    release: meta.release, backend: meta.backend, application_sha: meta.revision, library_sha: meta.library_revision,
    installed_sha256: meta.installed_sha256, stage_worker_sha256: meta.worker_sha256, local_worker_sha256: hash(worker),
    spec_sha256: hash(spec), probe_sha256: hash(probe), icu_sha256: intl ? hash(icu) : null, runtime: meta.runtime,
  });

  // No external proxy. The staged FacturaScripts routes even its same-origin ZIP through this endpoint.
  let origin, foreignWasm = false;
  const received = new Set(), payloads = new Set();
  const server = createServer((req, res) => {
    try {
      assert(origin && req.headers.host === new URL(origin).host && ["GET", "HEAD"].includes(req.method));
      const target = new URL(req.url, origin);
      assert.equal(target.origin, origin);
      let path = decodeURIComponent(target.pathname);
      if (path === "/__addon_proxy__" && recovery) {
        const name = target.searchParams.get("url")?.split("/").pop();
        if (["s_module.json", "s_theme.json"].includes(name)) return res.end("[]");
        if (["omeka_s_modules.csv", "omeka_s_themes.csv", "omeka_s_selections.csv"].includes(name)) return res.end("name,url\n");
        throw new Error("Offline fixture");
      }
      if (path === "/__addon_proxy__") {
        assert(app === "facturascripts" && target.searchParams.get("url") === origin + zip);
        path = zip;
      }
      if (path === "/") path = "/index.html";
      assert(!path.split("/").some(part => part.startsWith(".")));
      assert(!path.startsWith("/dist/e2e/") && path !== "/dist/bridge-blueprint.json");
      assert(/^\/(?:assets\/|dist\/|lib\/|vendor\/|src\/|php\/|[\w.-]+\.(?:js|html|json|png|ico|svg)$)/.test(path));
      if (path.endsWith(".wasm") && path !== wasm) foreignWasm = true;
      const data = assets.get(path) ?? read(path.slice(1));
      if (assets.has(path) && req.method === "GET") received.add(path);
      if (req.method === "GET" && /\.(?:wasm|so)$/u.test(path)) payloads.add(data.length);
      res.writeHead(200, {
        "Content-Type": mime[extname(path)] ?? "application/octet-stream", "Content-Length": data.length,
        "Cache-Control": "no-store",
        "Content-Security-Policy": "default-src 'self' blob: data: 'unsafe-inline' 'unsafe-eval'; connect-src 'self' blob: data:; form-action 'self'; base-uri 'self'",
      }).end(req.method === "HEAD" ? undefined : data);
    } catch { res.writeHead(404).end(); }
  });
  try {
    origin = "http://" + loopback + ":" + await listen(server);
    const config = blueprint(app, version, origin + zip, spec, probe);
    if (recovery) config.modules.unshift(...["Common", "EasyAdmin"].map(name =>
      ({ name, source: origin + "/dist/local-inputs/" + name + ".zip" })));
    const payload = Buffer.from(JSON.stringify(config));
    if (moodle) assets.set("/dist/safari-fixture.json", payload);
    const url = origin + (moodle ? "/?moodle=" + version + "&db=mysql&blueprint-url=/dist/safari-fixture.json"
      : "/?blueprint=" + payload.toString("base64url"));
    await run({ origin, url, nd, app });
    assert(received.size === assets.size && !foreignWasm);
    // sizes.mjs requires a unique local artifact for each binary length.
    row.payloads = [...payloads].sort((a, b) => a - b);
    assert(row.payloads.includes(meta.static?.wasm.bytes ?? assets.get(wasm).length));
    row.wasm_sha256 = expected;
    row.mode = nd ? "static-asyncify" : "stock-asyncify";
  } finally {
    if (received.size !== assets.size) row.missing_assets = [...assets.keys()].filter(key => !received.has(key)).map(key => extname(key).slice(1));
    server.close();
    server.closeAllConnections();
  }
}

// Start a new SafariDriver process. Never enable automation or attach to another session.
async function safari(row, run) {
  row.phase = "safaridriver";
  assert.equal(process.platform, "darwin");
  const socket = createServer();
  const port = await listen(socket);
  await new Promise(resolve => socket.close(resolve));
  const root = "http://" + loopback + ":" + port;
  const driver = spawn("/usr/bin/safaridriver", ["-p", String(port)], { stdio: "ignore" });
  let session = "", unavailable = false;
  driver.on("error", () => { unavailable = true; });
  async function send(command, payload) {
    const response = await fetch(root + session + command, {
      method: "POST", redirect: "error", signal: AbortSignal.timeout(160000),
      headers: { "Content-Type": "application/json" }, body: JSON.stringify(payload),
    });
    assert(response.ok);
    return (await response.json()).value;
  }
  try {
    let ready = false;
    for (let i = 0; i < 50 && !unavailable && driver.exitCode === null; i++) {
      ready = await fetch(root + "/status", { redirect: "error", signal: AbortSignal.timeout(1000) }).then(r => r.ok, () => false);
      if (ready) break;
      await delay(100);
    }
    assert(ready && driver.pid && driver.exitCode === null);
    const { sessionId, capabilities } = await send("/session", { capabilities: { alwaysMatch: { browserName: "safari" } } });
    session = "/session/" + encodeURIComponent(sessionId);
    assert.equal(capabilities.browserName.toLowerCase(), "safari");
    assert.match(capabilities.browserVersion, /^\d+(?:\.\d+)*$/);
    row.safari = capabilities.browserVersion;
    await send("/timeouts", { script: 120000, pageLoad: 120000 });
    await run(send);
  } finally {
    try {
      if (session) assert((await fetch(root + session, {
        method: "DELETE", redirect: "error", signal: AbortSignal.timeout(5000),
      })).ok);
    } finally {
      if (driver.pid && driver.exitCode === null) driver.kill();
    }
  }
}

// Executed only in the isolated local Playground. Return no HTML, logs or browser state.
function browser({ action, path, app, origin }, done) {
  (async () => {
    if (location.origin !== origin) throw Error();
    const host = document.querySelector("#site-frame")?.contentWindow;
    const frame = host?.document.querySelector("#remote-frame");
    const scoped = frame?.src && new URL(frame.src).pathname.match(/^.*\/playground\/[^/]+\/[^/]+/u)?.[0];
    const flushes = (document.querySelector("#log-panel")?.textContent ?? "").split("Persistence journal flushed").length;
    const moodle = app === "moodle", omeka = app === "omeka-s";
    function dashboard(body) {
      return !!body && (moodle ? body.id === "page-my-index" : omeka ? !!body.querySelector("#dashboard")
        : /Playground|Empresa/u.test(body.querySelector("h1.h4 span.ms-2")?.textContent ?? ""));
    }
    if (action === "status") {
      const body = frame?.contentDocument?.body;
      const ready = !!(scoped && body && host.navigator.serviceWorker.controller && !body.querySelector('input[type="password"]')
        && document.querySelector("#address-input")?.disabled === false && document.querySelector("#runtime-id-value")?.textContent !== "-");
      const landing = ready && (moodle ? dashboard(body) : omeka ? body.textContent.includes("MySQL Shim Probe")
        : !!body.querySelector("#formListCliente")?.textContent.includes("José Muñoz"));
      const login = !!body?.querySelector('#password') && !!body?.querySelector('#email');
      const item = body?.querySelector(".resource-name")?.textContent.trim() === "Árbol España Κρήτη العربية";
      return { landing, dashboard: ready && dashboard(body), flushes, ready, login, item };
    }
    if (!scoped || !host.navigator.serviceWorker.controller) throw Error();
    if (action === "go") {
      document.querySelector("#address-input").value = path;
      document.querySelector("#address-form").requestSubmit();
      return true;
    }
    if (action === "flush") {
      host.postMessage({ kind: "flush-persistence" }, origin);
      return flushes;
    }
    if (action === "login") {
      const { admin } = await (await fetch("/playground.config.json")).json();
      const login = frame.contentDocument;
      login.querySelector("#email").value = admin.email;
      login.querySelector("#password").value = admin.password;
      login.querySelector('[name="submit"]').click();
      return true;
    }
    const recovery = action === "recover";
    const target = new URL(scoped + (recovery ? "/modules/MysqlShimProbe/probe.php" : path), origin);
    if (target.origin !== origin) throw Error();
    const response = await host.fetch(target.href, recovery ? {
      method: "POST", cache: "no-store", body: new host.URLSearchParams(path === "export"
        ? { mapping: "export" } : { recovery: path }),
    } : { cache: "no-store" });
    if (!response.ok || (response.url && new URL(response.url).origin !== origin)) throw Error();
    if (action === "dashboard") {
      const dom = new DOMParser().parseFromString(await response.text(), "text/html");
      return dashboard(dom.body) && !dom.querySelector("form#login");
    }
    return response.json();
  })().then(data => done(JSON.stringify(data)), () => done(null));
}

async function exercise(row, { origin, url, nd, app }, send) {
  const moodle = app === "moodle", omeka = app === "omeka-s";
  const exec = async (action, path = "") => {
    const body = await send("/execute/async", { args: [{ action, path, app, origin }], script: "(" + browser.toString() + ")(...arguments)" });
    assert(body);
    return JSON.parse(body);
  };
  const wait = async match => {
    for (let i = 0; i < 220; i++) {
      const state = await exec("status");
      if (match(state)) return;
      if (i === 219) row.shell_ready = !!state.ready;
      await delay(500);
    }
    assert.fail();
  };
  const dashboard = async () => {
    const path = moodle ? "/my/" : omeka ? "/admin" : "/Dashboard";
    if (!moodle) await exec("go", path);
    await wait(s => s.dashboard);
    assert.equal(await exec("dashboard", path), true);
    if (!moodle) {
      await exec("go", omeka ? "/admin/module" : "/ListCliente");
      await wait(s => s.landing);
    }
  };
  row.probe_statements = {};
  const probe = async (key, params, phase) => {
    const path = moodle ? "/shimprobe.php?" + new URLSearchParams(params) : omeka
      ? "/modules/MysqlShimProbe/probe.php?" + new URLSearchParams({ statements: JSON.stringify(params) })
      : "/Plugins/MysqlShimProbe/probe.php?step=" + params;
    const { driver, library, answers } = phase ? await exec("recover", phase) : await exec("probe", path);
    assert.equal(library.sha256, row.installed_sha256);
    assert.equal(library.source.sha256, library.sha256);
    const d = library.diagnostics, modules = d.database.modules;
    assert.equal(d.php, "8.3.37");
    assert.equal(d.sqlite, "3.51.0");
    assert.equal(d.native, null);
    assert(d.database.database_bytes > 0 && Number.isSafeInteger(library.statements) && library.statements > 0);
    assert.equal(Object.values(d.statements).reduce((a, b) => a + b, 0), library.statements);
    if (nd) {
      assert.deepEqual(d.driver, { name: "mysqlnd_bridge", version: "0.1.0-dev" });
      assert.deepEqual(modules, { mysqlnd_bridge: "0.1.0-dev", mysqli: d.php, pdo_mysql: d.php, mysqlnd: "mysqlnd " + d.php });
    } else assert(!d.driver && Object.keys(modules).length === 0);
    if (moodle) assert.equal(driver, nd ? "mysqli_native_moodle_database" : "mysqli_sqlite_moodle_database");
    else if (omeka) assert.equal(driver, nd ? "Doctrine\\DBAL\\Driver\\PDO\\MySQL\\Driver" : "MysqlSqliteBridge\\Doctrine\\Dbal2\\Driver");
    else assert.equal(driver, undefined); // FacturaScripts verifies its actual connection inside the fixture.
    row.driver = driver ?? (nd ? "mysqli" : "MysqlSqliteBridge\\Mysqli\\Connection");
    row.plugin = d.driver?.version ?? null;
    row.php = d.php;
    row.sqlite = d.sqlite;
    row.probe_statements[key] = library.statements;
    return answers;
  };

  const enrollment = "SELECT COUNT(DISTINCT ue.userid) FROM {user_enrolments} ue JOIN {enrol} e ON e.id = ue.enrolid";
  const sql = JSON.stringify([
    "SELECT u.username, a.state, a.sumgrades, g.grade FROM {quiz_attempts} a JOIN {quiz_grades} g ON g.quiz=a.quiz AND g.userid=a.userid JOIN {user} u ON u.id=a.userid",
    "SELECT q.name, q.qtype, v.version FROM {question} q JOIN {question_versions} v ON v.questionid=q.id JOIN {question_bank_entries} e ON e.id=v.questionbankentryid WHERE q.name='Sum check'",
    "SELECT filename, filesize FROM {files} WHERE component='mod_quiz' AND filearea='intro' AND filename='sum.txt'",
  ]);
  const grades = [[["avila", "finished", 1, 10]], [["Sum check", "truefalse", 1]], [["sum.txt", 5]]];
  const stored = "SELECT label FROM mysql_shim_probe WHERE id = 1";
  const codes = ["0001", "01", "1", ...Array.from({ length: 9 }, (_, i) => "CONTA" + (621 + i))];
  for (const reopen of [false, true]) {
    row.phase = reopen ? "reload" : "authenticated_landing";
    if (reopen) await send("/refresh", {});
    else await send("/url", { url });
    await wait(s => s.landing);
    row.phase = reopen ? "reopened_dashboard" : "dashboard";
    await dashboard();
    row.phase = reopen ? "reopened_backend" : "active_backend_and_read";
    const key = reopen ? "reopened" : "initial";
    if (moodle) assert.deepEqual(await probe(key, { sql: JSON.stringify([enrollment]) }), [[[5]]]);
    else if (omeka) assert.deepEqual(await probe(key, ["SELECT COUNT(*) FROM mysql_shim_probe"]), [[[3]]]);
    else assert.deepEqual(await probe(key, "library"), [[["José Muñoz"]]]);
    if (!reopen) {
      row.phase = "write";
      if (moodle) assert.deepEqual(await probe("write", { do: "quiz", sql }), grades);
      else if (omeka) assert.deepEqual(await probe("write", ["UPDATE mysql_shim_probe SET label = 'Niño Málaga' WHERE id = 1", stored]), [1, [["Niño Málaga"]]]);
      else assert.deepEqual(await probe("write", "barcodes"), [12]);
    }
    row.phase = reopen ? "persisted_write" : "read_back";
    const read = reopen ? "persisted" : "stored";
    if (moodle) assert.deepEqual(await probe(read, { sql }), grades);
    else if (omeka) assert.deepEqual(await probe(read, [stored]), [[["Niño Málaga"]]]);
    else assert.deepEqual((await probe(read, "persistedCodes"))[0].flat().sort(), codes);
    if (recoveryIds.has(row.id)) {
      const retrieve = async phase => {
        row.phase = phase;
        const [facts] = await probe(key + "_" + phase, [], phase);
        const expected = { phase, php: row.php, sqlite: row.sqlite, tables: 32, compared: 29, rows: 416, foreignKeyColumns: 49 };
        if (phase === "backup") Object.assign(expected, { pulls: 2, statements: 111 });
        assert.deepEqual(facts, expected);
        if (phase === "backup") row.recovery = facts;
      };
      await retrieve(reopen ? "select-copy" : "backup");
      row.phase = "login";
      await exec("go", "/login");
      await wait(s => s.login);
      await exec("login");
      await wait(s => s.dashboard);
      row.logins = (row.logins ?? 0) + 1;
      await retrieve("verify");
      row.phase = "item";
      await exec("go", "/admin/item");
      await wait(s => s.item);
      if (reopen) {
        row.phase = "writer";
        const writer = await probe("export", [], "export");
        assert.deepEqual(writer, [{ insert: true, finished: true, rows: 20000, batches: 40,
          firstBatchPulls: 500, pulls: 20001 }]);
        row.writer = writer[0];
      }
      await exec("go", "/admin/module");
      await wait(s => s.landing);
      row.reload = reopen;
    }
    if (!reopen) {
      row.phase = "flush";
      const before = await exec("flush");
      await wait(s => s.flushes > before);
    }
  }
  row.phase = "runtime_verification";
}

const [directory, ...selected] = process.argv.slice(2);
const report = { runner_sha256: hash(readFileSync(new URL(import.meta.url))), cases: [] };
try {
  assert(directory && isAbsolute(directory) && selected.every(id => cases.includes(id) ||
    portable.includes(id) || (selected.length === 1 && recoveryIds.has(id))) && new Set(selected).size === selected.length);
  const stages = realpathSync(directory);

  for (const id of selected.length ? selected : cases) {
    const row = { id, phase: "stage" };
    report.cases.push(row);
    try {
      await fixture(stages, row, async options => {
        const baseline = report.cases.find(item => item.status === "PASS");
        if (baseline) assert(row.library_sha === baseline.library_sha && row.installed_sha256 === baseline.installed_sha256);
        await safari(row, send => exercise(row, options, send));
      });
      delete row.phase;
      row.status = "PASS";
    } catch {
      row.status = row.phase === "safaridriver" ? "BLOCKED" : "FAIL";
      process.exitCode = 1;
    }
  }
} catch {
  report.status = "FAIL";
  report.phase = "arguments";
  process.exitCode = 1;
}
console.log(JSON.stringify(report, null, 2));
