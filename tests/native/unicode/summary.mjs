export const round = x => Math.round(x * 1e6) / 1e6;
function median(values) {
  values.sort((a, b) => a - b);
  const n = values.length;
  return (values[Math.floor((n - 1) / 2)] + values[Math.floor(n / 2)]) / 2;
}

// Keep independent process pairs separate from repeated queries in the same process.
export function paired(before, after, blocks) {
  const width = before.length / blocks;
  if (!Number.isInteger(width) || !width || before.length !== after.length) throw Error("Incomplete comparison");
  const saved = [], percentages = [];
  for (let i = 0; i < before.length; i += width) {
    const baseline = median(before.slice(i, i + width));
    const delta = baseline - median(after.slice(i, i + width));
    saved.push(delta);
    percentages.push(100 * delta / baseline);
  }
  return { blocks, faster: saved.filter(ms => ms > 0).length,
    median_saved_ms: round(median(saved)), median_saved_pct: round(median(percentages)) };
}

export function summary(values, baseline) {
  const n = values.length;
  const center = median(values);
  const mean = values.reduce((a, b) => a + b) / n;
  const sd = Math.sqrt(values.reduce((a, b) => a + (b - mean) ** 2, 0) / n);
  const result = { n, median_ms: round(center), p95_ms: n >= 20 ? round(values[Math.ceil(n * .95) - 1]) : null,
    cv_pct: round(sd / mean * 100), ops_per_s: round(1000 / mean) };
  if (baseline) {
    result.saved_ms = round(baseline.median_ms - result.median_ms);
    result.saved_pct = round(100 * result.saved_ms / baseline.median_ms);
  }
  return result;
}
