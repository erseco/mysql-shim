// Williams design. With n even, n blocks put each arm in every position
// once and use every distinct ordered pair of neighbours once. Each block
// is followed by its reverse. For odd n the full design uses 2n blocks.
import assert from "node:assert/strict";

export function order(sources, round) {
  const n = sources.length;
  const offset = Math.floor(round / 2);
  const labels = sources.map((_, i) => {
    const distance = i % 2 === 1 ? (i + 1) / 2 : -i / 2;
    return sources[(offset + distance + n) % n].label;
  });
  return round % 2 ? labels.reverse() : labels;
}

export function conditions(sample) {
  const { browser, initial } = sample;
  const { php, sqlite, integer_bytes, database } = initial;
  const { sapi, opcache, memory_limit, pragmas } = database;
  return { browser, php, sqlite, integer_bytes, sapi, opcache, memory_limit, pragmas };
}

export function check(sources) {
  assert.ok(sources.length >= 2 && new Set(sources.map(s => s.label)).size === sources.length);
  const distributions = new Map(), bundles = new Map();
  for (const candidate of sources) {
    checkClients(candidate);
    assert.ok(candidate.label && !candidate.plugins && !candidate.static && candidate.instrumented === false,
      "Use a clean, unprofiled qualified stage");
    for (const name of ["app", "release", "mode", "runtime", "playwright"]) {
      assert.ok(candidate[name]);
      assert.equal(candidate[name], sources[0][name], "Mismatched " + name);
    }
    const historic = candidate.app === "omeka-s" && candidate.backend === "sqlite";
    if (!historic) {
      assert.equal(candidate.revision, sources[0].revision);
      assert.equal(candidate.source_sha256, sources[0].source_sha256);
    }
    if (candidate.backend !== "sqlite") {
      const { library_revision, expressions_revision, override_sha256, installed_sha256, bundle_sha256 } = candidate;
      assert.match(library_revision, /^[a-f0-9]{40}$/u);
      if (expressions_revision !== undefined) assert.match(expressions_revision, /^[a-f0-9]{40}$/u);
      const version = JSON.stringify([library_revision, expressions_revision]);
      for (const hash of [override_sha256, installed_sha256, bundle_sha256]) assert.match(hash, /^[a-f0-9]{64}$/u);
      if (!candidate.extension) assert.equal(installed_sha256, override_sha256, "Unexpected PHP transformation");
      if (!distributions.has(version)) distributions.set(version, override_sha256);
      assert.equal(distributions.get(version), override_sha256, "Multiple PHP distributions at one revision");
      const key = JSON.stringify([version, candidate.features, candidate.extension?.sha256]);
      if (!bundles.has(key)) bundles.set(key, bundle_sha256);
      assert.equal(bundles.get(key), bundle_sha256, "Changing frontend altered the application bundle");
    }
  }
}

function checkClients(source) {
  const frontend = source.app === "omeka-s" ? "pdo_mysql" : "mysqli";
  const suffix = source.extension ? "+accelerated" : "";
  const expected = {
    [source.extension ? "accelerated" : "portable"]: [],
    [frontend + suffix]: [frontend + "_sqlite"],
    ["mysqlnd" + suffix]: ["mysqlnd", frontend, "mysqlnd_bridge"],
    ["mysqlnd-both" + suffix]: ["mysqlnd", "mysqli", "pdo_mysql", "mysqlnd_bridge"],
  };
  if (!source.extension && source.app === "omeka-s") expected.sqlite = [];
  assert.ok(Object.hasOwn(expected, source.backend), "Unexpected backend");
  assert.deepEqual((source.modules ?? []).map(item => item.name), expected[source.backend], "Unexpected client modules");
  if (source.extension) assert.equal(source.extension.name, "mysql_sqlite_bridge");
}

// Apply the same identity checks to live pages and saved comparison records.
export function verifyModules(source, modules, driver) {
  checkClients(source);
  const loaded = [source.extension, ...(source.modules ?? [])].filter(Boolean);
  assert.equal(Object.keys(modules).length, loaded.length, "Unexpected MySQL extensions on this runtime");
  for (const item of loaded) {
    const name = item.name.replace(/^(mysqli|pdo_mysql)_sqlite$/u, "$1");
    assert.match(item.version, /^\d+\.\d+\.\d+[\w.-]*$/u);
    assert.equal(modules[name], name === "mysqlnd" ? "mysqlnd " + item.version : item.version);
  }
  const last = source.modules?.at(-1);
  const driverName = last?.name === "mysqlnd_bridge" ? last.name : source.backend.split("+")[0];
  assert.deepEqual(driver ?? null, last ? { name: driverName, version: last.version } : null);
  return loaded;
}

// Verify the guest independently of browser transfer telemetry.
export function verifyBackend(sample, source) {
  const db = sample.initial.database;
  const accelerated = Boolean(source.extension);
  const routes = sample.initial.statements;
  assert.equal(db.native_weights, source.backend === "sqlite" ? null : Boolean(source.features?.includes("unicode")));
  assert.equal(sample.reopened.database.native_weights, db.native_weights);
  assert.equal(Boolean(sample.initial.native), accelerated);
  assert.equal(Boolean(sample.reopened.native), accelerated);
  assert.equal(sample.requests_ms.length, 4);
  assert.equal(sample.warm.length, 4);
  assert.ok(sample.linear_bytes.length > 0);
  assert.equal(sample.page_errors, 0);
  assert.equal(sample.console_errors, sample.sandbox_blocks);
  if (source.backend !== "sqlite") {
    assert.ok(Object.values(routes).some(x => x > 0));
    assert.ok(Object.values(sample.reopened.statements).some(x => x > 0));
  }
  const loaded = verifyModules(source, db.modules, sample.initial.driver);
  assert.deepEqual(sample.reopened.database.modules, db.modules);
  assert.deepEqual(sample.reopened.driver, sample.initial.driver);
  for (const warm of sample.warm) {
    if (source.modules?.length) assert.ok(Number.isInteger(warm.driver_calls) && warm.driver_calls > 0);
    else assert.equal(warm.driver_calls ?? 0, 0);
    for (const key of ["connections", "scans", "classifications"]) {
      if (accelerated) assert.ok(warm[key] > 0);
      else assert.equal(warm[key], 0);
    }
  }
  return { db, routes, loaded };
}

export function measure(sample, source) {
  const { db, routes, loaded } = verifyBackend(sample, source);
  const interpreters = sample.fetches.filter(e => e.type === "wasm");
  assert.ok(interpreters.length && interpreters.every(e =>
    Number.isSafeInteger(e.bytes) && e.bytes > 0 && e.bytes === interpreters[0].bytes), "Missing or inconsistent PHP WASM");
  if (source.static) {
    assert.equal(interpreters[0].bytes, source.static.wasm.bytes, "Missing static interpreter");
  } else {
    for (const item of loaded) {
      assert.ok(item.bytes > 0 && sample.fetches.some(e => e.type === "module" && e.bytes === item.bytes),
        "Missing module " + item.name);
    }
  }
  assert.ok(sample.fetches.some(e => e.type === "core" && e.bytes === source.bundle_bytes), "Unexpected app package");
  const metrics = {
    http_bytes: sample.network.http_bytes,
    http_unmeasured: sample.network.unmeasured,
    wasm_fetch_ms: interpreters[0].ms,
    runtime_ms: sample.starts_ms[0], extract_ms: sample.phases_ms.extract[0],
    login_ms: sample.phases_ms.login[0], boot_ms: sample.boot_ms, to_dashboard_ms: sample.to_dashboard_ms,
    first_get_ms: sample.requests_ms[0], warm_get_ms: sample.requests_ms.slice(1),
    warm_php_after_hook_ms: sample.warm.slice(1).map(s => s.php_after_hook_us / 1000),
    reload_ms: sample.reload_ms,
    first_heap_bytes: sample.linear_bytes[0],
    heap_bytes: Math.max(...sample.linear_bytes),
    last_heap_bytes: sample.linear_bytes.at(-1),
    warm_php_bytes: Math.max(...sample.warm.map(s => s.peak_php_bytes)),
    sampled_php_bytes: Math.max(sample.initial.peak_php_bytes, sample.reopened.peak_php_bytes,
      ...sample.warm.map(s => s.peak_php_bytes)),
    database_bytes: db.database_bytes,
    main_bytes: db.main_bytes, wal_bytes: db.wal_bytes,
    reopened_bytes: sample.reopened.database.database_bytes,
  };
  if (source.app === "moodle") {
    metrics.blueprint_ms = sample.phases_ms.blueprint[0];
    if (source.mode === "normal") metrics.snapshot_ms = sample.phases_ms.snapshot[0];
    else {
      metrics.install_ms = sample.phases_ms.install[0];
      for (const phase of ["core", "plugins", "finalize", "themes"]) {
        metrics["install_" + phase + "_ms"] = sample.phases_ms["install_" + phase][0];
      }
    }
  } else metrics.install_ms = sample.phases_ms.install[0];
  if (source.app !== "moodle") metrics.dashboard_ms = sample.dashboard_ms;
  const activity = {
    modules: db.modules, routes, driver: sample.initial.driver, native_weights: db.native_weights,
    browser_errors: sample.console_errors, sandbox_blocks: sample.sandbox_blocks,
    header_lengths: sample.network.header_lengths, runtime_starts: sample.starts_ms.length,
    payloads: [...new Set(sample.fetches.filter(e => e.type !== "core").map(e => e.bytes))].sort((a, b) => a - b),
  };
  for (const key of ["connections", "scans", "classifications", "functions", "comparisons", "unicode", "native_unicode", "native_folds", "driver_calls"]) {
    if (!sample.warm.some(item => item[key])) continue;
    activity[key] = sample.warm.map(item => item[key]);
  }
  return { activity, metrics };
}
