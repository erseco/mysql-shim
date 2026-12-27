import assert from "node:assert/strict";
import { createHash } from "node:crypto";
import { globSync, readFileSync } from "node:fs";
import { resolve } from "node:path";
import { gzipSync } from "node:zlib";
import { redirectNodeHost } from "./host.mjs";
import { exercise } from "./runtime.mjs";
import { measure, phpPayload } from "./sizes.mjs";

const [target = "node", backend = "stock", version = "8.3", iterations = "0", requests = "2"] = process.argv.slice(2);
assert(["node", "chromium", "chrome", "firefox", "webkit", "safari"].includes(target));
assert.equal(version, "8.3");
const match = /^(portable|stock|(?:dynamic|static)-(?:both|pdo_mysql|mysqli)|static-none)(-pdo)?(-c|-u7)?$/.exec(backend);
assert(match, "Unknown backend");
const [, variant, selectPdo, accelerated] = match;
const native = Boolean(accelerated);
const unicode = accelerated === "-u7";
const linked = variant.startsWith("static-");
if (unicode) assert(!linked && process.env.MYSQLND_UNICODE_MODULE && process.env.MYSQLND_UNICODE_COPY,
  "Native Unicode requires the separate JSPI module and matching installed copy");
const primary = variant.replace(/^(dynamic|static)-/, "");
const plugin = !["portable", "none"].includes(primary);
const platform = target === "node" ? "node" : "web";
const mode = process.env.WASM_MODE ?? (target === "safari" ? "asyncify" : "jspi");
const directAsyncify = mode === "asyncify" && target !== "safari";
assert(["asyncify", "jspi"].includes(mode));
if (platform === "node") assert(!linked && mode === "jspi");
if (mode === "asyncify" && target !== "safari") assert(linked || backend === "portable", "No dynamic Asyncify extensions");
if (native) assert(primary !== "none", "The matched control contains no accelerator");
if (selectPdo) assert(["both", "stock"].includes(primary));
const abi = resolve("../8.3");
const stock = `node_modules/@php-wasm/${platform}-8-3/${mode}`;
const control = platform === "node" && plugin && primary !== "stock";
const embedded = linked && plugin && native;
const staticKind = plugin ? (embedded ? "plus" : "plugin") : "off";
if (control) assert(process.env.MYSQLND_NODE_CONTROL, "Side modules in Node require the MySQL-free control");
const dir = linked ? `${abi}/${variant}-${staticKind}-${mode}` : control ? process.env.MYSQLND_NODE_CONTROL : stock;
const files = {};
const loader = "php_8_3.js";
const wasm = "8_3_37/php_8_3.wasm";
const assets = new Map([
  [`/${mode}/${loader}`, readFileSync(`${dir}/${loader}`)],
  [`/${mode}/${wasm}`, readFileSync(`${dir}/${wasm}`)],
]);
if (plugin && !linked && primary !== "stock") {
  // Check before loading anything. Compiling first would prime the timing sample.
  const binary = assets.get(`/${mode}/${wasm}`);
  for (const module of ["mysqlnd", "mysqli", "pdo_mysql"]) {
    assert(!binary.includes(module + "_module_entry"), "Refusing to shadow the built-in " + module);
  }
}
const manifests = [];
const frontends = primary === "mysqli" || primary === "pdo_mysql" ? [primary] : ["mysqli", "pdo_mysql"];
const api = !plugin ? "engine" : selectPdo || primary === "pdo_mysql" ? "pdo_mysql" : "mysqli";
const contract = process.env.MYSQLND_CHECK === "1";
const corpus = process.env.MYSQLND_CORPUS === "1";
const order = process.env.MYSQLND_ORDER ?? "ordered";
assert(["ordered", "reverse", "shared"].includes(order));
if (order !== "ordered") assert(platform === "web" && backend === "dynamic-both", "Use the web dependency probe");
assert(!(contract && corpus), "Run the contract and corpus in separate requests");
if (contract || corpus) assert(plugin && frontends.length === 2, "The complete #38 suite requires both frontends");
const rounds = Number(iterations), visits = Number(requests);
assert(Number.isSafeInteger(rounds) && rounds >= 0);
assert(Number.isSafeInteger(visits) && visits >= 1);
const sapiName = process.env.MYSQLND_SAPI ?? "uwsgi";
assert(["wasm", "uwsgi"].includes(sapiName));
const options = {
  backend, native, version, mode, manifests, directAsyncify, rounds, visits, sapiName,
  profile: process.env.WASM_PROFILE === "1",
  phpIni: {
    "mysqli.allow_persistent": "0", "memory_limit": "1024M",
    "opcache.enable": sapiName === "uwsgi" && process.env.MYSQLND_OPCACHE !== "0" ? "1" : "0",
    "opcache.jit": "0", "opcache.file_cache": "/internal/shared/opcache", "opcache.file_cache_only": "1",
    "opcache.file_update_protection": "0",
  },
};

function include(name, sourceDir = resolve(abi, name)) {
  const file = resolve(sourceDir, "manifest.json");
  let content = readFileSync(file);
  const manifest = JSON.parse(content);
  assert.equal(manifest.name, name);
  assert.equal(manifest.version, ["mysqlnd_bridge", "mysql_sqlite_bridge"].includes(name) ? "0.1.0-dev" : "8.3.37");
  const path = `${name}-php8.3-jspi.so`;
  assert.deepEqual(manifest.artifacts.filter(a => a.phpVersion === version), [{ phpVersion: version, sourcePath: path }]);
  if (name !== "mysql_sqlite_bridge") assert.equal(manifest.extensionDir, "/internal/mysqlnd-lab/" + name);
  if (order === "shared") {
    delete manifest.extensionDir;
    content = Buffer.from(JSON.stringify(manifest));
  }
  manifests.push(platform === "node" ? file : `/${name}/manifest.json`);
  assets.set(`/${name}/manifest.json`, content);
  assets.set(`/${name}/${path}`, readFileSync(resolve(sourceDir, path)));
}
if (plugin && !linked) {
  if (primary !== "stock") {
    include("mysqlnd");
    for (const name of frontends) include(name);
  }
  include("mysqlnd_bridge");
}
if (native && !embedded) include("mysql_sqlite_bridge",
  unicode ? process.env.MYSQLND_UNICODE_MODULE : process.env.MYSQLND_ACCELERATOR);
if (order === "reverse") manifests.reverse();

const copy = unicode ? process.env.MYSQLND_UNICODE_COPY
  : native ? process.env.MYSQLND_ACCEL ?? "../accelerated" : process.env.MYSQLND_DIST ?? "../portable";
const hash = createHash("sha256");
for (const name of ["autoload.php", ...globSync(["src/**/*.php", "translator/**/*.php"], { cwd: copy }).sort()]) {
  const data = readFileSync(resolve(copy, name), "utf8");
  files["/copy/" + name] = data;
  hash.update(name).update("\0").update(data).update("\0");
}
assert(files["/copy/src/Engine.php"] && files["/copy/translator/load.php"]);
files["/copy/fixture.php"] = readFileSync("fixture.php", "utf8");
const tests = "/copy/tests/native/mysqlnd/";
if (plugin) files[tests + "Session.php"] = readFileSync("Session.php", "utf8");
if (contract) files[tests + "check.php"] = readFileSync("check.php", "utf8");
if (corpus) {
  files[tests + "corpus.php"] = readFileSync("corpus.php", "utf8");
  for (const name of ["cases.php", "dates.php", "scripts.php"]) {
    files["/copy/tests/reference/" + name] = readFileSync("reference/" + name, "utf8");
  }
}
const settings = { api, frontends: plugin ? frontends : [], sapiName, unicode, source: hash.digest("hex"),
  opcache: options.phpIni["opcache.enable"] === "1" };
files["/copy/settings.json"] = JSON.stringify(settings);

let result;
if (platform === "node") {
  const { loadNodeRuntime } = await import("@php-wasm/node");
  if (options.profile) options.gzip = gzipSync(assets.get(`/${mode}/${wasm}`), { level: 9 });
  const host = control && redirectNodeHost(dir);
  try {
    const before = process.cpuUsage();
    const { data } = await exercise(loadNodeRuntime, options, files);
    result = { engine: process.version, ...data, cpu_us: process.cpuUsage(before), max_rss_kib: process.resourceUsage().maxRSS };
    if (host) host.verify();
  } finally {
    if (host) host.close();
  }
} else {
  const { browserTest } = await import("./browser.mjs");
  result = await browserTest(target, options, files, assets);
}
assert.equal(result.php, "8.3.37");
assert.equal(result.api, api);
assert.equal(result.sapi, sapiName);
assert.equal(result.statements.opcache, settings.opcache);
assert.equal(result.journal_mode, "delete");
assert.equal(result.synchronous, 2);
if (!plugin) {
  const builtins = platform === "node" ? ["mysqlnd", "mysqli", "pdo_mysql"] : [];
  const loaded = Object.keys(result.mysql_extensions).filter(name => name !== "mysql_sqlite_bridge");
  assert.deepEqual(loaded, builtins, "Host no longer matches the expected stock feature set");
}
if (contract) assert.match(result.contract, /^PASS PHP 8\.3\.37 mysqlnd 8\.3\.37 100 reopens$/);
if (corpus) {
  result.corpus = JSON.parse(result.contract);
  delete result.contract;
  assert.equal(result.corpus.status, "PASS");
  assert(result.corpus.perFrontend >= 24735);
}
if (native) assert.equal(result.accelerator.php_api, 20230831);

// Count the whole dependency chain. A stock JSPI module already includes its built-ins.
const binaries = {};
result.php_payload = phpPayload(files);
const known = new Set(["__stack_pointer", "__memory_base", "__table_base", "__indirect_function_table", "memory"]);
for (const [name, bytes] of assets) {
  const record = measure(bytes);
  if (name.endsWith(".so") || name.endsWith(".wasm")) {
    const module = await WebAssembly.compile(bytes);
    const exports = WebAssembly.Module.exports(module);
    // The pinned Emscripten JS glue provides wasm_setsockopt to both the
    // main module and its side modules. Check the main module uses that API.
    if (name.endsWith(".wasm") && WebAssembly.Module.imports(module).some(s => s.name === "wasm_setsockopt")) {
      known.add("wasm_setsockopt");
    }
    for (const item of exports) known.add(item.name);
    record.mysql_exports = exports.filter(s => /mysqlnd|mysqli|pdo_mysql/.test(s.name)).length;
    record.sqlite_exports = exports.filter(s => s.name.startsWith("sqlite3_")).length;
    if (name.endsWith(".so")) {
      const needs = WebAssembly.Module.imports(module).map(s => s.name);
      record.imports = needs.length;
      record.mysql_imports = needs.filter(s => /mysqlnd|mysqli|pdo_mysql/.test(s)).length;
      record.sqlite_imports = needs.filter(s => s.startsWith("sqlite3_")).sort();
      assert.equal(record.sqlite_exports, 0, "A side module must not carry another copy of SQLite");
      if (!name.includes("/mysql_sqlite_bridge-")) assert.deepEqual(record.sqlite_imports, []);
      assert.deepEqual(needs.filter(s => !known.has(s)), []);
    }
  }
  binaries[name] = record;
}
console.log(JSON.stringify({ target, mode, loader: directAsyncify ? "universal" : platform, backend, order, binaries, ...result }));
