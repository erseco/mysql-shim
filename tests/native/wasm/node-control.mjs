// Run once as an entry point to verify the MySQL-free Node host. Reuse as
// a --import preloader in fresh processes without priming the WASM compiler.
import assert from "node:assert/strict";
import { createHash } from "node:crypto";
import { readFileSync, writeFileSync } from "node:fs";
import { resolve } from "node:path";
import { redirectNodeHost } from "./host.mjs";

const dir = process.env.WASM_NODE_CONTROL
  ? resolve(process.env.WASM_NODE_CONTROL)
  : resolve(import.meta.dirname, "../../../build/native-wasm/control-node-jspi");
const record = resolve(dir, "verified-control.json");
const digests = Object.fromEntries(["php_8_3.js", "8_3_37/php_8_3.wasm"].map(name => [
  name, createHash("sha256").update(readFileSync(resolve(dir, name))).digest("hex"),
]));
if (!import.meta.main) assert.deepEqual(digests, JSON.parse(readFileSync(record)), "Verify this control before using it");

const host = redirectNodeHost(dir);
if (import.meta.main) {
  const { loadNodeRuntime } = await import("@php-wasm/node");
  const { PHP } = await import("@php-wasm/universal");
  const php = new PHP(await loadNodeRuntime("8.3", { extensions: [], emscriptenOptions: { processId: 1 } }));
  try {
    host.verify();
    const result = await php.run({ code: `<?php
      if (PHP_VERSION === '8.3.37' && extension_loaded('pdo_sqlite')
          && !extension_loaded('mysqlnd') && !extension_loaded('mysqli') && !extension_loaded('pdo_mysql')
          && !class_exists('mysqli', false) && !function_exists('mysqli_connect')
          && !in_array('mysql', PDO::getAvailableDrivers(), true)) echo 'isolated';` });
    assert(!result.errors && result.text === "isolated", "Expected an isolated PHP 8.3.37 SQLite runtime without MySQL");
  } finally {
    php.exit();
    host.close();
  }
  writeFileSync(record, JSON.stringify(digests) + "\n");
  console.log(JSON.stringify({ status: "PASS", digests }));
} else {
  process.once("exit", code => {
    if (!code) host.verify();
  });
}
