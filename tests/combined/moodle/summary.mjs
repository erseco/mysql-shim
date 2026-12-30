#!/usr/bin/env node
// A result file of plugins.mjs or core-flows.mjs, made fit to keep: no path of this
// computer, no session key, no shell log, and long texts cut.
//
//   node summary.mjs <results.json> > kept.json

import { readFileSync } from "node:fs";
import { homedir } from "node:os";

const home = homedir();
const scrub = (value, key) => {
  if (typeof value === "string") {
    const text = value.split(home).join("~").replace(/sesskey=[A-Za-z0-9]+/g, "sesskey=…");
    // Statements and their answers are kept whole; pages and logs are not.
    return /sql|statement|sent/i.test(key) || text.length <= 2000 ? text : `${text.slice(0, 2000)} … (${text.length} characters)`;
  }
  if (Array.isArray(value)) return value.map((item) => scrub(item, key));
  if (value && typeof value === "object") return Object.fromEntries(Object.entries(value).filter(([k]) => k !== "shellLogTail" && k !== "trace").map(([k, v]) => [k, scrub(v, k)]));
  return value;
};
process.stdout.write(`${JSON.stringify(scrub(JSON.parse(readFileSync(process.argv[2], "utf8")), ""), null, 1)}\n`);
