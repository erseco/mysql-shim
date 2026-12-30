// Paired rounds of one application: the baseline arm and the candidate arm,
// one after the other and never at the same moment, in the order AB, BA, BA, AB.
//
//   node rounds.mjs --script <perf-round.mjs> --b0 <arm> --c <arm> --out <rounds.jsonl>
//                   [--browser chromium] [--rounds 32] [--port 8491] [--max-load 4] [--timeout 1800]
//
// Every attempt is appended to the output, the excluded ones too, each with its
// reason. It stops at the asked number of valid rounds, or at twice that many
// attempts. A round is valid when the harness worked in both arms; a flow that
// fails in the application is a result, and report.mjs counts it.
import { spawnSync } from "node:child_process";
import { appendFileSync, existsSync, mkdtempSync, readFileSync, rmSync } from "node:fs";
import { loadavg, tmpdir } from "node:os";
import { join } from "node:path";
import { parseArgs } from "node:util";

const { values: o } = parseArgs({ options: {
  script: { type: "string" }, b0: { type: "string" }, c: { type: "string" }, out: { type: "string" },
  browser: { type: "string", default: "chromium" }, rounds: { type: "string", default: "32" },
  port: { type: "string", default: "8491" }, "max-load": { type: "string", default: "4" },
  timeout: { type: "string", default: "1800" },
} });
for (const name of ["script", "b0", "c", "out"]) if (!o[name]) throw new Error(`--${name} is required`);

const ORDERS = ["AB", "BA", "BA", "AB"];
const arms = { A: { name: "b0", dir: o.b0, port: Number(o.port) }, B: { name: "c", dir: o.c, port: Number(o.port) + 1 } };
const scratch = mkdtempSync(join(tmpdir(), "rounds-"));
const write = entry => appendFileSync(o.out, JSON.stringify(entry) + "\n");

function one(arm) {
  const file = join(scratch, `${arm.name}.json`);
  rmSync(file, { force: true });
  const started = Date.now();
  const run = spawnSync(process.execPath, [o.script, "--arm", arm.dir, "--port", String(arm.port),
    "--browser", o.browser, "--out", file], { timeout: 1000 * Number(o.timeout), stdio: "ignore" });
  const result = existsSync(file) ? JSON.parse(readFileSync(file, "utf8")) : null;
  const reason = run.error?.code === "ETIMEDOUT" ? "harness timeout"
    : run.status !== 0 || !result?.harness?.ok ? `harness failure: ${result?.harness?.error ?? (run.status ? `exit ${run.status}` : "reported by the script")}` : null;
  return { arm: arm.name, seconds: (Date.now() - started) / 1000, excluded: reason, result };
}

let valid = 0;
for (let attempt = 0; valid < Number(o.rounds) && attempt < 2 * Number(o.rounds); attempt++) {
  const order = ORDERS[valid % ORDERS.length];
  const load = loadavg()[0];
  const entry = { attempt, order, browser: o.browser, started: new Date().toISOString(), load1: load };
  if (load > Number(o["max-load"])) {
    write({ ...entry, excluded: `load average ${load.toFixed(2)} at the start`, runs: [] });
    spawnSync("sleep", ["60"]);
    continue;
  }
  const runs = [...order].map(letter => one(arms[letter]));
  const excluded = runs.map(run => run.excluded).find(Boolean) ?? null;
  write({ ...entry, round: excluded ? null : valid, excluded, runs });
  if (!excluded) valid++;
}
rmSync(scratch, { recursive: true, force: true });
console.log(`${valid} valid rounds of ${o.rounds} in ${o.out}`);
process.exit(valid === Number(o.rounds) ? 0 : 1);
