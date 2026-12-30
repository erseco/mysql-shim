#!/usr/bin/env node
// The cases of sql-cases.md on a Playground site, through the connection under Moodle's
// driver, in a real browser. The same statements as sql-cases.php sends natively.
//
//   node sql-cases.mjs --base http://127.0.0.1:8186 --playground <checkout> \
//        --bridge-sha <checksum> [--browser chromium|firefox|webkit] > cases.json

import { readFileSync } from "node:fs";
import { resolve } from "node:path";
import { blueprint, encode, launch, newSite, open, parseArgs, probe, serveArtifacts } from "./lib.mjs";

const options = parseArgs(process.argv.slice(2), { browser: "chromium" });
options.playground = resolve(options.playground);
const artifacts = await serveArtifacts(".");
const { browser } = await launch(options.playground, { browser: options.browser });
const { page } = await newSite(browser, options.base, options.playground);
await open(page, `moodle=5.3&db=mysql&blueprint=${encode(blueprint({ webRoot: "/www/moodle/public", probeUrl: artifacts.url("b8probe.php") }))}`, 900_000);
const { identity } = await probe(page, { do: "identity" });
if (identity.library.installedSha256 !== options["bridge-sha"]) throw new Error(`the site runs the bridge ${identity.library.installedSha256}`);
const answer = await probe(page, { do: "code", args: { code: `$connection = b8_connection(); ${readFileSync(new URL("./sql-cases.inc", import.meta.url), "utf8")}` } });
if (!answer.ok) throw new Error(JSON.stringify(answer).slice(0, 2000));
process.stdout.write(`${JSON.stringify(answer.result, null, 1)}\n`);
await browser.close();
artifacts.close();
process.exit(0);
