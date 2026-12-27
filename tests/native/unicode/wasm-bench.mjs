// One fresh Node process per runtime. All modules and installed files are local.
import assert from "node:assert/strict";
import { globSync, readFileSync } from "node:fs";
import { dirname, resolve } from "node:path";
import { loadNodeRuntime } from "@php-wasm/node";
import { PHP, setPhpIniEntries, __private__dont__use } from "@php-wasm/universal";

const [copy, mode, rows, rounds, module] = process.argv.slice(2);
const intl = mode === "icu" || mode === "php_intl";
const extensions = intl ? ["intl"] : [];
if (module) extensions.push({ source: { format: "manifest", manifestUrl: resolve(module, "manifest.json") } });
const start = performance.now();
const php = new PHP(await loadNodeRuntime("8.3", { extensions, emscriptenOptions: { processId: 1 } }));
try {
  await php.setSapiName("uwsgi");
  await setPhpIniEntries(php, { memory_limit: "512M", "opcache.enable": "0", "opcache.jit": "0" });
  const loaded = performance.now();
  const initial = php[__private__dont__use].HEAPU8.byteLength;
  for (const name of globSync("**/*.php", { cwd: copy })) {
    const target = "/copy/" + name;
    php.mkdirTree(dirname(target));
    php.writeFile(target, readFileSync(resolve(copy, name)));
  }
  for (const source of ["corpus.php", "bench.php"]) php.writeFile("/" + source, readFileSync(new URL(source, import.meta.url)));
  const staged = performance.now();
  const args = ["bench.php", "/copy", mode === "php_intl" ? "php" : mode, rows, rounds];
  const code = "<?php $argv = " + JSON.stringify(args) + ";" +
    "if (extension_loaded('intl') !== " + intl + ") throw new RuntimeException('Unexpected ICU configuration');" +
    "require '/bench.php';";
  const result = await php.run({ code });
  assert(!result.errors && !result.exitCode, result.errors || result.text);
  const output = JSON.parse(result.text);
  output.samples.runtime = [loaded - start];
  output.samples.stage = [staged - loaded];
  output.initial_linear_bytes = initial;
  output.linear_bytes = php[__private__dont__use].HEAPU8.byteLength;
  output.peak_rss_bytes = process.resourceUsage().maxRSS * 1024;
  console.log(JSON.stringify(output));
} finally {
  php.exit();
}
