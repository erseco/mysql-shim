// Produce a compact functional record. Never include request URLs, response
// bodies, raw errors, SQL or synthetic account details in checked-in reports.
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { measure, verifyBackend, verifyModules } from "./blocks.mjs";

const paths = process.argv.slice(2);
assert.ok(paths.length, "qualification.mjs REPORT.json [...]");
for (const path of paths) {
  const report = JSON.parse(readFileSync(path, "utf8"));
  const { app, release, revision, label, library_revision, backend, mode, plugins, browser, scope, status, tests } = report;
  assert.ok(label && !report.instrumented && tests.length > 0);
  assert.ok(status === "PASS" || status === "FAIL");
  const failed = tests.flatMap((test, i) => test.status === "passed" ? [] :
    [{ test: i + 1, line: test.failure ?? null, state: test.status }]);
  assert.ok(status !== "PASS" || failed.length === 0);
  for (const { line, state } of failed) {
    assert.ok(line === null || Number.isInteger(line));
    assert.match(state, /^[a-zA-Z]+$/u);
  }
  const hashes = { session: report.session_sha256, fixtures: plugins?.inputs_sha256 };
  if (report.static) {
    hashes.glue = report.static.glue.sha256;
    hashes.wasm = report.static.wasm.sha256;
  } else {
    for (const module of [report.extension, ...(report.modules ?? [])].filter(Boolean)) {
      assert.match(module.sha256, /^[0-9a-f]{64}$/u);
      hashes[module.name] = module.sha256;
    }
  }
  const out = { app, release, revision, label, library_revision, expressions_revision: report.expressions_revision,
    backend, mode, browser, scope, status,
    passed: tests.length - failed.length, total: tests.length, hashes };
  if (failed.length) out.failed = failed;
  if (plugins?.expire_hooks) out.expire_hooks = true;
  if (scope === "export") {
    out.original_constant = plugins.original_backup_constant;
    for (const [key, value] of Object.entries(tests[0].operation ?? {})) {
      assert.ok(["rows", "batches", "firstBatchPulls", "pulls", "driver_code"].includes(key));
      assert.ok(Number.isInteger(value) || value === null);
      out[key] = value;
    }
  }
  const sample = tests.find(test => test.sample)?.sample;
  if (status === "PASS" && ["measurement", "suite"].includes(scope)) assert.ok(sample);
  if (sample) {
    const verify = ["chromium", "chrome"].includes(browser) ? measure : verifyBackend;
    if (status === "PASS") verify(sample, report);
    else verifyModules(report, sample.initial.database.modules, sample.initial.driver);
    const total = key => sample.warm.reduce((n, r) => n + (r[key] ?? 0), 0);
    out.runtime = { browser: sample.browser, php: sample.initial.php, sqlite: sample.initial.sqlite,
      integer_bytes: sample.initial.integer_bytes, driver: sample.initial.driver,
      modules: sample.initial.database.modules, native_weights: sample.initial.database.native_weights,
      driver_calls: total("driver_calls"), scans: total("scans"), console_errors: sample.console_errors,
      sandbox_blocks: sample.sandbox_blocks, page_errors: sample.page_errors };
  }
  console.log(JSON.stringify(out));
}
