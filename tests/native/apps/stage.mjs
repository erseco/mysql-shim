// Clone an instrumented, trusted control before changing any generated files.
import assert from "node:assert/strict";
import { execFileSync } from "node:child_process";
import { constants, cpSync, existsSync, lstatSync, mkdirSync, mkdtempSync, readFileSync, realpathSync, rmSync, symlinkSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import { join, resolve, sep } from "node:path";

export const read = file => readFileSync(file, "utf8");

// Each host rebuilds dist/ from scratch. Save only our verified module folders.
export function rebuild(dir) {
  const tmp = mkdtempSync(join(tmpdir(), "app-modules-"));
  const dist = join(dir, "dist");
  const folders = ["bridge", "experimental"].filter(name => existsSync(join(dist, name)));
  try {
    for (const name of folders) cpSync(join(dist, name), join(tmp, name), { recursive: true });
    execFileSync("npm", ["run", "build-worker"], { cwd: dir, stdio: "inherit" });
    for (const name of folders) cpSync(join(tmp, name), join(dist, name), { recursive: true });
  } finally {
    rmSync(tmp, { recursive: true, force: true });
  }
}

export function replace(text, needle, value, count = 1) {
  assert.equal(text.split(needle).length, count + 1, "Review " + needle);
  return text.replaceAll(needle, () => value);
}

export function stage(source, output, { rebuildWorker = false, omitModules = false } = {}) {
  assert.ok(!existsSync(join(source, ".git")), "Use a staged app, never a working tree");
  assert.ok(!lstatSync(source).isSymbolicLink());
  const dir = resolve(output);
  const path = name => join(dir, name);
  const metadata = JSON.parse(read(join(source, "bridge.json")));
  const { app } = metadata;
  assert.ok(["moodle", "omeka-s", "facturascripts"].includes(app));
  assert.ok(!dir.startsWith(resolve(source) + sep), "Use a separate fresh directory");
  mkdirSync(dir);
  // An opt-in local matrix can share the control's read-only, locked package
  // tree. No checkout or other output directory is modified by this option.
  const shared = process.env.BRIDGE_LINK_PACKAGES === "1";
  const packages = resolve(source, "node_modules");
  const dist = resolve(source, "dist");
  cpSync(source, dir, {
    recursive: true, mode: constants.COPYFILE_FICLONE, verbatimSymlinks: true,
    filter: name => {
      const key = resolve(name);
      if (shared && key === packages) return false;
      if (!rebuildWorker || !key.startsWith(dist + sep)) return true;
      return !omitModules && ["bridge", "experimental"].includes(key.slice(dist.length + 1).split(sep)[0]);
    },
  });
  if (shared) symlinkSync(realpathSync(join(source, "node_modules")), path("node_modules"), "dir");
  function change(name, ...args) {
    writeFileSync(path(name), replace(read(path(name)), ...args));
  }
  const fixture = app === "moodle" ? "tests/e2e/mysql-shim-probe.php" : "tests/e2e/fixtures/MysqlShimProbe/probe.php";
  const spec = "tests/e2e/mysql-shim.spec.mjs";
  const save = () => writeFileSync(path("bridge.json"), JSON.stringify(metadata, null, 2) + "\n");
  return { dir, path, metadata, change, fixture, spec, save };
}
