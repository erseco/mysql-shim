// One row for each check of a round, with its outcome against the baseline:
//
//   node outcomes.mjs <evidence of the round> <evidence of the baseline> <new checks on the baseline> <results directory> <output json>
//
//   as before    the same verdict and the same recorded values as the baseline
//   fixed        the baseline did not answer as MySQL (or lost a verdict) and the round does
//   regression   the baseline did and the round does not
//   other        anything else, with both values: it has to be read
//
// The baseline ran the older checks in an earlier round (second argument) and the ones that
// did not exist then in this one (third). MySQL's answers are in the results directory.
import { existsSync, readdirSync, readFileSync, writeFileSync } from "node:fs";
import { join } from "node:path";

const [, , round, baseline, newer, results, output] = process.argv;
if (!output) throw new Error("usage: outcomes.mjs <round> <baseline> <new checks on the baseline> <results> <output json>");
const read = (...path) => (existsSync(join(...path)) ? JSON.parse(readFileSync(join(...path), "utf8")) : null);
const text = JSON.stringify;
const rows = [];
const add = (group, check, browser, outcome, note) => rows.push({ group, check, browser, outcome, note });
const verdict = (now, before) => (now === before ? "as before" : now === "pass" ? "fixed" : before === "pass" ? "regression" : "other");
// An answer without the wording of its error, which is never MySQL's to the letter.
const plain = (value) => (value && typeof value === "object" && !Array.isArray(value) ? Object.fromEntries(Object.entries(value).filter(([key]) => !/message|thrown/u.test(key))) : value);
const against = (now, before, mysql) => (text(plain(now)) === text(plain(before)) ? "as before" : text(plain(now)) === text(plain(mysql)) ? "fixed" : text(plain(before)) === text(plain(mysql)) ? "regression" : "other");
const BROWSERS = ["chromium", "firefox", "webkit"];

// The host's own tests: the last attempt of each, and whether every attempt was the same.
const suite = (directory) => {
  const found = {};
  for (const file of existsSync(directory) ? readdirSync(directory).filter((name) => /^e2e-.*\.json$/u.test(name)).sort() : []) {
    const walk = (node) => {
      for (const child of node.suites ?? []) walk(child);
      for (const spec of node.specs ?? []) for (const test of spec.tests) (found[`${spec.title}\u0000${test.projectName}`] ??= []).push(...test.results.map((result) => (result.status === "passed" ? "pass" : "fail")));
    };
    walk(read(directory, file));
  }
  return found;
};
const [tests, testsBefore] = [suite(round), suite(baseline)];
for (const [key, attempts] of Object.entries(tests)) {
  const [title, browser] = key.split("\u0000");
  const one = (list) => (!list ? "not run" : list.every((status) => status === list[0]) ? list[0] : "flaky");
  add("the host's own tests", title, browser, verdict(one(attempts), one(testsBefore[key])), one(attempts) === "pass" ? undefined : `${one(attempts)}, ${attempts.length} attempts; the baseline: ${one(testsBefore[key])}, ${testsBefore[key]?.length} attempts`);
}

const native = read(results, "..", "..", "..", "evidence", "facturascripts", "native-mysql", "core-flows-chromium.json");
const values = (flow) => { const { ms, boot_ms, reload_ms, logged, responses, statement_by_statement, ...rest } = flow ?? {}; return rest; };
for (const browser of BROWSERS) {
  const [now, before] = [read(round, `core/core-flows-${browser}.json`), read(baseline, `core/core-flows-${browser}.json`)];
  if (!now) continue;
  add("identity", "the checksum of the installed files, before and after a reload", browser, now.library.sha256 === now.library_after_reload.sha256 && now.library.sha256 === now.library.source.sha256 ? "as before" : "regression", now.library.sha256);
  for (const flow of now.flows) {
    const old = before.flows.find((entry) => entry.flow === flow.flow);
    const state = (entry) => (entry.error || entry.ui === "fail" || entry.database === "fail" ? "fail" : "pass");
    const same = text(values(flow)) === text(values(old));
    add("core flows", flow.flow, browser, same ? verdict(state(flow), state(old)) : "other", same ? undefined : "values differ");
    if (!flow.statement_by_statement) continue;
    const mysql = native.flows.find((entry) => entry.flow === flow.flow).statement_by_statement;
    const answers = (list) => list.map((entry) => plain(entry.answer));
    add("core flows", "the upsert probe of the CSV flow (counts and ROW_COUNT())", browser, against(answers(flow.statement_by_statement), answers(old.statement_by_statement), answers(mysql)));
  }
  add("core flows", "every read-back before and after the reload", browser, text(now.readback) === text(before.readback) ? "as before" : "other");
}

const cases = (file) => read(file)?.cases;
const [caseNow, caseBefore, caseMysql] = [cases(join(round, "sql/sql-cases.json")), cases(join(baseline, "sql/sql-cases-b0.json")) ?? cases(join(results, "b0/sql-cases.json")), cases(join(results, "sql-cases-mysql-8.4.json"))];
for (const [index, entry] of (caseNow ?? []).entries()) for (const [at, { statement, answer }] of entry.answers.entries()) {
  const mysql = caseMysql[index].answers[at].answer;
  add("kept SQL cases", `${entry.id} ${at + 1}: ${text(statement).slice(0, 140)}`, "chromium", against(answer, caseBefore[index].answers[at].answer, mysql), text(plain(answer)) === text(plain(mysql)) ? undefined : `not as MySQL: ${text(answer).slice(0, 120)}, MySQL ${text(mysql).slice(0, 120)}`);
}
const [connection, connectionBefore] = [read(round, "connection-cases.json"), read(results, "b0/connection-cases.json")];
for (const [name, value] of Object.entries(connection?.cases ?? {})) add("connection cases", name, "chromium", text(value) === text(connectionBefore.cases[name]) ? "as before" : "other");
const [long, longBefore, longMysql] = [read(round, "long-reference.json"), read(results, "b0/long-reference.json"), read(results, "long-reference-mysql-8.4.json")];
for (const name of long ? ["typed", "sent"] : []) add("a reference of 31 characters", `${name} in the form`, "chromium", against(long[name], longBefore[name], longMysql[name]));
for (const [at, entry] of (long?.direct ?? []).entries()) add("a reference of 31 characters", entry.sql.slice(0, 90), "chromium", against(entry.answer, longBefore.direct[at].answer, longMysql.direct[at].answer));

// Each plugin once for each browser: its eleven stages, its errors and its label together.
for (const browser of BROWSERS) {
  const folder = browser === "chromium" ? "plugins" : `plugins-${browser}`;
  const old = browser === "chromium" ? join(baseline, folder) : join(newer, folder);
  for (const file of existsSync(join(round, folder)) ? readdirSync(join(round, folder)).filter((name) => name.endsWith(".json")) : []) {
    const [now, before] = [read(round, folder, file), read(old, file)];
    const stages = (record) => Object.fromEntries(Object.entries(record.stages).map(([name, entry]) => [name, entry.status]));
    const errors = [now.sql_errors.length, before?.sql_errors.length];
    const same = before && text(stages(now)) === text(stages(before)) && now.classification === before.classification && errors[0] === errors[1];
    const better = before && Object.entries(stages(now)).every(([name, status]) => status === before.stages[name]?.status || status === "pass") && errors[0] <= errors[1];
    add("plugins", `${now.name} ${now.version}`, browser, !before ? "other" : same ? "as before" : better ? "fixed" : "other",
      `${now.classification}${before && now.classification !== before.classification ? ` (the baseline: ${before.classification})` : ""}; database errors ${errors[0]} (the baseline: ${errors[1]})${same ? "" : `; stages ${text(stages(now))} (the baseline: ${text(before && stages(before))})`}`);
  }
}
const label = (folder) => (existsSync(join(round, folder)) ? readdirSync(join(round, folder)).filter((name) => name.endsWith(".json")).map((file) => read(round, folder, file).classification) : []);
const count = (list) => list.reduce((all, name) => ({ ...all, [name]: (all[name] ?? 0) + 1 }), {});

for (const [name, title] of [["several", "nine plugins in one site, closed and opened again"], ["upgrade", "ServiceRenewals 1.6 to 1.7 with data"]]) for (const browser of BROWSERS) {
  const [now, before] = [read(round, `more/${name}-${browser}.json`), read(newer, `more/${name}-${browser}.json`)];
  for (const [stage, entry] of Object.entries(now?.stages ?? {})) add(title, stage, browser, before ? verdict(entry.status, before.stages[stage]?.status) : "other", entry.status === "pass" ? undefined : entry.error);
  if (now) add(title, "database errors and crashes logged", browser, text([now.sql_errors, now.crashes]) === text([before?.sql_errors, before?.crashes]) ? "as before" : "other", `${now.sql_errors.length} and ${now.crashes.length} (the baseline: ${before?.sql_errors.length} and ${before?.crashes.length})`);
}
const returnMysql = read(newer, "..", "native-mysql-final-round", "modelo303.json") ?? {};
for (const browser of BROWSERS) {
  const [now, before] = [read(round, `more/modelo303-${browser}.json`), read(newer, `more/modelo303-${browser}.json`) ?? {}];
  for (const [part, title] of [["sums", "the sums as DECIMAL, with their scale"], ["amounts_on_the_page", "the amounts on the page of the return"], ["entry", "the accounting entry of the return and the ledger"], ["amounts_after_the_entry", "the amounts on the page after the entry"], ["equal_after_the_reload", "the same after a reload"]]) if (now) add("a tax return of Modelo303 with amounts", title, browser, against(now[part], before[part], returnMysql[part]), text(now[part]) === text(returnMysql[part]) ? undefined : "not as MySQL");
}
const accentsMysql = read(newer, "..", "native-mysql-final-round", "accents.json");
for (const browser of BROWSERS) {
  const [now, before] = [read(round, `more/accents-${browser}.json`), read(newer, `more/accents-${browser}.json`)];
  if (!now) continue;
  const mysql = accentsMysql ?? {};
  const form = (entry) => entry && { saved: entry.saved, rows: undefined };
  for (const [at, entry] of now.products_by_form.entries()) add("letters with and without an accent", `the form saves ${entry.reference}`, browser, against(form(entry), form(before?.products_by_form[at]), form(mysql.products_by_form?.[at])), text(form(entry)) === text(form(mysql.products_by_form?.[at])) ? undefined : `${entry.saved}; MySQL: ${mysql.products_by_form?.[at]?.saved}`);
  for (const [at, entry] of now.searches.entries()) add("letters with and without an accent", `search ${entry.query} in ${entry.list}`, browser, against(entry.names, before?.searches[at].names, mysql.searches?.[at].names), text(entry.names) === text(mysql.searches?.[at].names) ? undefined : `${text(entry.names)}; MySQL: ${text(mysql.searches?.[at].names)}`);
  for (const part of ["reading", "writing"]) for (const [at, entry] of now[part].entries()) add("letters with and without an accent", entry.sql.slice(0, 140), browser, against(entry.answer, before?.[part][at].answer, mysql[part]?.[at].answer), text(plain(entry.answer)) === text(plain(mysql[part]?.[at].answer)) ? undefined : `${text(entry.answer).slice(0, 160)}; MySQL: ${text(mysql[part]?.[at].answer)?.slice(0, 160)}`);
}

// What the round left out, and why.
const NOT_RUN = [
  ["core flows in Firefox with the outside network open (arm.sh firefox)", "the round allows loopback only; the blank page after a save is seen in the host's own database.spec.mjs"],
  ["19 of the 30 plugins in Firefox and WebKit", "only the depth list runs there: the five first by rank, the targeted ones and the one whose label changed"],
  ["Tickets after its install", "it needs the PHP extension intl, which PHP-WASM of the Playground does not have"],
  ["the main function of Verifactu and Shopeame", "it needs a service that is not on loopback"],
  ["the migration of FS2017Migrator", "it needs a database of FacturaScripts 2017"],
  ["Modelo111 and ModelosIGIC with amounts", "the seeded data has no withholdings and no IGIC, as at the baseline"],
  ["list and update of a record of fsRepublicaDominicana", "its record is not created: the plugin leaves a required field empty, on MySQL too"],
  ["the arm with the MySQL collations in Firefox and WebKit, and its plugins one by one", "the task asks for Chromium, the core flows and the SQL cases; nine plugins ran together there"],
  ["timing", "only when the lead says so"],
].map(([check, reason]) => ({ check, reason }));
const table = {};
for (const row of rows) ((table[row.browser] ??= {})[row.group] ??= {})[row.outcome] = ((table[row.browser][row.group] ?? {})[row.outcome] ?? 0) + 1;
const totals = Object.fromEntries(BROWSERS.map((browser) => [browser, count(rows.filter((row) => row.browser === browser).map((row) => row.outcome))]));
const result = { written_at: new Date().toISOString(), checks: rows.length, totals, by_group: table, plugins_by_label: { chromium: count(label("plugins")), firefox: count(label("plugins-firefox")), webkit: count(label("plugins-webkit")) }, not_run: NOT_RUN, not_as_before: rows.filter((row) => row.outcome !== "as before"), as_before_and_not_as_mysql: rows.filter((row) => row.outcome === "as before" && /MySQL/u.test(row.note ?? "")), all: rows };
writeFileSync(output, `${JSON.stringify(result, null, 1).replace(/(?:\/Users|\/home)\/[^\s"\\]+/gu, "<path>")}\n`);
console.log(JSON.stringify({ checks: rows.length, totals, by_group: table, plugins: result.plugins_by_label }, null, 1));
for (const row of result.not_as_before) console.log(`${row.outcome} | ${row.browser} | ${row.group} | ${row.check} | ${row.note ?? ""}`.slice(0, 330));
