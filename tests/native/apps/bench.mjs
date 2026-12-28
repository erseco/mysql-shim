// Run only after all arms pass their functional probes. No automatic retries.
import assert from "node:assert/strict";
import { spawnSync } from "node:child_process";
import { createHash } from "node:crypto";
import { readFileSync } from "node:fs";
import { arch, cpus, loadavg, platform, release, totalmem } from "node:os";
import { join } from "node:path";
import { fileURLToPath } from "node:url";
import { check, conditions, measure, order } from "./blocks.mjs";

const [, , count, browser, ...directories] = process.argv;
const rounds = Number(count);
assert.ok(Number.isInteger(rounds) && rounds > 0);
assert.ok(["chromium", "chrome"].includes(browser), "Requires Chromium resource timings");
const json = file => JSON.parse(readFileSync(file, "utf8"));
const systems = directories.map(directory => {
  const source = json(join(directory, "bridge.json"));
  const hash = name => createHash("sha256").update(readFileSync(join(directory, name))).digest("hex");
  const artifact = (folder, module) => {
    const file = json(join(directory, folder, "manifest.json")).artifacts[0].sourcePath;
    assert.equal(hash(join(folder, file)), module.sha256, "The side module changed");
  };
  if (source.extension) artifact("dist/bridge", source.extension);
  for (const module of source.modules ?? []) artifact("dist/experimental/" + module.name, module);
  assert.equal(hash("dist/php-worker.bundle.js"), source.worker_sha256);
  assert.equal(hash("tests/e2e/mysql-shim.spec.mjs"), source.spec_sha256);
  if (source.app === "omeka-s") assert.equal(hash("tests/e2e/helpers/probe.mjs"), source.helper_sha256);
  assert.equal(hash(source.app === "moodle" ? "tests/e2e/mysql-shim-probe.php" :
    "tests/e2e/fixtures/MysqlShimProbe/probe.php"), source.probe_sha256);
  return { directory, source };
});
const sources = systems.map(system => system.source);
check(sources);
const host = { os: platform(), release: release(), arch: arch(), cpu: cpus()[0].model,
  cpus: cpus().length, ram_bytes: totalmem(), node: process.version };
const log = record => process.stdout.write(JSON.stringify(record) + "\n");
const command = fileURLToPath(new URL("./run.mjs", import.meta.url));
log({ host, sources, browser, rounds });
let settings;
for (let round = 0; round < rounds; ++round) {
  for (const label of order(sources, round)) {
    const { directory, source } = systems.find(system => system.source.label === label);
    const row = { round: round + 1, label, start: new Date().toISOString(), load: loadavg() };
    for (const scope of ["measurement", "workflow"]) {
      try {
        const run = spawnSync(process.execPath, [command, directory, browser, scope],
          { encoding: "utf8", stdio: ["ignore", "pipe", "inherit"] });
        const report = run.stdout ? JSON.parse(run.stdout) : null;
        assert.ok(run.status === 0 && report?.status === "PASS" && report.tests.length === 1,
          "The application did not complete " + scope);
        assert.equal(report.label, label);
        assert.equal(report.bundle_sha256, source.bundle_sha256);
        const { sample, operation } = report.tests[0];
        if (scope === "measurement") {
          row.conditions = conditions(sample);
          settings ??= row.conditions;
          assert.deepEqual(row.conditions, settings, "Mismatched durability or interpreter settings");
          Object.assign(row, measure(sample, source));
        } else {
          assert.deepEqual(Object.keys(operation).sort(), ["complex_ms", "read_ms", "workflow_ms", "write_ms"]);
          assert.ok(operation.workflow_ms >= operation.write_ms + operation.read_ms + operation.complex_ms);
          Object.assign(row.metrics, operation);
        }
        assert.ok(Object.values(row.metrics).flat().every(value => Number.isFinite(value) && value >= 0));
      } catch (error) {
        log({ ...row, scope, status: "FAIL" });
        throw error;
      }
    }
    log({ ...row, status: "PASS" });
  }
}
