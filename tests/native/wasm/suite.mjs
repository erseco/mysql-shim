import assert from "node:assert/strict";
import { execFileSync } from "node:child_process";
import { readFileSync } from "node:fs";
import { resolve } from "node:path";
import { createNodeFsMountHandler, loadNodeRuntime } from "@php-wasm/node";
import { PHP } from "@php-wasm/universal";

const [version = "8.3", suite = "accelerated", ...traces] = process.argv.slice(2);
assert.match(version, /^8\.[1-5]$/);
assert(["portable", "accelerated", "scanner", "callbacks", "errors"].includes(suite));
assert(!traces.length || suite === "scanner");
const native = suite !== "portable";
const activity = suite === "errors" ? "connections" : "scans";
const build = resolve("../../../build/native-wasm");
const manifestUrl = resolve(build, "O2/manifest.json");
const php = new PHP(await loadNodeRuntime(version, {
  extensions: native ? [{ source: { format: "manifest", manifestUrl } }] : [],
  emscriptenOptions: { processId: 1 },
}));
try {
  const root = resolve("../../..");
  // Keep the compiler, npm packages and any other untracked files outside the guest.
  const paths = execFileSync("git", ["ls-files", "-z", "autoload.php", "bin", "phpunit.xml.dist", "translator", "tests"], { cwd: root });
  for (const name of paths.toString().split("\0").filter(Boolean)) {
    const file = "/repo/" + name;
    php.mkdirTree(file.slice(0, file.lastIndexOf("/")));
    php.writeFile(file, readFileSync(resolve(root, name)));
  }
  const copy = resolve(build, ["accelerated", "callbacks"].includes(suite) ? "accelerated" : "portable");
  for (const [name, dir] of Object.entries({ src: copy + "/src", vendor: root + "/vendor" })) {
    php.mkdir("/repo/" + name);
    await php.mount("/repo/" + name, createNodeFsMountHandler(dir));
  }
  if (suite === "callbacks") {
    php.mkdir("/copy");
    await php.mount("/copy", createNodeFsMountHandler(copy));
  }
  php.chdir("/repo");
  php.writeFile("/repo/verify.php", `<?php
    if (extension_loaded('mysql_sqlite_bridge') !== ${native}) throw new RuntimeException('Unexpected extension');
    if (${native}) register_shutdown_function(static function () {
        $stats = mysql_sqlite_bridge_stats();
        echo json_encode($stats), "\\n";
        if (!$stats['${activity}']) throw new RuntimeException('Inactive accelerator');
    });
  `);
  const inputs = traces.map((trace, i) => {
    const path = "/tmp/corpus-" + i + ".jsonl";
    php.writeFile(path, readFileSync(trace));
    return path;
  });
  const cmd = {
    scanner: ["tests/native/accelerator/differential.php", ...inputs],
    errors: ["tests/native/accelerator/errors.php"],
    callbacks: ["tests/native/accelerator/verify.php", "/copy"],
  }[suite] ?? ["vendor/bin/phpunit", "--do-not-cache-result", "--no-progress"];
  const response = await php.cli(["php", "-d", "memory_limit=512M", "-d", "auto_prepend_file=/repo/verify.php", ...cmd]);
  const [out, err, code] = await Promise.all([response.stdoutText, response.stderrText, response.exitCode]);
  process.stdout.write(out);
  process.stderr.write(err);
  assert.equal(code, 0);
  if (native) assert.match(out, new RegExp(`"${activity}":[1-9]`));
} finally {
  php.exit();
}
