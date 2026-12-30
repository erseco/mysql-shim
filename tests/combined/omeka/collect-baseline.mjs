// Collect what identifies one built arm and what its suites gave into one
// machine-readable file. Each call sets one arm in the file and keeps the others.
//
//   node collect-baseline.mjs --name b0 --arm <arm> --evidence <directory> --out baseline.json [--bridge <checkout>]
//
// The evidence directory is the one that run-suites.sh and runtime-proof.mjs
// wrote to (suites.json, runtime-proof.json, unit.log, lint.log).
import { execFileSync } from "node:child_process";
import { createHash } from "node:crypto";
import { existsSync, readFileSync, readdirSync, statSync } from "node:fs";
import { join, relative, resolve } from "node:path";
import { writeJson } from "./harness.mjs";

const args = Object.fromEntries(process.argv.slice(2).reduce((p, a, i, all) => (a.startsWith("--") ? [...p, [a.slice(2), all[i + 1]]] : p), []));
const arm = resolve(args.arm);
const sha256 = (bytes) => createHash("sha256").update(bytes).digest("hex");
const json = (path) => (existsSync(path) ? JSON.parse(readFileSync(path, "utf8")) : null);
const text = (path) => (existsSync(path) ? readFileSync(path, "utf8") : "");
const run = (command, argv, cwd = arm) => execFileSync(command, argv, { cwd, encoding: "utf8" }).trim();
const version = (name) => json(join(arm, "node_modules", name, "package.json"))?.version ?? null;

// The host's own checksum (scripts/copy-mysql-sqlite-bridge.sh): sha256 of the
// list "<sha256>  ./<path>" of the PHP files, in byte order of the paths.
function hostChecksum(directory) {
  const files = [];
  const walk = (current) => {
    for (const name of readdirSync(current)) {
      const path = join(current, name);
      if (statSync(path).isDirectory()) walk(path);
      else if (name.endsWith(".php")) files.push(`./${relative(directory, path)}`);
    }
  };
  for (const part of ["autoload.php", "mysqli.php", "src", "translator"]) {
    const path = join(directory, part);
    if (statSync(path).isDirectory()) walk(path);
    else files.push(`./${part}`);
  }
  files.sort((a, b) => Buffer.compare(Buffer.from(a), Buffer.from(b)));
  const list = files.map((file) => `${sha256(readFileSync(join(directory, file)))}  ${file}\n`).join("");
  return { sha256: sha256(list), php_files: files.length };
}

const manifest = json(join(arm, "assets/manifests/latest.json"));
const release = manifest?.release;
const archive = join(arm, `.cache/omeka-release/${release}/omeka-s-${release}.zip`);
const stage = join(arm, `.cache/build-omeka/${release}/stage/omeka/mysql-shim`);
const npmPackage = join(arm, "node_modules/@erseco/mysql-sqlite-bridge");
const browsers = json(join(arm, "node_modules/playwright-core/browsers.json"))?.browsers ?? [];

const suites = json(join(args.evidence, "suites.json"));
const tests = [];
const walk = (suite, file) => {
  for (const spec of suite.specs ?? []) {
    for (const test of spec.tests) {
      tests.push({
        browser: test.projectName,
        file: suite.file ?? file,
        title: spec.title,
        attempts: test.results.map((result) => ({ status: result.status, ms: result.duration, error: result.error?.message?.split("\n")[0] ?? null })),
        outcome: test.status,
      });
    }
  }
  for (const child of suite.suites ?? []) walk(child, suite.file ?? file);
};
for (const suite of suites?.suites ?? []) walk(suite, null);
const perBrowser = {};
for (const test of tests) {
  const row = (perBrowser[test.browser] ??= { passed: 0, failed: 0, flaky: 0, skipped: 0 });
  const last = test.attempts.at(-1)?.status;
  if (test.outcome === "flaky") row.flaky += 1;
  else if (last === "passed") row.passed += 1;
  else if (last === "skipped") row.skipped += 1;
  else row.failed += 1;
}
const unit = text(join(args.evidence, "unit.log"));
const count = (label) => Number(unit.match(new RegExp(`^ℹ ${label} (\\d+)`, "mu"))?.[1] ?? NaN);

const record = {
  collected_utc: new Date().toISOString(),
  host: { repository: "ateeducacion/omeka-s-playground", commit: run("git", ["rev-parse", "HEAD"]), lockfile_sha256: sha256(readFileSync(join(arm, "package-lock.json"))) },
  bridge: {
    built_from: args.bridge ? "local checkout (MYSQL_SQLITE_BRIDGE_DIR)" : "npm package of the lockfile",
    checkout_commit: args.bridge ? run("git", ["rev-parse", "HEAD"], resolve(args.bridge)) : null,
    checkout_checksum: args.bridge ? hostChecksum(resolve(args.bridge)) : null,
    npm_package_version: version("@erseco/mysql-sqlite-bridge"),
    npm_package_checksum: hostChecksum(npmPackage),
    bundled_source_json: json(join(stage, "SOURCE.json")),
    bundled_checksum: existsSync(stage) ? hostChecksum(stage) : null,
  },
  tools: {
    node: process.version,
    npm: run("npm", ["--version"]),
    playwright: version("@playwright/test"),
    browsers: Object.fromEntries(
      browsers.filter((b) => ["chromium", "firefox", "webkit"].includes(b.name)).map((b) => [b.name, { revision: b.revision, version: b.browserVersion }]),
    ),
    php_wasm: Object.fromEntries(["web", "universal", "fs-journal", "stream-compression"].map((name) => [`@php-wasm/${name}`, version(`@php-wasm/${name}`)])),
  },
  omeka: {
    version: release,
    source: manifest?.source?.repository ?? null,
    archive_sha256: existsSync(archive) ? sha256(readFileSync(archive)) : null,
    archive_bytes: existsSync(archive) ? statSync(archive).size : null,
    bundle: manifest?.bundle ?? null,
  },
  unit_tests: unit ? { tests: count("tests"), pass: count("pass"), fail: count("fail"), skipped: count("skipped") } : null,
  lint: existsSync(join(args.evidence, "lint.log")) ? { clean: /No fixes applied/u.test(text(join(args.evidence, "lint.log"))) } : null,
  e2e: suites
    ? { command: "playwright test --workers=1 --retries=0", stats: suites.stats, per_browser: perBrowser, tests }
    : null,
  runtime_proof: json(join(args.evidence, "runtime-proof.json")),
};
const all = json(args.out) ?? { arms: {} };
all.arms[args.name] = record;
writeJson(args.out, all);
console.log(`${args.name}: bundled ${record.bridge.bundled_checksum?.sha256} e2e ${JSON.stringify(perBrowser)}`);
