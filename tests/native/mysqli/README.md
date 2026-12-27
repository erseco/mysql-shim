# An isolated mysqli frontend for the PHP SQLite engine

**Research only.** This module tests whether applications can use their original
MySQL drivers. It must run in a disposable PHP runtime **without** the official
mysqli extension. No files here are loaded by Composer or copied into the
library distribution. Nothing is installed by the build script.

The prototype keeps the PHP translator and the public `MysqlShim` API. It
registers `mysqli`, `mysqli_result`, `mysqli_stmt`, `mysqli_sql_exception` and
the procedural API in [api.h](api.h). The binary is `mysqli_sqlite.so`. Its
module name is `mysqli` and its version is `0.1.0-sqlite-dev`. The build refuses
a PHP process with mysqli enabled. PHP also rejects duplicate module names.
Never load this build in a shared or production runtime.

## How it works

* `mysqli.c` implements object lifetime, procedural and method dispatch, read-only
  status fields, request-local reporting, bound variable references and result
  conversion. Zend's garbage collector sees all held zvals, including cycles.
  A statement owns its parent link and bound variables. A buffered result owns
  array references and survives connection close. The unbuffered API locks the
  link until exhaustion or release. The PHP engine still buffers those rows.
* [Session.php](Session.php) owns one `Engine` per connected link. It calls
  `Engine::query()` once for each command. Existing direct execution, translation,
  schema changes and transactions all use the same PDO SQLite connection.
  Closing a session rolls back any open transaction. There is no PDO handle
  cast, second SQLite library, network transport or retry of a failed write
  in this frontend.
* Prepared execution retains references in C, consumes `send_long_data()` chunks
  once and binds via the existing scanner and `ParameterBinder` on each execute.
  `execute(array)` replaces earlier bindings. Query text is prepared logically,
  so server-side preparation, syntax errors at prepare time and SQLite statement
  caching are outside the experiment. Ordinary query rows use text conversions.
  Prepared rows expose the PHP engine's numeric types.
* Load the distribution's `autoload.php` and the test `Session.php` explicitly.
  Set `MYSQL_SQLITE_BRIDGE_PATH` to an absolute disposable file path or
  `:memory:` and `MYSQL_SQLITE_BRIDGE_DBNAME` to one exact ASCII alphanumeric
  or underscore name. Only `localhost` and `127.0.0.1`, an empty password, no
  socket, no flags and port 0 or 3306 are accepted. Usernames are ignored.
  SQL cannot select a file path. A test may set `MYSQL_SQLITE_BRIDGE_OPTIONS`
  before connecting. The FacturaScripts installer alone opts into the
  `MYSQL_SQLITE_BRIDGE_INSTALL` constant for a connection without a schema.
  It creates the configured file on the exact `CREATE DATABASE IF NOT EXISTS`
  command and accepts `SHOW TABLES FROM` for that name. Other SQL on that
  connection is rejected.
* Verify `phpversion('mysqli')` and call `mysqli_sqlite_diagnostics($db)` to
  inspect the module, PHP and SQLite versions, PHP integer width and direct,
  translated and canned query counts. A weak reference to the last session
  allows tests to inspect the actual PDO transaction and confirm destruction.

### Limits

This is an application-specific subset. No `mysqli_driver`, persistent or
remote sessions, asynchronous operations, client SSL or compression, alternative
charsets beyond the implemented UTF-8 names, transaction flags, typed field
metadata, `fetch_fields`, iterators, custom fetch classes, `mysqli_execute_query`
or independent statement construction. Unsupported connection options report an
error. Unimplemented APIs are absent. Handle classes are final. The prototype
does not reproduce every internal signature, property, exception or warning.
Escaping assumes MySQL's default backslash mode. Multiple statements require
`multi_query` and run one at a time as the results advance. The compatibility
version `8.4.0-sqlite` describes the emulated target. Only dedicated tests
with the official module use a server.

## Reproduce

Run from the repository root with PHP, curl, unzip and Docker. The official
Debian PHP CLI image supplies PHP headers, `phpize`, a compiler, autoconf, make,
PDO SQLite and mbstring. Use a matching `php-config` with a separate build
directory for each ABI. This example keeps the container offline and builds on
a temporary filesystem. Results are printed as JSON Lines.

```sh
sh bin/build-dist.sh "$PWD/build/native-dist"
docker run --rm -i --cpus=1 --memory=1g --network none --read-only \
  --tmpfs /tmp:exec,size=512m --cap-drop=ALL \
  -v "$PWD/tests:/source/tests:ro" -v "$PWD/build/native-dist:/dist:ro" \
  php:8.4-cli sh -e <<'SH'
cp -R /dist /tmp/library
cp -R /source/tests/native/mysqli /tmp/driver
cd /tmp/driver
TERM=xterm sh build.sh /tmp/build
m=/tmp/build/modules/mysqli_sqlite.so
for opcache in 0 1; do
  php -d extension="$m" -d opcache.enable_cli="$opcache" check.php /tmp/library
done
php -d extension="$m" reference.php /tmp/library
php -d extension="$m" -d memory_limit=768M /source/tests/native/mysqli/corpus.php /tmp/library
for n in 1 2 3; do sh sample.sh "$m" /tmp/library; done
SH
sh tests/native/mysqli/servers.sh
```

`servers.sh` starts fresh MySQL 8.4 and MariaDB 11.8 containers with random
credentials and no published ports. The official PHP client uses the server
container's isolated loopback. Compare the raw `reference.php` output including
JSON types. The numeric checks in that probe cover numerical value only.
`corpus.php` compares the complete repository reference fixtures with the
portable mysqli adapter on a separate database per backend. It verifies
results, column and row counts, status, SQLSTATE, insert IDs, affected rows,
transaction state and route counts. The control is the portable adapter, so
matching SQL errors are recorded and are not evidence of server parity.

### Application checks

The [workflow](../../../.github/workflows/native-mysqli.yml) builds PHP 8.1
through 8.5 variants and exercises the original Moodle 4.5 and FacturaScripts
drivers in clean application archives. It contains exact checkout references,
a verified FacturaScripts ZIP checksum and staging commands. The tests below
assume a separate PHP configuration already loading the module, the PHP
extensions in that workflow and GNU tar. Use a fresh, writable temporary
directory for each run. Keep archives and generated credentials private.

```sh
lab=$(mktemp -d)
src="$PWD/tests/native/mysqli"
dist="$PWD/build/native-dist"
git -C "$MOODLE_45" archive -o "$lab/moodle45.tar" HEAD
sh "$src/moodle.sh" mysqli "$lab/moodle45.tar" - "$dist"

# For Moodle 5.3, install its locked Composer dependencies in a clean checkout.
git -C "$MOODLE_53" archive -o "$lab/moodle53.tar" HEAD
composer --working-dir="$MOODLE_53" install --no-dev --prefer-dist
tar cf "$lab/vendor.tar" -C "$MOODLE_53" vendor
sh "$src/moodle.sh" mysqli "$lab/moodle53.tar" "$lab/vendor.tar" "$dist"

# FS_RELEASE is the clean, extracted facturascripts/ directory.
umask 077
tar cf "$lab/release.tar" -C "$FS_RELEASE" .
node "$src/wizard.mjs" "$FS_PLAYGROUND" > "$lab/wizard.php"
sh "$src/facturascripts.sh" "$lab/release.tar" "$dist" "$lab/wizard.php"

# From the host with Docker, use absolute paths. Only synthetic, trusted inputs.
sh "$src/ledger.sh" "$lab/release.tar" "$lab/wizard.php"
```

For the portable Moodle comparison disable both mysqli modules, use the same
command with backend `portable` and supply the Playground's
`mysqli_sqlite_moodle_database.php` as the last argument. For the separate
mysqlnd experiment use backend `mysqlnd` with its own `Session.php` as the last
argument. The FacturaScripts script detects the plugin and accepts its session
file as a fourth argument. `application.php` is a smaller driver-only probe,
invoked as `php application.php DIST moodle PUBLIC_ROOT` or
`php application.php DIST facturascripts FS_RELEASE`, optionally followed by
the mysqlnd session path. None of these probes substitutes for browser testing.

## Measurements

[Raw samples](results/micro.jsonl) cover the portable `MysqlShim\Mysqli\Connection`
and the experimental module over the same base at
`8cd30a2c1415c005b3d67a41f31b0a7ffb540a7c` with WordPress SQLite integration
3.2.1 and this repository's patches. [Verification data](results/verification.json)
includes source fingerprints, exact application pins, route counts, PHP and SQLite
versions and the raw reference-server responses. A second corpus run uses the
subsequent main commit with the full-text, CONCAT and statistics changes.

Apple M5 host with 24 GiB RAM. Docker Linux aarch64, one CPU, 1 GiB limit for
the microbenchmark, PHP CLI 8.4.29 NTS, SQLite 3.46.1, GCC 14.2.0 `-O2`,
OPcache CLI disabled. Code and data were staged on tmpfs, with a separate
`:memory:` database per driver, SQLite's memory journal and identical settings.
No coverage or debug instrumentation. The host was shared. These values
characterize a prototype and do not support small percentage claims.

Three invocations of `sample.sh` each run ten fresh PHP processes per driver
in ABBA order. Cold times start at script entry, excluding PHP startup and
module initialization. Each invocation also runs one paired warm process with
both connections alive, two warm-up rounds and 30 measured rounds per test.
Driver order alternates by round. Garbage collection runs before timing.
Each operation consumes and checks its result. The test verifies the final row
count and amount checksum. Each database has 1,000 rows with multilingual
labels. The transaction inserts, deletes and rolls back. The portable adapter
has no corresponding native-style prepared API.

Pooled wall time in microseconds per operation, median / nearest-rank p95.
Cold columns each use 30 samples and warm columns each use 90 batches per
driver. CPU samples and individual process summaries are in the raw JSON.

| Operation | Portable PHP | Experimental mysqli |
| --- | ---: | ---: |
| Load autoloader and test session, cold | 71.12 / 115.08 | 344.81 / 495.79 |
| Open, cold | 4,918.69 / 7,447.50 | 4,900.96 / 10,912.21 |
| First `SELECT 1` | 3,212.35 / 4,998.50 | 3,097.37 / 5,410.50 |
| Primary key, 100 per batch | 40.59 / 68.61 | 42.95 / 85.55 |
| Fetch 1,000 rows, 5 per batch | 1,083.98 / 1,863.69 | 762.05 / 1,441.62 |
| Update, 100 per batch | 136.51 / 274.25 | 132.63 / 203.07 |
| Transaction, 20 per batch | 924.49 / 1,890.27 | 922.10 / 1,629.63 |
| Bound primary key, 100 per batch | N/A | 43.87 / 89.90 |

Median elapsed time fell 29.7% when fetching all 1,000 rows and rose 5.8%
for a single row. The three fetch medians were 1,121 / 973 / 1,186 µs
versus 772 / 731 / 828 µs. A paired PHP process peaked at 12 MiB of PHP
memory and up to 36,408 KiB RSS. Each cold script reported 2 MiB of PHP
memory. The two drivers share the same query engine, which limits the benefit
of native row conversion when execution or translation dominates.

### Correctness

* **PASS** across 11 Linux arm64 CLI builds covering PHP 8.1–8.5 on Debian
  and Alpine (musl), plus PHP 8.4 ZTS. The matrix tests compilation, module
  identity, both API styles, reference bindings, binary chunks, failure paths,
  transactions, persistence and garbage collection. PHP 8.4 passed UBSan and
  Clang static analysis. Valgrind 3.24.0 with `USE_ZEND_ALLOC=0` and
  `php -n -d pcre.jit=0` reported zero errors and zero definitely, indirectly
  or possibly lost bytes on `check.php`. The final run, including attempted
  re-entry through a duplicate-key error handler, freed all 187,133 allocations.
  A prior run had five reachable blocks totaling 1,810 bytes. PHP 8.4 also
  passed with CLI OPcache verified both on and off. No local FPM, ASan,
  Windows, macOS or x86_64 claim for this module.
* **PASS** against the PHP adapter over 88 fixture groups, 24,492 statements
  and 66 matching SQL errors. The same check passed on
  `3c08a10e6c434af2dc368ac6776fbc926cb02e3d` across 100 groups, 24,735
  statements and 73 matching errors.
* **PASS** against MySQL 8.4.13 and MariaDB 11.8.10 for the synthetic
  savepoint, rollback, duplicate key (1062, SQLSTATE 23000), insert ID,
  rebinding and binary checks. **FAIL** for exact `DECIMAL(12,2)` semantics.
  The text protocol returns `"10.5"` instead of `"10.50"`. Prepared results
  expose `19.99` as a float instead of the server string `"19.99"`. The
  engine already loses decimal scale. The prototype also lacks the metadata
  needed to restore the prepared type. Converting all floats to strings or
  adding zeros indiscriminately would change other types.

### Actual application checks

**PASS** in separate, offline Docker containers on Linux arm64 with a temporary
filesystem, one CPU, a 2 GiB limit and the same WAL / NORMAL settings. Each
installation and each exercise is a single CLI observation on a shared host.
The application records cover PHP code after script entry. They exclude
network transfer, HTTP, browser rendering and PHP process startup. A repeat
in a new process checks committed state. No application speedup can be inferred
from these observations.

Moodle installed fresh schemas. The exercise authenticated the administrator,
created a student and course, enrolled the student, added a page, stored a
file, recorded a manual grade of 87.5 and checked a Unicode LIKE query. It
created a short-answer question via the question bank, submitted an attempt
as the student and confirmed the grade of 100 again after reopening. The
original `mysqli_native_moodle_database` ran without the 194-line Playground
database subclass. The control explicitly loaded that subclass. The module
requires the lab configuration and the PHP session class in both Moodle
versions. This exercise leaves all browser-specific changes out of scope.

| Moodle | Tables | CLI install (s) | Boot (ms) | Admin auth (ms) | Entire exercise (ms) | Reopen (ms) | Exercise peak PHP (MiB) |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| 4.5.17+ PHP 8.3.38 portable | 494 | 90 | 977.8 | 80.5 | 1,559.0 | 345.6 | 58.5 |
| 4.5.17+ PHP 8.3.38 native | 494 | 79 | 717.3 | 54.4 | 1,100.2 | 239.6 | 56.5 |
| 5.3.2+ PHP 8.4.29 native | 499 | 91 | 1,329.2 | 75.6 | 2,099.1 | 407.9 | 60.5 |

The first FacturaScripts 2026.85 fixture ran its original `MysqlEngine`, unattended installer
(699 ms), existing Playground wizard with a local filesystem mount (3,704 ms),
fixture creation and checks (1,402 ms) and reopening (351 ms) on PHP 8.4.29.
The exercise initialized the company, warehouse and chart of accounts,
then saved a customer, supplier, product and sales and purchase invoices.
It verified 47 tables and checked each document in cents after a separate
process reopened the database. Net 1,999 + VAT 420 = 2,419 and the debit
and credit totals were each 2,419. These examples exercise rounding. They
do not establish general decimal equivalence. The 202-line Playground
mysqli polyfill was omitted. The original engine already works through
that polyfill, so this is not an upstream source patch removal.
The expanded fixture now checks three product references that differ in leading
zeroes, a 10% discount, three VAT rates, a separate purchase and a full credit
note. It runs the original application models, including reversal and posting,
and checks every debit and credit per account both immediately and in a new PHP
process. The pinned control uses the official driver in a disposable network
namespace shared only with the temporary server. No database port is published.

**PASS** on MySQL 8.4.13, MariaDB 11.8.10, the replacement on its original
base and both the replacement and the [mysqlnd plugin](https://github.com/erseco/mysql-shim/pull/38)
on [optimized PHP](https://github.com/erseco/mysql-shim/pull/33).
[Posting details](results/ledger.json) use integer cents. The control checks
financial values at posting precision. Field types and unrounded binary
floating-point values may still differ.

| Document | Net | VAT | Total |
| --- | ---: | ---: | ---: |
| Sale | 9,228 | 1,526 | 10,754 |
| Purchase | 1,999 | 420 | 2,419 |
| Credit | −9,228 | −1,526 | −10,754 |

Upgrade, plugin and MultiCompany flows remain **NOT TESTED** here.

### Cost and recommendation

There are 1,248 maintained C/header lines and 170 runtime PHP lines in the
prototype. The probes add 1,032 PHP lines, 132 shell lines and 14 JavaScript
lines including build scripts. Counts include comments and blank lines,
exclude this document, the six-line configure fragment, CI and raw evidence.
The PHP 8.4 arm64 build took 5.001 seconds for phpize, configure and make.
The shared object measured 78,472 bytes or 21,197 bytes with `gzip -9 -n`.
A build is needed for every PHP module ABI, threading model and target.
PHP core changes, maintained changes in application sources and extra linked
database engines are all zero. There are five additional PHP CI jobs.
Rebuild time and GitHub runner wall time are separate measures.

**Retain as a draft experiment.** The original drivers work on these fixtures,
and converting many rows in C saves time. A faster single-row or transaction
path was not demonstrated. Giving up coexistence with official mysqli and
maintaining another large API surface is difficult to justify for these
workflows. Keep the portable adapters as the default. Reconsider a replacement
only if exact decimal and metadata semantics can be delivered, an application
depends on extension identity, and repeated end-to-end trials demonstrate
enough benefit to carry a separate build matrix.
