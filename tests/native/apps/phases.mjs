// Insert timers in a throwaway copy of each pinned application's worker. Any
// change in a measured call site requires reviewing its boundary again.
import assert from "node:assert/strict";
import { readFileSync, writeFileSync } from "node:fs";
import { join } from "node:path";

export function addPhases(dir, app) {
  function mark(file, anchor, before, after = "") {
    const path = join(dir, "src/runtime", file + ".js");
    const text = readFileSync(path, "utf8");
    assert.equal(text.split(anchor).length, 2, "Review " + anchor);
    writeFileSync(path, text.replace(anchor, () => before + "\n" + anchor + "\n" + after));
  }
  const start = name => "const started_" + name + " = performance.now();";
  const record = (name, value = "performance.now() - started_" + name) =>
    'console.info("bridge-phase", "' + name + '", ' + value + ');';
  const boot = "bootstrap";
  const moodle = app === "moodle";
  const omeka = app === "omeka-s";
  // Scalar counts only, written to the worker's volatile MEMFS at shutdown.
  const observer = readFileSync(new URL("./observe.inc", import.meta.url), "utf8");
  if (moodle) mark("config-template", "unset($CFG);\nglobal $CFG;", observer);
  else if (omeka) mark(boot, "$browserPhpCliPath = '/playground/php-wasm/php';", observer);
  else mark("php-prepend", "$_SERVER['SERVER_PORT'] = 80;", observer);
  const file = moodle ? boot : "vfs";
  mark(file, "const stream = await createDecodedTarStream(" + (moodle ? "archive.bytes" : "archiveBytes") + ", codec);", start("extract"));
  mark(file, moodle ? "const extractStats = await extractTarStreamToPhp(stream, php, MOODLE_ROOT);" :
    "const stats = await extractTarStreamToPhp(stream, php, root);", "", record("extract") + [
      '\nfor (const resource of performance.getEntriesByType("resource")) {',
      '  const path = new URL(resource.name).pathname;',
      '  const type = path.endsWith(".tar.zst") ? "core" : path.endsWith(".wasm") ? "wasm" : path.endsWith(".so") ? "module" : null;',
      '  if (type) console.info("bridge-fetch", type, resource.duration, resource.encodedBodySize);',
      '}',
    ].join("\n"));

  if (moodle) {
    mark(boot, "const snapshotMs = Math.round(performance.now() - tInstall);", "", record("snapshot", "snapshotMs"));
    mark(boot, "const installMs = Math.round(performance.now() - tInstall);", "", record("install", "installMs"));
    mark(boot, "const result = await executeBlueprint(blueprint, {", start("blueprint"));
    mark(boot, "hasLoginStep = blueprint.steps.some((s) => s.step === \"login\");",
      record("blueprint") + '\nfor (const step of result.timings ?? []) if (step.step === "login") ' + record("login", "step.durationMs"));
    return;
  }
  const config = omeka ? "effectiveConfig" : "config";
  mark(boot, omeka ? 'publish("Running automatic Omeka installer if needed.", 0.64);' :
    'publish("Running FacturaScripts deploy (compiling views and assets).", 0.55);', start("install"));
  mark(boot, omeka ? "if (effectiveConfig.autologin) {" : "if (config.autologin) {", record("install"));
  mark(boot, "const autologin = await performAutologin(php, " + config + ", publish);", start("login"), record("login"));
}
