#!/usr/bin/env node
// What a Playground site really runs on, asked of the site itself: Moodle's driver class,
// the file of the bridge's Engine and its digest, the checksum of the bridge's files as
// they are in the site, and the bridge's own count of statements.
//
//   node identity.mjs --base http://127.0.0.1:8185 --playground <checkout> --arm b0 \
//        [--sites 5.3:mysql,4.5:mysql,5.3:default] [--load-ddllib] \
//        [--browser chromium|firefox|webkit] > identity.json
//
// One fresh site per entry, one after another.
//
// --load-ddllib is a diagnostic for a bundle built with MYSQL_SNAPSHOT=0, and its result
// is labelled: the host's installer loads lib/xmldb/xmldb_file.php without lib/ddllib.php
// and stops with 'Class "xmldb_object" not found' before it sends a statement. With the
// option, the browser gets the worker with that one line added (no file is changed), so
// that the installer can be seen running through the bridge.

import { readFileSync } from "node:fs";
import { join } from "node:path";
import { blueprint, encode, launch, newSite, open, parseArgs, probe, serveArtifacts, shellLog } from "./lib.mjs";

const NEEDS = "require_once($CFG->libdir.'/xmldb/xmldb_file.php');";
// The same diagnostic also says what stopped PHP in the installer's finalize stage, and
// keeps more of the output than the host's 1200 characters.
const SHOWN = [
  [NEEDS, `require_once($CFG->libdir.'/ddllib.php'); ${NEEDS}`],
  // As the lines are in the worker's source: PHP inside a JavaScript string.
  [String.raw`echo "[playground] finalize:start\\n";`, String.raw`echo "[playground] finalize:start\\n"; register_shutdown_function(function () { $e = error_get_last(); if ($e) { echo "[diagnostic] PHP stopped: " . $e['message'] . " in " . $e['file'] . ":" . $e['line'] . "\\n"; } });`],
  ["provisioningResult.output.slice(-1200)", "provisioningResult.output.slice(-4000)"],
];

const options = parseArgs(process.argv.slice(2), { arm: "arm", sites: "5.3:mysql,4.5:mysql,5.3:default", browser: "chromium" });
const artifacts = await serveArtifacts(".");
const { browser, version } = await launch(options.playground, { browser: options.browser });
const out = [];
for (const site of String(options.sites).split(",")) {
  const [moodle, db] = site.split(":");
  const webRoot = Number(moodle) >= 5.1 ? "/www/moodle/public" : "/www/moodle";
  const { context, page, log } = await newSite(browser, options.base, options.playground);
  const entry = { arm: options.arm, moodle, mode: db === "mysql" ? "?db=mysql" : "default (SQLite driver, the bridge is not used)", browser: `${options.browser} ${version}` };
  if (options["load-ddllib"]) {
    const body = readFileSync(join(options.playground, "dist/php-worker.bundle.js"), "utf8");
    const missing = SHOWN.filter(([from]) => !body.includes(from)).map(([from]) => from);
    entry.diagnosticChangeToTheHost = missing.length ? `not all applied, these lines were not found in the worker: ${missing.join(" | ")}` : "in the browser only: lib/ddllib.php is loaded before lib/xmldb/xmldb_file.php in the installer, and the installer says what stopped PHP";
    const changed = SHOWN.reduce((text, [from, to]) => text.replace(from, to), body);
    await context.route(/\/dist\/php-worker\.bundle\.js/, (route) => route.fulfill({ status: 200, contentType: "text/javascript", body: changed }));
  }
  try {
    const from = Date.now();
    await open(page, `moodle=${moodle}${db === "mysql" ? "&db=mysql" : ""}&blueprint=${encode(blueprint({ webRoot, probeUrl: artifacts.url("b8probe.php") }))}`, 900_000);
    entry.bootSeconds = Math.round((Date.now() - from) / 1000);
    const shell = await shellLog(page);
    entry.installedFrom = /Install snapshot loaded/.test(shell) ? "the snapshot of the bundle" : /Running Moodle (CLI )?install|Installing Moodle/i.test(shell) ? "the installer, in the browser" : "not said by the shell";
    const answer = await probe(page, { do: "identity", sql: ["SELECT COUNT(*) FROM {user}", "SELECT VERSION()"] });
    Object.assign(entry, answer.ok ? { ...answer.identity, users: answer.answers?.[0], versionAnswered: answer.answers?.[1] } : { error: answer.error || answer.raw });
  } catch (error) {
    entry.error = String(error.message).slice(0, 6000);
  }
  entry.answeredLocally = [...log.answeredLocally];
  entry.blockedRequests = [...log.blocked];
  out.push(entry);
  await context.close();
}
await browser.close();
artifacts.close();
process.stdout.write(`${JSON.stringify(out, null, 1)}\n`);
process.exit(0);
