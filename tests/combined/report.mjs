// Statistics of the paired rounds that rounds.mjs wrote.
//
//   node report.mjs <rounds.jsonl>...             a JSON summary
//   node report.mjs --markdown <rounds.jsonl>...  the same as tables
//
// Sign convention: a difference is candidate minus baseline and a ratio is
// candidate over baseline, so a positive difference or a ratio above 1 means
// that the candidate is slower or larger.
import { readFileSync } from "node:fs";
import { fileURLToPath } from "node:url";
import { median, stats } from "../native/apps/stats.mjs";

export const SEED = 20261229;
export const RESAMPLES = 10000;
// What counts as a change, decided before measuring: 5 % for time and memory, 2 % for storage.
const THRESHOLD = { storage: 0.02 };

// mulberry32, so that the resamples are the same on every machine.
export function random(seed) {
  let a = seed >>> 0;
  return () => {
    a = (a + 0x6d2b79f5) >>> 0;
    let t = Math.imul(a ^ (a >>> 15), a | 1);
    t ^= t + Math.imul(t ^ (t >>> 7), t | 61);
    return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
  };
}

// Percentile interval at 95 % of a statistic of the pairs, resampling whole rounds.
export function bootstrap(pairs, statistic, seed = SEED, resamples = RESAMPLES) {
  const next = random(seed);
  const values = Array.from({ length: resamples }, () =>
    statistic(pairs.map(() => pairs[Math.floor(next() * pairs.length)]))).sort((a, b) => a - b);
  return [values[Math.floor(0.025 * resamples)], values[Math.ceil(0.975 * resamples) - 1]];
}

const difference = pairs => median(pairs.map(([b0, c]) => c - b0));
const ratio = pairs => median(pairs.map(([, c]) => c)) / median(pairs.map(([b0]) => b0));

export function compare(pairs, threshold = 0.05) {
  const r = ratio(pairs);
  const interval = bootstrap(pairs, ratio);
  const reading = interval[0] > 1 && r > 1 + threshold ? "higher"
    : interval[1] < 1 && r < 1 / (1 + threshold) ? "lower" : "no measurable change";
  return { n: pairs.length, b0: stats(pairs.map(pair => pair[0])), c: stats(pairs.map(pair => pair[1])),
    difference: difference(pairs), difference_interval: bootstrap(pairs, difference),
    ratio: r, ratio_interval: interval,
    pairs_lower: pairs.filter(([b0, c]) => c < b0).length, pairs_higher: pairs.filter(([b0, c]) => c > b0).length,
    reading };
}

// The numbers of one run, by measure. A flow that failed and a value the browser does not give are left out.
function measures(result) {
  const found = {};
  for (const flow of result.flows) if (flow.ok) found[`time: ${flow.name} (ms)`] = flow.ms;
  const add = (name, value) => { if (value !== null && value !== undefined) found[name] = value; };
  add("memory: JS heap peak (bytes)", result.memory?.jsHeapPeakBytes);
  add("memory: WebAssembly memory (bytes)", result.memory?.wasmMemoryBytes);
  add("storage: database (bytes)", result.storage?.databaseBytes);
  return found;
}

export function summarize(lines) {
  const attempts = lines.map(line => JSON.parse(line));
  const rounds = attempts.filter(entry => !entry.excluded);
  const arm = (round, name) => round.runs.find(run => run.arm === name).result;
  const pairs = {}, failures = {};
  let sameWork = 0;
  for (const round of rounds) {
    const b0 = arm(round, "b0"), c = arm(round, "c");
    const left = measures(b0), right = measures(c);
    for (const name in left) if (name in right) (pairs[name] ??= []).push([left[name], right[name]]);
    for (const [name, result] of [["b0", b0], ["c", c]]) {
      for (const flow of result.flows) if (!flow.ok) ((failures[flow.name] ??= { b0: 0, c: 0 })[name]++);
    }
    if (b0.statements !== null && b0.statements === c.statements) sameWork++;
  }
  const first = rounds[0] && arm(rounds[0], "b0");
  return { app: first?.app, browser: first?.browser, browserVersion: first?.browserVersion,
    attempts: attempts.length, valid: rounds.length,
    excluded: attempts.filter(entry => entry.excluded).map(entry => ({ attempt: entry.attempt, reason: entry.excluded })),
    orders: Object.fromEntries(["AB", "BA"].map(order => [order, rounds.filter(round => round.order === order).length])),
    rounds_with_the_same_statement_count: sameWork, failures,
    bootstrap: { seed: SEED, resamples: RESAMPLES, method: "percentile, whole rounds resampled" },
    measures: Object.fromEntries(Object.entries(pairs).map(([name, list]) =>
      [name, compare(list, THRESHOLD[name.split(":")[0]])])) };
}

// Three significant digits below 1, so that a statement of a few microseconds is not printed as 0.00 ms.
const number = value => Math.abs(value) >= 100 ? value.toFixed(0) : Math.abs(value) >= 1 || value === 0 ? value.toFixed(2) : value.toPrecision(3);
export function markdown(summary) {
  const rows = Object.entries(summary.measures).map(([name, m]) => `| ${name} | ${m.n} | ${number(m.b0.median)} (${number(m.b0.mad)})`
    + ` | ${number(m.c.median)} (${number(m.c.mad)}) | ${m.n >= 20 ? `${number(m.b0.p95)} / ${number(m.c.p95)}` : "n/a"}`
    + ` | ${number(m.difference)} [${m.difference_interval.map(number).join(", ")}]`
    + ` | ${m.ratio.toFixed(3)} [${m.ratio_interval.map(value => value.toFixed(3)).join(", ")}]`
    + ` | ${m.pairs_lower}/${m.n} | ${m.reading} |`);
  const failed = Object.entries(summary.failures).map(([flow, n]) => `${flow}: baseline ${n.b0}, candidate ${n.c}`);
  return [`### ${summary.app}, ${summary.browser} ${summary.browserVersion}`, "",
    `${summary.valid} valid rounds of ${summary.attempts} attempts (AB ${summary.orders.AB}, BA ${summary.orders.BA});`
      + ` ${summary.excluded.length} excluded${summary.excluded.map(entry => ` (${entry.reason})`).join("")}.`
      + ` Same number of statements in both arms in ${summary.rounds_with_the_same_statement_count} rounds.`
      + ` Flows that failed: ${failed.length ? failed.join("; ") : "none"}.`, "",
    "| Measure | Pairs | Baseline median (MAD) | Candidate median (MAD) | p95 baseline / candidate | Candidate − baseline [95 %] | Ratio [95 %] | Pairs where the candidate is lower | Reading |",
    "|---|---|---|---|---|---|---|---|---|", ...rows, ""].join("\n");
}

if (process.argv[1] === fileURLToPath(import.meta.url)) {
  const files = process.argv.slice(2).filter(arg => arg !== "--markdown");
  const summaries = files.map(file => summarize(readFileSync(file, "utf8").trim().split("\n")));
  console.log(process.argv.includes("--markdown") ? summaries.map(markdown).join("\n") : JSON.stringify(summaries, null, 2));
}
