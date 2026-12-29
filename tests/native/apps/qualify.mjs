// Add the matched workflow timers and live connection checks to an isolated
// application fixture. Run once per selected release, outside the timed run.
import assert from "node:assert/strict";
import { execFileSync } from "node:child_process";
import { createHash } from "node:crypto";
import { readFileSync, writeFileSync } from "node:fs";
import { operations } from "./operations.mjs";
import { read, rebuild, replace, stage } from "./stage.mjs";

const [, , source, output, label, revision, release, mode = "normal"] = process.argv;
const { dir, path, metadata: meta, change, fixture, spec, save } = stage(source, output, { rebuildWorker: true });
const { app, backend } = meta;
const moodle = app === "moodle";
const omeka = app === "omeka-s";
const reference = backend === "sqlite";
const plugin = backend.startsWith("mysqlnd");
assert.match(label, /^[a-z][a-z0-9-]+$/u);
assert.match(revision, /^[a-f0-9]{40}$/u);
assert.ok(mode === "normal" || (moodle && mode === "install"));
assert.ok(!meta.label);
if (moodle) assert.ok(["4.5", "5.3"].includes(release));
else assert.equal(release, meta.release);
meta.label = label;
meta.library_revision = reference ? null : revision;
if (process.env.BRIDGE_EXPRESSIONS_REVISION) {
  assert.ok(!reference);
  assert.match(process.env.BRIDGE_EXPRESSIONS_REVISION, /^[a-f0-9]{40}$/u);
  meta.expressions_revision = process.env.BRIDGE_EXPRESSIONS_REVISION;
}
meta.mode = mode;
meta.instrumented = label.endsWith("-profile");
assert.equal(Boolean(meta.profile_sha256), meta.instrumented, "Keep profiling builds out of performance comparisons");

if (moodle && release === "4.5") {
  change(spec, 'const WEB_ROOT = "/www/moodle/public";', 'const WEB_ROOT = "/www/moodle";');
  change(spec, "?moodle=5.3&", "?moodle=4.5&");
  // Moodle 4.5 combines submission and grading in process_finish().
  change(fixture, "question_get_default_category($context->id, true)", "question_make_default_categories([$context])");
  change(fixture, "$attempt->process_submit(time(), false);\n    $attempt->process_grade_submission(time());",
    "$attempt->process_finish(time(), false, null, true);");
  change(fixture, "Moodle 5.3 E2E probe", "Moodle 4.5 E2E probe");
  assert.ok(meta.legacy.release.startsWith("4.5."));
  Object.assign(meta, meta.legacy);
}

if (mode === "install") {
  // Exercise the host's supported full CLI installer even when a snapshot exists.
  // Never label a snapshot boot as schema creation.
  const worker = "src/runtime/bootstrap.js";
  // The host's pre-snapshot compatibility runner loads xmldb_file before
  // xmldb_object. Use Moodle's standard dependency entry point in all arms.
  change(worker, "require_once($CFG->libdir.'/xmldb/xmldb_file.php');",
    "require_once($CFG->libdir.'/ddllib.php');");
  // The host initializes its language manager before the installer enters
  // Moodle's temporary-cache scope. Refresh it in that scope or repeated
  // language pack includes exhaust the same 512 MiB on the portable arm.
  const defaults = "admin_apply_default_settings(NULL, true);";
  change(worker, defaults, [
    "$languageCache = new \\\\core_cache\\\\allow_temporary_caches();",
    "get_string_manager(true);",
    "try {",
    "    " + defaults,
    "} finally {",
    "    unset($languageCache);",
    "    get_string_manager(true);",
    "}",
  ].join("\n"));
  const accept = "outputs.push({ stage: stage.id, output });";
  change(worker, accept, [
    'if (stage.id === "finalize" && !output.includes("[playground] finalize:defaults-applied")) {',
    '  throw new Error("Missing admin default settings");',
    "}",
    accept,
  ].join("\n"));
  change(worker, "const snapshotInfo = selectInstallSnapshot(archive.manifest, dbDialect);",
    "const snapshotInfo = null;");
  const call = read(path(worker)).match(/const snapshotLoaded = await loadInstallSnapshot\(php, \{[\s\S]+?\n    \}\);/u)[0];
  change(worker, call, "const snapshotLoaded = false;");
  const stageTime = "const stageMs = Math.round(performance.now() - stageStart);";
  change(worker, stageTime, stageTime + '\n    console.info("bridge-phase", "install_" + stage.id, stageMs);');
  change(spec, 'moodle ? "snapshot" : "install"', '"install"');
}

const fixtureCode = name => read(new URL(name, import.meta.url));
if (moodle) {
  // The expanded PHP probe exceeds Node's default request-header budget
  // when inlined into the launch URL. Serve the original blueprint bytes
  // from the same origin through the host's supported blueprint-url option.
  change(spec, "import { readFileSync }", "import { readFileSync, writeFileSync }");
  change(spec, "  await page.goto(", [
    '  const asset = new URL("../../dist/bridge-blueprint.json", import.meta.url);',
    '  writeFileSync(asset, Buffer.from(blueprint, "base64url"), { mode: 0o600 });',
    "  const shell = await page.goto(",
  ].join("\n"));
  change(spec, "blueprint=" + "$" + "{blueprint}", "blueprint-url=/dist/bridge-blueprint.json");
  change(spec, "  await waitForPlaygroundReady(page);\n}", [
    "  expect(shell?.ok()).toBe(true);",
    "  await waitForPlaygroundReady(page);",
    "}",
  ].join("\n"));
}
if (omeka) {
  // The About and Modules screens normally contact two external release
  // services. Use the supported application setting for an offline fixture.
  change("tests/e2e/helpers/probe.mjs", "  const blueprint = {",
    '  const blueprint = {\n    settings: {version_notifications: "0"},');
}
if (app === "facturascripts") {
  // The host's original fixture sends an UPDATE through the raw link after
  // autocommit(false). Real clients roll that update back on disconnect.
  // Give the test-only write an explicit boundary in every arm.
  change(fixture, "$answers = [];", [
    "$barcodes = ($_GET['step'] ?? '') === 'barcodes';",
    "if ($barcodes && !$db->beginTransaction()) { throw new RuntimeException('Cannot start barcode setup'); }",
    "$answers = [];",
  ].join("\n"));
  change(fixture, "$library = null;", [
    "if ($barcodes && !$db->commit()) { throw new RuntimeException('Cannot commit barcode setup'); }",
    "$library = null;",
  ].join("\n"));
  change(spec, "  barcodes: [", [
    '  persistedCodes: [["SELECT codbarras FROM variantes", expect.any(Array)]],',
    "  barcodes: [",
  ].join("\n"));
  change(spec, "  const { answers } = await probe(page, step);", [
    "  const { answers } = await probe(page, step);",
    '  if (step === "barcodes") {',
    '    const check = await probe(page, "persistedCodes");',
    '    const accounting = Array.from({length: 9}, (_, i) => "CONTA" + (621 + i));',
    '    expect(check.answers[0].flat().sort()).toEqual(["0001", "01", "1", ...accounting]);',
    "  }",
  ].join("\n"));
}
const pdo = reference ? "$sqlite" : plugin ? "$session->engine->pdo()" :
  !meta.modules ? "$observed->pdo()" : omeka ? "$wrapped->getAttribute(10001)" :
  "MysqlSqliteBridge\\Tests\\Mysqli\\Session::$last->get()->engine->pdo()";
const metrics = fixtureCode("./metrics.inc")
  .replace("SHIM_ENGINE", String(!reference))
  .replace("NATIVE_WEIGHTS", String(meta.features?.includes("unicode") ?? false))
  .replace("MEASURE_BEGIN", reference ? "{" : "if ($library !== null) {")
  .replace("MEASURE_OUTPUT", reference ? "$reference" : "$library['diagnostics']")
  .replace("MEASURE_CONNECTION", pdo);
const header = "header('Content-Type: application/json');";
change(fixture, header, metrics + "\n" + header);
execFileSync("php", ["-l", path(fixture)], { stdio: "inherit" });

const original = read(path(spec));
let code = operations(app, original);
if (!reference) {
  const expected = meta.installed_sha256 ?? meta.override_sha256;
  assert.match(expected, /^[a-f0-9]{64}$/u);
  const owned = "expect(library.source.sha256).toBe(library.sha256);";
  code = replace(code, owned, owned + '\n    expect(library.sha256).toBe("' + expected + '");');
}
if (app === "facturascripts") {
  const start = original.indexOf('test("an invoice has the lines');
  const first = 'await expectAnswers(page, "invoice");';
  const end = original.indexOf(first, start);
  assert.ok(start > 0 && end > start);
  const invoice = original.slice(start, end + first.length).replace(/test\(".*?",/u, 'test("a full credit note reverses all discounts and taxes",');
  code += "\n" + fixtureCode("./credit.mjs") + "\n" + invoice + "\n" + fixtureCode("./refund.mjs") + "\n});\n";
}
const begin = "const start = performance.now();\n  if (moodle)";
code = replace(code, begin, fixtureCode("./network.mjs") + "\n" + begin);
const boot = "sample.boot_ms = performance.now() - start;";
const dashboard = moodle ? [
  'await expect(getMoodleFrame(page).locator("body#page-my-index")).toBeVisible();',
  'sample.to_dashboard_ms = performance.now() - start;',
] : [
  "const visit = performance.now();",
  omeka ? 'await open(page, "/admin");' : 'await open(page, "/Dashboard");',
  omeka ? 'await expect(remoteFrame(page).locator("#dashboard")).toBeVisible();' :
    'await expect(remote(page).locator("h1.h4 span.ms-2")).toContainText(/Playground|Empresa/u);',
  "sample.to_dashboard_ms = performance.now() - start;",
  "sample.dashboard_ms = performance.now() - visit;",
  omeka ? 'await open(page, "/admin/module");' : 'await open(page, "/ListCliente");',
  omeka ? 'await expect(remoteFrame(page).locator("body")).toContainText("MySQL Shim Probe");' :
    'await waitForCustomers(page);',
];
code = replace(code, boot, [
  boot, 'page.context().off("requestfinished", responseSize);',
  ...dashboard,
  "await Promise.all(sizes);", "sample.network = traffic;",
  "expect(traffic.responses).toBeGreaterThan(0);",
  "expect(traffic.http_bytes).toBeGreaterThan(0);",
].join("\n"));
const initial = "sample.initial = await verify();";
code = replace(code, initial, [
  initial,
  "expect(sample.initial.database.database_bytes).toBeGreaterThan(0);",
].join("\n"));
const reopened = "sample.reopened = await verify();";
code = replace(code, reopened, [
  reopened,
  "expect(sample.reopened.database.pragmas).toEqual(sample.initial.database.pragmas);",
  "expect(sample.reopened.database.modules).toEqual(sample.initial.database.modules);",
].join("\n"));
writeFileSync(path(spec), code);
execFileSync(process.execPath, ["--check", path(spec)]);

const config = moodle ? "src/runtime/config-template.js" : omeka ? "src/runtime/bootstrap.js" : "src/runtime/php-prepend.js";
change(config, "'functions', 'unicode']", "'functions', 'unicode', 'native_unicode', 'native_folds']");
if (app === "facturascripts") {
  // Match the host's offline Forja seed for the optional external news feed.
  change(config, "['forja_builds', 'forja_plugins']", "['forja_builds', 'forja_plugins', 'dashboard-news']");
}
const observing = "if (($_GET['bridge_sample'] ?? null) === '1') {";
change(config, observing, observing + "\n    $GLOBALS['bridgeStart'] = hrtime(true);");
const peak = "$counters['peak_php_bytes'] = memory_get_peak_usage();";
change(config, peak, peak + "\n        $counters['php_after_hook_us'] = (hrtime(true) - $GLOBALS['bridgeStart']) / 1000;");
const profile = "class_exists(MysqlSqliteBridge\\\\Profile::class, false)";
change(config, peak, [
  peak,
  "        if (" + profile + " !== " + meta.instrumented + ") { throw new RuntimeException('Unexpected profiler state'); }",
  meta.instrumented ? "        $counters['sql'] = MysqlSqliteBridge\\\\Profile::report();" : "",
].join("\n"));
rebuild(dir);
const digest = name => createHash("sha256").update(readFileSync(path(name))).digest("hex");
meta.worker_sha256 = digest("dist/php-worker.bundle.js");
meta.spec_sha256 = digest(spec);
meta.probe_sha256 = digest(fixture);
if (omeka) meta.helper_sha256 = digest("tests/e2e/helpers/probe.mjs");
save();
console.log(meta);
