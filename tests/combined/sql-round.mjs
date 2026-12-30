// One run of tests/workload/bench.php on an installed copy of the library, in the form that rounds.mjs expects,
// so that the statements are timed in paired rounds like the applications:
//
//   node rounds.mjs --script sql-round.mjs --b0 <baseline copy> --c <candidate copy> --browser php --out sql-php.jsonl
//   node rounds.mjs --script sql-round.mjs --b0 … --c … --browser wasm-8.3 --out sql-wasm.jsonl
//
// "--browser" names the runtime here: php (the php of the PATH, or of the variable PHP) or wasm-<version>
// (bench.mjs, which needs @php-wasm/node). bench.php gives medians in microseconds; they are written as milliseconds.
import { spawnSync } from "node:child_process";
import { writeFileSync } from "node:fs";
import { fileURLToPath } from "node:url";
import { parseArgs } from "node:util";

const { values: o } = parseArgs({ options: { arm: { type: "string" }, out: { type: "string" },
  browser: { type: "string", default: "php" }, port: { type: "string" } } });
const workload = fileURLToPath(new URL("../workload/", import.meta.url));
const php = process.env.PHP ?? "php";
const wasm = o.browser.startsWith("wasm-") ? o.browser.slice(5) : null;
const run = wasm
  ? spawnSync(process.execPath, [`${workload}bench.mjs`, wasm, "lib", o.arm], { encoding: "utf8" })
  : spawnSync(php, [`${workload}bench.php`, "lib", o.arm], { encoding: "utf8" });
let result;
try {
  const medians = JSON.parse(run.stdout.trim().split("\n").pop());
  result = { app: "SQL statements of tests/workload/bench.php", browser: wasm ? "PHP-WASM" : "PHP",
    browserVersion: wasm ?? spawnSync(php, ["-r", "echo PHP_VERSION;"], { encoding: "utf8" }).stdout,
    harness: { ok: true }, statements: null,
    flows: Object.entries(medians).map(([name, microseconds]) => ({ name, ok: true, ms: microseconds / 1000 })) };
} catch (error) {
  result = { harness: { ok: false, error: `${error.message} ${run.stderr ?? ""}`.trim() }, flows: [] };
}
writeFileSync(o.out, JSON.stringify(result));
