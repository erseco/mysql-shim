import { readFileSync } from "node:fs";

// Each batch contributes equally to the distribution. Throughput uses the sum of all elapsed times.
function show(target, name, test, values, n = 1) {
  values.sort((a, b) => a - b);
  const size = values.length;
  const quantile = p => values[Math.ceil(p * size) - 1];
  const median = size % 2 ? quantile(0.5) : (values[size / 2 - 1] + values[size / 2]) / 2;
  const sum = values.reduce((a, b) => a + b, 0);
  const mean = sum / size;
  const sd = Math.sqrt(values.reduce((a, b) => a + (b - mean) ** 2, 0) / size);
  console.log([target, name, test, size, median, quantile(0.95), sd / mean * 100, 1000 * n / mean]
    .map(x => typeof x === "number" ? Number(x.toFixed(3)) : x).join(","));
}
console.log("target,backend,test,count,median_ms,p95_ms,cv_percent,operations_per_second");
for (const path of process.argv.slice(2)) {
  const { target, runs } = JSON.parse(readFileSync(path));
  for (const [name, { cold, warm }] of Object.entries(runs)) {
    show(target, name, "runtime", cold.map(s => s.startup_ms));
    show(target, name, "first", cold.map(s => s.first_ms));
    show(target, name, "cold_sum", cold.map(s => s.startup_ms + s.first_ms));
    if (target !== "node") show(target, name, "reload", cold.map(s => s.reload_ms));
    show(target, name, "request", warm.requests_ms);
    for (const [i, size] of [5000, 100, 5, 5].entries()) {
      show(target, name, ["scan_5000", "read_100", "sort_5", "lower_5"][i], warm.samples_ms.map(s => s[i]), size);
    }
  }
}
