// Offline comparison. Positive reductions mean lower elapsed time or bytes.
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { check, order, verifyModules } from "./blocks.mjs";
import { median, paired, stats } from "./stats.mjs";

function summarize([meta, ...rows], baseline) {
  const { host, sources, browser, rounds } = meta;
  check(sources);
  assert.ok(Number.isInteger(rounds) && rounds > 0);
  assert.equal(rows.length, rounds * sources.length);
  assert.ok(sources.some(s => s.label === baseline), "Unknown control " + baseline);
  const keys = Object.keys(rows[0].metrics).sort();
  for (const [i, row] of rows.entries()) {
    const round = Math.floor(i / sources.length);
    assert.equal(row.round, round + 1);
    assert.equal(row.status, "PASS");
    assert.equal(row.label, order(sources, round)[i % sources.length]);
    assert.deepEqual(row.conditions, rows[0].conditions);
    assert.deepEqual(Object.keys(row.metrics).sort(), keys);
    assert.ok(Object.values(row.metrics).flat().every(value => Number.isFinite(value) && value >= 0));
    assert.equal(row.metrics.warm_get_ms.length, 3);
    assert.equal(row.metrics.warm_php_after_hook_ms.length, 3);
    assert.equal(row.activity.browser_errors, row.activity.sandbox_blocks);
    const source = sources.find(s => s.label === row.label);
    verifyModules(source, row.activity.modules, row.activity.driver);
    const active = name => {
      const counters = row.activity[name];
      assert.equal(counters?.length, 4, name);
      assert.ok(counters.every(value => Number.isInteger(value) && value > 0));
    };
    if (source.modules?.length) active("driver_calls");
    else assert.equal(row.activity.driver_calls, undefined);
    if (source.extension) {
      for (const name of ["connections", "scans", "classifications"]) active(name);
    } else assert.equal(row.activity.scans, undefined);
    const weights = source.backend === "sqlite" ? null : Boolean(source.features?.includes("unicode"));
    assert.equal(row.activity.native_weights, weights);
  }
  const metrics = {};
  for (const name of keys) {
    const blocks = label => rows.filter(r => r.label === label).map(r => [r.metrics[name]].flat());
    const control = blocks(baseline).map(median);
    metrics[name] = {};
    for (const { label } of sources) {
      const values = blocks(label);
      const summary = stats(values.flat());
      if (summary.n < 20) summary.p95 = null;
      if (["warm_get_ms", "workflow_ms"].includes(name)) summary.per_second = 1000 / summary.median;
      if (label !== baseline) {
        Object.assign(summary, paired(control, values.map(median)));
        for (const reductions of [summary.paired_reduction, summary.paired_reduction_pct]) {
          if (reductions && reductions.n < 20) reductions.p95 = null;
        }
      }
      metrics[name][label] = summary;
    }
  }
  const { app, release, mode } = sources[0];
  return { app, release, mode, host, baseline, browser, rounds, conditions: rows[0].conditions, metrics };
}

const [, , baseline, ...inputs] = process.argv;
const compact = inputs[0] === "--compact";
if (compact) inputs.shift();
assert.ok(inputs.length > 0, "report.mjs BASELINE_LABEL [--compact] INPUT.jsonl [...]");
// Each bench.mjs header starts a new application, even in a concatenated archive.
const result = inputs.flatMap(file => {
  const runs = [];
  for (const line of readFileSync(file, "utf8").trim().split("\n")) {
    const row = JSON.parse(line);
    if (row.sources) runs.push([]);
    assert.ok(runs.length, "Expected a benchmark header");
    runs.at(-1).push(row);
  }
  return runs.map(run => summarize(run, baseline));
});
const round = (key, value) =>
  typeof value === "number" && !Number.isInteger(value) ? Number(value.toFixed(5)) : value;
if (!compact) {
  console.log(JSON.stringify(result, round, 2));
} else {
  // Keep the full distributions in the input and the complete report
  // reproducible. The review table needs a single record per deployment.
  for (const { app, release, mode, rounds, metrics } of result) {
    for (const label of Object.keys(metrics.workflow_ms)) {
      const median = Object.fromEntries(Object.entries(metrics).map(([k, v]) => [k, v[label].median]));
      const out = { app, release, mode, rounds, baseline, label, median };
      for (const key of ["to_dashboard_ms", "warm_get_ms", "workflow_ms"]) {
        const { n, mad, p95, per_second, pairs_lower, pairs_higher, pairs_equal,
          paired_reduction, paired_reduction_pct } = metrics[key][label];
        out[key] = { n, mad, p95, per_second, pairs_lower, pairs_higher, pairs_equal, saved_ms: paired_reduction?.median,
          saved_pct: paired_reduction_pct?.median, saved_mad_pct: paired_reduction_pct?.mad,
          interval_pct: paired_reduction_pct?.median_interval };
      }
      console.log(JSON.stringify(out, round));
    }
  }
}
