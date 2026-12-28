// Launch the staged app on loopback and emit only timings, counters and test outcomes.
import assert from "node:assert/strict";
import { spawn } from "node:child_process";
import { once } from "node:events";
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from "node:fs";
import { createServer } from "node:net";
import { tmpdir } from "node:os";
import { join, resolve } from "node:path";
import { setTimeout as pause } from "node:timers/promises";
import { measure, verifyBackend } from "./blocks.mjs";

const [, , directory, browser, scope = "measurement"] = process.argv;
const dir = resolve(directory);
const metadata = JSON.parse(readFileSync(join(dir, "bridge.json")));
const moodle = metadata.app === "moodle";
assert.ok(["chromium", "firefox", "webkit", "chrome"].includes(browser));
assert.ok(["measurement", "suite", "workflow"].includes(scope) ||
  (scope === "credit" && metadata.app === "facturascripts" && metadata.label) ||
  (scope === "plugins" && metadata.plugins) ||
  (scope === "export" && metadata.plugins && metadata.app === "omeka-s") ||
  (scope === "purchase" && metadata.app === "facturascripts") || (scope === "quiz" && moodle));
assert.ok(scope !== "suite" || metadata.backend !== "sqlite", "The dialect suite requires MySQL mode");
const engine = browser === "chrome" ? "chromium" : browser;
const socket = createServer().listen(0, "127.0.0.1");
await once(socket, "listening");
const port = socket.address().port;
await new Promise(resolve => socket.close(resolve));

const url = "http://127.0.0.1:" + port;
const env = { ...process.env, PORT: String(port), PLAYWRIGHT_WEBKIT: "1",
  PLAYWRIGHT_EXTERNAL_SERVER: "1", PLAYWRIGHT_BASE_URL: url, MYSQL_SHIM_REF: "local" };
const temporary = mkdtempSync(join(tmpdir(), "playground-measurement-"));
const server = spawn(process.execPath, moodle ?
  ["node_modules/http-server/bin/http-server", ".", "-a", "127.0.0.1", "-p", String(port), "-c-1"] :
  ["scripts/dev-server.mjs"], { env, cwd: dir, stdio: ["ignore", "ignore", "inherit"] });
let runner;
const stop = () => { runner?.kill(); server.kill(); };
process.on("SIGINT", stop);
process.on("SIGTERM", stop);

function flatten(suite) {
  return [...(suite.specs ?? []), ...(suite.suites ?? []).flatMap(flatten)];
}

try {
  const started = Date.now();
  while (true) {
    assert.equal(server.exitCode, null, "Development server exited");
    if (Date.now() - started > 15000) throw new Error("Development server failed to start");
    const ready = await fetch(url + "/bridge.json").catch(() => null);
    if (ready?.ok) {
      assert.deepEqual(await ready.json(), metadata);
      break;
    }
    await pause(100);
  }
  const args = ["node_modules/@playwright/test/cli.js", "test", "tests/e2e/mysql-shim.spec.mjs",
    "--workers=1", "--retries=0", "--reporter=json", "--output=" + temporary,
    (moodle ? "--project=" : "--browser=") + engine];
  if (browser === "chrome") {
    writeFileSync(join(dir, "bridge.config.mjs"), 'import base from "./playwright.config.mjs";\nexport default { ...base, use: { ...base.use, channel: "chrome" } };\n');
    args.push("--config=bridge.config.mjs");
  }
  if (scope === "plugins") {
    if (moodle) {
      args[2] = "tests/e2e/blueprint-reload.spec.mjs";
      args.push("--grep=restores blueprint files/plugins on Moodle " + metadata.release.slice(0, 3));
    } else args.push("--grep=Omeka provisions add-ons|ATE blueprint installs|MultiCompany demo switches");
  }
  if (scope === "credit") args.push("--grep=a full credit note");
  if (scope === "export") args.push("--grep=EasyAdmin exports the synthetic item table");
  if (scope === "suite") args.push(moodle ? "tests/e2e/mysql-dialect.spec.mjs" : "tests/e2e/database.spec.mjs");
  if (scope === "measurement") args.push("--grep=measure application requests with verified driver");
  if (scope === "purchase") args.push("--grep=a purchase persists the supplier");
  if (scope === "quiz") args.push("--grep=a quiz grades a student");
  if (scope === "workflow") args.push("--grep=grades are stored|items in several languages|an invoice has the lines");
  runner = spawn(process.execPath, args, { cwd: dir, env, stdio: ["ignore", "pipe", "inherit"] });
  let raw = "";
  runner.stdout.setEncoding("utf8").on("data", chunk => { raw += chunk; });
  const [code] = await once(runner, "close");
  const report = JSON.parse(raw);
  const tests = flatten(report).flatMap(spec => spec.tests.map(test => {
    const result = test.results[0];
    const annotation = result.annotations?.find(a => a.type === "bridge");
    const sample = annotation ? JSON.parse(annotation.description) : undefined;
    if (sample?.initial.native) assert.equal(sample.initial.native.version, metadata.extension.version);
    const op = result.annotations?.find(a => a.type === "operation");
    const operation = op ? JSON.parse(op.description) : undefined;
    const error = result.errors[0];
    const failure = error?.location?.line;
    if (error) console.error(spec.title, failure, result.status,
      /timeout|timed out/iu.test(error.message) ? "timeout" : "failure");
    return { title: spec.title, status: result.status, ms: result.duration, failure, sample, operation };
  }));
  // Keep the original suite intact even if a future grep or file rename
  // accidentally selects only the timing fixture.
  const expected = scope === "suite" ? (moodle ? 8 : metadata.app === "omeka-s" ? 5 : metadata.label ? 7 : 6) :
    scope === "plugins" && metadata.app === "omeka-s" ? 3 : 1;
  const ok = code === 0 && tests.length === expected && tests.every(t => t.status === "passed") &&
    (scope !== "workflow" || !metadata.label || tests.every(t => t.operation)) &&
    (["workflow", "purchase", "quiz", "credit", "plugins", "export"].includes(scope) || tests.some(t => t.sample));
  if (ok && metadata.label) {
    const verify = engine === "chromium" ? measure : verifyBackend;
    for (const { sample } of tests) if (sample) verify(sample, metadata);
  }
  console.log(JSON.stringify({ ...metadata, browser, scope, status: ok ? "PASS" : "FAIL", tests }));
  if (!ok) process.exitCode = 1;
} finally {
  stop();
  if (moodle && metadata.label) rmSync(join(dir, "dist/bridge-blueprint.json"), { force: true });
  rmSync(temporary, { recursive: true, force: true });
}
