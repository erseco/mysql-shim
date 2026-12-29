# Database profiling lab

These tools run on disposable copies. Nothing under this directory is installed with the library. They use the existing `tests/workload/instrument.php` trace format. See `tests/workload` for capture and the original microbenchmarks. Use only synthetic installations. SQL, bound values, responses and logs can contain secrets. Never publish a trace, a database or per-statement hashes.

## Start with a correctness control

Use PHP CLI with PDO SQLite, Node 26 and the matching PHP-WASM packages. All commands start at the repository root. The optional npm packages can be installed in a scratch checkout.

```sh
npm install --ignore-scripts --no-save --no-package-lock @php-wasm/node@3.1.72 @php-wasm/universal@3.1.72
n=tests/native/profile
work=$(mktemp -d)
sh bin/build-dist.sh "$work/plain"
php "$n/instrument.php" "$work/plain" "$work/profile"
php "$n/instrument.php" "$work/plain" "$work/cache" cache
for runtime in cli 8.3; do
  OPCACHE=1 node "$n/check.mjs" "$runtime" "$work/plain" "$work/profile" "$work/cache"
done
php "$n/statements.php" > "$work/statements.json"
```

The two requests create, write, roll back, reconnect, inspect metadata and catch a duplicate key. The check compares every answer and the reopened tables. CI has no latency gate. `instrument.php` checks the patch sites and refuses to overwrite a directory. Always use a new target for each revision. It needs a library from v0.3.0 on: on an earlier one it stops because there is no class `MysqlSqliteBridge\Engine`.

## Run a public workload

```sh
node "$n/fixture.mjs" 10000 30 > "$work/synthetic.jsonl"
for runtime in cli 8.3; do
  OPCACHE=1 node "$n/replay.mjs" "$runtime" library "$work/plain" lab "$work/synthetic.jsonl" > "$work/$runtime.json"
  node "$n/summary.mjs" "$work/$runtime.json"
done
```

The generator supports 100, 1,000, 10,000 and 100,000 rows. It creates a new file with a table and an index, loads batches of 100, alters the schema and then repeats the same request with changing keys. Each request consumes the results, performs writes and rolls back. The per-operation summary in microseconds separates setup and discards the first round. It reports the median, nearest-rank p95 and population standard deviation. The whole-session totals include setup and warm-up. Warm requests keep the file and start a fresh PHP request. Use `statements.php` for 30 warm rounds of 3,000 parameter bindings within one process.

Pass `sqlite` for a raw PDO SQLite reference on compatible SQL. Its ordering, metadata and insert ID semantics can differ. Do not rank non-equivalent runs. For the unpatched reference, pass `wordpress` and its `wp-includes/database` directory from sqlite-database-integration 3.2.1. An error in a generated operation fails the run. Application traces instead retain expected failures by SQLSTATE and number.

## Replay a session

For a real browser workflow, [capture a synthetic installation](../apps/COMPARISON.md#capture-and-replay).
Use `VERIFY=fields` on both sides to diagnose a mismatch. Each successful answer
contains four separate SHA-256 digests in order, for columns, ordered typed
rows, affected count and statement insert ID. The mysqli and DBAL variants
compare column counts where the direct engine compares column names.
Errors retain their SQLSTATE and number. The same strict checks apply to
the final tables. Keep every digest private. Use `VERIFY=0` for timing only.
Supply `ACCELERATED=1` with `php-mysqli` when testing a locally prepared
accelerated PHP adapter. The session must load the module and use it.

Supply the database name seen by the application. Start at its first request with no pre-existing database. The runner groups consecutive records by request, preserving both SQL order and boundaries. It uses a fresh process for each native request and a single Node runtime with separate PHP requests for WASM. There is one database file per replay. JIT is off, journal mode is WAL and synchronous is NORMAL. The script checks the effective settings. `OPCACHE=1` requests OPcache including the WASM file cache. The default is off. `PHP` can select a native executable.

```sh
trace=/path/to/synthetic-session.jsonl
db=omeka
node "$n/replay.mjs" cli profile "$work/profile" "$db" "$trace" > "$work/phases.json"
node "$n/summary.mjs" "$work/phases.json"
php "$n/locality.php" "$work/plain/translator" "$trace"
for mode in library cache; do
  copy="$work/plain"
  if [ "$mode" = cache ]; then copy="$work/cache"; fi
  VERIFY=1 node "$n/replay.mjs" cli "$mode" "$copy" "$db" "$trace" > "$work/$mode.json"
done
node "$n/summary.mjs" "$work/library.json" "$work/cache.json"
```

`VERIFY=1` hashes column names, ordered numeric rows including PHP types, affected rows and insert IDs, or the SQLSTATE and error number. The last request also disconnects, reopens and hashes each table as a multiset including duplicate rows. The only omitted value is the translator's own volatile table creation timestamp in that final scan. Query answers stay strict, including random ordering and timestamps. Multiple verified inputs to `summary.mjs` must match. Investigate differences before drawing conclusions. A trace containing `NOW()` or `RAND()` can differ from another run of the same backend. A matching final state alone cannot establish equivalence. Diagnostic PHP stderr is available with `SYNTHETIC_DEBUG=1` on disposable data only.

For latency runs omit `VERIFY`, use an uninstrumented copy and alternate the order of the variants across independent starts. Record compiler, CPU, filesystem, PHP, SQLite, driver flags, journal and runtime versions with the samples. Query time starts after connection setup. Wall time includes process or request dispatch and JSON transport. Native CPU is PHP user plus system time around autoload, connect and replay. Node CPU includes the host while the PHP request runs. Native `peakRss` follows getrusage units on the host. PHP memory is the request peak. WASM linear bytes measure capacity at request boundaries through the pinned runtime's internal Emscripten object, so they cannot detect every transient allocation.

For a same-interface Omeka comparison, set `DBAL_VENDOR` to the absolute path of the original Omeka S 4.3.0 `vendor` directory. Run this cohort separately. The runner requires Doctrine DBAL 2.13.9 and checks which Engine the autoloaders selected. The portable and accelerator arms use the library's DBAL connection. The replacement and mysqlnd PDO arms use the application's `Doctrine\DBAL\Driver\PDO\Connection` wrapper. All consume numeric rows, column counts, row counts, insert IDs and driver exceptions. The portable adapter gives the insert ID of the last statement, as PDO does: `0` after a read. Do not ignore a disagreement with PDO there. JSPI loads the same vendor tree into the filesystem before the first request. Its Composer startup is measured in each request.

Optional experimental backends expect the matching test branch built separately. Supply the module as the last argument. `accelerator` takes the copy prepared by its `enable.php` plus a PHP module or a JSPI manifest. `pdo`, `mysqlnd`, `mysqli` and `mysqlnd-mysqli` take a copy with the corresponding test `Session.php` at the root. List native extension files or JSPI manifests in loader order after the trace. For a driver **and** the accelerator use a patched installation, include both modules and set `ACCELERATED=1`. Every request checks extension identity. The lab accepts one local `.so` per JSPI manifest, for the selected PHP version. `moduleSha256` hashes each binary in load order, checked at both ends of a session. `manifestSha256` records JSPI metadata separately because different builds can share the same manifest. The session must exercise at least one accelerated operation. A request consisting entirely of canned replies can legitimately bypass a classifier. Output identifies the exact native modules or WebAssembly manifests by SHA-256. The runner checks extension identity and the underlying SQLite connection. Never load a replacement driver into a production runtime.

Compare `php-mysqli` (the portable PHP adapter), `mysqli` (the isolated replacement) and `mysqlnd-mysqli` (stock mysqli with the plugin) as a separate group. These share the column count, numeric fetch with string or null values, connection affected rows, insert ID and SQL error contract. Column names and typed engine rows belong to the separate `library`, `pdo`, `mysqlnd` (stock PDO) and `accelerator` comparison. To test a replacement in a container, keep the same PHP version and load only one implementation at a time.

## Interpretation

Instrumentation splits direct PDO queries into prepare and execute, wraps PHP callbacks and charges nested calls to the innermost category. The first SQLite step can happen during execute. Subsequent steps can occur during fetching. `read` includes row allocation. `other` is the residual. Wrapper cost, scheduling and work outside wrapped functions limit attribution. These runs identify candidates only. The `cache` experiment retains at most 32 fully consumed direct SELECT statements per engine, keyed by byte-identical SQLite SQL. Checkout removes a cursor until the read succeeds. A cached statement can retain stale names when a column is renamed without changing result width. The cache uses the library's main schema version check and eviction on `Schema::forget()`. The smoke test compares repeated `SELECT *` across a rename. Use only a single main database with no attached or temporary schemas. Writes keep their existing path. `locality.php` instead simulates exact input SQL reuse across all statement classes, including rejected statements. Its shape counts are descriptive only. No normalized query is executed.

For additional counters on the current optimized revision, prepare a separate copy with `php "$n/instrument.php" "$work/plain" "$work/detail" detail` and replay that copy as `profile`. This extra run times each pattern in `Rewriter::EXPRESSIONS` and `WITH_DATE` (zero-based index) and selected methods in the expression walker. The default profile measures the whole walk and counts extra passes, unchanged results, shape hits, misses and ineligible queries. These are diagnostic runs. Do not mix their timings with release results. The presence of result-type hints can matter even when the SQL text remains unchanged.

The detail counters `walker:verb:outcome:trigger` separate unchanged statements with result type hints (`types`) from those without (`same`), rewrites and unparsed input. The trigger is the first matching expression gate, with narrower labels for assignments, dates, decimals and aggregates. The `listedValue` and `fullExpression` counts on the portable candidate describe individual expressions. Multiple passes may visit a token more than once. These observations contain no SQL or literal values. The reported SAPI, shared OPcache status and file-cache-only mode are independent. An enabled file cache does not imply a shared-memory hit.

### Initial measurements on 8cd30a2c1415c005b3d67a41f31b0a7ffb540a7c

[Phase totals and counters](data/initial.json) and [input reuse](data/locality.jsonl) cover 245,380 SQL statements from synthetic sessions. The hashes identify the local inputs. The public fixture above is a different dataset. The host was an Apple M5 under concurrent build load. Each instrumented run used PHP 8.4.29 CLI with SQLite 3.55.0 and OPcache off or PHP-WASM 8.3.37 with SQLite 3.51.0 and OPcache on. In this initial run WASM read the PHP sources through a Node mount. The current runner copies sources into memory and enables a file cache. New probes split names, matching, tokenization and parentheses out of the original rewrite and expression buckets.

| Runtime and trace | Requests | SQL | Scan | Classify | Rewrite | Expressions | Prepare | Execute |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| CLI Moodle | 122 | 116,386 | 1.4% | 1.9% | 7.1% | 19.9% | 11.4% | 15.3% |
| CLI FacturaScripts | 8 | 94,837 | 7.1% | 5.0% | 10.7% | 28.6% | 12.0% | 10.0% |
| CLI Omeka S | 271 | 34,157 | 1.0% | 1.8% | 9.5% | 8.1% | 13.3% | 10.0% |
| WASM Moodle | 122 | 116,386 | 1.7% | 2.4% | 7.6% | 15.9% | 13.6% | 16.1% |
| WASM FacturaScripts | 8 | 94,837 | 5.6% | 5.5% | 12.9% | 27.3% | 11.7% | 10.7% |
| WASM Omeka S | 271 | 34,157 | 1.0% | 2.2% | 12.2% | 7.2% | 15.3% | 15.5% |

With a phase fraction `f` and a local speedup `k`, Amdahl's estimate for elapsed time saved is `f × (1 − 1/k)`. Even eliminating scan and classify together would save approximately 4.2%, 11.1% and 3.2% of these WASM SQL sessions. At a hypothetical 2× speedup of expression transformation alone the estimates are 8.0%, 13.7% and 3.6%. An application also spends time outside SQL. These estimates do not establish an end-to-end gain.
