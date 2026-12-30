#!/usr/bin/env node
// What an arm is made of and what the host's own suites said of it, as one JSON object on
// standard output, with no path of this computer in it.
//
//   node baseline.mjs --playground <checkout> --bridge <bridge-dir> --arm b0 \
//        [--nosnap <checkout built with MYSQL_SNAPSHOT=0>] \
//        [--suites <suites.json>[,<suites.json>...]] [--identity <identity.json>[,...]] > baseline.json
//
// The checksum of the bridge is the host's own (scripts/copy-mysql-sqlite-bridge.sh): the
// SHA-256 of the list "<sha256>  ./<path>" of the PHP files that the host copies, in the
// order of their paths. It is computed here over the bridge directory, over the package
// that npm installed (the shipped control), and over the copy inside each Moodle source.

import { execFileSync } from "node:child_process";
import { createHash } from "node:crypto";
import { existsSync, readdirSync, readFileSync } from "node:fs";
import { join, relative } from "node:path";
import { parseArgs } from "./lib.mjs";

const options = parseArgs(process.argv.slice(2), { arm: "arm" });
const playground = options.playground;
const run = (command, args, cwd) => {
  try {
    return execFileSync(command, args, { cwd, encoding: "utf8", stdio: ["ignore", "pipe", "ignore"] }).trim();
  } catch {
    return null;
  }
};
const json = (file) => (existsSync(file) ? JSON.parse(readFileSync(file, "utf8")) : null);
const sha256 = (data) => createHash("sha256").update(data).digest("hex");

function phpFiles(dir, base = dir) {
  return readdirSync(dir, { withFileTypes: true }).flatMap((entry) => {
    const path = join(dir, entry.name);
    if (entry.isDirectory()) return phpFiles(path, base);
    return entry.name.endsWith(".php") ? [`./${relative(base, path)}`] : [];
  });
}
// Of the parts that the host copies, wherever they are.
function checksum(dir) {
  if (!existsSync(join(dir, "translator/load.php"))) return null;
  const files = ["autoload.php", "mysqli.php"].filter((f) => existsSync(join(dir, f))).map((f) => `./${f}`);
  for (const part of ["src", "translator"]) files.push(...phpFiles(join(dir, part), dir));
  // Byte order, as "LC_ALL=C sort".
  files.sort((a, b) => Buffer.compare(Buffer.from(a), Buffer.from(b)));
  const list = files.map((f) => `${sha256(readFileSync(join(dir, f)))}  ${f}\n`).join("");
  return { sha256: sha256(list), phpFiles: files.length };
}

const pkg = (name) => json(join(playground, "node_modules", name, "package.json"))?.version ?? null;
const browsers = (json(join(playground, "node_modules/playwright-core/browsers.json"))?.browsers || [])
  .filter((b) => ["chromium", "chromium-headless-shell", "firefox", "webkit"].includes(b.name))
  .map((b) => ({ name: b.name, revision: b.revision, version: b.browserVersion }));

// What each bundle of a checkout is: Moodle, the bundle, its snapshots, the bridge in it.
function bundles(playground) {
 const branches = {};
 for (const file of readdirSync(join(playground, "assets/manifests")).filter((f) => /^MOODLE_.*\.json$/.test(f))) {
  const manifest = json(join(playground, "assets/manifests", file));
  const branch = manifest.channel;
  const source = join(playground, ".cache/moodle", branch);
  const shim = [join(source, "public/lib/dml/mysql_shim"), join(source, "lib/dml/mysql_shim")].find(existsSync);
  const bundle = join(playground, "assets/manifests", manifest.bundle.path);
  branches[branch] = {
    release: manifest.release,
    moodleCommit: /tree\/([0-9a-f]{40})/.exec(manifest.source?.url || "")?.[1] ?? manifest.source?.url,
    runtimeVersion: manifest.runtimeVersion,
    generatedAt: manifest.generatedAt,
    bundle: { fileName: manifest.bundle.fileName, size: manifest.bundle.size, sha256: manifest.bundle.sha256, fileCount: manifest.bundle.fileCount, sha256OfTheFileNow: existsSync(bundle) ? sha256(readFileSync(bundle)) : null },
    snapshot: { fileName: manifest.snapshot?.fileName, size: manifest.snapshot?.size, sha256: manifest.snapshot?.sha256 },
    mysqlSnapshot: manifest.snapshot?.mysql ? { fileName: manifest.snapshot.mysql.fileName, size: manifest.snapshot.mysql.size, sha256: manifest.snapshot.mysql.sha256 } : "absent: the site installs in the browser",
    localcache: manifest.snapshot?.localcache ? { size: manifest.snapshot.localcache.size, sha256: manifest.snapshot.localcache.sha256 } : null,
    bridgeInTheSource: shim ? { sourceJson: json(join(shim, "SOURCE.json")), checksumOfTheFiles: checksum(shim) } : null,
    assetsOnDisk: run("du", ["-sh", join(playground, "assets/moodle", branch)])?.split(/\s+/)[0] ?? null,
  };
 }
 return branches;
}

const out = {
  arm: options.arm,
  writtenAt: new Date().toISOString(),
  host: { repository: run("git", ["remote", "get-url", "origin"], playground), commit: run("git", ["rev-parse", "HEAD"], playground), defaultBranch: json(join(playground, "playground.config.json"))?.defaults?.moodleBranch ?? null, phpWasm: json(join(playground, "playground.config.json"))?.defaults?.phpVersion ?? null },
  tools: {
    node: process.version,
    npm: run("npm", ["--version"]),
    php: run("php", ["-r", "echo PHP_VERSION;"]),
    composer: run("composer", ["--version"])?.split("\n").find((line) => /^Composer/.test(line)) ?? null,
    os: run("uname", ["-srm"]),
    "@playwright/test": pkg("@playwright/test"),
    "@php-wasm/web": pkg("@php-wasm/web"),
    "@php-wasm/universal": pkg("@php-wasm/universal"),
    esbuild: pkg("esbuild"),
    "http-server": pkg("http-server"),
    browsers,
  },
  bridge: {
    builtFrom: options.bridge ? { commit: run("git", ["rev-parse", "HEAD"], options.bridge), ...checksum(options.bridge) } : null,
    // The control "P": what npm installed from the lockfile, never used when MYSQL_SQLITE_BRIDGE_DIR is set.
    shippedPackage: { version: pkg("@erseco/mysql-sqlite-bridge"), ...checksum(join(playground, "node_modules/@erseco/mysql-sqlite-bridge")) },
  },
  branches: bundles(playground),
  // The second checkout, built with MYSQL_SNAPSHOT=0: only the branches built that way count.
  builtWithoutTheMysqlSnapshot: options.nosnap
    ? Object.fromEntries(Object.entries(bundles(options.nosnap)).filter(([, b]) => typeof b.mysqlSnapshot === "string"))
    : null,
  suites: (options.suites ? String(options.suites).split(",") : []).map((file) => ({ file: file.split("/").slice(-2).join("/"), ...json(file) })),
  runtimeIdentity: (options.identity ? String(options.identity).split(",") : []).flatMap((file) => json(file) ?? []),
  disk: { checkout: run("du", ["-sh", playground])?.split(/\s+/)[0] ?? null, moodleSources: run("du", ["-sh", join(playground, ".cache")])?.split(/\s+/)[0] ?? null },
};
out.bridge.sameAsShipped = out.bridge.builtFrom ? out.bridge.builtFrom.sha256 === out.bridge.shippedPackage.sha256 : null;
process.stdout.write(`${JSON.stringify(out, null, 1)}\n`);
