// Prepare an entirely separate copy of a trusted, already-built Playground.
// Keep the original application, snapshots, dependency lock and test assertions.
import assert from "node:assert/strict";
import { execFileSync } from "node:child_process";
import { createHash } from "node:crypto";
import { constants, cpSync, mkdirSync, readFileSync, readdirSync, realpathSync, symlinkSync, writeFileSync } from "node:fs";
import { basename, join, resolve, sep } from "node:path";
import { prepareBundle } from "./bundle.mjs";
import { addPhases } from "./phases.mjs";

const [, , app, input, output, binary, enable] = process.argv;
const moodle = app === "moodle";
const omeka = app === "omeka-s";
const native = Boolean(binary);
assert.ok(moodle || omeka || app === "facturascripts");
assert.equal(native, Boolean(enable), "Supply a local manifest directory and enable.php together");
const source = resolve(input);
const dir = resolve(output);
assert.ok(!dir.startsWith(source + sep), "Use a separate new directory");
const read = path => readFileSync(path, "utf8");
const json = path => JSON.parse(read(path));
const hash = data => createHash("sha256").update(data).digest("hex");
const write = (path, value) => writeFileSync(path, JSON.stringify(value, null, 2) + "\n");
const local = path => join(dir, path);
const metadata = {
  app, backend: native ? "accelerated" : "portable",
  revision: execFileSync("git", ["-C", source, "rev-parse", "HEAD"], { encoding: "utf8" }).trim(),
  runtime: json(join(source, "node_modules/@php-wasm/web/package.json")).version,
  playwright: json(join(source, "node_modules/@playwright/test/package.json")).version,
};
mkdirSync(dir);
for (const item of readdirSync(source, { withFileTypes: true })) {
  if (item.name.startsWith(".") || item.name === "dist") continue;
  if (item.isDirectory() && !["assets", "lib", "node_modules", "patches", "php", "scripts", "src", "tests", "vendor"].includes(item.name)) continue;
  if (!item.isDirectory() && !/\.(?:m?js|json|html|png|svg|ico)$/u.test(item.name)) continue;
  assert.ok(!item.isSymbolicLink());
  if (item.name === "node_modules" && process.env.BRIDGE_PACKAGE_STAGE) {
    const shared = realpathSync(process.env.BRIDGE_PACKAGE_STAGE);
    const prior = json(join(shared, "bridge.json"));
    for (const key of ["app", "revision", "runtime", "playwright"]) assert.equal(prior[key], metadata[key]);
    assert.equal(read(join(shared, "package-lock.json")), read(join(source, "package-lock.json")));
    symlinkSync(realpathSync(join(shared, item.name)), local(item.name), "dir");
    continue;
  }
  cpSync(join(source, item.name), local(item.name), { recursive: true, mode: constants.COPYFILE_FICLONE, verbatimSymlinks: true });
}

const manifests = local("assets/manifests");
Object.assign(metadata, await prepareBundle(dir, "latest.json", enable));
if (moodle) metadata.legacy = await prepareBundle(dir, "MOODLE_405_STABLE.json", enable);
const latest = json(join(manifests, "latest.json"));

function edit(file, expression, replacement, expected = 1) {
  const path = local(file);
  const original = read(path);
  assert.equal([...original.matchAll(expression)].length, expected, "Review the current source for " + file);
  writeFileSync(path, original.replace(expression, () => replacement));
}

// FacturaScripts' Pages assembly normally adds a version index to local bundles.
if (app === "facturascripts") {
  const { release } = latest;
  assert.match(release, /^\d{4}(?:\.\d+)?$/u);
  cpSync(join(manifests, "latest.json"), join(manifests, release + ".json"));
  write(join(manifests, "versions.json"), {
    default: release, versions: [{ version: release, channels: [latest.channel] }],
  });
}

const versions = moodle ? 2 : 1;
const loader = "src/runtime/php-loader.js";
const options = native ? 'extensions: [{source: {format: "manifest", manifestUrl: new URL("/dist/bridge/manifest.json", location.href)}}],' : "";
edit(loader, /const runtimeId = await loadWebRuntime\(resolvedPhpVersion, \{/gu,
  'const sampleStart = performance.now();\nconst runtimeId = await loadWebRuntime(resolvedPhpVersion, {' + options, versions);
edit(loader, /const php = new PHP\(runtimeId\);/gu, [
  'const php = new PHP(runtimeId);',
  'const sampleMemory = () => php[__private__dont__use].HEAPU8.byteLength;',
  'console.info("bridge-start", performance.now() - sampleStart, sampleMemory());',
  'php.addEventListener("request.end", () => console.info("bridge-end", sampleMemory()));',
].join("\n"), versions);

const fixture = moodle ? "tests/e2e/mysql-shim-probe.php" : "tests/e2e/fixtures/MysqlShimProbe/probe.php";
const engine = moodle ? "$connection->engine()" : omeka ? "$engine" : "$link->engine()";
if (moodle) {
  edit("tests/e2e/mysql-dialect.spec.mjs", /require\(__DIR__ \. '\/config\.php'\);/gu, [
    "require(__DIR__ . '/config.php');",
    "if ($DB->get_dbfamily() === 'mysql' && (extension_loaded('mysql_sqlite_bridge') !== " + native,
    "    || (" + native + " && !mysql_sqlite_bridge_stats()['connections']))) {",
    "    throw new RuntimeException('Unexpected Moodle database path');",
    "}",
  ].join("\n"));
}
edit(fixture, /header\('Content-Type: application\/json'\);/gu,
  read(new URL("./probe.inc", import.meta.url)).replace("ENGINE_CALL", engine).replace("EXPECTED_NATIVE", String(native)));
const spec = local("tests/e2e/mysql-shim.spec.mjs");
writeFileSync(spec, read(spec) + "\n" + read(new URL("./measurement.mjs", import.meta.url))
  .replace("PLAYGROUND_NAME", JSON.stringify(app)).replace("EXPECTED_NATIVE", String(native)));
if (moodle) {
  edit(fixture, /case 'table':/gu, read(new URL("./quiz.inc", import.meta.url)) + "\n    case 'table':");
  writeFileSync(spec, read(spec) + "\n" + read(new URL("./quiz.mjs", import.meta.url)));
}
if (app === "facturascripts") {
  edit("tests/e2e/mysql-shim.spec.mjs", /async function boot\(page, baseURL\)/gu, "async function boot(page, baseURL, suppliers = [])");
  edit("tests/e2e/mysql-shim.spec.mjs", /seed: \{/gu, "seed: { suppliers,");
  writeFileSync(spec, read(spec) + "\n" + read(new URL("./purchase.mjs", import.meta.url)));
}

addPhases(dir, app);
execFileSync("npm", ["run", "build-worker"], { cwd: dir, stdio: "inherit" });
if (native) {
  const manifest = json(join(binary, "manifest.json"));
  assert.equal(manifest.name, "mysql_sqlite_bridge");
  assert.equal(manifest.artifacts.length, 1);
  const artifact = manifest.artifacts[0];
  assert.equal(artifact.phpVersion, "8.3");
  assert.equal(basename(artifact.sourcePath), artifact.sourcePath);
  const extension = readFileSync(join(binary, artifact.sourcePath));
  metadata.extension = { name: manifest.name, version: manifest.version, bytes: extension.length, sha256: hash(extension) };
  mkdirSync(local("dist/bridge"));
  writeFileSync(local("dist/bridge/manifest.json"), readFileSync(join(binary, "manifest.json")));
  writeFileSync(local("dist/bridge/" + artifact.sourcePath), extension);
}
write(local("bridge.json"), metadata);
console.log(metadata);
