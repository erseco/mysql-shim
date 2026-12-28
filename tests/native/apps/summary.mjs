// Summarize complete, alternating pairs only. Keep the underlying JSONL.
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";

import { median, paired, stats } from "./stats.mjs";

function checkSample(sample, source) {
  const accelerated = source.backend === "accelerated";
  assert.equal(sample.requests_ms.length, 4);
  assert.equal(sample.warm.length, 4);
  assert.equal(sample.page_errors, 0);
  assert.equal(sample.console_errors, sample.sandbox_blocks);
  for (const probe of [sample.initial, sample.reopened]) {
    assert.equal(Boolean(probe.native), accelerated);
    if (accelerated) {
      assert.equal(probe.native.extension, source.extension.name);
      assert.equal(probe.native.version, source.extension.version);
      assert.equal(probe.native.php_version, probe.php);
      assert.equal(probe.native.sqlite_callbacks, true);
    }
    for (const key of ["php", "sqlite", "integer_bytes"]) {
      assert.ok(probe[key]);
      assert.equal(probe[key], sample.initial[key]);
    }
  }
  for (const counters of sample.warm) {
    assert.ok(counters.peak_php_bytes > 0);
    for (const key of ["connections", "scans", "classifications"]) {
      if (accelerated) assert.ok(counters[key] > 0);
      else assert.equal(counters[key], 0);
    }
  }
}

function summarize(path) {
  const [meta, ...rows] = readFileSync(path, "utf8").trim().split("\n").map(line => JSON.parse(line));
  const { sources, pairs } = meta;
  assert.ok(Number.isInteger(pairs) && pairs > 0);
  assert.deepEqual(sources.map(s => s.backend), ["portable", "accelerated"]);
  for (const key of ["app", "release", "revision", "runtime", "playwright", "source_sha256", "override_sha256"]) {
    assert.equal(sources[0][key], sources[1][key], key);
  }
  assert.equal(rows.length, 2 * pairs, "Incomplete measurements");
  let runtime;
  for (const [i, row] of rows.entries()) {
    assert.equal(row.status, "PASS");
    assert.equal(row.pair, Math.floor(i / 2) + 1);
    const source = sources[[0, 1, 1, 0][i % 4]];
    assert.equal(row.backend, source.backend);
    checkSample(row.sample, source);
    const { php, sqlite, integer_bytes } = row.sample.initial;
    const versions = [row.sample.browser, php, sqlite, integer_bytes];
    runtime ??= versions;
    assert.deepEqual(versions, runtime);
  }
  const metrics = {
    runtime_ms: r => r.sample.starts_ms[0],
    extract_ms: r => r.sample.phases_ms.extract[0],
    login_ms: r => r.sample.phases_ms.login[0],
    boot_ms: r => r.sample.boot_ms,
    first_get_ms: r => r.sample.requests_ms[0],
    warm_get_ms: r => r.sample.requests_ms.slice(1),
    reload_ms: r => r.sample.reload_ms,
    workflow_ms: r => r.workflow_ms,
    linear_bytes: r => Math.max(...r.sample.linear_bytes),
    php_bytes: r => Math.max(...r.sample.warm.map(s => s.peak_php_bytes)),
    load_1m: r => r.load[0],
  };
  if (sources[0].app === "moodle") {
    metrics.snapshot_ms = r => r.sample.phases_ms.snapshot[0];
    metrics.blueprint_ms = r => r.sample.phases_ms.blueprint[0];
  } else metrics.install_ms = r => r.sample.phases_ms.install[0];
  const result = {};
  for (const [name, get] of Object.entries(metrics)) {
    const arms = sources.map(source => rows.filter(row => row.backend === source.backend));
    const [portable, accelerated] = arms.map(group => stats(group.flatMap(get)));
    const improvement_pct = portable.median ? 100 * (1 - accelerated.median / portable.median) : null;
    // Keep repeated GETs from one browser together for this paired statistic.
    const [control, candidate] = arms.map(group => group.map(row => median([get(row)].flat())));
    result[name] = { portable, accelerated, improvement_pct, ...paired(control, candidate) };
  }
  return { app: sources[0].app, browser: meta.browser, pairs, metrics: result };
}

assert.ok(process.argv.length > 2, "Supply at least one captured workload");
console.log(JSON.stringify(process.argv.slice(2).map(summarize), null, 2));
