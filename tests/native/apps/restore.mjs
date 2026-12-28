// Opt-in local Omeka recovery. Start from a qualified disposable #46 or #44 export
// fixture, never a checkout or an installed site. No archive leaves the guest.
import assert from "node:assert/strict";
import { spawn } from "node:child_process";
import { createHash } from "node:crypto";
import { once } from "node:events";
import { readFileSync, writeFileSync } from "node:fs";
import { pathToFileURL } from "node:url";
import { read, stage, verifyRecovery } from "./stage.mjs";

const [, , source, output, ...browsers] = process.argv;
assert.ok(browsers.length && browsers.every(b => ["chromium", "chrome", "firefox", "webkit"].includes(b)));
const { dir, path, metadata: meta, fixture, change } = stage(source, output);
assert.ok(meta.app === "omeka-s" && meta.release === "4.3.0" && meta.runtime === "3.1.71" && !meta.instrumented);
const session = verifyRecovery(meta);
const hash = file => createHash("sha256").update(readFileSync(file)).digest("hex");
const modules = session ? meta.modules.map(({name, sha256}) => {
  const file = "dist/experimental/" + name + "/" + name + "-php8.3-jspi.so";
  assert.equal(hash(path(file)), sha256);
  return "/" + file;
}) : [];
const local = file => new URL(file, import.meta.url);
const worker = "dist/php-worker.bundle.js";
assert.equal(hash(path(worker)), meta.worker_sha256);
assert.equal(hash(path(fixture)), meta.probe_sha256);
assert.equal(hash(path("tests/e2e/helpers/probe.mjs")), meta.helper_sha256);
assert.equal(hash(local("inputs.json")), meta.plugins.inputs_sha256);
for (const name of ["Common.zip", "EasyAdmin.zip"]) {
  const [, , digest] = JSON.parse(read(local("inputs.json"))).find(([file]) => file === name);
  assert.equal(hash(path("dist/local-inputs/" + name)), digest);
}

// Serve the package's original ICU file locally with the worker's SRI intact.
// The catalog browser is unrelated to DatabaseBackup. Disable remote proxying.
const icu = "node_modules/@php-wasm/web/shared/icu.dat";
assert.equal(hash(path(icu)), "dc778b9ffe18ed319ad3fb70754f80e51cf7b6dbfff38fc0c0a5f27bb5463dad");
for (const cdn of ["unpkg.com/", "cdn.jsdelivr.net/npm/"]) {
  change(worker, "https://" + cdn + "@php-wasm/web@3.1.71/shared/icu.dat", "/" + icu);
}
change("scripts/dev-server.mjs", "await proxyAddon(req, res, url);", [
  'const file = url.searchParams.get("url")?.split("/").pop();',
  'if (["s_module.json", "s_theme.json"].includes(file)) send(res, 200, "[]");',
  'else if (["omeka_s_modules.csv", "omeka_s_themes.csv", "omeka_s_selections.csv"].includes(file)) send(res, 200, "name,url\\n");',
  'else send(res, 403, "Offline fixture");',
].join("\n"));

const header = "header('Content-Type: application/json');";
const prelude = session ? "const RECOVERY_SESSION = '" + session + "';\n" : "";
change(fixture, header, prelude + read(local("restore.inc")).replace("INSTALLED_SHA", meta.installed_sha256) + "\n" + header);
writeFileSync(path("tests/e2e/restore.spec.mjs"), read(local("restore.spec.mjs")));
writeFileSync(path("restore.config.mjs"), [
  'import base from "./playwright.config.mjs";',
  'const channel = process.env.BRIDGE_BROWSER === "chrome" ? "chrome" : undefined;',
  'export default { ...base, use: { ...base.use, channel, trace: "off" } };',
].join("\n"));

const { createDevServer } = await import(pathToFileURL(path("scripts/dev-server.mjs")));
const server = createDevServer();
const requested = new Set();
const assets = new Set();
server.on("request", req => {
  const file = new URL(req.url, "http://localhost").pathname;
  if (["/" + icu, "/dist/local-inputs/Common.zip", "/dist/local-inputs/EasyAdmin.zip", ...modules].includes(file)) assets.add(file);
  if (/^\/dist\/php_8_3-[A-Z0-9]+\.wasm$/u.test(file)) requested.add(file.slice(1));
});
server.listen(0, "127.0.0.1");
await once(server, "listening");
try {
  for (const browser of browsers) {
    requested.clear();
    assets.clear();
    const env = { ...process.env, BRIDGE_BROWSER: browser, PLAYWRIGHT_EXTERNAL_SERVER: "1",
      PLAYWRIGHT_BASE_URL: "http://127.0.0.1:" + server.address().port };
    const runner = spawn(process.execPath, ["node_modules/@playwright/test/cli.js", "test",
      "tests/e2e/restore.spec.mjs", "--config=restore.config.mjs", "--workers=1",
      "--retries=0", "--reporter=json", "--browser=" + (browser === "chrome" ? "chromium" : browser)],
      { cwd: dir, env, stdio: ["ignore", "pipe", "inherit"] });
    let raw = "";
    runner.stdout.setEncoding("utf8").on("data", chunk => { raw += chunk; });
    const [exit] = await once(runner, "close");
    const result = JSON.parse(raw).suites[0]?.specs?.[0]?.tests[0]?.results[0];
    const fact = result?.annotations?.find(a => a.type === "recovery");
    const wasm = requested.size === 1 ? hash(path([...requested][0])) : null;
    const mode = ["jspi", "asyncify"].find(m => wasm === hash(path("node_modules/@php-wasm/web-8-3/" + m + "/8_3_37/php_8_3.wasm")));
    const proof = fact && JSON.parse(fact.description);
    const ok = exit === 0 && result?.status === "passed" && proof && assets.size === 3 + modules.length
      && (session ? mode === "jspi" && proof.nativePulls >= 2 : mode && !proof.nativePulls);
    console.log(JSON.stringify({ browser, mode, wasm, status: ok ? "PASS" : "FAIL",
      ...(session && { label: meta.label, session: meta.session_sha256, guest: session, plugin: meta.modules.at(-1).sha256 }),
      backend: meta.backend, library: meta.library_revision, installed: meta.installed_sha256, fixtures: meta.plugins.inputs_sha256,
      line: result?.errors?.[0]?.location?.line, ...proof }));
    if (!ok) process.exitCode = 1;
  }
} finally {
  server.close();
}
