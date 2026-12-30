// One file with what was observed on an arm, from the results that arm.sh leaves:
//
//   node summarize.mjs <results directory of the arm> <arm> <output json>
//
// It reads facts.json, the unit test and lint logs, the Playwright reports e2e-*.json, the core
// flows core/*.json, the SQL cases sql/sql-cases.json and the plugins plugins/*.json. Nothing is added that is not in them, and
// the paths of the machine are taken out.
import { existsSync, readdirSync, readFileSync, writeFileSync } from "node:fs";
import { join } from "node:path";

const [, , directory, arm, output] = process.argv;
if (!output) throw new Error("usage: summarize.mjs <results directory> <arm> <output json>");
const json = (file) => (existsSync(join(directory, file)) ? JSON.parse(readFileSync(join(directory, file), "utf8")) : null);
const text = (file) => (existsSync(join(directory, file)) ? readFileSync(join(directory, file), "utf8") : "");
const list = (folder, pattern) => (existsSync(join(directory, folder)) ? readdirSync(join(directory, folder)).filter((file) => pattern.test(file)).sort() : []);
const plain = (value) => String(value ?? "").replace(/\u001b\[[0-9;]*m/gu, "");

// The host's tests: each title on each browser, with every attempt.
const tests = new Map();
for (const file of list(".", /^e2e-.*\.json$/u)) {
  const report = json(file);
  const walk = (suite, path) => {
    for (const child of suite.suites ?? []) walk(child, [...path, child.title]);
    for (const spec of suite.specs ?? []) {
      for (const test of spec.tests) {
        const key = `${path[0] ?? suite.title}\u0000${spec.title}\u0000${test.projectName}`;
        const entry = tests.get(key) ?? { spec: path[0] ?? suite.title, title: spec.title, browser: test.projectName, attempts: [] };
        for (const result of test.results) {
          const message = plain(result.error?.message).split("\n").map((line) => line.trim()).filter(Boolean);
          entry.attempts.push({ report: file, status: result.status, ms: result.duration,
            error: result.status === "passed" ? undefined : message.slice(0, 6).join(" / ").slice(0, 500),
            at: result.error?.location ? `${result.error.location.file.split("/").slice(-3).join("/")}:${result.error.location.line}` : undefined });
        }
        tests.set(key, entry);
      }
    }
  };
  walk(report, []);
}
const e2e = [...tests.values()].map((entry) => {
  const statuses = entry.attempts.map((attempt) => attempt.status);
  const outcome = statuses.every((status) => status === "passed") ? "pass" : statuses.some((status) => status === "passed") ? "flaky" : "fail";
  return { ...entry, outcome };
});

const core = {};
for (const file of list("core", /^core-flows-.*\.json$/u)) {
  const result = json(`core/${file}`);
  core[file.replace(/^core-flows-|\.json$/gu, "")] = {
    browser: result.browser, browser_version: result.browser_version, network: result.network ?? "loopback only", php: result.php, library: result.library,
    flows: result.flows.map((flow) => ({ flow: flow.flow, ui: flow.ui, database: flow.database, ms: flow.ms, blank_page: flow.blank_page || undefined,
      responses: flow.ui === "fail" ? flow.responses : undefined, rows: flow.rows, logged_errors: flow.logged?.errors?.length ? flow.logged.errors : undefined })),
    readback_equal_after_reload: result.readback?.equal ?? null,
    blocked_requests: result.blocked_requests, external_requests: result.external_requests?.length ? result.external_requests : undefined,
  };
}

// A form that saved its record and then showed nothing: a persistence pass and a UI failure.
const savedUnderABlankPage = Object.fromEntries(Object.entries(core).map(([run, entry]) => [run, {
  browser: entry.browser, network: entry.network,
  flows: entry.flows.filter((flow) => flow.ui === "fail" && flow.database === "pass").map((flow) => ({ flow: flow.flow, blank_page: Boolean(flow.blank_page), responses: flow.responses })),
}]));

const stageNames = ["install", "enable", "schema", "pages", "invoice", "create", "list", "update", "reload", "disable", "uninstall"];
const plugins = list("plugins", /\.json$/u).map((file) => json(`plugins/${file}`)).sort((a, b) => (a.rank ?? 1e9) - (b.rank ?? 1e9)).map((record) => ({
  name: record.name, version: record.version, sha256: record.sha256, rank: record.rank, groups: record.groups, runtime: record.runtime, php: record.php,
  library_sha256: record.library?.sha256, classification: record.classification, reason: record.reason,
  stages: Object.fromEntries(stageNames.map((name) => [name, record.stages[name]?.status ?? "not run"])),
  stage_ms: Object.fromEntries(stageNames.map((name) => [name, record.stages[name]?.ms ?? null])),
  details: Object.fromEntries(Object.entries(record.stages).filter(([, entry]) => entry.status !== "pass").map(([name, entry]) => [name, { ...entry, shell_log_tail: undefined, log_unreadable: undefined }])),
  operation: record.stages.create?.page ? `record of ${record.stages.create.model} through ${record.stages.create.page}` : record.stages.create?.what,
  sql_errors: record.sql_errors, sql_errors_same_on_mysql: record.sql_errors_same_on_mysql?.length ? record.sql_errors_same_on_mysql : undefined,
  app_errors: record.app_errors, php_errors: record.php_errors,
  crashes: (record.crashes ?? []).map((crash) => ({ stage: crash.stage, url: crash.url, message: String(crash.message).split("\n")[0].slice(0, 300) })),
  blocked_requests: record.blocked_requests, notes: record.notes?.length ? record.notes : undefined,
}));
const counts = {};
for (const plugin of plugins) counts[plugin.classification] = (counts[plugin.classification] ?? 0) + 1;

const unit = text("unit-tests.log");
const number = (label) => Number(new RegExp(`${label} (\\d+)`, "u").exec(unit)?.[1] ?? Number.NaN);
const summary = {
  arm, written_at: new Date().toISOString(), facts: json("facts.json"),
  unit_tests: unit ? { tests: number("tests"), pass: number("pass"), fail: number("fail") } : null,
  lint: text("lint.log") ? { exit: Number(/exit=(\d+)/u.exec(text("lint.log"))?.[1] ?? Number.NaN), summary: plain(text("lint.log")).split("\n").filter((line) => /Checked|Found/u.test(line)).map((line) => line.trim()) } : null,
  e2e, core_flows: core, saved_under_a_blank_confirmation_page: savedUnderABlankPage, sql_cases: json("sql/sql-cases.json"),
  plugins: plugins.length ? { total: plugins.length, by_classification: counts, list: plugins } : null,
};
// No path of the machine in a file that is committed.
const scrubbed = JSON.stringify(summary, null, 1).replace(/(?:\/Users|\/home)\/[^/\s"\\]+(?:\/[^\s"\\:]*)?\/(arms|wt|hosts|evidence|artifacts|staging)\//gu, "<work>/$1/").replace(/(?:\/Users|\/home)\/[^/\s"\\]+/gu, "<home>");
writeFileSync(output, `${scrubbed}\n`);
console.log(`${output}: ${e2e.length} test/browser pairs (${e2e.filter((entry) => entry.outcome !== "pass").length} not passing), ${Object.keys(core).length} core flow runs, ${plugins.length} plugins`);
