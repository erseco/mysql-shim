// Summarize only the separate instrumented request reports. The percentages
// describe the profiled request mix, never the release benchmark's timings.
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { conditions } from "./blocks.mjs";

const inputs = process.argv.slice(2);
assert.ok(inputs.length > 0, "components.mjs REPORT.json [REPORT.json ...]");
const groups = new Map();
for (const path of inputs) {
  const report = JSON.parse(readFileSync(path, "utf8"));
  assert.equal(report.status, "PASS");
  assert.equal(report.scope, "measurement");
  assert.equal(report.instrumented, true);
  assert.equal(report.tests.length, 1);
  const { app, release, revision, label, library_revision, profile_sha256, installed_sha256 } = report;
  const { sample } = report.tests[0];
  const key = [app, release, label].join("/");
  const source = { app, release, revision, label, library_revision, profile_sha256, installed_sha256,
    conditions: conditions(sample) };
  const entry = groups.get(key) ?? { source, samples: [] };
  assert.deepEqual(entry.source, source);
  assert.equal(sample.warm.length, 4);
  for (const [i, request] of sample.warm.entries()) {
    if (i === 0) continue;
    const { ms, calls } = request.sql;
    const wall = sample.requests_ms[i], php = request.php_after_hook_us / 1000;
    assert.ok(php > 0 && wall > 0 && calls.engineOther > 0);
    for (const values of [ms, calls]) {
      for (const [name, value] of Object.entries(values)) {
        assert.match(name, /^[A-Za-z0-9_:]+$/u);
        assert.ok(Number.isFinite(value) && value >= 0);
      }
    }
    const engine = Object.values(ms).reduce((a, b) => a + b, 0);
    assert.ok(engine > 0 && engine <= php);
    entry.samples.push({ wall, php, engine, ms, calls });
  }
  groups.set(key, entry);
}

const categories = {
  scanner: ["scan", "classify", "policy"],
  rewrite: ["rewrite", "names", "matches", "shape"],
  expressions: ["expressions", "tokenize", "balance"],
  metadata: ["canned", "schemaVersion", "metadata", "types", "columns", "columnMeta"],
  wordpress: ["translate", "lazyLoad", "wordpress", "ast", "lex", "parse"],
  sqlite: ["prepare", "execute"],
  rows: ["read"],
  other: ["direct", "engineOther", "errors"],
};
for (const { source, samples } of groups.values()) {
  const sum = name => samples.reduce((value, s) => value + s[name], 0);
  const engine = sum("engine"), php = sum("php"), wall = sum("wall");
  const parts = {};
  for (const { ms } of samples) {
    for (const [name, value] of Object.entries(ms)) {
      const area = name.startsWith("cmp:") ? "collation" : name.startsWith("fn:") ? "function" :
        Object.keys(categories).find(key => categories[key].includes(name));
      assert.ok(area, "Unclassified profile category " + name);
      parts[area] = (parts[area] ?? 0) + value;
    }
  }
  const distribution_pct = Object.fromEntries(Object.entries(parts).map(([k, v]) => [k, 100 * v / engine]));
  const summary = { distribution_pct, engine_php_pct: 100 * engine / php,
    engine_wall_pct: 100 * engine / wall, engine_free_wall_limit: wall / (wall - engine) };
  console.log(JSON.stringify({ source, summary, samples }, (key, value) =>
    typeof value === "number" && !Number.isInteger(value) ? Number(value.toFixed(6)) : value));
}
