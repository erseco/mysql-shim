import assert from "node:assert/strict";
import { test } from "node:test";
import { check, order } from "./blocks.mjs";
import { median, paired } from "./stats.mjs";

test("each full design balances positions, adjacency and reverse pairs", () => {
  for (const n of [2, 3, 4, 8, 10, 11]) {
    const arms = Array.from({ length: n }, (_, label) => ({ label }));
    const rows = Array.from({ length: n % 2 ? 2 * n : n }, (_, round) => order(arms, round));
    const repeats = rows.length / n;
    for (let i = 0; i < rows.length; i += 2) assert.deepEqual(rows[i], [...rows[i + 1]].reverse());
    for (const { label: a } of arms) {
      for (const { label: b } of arms) {
        assert.equal(rows.filter(row => row[a] === b).length, repeats);
        assert.equal(rows.filter(row => row[row.indexOf(a) + 1] === b).length, a === b ? 0 : repeats);
      }
    }
  }
});

test("ten blocks on nine deployments reverse every comparison and cover all neighbours", () => {
  const arms = Array.from({ length: 9 }, (_, label) => ({ label }));
  const rows = Array.from({ length: 10 }, (_, round) => order(arms, round));
  for (const { label: a } of arms) {
    for (const { label: b } of arms) {
      if (a === b) continue;
      assert.equal(rows.filter(row => row.indexOf(a) < row.indexOf(b)).length, 5);
      const neighbours = rows.filter(row => row[row.indexOf(a) + 1] === b);
      assert.ok(neighbours.length === 1 || neighbours.length === 2);
    }
  }
});

test("reject mixed releases, active instrumentation, driver-specific PHP or package changes", () => {
  const php = "b".repeat(64), changed = "d".repeat(64);
  const control = {
    app: "moodle", release: "4.5", revision: "a".repeat(40), label: "php",
    mode: "normal", backend: "portable", instrumented: false,
    runtime: "3.1.71", playwright: "1.66.1", library_revision: "c".repeat(40),
    override_sha256: php, installed_sha256: php, bundle_sha256: "f".repeat(64),
  };
  const client = { ...control, label: "stock", backend: "mysqlnd" };
  check([control, client]);
  const overlay = { ...client, expressions_revision: "e".repeat(40), override_sha256: changed,
    installed_sha256: changed, bundle_sha256: changed };
  check([control, overlay]);
  assert.throws(() => check([control, { ...overlay, expressions_revision: "invalid" }]));
  for (const update of [
    { mode: "install" }, { release: "5.3" }, { instrumented: true },
    { override_sha256: changed, installed_sha256: changed },
    { installed_sha256: changed }, { bundle_sha256: changed }, { label: control.label },
  ]) assert.throws(() => check([control, { ...client, ...update }]));
});

test("use request medians per block and leave zero baselines unscaled", () => {
  const pair = paired([[1, 2, 9], [3, 4, 100]].map(median), [[7, 1, 1], [1, 3, 5]].map(median));
  assert.equal(pair.paired_reduction_pct.n, 2);
  assert.equal(pair.paired_reduction_pct.median, 37.5);
  assert.equal(pair.paired_reduction_pct.mad, 12.5);
  assert.equal(paired([0, 2], [1, 2]).paired_reduction_pct, null);
});
