# Experimental PDO driver for the SQLite bridge

Keep this as an opt-in compatibility experiment. The main reason to build it is an application that insists on PDO MySQL or checks for its PHP extension. Directing calls through Zend and back to the existing PHP engine adds work. The measurements below do not establish an application speedup.

Everything lives under `tests/` and is excluded from distribution. No PHP core patch, extra SQLite library, Composer change or production setting is required. There is deliberately no default DSN mapping.

## Boundaries

| Build | PDO name | PHP extension | Scope |
| --- | --- | --- | --- |
| Default | `mysql_sqlite:` | `pdo_mysql_sqlite` | Can coexist with standard `pdo_mysql` and `pdo_sqlite` |
| `--enable-mysql-replacement` | `mysql:` | `pdo_mysql` version `0.1.0-dev` | Disposable process **without** the official `pdo_mysql` |

Both produce a file named `pdo_mysql_sqlite.so`. Never enable the second build in a shared PHP configuration. It deliberately takes over the extension check, class name and driver prefix. PHP rejects duplicate extension names. The isolated CI job checks for a missing stock driver *before* loading this binary. The tests verify both the version and PDO registration.

* The C module registers PDO connection and statement methods, reports errors through PDO and lets PDO perform fetch-mode conversion. `Session.php` opens a single `MysqlShim\Engine` on the configured SQLite file. The same Engine runs direct and translated SQL, transaction commands and savepoints. No undocumented `pdo_sqlite` layout is accessed. A reentrant execution on that connection fails. There is no second attempt in the driver after any execution.
* `Session::run` accepts `true` for `exec`, `false` for a simple query, or a list of typed parameters from PDO. The driver copies the current parameter values on every execution, including by-reference bindings. Binding uses the same scanner and literal conversion as the portable bridge and rejects missing, extra and mixed parameters. PDO's generic placeholder parser disagreed on question marks inside backticks and MySQL hash comments. Prepared SQL here is emulated. There is no native statement cache.
* A statement owns one buffered immutable `Result`. Its row and column pointers borrow that object's arrays. A fetch copies the selected value with Zend reference counting. Re-execution and cursor close release the previous result. The driver exposes the session to Zend's cycle collector. The test-only attributes `10000` (counters) and `10001` (actual SQLite PDO) let the suite validate path, PRAGMAs and transaction visibility. Changing connection state through the latter is unsupported.
* Omeka S CLI in the Alpine image sets [PDO::ATTR_TIMEOUT](https://www.php.net/manual/en/pdo.setattribute.php). The local driver delegates nonnegative integer seconds to the existing SQLite handle, whose [busy timeout](https://sqlite.org/c3ref/busy_timeout.html) limits lock waits. Zero disables waiting. Values above 2,147,483 seconds cannot safely convert to signed 32-bit milliseconds and fail with IM001. MySQL applies this option to a network connection. There is no network connection here.
* The isolated build exposes `MYSQL_ATTR_USE_BUFFERED_QUERY`, `MYSQL_ATTR_INIT_COMMAND` and their short aliases on `Pdo\Mysql` for PHP 8.4+. `PDO::connect()` returns that class. It is a subset. Methods such as `getWarningCount()`, other mysqlnd-specific constants, native prepares, scrollable or unbuffered cursors, multiple result sets and persistent connections are outside its scope. The 8.5 legacy constant deprecation notices are not replicated. Field metadata includes names, with no reliable MySQL flags, lengths or native field types. `exec` can split multiple statements. A failed statement stops the batch without replay.
* `PDO::lastInsertId()` follows the observed MySQL and MariaDB reset on SELECT, UPDATE and COMMIT. A failed INSERT retains the previous successful ID. `SELECT LAST_INSERT_ID()` is separate. The existing PHP Doctrine adapter retains its most recent nonzero ID. The underlying SQLite engine still counts matched rows on a no-op UPDATE and may reuse an ID rolled back by a transaction. The real servers returned zero changed rows for the no-op and left a gap in auto-increment IDs. These differences predate this driver.

## Build and verify

Use PHP CLI 8.1–8.5 with matching `phpize`, `php-config`, development headers, a C compiler, autoconf, make, PDO, PDO SQLite and mbstring. Run the scripts from the checkout root. Install development dependencies once with `composer install`. An alternative for the functional checks is to build the installable distribution with `sh bin/build-dist.sh "$target"`, copy `tests/` into it as in the workflow and run the checks there.

```sh
p=tests/native/pdo
out=$(mktemp -d)
export CFLAGS='-O2 -Wall -Wextra -Werror -Wno-unused-parameter'
sh "$p/build.sh" "$out/distinct"
distinct="$out/distinct/modules/pdo_mysql_sqlite.so"
php -d extension="$distinct" "$p/check.php" mysql_sqlite
php -d extension="$distinct" "$p/corpus.php" mysql_sqlite
```

For the **isolated runtime** use the same PHP version for the compiler and CLI.

```sh
php -r 'if (extension_loaded("pdo_mysql")) throw new Exception("Use a separate PHP process without pdo_mysql");'
sh "$p/build.sh" "$out/replacement" --enable-mysql-replacement
replacement="$out/replacement/modules/pdo_mysql_sqlite.so"
php -d extension="$replacement" "$p/check.php" mysql
php -d opcache.enable_cli=1 -d extension="$replacement" "$p/check.php" mysql
php -d extension="$replacement" "$p/corpus.php" mysql
```

The following uses a disposable database in the distinct build.

```sh
MYSQL_SQLITE_BRIDGE_DBNAME=omeka MYSQL_SQLITE_BRIDGE_PATH=:memory: \
  php -d extension="$distinct" -r '
    require "tests/native/pdo/bootstrap.php";
    $pdo = new PDO("mysql_sqlite:host=localhost;dbname=omeka", "root", "");
    var_dump($pdo->query("SELECT DATABASE()")->fetchColumn(), $pdo->getAttribute(10000));
  '
```

The explicit session bootstrap is mandatory. `MYSQL_SQLITE_BRIDGE_PATH` must be `:memory:` or an absolute path. Use only a temporary file you control. The DSN must contain exactly the configured alphanumeric/underscore database and `localhost` or `127.0.0.1`. The optional port is 3306 and the only accepted charsets are `utf8` and `utf8mb4`. Unknown fields, duplicates, custom sockets, remote hosts and nonempty passwords are rejected. There is no network connection or authentication.

## Official Omeka S

The first Alpine CLI install stopped with IM001 on PDO attribute 2. A constructor regression reproduced it in the distinct driver on macOS. The new test reads back the timeout via the same SQLite connection after construction and after a setter, then checks that rejected changes leave the previous value intact. Omeka S 4.3.0 installed and reopened in separate containers on Alpine PHP 8.4.29 and SQLite 3.54.1 with both the #33 and #41 PHP implementations. Each check used the original Doctrine connection, WAL, FULL synchronization and one synthetic administrator.

Use an isolated PHP 8.4 build with the extension above plus curl, DOM, fileinfo and the usual Omeka extensions. Install the ImageMagick command-line tools for the media upload. The default thumbnailer checks the executable even for a text file. Use a fresh release with no local data, modules or settings. The script copies the release into a new temporary directory and runs only on loopback with a generated synthetic administrator password.

```sh
curl -fsSL https://github.com/omeka/omeka-s/releases/download/v4.3.0/omeka-s-4.3.0.zip -o "$out/omeka.zip"
echo "b2412ba666acd5de9f6e85508878dfc819e4c202d986b16ea1ca0f8de09a2815  $out/omeka.zip" | sha256sum --check
unzip -q "$out/omeka.zip" -d "$out"
sh "$p/omeka.sh" "$replacement" "$out/omeka-s" portable
sh "$p/omeka.sh" "$replacement" "$out/omeka-s" replacement
sh "$p/addons.sh" "$out/addons"
sh "$p/omeka.sh" "$replacement" "$out/omeka-s" replacement "$out/addons"
```

The portable control uses `MysqlShim\Doctrine\Dbal2\Driver` with `driverClass` and `path` in `database.ini`. It loads the same experimental module to hold the PHP runtime constant and satisfy extension checks. The replacement uses the release's original `Omeka\Service\ConnectionFactory`, `pdo_mysql` and Doctrine PDO connection. It removes both bridge-specific connection keys. It requires its own PHP build, preload and path mapping. Both controls use file-backed WAL/NORMAL, foreign keys enabled and MySQL 8.4 emulation. The CLI harness checks the active frontend and underlying SQLite path, journal and synchronous mode on every phase. The system information request checks the live HTTP client identity.

* PASS on Omeka S 4.3.0 with both backends and zero application source edits. CLI installation ran 415 direct and 51 translated queries. A fresh process signed in, created an item set, site, page and item, edited a multilingual title, checked templates and vocabularies and ran full-text and Greek searches (47 direct, 15 translated). Reopening in a third process repeated the read checks (9 direct, 1 translated).
* PASS for real HTTP login with a CSRF token and cookies, admin dashboard, system information, public page, REST reads, multipart text-file upload and subsequent item browsing through PHP's built-in server. These times cover loopback HTTP and application processing. Browser rendering and PHP-FPM are separate tests.
* PASS for an additional installation with Common 3.4.98, EasyAdmin 3.4.55, Mapping 2.4.2 and Foundation 1.5.4. The test installs and activates the modules in separate processes, checks the EasyAdmin route and Foundation script, and writes and reopens a geographic point. Mapping's bundled LongitudeOne dependency logs a PHP 8.4 implicit-nullability deprecation. These checks do not cover spatial indexes, arbitrary GIS functions, EasyAdmin backups or the entire module catalog.
* An optional `mysqlnd` mode accepts the sibling experiment's binary and an absolute `MYSQLND_SESSION` path in a stock mysqlnd + PDO MySQL runtime. Use a distribution containing `translator/load.php`. It uses `bridge.invalid` and checks `mysqlnd_bridge`, the live session and server string. There is no dependency on that experiment for the two PDO controls.

## Build and compatibility results

The baseline is `erseco/mysql-shim` at `8cd30a2c1415c005b3d67a41f31b0a7ffb540a7c` with the patched 3.2.1 translator. The standalone WordPress control used an unmodified 3.2.1 release. PHP source references are branch snapshots used for the ABI review, independent of the installed binary builds.

| PHP CLI | php-src snapshot | PDO driver API | Debian SQLite | Alpine SQLite |
| --- | --- | --- | --- | --- |
| 8.1.34 | [6f82565](https://github.com/php/php-src/tree/6f82565f12630ba320c52c96e28160189b15ecbf/ext/pdo) | 20170320 | 3.40.1 | 3.48.0 |
| 8.2.37 | [31ada8f](https://github.com/php/php-src/tree/31ada8f8a428c67a96d2314c3eb6b1cd500ae46d/ext/pdo) | 20170320 | 3.40.1 | 3.54.1 |
| 8.3.38 | [2f1ee98](https://github.com/php/php-src/tree/2f1ee983ed44f18f92d1aa570bb37ee6813f1060/ext/pdo) | 20170320 | 3.46.1 | 3.54.1 |
| 8.4.29 | [3cd8faf](https://github.com/php/php-src/tree/3cd8faf10048afcc923239fb2c576811f187ffdc/ext/pdo) | 20240423 | 3.46.1 | 3.54.1 |
| 8.5.14 | [6703fcc](https://github.com/php/php-src/tree/6703fcc385295cc865ec4f0e528ff4b6fbf71391/ext/pdo) | 20240423 | 3.46.1 | 3.54.1 |

* PASS on Linux arm64 NTS Docker images in an Apple Silicon VM. Both names built with warnings as errors, CLI OPcache off/on. Each mysql replacement ran the reference corpus. Debian used GCC 12.2 on bookworm or 14.2 on trixie. Alpine used GCC 14.2 or 15.2 with musl. The final statement-attribute tests were added after the initial Debian matrix and run across Alpine. The following runs one isolated Alpine check.

```sh
docker run --rm --cpus=1 -v "$PWD:/src:ro" -w /src php:8.4-cli-alpine sh -ec '
  apk add --no-cache $PHPIZE_DEPS
  sh tests/native/pdo/build.sh /tmp/test --enable-mysql-replacement
  mod=/tmp/test/modules/pdo_mysql_sqlite.so
  php -d extension="$mod" tests/native/pdo/check.php mysql
  php -d extension="$mod" tests/native/pdo/corpus.php mysql'
```

* PASS on native macOS arm64 with PHP 8.3.38 and 8.4.29, SQLite 3.55.0, Apple Clang 21 and the distinct driver alongside the stock driver. The experimental module does not link SQLite. The PHP 8.4 distinct library measured 53,024 bytes (5,915 gzip) on macOS and the Linux arm64 Debian replacement measured 73,160 bytes (8,678 gzip).
* PASS for 24,492 executions per corpus run including setup, scripts and dates. The reference is the existing Engine, **not** a MySQL server. The checks compare typed rows, field names, row counts, insert IDs, transaction state, SQLSTATE, native error number and backend counters. Both paths reported 87 matching errors on SQLite 3.40.1 or 66 on newer builds. An error on both paths is a differential match, not a successful MySQL operation.
* The PHP 8.4 class requires `php_pdo_register_driver_specific_ce` and `pdo_dbh_new`. PHP 8.5 removed `REGISTER_PDO_CLASS_CONST_LONG` from the public header. The prototype uses Zend's constant API on all tested versions. Plan for a binary per PHP ABI, platform, ZTS variant and build mode, doubled if distributing both driver names. The driver adds 488 C lines and the session 132 PHP lines including comments and whitespace. No PHP source edits or extra runtime libraries are required.
* NOT TESTED locally for Windows, ZTS, debug PHP, this driver in PHP-WASM, or production FPM. An Ubuntu x86_64 Actions workflow checks both builds on 8.1–8.5 and uses the original Omeka release on 8.4. There is no timing threshold.

## Memory diagnostics

Clang static analysis and an ASan/UBSan-instrumented module passed the functional check on macOS 8.4.29. The interpreter itself was a release binary. The lifetime test checks that references are collectable once statements and the outer connection are released. On Debian arm64 8.4.29 with Valgrind 3.24, explicit release plus collection recorded zero definitely or indirectly lost bytes. Keeping the translated connection live at forced process shutdown with `USE_ZEND_ALLOC=0` produced a **FAIL** on both portable and driver runs of the same six statements, 20,504 definitely lost and 1,888 indirectly lost bytes each. This is an inherited shutdown issue that still warrants investigation. No leak suppression is used.

```sh
export USE_ZEND_ALLOC=0 ZEND_DONT_UNLOAD_MODULES=1
for action in release retain; do
  valgrind --leak-check=full --show-leak-kinds=definite php -n -d pcre.jit=0 "$p/lifecycle.php" portable "$action"
  valgrind --leak-check=full --show-leak-kinds=definite php -n -d pcre.jit=0 -d extension="$replacement" "$p/lifecycle.php" mysql "$action"
done
unset USE_ZEND_ALLOC ZEND_DONT_UNLOAD_MODULES
```

These commands assume PDO, PDO SQLite and mbstring are built into the interpreter. If loaded as modules, include their extension flags before the replacement.

## Benchmark protocol

Run from the checkout with Composer dependencies, a separate unmodified WordPress translator directory including `load.php`, and the default driver build. Run `servers.sh` in a PHP runtime with **official** `pdo_mysql` and Docker. It creates two disposable, loopback-only containers sequentially with random credentials and temporary tables. Run the application samples in the isolated replacement environment.

```sh
sh "$p/sample.sh" sql "$distinct" "$wordpress_database_dir" > sql.jsonl
for run in 1 2; do sh "$p/servers.sh"; done > servers.jsonl
sh "$p/sample.sh" omeka "$replacement" "$out/omeka-s" > omeka.jsonl
cat sql.jsonl servers.jsonl omeka.jsonl | php "$p/summary.php"
```

The raw data in `results/` use JSON Lines. The summary reports the median, nearest-rank p95, median absolute deviation and reciprocal-of-median statement throughput. The SQL sweep alternates forward and reverse order for ten independent CLI starts per local backend, with OPcache off. Each measures one first connection and ten subsequent connections. Application startup and extension loading happen before these connection timers. Each in-memory database has the same 1,000-row synthetic table. Every batch consumes all rows. One warm-up batch precedes 30 recorded batches per operation. Point reads and prepared reads execute 100 times per batch, ordered 100-row pages 20 times. Every batch checks its final result. Process CPU covers the loop including warm-up and excludes setup. WordPress 3.2.1 raises IM001 for prepare and runs the two supported reads only. The server references are two separate client samples of 30 batches each, including TCP overhead but excluding server CPU. The second run added transaction and row-count assertions after timing. The MySQL median point cost changed from 653 to 3734 µs between runs. These reference times show substantial host scheduling noise. The Doctrine control loads the Composer development autoloader and the distinct driver does not, so script peak memory cannot isolate extension overhead.

### Native SQL results

On an Apple M5, macOS arm64 PHP 8.4.29, SQLite 3.55.0, the host was busy with concurrent experiments (one-minute load averages 27.5 to 37.1 at start and finish). Treat wall times as descriptive samples. The C frontend did not establish a performance advantage. The two comparable CPU totals cover 6,820 reads including warm-up and differ by about 3.4% in favor of the PHP adapter.

| Frontend | Point µs median / p95 | Page µs median / p95 | Prepared µs median / p95 | Client CPU ms |
| --- | ---: | ---: | ---: | ---: |
| PDO SQLite | 4.98 / 82.02 | 37.35 / 441.93 | 1.47 / 22.95 | 41.3 |
| PHP DBAL adapter | 70.42 / 570.61 | 168.51 / 2548.19 | 82.26 / 939.78 | 316.3 |
| Experimental PDO | 76.86 / 582.41 | 165.52 / 2051.49 | 88.40 / 1390.71 | 327.0 |
| WordPress 3.2.1 | 1687 / 10802 | 1672 / 16443 | Unsupported | 1816.0 |
| PDO MySQL 8.4.13 | 2271 / 5394 | 1655 / 6452 | 715 / 3324 | 275.0 |
| PDO MariaDB 11.8.10 | 1626 / 4414 | 1549 / 8385 | 708 / 3004 | 259.6 |

### Omeka application results

The paired sweep used the same Linux arm64 PHP 8.4.29 CLI build, SQLite 3.46.1 and replacement binary for both frontends. It ran in an isolated Debian container limited to one virtual CPU on the same busy host. Each pair alternated order. Both controls completed ten independent installations and 30 subsequent item-list reads. No optional modules were installed in this timing sweep. Values are wall-clock milliseconds unless labeled otherwise.

| Operation | Portable median / p95 | Replacement median / p95 |
| --- | ---: | ---: |
| Initial application bootstrap and connection | 231 / 552 | 196 / 353 |
| Installer including bootstrap | 1005 / 1771 | 1140 / 1729 |
| First item-set write | 60 / 144 | 64 / 130 |
| Exercise including login, writes and searches | 822 / 1475 | 822 / 1314 |
| Reopen, authenticate and verify saved content | 776 / 1218 | 838 / 1590 |
| HTTP login POST | 482 / 912 | 502 / 1319 |
| First admin dashboard | 92 / 192 | 74 / 332 |
| Add item with file upload | 161 / 398 | 216 / 736 |
| Subsequent item-list GET | 91 / 185 | 125 / 296 |
| Combined workflow | 5231 / 6395 | 5786 / 8180 |
| Peak PHP allocation during install, bytes | 27,075,152 | 27,099,144 |

The combined workflow sums the three CLI phases and all 12 timed HTTP requests per installation. It excludes process startup, copying the release, server readiness, fixture parsing by the client and browser rendering. The C frontend's median was 10.6% slower. Median absolute deviations of 823 and 1167 ms exceed the gap, so this run cannot resolve a small effect. Repeat the sweep on an idle host before drawing a timing conclusion. These compatibility gains do not justify replacing the default PHP implementation or building a second PHP-WASM distribution.
