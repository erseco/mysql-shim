import assert from "node:assert/strict";

const sorted = x => [...x].sort((a, b) => a - b);
export function median(values) {
  const x = sorted(values);
  const mid = Math.floor(x.length / 2);
  return x.length % 2 ? x[mid] : (x[mid - 1] + x[mid]) / 2;
}

export function stats(values) {
  assert.ok(values.length > 0 && values.every(Number.isFinite));
  const m = median(values);
  return { n: values.length, median: m, p95: sorted(values)[Math.ceil(values.length * 0.95) - 1],
    mad: median(values.map(value => Math.abs(m - value))) };
}

// Compare like-numbered blocks. For repeated warm requests the block median
// is one observation. Never count them as independent browser starts.
export function paired(control, candidate) {
  assert.ok(control.length && control.length === candidate.length);
  const delta = control.map((value, i) => value - candidate[i]);
  const changes = control.every(x => x > 0) ? delta.map((d, i) => 100 * d / control[i]) : null;
  const percent = changes && stats(changes);
  // Two-sided sign intervals for the recorded sample sizes. The lower
  // rank is the largest k with P(Binomial(n, 1/2) < k) <= 0.025.
  const rank = { 10: 2, 22: 6, 32: 10 }[changes?.length];
  if (rank) {
    const ranks = sorted(changes);
    percent.median_interval = [ranks[rank - 1], ranks.at(-rank)];
  }
  const lower = delta.filter(value => value > 0).length;
  const higher = delta.filter(value => value < 0).length;
  return { paired_reduction: stats(delta), paired_reduction_pct: percent,
    pairs_lower: lower, pairs_higher: higher, pairs_equal: delta.length - lower - higher };
}
