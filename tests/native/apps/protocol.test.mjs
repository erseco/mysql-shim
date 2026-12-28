import assert from "node:assert/strict";
import { execFileSync } from "node:child_process";
import { createHash } from "node:crypto";
import { mkdirSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import { join } from "node:path";
import { test } from "node:test";
import { fileURLToPath } from "node:url";
import { check, measure, order, verifyBackend } from "./blocks.mjs";
import { verifyRecovery } from "./stage.mjs";
import { median, paired } from "./stats.mjs";

test("each full design balances positions, adjacency and reverse pairs", () => {
  for (const n of [2, 3, 4, 8, 10, 11]) {
    const arms = Array.from({ length: n }, (_, label) => ({ label }));
    const rows = Array.from({ length: n % 2 ? 2 * n : n }, (_, round) => order(arms, round));
    const repeats = rows.length / n;
    for (let i = 0; i < rows.length; i += 2) assert.deepEqual(rows[i], [...rows[i + 1]].reverse());
    for (const { label: a } of arms) {
      for (const { label: b } of arms) {
        assert.equal(rows.filter(row => row[a] === b).length, repeats);
        assert.equal(rows.filter(row => row[row.indexOf(a) + 1] === b).length, a === b ? 0 : repeats);
      }
    }
  }
});

test("ten blocks on nine deployments reverse every comparison and cover all neighbours", () => {
  const arms = Array.from({ length: 9 }, (_, label) => ({ label }));
  const rows = Array.from({ length: 10 }, (_, round) => order(arms, round));
  for (const { label: a } of arms) {
    for (const { label: b } of arms) {
      if (a === b) continue;
      assert.equal(rows.filter(row => row.indexOf(a) < row.indexOf(b)).length, 5);
      const neighbours = rows.filter(row => row[row.indexOf(a) + 1] === b);
      assert.ok(neighbours.length === 1 || neighbours.length === 2);
    }
  }
});

test("require the selected driver before and after reload, even without transfer sizes", () => {
  const modules = { mysqlnd: "mysqlnd 8.3.37", mysqli: "8.3.37", mysqlnd_bridge: "0.1.0-dev" };
  const source = { app: "moodle", backend: "mysqlnd",
    modules: Object.entries(modules).map(([name, v]) => ({ name, version: v.replace("mysqlnd ", ""), bytes: 42 })) };
  const initial = { database: { modules, native_weights: false }, statements: { direct: 1 },
    driver: { name: "mysqlnd_bridge", version: modules.mysqlnd_bridge } };
  const sample = { initial, reopened: initial, page_errors: 0, console_errors: 0, sandbox_blocks: 0,
    linear_bytes: [65536], requests_ms: [1, 1, 1, 1], fetches: [{ type: "module", bytes: 0 }],
    warm: Array.from({ length: 4 }, () => ({ driver_calls: 1, connections: 0, scans: 0, classifications: 0 })) };
  verifyBackend(sample, source);
  assert.throws(() => measure(sample, source), /Missing or inconsistent PHP WASM/);
  sample.fetches.push({ type: "wasm", bytes: 0 });
  assert.throws(() => measure(sample, source), /Missing or inconsistent PHP WASM/);
  sample.fetches[1].bytes = 100;
  assert.throws(() => measure(sample, source), /Missing module/);
  assert.throws(() => verifyBackend(sample, { ...source, backend: "portable" }));
  assert.throws(() => verifyBackend(sample, { ...source, backend: "mysqlnd-both" }));
  assert.throws(() => verifyBackend(sample, { ...source, modules: [] }));
  const wrong = { ...initial, driver: { ...initial.driver, version: "0.0.0" } };
  assert.throws(() => verifyBackend({ ...sample, initial: wrong, reopened: wrong }, source));
  assert.throws(() => verifyBackend(sample, { ...source, app: "omeka-s" }));
  assert.throws(() => verifyBackend({ ...sample, reopened: { ...initial, driver: null } }, source));
  assert.throws(() => verifyBackend({ ...sample, reopened: { ...initial, statements: { direct: 0 } } }, source));
  sample.warm[2].driver_calls = 0;
  assert.throws(() => verifyBackend(sample, source));
});

test("recovery requires the installed build that belongs to the selected revision", () => {
  const stage = { backend: "portable", label: "allportable", plugins: { export_mode: "stream" },
    revision: "796d258ca6d53cabcb17c04f55fb413f57df9679",
    library_revision: "d31307a830a9d8b9f42a13e9b3907097ccd9e634",
    installed_sha256: "2ff538af4905673b20bd7914381fe4a841a0d954f4a5646a9da673b2ff490534" };
  verifyRecovery(stage);
  const integrated = { ...stage, label: "p1", library_revision: "34b76f978ca19aefd9915d3cf1c89f5c64998d33",
    installed_sha256: "764605c79bb925490e9539ded8b635a378973a7c3e63151ae4a9c9e22bd04b04" };
  verifyRecovery(integrated);
  verifyRecovery({ ...integrated, library_revision: "902aa59a26a3710e4543a1f526c065096b1c4811" });
  assert.throws(() => verifyRecovery({ ...integrated, library_revision: "0".repeat(40) }));
  assert.throws(() => verifyRecovery({ ...integrated, label: "m3" }));
  assert.throws(() => verifyRecovery({ ...integrated, installed_sha256: stage.installed_sha256 }));
  for (const change of [{ label: "portable-guard" }, { backend: "mysqlnd" },
    { library_revision: "0".repeat(40) }, { installed_sha256: "0".repeat(64) }]) {
    assert.throws(() => verifyRecovery({ ...stage, ...change }));
  }
  const native = { ...stage, label: "thin-fixed", backend: "mysqlnd",
    plugins: { export_mode: "stream", original_backup_constant: true }, modules: [] };
  assert.throws(() => verifyRecovery(native), /Unexpected recovery modules/u);
  assert.throws(() => verifyRecovery({ ...native, backend: "portable" }));
});

test("reject mixed releases, active instrumentation, driver-specific PHP or package changes", () => {
  const php = "b".repeat(64), changed = "d".repeat(64);
  const control = {
    app: "moodle", release: "4.5", revision: "a".repeat(40), label: "php",
    mode: "normal", backend: "portable", instrumented: false,
    runtime: "3.1.71", playwright: "1.66.1", library_revision: "c".repeat(40),
    override_sha256: php, installed_sha256: php, bundle_sha256: "f".repeat(64),
  };
  const client = { ...control, label: "stock", backend: "mysqlnd",
    modules: ["mysqlnd", "mysqli", "mysqlnd_bridge"].map(name => ({ name })) };
  check([control, client]);
  assert.throws(() => check([control, { ...client, modules: undefined }]));
  assert.throws(() => check([control, { ...client, backend: "mysqlnd+accelerated" }]));
  assert.throws(() => check([control, { ...client, backend: "unknown", modules: undefined }]));
  const overlay = { ...client, expressions_revision: "e".repeat(40), override_sha256: changed,
    installed_sha256: changed, bundle_sha256: changed };
  check([control, overlay]);
  assert.throws(() => check([control, { ...overlay, expressions_revision: "invalid" }]));
  for (const update of [
    { mode: "install" }, { release: "5.3" }, { instrumented: true },
    { override_sha256: changed, installed_sha256: changed },
    { installed_sha256: changed }, { bundle_sha256: changed }, { label: control.label },
  ]) assert.throws(() => check([control, { ...client, ...update }]));
});

test("count static clients once and verify both the glue and the requested WASM", t => {
  const dir = mkdtempSync(join(tmpdir(), "bridge-sizes-"));
  t.after(() => rmSync(dir, { recursive: true, force: true }));
  mkdirSync(join(dir, "dist/asyncify"), { recursive: true });
  const put = (file, value) => {
    writeFileSync(join(dir, file), value);
    return createHash("sha256").update(value).digest("hex");
  };
  const meta = { label: "static-asyncify", bundle_bytes: 100, modules: [{ name: "mysqli" }],
    worker_sha256: put("dist/php-worker.bundle.js", "worker"),
    static: { glue: { sha256: put("dist/asyncify/php_8_3.js", "glue") },
      wasm: { sha256: put("dist/asyncify/php.wasm", "wasm") } } };
  put("bridge.json", JSON.stringify(meta));
  put("sample", JSON.stringify({ sources: [meta] }) + "\n" +
    JSON.stringify({ label: meta.label, status: "PASS", activity: { payloads: [4, 4] } }));
  const read = () => JSON.parse(execFileSync(process.execPath, [
    fileURLToPath(new URL("./sizes.mjs", import.meta.url)), dir, join(dir, "sample"),
  ], { encoding: "utf8", stdio: "pipe" }));
  assert.equal(read().totals.bytes, 114);
  put("dist/asyncify/php.wasm", "else");
  assert.throws(read, /unexpected static WASM/);
  put("dist/asyncify/php_8_3.js", "else");
  assert.throws(read, /Unexpected Asyncify glue/);
  const portable = { label: "main", bundle_bytes: 100, worker_sha256: meta.worker_sha256 };
  put("bridge.json", JSON.stringify(portable));
  put("sample", JSON.stringify({ sources: [portable] }) + "\n" +
    JSON.stringify({ label: portable.label, status: "PASS", activity: { payloads: [] } }));
  assert.throws(read, /Expected one PHP WASM binary/);
});

test("the 32-round archive pins all four variants and rejects repeated starts", () => {
  const file = new URL("./results/integrated/timing.jsonl", import.meta.url);
  const starts = new Set();
  for (const line of readFileSync(file, "utf8").trimEnd().split("\n")) {
    const row = JSON.parse(line);
    if (row.sources) {
      assert.equal(row.rounds, 32);
      assert.deepEqual(row.sources.map(s => s.label).sort(), ["m1", "m2", "p1", "p2"]);
      for (const s of row.sources) {
        assert.equal(s.mode, "normal");
        assert.equal(s.backend, s.label.startsWith("p") ? "portable" : "mysqlnd");
        assert.equal(s.library_revision, "902aa59a26a3710e4543a1f526c065096b1c4811");
        const candidate = s.label.endsWith("2");
        assert.equal(s.expressions_revision, candidate ? "ff83398f51899b89e8f61921eb22b3af2a19a86d" : undefined);
        assert.equal(s.installed_sha256, candidate
          ? "2176109c46f4d294e1de0610368cffe11461e540c55d10d4d57f443c0d32039d"
          : "764605c79bb925490e9539ded8b635a378973a7c3e63151ae4a9c9e22bd04b04");
      }
    } else {
      assert.ok(row.start && !starts.has(row.start));
      starts.add(row.start);
    }
  }
  assert.equal(starts.size, 3 * 4 * 32);
});

test("use request medians per block and leave zero baselines unscaled", () => {
  const pair = paired([[1, 2, 9], [3, 4, 100]].map(median), [[7, 1, 1], [1, 3, 5]].map(median));
  assert.equal(pair.paired_reduction_pct.n, 2);
  assert.equal(pair.paired_reduction_pct.median, 37.5);
  assert.equal(pair.paired_reduction_pct.mad, 12.5);
  assert.equal(pair.paired_reduction_pct.median_interval, undefined);
  const ten = paired(Array(10).fill(100), [97, 104, 100, 103, 105, 99, 102, 98, 96, 101]);
  assert.deepEqual(ten.paired_reduction_pct.median_interval, [-4, 3]);
  for (const [n, ends] of [[22, [6, 17]], [32, [10, 23]]]) {
    const result = paired(Array(n).fill(100), Array.from({ length: n }, (_, i) => 99 - i));
    assert.deepEqual(result.paired_reduction_pct.median_interval, ends);
  }
  const mixed = paired([0, 2, 4], [1, 2, 3]);
  assert.equal(mixed.paired_reduction_pct, null);
  assert.deepEqual([mixed.pairs_lower, mixed.pairs_higher, mixed.pairs_equal], [1, 1, 1]);
});
