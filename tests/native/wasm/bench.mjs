import assert from "node:assert/strict";
import { execFileSync } from "node:child_process";
import { mkdtempDisposableSync, readFileSync } from "node:fs";
import { arch, cpus, loadavg, platform, release, tmpdir, totalmem } from "node:os";
import { join } from "node:path";

const [target = "node", version = "8.3", ...backends] = process.argv.slice(2);
const starts = Number(process.env.WASM_STARTS ?? 10);
assert(Number.isSafeInteger(starts) && starts >= 1);
assert(backends.length && backends.length === new Set(backends).size);
assert(!backends.some(name => ["pdo", "pdo-mysql", "mysqli"].includes(name)), "Driver contracts use run.mjs");
const { dependencies } = JSON.parse(readFileSync("package.json", "utf8"));
const host = {
  os: platform(), release: release(), arch: arch(), cpu: cpus()[0].model, bytes: totalmem(), node: process.version,
  php_wasm: dependencies["@php-wasm/universal"], playwright: dependencies.playwright,
  zlib: process.versions.zlib, brotli: process.versions.brotli, started: new Date().toISOString(),
};
const runs = new Map(backends.map(name => [name, { cold: [] }]));
// Only precompressed HTTP bodies are reusable. Every cold browser and PHP
// instance still starts in a fresh process with a fresh origin.
using compressed = target === "node" ? null : mkdtempDisposableSync(join(tmpdir(), "php-wasm-gzip-"));
let environment;
function measure(backend, iterations, requests, profile = false) {
  const run = runs.get(backend);
  const sample = JSON.parse(execFileSync(process.execPath,
    ["run.mjs", target, backend, version, String(iterations), String(requests)],
    { env: { ...process.env, WASM_GZIP_DIR: compressed?.path ?? "", WASM_PROFILE: profile ? "1" : "0",
        WASM_ISOLATION: "0", WASM_CACHE: "0", WASM_HASH_ONLY: run.binaries ? "1" : "0" },
      stdio: ["ignore", "pipe", "inherit"], encoding: "utf8", timeout: 240_000 }));
  assert.equal(sample.backend, backend);
  assert.equal(sample.samples_ms.length, iterations);
  assert.equal(sample.request_ms.length, requests);
  const { engine, loader, mode, php, integer_bytes, sqlite, sqlite_options, journal_mode, synchronous } = sample;
  const current = { engine, loader, mode, php, integer_bytes, sqlite, sqlite_options, journal_mode, synchronous };
  environment ??= current;
  assert.deepEqual(current, environment);
  const { binaries, mysql_extensions, php_payload } = sample;
  run.binaries ??= binaries;
  run.php_payload ??= php_payload;
  assert.equal(php_payload.sha256, run.php_payload.sha256);
  assert.deepEqual(Object.keys(binaries), Object.keys(run.binaries));
  for (const [file, value] of Object.entries(binaries)) assert.equal(value.sha256, run.binaries[file].sha256);
  run.mysql_extensions ??= mysql_extensions;
  assert.deepEqual(mysql_extensions, run.mysql_extensions);
  return sample;
}

// Each cold start gets a fresh Node process and, for web targets, a fresh driver session.
for (let i = 0; i < starts; ++i) {
  const order = i % 2 ? backends.toReversed() : backends;
  for (const backend of order) {
    process.stderr.write(`${target} ${backend} cold ${i + 1}/${starts}\n`);
    const [load_1m] = loadavg();
    const { startup_ms, request_ms, reload_ms, cpu_us, peak_php_bytes, max_rss_kib, linear_bytes, statements } = measure(backend, 0, 1);
    const { open_ms, setup_ms } = statements;
    runs.get(backend).cold.push({ load_1m, startup_ms, first_ms: request_ms[0], open_ms, setup_ms, reload_ms,
      cpu_us, peak_php_bytes, max_rss_kib, linear_bytes });
  }
}
// Repeat in reverse order to reduce drift between the first and last warm backend.
for (const order of [backends, backends.toReversed()]) {
  for (const backend of order) {
    process.stderr.write(`${target} ${backend} warm\n`);
    const [load_1m] = loadavg();
    const { statements, accelerator, samples_ms, request_ms, cpu_us, peak_php_bytes, max_rss_kib, linear_bytes } = measure(backend, 15, 16);
    const warm = runs.get(backend).warm ??= { samples_ms: [], requests_ms: [], sessions: [] };
    warm.samples_ms.push(...samples_ms);
    warm.requests_ms.push(...request_ms.slice(1));
    warm.sessions.push({ load_1m, statements, accelerator, cpu_us, peak_php_bytes, max_rss_kib, linear_bytes });
  }
}
for (const [backend, run] of runs) {
  run.profile = measure(backend, 0, 1, true).phases;
}
host.finished = new Date().toISOString();
console.log(JSON.stringify({ host, target, environment, runs: Object.fromEntries(runs) }));
