// Count the staged worker, loader, manifests and requested binaries once.
// The app archives already use their own zstd compression.
import assert from "node:assert/strict";
import { createHash } from "node:crypto";
import { readFileSync, readdirSync, statSync } from "node:fs";
import { join } from "node:path";
import { brotliCompressSync, constants, gzipSync } from "node:zlib";

const [, , directory, results, ...extra] = process.argv;
const [manifest, ...rows] = readFileSync(results, "utf8").trim().split("\n").map(line => JSON.parse(line));
const cache = new Map();

function compress(data) {
  const sha256 = createHash("sha256").update(data).digest("hex");
  if (!cache.has(sha256)) {
    cache.set(sha256, {
      bytes: data.length, sha256,
      gzip9: gzipSync(data, { level: 9 }).length,
      brotli6: brotliCompressSync(data, { params: { [constants.BROTLI_PARAM_QUALITY]: 6 } }).length,
    });
  }
  return cache.get(sha256);
}

function measure(root) {
  const meta = JSON.parse(readFileSync(join(root, "bridge.json")));
  const matches = data => meta.label ? data.label === meta.label : data.backend === meta.backend;
  assert.deepEqual(meta, manifest.sources.find(matches));
  const dist = join(root, "dist");
  const list = readdirSync(dist, { recursive: true }).filter(x => /\.(?:wasm|so)$/u.test(x));
  const runs = rows.filter(row => matches(row) && row.status === "PASS");
  assert.ok(runs.length);
  const names = new Set(["php-worker.bundle.js"]);
  const glue = "asyncify/php_8_3.js";
  if (meta.static) {
    // static.mjs loads the glue separately. Its clients are inside the WASM.
    names.add(glue);
  } else {
    if (meta.extension) names.add("bridge/manifest.json");
    for (const module of meta.modules ?? []) names.add("experimental/" + module.name + "/manifest.json");
  }
  const payloads = runs[0].activity?.payloads ?? runs[0].sample.fetches.filter(e => e.type !== "core").map(e => e.bytes);
  if (meta.label) {
    for (const run of runs) assert.deepEqual(run.activity.payloads, payloads);
  } else {
    assert.ok(runs[0].sample.fetches.some(e => e.type === "core" && e.bytes === meta.bundle_bytes));
  }
  for (const bytes of new Set(payloads)) {
    assert.ok(Number.isSafeInteger(bytes) && bytes > 0, "Invalid binary size");
    const matches = list.filter(name => statSync(join(dist, name)).size === bytes);
    assert.equal(matches.length, 1, "The resource size does not identify a unique local artifact");
    names.add(matches[0]);
  }
  assert.equal([...names].filter(name => name.endsWith(".wasm")).length, 1, "Expected one PHP WASM binary");
  const files = [...names].map(name => ({ name, ...compress(readFileSync(join(dist, name))) }));
  const result = { app: meta.app, backend: meta.backend, core_zstd: meta.bundle_bytes, files };
  if (meta.label) {
    assert.equal(files[0].sha256, meta.worker_sha256);
    if (meta.static) {
      assert.equal(files.find(file => file.name === glue).sha256, meta.static.glue.sha256, "Unexpected Asyncify glue");
      assert.ok(files.some(file => file.name.endsWith(".wasm") && file.sha256 === meta.static.wasm.sha256),
        "Missing or unexpected static WASM");
    } else {
      for (const item of [meta.extension, ...(meta.modules ?? [])].filter(Boolean)) {
        assert.ok(files.some(file => file.sha256 === item.sha256), "Unverified module " + item.name);
      }
    }
    const totals = {};
    for (const unit of ["bytes", "gzip9", "brotli6"]) {
      totals[unit] = files.reduce((total, file) => total + file[unit], meta.bundle_bytes);
    }
    Object.assign(result, { label: meta.label, release: meta.release, totals });
  }
  return result;
}

for (const root of [directory, ...extra]) console.log(JSON.stringify(measure(root)));
