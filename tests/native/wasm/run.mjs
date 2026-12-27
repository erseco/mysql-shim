import assert from "node:assert/strict";
import { createHash } from "node:crypto";
import { globSync, readFileSync } from "node:fs";
import { registerHooks } from "node:module";
import { pathToFileURL } from "node:url";
import { resolve } from "node:path";
import { brotliCompressSync, constants, gzipSync } from "node:zlib";
import { exercise } from "./runtime.mjs";

const [target = "node", backend = "O2", version = "8.3", iterations = "0", requests = "2"] = process.argv.slice(2);
const build = resolve("../../../build/native-wasm");
assert(["node", "chromium", "firefox", "webkit", "chrome", "safari"].includes(target));
assert.match(version, /^8\.[1-5]$/);
assert.match(backend, /^(portable|O[23sz]|O3-lto|static|control|dynamic-control)$/);
const rounds = Number(iterations);
const visits = Number(requests);
assert(Number.isSafeInteger(rounds) && rounds >= 0);
assert(Number.isSafeInteger(visits) && visits >= 1);
const native = !["portable", "control"].includes(backend);
const dynamic = native && backend !== "static";
const custom = ["static", "control", "dynamic-control"].includes(backend);
if (custom) assert.equal(version, "8.3");
const platform = target === "node" ? "node" : "web";
const mode = process.env.WASM_MODE ?? (target === "safari" ? "asyncify" : "jspi");
assert.match(mode, /^(asyncify|jspi)$/);
if (platform === "node") assert.equal(mode, "jspi");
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
const options = { version, native, rounds, visits, profile: process.env.WASM_PROFILE === "1" };
if (dynamic) {
  const out = resolve(build, backend === "dynamic-control" ? "O2" : backend);
  options.manifestUrl = resolve(out, "manifest.json");
  const manifest = readFileSync(options.manifestUrl);
  const name = `mysql_sqlite_bridge-php${version}-jspi.so`;
  assert(JSON.parse(manifest).artifacts.some(a => a.phpVersion === version && a.sourcePath === name));
  assets.set("/manifest.json", manifest);
  assets.set("/" + name, readFileSync(`${out}/${name}`));
}
const copy = resolve(build, native ? "accelerated" : "portable");
const files = { "/copy/fixture.php": readFileSync("fixture.php", "utf8") };
for (const name of globSync("**/*.php", { cwd: copy })) {
  files["/copy/" + name] = readFileSync(`${copy}/${name}`, "utf8");
}

let result;
if (platform === "node") {
  const { loadNodeRuntime } = await import("@php-wasm/node");
  if (options.profile) options.gzip = gzipSync(assets.get(`/${mode}/${wasm}`), { level: 9 });
  let loaded = false;
  const hooks = custom && registerHooks({
    resolve(specifier, context, next) {
      if (specifier === `./${mode}/${loader}` && context.parentURL?.endsWith("/node-8-3/index.js")) {
        loaded = true;
        return next(pathToFileURL(resolve(dir, loader)).href, context);
      }
      return next(specifier, context);
    },
  });
  try {
    const before = process.cpuUsage();
    const { data } = await exercise(loadNodeRuntime, options, files);
    const cpu = process.cpuUsage(before);
    if (custom) assert(loaded, "Custom PHP-WASM loader was not used");
    result = { engine: process.version, ...data, cpu_us: cpu, max_rss_kib: process.resourceUsage().maxRSS };
  } finally {
    if (hooks) hooks.deregister();
  }
} else {
  const { browserTest } = await import("./browser.mjs");
  result = await browserTest(target, options, files, assets);
}
const binaries = {};
function measure(bytes) {
  const result = { sha256: createHash("sha256").update(bytes).digest("hex"), bytes: bytes.length };
  if (process.env.WASM_HASH_ONLY !== "1") {
    result.gzip_bytes = gzipSync(bytes, { level: 9 }).length;
    result.brotli_bytes = brotliCompressSync(bytes, { params: { [constants.BROTLI_PARAM_QUALITY]: 6 } }).length;
  }
  return result;
}
for (const [name, bytes] of assets) {
  if (name.endsWith(".so")) {
    const module = await WebAssembly.compile(bytes);
    const imports = WebAssembly.Module.imports(module).map(({ name }) => name);
    assert.deepEqual(imports.filter(n => n.startsWith("sqlite3_")).sort(), ["sqlite3_auto_extension", "sqlite3_cancel_auto_extension"]);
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
console.log(JSON.stringify({ target, mode, backend, binaries, ...result }));
