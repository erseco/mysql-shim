// Compare the application's own SQLite path with the same test operations.
// The historic Omeka Playground needs the newer fixture files (see VARIANTS.md).
import assert from "node:assert/strict";
import { execFileSync } from "node:child_process";
import { readFileSync, writeFileSync } from "node:fs";
import { join, resolve } from "node:path";
import { fileURLToPath } from "node:url";

const [, , app, source, output] = process.argv;
const moodle = app === "moodle";
assert.ok(moodle || app === "omeka-s");
assert.ok(!process.env.BRIDGE_DIST, "Use the unmodified application bundle");
const dir = resolve(output);
const path = name => join(dir, name);
const read = file => readFileSync(file, "utf8");
const fixture = path(moodle ? "tests/e2e/mysql-shim-probe.php" : "tests/e2e/fixtures/MysqlShimProbe/probe.php");
const spec = path("tests/e2e/mysql-shim.spec.mjs");
const driver = moodle ? "sqlite3_pdo_moodle_database" : "Omeka\\Db\\Driver\\SqliteDriver";
const run = fileURLToPath(new URL("./prepare.mjs", import.meta.url));
execFileSync(process.execPath, [run, app, source, dir], { stdio: "inherit" });

const meta = JSON.parse(read(path("bridge.json")));
meta.backend = "sqlite";
meta.driver = driver;
if (!moodle) {
  const historical = JSON.parse(read(path("assets/manifests/latest.json")));
  meta.app_revision = historical.source.commit;
  assert.equal(meta.revision, "7df7e8f6bf31e9a6858305ff1ba6776a588494aa");
  assert.equal(meta.app_revision, "97e03da7d2281c8cc7ae75ea239d189126c0d4b7");
}

function replace(text, needle, value) {
  assert.equal(text.split(needle).length, 2, "Review " + needle);
  return text.replace(needle, () => value);
}

// Observe the live PDO connection. Keep the module's table, seed rows,
// statements, multilingual UI workflow and gradebook expectations unchanged.
const original = read(fixture);
const instrumentation = original.match(/\/\/ Called from the existing[\s\S]+?\nheader\('Content-Type: application\/json'\);/u)[0];
const counters = instrumentation.match(/\$samples = '[\s\S]*?unlink\(\$samples\);\n    \}/u)[0];
const evidence = [
  moodle ? "$sqlite = (fn() => $this->pdb)->call($DB);" : "$sqlite = $wrapped;",
  moodle ? "$driver = get_class($DB);" : "$driver = get_class($connection->getDriver());",
  "if ($library !== null || extension_loaded('mysql_sqlite_bridge') || class_exists(MysqlSqliteBridge\\Engine::class, false)",
  "    || !$sqlite instanceof PDO || $sqlite->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite'",
  "    || $driver !== '" + driver + "') {",
  "    throw new RuntimeException('Unexpected application SQLite connection');",
  "}",
  "$reference = ['php' => PHP_VERSION, 'integer_bytes' => PHP_INT_SIZE, 'native' => null,",
  "    'sqlite' => $sqlite->getAttribute(PDO::ATTR_SERVER_VERSION), 'peak_php_bytes' => memory_get_peak_usage(),",
  "    'driver' => ['name' => $driver]];",
  replace(counters, "$library['diagnostics']['warm']", "$reference['warm']"),
  "header('Content-Type: application/json');",
].join("\n");
writeFileSync(fixture, replace(replace(original, instrumentation, evidence),
  "'answers' => $answers", "'answers' => $answers, 'reference' => $reference"));
execFileSync("php", ["-l", fixture], { stdio: "inherit" });

let code = read(spec);
if (moodle) {
  // Select the shipped SQLite snapshot only in the three reference workloads.
  for (const title of ["grades are stored", "measure application requests", "a quiz grades a student"]) {
    const index = code.indexOf('test("' + title);
    assert.ok(index > 0);
    const suffix = code.slice(index);
    const next = suffix.indexOf('\ntest("', 1);
    const block = next === -1 ? suffix : suffix.slice(0, next);
    code = replace(code, block, replace(block, 'boot(page, "db=mysql&")', 'boot(page, "")'));
  }
}
code = replace(code, "const { library, answers } = await probe(page, query);",
  "const { library, answers, reference } = await probe(page, query);");
code = replace(code, code.match(/expect\(library\.source\.sha256\)[\s\S]*?const diagnostics = library\.diagnostics;/u)[0],
  "expect(library).toBeNull();\n    const diagnostics = reference;\n    expect(diagnostics.driver.name).toBe(" + JSON.stringify(driver) + ");");
writeFileSync(spec, code);
writeFileSync(path("bridge.json"), JSON.stringify(meta, null, 2) + "\n");
console.log(meta);
