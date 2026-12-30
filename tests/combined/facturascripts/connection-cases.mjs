// Three behaviours of FacturaScripts' own connection that the native control showed, each
// reduced to a few statements and run the same way on a Playground arm and on a real server
// (FS_NATIVE, see native.mjs):
//
//   node connection-cases.mjs <host checkout> <base URL> <arm> <output json>
//
//   uncommitted   FacturaScripts calls mysqli::autocommit(false) when it connects. A row is
//                 written without a commit in one request and counted in the next one.
//   failing       A statement that fails: does query() answer false, or does it throw?
//   foreign key   CREATE TABLE with a foreign key to a table that does not exist, which is what
//                 FacturaScripts sends when a plugin that adds such a key is enabled before
//                 the core's tables exist.
//   session       What the connection says of itself.
import { writeFileSync } from "node:fs";
import { boot, buildProbe, launch, openSite, probe } from "./lib.mjs";
import { NATIVE, versions } from "./native.mjs";

const [, , host, base, arm, output] = process.argv;
if (!output) throw new Error("usage: connection-cases.mjs <host> <base URL> <arm> <output json>");
const STEPS = {
  session: ["SELECT VERSION()", "SELECT @@autocommit", "SELECT @@sql_mode", "SELECT @@character_set_connection, @@collation_connection", "SELECT @@time_zone"],
  write: ["CREATE TABLE bridge_probe_uncommitted (id INTEGER NOT NULL, PRIMARY KEY (id))", "INSERT INTO bridge_probe_uncommitted (id) VALUES (1)", "SELECT COUNT(*) FROM bridge_probe_uncommitted"],
  read: ["SELECT COUNT(*) FROM bridge_probe_uncommitted", "DROP TABLE bridge_probe_uncommitted"],
  failing: ["SELECT 1 FROM bridge_probe_no_such_table", "SELECT 1"],
  fk: ["CREATE TABLE bridge_probe_child (id INTEGER NOT NULL, parent INTEGER NULL, PRIMARY KEY (id), CONSTRAINT bridge_probe_child_parent FOREIGN KEY (parent) REFERENCES bridge_probe_parent (id) ON DELETE SET NULL ON UPDATE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci",
    "SHOW TABLES LIKE 'bridge_probe_child'", "DROP TABLE IF EXISTS bridge_probe_child"],
};
const probeZip = buildProbe(host, `${arm}-connection`, STEPS);
const browser = await launch(host, "chromium");
const site = await openSite(browser, base);
const result = { arm, server: NATIVE ? "FacturaScripts on PHP-FPM with a MySQL server" : "FacturaScripts Playground", cases: {} };
try {
  await boot(site, { landingPage: "/", plugins: [new URL(probeZip, base).href] });
  const first = await probe(site, { step: "session" });
  Object.assign(result, { php: first.php, library: first.library ? { sha256: first.library.sha256, server_info: first.library.server_info } : null });
  if (NATIVE) result.native = versions();
  const statements = (step, answers) => STEPS[step].map((sql, index) => ({ sql, answer: answers?.[index] ?? null }));
  result.cases.session = statements("session", first.answers);
  // The write is left as the connection leaves it (&uncommitted=1): no commit from the fixture.
  const written = await probe(site, { step: "write", uncommitted: "1" });
  const counted = await probe(site, { step: "read" });
  result.cases.uncommitted = { in_the_request_that_wrote: statements("write", written.answers), in_the_next_request: statements("read", counted.answers),
    rows_kept: Number(counted.answers?.[0]?.[0]?.[0]) };
  const failed = await probe(site, { step: "failing" });
  result.cases.failing = { statements: statements("failing", failed.answers), query_threw: failed.answers?.[0]?.thrown === true };
  const keyed = await probe(site, { step: "fk" });
  result.cases.foreign_key_to_a_missing_table = { statements: statements("fk", keyed.answers), table_created: Array.isArray(keyed.answers?.[1]) && keyed.answers[1].length === 1 };
} finally {
  writeFileSync(output, `${JSON.stringify(result, null, 1)}\n`);
  await browser.close();
}
console.log(`${arm}: uncommitted row kept: ${result.cases.uncommitted?.rows_kept}; a failed query() threw: ${result.cases.failing?.query_threw}; table with a foreign key to a missing table created: ${result.cases.foreign_key_to_a_missing_table?.table_created}; @@autocommit: ${JSON.stringify(result.cases.session?.[1]?.answer)}`);
