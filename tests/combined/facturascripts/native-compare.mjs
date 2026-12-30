// Puts what the Playground recorded next to what the same run recorded on a real server, or
// on another arm:
//
//   node native-compare.mjs <evidence of the Playground arm> <evidence of the native run> <output json>
//   node native-compare.mjs <evidence of one arm> <evidence of another arm> <output json> <name> <other name> [brief]
//
// "brief" leaves the equal rows out of the file: the totals still count them.
//
// Both directories hold core-flows-chromium.json (the Playground one under core/),
// plugins/<Plugin>.json and connection-cases.json, as core-flows.mjs, run-plugins.mjs and
// connection-cases.mjs write them. The native one may also hold plugins-tables-first/: the
// same plugin runs on a server where every table of the core existed before the plugin was
// enabled (FS_NATIVE_TABLES_FIRST=1), where plugins/ follows the Playground's order.
//
// One row for each recorded value of a flow or of a plugin stage: the value when both sides
// have the same one, both values and the leaves that differ when they do not. Only what both
// runs recorded is compared: a plugin without a native record is not in the table.
//
// Not compared, because it describes the run and not the application: times, dates, the
// library and its counters, the PHP version, and what the browser blocked or printed. The day
// of a run, which some scenarios type into a form, is written as "<day of the run>".
//
// Values are compared whole. In the file a text of more than 160 characters (a statement of a
// plugin, a stack trace) is cut there, with its length.
import { existsSync, readdirSync, readFileSync, writeFileSync } from "node:fs";
import { join } from "node:path";

const [, , playground, native, output, A = "playground_b0", B = "native_mysql", brief = ""] = process.argv;
if (!output) throw new Error("usage: native-compare.mjs <Playground evidence> <native evidence> <output json>");
const read = (file) => JSON.parse(readFileSync(file, "utf8"));
const OUTSIDE = /^(ms|\w+_ms|started_at|finished_at|engine|same_library|library|library_after_reload|php|runtime|base|arm|browser|browser_version|console|blocked_requests|external_requests|intercepted|network|sql_errors_same_on_mysql|trace)$/u;

const strip = (value, day) => {
  if (Array.isArray(value)) return value.map((inner) => strip(inner, day));
  if (typeof value === "string" && day) return value.replaceAll(day, "<day of the run>");
  if (value === null || typeof value !== "object") return value;
  return Object.fromEntries(Object.entries(value).filter(([key]) => !OUTSIDE.test(key)).map(([key, inner]) => [key, strip(inner, day)]));
};
const leaves = (value, path = "", out = {}) => {
  if (value !== null && typeof value === "object") {
    const keys = Object.keys(value);
    if (!keys.length) out[path] = Array.isArray(value) ? [] : {};
    for (const key of keys) leaves(value[key], path ? `${path}.${key}` : key, out);
  } else out[path] = value;
  return out;
};
const same = (a, b) => JSON.stringify(a) === JSON.stringify(b);
const rows = [];
// One row for each key of a record of both sides.
function compare(kind, item, part, a, b, days = []) {
  const [left, right] = [strip(a ?? {}, days[0]), strip(b ?? {}, days[1])];
  for (const name of new Set([...Object.keys(left), ...Object.keys(right)])) {
    const row = { kind, item, part, value: name };
    if (same(left[name], right[name])) Object.assign(row, { equal: true, both: left[name] });
    else {
      const [x, y] = [leaves({ v: left[name] }), leaves({ v: right[name] })];
      const differences = [...new Set([...Object.keys(x), ...Object.keys(y)])].filter((key) => !same(x[key], y[key]))
        .map((key) => ({ leaf: key.replace(/^v\.?/u, ""), [A]: x[key] ?? null, [B]: y[key] ?? null }));
      Object.assign(row, { equal: false, leaves_compared: new Set([...Object.keys(x), ...Object.keys(y)]).size, differences });
    }
    rows.push(row);
  }
}

const result = { compared_at: new Date().toISOString(), [A]: {}, [B]: {} };
const core = [join(playground, "core/core-flows-chromium.json"), ["core-flows-chromium.json", "core/core-flows-chromium.json"].map((file) => join(native, file)).find(existsSync) ?? ""];
if (core.every(existsSync)) {
  const [a, b] = core.map(read);
  const about = (run) => ({ php: run.php, library_sha256: run.library?.sha256, sqlite: run.library?.sqlite, browser: run.browser_version });
  [result[A], result[B]] = [about(a), about(b)];
  for (const flow of a.flows) {
    const other = b.flows.find((entry) => entry.flow === flow.flow);
    const { flow: name, ...values } = flow;
    const { flow: _, ...others } = other ?? {};
    compare("core flow", name, "flow", values, others);
  }
  compare("core flow", "reload", "read-backs before and after the reload", a.readback, b.readback);
  compare("core flow", "all", "page errors", { page_errors: a.page_errors }, { page_errors: b.page_errors });
}
result.plugins = [];
for (const [directory, order] of [["plugins", B === "native_mysql" ? "plugin, set up in the Playground's order" : "plugin"], ["plugins-tables-first", "plugin, set up with every core table first"]]) {
  const files = existsSync(join(native, directory)) ? readdirSync(join(native, directory)).filter((file) => file.endsWith(".json")).sort() : [];
  for (const file of files) {
    if (!existsSync(join(playground, "plugins", file))) continue;
    const [a, b] = [read(join(playground, "plugins", file)), read(join(native, directory, file))];
    const days = [a.started_at.slice(0, 10), b.started_at.slice(0, 10)];
    result.plugins.push({ plugin: a.name, version: a.version, native_set_up: order.split(", ")[1], sha256_of_the_zip: a.sha256, same_zip: a.sha256 === b.sha256, runtime: a.runtime, php: [a.php, b.php],
      [A]: a.classification, [B]: b.classification, stages_with_another_verdict: Object.keys(a.stages).filter((stage) => a.stages[stage]?.status !== b.stages[stage]?.status) });
    for (const stage of new Set([...Object.keys(a.stages), ...Object.keys(b.stages)])) compare(order, a.name, stage, a.stages[stage], b.stages[stage], days);
    const whole = (record) => ({ classification: record.classification, reason: record.reason, sql_errors: record.sql_errors.map(({ stage, message, sql }) => ({ stage, message, sql })),
      app_errors: record.app_errors, crashes: record.crashes, php_errors: record.php_errors, notes: record.notes, page_errors: record.page_errors });
    compare(order, a.name, "whole run", whole(a), whole(b), days);
  }
}
const cases = [join(playground, "connection-cases.json"), join(native, "connection-cases.json")];
if (cases.every(existsSync)) {
  const [a, b] = cases.map(read);
  result[B] = { ...result[B], ...b.native, php: b.php, server: b.cases.session?.[0]?.answer?.[0]?.[0] ?? null };
  for (const name of Object.keys(a.cases)) compare("connection case", name, "statements and answers", { [name]: a.cases[name] }, { [name]: b.cases[name] });
}

const count = (list) => ({ values: list.length, equal: list.filter((row) => row.equal).length, different: list.filter((row) => !row.equal).length });
result.totals = Object.fromEntries([...new Set(rows.map((row) => row.kind))].map((kind) => [kind, count(rows.filter((row) => row.kind === kind))]));
result.table = brief === "brief" ? rows.filter((row) => !row.equal) : rows;
const cut = (key, value) => (typeof value === "string" && value.length > 160 ? `${value.slice(0, 160)} … (${value.length} characters)` : value);
writeFileSync(output, `${JSON.stringify(result, cut, 1)}\n`);
console.log(`${output}: ${rows.length} values, ${rows.filter((row) => !row.equal).length} different`);
for (const row of rows.filter((entry) => !entry.equal)) {
  console.log(`${row.kind} | ${row.item} | ${row.part} | ${row.value}`);
  for (const entry of row.differences.slice(0, 6)) console.log(`    ${entry.leaf}: ${JSON.stringify(entry[A])?.slice(0, 110)} | ${JSON.stringify(entry[B])?.slice(0, 110)}`);
  if (row.differences.length > 6) console.log(`    … ${row.differences.length - 6} more`);
}
