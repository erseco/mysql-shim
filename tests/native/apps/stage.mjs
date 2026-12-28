// Clone an instrumented, trusted control before changing any generated files.
import assert from "node:assert/strict";
import { execFileSync } from "node:child_process";
import { constants, cpSync, existsSync, lstatSync, mkdirSync, mkdtempSync, readFileSync, realpathSync, rmSync, symlinkSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import { join, resolve, sep } from "node:path";

export const read = file => readFileSync(file, "utf8");

// Keep both recovery runners pinned to an exact distribution.
export function verifyRecovery(meta) {
  assert.equal(meta.revision, "796d258ca6d53cabcb17c04f55fb413f57df9679");
  assert.equal(meta.plugins?.export_mode, "stream");
  if (meta.backend === "mysqlnd") {
    assert.equal(meta.plugins.original_backup_constant, true);
    assert.deepEqual(meta.modules.map(m => [m.name, m.sha256]), [
      ["mysqlnd", "a3e1c61996997430ae9aeae5ad13d84b3a86a08b1924316b2625a9a65330ef25"],
      ["pdo_mysql", "1bbc912ec6875d838d122944c73055e3cc9c3a7ba925b3ba0480493546f23d20"],
      ["mysqlnd_bridge", "9654e95d9f8da3537380c3348fa0e0803f4cc55282471a6a75f148a0c1b9d9d5"],
    ], "Unexpected recovery modules");
    // The guest copy includes driver.mjs's request counter.
    if (meta.label === "cursor-fixed") {
      assert.equal(meta.library_revision, "78478f9f29af769af458deb4254a974ed02e0e92");
      assert.equal(meta.installed_sha256, "f1c4fa97a7ddb28db5a0dcd59c0b75e57b4dd81aff9f496e219e6817f26f3aff");
      assert.equal(meta.session_sha256, "7bc38d15a57104a01e0683a9dbf53ea4ce107f755b5dac2bc971dd2fbc623f6b");
      return "4535c9eb1bc77e11e1e12d16aefbdb6d332e3a881f1d76a262df8ae7d8236698";
    }
    assert.ok(["thin-fixed", "m3"].includes(meta.label));
    assert.equal(meta.session_sha256, "aaa00bdf28d4707b97c4d50ed31246a1fbd021db630b3cf801723b3a89ff7082");
  } else {
    assert.equal(meta.backend, "portable");
    assert.ok(["allportable", "portable-guard", "p1"].includes(meta.label));
  }
  if (meta.label === "p1" || meta.label === "m3") {
    assert.ok(["34b76f978ca19aefd9915d3cf1c89f5c64998d33",
      "902aa59a26a3710e4543a1f526c065096b1c4811"].includes(meta.library_revision));
    assert.equal(meta.installed_sha256, "764605c79bb925490e9539ded8b635a378973a7c3e63151ae4a9c9e22bd04b04");
    if (meta.label === "m3") return "fc8baf3e4d947587af7d3943a85ad06c0297dd7ecea7dd3642dee30ef443a57c";
  } else if (meta.label === "allportable") {
    assert.equal(meta.library_revision, "d31307a830a9d8b9f42a13e9b3907097ccd9e634");
    assert.equal(meta.installed_sha256, "2ff538af4905673b20bd7914381fe4a841a0d954f4a5646a9da673b2ff490534");
  } else {
    assert.ok(["4b99873d077ac43246cf7aedcfeed07687918b3b", "e31190ed127adb0f06ed307a12adb90538012b22",
      "7819d2bd75667bd28c3463c11937e1faacfdeffd"].includes(meta.library_revision));
    assert.equal(meta.installed_sha256, "c7ceaac17b6b42e059525a2b3168df47f0e2fcc14105def1aac498326602c659");
    if (meta.label === "thin-fixed") return "fc8baf3e4d947587af7d3943a85ad06c0297dd7ecea7dd3642dee30ef443a57c";
  }
}

// Each host rebuilds dist/ from scratch. Preserve the verified modules and plugin fixtures.
export function rebuild(dir) {
  const tmp = mkdtempSync(join(tmpdir(), "app-modules-"));
  const dist = join(dir, "dist");
  const folders = ["bridge", "experimental", "local-inputs"].filter(name => existsSync(join(dist, name)));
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
