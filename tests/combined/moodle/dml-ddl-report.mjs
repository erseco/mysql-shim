#!/usr/bin/env node
// Turns what dml-ddl.sh left in its output directories into one JSON object, on standard
// output, with no path of this computer in it.
//
//   node dml-ddl-report.mjs <moodle-tree> bridge=<output-dir> [mysql=<output-dir>] > dml-ddl-<arm>.json
//
// Per backend and suite: PHPUnit's own totals, every test that did not pass with its
// message, and, apart, the tests that open a second connection (found in the test's
// source, not by their result): through the bridge they are never counted as passed.
// Then the statements that the two observed tests sent, as the connection received
// them, each with its answer.

import { existsSync, readFileSync } from "node:fs";
import { join, resolve } from "node:path";

const [tree, ...backends] = process.argv.slice(2);
let dir = null;
const pub = existsSync(join(tree, "public/lib/dml")) ? "public/" : "";
const text = (s) => s.replace(/&lt;/g, "<").replace(/&gt;/g, ">").replace(/&quot;/g, '"').replace(/&apos;/g, "'").replace(/&#10;/g, "\n").replace(/&#13;/g, "").replace(/&amp;/g, "&");
const attribute = (attrs, name) => text(new RegExp(`\\b${name}="([^"]*)"`).exec(attrs)?.[1] ?? "");

// The names of the tests whose body opens another connection of its own.
function secondConnection(source) {
  const names = [];
  const tests = source.split(/\n {4}public function (?=test_)/).slice(1);
  for (const body of tests) {
    if (/get_driver_instance\(|\$DB2\b/.test(body)) names.push(/^\w+/.exec(body)[0]);
  }
  return names;
}

function suite(name) {
  const log = existsSync(join(dir, `${name}.log`)) ? readFileSync(join(dir, `${name}.log`), "utf8") : "";
  const xml = existsSync(join(dir, `${name}.xml`)) ? readFileSync(join(dir, `${name}.xml`), "utf8") : "";
  const needTwo = secondConnection(readFileSync(join(tree, `${pub}lib/${name}/tests/${name}_test.php`), "utf8"));
  const cases = [];
  for (const [, attrs, , inner = ""] of xml.matchAll(/<testcase\b([^>]*?)(\/>|>([\s\S]*?)<\/testcase>)/g)) {
    const problem = /<(failure|error|skipped|warning|incomplete|risky)\b[^>]*?(?:\/>|>([\s\S]*?)<\/\1>)/.exec(inner);
    cases.push({
      name: attribute(attrs, "name"),
      status: problem ? (problem[1] === "failure" ? "failed" : problem[1] === "error" ? "errored" : problem[1]) : "passed",
      message: problem?.[2] ? text(problem[2]).trim().split("\n").slice(0, 25).join("\n") : undefined,
    });
  }
  const summary = /^(OK \(.*\)|Tests: .*)$/m.exec(log)?.[1] || null;
  const number = (key) => Number(new RegExp(`${key}: (\\d+)`).exec(summary || "")?.[1] ?? (key === "Tests" ? (/OK \((\d+) tests?/.exec(summary || "")?.[1] ?? Number.NaN) : 0));
  const base = (test) => test.name.split(" with data set")[0];
  return {
    phpunitSummary: summary,
    tests: number("Tests"),
    assertions: Number(/(\d+) assertions/.exec(summary || "")?.[1] ?? number("Assertions")),
    errors: number("Errors"),
    failures: number("Failures"),
    skipped: number("Skipped"),
    incomplete: number("Incomplete"),
    risky: number("Risky"),
    casesInJunit: cases.length,
    passedInJunit: cases.filter((c) => c.status === "passed").length,
    needSecondConnection: needTwo.map((n) => ({ name: n, status: cases.find((c) => base(c) === n)?.status ?? "not in the report" })),
    passedWithoutSecondConnectionTests: cases.filter((c) => c.status === "passed" && !needTwo.includes(base(c))).length,
    notPassing: cases.filter((c) => c.status !== "passed"),
    phpWarnings: [...new Set(log.match(/^(?:PHP )?(?:Warning|Deprecated|Notice|Fatal error):.*$/gm) || [])].slice(0, 20),
  };
}

function observed(name) {
  const file = join(dir, `${name}.jsonl`);
  const log = existsSync(join(dir, `${name}.log`)) ? readFileSync(join(dir, `${name}.log`), "utf8") : "";
  const statements = existsSync(file)
    ? readFileSync(file, "utf8").split("\n").filter(Boolean).map((line) => JSON.parse(line)).map((s) => ({ sent: s.sent, ok: s.ok, rows: s.rows, affected: s.affected, errno: s.errno, error: s.error }))
    : [];
  // What Moodle asks of its own tables around the test says nothing of it.
  const own = statements.filter((s) => /test_table/.test(s.sent));
  return {
    phpunitSummary: /^(OK \(.*\)|Tests: .*)$/m.exec(log)?.[1] || null,
    failure: /^\d+\) [\s\S]*?(?=\n\n(?:FAILURES|ERRORS|--|\d+\)))/m.exec(log)?.[0]?.split("\n").slice(0, 20).join("\n") || null,
    statementsSeen: statements.length,
    statementsOnTheTestTable: own,
  };
}

function backend(name, directory) {
  dir = directory;
  const init = existsSync(join(dir, "init.log")) ? readFileSync(join(dir, "init.log"), "utf8") : "";
  const log = existsSync(join(dir, "dml.log")) ? readFileSync(join(dir, "dml.log"), "utf8") : "";
  return {
    backend: name === "bridge" ? "the bridge, through the Playground's driver (mysqli_sqlite_moodle_database), on a SQLite file" : "MySQL, through Moodle's own driver (mysqli_native_moodle_database)",
    environment: /^Php: .*$/m.exec(log)?.[0] || null,
    phpunit: /^PHPUnit [\d.]+/m.exec(log)?.[0] || null,
    initLastLine: init.trim().split("\n").at(-1),
    dml: suite("dml"),
    ddl: suite("ddl"),
    observed: { test_sql_equal: observed("sql-equal"), test_change_field_precision: observed("change-field-precision"), test_unique_index_collation_trouble: observed("unique-index-collation") },
  };
}

const source = join(tree, `${pub}lib/dml/mysql_shim/SOURCE.json`);
const version = readFileSync(join(tree, `${pub}version.php`), "utf8");
const out = {
  moodle: { release: /\$release\s*=\s*'([^']+)'/.exec(version)?.[1], version: /\$version\s*=\s*([\d.]+)/.exec(version)?.[1] },
  bridgeInTheTree: existsSync(source) ? JSON.parse(readFileSync(source, "utf8")) : null,
  tests: [`${pub}lib/dml/tests/dml_test.php`, `${pub}lib/ddl/tests/ddl_test.php`],
  how: "dml-ddl.sh: one PHPUnit process at a time, -d memory_limit=1G, prefix phpu_",
};
for (const pair of backends) {
  const [name, directory] = pair.split("=");
  out[name] = backend(name, directory);
}
// No path of this computer in what is kept.
const here = new RegExp(`${resolve(tree).replace(/[.*+?^${}()|[\]\\]/g, "\\$&")}/?`, "g");
process.stdout.write(`${JSON.stringify(out, null, 1).replace(here, "")}\n`);
