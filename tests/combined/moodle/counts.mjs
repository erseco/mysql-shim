#!/usr/bin/env node
// The export of an arm: every check counted by its outcome against B0, for each browser, and
// what was not run, with the reason.
//
//   node counts.mjs <results of the arm> <arm> > counts.json      (B0's are beside this file)
//
// A check is a test of the host's suites or of Moodle's PHPUnit, a stage of a flow, or a
// stage of a plugin. "fixed": it did not pass on B0 and passes. "regression": the other way
// round, or it passes less (partial). B0 ran the flows and the plugins in Chromium only: the
// other browsers are compared with that run. The values inside the checks: *-against-b0.json.

import { existsSync, readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

const here = dirname(fileURLToPath(import.meta.url));
const [dir, arm] = process.argv.slice(2);
const read = (file) => (existsSync(file) ? JSON.parse(readFileSync(file, "utf8")) : null);
const mine = (name) => read(join(dir, name));
const BROWSERS = ["chromium", "firefox", "webkit"];
const RANK = { fail: 0, failed: 0, errored: 0, skipped: 1, partial: 2, "n/a": 3, pass: 3, passed: 3 };
const outcome = (before, after) => (before === after ? "as before" : before === undefined ? "new check" : after === undefined ? "not reached" : RANK[after] > RANK[before] ? "fixed" : RANK[after] < RANK[before] ? "regression" : "as before");
const tally = (list) => list.reduce((all, key) => ({ ...all, [key]: (all[key] || 0) + 1 }), {});
const suffix = (browser) => (browser === "chromium" ? "" : `-${browser}`);

const out = { arm, bridgeSha256: mine("identity.json")?.[0]?.library?.installedSha256 ?? null, browsers: {} };

// Moodle's own PHPUnit, native: no browser.
const phpunit = mine(`dml-ddl-${arm}.json`);
if (phpunit) {
  const before = read(join(here, "dml-ddl-b0.json"));
  out.phpunit = {};
  for (const suite of ["dml", "ddl"]) {
    const status = (report) => new Map(report.bridge[suite].notPassing.map((test) => [test.name, test.status]));
    const [a, b] = [status(before), status(phpunit)];
    const names = new Set([...a.keys(), ...b.keys()]);
    const changed = [...names].map((name) => ({ test: name, b0: a.get(name) ?? "passed", now: b.get(name) ?? "passed" })).map((row) => ({ ...row, outcome: outcome(row.b0, row.now) }));
    const counts = tally(changed.map((row) => row.outcome));
    out.phpunit[suite] = { tests: phpunit.bridge[suite].tests, passed: phpunit.bridge[suite].passedInJunit, byOutcome: { ...counts, "as before": (counts["as before"] || 0) + phpunit.bridge[suite].tests - names.size }, notPassing: [...b.entries()].map(([test, s]) => `${test}: ${s}`), changed: changed.filter((row) => row.outcome !== "as before") };
  }
}

const suites = mine("suites.json");
if (suites?.suites.unit) out.hostUnitAndLint = { unit: { tests: suites.suites.unit.tests, pass: suites.suites.unit.pass, fail: suites.suites.unit.fail }, lintExit: suites.suites.lint?.exit, outcome: "as before" };
for (const [name, file] of [["values of the core flows", "core"], ["values of the plugins", "plugins"]]) {
  for (const browser of BROWSERS) {
    const compared = mine(browser === "chromium" ? `${file}-against-b0.json` : `${file}-${browser}-against-b0.json`);
    if (compared) ((out.valuesByOutcome ??= {})[name] ??= {})[browser] = { values: compared.values, ...compared.counts };
  }
}
const cases = mine("sql-cases.json");
if (cases) out.sqlCases = { statements: cases.statements, asMySQL: cases.asMySQL, byOutcome: cases.finalAgainstB0 };
const core0 = read(join(here, "results/b0/core-b0.json"));
const plugins0 = read(join(here, "plugins-b0.json"));
const inventory = read(join(here, "plugins.json"));
for (const browser of BROWSERS) {
  const entry = {};
  // On B0 every test of the host's suites passed.
  if (suites) entry.hostSuites = Object.fromEntries(Object.entries(suites.suites).filter(([, s]) => s.tests?.length).map(([name, s]) => [name, tally(s.tests.filter((t) => t.browser === browser).map((t) => (t.verdict === "passed" ? "as before" : t.verdict === "flaky" ? "flaky" : "regression")))]));
  const core = mine(`core-${arm}${suffix(browser)}.json`);
  if (core) {
    const rows = Object.entries(core.flows).flatMap(([flow, f]) => f.stages.map((s) => {
      const before = core0.flows[flow]?.stages.find((x) => x.stage === s.stage)?.status;
      return { check: `${flow}: ${s.stage}`, b0: before, now: s.status, outcome: outcome(before, s.status), why: s.reason || s.error?.slice(0, 300) };
    }));
    entry.coreFlows = { browser: core.browser, stages: rows.length, byStatus: tally(rows.map((r) => r.now)), byOutcome: tally(rows.map((r) => r.outcome)), sqlErrors: Object.values(core.flows).reduce((n, f) => n + f.sqlErrors.length, 0), changed: rows.filter((r) => r.outcome !== "as before") };
  }
  const plugins = mine(`plugins-${arm}${suffix(browser)}.json`);
  if (plugins) {
    const list = Object.values(plugins.plugins);
    const stages = list.flatMap((p) => p.stages.map((s) => {
      const before = plugins0.plugins[p.component]?.stages.find((x) => x.stage === s.stage)?.status;
      return { check: `${p.component}: ${s.stage}`, b0: before, now: s.status, outcome: outcome(before, s.status), why: s.reason || s.error?.slice(0, 300) };
    }));
    const verdicts = list.map((p) => ({ plugin: p.component, b0: plugins0.plugins[p.component]?.classification, now: p.classification, basis: p.classificationBasis }));
    const all = Object.keys(plugins0.plugins);
    entry.plugins = {
      browser: plugins.browser, plugins: list.length, byVerdict: tally(list.map((p) => p.classification)),
      verdictsAsOnB0: verdicts.filter((v) => v.b0 === v.now).length, verdictsChanged: verdicts.filter((v) => v.b0 !== v.now),
      stages: stages.length, stagesByOutcome: tally(stages.map((s) => s.outcome)), stagesChanged: stages.filter((s) => s.outcome !== "as before"),
      sqlErrors: list.reduce((n, p) => n + (p.sqlErrors?.length || 0), 0),
      verdicts: Object.groupBy(verdicts, (v) => v.now),
      notRun: all.filter((name) => !plugins.plugins[name]).map((name) => ({ plugin: name, why: "breadth is Chromium only; not in the depth list" })),
    };
    for (const key of Object.keys(entry.plugins.verdicts)) entry.plugins.verdicts[key] = entry.plugins.verdicts[key].map((v) => v.plugin);
  }
  const together = mine(`together-${arm}-${browser}.json`);
  if (together) entry.together = { set: together.set, stages: together.stages.length, byStatus: tally(together.stages.map((s) => s.status)), sqlErrors: together.sqlErrors.length, notPassing: together.stages.filter((s) => s.status !== "pass").map((s) => ({ stage: s.stage, status: s.status, why: s.reason || s.error?.slice(0, 300) })), b0: "this check is new: it was not run on B0" };
  // The same set in one page, where the host's PHP-WASM runs out of descriptors (open-files.mjs).
  const whole = Object.fromEntries([arm, "b0"].map((one) => [one, mine(`together-${one}-${browser}-whole.json`)]).filter(([, run]) => run));
  if (Object.keys(whole).length) entry.togetherInOnePage = Object.fromEntries(Object.entries(whole).map(([one, run]) => [one, { byStatus: tally(run.stages.map((s) => s.status)), phpOfTheHostRestarted: run.restarts.map((r) => ({ stage: r.stage, afterRequests: r.afterRequests, why: /No file descriptors/.test(r.line) ? "No file descriptors available" : r.line.slice(0, 200) })), notPassing: run.stages.filter((s) => ["fail", "partial"].includes(s.status)).map((s) => s.stage) }]));
  const first = mine(`together-${arm}-${browser}-first-try.json`);
  if (first) entry.together.earlierTry = { byStatus: tally(first.stages.map((s) => s.status)), notPassing: first.stages.filter((s) => s.status === "fail").map((s) => ({ stage: s.stage, why: s.error?.slice(0, 200) })) };
  if (Object.keys(entry).length) out.browsers[browser] = entry;
}
out.pluginsNotInAnyRun = inventory.cohort.filter((r) => !r.eligible).map((r) => ({ plugin: r.component, rank: r.rawRank, why: r.exclusionReason }));
process.stdout.write(`${JSON.stringify(out, null, 1)}\n`);
