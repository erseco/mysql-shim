import assert from "node:assert/strict";
import { execFileSync } from "node:child_process";
import { createHash } from "node:crypto";
import { globSync, readFileSync } from "node:fs";
import { resolve } from "node:path";
import { fileURLToPath } from "node:url";
import { brotliCompressSync, constants, gzipSync } from "node:zlib";
import { paired, summary } from "./summary.mjs";

const wasm = process.argv[2] === "--wasm";
const [plain, hybrid, native, oldModule, module, icu, utf8proc] = process.argv.slice(wasm ? 3 : 2);
assert(module, "Expected three installations and the old and new extensions, optionally the ICU and utf8proc extensions");
assert.equal(Boolean(icu), Boolean(utf8proc));
const variants = {
  php: [plain], hybrid: [hybrid, oldModule], native: [native, module],
  ...(icu ? { icu: [native, icu], utf8proc: [native, utf8proc] } : {}),
  ...(wasm ? { php_intl: [plain] } : { stored: [plain], cached: [plain] }),
};
const worker = fileURLToPath(new URL(wasm ? "wasm-bench.mjs" : "bench.php", import.meta.url));
const php = process.env.PHP ?? "php";
const output = { platform: process.platform, arch: process.arch, node: process.version, unit: "ms",
  runtime: wasm ? "php-wasm-node-jspi" : "cli", opcache: false, modules: {}, cases: {} };
for (const [name, path] of Object.entries({ hybrid: oldModule, native: module, icu, utf8proc })) {
  if (!path) continue;
  const files = wasm ? globSync("*.so", { cwd: path }) : [path];
  assert.equal(files.length, 1);
  const data = readFileSync(wasm ? resolve(path, files[0]) : path);
  output.modules[name] = { sha256: createHash("sha256").update(data).digest("hex"), bytes: data.length,
    gzip9: gzipSync(data, { level: 9 }).length,
    brotli6: brotliCompressSync(data, { params: { [constants.BROTLI_PARAM_QUALITY]: 6 } }).length };
}

// One paired block uses a fresh process for each variant and alternating order.
const sizes = [[1000, 10, 3], [10000, 6, 5], [20000, 6, 5], [10000, 6, 5, true], [100000, 6, 5]];
for (const [rows, blocks, rounds, ascii] of wasm ? sizes.slice(0, 1) : sizes) {
  const key = ascii ? "ascii" + rows : rows;
  const cases = output.cases[key] = {};
  const order = Object.entries(variants).filter(([mode]) => !ascii || ["php", "hybrid", "native"].includes(mode));
  for (let i = 0; i < blocks; ++i) {
    for (const [mode, [copy, extension]] of order) {
      const flags = ["-d", "opcache.enable_cli=0", "-d", "memory_limit=512M"];
      if (extension) flags.push("-d", "extension=" + extension);
      let cli;
      if (!wasm && rows === 1000) {
        const start = performance.now();
        const loaded = execFileSync(php, [...flags, "-r", "echo (int) extension_loaded('mysql_sqlite_bridge');"]);
        cli = performance.now() - start;
        assert.equal(loaded.toString(), extension ? "1" : "0");
      }
      const args = [worker, copy, mode, String(rows), String(rounds)];
      if (ascii) args.push("ascii");
      const result = JSON.parse(wasm
        ? execFileSync(process.execPath, [...args, extension ?? ""])
        : execFileSync(php, [...flags, ...args]));
      const { samples, peak_php_bytes, peak_rss_bytes, initial_linear_bytes, linear_bytes, ...fixed } = result;
      for (const key of ["php", "sqlite", "journal", "sync"]) {
        output[key] ??= fixed[key];
        assert.equal(fixed[key], output[key]);
        delete fixed[key];
      }
      const record = cases[mode] ??= { fixed, timings: {}, peak_php_bytes: 0 };
      assert.deepEqual(record.fixed, fixed);
      record.peak_php_bytes = Math.max(record.peak_php_bytes, peak_php_bytes);
      if (peak_rss_bytes) record.peak_rss_bytes = Math.max(record.peak_rss_bytes ?? 0, peak_rss_bytes);
      if (initial_linear_bytes) record.initial_linear_bytes = Math.max(record.initial_linear_bytes ?? 0, initial_linear_bytes);
      if (linear_bytes) record.linear_bytes = Math.max(record.linear_bytes ?? 0, linear_bytes);
      if (cli) samples.cli = [cli];
      for (const [name, values] of Object.entries(samples)) (record.timings[name] ??= []).push(...values);
    }
    order.reverse();
  }
  cases.native.vs_hybrid = Object.fromEntries(Object.entries(cases.native.timings)
    .map(([name, values]) => [name, paired(cases.hybrid.timings[name], values, blocks)]));
  for (const [mode, record] of Object.entries(cases)) {
    const { digests } = record.fixed;
    record.same_results = Object.keys(digests).every(key => digests[key] === cases.php.fixed.digests[key]);
    if (!["icu", "utf8proc"].includes(mode)) assert(record.same_results, mode + " changed output");
    for (const [name, values] of Object.entries(record.timings)) {
      const baseline = mode !== "php" && record.same_results ? cases.php.timings[name] : null;
      record.timings[name] = summary(values, baseline);
    }
  }
  console.error("Completed", key);
}
console.log(JSON.stringify(output));
