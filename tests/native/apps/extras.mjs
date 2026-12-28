// Build isolated plugin/application probes separately from the benchmark.
import assert from "node:assert/strict";
import { execFileSync } from "node:child_process";
import { createHash } from "node:crypto";
import { copyFileSync, mkdirSync, readFileSync, writeFileSync } from "node:fs";
import { join } from "node:path";
import { read, rebuild, stage } from "./stage.mjs";

const [, , source, output, assets, option] = process.argv;
const { dir, path, metadata: meta, change, fixture, spec, save } = stage(source, output);
assert.ok(meta.label && meta.mode === "normal");
assert.ok(option === undefined || (option === "expire-hooks" && meta.app === "moodle" && meta.release.startsWith("4.5.")) ||
  (meta.app === "omeka-s" && ["buffer", "stream"].includes(option)));
const local = name => read(new URL(name, import.meta.url));
const hash = file => createHash("sha256").update(readFileSync(file)).digest("hex");
if (meta.app === "moodle") {
  const checkpoint = "tests/e2e/blueprint-reload.spec.mjs";
  const family = meta.backend === "sqlite" ? "sqlite3_pdo_moodle_database" :
    meta.modules ? "mysqli_native_moodle_database" : "mysqli_sqlite_moodle_database";
  const line = "$context=context_system::instance(); $PAGE->set_context($context);";
  const proof = [
    "if (get_class($DB) !== '" + family + "' || extension_loaded('mysql_sqlite_bridge') !== " + Boolean(meta.extension),
    meta.extension ? "    || !mysql_sqlite_bridge_stats()['connections']" : "",
    meta.backend.startsWith("mysqlnd") ? "    || !extension_loaded('mysqlnd_bridge')" : "",
    ") { throw new RuntimeException('Unexpected checkpoint database'); }",
  ];
  change(checkpoint, line, [line, ...proof].join("\n"));
  change(checkpoint, '["5.0", "/www/moodle"]', '["4.5", "/www/moodle"]');
  if (meta.backend !== "sqlite") {
    const mode = "?moodle=" + "$" + "{version}&blueprint=";
    change(checkpoint, mode, mode.replace("?moodle=", "?db=mysql&moodle="));
  }
  execFileSync(process.execPath, ["--check", path(checkpoint)]);
  meta.plugins = { checkpoint: hash(path(checkpoint)) };
  if (option === "expire-hooks") {
    // The existing restore logic expires only the Moodle 5.x PHP files.
    // Run this variant separately after the unchanged 4.5 application test.
    const anchor = "@unlink($CFG->localcachedir . '/hookcallbacks.php');";
    change("src/blueprint/php/helpers.js", anchor,
      anchor + "\n@unlink($CFG->localcachedir . '/hookcallbacks.json');");
    rebuild(dir);
    meta.worker_sha256 = hash(path("dist/php-worker.bundle.js"));
    meta.plugins.expire_hooks = true;
  }
} else {
  const fs = meta.app === "facturascripts";
  if (!fs && meta.modules) {
    // Both MySQL frontends expose PDO's buffered-query constant. Verify
    // EasyAdmin without the host's numeric substitution for PHP SQLite.
    change("src/runtime/addons.js", "const raw = patchEasyAdminDatabaseBackup(\n      FS.readFile(databaseBackupPath, { encoding: \"utf8\" }),\n    );",
      'const raw = FS.readFile(databaseBackupPath, { encoding: "utf8" });');
    rebuild(dir);
    meta.worker_sha256 = hash(path("dist/php-worker.bundle.js"));
  }
  const files = JSON.parse(local("./inputs.json")).filter(([name]) => fs === name.startsWith("MultiCompany"));
  const target = path("dist/local-inputs");
  mkdirSync(target);
  for (const [name, , digest] of files) {
    assert.match(name, /^[A-Za-z0-9-]+\.[A-Za-z0-9]+$/u);
    const file = join(assets, name);
    assert.equal(hash(file), digest, name);
    copyFileSync(file, join(target, name));
  }
  const tests = fs ? local("./multi.mjs") : local("./omeka-addons.mjs").replace("BRIDGE_INPUTS", JSON.stringify(files))
    .replace("EXPORT_MODE", JSON.stringify(option ?? null));
  writeFileSync(path(spec), read(path(spec)) + "\n" + tests);
  if (fs) {
    // Keep the dashboard report off the benchmark path. Test the current
    // month's real aggregates once after the sale and once after reversal.
    const refund = 'await open(page, "/EditFacturaCliente?code=1&activetab=refunds");';
    change(spec, refund, [
      "const checkReport = async (sales, taxes) => {",
      '  await open(page, "/Dashboard");',
      '  const cards = remote(page);',
      '  await expect(cards.locator(".card-body.border-success .h3")).toContainText(sales);',
      '  await expect(cards.locator(".card-body.border-warning .h3")).toContainText(taxes);',
      "};",
      "await checkReport(/92[.,]28/u, /15[.,]26/u);",
      refund,
    ].join("\n"));
    const last = 'await expect(report.locator("tr.clickableListRow")).toContainText(/F\\d{4}R1/u);';
    change(spec, last, last + "\nawait checkReport(/^\\s*0[.,]00/u, /^\\s*0[.,]00/u);");
  } else {
    const header = "header('Content-Type: application/json');";
    const writer = local("./export.inc").replace("/* LARGE_TABLE */", option ? local("./large-table.inc") : "");
    change(fixture, header, writer + "\n" + local("./mapping.inc") + "\n" + header);
    execFileSync("php", ["-l", path(fixture)]);
  }
  execFileSync(process.execPath, ["--check", path(spec)]);
  meta.plugins = { files: files.map(([name]) => name), inputs_sha256: hash(new URL("./inputs.json", import.meta.url)) };
  if (!fs) meta.plugins.original_backup_constant = Boolean(meta.modules);
  if (!fs && option) meta.plugins.export_mode = option;
  meta.spec_sha256 = hash(path(spec));
  meta.probe_sha256 = hash(path(fixture));
}
save();
