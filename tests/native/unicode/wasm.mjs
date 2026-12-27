import assert from "node:assert/strict";
import { createHash } from "node:crypto";
import { globSync, readFileSync } from "node:fs";
import { dirname, resolve } from "node:path";
import { fileURLToPath } from "node:url";
import { brotliCompressSync, constants, gzipSync } from "node:zlib";
import { loadNodeRuntime } from "@php-wasm/node";
import { PHP } from "@php-wasm/universal";

const [old, current, native, functions, icu, utf8proc] = process.argv.slice(2);
assert(functions, "Expected two 8.3 JSPI manifest directories and installed copies for flags 6 and 7");
const root = name => dirname(fileURLToPath(import.meta.resolve("@php-wasm/" + name + "/package.json")));
const read = file => readFileSync(file);
function sizes(data) {
  return { bytes: data.length, sha256: createHash("sha256").update(data).digest("hex"),
    gzip9: gzipSync(data, { level: 9 }).length,
    brotli6: brotliCompressSync(data, { params: { [constants.BROTLI_PARAM_QUALITY]: 6 } }).length };
}
function only(path, pattern) {
  const names = globSync(pattern, { cwd: path });
  assert.equal(names.length, 1);
  return read(resolve(path, names[0]));
}
const exportsOf = async data => WebAssembly.Module.exports(await WebAssembly.compile(data)).map(x => x.name);
const icuSymbols = names => names.filter(n => /^_?ucol_(?:open|setStrength|strcollUTF8|close)(?:_\d+)?$/.test(n));
const output = { version: JSON.parse(read(resolve(root("node"), "package.json"))).version };
const side = only(current, "*.so");
output.hybrid = sizes(only(old, "*.so"));
output.native = sizes(side);
const imported = WebAssembly.Module.imports(await WebAssembly.compile(side)).map(i => i.name);
for (const platform of ["node", "web"]) {
  const data = output[platform] = { icu_data: sizes(read(resolve(root(platform), "shared/icu.dat"))) };
  for (const mode of ["jspi", "asyncify"]) {
    const dir = resolve(root(platform + "-8-3"), mode);
    const host = await exportsOf(only(dir, "*/*.wasm"));
    const intl = read(resolve(dir, "extensions/intl/intl.so"));
    data[mode] = { host_icu: icuSymbols(host), intl_icu: icuSymbols(await exportsOf(intl)), intl: sizes(intl) };
    if (mode === "jspi") {
      const provided = new Set([...host, ...await exportsOf(side), "memory", "__stack_pointer",
        "__memory_base", "__table_base", "__indirect_function_table"]);
      assert.deepEqual(imported.filter(name => !provided.has(name)), []);
    }
  }
}

const extension = dir => ({ source: { format: "manifest", manifestUrl: resolve(dir, "manifest.json") } });
const cases = [[], ["intl"], [extension(current)]];
if (icu && utf8proc) cases.push(["intl", extension(icu)], [extension(utf8proc)]);
for (const [i, extensions] of cases.entries()) {
  const php = new PHP(await loadNodeRuntime("8.3", { extensions, emscriptenOptions: { processId: i + 1 } }));
  try {
    async function run(code) {
      const result = await php.run({ code: "<?php " + code });
      assert(!result.errors && !result.exitCode, result.errors || result.text);
      return JSON.parse(result.text);
    }
    if (i === 0) output.builtin_intl = await run("echo json_encode(extension_loaded('intl'));");
    if (i === 1) {
      output.icu = await run("$c = new Collator('es'); $c->setStrength(Collator::PRIMARY);" +
        "echo json_encode([INTL_ICU_VERSION, INTL_ICU_DATA_VERSION, $c->compare('ano','año'), $c->compare('á','a')]);");
      assert.deepEqual(output.icu.slice(2), [-1, 0]);
    }
    if (i < 2) continue;
    for (const source of ["corpus.php", "check.php"]) php.writeFile("/" + source, read(new URL(source, import.meta.url)));
    if (i >= 3) {
      const name = i === 3 ? "icu_module" : "utf8proc_module";
      const tests = i === 3 ? "['lab_icu', 'lab_icu_es', 'lab_icu_trad']" : "['lab_utf8proc']";
      const results = await run("require '/corpus.php'; $db = mysql_sqlite_bridge_open('sqlite::memory:', 6);" +
        "foreach (" + tests + " as $name) { $result = exercise($db, $name); $out[$name] = $result['distinct']; $extra[$name] = signs($db, $name); }" +
        "echo json_encode([$out, mysql_sqlite_bridge_stats(), $extra]);");
      assert(results[1].comparisons > 0 && results[1].library_errors === 0 && results[1].unicode === 0);
      output[name] = { ...sizes(only(i === 3 ? icu : utf8proc, "*.so")), distinct: results[0], stats: results[1], extra: results[2] };
      continue;
    }
    for (const [mode, dir] of [["native", native], ["native-functions", functions]]) {
      for (const name of globSync("**/*.php", { cwd: dir })) {
        const path = "/copy/" + name;
        php.mkdirTree(dirname(path));
        php.writeFile(path, read(resolve(dir, name)));
      }
      const result = await run("$argv = ['check.php', '/copy', '" + mode + "']; require '/check.php';");
      output["check_" + mode] = result;
    }
    assert.deepEqual(output.check_native.digests, output["check_native-functions"].digests);
    assert.deepEqual(output.check_native.extra, output["check_native-functions"].extra);
  } finally {
    php.exit();
  }
}
console.log(JSON.stringify(output));
