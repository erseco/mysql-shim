// Separate compatibility test for the locally built, statically linked
// Asyncify runtime. Use a qualified dual-client setup with the matching C code.
import assert from "node:assert/strict";
import { createHash } from "node:crypto";
import { copyFileSync, mkdirSync, readFileSync, statSync, writeFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { read, rebuild, replace, stage } from "./stage.mjs";

const [, , source, output, binaries] = process.argv;
const { dir, path, metadata: meta, change, save } = stage(source, output, { rebuildWorker: true, omitModules: true });
assert.ok(meta.label && meta.mode === "normal" && !meta.plugins && !meta.instrumented);
assert.equal(meta.backend, meta.extension ? "mysqlnd-both+accelerated" : "mysqlnd-both");
assert.equal(meta.modules.length, 4);
assert.ok(!meta.features?.includes("unicode"), "Use the PR 35 accelerator without Unicode tables");
assert.ok(["3.1.71", "3.1.72"].includes(meta.runtime));
const hash = file => createHash("sha256").update(readFileSync(file)).digest("hex");
const versions = meta.app === "moodle" ? 2 : 1;
const loader = "src/runtime/php-loader.js";

// Preserve the app's locked web adapter, TCP options and bundled ICU handling.
// Pin only its feature choice and the 8.3 loader in a private source copy.
// The packaged dependency itself remains untouched.
const original = path("node_modules/@php-wasm/web/index.js");
let adapter = replace(read(original), 'const t = await Xe() ? "jspi" : "asyncify";', 'const t = "asyncify";');
adapter = replace(adapter, "    nt(s, t),",
  '    s === "8.3" ? import(new URL("/dist/asyncify/php_8_3.js", location.href).href) : nt(s, t),');
writeFileSync(path("src/runtime/bridge-adapter.js"), adapter);
change(loader, 'from "@php-wasm/web";', 'from "./bridge-adapter.js";');
const calls = [...read(path(loader)).matchAll(/await loadWebRuntime\(resolvedPhpVersion, \{extensions: \[[^\n]+\],/gu)];
assert.equal(calls.length, versions);
change(loader, calls[0][0], "await loadWebRuntime(resolvedPhpVersion, {", versions);
const boot = "const php = new PHP(runtimeId);";
change(loader, boot, boot + '\nif (php[__private__dont__use].phpWasmAsyncMode !== "asyncify") throw new Error("Expected Asyncify");', versions);
rebuild(dir);

function copy(file) {
  const input = join(binaries, file);
  const target = path("dist/asyncify/" + file);
  mkdirSync(dirname(target), { recursive: true });
  copyFileSync(input, target);
  assert.equal(hash(input), hash(target));
  return { bytes: statSync(target).size, sha256: hash(target) };
}

const version = ({ name, version }) => ({ name, version });
meta.label = meta.extension ? "static-accelerated-asyncify" : "static-asyncify";
meta.static = { glue: copy("php_8_3.js"), wasm: copy("8_3_37/php_8_3.wasm"), web_adapter_sha256: hash(original) };
if (meta.extension) meta.extension = version(meta.extension);
meta.modules = meta.modules.map(version);
meta.worker_sha256 = hash(path("dist/php-worker.bundle.js"));
save();
console.log(meta.static);
