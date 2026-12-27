import assert from "node:assert/strict";
import { globSync, readFileSync } from "node:fs";
import { resolve } from "node:path";
import { gzipSync } from "node:zlib";
import { redirectNodeHost } from "./host.mjs";
import { exercise } from "./runtime.mjs";
import { measure, phpPayload } from "./sizes.mjs";

const [target = "node", backend = "O2", version = "8.3", iterations = "0", requests = "2"] = process.argv.slice(2);
const build = resolve("../../../build/native-wasm");
// ZEND_MODULE_API_NO from Zend/zend_modules.h at each pinned php-src tag.
const api = { "8.1.34": 20210902, "8.2.36": 20220829, "8.3.37": 20230831, "8.4.28": 20240924, "8.5.13": 20250925 };
const header = readFileSync("../accelerator/php_mysql_sqlite_bridge.h", "utf8");
const extensionVersion = header.match(/^#define BRIDGE_VERSION "([^"]+)"/m)[1];
assert(["node", "chromium", "firefox", "webkit", "chrome", "safari"].includes(target));
assert.match(version, /^8\.[1-5]$/);
const feature = ["scan", "classify", "expressions", "functions", "collations"].includes(backend);
const driver = ["pdo", "pdo-mysql", "mysqli"].includes(backend);
if (!feature && !driver) assert.match(backend, /^(portable|loaded|fallback|scanner|O[23sz]|O3-lto|static|control|dynamic-control)$/);
const rounds = Number(iterations);
const visits = Number(requests);
assert(Number.isSafeInteger(rounds) && rounds >= 0);
assert(Number.isSafeInteger(visits) && visits >= 1);
const native = driver ? process.env.WASM_DRIVER_ACCELERATOR === "1" : !["portable", "control", "fallback"].includes(backend);
const replacement = driver && backend !== "pdo";
const custom = ["static", "control", "dynamic-control"].includes(backend) || (replacement && target === "node");
if (custom || driver) assert.equal(version, "8.3");
const platform = target === "node" ? "node" : "web";
const mode = process.env.WASM_MODE ?? (target === "safari" ? "asyncify" : "jspi");
assert.match(mode, /^(asyncify|jspi)$/);
if (platform === "node") assert.equal(mode, "jspi");
const directAsyncify = mode === "asyncify" && target !== "safari";
if (directAsyncify) {
  assert.equal(version, "8.3");
  assert(["static", "control", "portable"].includes(backend), "No external extensions on Asyncify");
}
const dir = custom
  ? `${build}/${backend === "static" ? "static" : "control"}-${platform}-${mode}`
  : `node_modules/@php-wasm/${platform}-${version.replace(".", "-")}/${mode}`;
const modules = globSync("*/*.wasm", { cwd: dir });
assert.equal(modules.length, 1, "Expected exactly one runtime binary");
const [wasm] = modules;
const loader = `php_${version.replace(".", "_")}.js`;
const assets = new Map([
  [`/${mode}/${loader}`, readFileSync(`${dir}/${loader}`)],
  [`/${mode}/${wasm}`, readFileSync(`${dir}/${wasm}`)],
]);
const options = { version, backend, mode, native, driver, replacement, directAsyncify, rounds, visits,
  profile: process.env.WASM_PROFILE === "1", manifests: [] };
function includeModule(buildDir, module, expected, prefix = "") {
  const out = resolve(build, buildDir);
  const file = resolve(out, "manifest.json");
  options.manifests.push(platform === "node" ? file : prefix + "/manifest.json");
  const manifest = readFileSync(file);
  const name = `${module}-php${version}-jspi.so`;
  const parsed = JSON.parse(manifest);
  assert.equal(parsed.name, module);
  assert.equal(parsed.version, expected);
  const candidates = parsed.artifacts.filter(a => a.phpVersion === version);
  assert.deepEqual(candidates, [{ phpVersion: version, sourcePath: name }]);
  assets.set(prefix + "/manifest.json", manifest);
  assets.set(prefix + "/" + name, readFileSync(`${out}/${name}`));
}
if (native && backend !== "static") {
  const variant = backend.startsWith("O") || backend === "scanner" ? backend : "O2";
  includeModule(variant, "mysql_sqlite_bridge", extensionVersion, driver ? "/accelerator" : "");
}
if (backend === "mysqli") includeModule(backend, "mysqli_sqlite", "0.1.0-sqlite-dev");
else if (driver) includeModule(backend, "pdo_mysql_sqlite", "0.1.0-dev");
const portable = driver ? !native : ["portable", "control", "loaded"].includes(backend);
const copy = resolve(build, feature ? backend : portable ? "portable" : "accelerated");
const files = { "/copy/fixture.php": readFileSync(driver ? "driver.php" : "fixture.php", "utf8") };
if (driver) {
  for (const name of globSync("*.php", { cwd: `${build}/${backend}/tests` })) {
    files["/copy/tests/native/driver/" + name] = readFileSync(`${build}/${backend}/tests/${name}`, "utf8");
  }
}
for (const name of globSync("**/*.php", { cwd: copy })) {
  files["/copy/" + name] = readFileSync(`${copy}/${name}`, "utf8");
}

let result;
if (platform === "node") {
  const { loadNodeRuntime } = await import("@php-wasm/node");
  if (options.profile) options.gzip = gzipSync(assets.get(`/${mode}/${wasm}`), { level: 9 });
  const host = custom && redirectNodeHost(dir);
  try {
    const before = process.cpuUsage();
    const { data } = await exercise(loadNodeRuntime, options, files);
    const cpu = process.cpuUsage(before);
    if (host) host.verify();
    result = { engine: process.version, ...data, cpu_us: cpu, max_rss_kib: process.resourceUsage().maxRSS };
  } finally {
    if (host) host.close();
  }
} else {
  const { browserTest } = await import("./browser.mjs");
  result = await browserTest(target, options, files, assets);
}
if (native) {
  assert.equal(result.accelerator.version, extensionVersion);
  assert.equal(result.accelerator.php_api, api[result.php], "Unexpected PHP module ABI");
}
if (driver) {
  if (backend === "mysqli") {
    assert.equal(result.driverTests.check.module, "0.1.0-sqlite-dev");
    assert.equal(result.driverTests.reference.backend, "mysqli_sqlite");
  } else {
    assert.equal(result.driverTests.check.driver, replacement ? "mysql" : "mysql_sqlite");
    assert.equal(result.driverTests.check.status, "PASS");
  }
}
const binaries = {};
result.php_payload = phpPayload(files);
for (const [name, bytes] of assets) {
  if (name.endsWith(".so")) {
    const module = await WebAssembly.compile(bytes);
    const imports = WebAssembly.Module.imports(module).map(({ name }) => name);
    const usesSQLite = name.includes("/mysql_sqlite_bridge-") && backend !== "scanner";
    const sqlite = usesSQLite ? ["sqlite3_auto_extension", "sqlite3_cancel_auto_extension"] : [];
    assert.deepEqual(imports.filter(n => n.startsWith("sqlite3_")).sort(), sqlite);
    // JSPI may defer a missing symbol until the first call. Check even the rarely taken branches.
    const host = await WebAssembly.compile(assets.get(`/${mode}/${wasm}`));
    const exports = new Set([host, module].flatMap(m => WebAssembly.Module.exports(m).map(x => x.name)));
    const supplied = ["__stack_pointer", "__memory_base", "__table_base", "__indirect_function_table", "memory"];
    assert.deepEqual(imports.filter(n => !supplied.includes(n) && !exports.has(n)), []);
  }
  binaries[name] = measure(bytes);
}
if (process.env.WASM_INTL_SIZE === "1") {
  // Size the optional stock Unicode dependency separately. It was never loaded into the guest.
  result.optional_intl = {
    icu: measure(readFileSync("node_modules/@php-wasm/web/shared/icu.dat")),
    module: measure(readFileSync("node_modules/@php-wasm/web-8-3/jspi/extensions/intl/intl.so")),
  };
}
console.log(JSON.stringify({ target, mode, loader: directAsyncify ? "universal" : platform, backend, binaries, ...result }));
