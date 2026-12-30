#!/usr/bin/env node
// The control against a real MySQL, as one table: every value that the runners recorded on
// the Playground's site on the bridge (B0) and on the native Moodle on MySQL.
//
//   node native-report.mjs --core b0=<core.json>,mysql=<core.json> --plugins b0=<plugins.json>,mysql=<plugins.json> > native-mysql.json
//
// "equal" is true, "as numbers" (the same number written with another scale) or false.
// Every value that differs has the statement behind it, or the reason that is not SQL.

import { readFileSync } from "node:fs";
import { parseArgs } from "./lib.mjs";

const options = parseArgs(process.argv.slice(2));
const read = (list) => Object.fromEntries(String(list).split(",").map((pair) => pair.split("=")).map(([name, file]) => [name, JSON.parse(readFileSync(file, "utf8"))]));
// What the two sides cannot have in common: clocks, names of the site, what the bridge says of itself.
const LEFT_OUT = /^(seconds|started|finished|bootSeconds|base|arm|mode|statements|engineStatementsBeforeReload|statementsAfterReload|trace|php|browser|bridgeSha256|installedSha256|identity|driver|server|engineFile|network|consoleErrors|answeredLocally|blockedRequests|pageErrors|phpLog|shellLogTail|shellComplaints|hostSaid|lastUpgradePage|via|defaultSettingsTheHostLeftUnset|neededSecondUpgrade|versionsHashEmptyAfterReload|needsUpgradeAfterReload|classificationBasis|bytes)$/;
const flat = (value, path = "", out = new Map()) => {
  if (value && typeof value === "object") {
    for (const [key, item] of Object.entries(value)) if (!LEFT_OUT.test(key)) flat(item, `${path}/${Array.isArray(value) && item?.stage ? item.stage : key}`, out);
  } else out.set(path, typeof value === "string" ? value.replace(/\d{1,2} \w+ \d{4} \d{1,2}:\d{2} [AP]M/g, "<date>").replace(/<date>\d+ secs?/g, "<date><seconds>").replace(/127\.0\.0\.1:\d+/g, "<site>") : value);
  return out;
};
const STATEMENTS = [
  [/quiz attempt\/attempt/, "SELECT u.username, a.state, a.sumgrades, g.grade FROM mdl_quiz_attempts a JOIN mdl_quiz_grades g ON g.quiz = a.quiz AND g.userid = a.userid JOIN mdl_user u ON u.id = a.userid"],
  [/gradebook\/rows/, "SELECT u.username, MAX(CASE WHEN i.itemname = 'Oral' THEN g.finalgrade END) AS oral, … FROM mdl_grade_grades g JOIN mdl_grade_items i ON i.id = g.itemid JOIN mdl_user u ON u.id = g.userid WHERE i.courseid = 2 GROUP BY u.username ORDER BY u.username"],
  [/decimals shown\/stored\/0/, "SELECT i.itemtype, i.itemname, i.grademax, i.grademin, i.gradepass, i.multfactor, i.plusfactor, i.aggregationcoef2 FROM mdl_grade_items i WHERE i.courseid = 2 ORDER BY i.sortorder"],
  [/decimals shown\/stored\/1/, "SELECT u.username, i.itemname, g.rawgrade, g.finalgrade, g.aggregationweight FROM mdl_grade_grades g JOIN mdl_grade_items i ON i.id = g.itemid JOIN mdl_user u ON u.id = g.userid WHERE i.courseid = 2 ORDER BY u.username, i.sortorder"],
  [/decimals shown\/stored\/2/, "SELECT grade, sumgrades FROM mdl_quiz"],
  [/decimals shown\/stored\/3/, "SELECT defaultmark, penalty FROM mdl_question WHERE name = 'Sum check'"],
  // Of the backup, as the trace of the same flow on B0 has them: it writes the text that it reads.
  [/decimalsInTheFile\/.*(gradebook|grades)\.xml (finalgrade|rawgrade|rawgrademax)/, "SELECT * FROM mdl_grade_grades WHERE itemid = '…' (the backup writes the text that it reads)"],
  [/decimalsInTheFile\/.*gradebook\.xml/, "SELECT * FROM mdl_grade_items WHERE courseid = '2' AND (itemtype='…' OR itemtype='…' OR itemtype='…') (the backup writes the text that it reads)"],
  [/decimalsInTheFile\/.*grades\.xml/, "SELECT gi.* FROM mdl_grade_items gi JOIN mdl_backup_ids_temp bi ON gi.id = bi.itemid WHERE bi.backupid = '…' AND bi.itemname = '…' (the backup writes the text that it reads)"],
  [/decimalsInTheFile\/.*quiz\.xml gradeval/, "SELECT * FROM mdl_quiz_grades WHERE quiz = '…' (the backup writes the text that it reads)"],
  [/decimalsInTheFile\/.*quiz\.xml/, "SELECT * FROM mdl_quiz WHERE id = '…'; SELECT * FROM mdl_quiz_slots WHERE quizid = '…'; the attempts of the quiz (the backup writes the text that it reads)"],
  [/global search\/asked\/innodb/, "SELECT @@innodb_ft_min_token_size; SELECT @@innodb_ft_enable_stopword (NULL on the bridge)"],
  [/global search\/(asked\/AGAINST|shown)/, "SELECT @@innodb_ft_min_token_size; SELECT @@innodb_ft_enable_stopword (NULL on the bridge), and with them the text that Moodle writes: SELECT * FROM mdl_search_simpledb_index WHERE … AND (MATCH (title, content, description1, description2) AGAINST ('<text>' IN BOOLEAN MODE)) ORDER BY docid LIMIT 0, 100"],
  [/sameColumnsInAnotherOrder/, "ALTER TABLE mdl_customcert ADD notifystudents … AFTER emailstudents; ALTER TABLE mdl_customcert ADD keeplocalcopy … AFTER language (the bridge puts them at the end)"],
];
const table = (sides) => {
  const [b0, mysql] = ["b0", "mysql"].map((name) => flat(sides[name].flows ?? sides[name].plugins));
  // Only the plugins that the control ran.
  const wanted = sides.mysql.plugins ? new Set(Object.keys(sides.mysql.plugins)) : null;
  const paths = [...new Set([...b0.keys(), ...mysql.keys()])].filter((path) => !wanted || wanted.has(path.split("/")[1]));
  return paths.map((path) => {
    const [a, b] = [b0, mysql].map((side) => (side.has(path) ? side.get(path) : "(absent)"));
    const number = (text) => (/^-?\d+(\.\d+)?$/.test(String(text)) ? Number(text) : null);
    const written = (text) => String(text).replace(/ (-?\d+\.\d*?)0+$/, " $1").replace(/\.$/, "");
    const same = JSON.stringify(a) === JSON.stringify(b) ? true : (number(a) !== null && number(a) === number(b)) || (/decimalsInTheFile/.test(path) && written(a) === written(b)) ? "as numbers" : false;
    const row = { check: path.slice(1).replace("/stages/", "/"), b0: a, mysql: b, equal: same };
    if (same !== true) row.statement = STATEMENTS.find(([where]) => where.test(`${path}/${b}`))?.[1] ?? null;
    return row;
  });
};
const count = (rows) => ({ values: rows.length, equal: rows.filter((r) => r.equal === true).length, equalAsNumbers: rows.filter((r) => r.equal === "as numbers").length, different: rows.filter((r) => r.equal === false).length });
const core = read(options.core);
const plugins = read(options.plugins);
const stages = (plugin) => plugin.stages.map((s) => `${s.stage}=${s.status}`).join(" ");
const out = {
  b0: "Moodle Playground (Chromium, PHP-WASM 8.3), ?db=mysql, bridge 5079306f…2d88",
  mysql: `the same Moodle commit and archives on native PHP 8.3 with MySQL ${Object.values(core.mysql.flows)[0].identity.server.version}, collation utf8mb4_unicode_ci, Chromium`,
  leftOut: LEFT_OUT.source,
  core: table(core),
  plugins: { verdicts: Object.entries(plugins.mysql.plugins).map(([name, plugin]) => ({ plugin: name, rank: plugin.rawRank, b0: { verdict: plugins.b0.plugins[name].classification, stages: stages(plugins.b0.plugins[name]) }, mysql: { verdict: plugin.classification, stages: stages(plugin) }, sqlErrors: { b0: plugins.b0.plugins[name].sqlErrors, mysql: plugin.sqlErrors }, phpLogOnMysql: plugin.phpLog })), values: table(plugins) },
};
out.totals = { core: count(out.core), plugins: count(out.plugins.values) };
process.stdout.write(`${JSON.stringify({ totals: out.totals, ...out }, null, 1)}\n`);
