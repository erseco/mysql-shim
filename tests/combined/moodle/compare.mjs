#!/usr/bin/env node
// Every value in which two or more kept results of the same runner differ, as JSON.
//
//   node compare.mjs b0=core-b0.json pre1=results/pre1/core-pre1.json [native=...] > differences.json
//
// The first one is the reference. What a run cannot repeat (times, clocks, identifiers of a
// session) is left out by its name, and the list of those names is in the answer.

import { readFileSync } from "node:fs";

const VOLATILE = /^(seconds|started|finished|bootSeconds|base|arm|statements\w*|engineStatementsBeforeReload|trace|sqlite|php|browser|bridgeSha256|installedSha256|source|network|consoleErrors|answeredLocally|blockedRequests|stylesheetSeconds)$/;
const inputs = process.argv.slice(2).map((pair) => pair.split(/=(.*)/s).slice(0, 2)).map(([name, file]) => [name, JSON.parse(readFileSync(file, "utf8"))]);
const flat = (value, path = "", out = new Map()) => {
  if (value && typeof value === "object") {
    // A stage is found by its name, not by its place in the list.
    for (const [key, item] of Object.entries(value)) if (!VOLATILE.test(key)) flat(item, `${path}/${Array.isArray(value) && item?.stage ? item.stage : key}`, out);
  } else out.set(path, value);
  return out;
};
const sides = inputs.map(([name, data]) => [name, flat(data)]);
const paths = [...new Set(sides.flatMap(([, values]) => [...values.keys()]))];
const rows = paths.map((path) => ({ value: path, ...Object.fromEntries(sides.map(([name, values]) => [name, values.has(path) ? values.get(path) : "(absent)"])) }));
const different = rows.filter((row) => new Set(sides.map(([name]) => JSON.stringify(row[name]))).size > 1);
process.stdout.write(`${JSON.stringify({ compared: paths.length, equal: paths.length - different.length, leftOut: VOLATILE.source, different }, null, 1)}\n`);
