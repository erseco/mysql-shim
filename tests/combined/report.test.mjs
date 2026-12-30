import assert from "node:assert/strict";
import { test } from "node:test";
import { bootstrap, compare, markdown, random, summarize } from "./report.mjs";

const run = (arm, ms, bytes, ok = true) => ({ arm, excluded: null, result: { app: "demo", browser: "chromium",
  browserVersion: "1", flows: [{ name: "cold-start", ok, ms }], statements: 10,
  memory: { jsHeapPeakBytes: null, wasmMemoryBytes: bytes }, storage: { databaseBytes: 4096 }, harness: { ok: true } } });
const round = (attempt, order, b0, c, excluded = null) =>
  JSON.stringify({ attempt, order, excluded, runs: excluded ? [] : [run("b0", b0, 100), run("c", c, 100)] });

test("the resamples do not depend on the machine", () => {
  const next = random(1);
  assert.deepEqual([next(), next()].map(value => value.toFixed(6)), ["0.627074", "0.002736"]);
  const pairs = [[10, 12], [11, 12], [9, 13], [10, 11]];
  assert.deepEqual(bootstrap(pairs, list => list[0][1] - list[0][0]), bootstrap(pairs, list => list[0][1] - list[0][0]));
});

test("a candidate that is a fifth slower in every round reads as higher, and its mirror as lower", () => {
  const slower = Array.from({ length: 32 }, (_, i) => [100 + i, 1.2 * (100 + i)]);
  const result = compare(slower);
  assert.equal(result.reading, "higher");
  assert.equal(result.ratio.toFixed(2), "1.20");
  assert.ok(result.ratio_interval[0] > 1 && result.difference_interval[0] > 0);
  assert.deepEqual([result.pairs_lower, result.pairs_higher], [0, 32]);
  assert.equal(compare(slower.map(([b0, c]) => [c, b0])).reading, "lower");
});

test("a difference below the threshold, or an interval that includes 1, is no measurable change", () => {
  assert.equal(compare(Array.from({ length: 32 }, (_, i) => [100 + i, 1.03 * (100 + i)])).reading, "no measurable change");
  assert.equal(compare(Array.from({ length: 32 }, (_, i) => [100 + i, 1.03 * (100 + i)]), 0.02).reading, "higher");
  assert.equal(compare(Array.from({ length: 10 }, (_, i) => [100, i % 2 ? 150 : 60])).reading, "no measurable change");
});

test("excluded rounds, failed flows and missing values are counted and not measured", () => {
  const summary = summarize([round(0, "AB", 100, 110), round(1, "BA", 0, 0, "load average 5.00 at the start"),
    round(2, "BA", 100, 120), JSON.stringify({ attempt: 3, order: "AB", excluded: null,
      runs: [run("c", 100, 100, false), run("b0", 100, 100)] })]);
  assert.deepEqual([summary.attempts, summary.valid, summary.excluded.length], [4, 3, 1]);
  assert.deepEqual(summary.orders, { AB: 2, BA: 1 });
  assert.deepEqual(summary.failures, { "cold-start": { b0: 0, c: 1 } });
  assert.equal(summary.measures["time: cold-start (ms)"].n, 2);
  assert.equal(summary.measures["memory: JS heap peak (bytes)"], undefined);
  assert.equal(summary.measures["storage: database (bytes)"].reading, "no measurable change");
  assert.equal(summary.rounds_with_the_same_statement_count, 3);
  assert.match(markdown(summary), /2 \| 100 \(0\.00\) \| 115 \(5\.00\) \| n\/a/);
});
