# Can the official PHP MySQL frontends share the bridge?

Yes, in an isolated CLI. Keep this experiment out of the shipped library. It preserves the official classes and extension checks but changes every mysqlnd connection in the process. It depends on internal C structures and has no speed advantage on the measured primary-key lookup.

The [table cursor experiment](cursors.md) extends this baseline for one EasyAdmin export. It requires a separate patch applied only to a disposable library copy. The measurements below describe the original buffered backend.

## Reproduce

Use a disposable PHP with mysqlnd, mysqli, pdo_mysql, pdo_sqlite and mbstring, the matching development headers, phpize, Autoconf, a C compiler and Make. Run from the repository root. Load the plugin only with `-d extension`. Never install it in a shared configuration.

```sh
set -eu
tmp=$(mktemp -d)
n=tests/native/mysqlnd
sh bin/build-dist.sh "$tmp/dist"
sh "$n/build.sh" "$tmp/build"
module="$tmp/build/modules/mysqlnd_bridge.so"
for opcache in 0 1; do
  php -d mysqli.allow_persistent=0 -d opcache.enable_cli=$opcache -d extension="$module" "$n/check.php" "$tmp/dist" "$opcache"
done
php -d mysqli.allow_persistent=0 -d memory_limit=1G -d extension="$module" "$n/corpus.php" "$tmp/dist"
php -d mysqli.allow_persistent=0 -d opcache.enable_cli=0 -d extension="$module" "$n/bench.php" "$tmp/dist" "$OMEKA/vendor/autoload.php"
```

The lookup experiment uses the unmodified Omeka S 4.3.0 Composer loader (`OMEKA` points at the extracted release). It checks the source of `Engine` and compares the DBAL 2 adapter with the application's actual PDO connection wrapper, and the mysqli adapter with the stock text protocol. It also checks native prepared handles created with emulation disabled. Later calls to `PDO::query` explicitly enable emulation to use the text path.

For the private FPM lifecycle test, run `python3 "$n/worker.py" /path/to/php-fpm "$module" "$tmp/dist"` with a matching unprivileged FPM binary. The script starts one process pool on a private Unix socket, enables the experimental `MYSQL_SQLITE_BRIDGE_FPM_TEST=1` process gate, verifies a committed row, leaves an uncommitted write for request shutdown and repeats 30 times on the same worker. It sets no global PHP configuration. Do not run this test in an existing pool.

On Linux, repeat the functional check under `USE_ZEND_ALLOC=0 valgrind --leak-check=full --errors-for-leak-kinds=definite --error-exitcode=22` with `-d pcre.jit=0`. The 100-open check releases references and collects PHP cycles. An ARM64 PHP 8.4.29 run with the installer and multi-query tests had zero live allocations at process exit and zero Memcheck errors.

## Boundary and ownership

* The [mysqlnd plugin interface](https://www.php.net/manual/en/mysqlnd.plugin.php) registers one slot. Module initialization copies the connection and statement method tables, replacing the methods the test needs. Shutdown restores the original tables if still current. No PHP source changes, socket, network listener or MySQL protocol emulation.
* Both clients must use `bridge.invalid`, no credentials and port 3306 or the default. The bootstrap must require `Session.php`, set a local `MYSQL_SQLITE_BRIDGE_PATH` (absolute or `:memory:`) and set `MYSQL_SQLITE_BRIDGE_DBNAME` to the exact database identifier. No other host falls through. `mysqli_init` uses the persistent allocator, so disable mysqli pooling. Persistent PDO is rejected. The normal native SAPIs are CLI and its local test server. An isolated FPM binary additionally requires the explicit process gate above. Only Emscripten builds accept Playground's `wasm` and `uwsgi` SAPI names.
* A connection owns one PHP session and one Engine. Direct SQL, the WordPress translator and transaction inspection all use that Engine. The read-only test reference is weak. The recursion guard rejects a second query while a callback runs. No reentrant close or rebind is supported. Use only the supplied session and callbacks. A plugin cannot guard the lifetime of a PHP frontend wrapper closed in user code. The plugin never replays a failed statement. Explicit `multi_query` consumes one statement at a time, stops on error and reports pending results. Ordinary batches are rejected before execution.
* The isolated FacturaScripts installer alone defines `MYSQL_SQLITE_BRIDGE_INSTALL` for a connection without a selected database. It may create the configured file using exactly `CREATE DATABASE IF NOT EXISTS <configured name>` and then list its tables. No SQL argument supplies a file path. The ordinary runtime requires a selected database.
* A prepared statement owns a Zend string. Execution takes fresh values from mysqlnd's bindings. Each buffered result holds the original numeric row array until its release callback runs. The mysqlnd pool owns the column metadata and cursor. The first PHP 8.1 build crashed because mysqli consults the connection even on a buffered fetch. When transferring a result, keep a mysqlnd reference until the stock destructor runs. Detach the SQLite session on client close. The session explicitly rolls back since the Engine can survive until cycle collection. A second writer must succeed even with an outstanding buffer and automatic cycle collection disabled. Stock PDO and mysqli retain their normal connection and statement objects. Test coverage includes result lifetime after close, changing bound variables, a literal question mark, a zero byte, errors, rollback, nested result handling and a second client checking isolation.

## Limits

The public plugin hooks are only part of the implementation. Result pools, field roots, statement states, error and status macros, and ABI-specific function pointers couple this code to [mysqlnd internals](https://github.com/php/php-src/tree/3cd8faf10048afcc923239fb2c576811f187ffdc/ext/mysqlnd). A PHP source fork would still need these representations and the network-state checks in both frontends. It would also require a PHP build per release. The working plugin made such a fork unnecessary for this slice.

This prototype uses the existing PHP binder and translator, one buffered array per result, generic string metadata, utf8mb4 and a simulated server version. It does not implement full field types, asynchronous and streaming I/O, alternate charsets, authentication, server switching, persistent sessions, binary long-data streaming, procedures or server administration. Without the optional cursor patch, unbuffered text queries return error 1235. Native prepared PDO does not send the same unbuffered signal and still materializes its results. Do not rely on mysqlnd network statistics. Frontend availability in JavaScript runtimes remains a separate requirement.

## Evidence

On PHP 8.4.29, MySQL 8.4.13 and MariaDB 11.8.10 agreed on the connection insert ID in
40 trials (12 mysqli, 14 PDO with emulation and 14 PDO without). Insert a row, reuse
a prepared insert for a second row and then trigger a duplicate. Both servers keep
the second ID on the connection and report zero on the failed mysqli statement.
A successful SELECT resets the client ID to zero. The SQL session value is separate.
On the main PHP engine at `5206cc7`, the original plugin matched 8/40. Moving the
connection reset to successful reads gave 39/40. Rejecting unbound markers on the
text protocol before SQLite could substitute NULL gave 40/40. The CLI check covers
these transitions, including a DELETE that would otherwise remove both rows.
Native prepares still defer syntax and unknown-column errors until execution.
This comparison covers IDs, not complete protocol equivalence.

On the library at `3c08a10e6c434af2dc368ac6776fbc926cb02e3d`, `corpus.php` compared 24,735 statements per frontend with the PHP engine, including 73 matching errors each. The fixture checks column names, values and types, affected rows, insert IDs, transaction state, errors and route counts. This comparison checks the adapters, not equivalence to a live MySQL server.

[Initial lookup samples](data/lookup.json) use PHP 8.4.29, SQLite 3.55.0, macOS ARM64, no CLI OPcache, warmed in-memory connections, 1,000 rows, one discarded round and 30 rounds alternating order. Each pair is wall nanoseconds and CPU microseconds for 100 checked lookups. The host was busy. Do not extrapolate these microseconds per lookup to an application speedup.

| Path | Wall median | Wall p95 | CPU median |
| --- | ---: | ---: | ---: |
| Engine | 38.39 | 68.41 | 34.32 |
| PDO query, prepare each time | 53.79 | 152.32 | 43.22 |
| mysqli text | 45.04 | 99.26 | 38.78 |
| PDO bound | 52.54 | 228.53 | 42.44 |
| mysqli bound | 50.67 | 130.22 | 40.98 |

[The repeat after fixing PHP 8.1 result ownership](data/lookup-ref.json) gave CPU medians of 31.56 µs for the Engine, 40.16 µs for PDO with preparation per query, 36.78 µs for mysqli text, 39.02 µs for bound PDO and 38.23 µs for bound mysqli. The wall medians ranged from 60.87 to 92.42 µs under contention. In these two historical runs `ATTR_EMULATE_PREPARES` was false, so the former “PDO text” label was incorrect. The earlier mysqli text query fetched native numbers. Neither run supports choosing the plugin for speed.

[Application observations](data/integration.json) are individual Linux ARM64 runs for compatibility. The other driver experiments provide the application fixtures. Pass this branch's `Session.php` to their `mysqlnd` mode, with the plugin loaded and pooling disabled.

* Moodle 4.5.17+ and 5.3 installed 494 and 499 tables using `mysqli_native_moodle_database`. Both authenticated the administrator and verified a user, course, manual enrolment, activity, file, grade and Unicode search after a separate process reopened the file.
* FacturaScripts 2026.85 ran the installer, Playground wizard, company and ledger operations, customer, supplier, product and invoice checks. The reopened database contained 47 tables.
* Omeka S 4.3.0 used Doctrine's original PDO connection. The test covered installation, Common, EasyAdmin, Mapping, the Foundation theme, API reads, login, a media upload and reopening. The loopback server requires the ImageMagick `convert` command.

No application source patch is needed for these particular native driver probes. All still need the test module, explicit connection mapping, bootstrap, settings and disposable data. Browser bundles, every plugin, migrations and untested SQL remain outside this conclusion.
