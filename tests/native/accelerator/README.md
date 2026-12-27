# Optional C accelerator experiment

Keep the portable implementation as the default. The largest gains here occur in large ASCII batches or functions called once per row. The three recorded applications spend much of their time elsewhere. This prototype changes no package source, application or production build.

The [Unicode follow-up](../unicode/) adds an explicit `unicode` option alongside `collations`. The original five-option default stays unchanged. The Makefile now generates `weights.h` with the target PHP minor before compiling. Manual builds need that header beside `callbacks.c`.

## Run locally

Use a disposable checkout, a C11 compiler, make, autoconf, pkg-config, PHP 8.1–8.5 with matching phpize and headers, PDO SQLite, mbstring, Composer, curl and unzip. Use the same SQLite library and headers as PDO. On Homebrew, check `otool -L "$(command -v php)"` and set `PKG_CONFIG_PATH="$(brew --prefix sqlite)/lib/pkgconfig"` for the Homebrew SQLite build. The optional live comparison also needs Docker and PDO MySQL.

```sh
composer install
lab=tests/native/accelerator
make -C "$lab" test
make -s -C "$lab" bench > build/results.json
make -C "$lab" reference
```

`test` stages sources in `build/native`, compiles with warnings as errors, and patches only `build/native-dist`. It runs the installed copy without the extension, compares the C scanner and both prefilters with PHP, forces callback failures, checks OPcache off and on, then runs the full library suite. A separate bootstrap maps the patched classes into the same layout as the checkout. The root CI continues to test the original files. Pass `TRACES="/absolute/moodle.jsonl /absolute/fs.jsonl /absolute/omeka.jsonl"` to `make test` to add local traces in the repository's `read_trace` format. Application traces remain outside the repository.

To isolate a single change, apply `enable.php` to a fresh installed copy and supply a comma-separated subset of `scan,classify,expressions,functions,collations`. Omitting the list enables all five. The following example runs from the checkout root.

```sh
sh bin/build-dist.sh "$PWD/build/one"
php tests/native/accelerator/enable.php "$PWD/build/one" scan,classify
php -d extension="$PWD/build/native/modules/mysql_sqlite_bridge.so" tests/smoke.php "$PWD/build/one"
```

Use a new `BUILD` path for each compiler, ABI and configuration. No binary cache or generated files go into a release. To build just the scanner and prefilters:

```sh
make -C tests/native/accelerator build BUILD="$PWD/build/scan" CONFIGURE_FLAGS=--disable-bridge-sqlite
php -d extension="$PWD/build/scan/modules/mysql_sqlite_bridge.so" tests/native/accelerator/differential.php
```

On Linux with Valgrind, after `make test`, run `make -C tests/native/accelerator memcheck`. On a PHP build with PDO SQLite, ctype and mbstring compiled in, use `PHP="php -n"` for an isolated run. The target disables the Zend allocator and PCRE JIT. The verifier releases its references and collects the WordPress parser's cycles before exit. Without that teardown, a PHP-only control also reported 206 lost blocks.

## Scope and ownership

* `mysql_sqlite_bridge_scan` returns the five fields consumed by `ScannedSql`. It reads byte lengths explicitly and preserves all literals, executable comments, unterminated inputs, binary NULs, doubled identifiers and placeholders. SQL mode and multi-statement policy stay with PHP.
* `mysql_sqlite_bridge_classify` can bypass one exact group of regexes at a time. PHP retains the final decision about statement kinds, function calls, text, dates, types, assignments and translation. Unknown constructs take the full PHP path. The installer checks the hashes of both regex groups and fails on source drift. Every positive decision in the differential test must match zero patterns in the corresponding group.
* The PHP PDO SQLite callback APIs work on an already-open connection but invoke Zend on every comparison or value. They do not expose a portable public raw handle. The experiment uses [SQLite auto-extension initialization](https://sqlite.org/c3ref/auto_extension.html) on the single open initiated by `mysql_sqlite_bridge_open('sqlite:…', $flags)`. Bit 1 installs functions and bit 2 collations. The factory uses `PDO::connect` from PHP 8.4 and the constructor on older versions. It cannot retrofit an existing handle.
* Registration is process-wide. The hook checks a thread-local marker and the initiating Zend frame before attaching anything. It consumes the marker before registration, leaves ordinary opens alone and cancels only its own hook at module shutdown. A mismatch between SQLite copies fails the open explicitly. The module never casts a private PDO structure, opens another handle, enables arbitrary SQLite extension loading, retries a statement or caches PDO statements. PHP retains all query execution and WordPress fallback on the same connection. No persistent connections or connection pools are supported.
* The module borrows the PHP method pointers for the request. SQLite borrows static callback descriptors and its own database handle. Results use `SQLITE_TRANSIENT` before Zend strings are released. Scalar errors abort their SQLite call. A comparator has no SQLite error return. An interrupt may reach SQLite after a write has taken effect. On macOS PHP 8.4.29 and SQLite 3.55.0 a deliberately throwing comparator allowed an autocommit `INSERT OR REPLACE` on a unique index to replace the original row even though PHP raised an exception. This happened with both plain PDO callbacks and the hybrid comparator. Use only nonthrowing comparison weights. The regression test demonstrates explicit rollback. Never retry a write on a callback exception. Tests cover two live handles, temporary tables, failed initialization, duplicate keys, rollback, repeated open/close, partial registration flags and callback failures.
* `sqlite3_create_function_v2` provides one-argument `lower`, `upper`, `mysql_fold` and `mysql_soundex`. The implementation uses native ASCII loops and delegates non-ASCII input to the installed PHP functions, preserving Unicode behavior across library revisions. It matches PDO SQLite integer callback width, including 32-bit conversion before PHP 8.4. No ICU tables ship in the extension.
* `sqlite3_create_collation_v2` handles `mysql_fold` and the five common binary names. Locale-specific, case-insensitive MySQL collations remain in PHP. Reopening collation indexes in both directions passed integrity and ordering checks on the fixture. A future weight change would require explicit reindexing. **Function-based indexes are unsupported** when functions are enabled. PHP precision and Unicode substitution settings can change their answers, so the module omits `SQLITE_DETERMINISTIC`. SQLite rejects an index on `lower(label)` in this mode. Keep the `functions` option off for any schema depending on those expressions. Enable `scan,classify,expressions,collations` instead. The cross-open test reuses the portable scalar registrations on the same connection and verifies indexed and unindexed order for all four expressions. Keep PHP precision, substitution and Unicode versions consistent across writers. A change to a stored function result also requires rebuilding the affected indexes.
* `--enable-bridge-wasm` uses the host's `sqlite3ext.h` API table, importing only `sqlite3_auto_extension` and `sqlite3_cancel_auto_extension` from SQLite. The host must provide both and the ABI must match. The browser build checks the C-locale whitespace and control bytes directly because the host does not export `iscntrl`. The differential test exercises all 256 bytes after two dashes.
* `mysql_sqlite_bridge_stats()` reports module identity, PHP API and version, callback availability and request counters. `plain` counts bypassed groups, so one statement can contribute twice. `unicode` counts calls back into PHP. Use `Engine::stats()` for actual routing totals, `PDO::ATTR_SERVER_VERSION` for SQLite and the measured module's SHA-256 for build identity.

## Correctness evidence

The baseline is `8cd30a2c1415c005b3d67a41f31b0a7ffb540a7c`. The default 30,911 inputs include reference statements, adversarial combinations and seeded byte fuzzing. Adding 245,380 synthetic application statements produced 276,291 matching scans, 552,582 classification checks and 356,227 safe bypasses on macOS. Locale-dependent byte classes can change the number of bypasses. The executable condition is equivalence with PHP.

`make reference` starts dedicated MySQL 8.4 and MariaDB 11.8 containers with disposable credentials and loopback ports. It runs the existing recorder against each, the joint date recorder and a separate Unicode probe. It stops the containers before replaying the fresh fixtures with both implementations. Reports remain under `build/servers.*`. The live comparison is intentionally separate from CI because the existing engine has known differences from MySQL. The command returns a failure for divergent results, rejected queries or skipped tests.

| Check | Observation |
| --- | --- |
| MariaDB 11.8.10 | PASS. 177 queries, 29 writes, 1,162 script statements. Both snapshots match the committed fixtures byte for byte. |
| MySQL 8.4.13 | FAIL. 176 queries, 29 writes, 1,162 script statements. The server rejected a query containing `JSON_UNQUOTE(12)` with error 3064 during recording. Both replays had the same 12 failures in 491 tests, with identical failure reports. |
| Joint date recorder | PASS. 12,997 of 15,268 answers agreed and succeeded on both servers. The existing recorder stores null for the rest. The entire result matched the committed fixture. |
| Unicode probe | PASS for PHP versus native. FAIL for exact server compatibility. Both servers differed from both bridge modes on trailing spaces, sharp s, Straße, Arabic diacritics and decomposed é. See [the 13 test pairs and results](reference.json). |

The six failing MySQL groups affect both direct and translated modes. They cover `FROM_UNIXTIME` precision, rounding when storing dates, `HEX` on floating-point values, mixed binary and ordinary text, dates compared with numbers in `BETWEEN` and the geometry error code (3673 versus 1048). The accelerator leaves these inherited differences in place.

On Apple Silicon, PHP 8.4.29 passed CLI and ten consecutive calls on one PHP-FPM worker through a private Unix socket. AddressSanitizer and UndefinedBehaviorSanitizer exercised the module on macOS. Linux arm64 containers ran the scanner and callback tests under Debian and Alpine with PHP 8.1–8.5, plus Debian PHP 8.4 ZTS. Valgrind 3.24.0 on Debian PHP 8.4 reported zero errors for the scanner, callbacks and negative tests with explicit cycle collection. The test installer and callback verifier also ran independently against the source trees of PRs 27, 29, 30, 31 and 32. Those checks do not cover a future combined merge.

## Measurement method

The [raw microbenchmarks](measurements.jsonl) use Apple M5 arm64, macOS, PHP 8.4.29 NTS, SQLite 3.55.0, Apple Clang 21 and `-O2`. The CLI module occupied 72,552 bytes. Each sample represents an entire measured operation in microseconds, divided by its inner loop count. Two warm-ups compare serialized outputs, followed by 30 paired samples alternating execution order. Each JSON record provides wall measurements, CPU times, median and nearest-rank p95 wall time, process-wide peak PHP memory and instrumented counters. Aggregate and sort probes consume all returned rows on identical 20,000-row in-memory databases. PRAGMAs use SQLite defaults on both. The batch scan parses a 500-row insert without executing it.

Concurrent builds on the host affected wall time materially. Use the raw distributions to assess variability and reproduce on an idle machine before making a latency claim. No benchmark time controls CI. These measurements do not establish an application speedup or justify a custom PHP distribution.

Three records preserve the initial run, a clean rebuild after the browser locale fix and the final build after an extra null guard in the SQLite factory. Here are representative pairs from the final run. All times are microseconds per operation.

| Probe | PHP CPU median | C CPU median | PHP wall median | C wall median |
| --- | ---: | ---: | ---: | ---: |
| Scan simple SELECT | 0.565 | 0.480 | 4.120 | 2.794 |
| Scan escaped UPDATE | 3.372 | 0.663 | 28.630 | 3.201 |
| Scan batch INSERT | 517.812 | 43.562 | 3959.550 | 43.925 |
| Four direct-path pattern checks | 11.611 | 1.614 | 71.791 | 2.833 |
| Four expression pattern checks | 11.088 | 4.473 | 65.822 | 8.452 |
| ASCII fold collation | 12398.0 | 1774.0 | 81379.3 | 10346.2 |
| Mixed-text fold collation | 70935.0 | 67155.5 | 267062.8 | 294861.5 |
| Mixed-text sort by folded value | 30506.5 | 30292.5 | 50681.0 | 52554.3 |
| ASCII lower | 5147.0 | 1994.5 | 18519.2 | 9211.3 |
| ASCII phonetic keys | 32562.5 | 2258.5 | 167017.1 | 7998.5 |

Mixed text still crosses the PHP boundary. The last run's wall medians for the mixed collation and folded sort regressed despite small CPU savings. The simple SELECT scan also regressed on wall time in the first run. Keep this as an experiment until repeated application workflows, index compatibility and the maintenance costs of multiple PHP ABIs support a narrower implementation.

## Ubuntu ARM64 dependency failure

On PHP 8.4.29 the [portable control and the extension run](https://github.com/erseco/mysql-shim/actions/runs/52155517548) both terminated in `sqlite3DbStrDup` during `sqlite3SelectPrep`. The unmodified PHP suite also reproduces this failure with Ubuntu's ARM64 `libsqlite3-0 3.45.1-1ubuntu2.12` on Debian. It occurs in `EngineTest::testTheColumnsOfAStarAreInTheOrderOfSqlite` at the nested join `e JOIN (c JOIN (a NATURAL JOIN b) USING (x)) USING (day)`. Run `vendor/bin/phpunit --filter testTheColumnsOfAStarAreInTheOrderOfSqlite` in a disposable process for this check.

The ARM64 job builds the same SQLite release as PHP-WASM, 3.51.0, with column metadata and FTS5. It sets the library search path for both PDO SQLite and the accelerator, checks the version on a live connection, then runs the full portable and accelerated suites. The initial system-library result remains a failure. No installed system library is changed. Debian ARM64 with SQLite 3.46.1 passed all 2,575 tests with the extension.
