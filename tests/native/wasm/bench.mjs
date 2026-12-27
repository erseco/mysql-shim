import assert from "node:assert/strict";
import { execFileSync } from "node:child_process";
import { readFileSync } from "node:fs";
import { arch, cpus, platform, release, totalmem } from "node:os";

const [target = "node", version = "8.3", ...backends] = process.argv.slice(2);
const starts = Number(process.env.WASM_STARTS ?? 10);
assert(Number.isSafeInteger(starts) && starts >= 1);
assert(backends.length && backends.length === new Set(backends).size);
const { dependencies } = JSON.parse(readFileSync("package.json", "utf8"));
const host = {
  os: platform(), release: release(), arch: arch(), cpu: cpus()[0].model, bytes: totalmem(), node: process.version,
  php_wasm: dependencies["@php-wasm/universal"], playwright: dependencies.playwright,
};
const runs = new Map(backends.map(name => [name, { cold: [] }]));
let environment;
function measure(backend, iterations, requests, profile = false) {
  const run = runs.get(backend);
  const sample = JSON.parse(execFileSync(process.execPath,
    ["run.mjs", target, backend, version, String(iterations), String(requests)],
    { env: { ...process.env, WASM_PROFILE: profile ? "1" : "0", WASM_ISOLATION: "0", WASM_HASH_ONLY: run.binaries ? "1" : "0" },
      stdio: ["ignore", "pipe", "inherit"], encoding: "utf8", timeout: 240_000 }));
  assert.equal(sample.backend, backend);
  assert.equal(sample.samples_ms.length, iterations);
  assert.equal(sample.request_ms.length, requests);
  const { engine, mode, php, integer_bytes, sqlite, sqlite_options, journal_mode, synchronous } = sample;
  const current = { engine, mode, php, integer_bytes, sqlite, sqlite_options, journal_mode, synchronous };
  environment ??= current;
  assert.deepEqual(current, environment);
  const { binaries, mysql_extensions } = sample;
  run.binaries ??= binaries;
  assert.deepEqual(Object.keys(binaries), Object.keys(run.binaries));
  for (const [file, value] of Object.entries(binaries)) assert.equal(value.sha256, run.binaries[file].sha256);
  run.mysql_extensions = mysql_extensions;
  return sample;
}

// Each cold start gets a fresh Node process and, for web targets, a fresh driver session.
for (let i = 0; i < starts; ++i) {
  const order = i % 2 ? backends.toReversed() : backends;
  for (const backend of order) {
    process.stderr.write(`${target} ${backend} cold ${i + 1}/${starts}\n`);
    const { startup_ms, request_ms, reload_ms, cpu_us, peak_php_bytes, max_rss_kib, linear_bytes } = measure(backend, 0, 1);
    runs.get(backend).cold.push({ startup_ms, first_ms: request_ms[0], reload_ms, cpu_us, peak_php_bytes, max_rss_kib, linear_bytes });
  }
}
for (const [backend, run] of runs) {
  process.stderr.write(`${target} ${backend} warm\n`);
  const { statements, accelerator, samples_ms, request_ms, cpu_us, peak_php_bytes, max_rss_kib, linear_bytes } = measure(backend, 30, 31);
  run.warm = { statements, accelerator, samples_ms, requests_ms: request_ms.slice(1), cpu_us, peak_php_bytes, max_rss_kib, linear_bytes };
  run.profile = measure(backend, 0, 1, true).phases;
}
console.log(JSON.stringify({ host, target, environment, runs: Object.fromEntries(runs) }));
