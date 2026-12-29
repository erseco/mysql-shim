// Clone an already instrumented control, then replace only its database entry
// point. This keeps the host application package, PHP library and snapshots.
import assert from "node:assert/strict";
import { execFileSync } from "node:child_process";
import { createHash } from "node:crypto";
import { mkdirSync, readFileSync, writeFileSync } from "node:fs";
import { basename, join } from "node:path";
import { read, rebuild, replace, stage } from "./stage.mjs";

const [, , source, output, mode, binary, session] = process.argv;
assert.ok(["direct", "mysqlnd", "mysqlnd-both"].includes(mode) && session,
  "driver.mjs CONTROL NEW_DIRECTORY direct|mysqlnd|mysqlnd-both MODULES SESSION_PHP");
const digest = file => createHash("sha256").update(readFileSync(file)).digest("hex");
const { dir, path, metadata, change, fixture, spec, save } = stage(source, output, { rebuildWorker: true });
const { app, backend } = metadata;
assert.ok(["portable", "accelerated"].includes(backend));
const moodle = app === "moodle";
const omeka = app === "omeka-s";
const frontend = omeka ? "pdo_mysql" : "mysqli";
const plugin = mode !== "direct";
const host = plugin ? "bridge.invalid" : "localhost";
const moduleName = plugin ? "mysqlnd_bridge" : frontend;
const version = plugin || omeka ? "0.1.0-dev" : "0.1.0-sqlite-dev";
const frontends = mode === "mysqlnd-both" ? ["mysqli", "pdo_mysql"] : [frontend];
const identity = "if (phpversion('" + moduleName + "') !== '" + version +
  "' || !extension_loaded('" + frontend + "')" +
  (plugin ? " || !extension_loaded('mysqlnd')" +
  frontends.map(name => " || phpversion('" + name + "') !== PHP_VERSION").join("") +
  (frontends.includes("mysqli") ? " || (bool) ini_get('mysqli.allow_persistent')" : "") : "") +
  ") { throw new RuntimeException('Unexpected experimental driver'); }";
const loader = "src/runtime/php-loader.js";

// Preserve the order required by PHP module dependencies. Record every binary.
metadata.backend = (plugin ? mode : frontend) + (backend === "accelerated" ? "+accelerated" : "");
metadata.session_sha256 = digest(session);
const names = plugin ? ["mysqlnd", ...frontends, moduleName] : [frontend + "_sqlite"];
const options = [];
metadata.modules = names.map(name => {
  const parent = plugin ? join(binary, name) : binary;
  const manifestPath = join(parent, "manifest.json");
  const manifest = JSON.parse(read(manifestPath));
  assert.equal(manifest.name, name);
  if (name === names.at(-1)) assert.equal(manifest.version, version);
  assert.equal(manifest.artifacts.length, 1);
  const [artifact] = manifest.artifacts;
  assert.equal(artifact.phpVersion, "8.3");
  assert.equal(basename(artifact.sourcePath), artifact.sourcePath);
  const moduleFile = join(parent, artifact.sourcePath);
  const relative = "dist/experimental/" + name;
  mkdirSync(path(relative), { recursive: true });
  writeFileSync(path(relative + "/manifest.json"), readFileSync(manifestPath));
  writeFileSync(path(relative + "/" + artifact.sourcePath), readFileSync(moduleFile));
  options.push('{source: {format: "manifest", manifestUrl: new URL("/' + relative + '/manifest.json", location.href)}}');
  return { name, version: manifest.version, bytes: readFileSync(moduleFile).length, sha256: digest(moduleFile) };
});

// A request-local count verifies traffic through the selected driver on each
// warm page. The session, driver logic and underlying engine are shared.
const query = plugin ? "public function run(?string $sql, array|bool $params): array" :
  omeka ? "public function run(string $sql, bool|array $action): Result|QueryException" :
  "public function execute(string $sql, ?array $binding): array";
const opening = query + "\n    {";
const observed = replace(read(session), opening, opening +
  "\n        if (isset($GLOBALS['bridgeCalls'])) { ++$GLOBALS['bridgeCalls']; }");
const runtime = "const runtimeId = await loadWebRuntime(resolvedPhpVersion, {";
const added = options.join(",");
if (backend === "accelerated") {
  change(loader, runtime + "extensions: [", runtime + "extensions: [" + added + ",", moodle ? 2 : 1);
} else {
  change(loader, runtime, runtime + "extensions: [" + added + "],", moodle ? 2 : 1);
}
if (plugin && frontends.includes("mysqli")) {
  if (moodle) {
    const init = "const entries = createPhpIniEntries();";
    change(loader, init, init + '\n  entries["mysqli.allow_persistent"] = "0";');
  } else {
    const init = omeka ? "await setPhpIniEntries(php, {" : "const PHP_INI_ENTRIES = {";
    change(loader, init, init + '\n  "mysqli.allow_persistent": "0",');
  }
}
change(loader, "const php = new PHP(runtimeId);",
  'const php = new PHP(runtimeId);\nphp.writeFile("/bridge-session.php", ' + JSON.stringify(observed) + ');', moodle ? 2 : 1);
const config = moodle ? "src/runtime/config-template.js" : omeka ? "src/runtime/bootstrap.js" : "src/runtime/php-prepend.js";
const warm = "if (($_GET['bridge_sample'] ?? null) === '1') {";
change(config, warm, warm + "\n    $GLOBALS['bridgeCalls'] = 0;");
change(config, "$counters = [];", "$counters = ['driver_calls' => $GLOBALS['bridgeCalls']];");
change(spec, "expect(counters.peak_php_bytes).toBeGreaterThan(0);",
  "expect(counters.peak_php_bytes).toBeGreaterThan(0);\n    expect(counters.driver_calls).toBeGreaterThan(0);");

if (moodle) {
  change(config, 'mysqlDialect ? "sqlite" : "pdo"', 'mysqlDialect ? "native" : "pdo"');
  change(config, "$CFG->directorypermissions = 0777;", [
    "$CFG->directorypermissions = 0777;",
    "if ($CFG->dbtype === 'mysqli') {",
    identity,
    "$CFG->dbhost = '" + host + "'; $CFG->dbuser = ''; $CFG->dbpass = '';",
    "$CFG->dboptions += ['dbengine' => 'InnoDB', 'dbtransactions' => true, 'dbcollation' => 'utf8mb4_unicode_ci'];",
    "putenv('MYSQL_SQLITE_BRIDGE_PATH=' . $CFG->dboptions['file']);",
    "putenv('MYSQL_SQLITE_BRIDGE_DBNAME=' . $CFG->dbname);",
    "define('MYSQL_SQLITE_BRIDGE_OPTIONS', [",
    "  'pragmas' => ['synchronous=OFF', 'journal_mode=TRUNCATE', 'temp_store=MEMORY', 'cache_size=-8000', 'locking_mode=EXCLUSIVE'],",
    "  'sql_mode' => 'STRICT_ALL_TABLES',",
    "  'variables' => ['version' => '8.4.0', 'default_storage_engine' => 'InnoDB', 'collation_database' => 'utf8mb4_unicode_ci',",
    "    'character_set_database' => 'utf8mb4', 'innodb_file_per_table' => 'ON', 'innodb_large_prefix' => 'ON', 'max_allowed_packet' => 67108864],",
    "]);",
    "require_once __DIR__ . (is_dir(__DIR__ . '/public/lib/dml') ? '/public' : '') . '/lib/dml/mysql_shim/autoload.php';",
    "require_once '/bridge-session.php';",
    "}",
  ].join("\n"));
  for (const name of [fixture, spec, "tests/e2e/mysql-dialect.spec.mjs"]) {
    change(name, "mysqli_sqlite_moodle_database", "mysqli_native_moodle_database");
  }
} else if (omeka) {
  const database = "src/shared/database.js";
  const ini = read(path(database)).match(/export function buildDatabaseIni\(\) \{[\s\S]*?\n\}/u)[0];
  // PR 304 removed the explicit optimize request when the engine took
  // ownership of it. Mirror the exact configuration of the selected host.
  const pragmas = [...ini.matchAll(/driverOptions\.pragmas\.\d+ = "([^"]+)"/gu)].map(match => match[1]);
  assert.deepEqual(pragmas, metadata.revision === "796d258ca6d53cabcb17c04f55fb413f57df9679" ?
    ["journal_mode = WAL"] : ["journal_mode = WAL", "optimize = 0x10002"]);
  metadata.driver_pragmas = pragmas;
  change(database, ini, [
    "export function buildDatabaseIni() {",
    "  return ['user = \"\"', 'password = \"\"', 'dbname = \"omeka\"', 'host = \"" + host + "\"', ''].join(\"\\n\");",
    "}",
  ].join("\n"));
  const autoload = "require_once '${MYSQL_SHIM_AUTOLOAD_PATH}';";
  change(database, autoload, [
    identity, autoload, "require_once '/bridge-session.php';",
    "putenv('MYSQL_SQLITE_BRIDGE_DBNAME=omeka');",
    "putenv('MYSQL_SQLITE_BRIDGE_PATH=${PLAYGROUND_DB_PATH}');",
    "define('MYSQL_SQLITE_BRIDGE_OPTIONS', ['pragmas' => " + JSON.stringify(pragmas) + "]);",
  ].join("\n"));
  change(config, "[['pdo_mysql'], ['fileinfo']]", "[['fileinfo']]");
  change(spec, "MysqlShim\\\\Doctrine\\\\Dbal2\\\\Driver", "Doctrine\\\\DBAL\\\\Driver\\\\PDO\\\\MySQL\\\\Driver");
} else {
  change(config, "require_once '${MYSQLI_SHIM_PATH}';", [
    identity, "require_once '${FS_ROOT}/mysql-shim/autoload.php';",
    "require_once '/bridge-session.php';",
    "putenv('MYSQL_SQLITE_BRIDGE_DBNAME=facturascripts');",
    "putenv('MYSQL_SQLITE_BRIDGE_PATH=${dbPath}');",
    "define('MYSQL_SQLITE_BRIDGE_OPTIONS', ['pragmas' => [], 'variables' => ['version' => '8.4.0']]);",
  ].join("\n"));
  change("src/runtime/bootstrap.js", "define('FS_DB_HOST', '${PLAYGROUND_DB_PATH}');", "define('FS_DB_HOST', '" + host + "');");
  // The SQL fixture inspects a false return and errno on its deliberate errors.
  change(fixture, "$statements = [];", "mysqli_report(MYSQLI_REPORT_OFF);\n$statements = [];");
  if (plugin) change("tests/e2e/database.spec.mjs", "/MYSQL 8\\.4\\.0-sqlite/i", "/MYSQL 8\\.4\\.0-bridge/i");
}

// Read the actual application's connection. Never open a second handle.
const link = moodle ? "$connection" : "$link";
const excluded = moodle ? "/mysqli_sqlite_moodle_database.php" :
  omeka ? "/src/Doctrine/Dbal2/Driver.php" : "/mysql-shim/mysqli.php";
const omitted = [
  "foreach (get_included_files() as $loaded) {",
  "    if (str_ends_with($loaded, '" + excluded + "')) {",
  "        throw new RuntimeException('The old application adapter was loaded');",
  "    }",
  "}",
];
const frontendCheck = omeka ? [
  "$connection->connect();",
  "$wrapped = $connection->getWrappedConnection();",
  "if (!$wrapped instanceof PDO || $wrapped->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql'",
  "    || get_class($connection->getDriver()) !== 'Doctrine\\DBAL\\Driver\\PDO\\MySQL\\Driver') {",
  "    throw new RuntimeException('Unexpected Omeka driver');",
  "}",
] : [
  "if (!" + link + " instanceof mysqli) { throw new RuntimeException('Missing mysqli'); }",
  moodle ? "if (get_class($DB) !== 'mysqli_native_moodle_database') { throw new RuntimeException('Unexpected Moodle driver'); }" : "",
];
const evidence = plugin ? [
  "$session = MysqlSqliteBridge\\Tests\\Mysqlnd\\Session::$last?->get();",
  "if (!$session) { throw new RuntimeException('No live mysqlnd session'); }",
  "$routes = $session->engine->stats();",
  "$sqlite = $session->engine->pdo()->getAttribute(PDO::ATTR_SERVER_VERSION);",
] : omeka ? [
  "$routes = $wrapped->getAttribute(10000);",
  "$sqlite = $wrapped->getAttribute(10001)->getAttribute(PDO::ATTR_SERVER_VERSION);",
] : [
  "$connectionStats = mysqli_sqlite_diagnostics(" + link + ");",
  "$routes = $connectionStats['routes'];",
  "$sqlite = $connectionStats['sqlite'];",
];
const text = read(path(fixture));
const old = text.match(/\$library = null;[\s\S]*?\n\/\/ Called from the existing/u)[0];
change(fixture, old, [
  "$library = null;", moodle ? "if ($connection instanceof mysqli) {" : "{", identity,
  ...omitted, ...frontendCheck, ...evidence,
  "$file = (new ReflectionClass(MysqlSqliteBridge\\Engine::class))->getFileName();",
  "$directory = dirname($file, 2);",
  "$library = ['file' => $file, 'source' => json_decode(file_get_contents($directory . '/SOURCE.json'), true),",
  "    'sha256' => " + (moodle ? "installed_checksum" : "installedChecksum") + "($directory), 'statements' => array_sum($routes)];",
  "}", "// Called from the existing",
].join("\n"));
change(fixture, "$observed = " + (omeka ? "$engine" : link + "->engine()") + ";", "");
change(fixture, "$observed->pdo()->getAttribute(PDO::ATTR_SERVER_VERSION)", "$sqlite");
change(fixture, "'statements' => $observed->stats(),",
  "'statements' => $routes,\n        'driver' => ['name' => '" + moduleName + "', 'version' => phpversion('" + moduleName + "')],");
change(spec, "const diagnostics = library.diagnostics;", "const diagnostics = library.diagnostics;\n    expect(diagnostics.driver).toEqual(" +
  JSON.stringify({ name: moduleName, version }) + ");");
execFileSync("php", ["-l", path(fixture)], { stdio: "inherit" });
rebuild(dir);
save();
console.log(metadata);
