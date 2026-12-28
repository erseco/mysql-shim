// Recompute matched comparisons from the numeric observations in CONTROLLED.md.
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { paired, stats } from "./stats.mjs";

function compare(file, groups, keys, variants, total, rounds = 10) {
  const csv = readFileSync(new URL("./results/controlled/" + file + ".csv", import.meta.url), "utf8");
  assert.doesNotMatch(csv, /["\r]/u, "Expected unquoted numeric rows and short labels");
  const [header, ...lines] = csv.trimEnd().split("\n").map(line => line.split(","));
  const records = lines.map(cells => {
    assert.equal(cells.length, header.length);
    return Object.fromEntries(header.map((k, i) => [k, cells[i]]));
  });
  const grouped = Map.groupBy(records, r => groups.map(k => r[k]).join("/"));
  assert.equal(grouped.size, total, file);
  for (const [group, rows] of grouped) {
    assert.equal(rows.length, variants.length * rounds);
    const blocks = variants.map(arm => {
      const pairs = rows.filter(r => (r.arm ?? r.mode ?? r.label) === arm);
      assert.deepEqual(pairs.map(r => Number(r.pair ?? r.round)), Array.from({ length: rounds }, (_, i) => i + 1));
      return pairs;
    });
    for (const metric of keys ?? header.slice(2)) {
      const values = blocks.map(block => block.map(r => {
        assert.ok(r[metric] && Number.isFinite(+r[metric]) && +r[metric] >= 0);
        return +r[metric];
      }));
      for (const [index, arm] of variants.entries()) {
        const out = { file, group, metric, arm, ...stats(values[index]) };
        if (index && arm !== "p0") {
          out.vs = {};
          for (const control of variants[0] === "p1" ? variants.slice(0, index) : [variants[0]]) {
            out.vs[control] = paired(values[variants.indexOf(control)], values[index]);
          }
        }
        // No tail estimate from five or ten pairs.
        console.log(JSON.stringify(out, (k, v) => k === "p95" ? undefined : v));
      }
    }
  }
}

const primary = ["p1", "p2", "m1", "m2"];
compare("sql", ["app", "rt"], ["query", "cpu", "peak", "wall"], [...primary, "p0"], 8);
compare("profiles", ["app", "rt"], ["allExpressions", "query", "peak"], ["p1", "p2"], 8, 5);
compare("micro", ["rt"], ["simple", "complex", "lookup"], ["p1", "p2"], 2);
for (const app of ["fs", "om", "m53"]) compare("steps-" + app, [], null, primary, 1);
compare("easyadmin", ["runtime", "rows"], ["elapsedMs", "extraPeakPhpBytes"], ["buffered", "cursor"], 6);
compare("exports", ["runtime", "rows", "bytesPerRow", "pass"],
  ["firstRowMs", "lastRowMs", "totalMs", "extraPeakPhpBytes", "processPeakBytes"],
  ["buffered", "cursor", "translated", "generator", "batch", "pdo", "mysqlnd-buffered", "mysqlnd", "delegated"], 30);
