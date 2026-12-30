#!/usr/bin/env node
// Each value that the runners recorded on an arm, against the baseline (B0) and, where the
// native control has it, against MySQL.
//
//   node outcomes.mjs b0=<core.json> arm=<core.json> [mysql=<core.json>] > against-b0.json
//
// "as before": what B0 gave. "fixed": MySQL's, and B0's was another. "regression": B0 gave
// MySQL's, and the arm does not. "different": neither, or MySQL is not known for it: read it.
// What a run cannot repeat is left out by its name, and the names are in the answer.

import { readFileSync } from "node:fs";

const LEFT_OUT = /^(seconds|started|finished|bootSeconds|base|arm|mode|statements|statementsAtBoot|engineStatementsBeforeReload|statementsAfterReload|trace|php|browser|bridgeSha256|installedSha256|identity|driver|server|engineFile|network|consoleErrors|answeredLocally|blockedRequests|pageErrors|phpLog|shellLogTail|shellComplaints|stylesheetSeconds|bytes|pageThen|navigations|host)$/;
const sides = Object.fromEntries(process.argv.slice(2).map((pair) => pair.split(/=(.*)/s).slice(0, 2)).map(([name, file]) => [name, JSON.parse(readFileSync(file, "utf8"))]));
const flat = (value, path = "", out = new Map()) => {
  if (value && typeof value === "object") {
    for (const [key, item] of Object.entries(value)) if (!LEFT_OUT.test(key)) flat(item, `${path}/${Array.isArray(value) && item?.stage ? item.stage : key}`, out);
  } else out.set(path, typeof value === "string" ? value.replace(/\d{1,2} \w+ \d{4} \d{1,2}:\d{2} [AP]M/g, "<date>").replace(/<date>\d+ secs?/g, "<date><seconds>").replace(/127\.0\.0\.1:\d+/g, "<site>") : value);
  return out;
};
const values = Object.fromEntries(Object.entries(sides).map(([name, data]) => [name, flat(data.flows ?? data.plugins)]));
// Only what the arm ran: a depth run has fewer plugins than the baseline.
const ran = new Set([...values.arm.keys()].map((path) => path.split("/")[1]));
const paths = [...new Set([...values.arm.keys(), ...values.b0.keys()])].filter((path) => ran.has(path.split("/")[1]));
const at = (side, path) => (values[side]?.has(path) ? values[side].get(path) : "(absent)");
const same = (a, b) => JSON.stringify(a) === JSON.stringify(b);
const rows = paths.map((path) => {
  const [b0, arm, mysql] = ["b0", "arm", "mysql"].map((side) => at(side, path));
  const known = values.mysql && [...values.mysql.keys()].some((other) => other.split("/")[1] === path.split("/")[1]);
  const outcome = same(arm, b0) ? "as before" : !known ? "different" : same(arm, mysql) ? "fixed" : same(b0, mysql) ? "regression" : "different";
  return { check: path.slice(1).replace("/stages/", "/"), b0, arm, ...(known ? { mysql } : {}), outcome };
});
const counts = {};
for (const row of rows) counts[row.outcome] = (counts[row.outcome] || 0) + 1;
process.stdout.write(`${JSON.stringify({ values: rows.length, counts, leftOut: LEFT_OUT.source, notAsBefore: rows.filter((row) => row.outcome !== "as before") }, null, 1)}\n`);
