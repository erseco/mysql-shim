// What an arm was built from, as JSON on the standard output: commits, versions and checksums.
//
//   node facts.mjs <host checkout of the arm> [library checkout]
import { execFileSync } from "node:child_process";
import { createHash } from "node:crypto";
import { existsSync, readdirSync, readFileSync, statSync } from "node:fs";
import { join } from "node:path";

const [, , host, bridge = ""] = process.argv;
if (!host) throw new Error("usage: facts.mjs <host checkout> [library checkout]");
const run = (command, args, cwd) => {
  try {
    return execFileSync(command, args, { cwd, encoding: "utf8", stdio: ["ignore", "pipe", "ignore"] }).trim();
  } catch {
    return null;
  }
};
const sha256 = (file) => createHash("sha256").update(readFileSync(file)).digest("hex");
const json = (file) => (existsSync(file) ? JSON.parse(readFileSync(file, "utf8")) : null);
const lock = json(join(host, "package-lock.json"))?.packages ?? {};
const version = (name) => lock[`node_modules/${name}`]?.version ?? null;
const bundles = existsSync(join(host, "assets/facturascripts")) ? readdirSync(join(host, "assets/facturascripts")).filter((file) => file.endsWith(".tar.zst")) : [];
const source = json(join(host, ".cache/build-facturascripts/stage/facturascripts/mysql-shim/SOURCE.json"));

// The checksum of the library, as the host computes it: of the list "<sha256>  ./<path>" of
// its PHP files in the order of the paths.
function libraryChecksum(directory) {
  const files = [];
  const walk = (folder, prefix) => {
    for (const entry of readdirSync(folder, { withFileTypes: true })) {
      if (entry.isDirectory()) walk(join(folder, entry.name), `${prefix}${entry.name}/`);
      else if (entry.name.endsWith(".php")) files.push(`${prefix}${entry.name}`);
    }
  };
  for (const part of ["autoload.php", "mysqli.php", "src", "translator"]) {
    const path = join(directory, part);
    if (!existsSync(path)) return null;
    if (statSync(path).isDirectory()) walk(path, `./${part}/`);
    else files.push(`./${part}`);
  }
  files.sort((a, b) => Buffer.compare(Buffer.from(a), Buffer.from(b)));
  const list = files.map((file) => `${sha256(join(directory, file))}  ${file}`).join("\n");
  return { files: files.length, sha256: createHash("sha256").update(`${list}\n`).digest("hex") };
}

const packaged = join(host, "node_modules/@erseco/mysql-sqlite-bridge");
console.log(JSON.stringify({
  host: { commit: run("git", ["rev-parse", "HEAD"], host), build_version: /"([^"]+)"/u.exec(existsSync(join(host, "src/generated/build-version.js")) ? readFileSync(join(host, "src/generated/build-version.js"), "utf8") : "")?.[1] ?? null },
  library: {
    built_from: bridge ? "local checkout (MYSQL_SQLITE_BRIDGE_DIR)" : "npm package",
    checkout_commit: bridge ? run("git", ["rev-parse", "HEAD"], bridge) : null,
    checkout_checksum: bridge ? libraryChecksum(bridge) : null,
    npm_package_version: version("@erseco/mysql-sqlite-bridge"),
    npm_package_checksum: existsSync(packaged) ? libraryChecksum(packaged) : null,
    in_the_bundle: source,
  },
  core: {
    bundle_version: json(join(host, "playground.config.json"))?.bundleVersion ?? null,
    bundles: bundles.map((file) => ({ file, bytes: statSync(join(host, "assets/facturascripts", file)).size, sha256: sha256(join(host, "assets/facturascripts", file)) })),
  },
  tools: {
    node: process.version, npm: run("npm", ["--version"]), php_cli: run("php", ["-r", "echo PHP_VERSION;"]), composer: run("composer", ["--version"])?.split("\n")[0] ?? null,
    playwright: version("@playwright/test"), php_wasm_web: version("@php-wasm/web"), biome: version("@biomejs/biome"), esbuild: version("esbuild"),
  },
}, null, 1));
