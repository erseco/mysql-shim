import assert from "node:assert/strict";
import { readFileSync } from "node:fs";

const sum = values => values.reduce((a, b) => a + b, 0);
const round = value => Number(value.toFixed(3));
function stats(values, batch = 1) {
  const sorted = values.toSorted((a, b) => a - b);
  const n = values.length;
  assert(n && values.every(Number.isFinite));
  const mean = sum(values) / n;
  const sd = Math.sqrt(sum(values.map(t => (t - mean) ** 2)) / n);
  return {
    n, median_ms: round((sorted[(n - 1) >> 1] + sorted[n >> 1]) / 2),
    p95_ms: n >= 10 ? round(sorted[Math.ceil(n * .95) - 1]) : null,
    cv_pct: mean ? round(100 * sd / mean) : null,
    ops_s: mean ? round(1000 * batch / mean) : null,
  };
}
function sizes(binaries, keep = () => true) {
  const input = Object.entries(binaries).filter(([path]) => keep(path));
  return Object.fromEntries(["bytes", "gzip_bytes", "brotli_bytes"].map(k => [k, sum(input.map(([, b]) => b[k]))]));
}
for (const path of process.argv.slice(2)) {
  const { host, target, environment, runs } = JSON.parse(readFileSync(path));
  const [reference] = Object.keys(runs);
  const summary = {};
  for (const [name, { cold, warm, binaries, php_payload, mysql_extensions, profile }] of Object.entries(runs)) {
    const samples = {
      runtime: stats(cold.map(s => s.startup_ms)),
      first_request: stats(cold.map(s => s.first_ms)),
      cold_total: stats(cold.map(s => s.startup_ms + s.first_ms)),
      connection: stats(cold.map(s => s.open_ms)),
      schema_and_data: stats(cold.map(s => s.setup_ms)),
      warm_request: stats(warm.requests_ms),
      text_100: stats(warm.samples_ms.map(s => s[0]), 100),
      bound_100: stats(warm.samples_ms.map(s => s[1]), 100),
    };
    if (target !== "node") samples.reload = stats(cold.map(s => s.reload_ms));
    const runtime = sizes(binaries);
    const baseline = sizes(runs[reference].binaries);
    const delta = Object.fromEntries(Object.keys(runtime).map(k => [k, runtime[k] - baseline[k]]));
    const savings = {};
    for (const [key, { median_ms }] of Object.entries(samples)) {
      const base = summary[reference]?.samples[key].median_ms ?? median_ms;
      savings[key] = { ms: round(base - median_ms), pct: base ? round(100 * (base - median_ms) / base) : null };
    }
    const sessions = [...cold, ...warm.sessions];
    summary[name] = {
      mysql_extensions, runtime, delta, php_payload, glue: sizes(binaries, s => s.endsWith(".js")),
      side_modules: sizes(binaries, s => s.endsWith(".so") || s.endsWith(".json")),
      peak_php_bytes: Math.max(...sessions.map(s => s.peak_php_bytes)),
      peak_linear_bytes: Math.max(...sessions.flatMap(s => s.linear_bytes)),
      samples, savings, profile,
    };
  }
  console.log(JSON.stringify({ host, target, environment, reference, summary }));
}
