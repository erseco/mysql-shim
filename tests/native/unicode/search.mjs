import assert from "node:assert/strict";
import { execFileSync } from "node:child_process";
import { createHash } from "node:crypto";
import { copyFileSync, existsSync, mkdirSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import { join, resolve } from "node:path";
import { fileURLToPath } from "node:url";
import { paired, round, summary } from "./summary.mjs";

const [profile, trace, database, plain, hybrid, native, oldModule, module, cache] = process.argv.slice(2);
assert(module, "Expected #34 profile directory, trace, database, three installations and the old and new modules");
const work = mkdtempSync(join(tmpdir(), "unicode-search-"));
const snapshot = join(work, "snapshot.sqlite");
const digest = file => createHash("sha256").update(readFileSync(file)).digest("hex");

function prepare() {
  // An optional private cache keeps the initial application replay outside the reserved measurement window.
  if (cache && existsSync(cache)) {
    const saved = JSON.parse(readFileSync(join(cache, "state.json"), "utf8"));
    assert.equal(saved.database, database);
    assert.equal(saved.engine, digest(resolve(plain, "src/Engine.php")));
    assert.equal(saved.sha256, digest(trace));
    copyFileSync(join(cache, "snapshot.sqlite"), snapshot);
    assert.equal(saved.snapshot, digest(snapshot));
    return { sha256: saved.sha256, steps: saved.steps };
  }
  // Retain a temporary snapshot after #34 closes its last request and checkpoints the WAL.
  const source = readFileSync(resolve(profile, "request.php"), "utf8");
  const marker = "$stored = [];";
  assert.equal(source.split(marker).length, 2);
  writeFileSync(join(work, "request.php"), source.replace(marker, marker + `
if ($last) {
    clearstatcache();
    if ($transaction || (is_file("$path-wal") && filesize("$path-wal")) || !copy($path, getenv('SNAPSHOT'))) {
        throw new RuntimeException('Cannot copy the committed database');
    }
}
`));
  writeFileSync(join(work, "replay.mjs"), readFileSync(resolve(profile, "replay.mjs")));
  const control = JSON.parse(execFileSync(process.execPath, [join(work, "replay.mjs"), "cli", "library", plain, database, trace],
    { maxBuffer: 8 * 1024 * 1024, env: { ...process.env, SNAPSHOT: snapshot, VERIFY: "0", OPCACHE: "0" } }));
  const info = { sha256: control.sha256, steps: control.requests.length };
  if (cache) {
    mkdirSync(cache, { mode: 0o700 });
    copyFileSync(snapshot, join(cache, "snapshot.sqlite"));
    writeFileSync(join(cache, "state.json"), JSON.stringify({ ...info, database,
      engine: digest(resolve(plain, "src/Engine.php")), snapshot: digest(snapshot) }));
  }
  return info;
}

try {
  const output = { ...prepare(), modes: {} };
  const cases = { php: [plain], hybrid: [hybrid, oldModule], native: [native, module] };
  const order = Object.entries(cases);
  const worker = fileURLToPath(new URL("search.php", import.meta.url));
  const php = process.env.PHP ?? "php";
  const input = execFileSync(php, [worker, plain, "--select", trace], { maxBuffer: 64 * 1024 * 1024 });
  let expected;
  function run(mode, source, extension, rounds) {
    const flags = ["-d", "opcache.enable_cli=0", "-d", "memory_limit=1G"];
    if (extension) flags.push("-d", "extension=" + extension);
    const result = JSON.parse(execFileSync(php,
      [...flags, worker, source, database, snapshot, mode, rounds], { input }));
    expected ??= result.expected;
    assert(expected === result.expected, "Different ordered results");
    return result;
  }
  const blocks = 6;
  for (let block = 0; block <= blocks; ++block) {
    const diagnostic = block === blocks;
    for (const [mode, [copy, extension]] of order) {
      const source = diagnostic ? join(work, mode) : copy;
      if (diagnostic) execFileSync(php, [resolve(profile, "instrument.php"), copy, source]);
      const result = run(mode, source, extension, diagnostic ? "0" : "5");
      const { samples, counters, callbacks, expected: _, peak_php_bytes, peak_rss_bytes, ...metadata } = result;
      output.fixture ??= metadata;
      assert.deepEqual(metadata, output.fixture);
      const data = output.modes[mode] ??= { counters, samples: [] };
      assert.deepEqual(data.counters, counters);
      if (diagnostic) {
        assert(callbacks && !samples.length);
        data.callbacks = callbacks;
        continue;
      }
      data.peak_php_bytes = Math.max(data.peak_php_bytes ?? 0, peak_php_bytes);
      data.peak_rss_bytes = Math.max(data.peak_rss_bytes ?? 0, peak_rss_bytes);
      data.samples.push(...samples);
    }
    order.reverse();
  }
  // Isolate extra scalar calls caused by different SQLite registration flags on the same SQL.
  const a = output.modes.php.callbacks, b = output.modes.hybrid;
  if (a.php_scalars !== b.callbacks.php_scalars + b.counters.functions) {
    const file = join(work, "php/src/Functions.php");
    const source = readFileSync(file, "utf8");
    const flag = "$deterministic ?";
    assert.equal(source.split(flag).length, 3);
    writeFileSync(file, source.replaceAll(flag,
      "($deterministic && !in_array($name, ['lower','upper','mysql_fold','mysql_soundex'], true)) ?"));
    output.php_without_determinism = run("php", join(work, "php"), null, "0").callbacks;
  }
  output.completed = output.fixture.searches - Object.values(output.fixture.errors).reduce((a, b) => a + b, 0);
  output.modes.native.vs_hybrid = paired(output.modes.hybrid.samples, output.modes.native.samples, blocks);
  for (const [mode, data] of Object.entries(output.modes)) {
    data.timing = summary(data.samples, mode === "php" ? null : output.modes.php.timing);
    data.completed_searches_per_s = round(data.timing.ops_per_s * output.completed);
    delete data.samples;
  }
  console.log(JSON.stringify(output));
} finally {
  rmSync(work, { recursive: true, force: true });
}
