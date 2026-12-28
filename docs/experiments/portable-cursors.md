# Portable result streaming

## Decision and scope

Keep the existing buffered API as the default. Use one forward-only cursor for a consumer that explicitly requests incremental reads. The portable path adds 233 net lines under `src/` over [the integrated baseline](https://github.com/erseco/mysql-shim/commit/5206cc70f68469a26dfb3e27e752ac932615236f). It needs PDO SQLite and the existing translator. It adds no native module, PHP ABI dependency or translator patch.

```php
$cursor = $engine->cursor($sql);
try {
    while (($row = $cursor->fetch()) !== false) {
        consume($row);
    }
} finally {
    $cursor->close();
}
```

`Cursor` exposes the same ordered column names and computed flags as `Result`. Fetches return numeric rows. Ordinary `foreach ($cursor as $row)` closes on exhaustion, exception or break. Call `close()` explicitly when keeping a reference to a suspended iterator. Closing twice is safe.

### Where rows live

* `Engine::query()` asks `Result::read()` for column metadata and all rows via `PDOStatement::fetchAll(PDO::FETCH_NUM)`. The DBAL statement retains that array through PHP copy-on-write. Its own `fetchAll()` builds an output array. The mysqli adapter converts every row into a second representation for its buffered result.
* `Engine::cursor()` takes a single SELECT. For ordinary translated SELECTs the existing `Result::read()` code unwraps the WordPress statement to reach the original PDO statement. Both direct and translated paths return that statement in a cursor before `fetchAll()`. The cursor owns the handle and fetches one row at a time on the same connection and transaction.
* For a direct cursor SQLite can reject a statement during preparation, such as a non-aggregate `HAVING`. The engine can still translate it then. After execution starts a callback may already have run. The engine propagates execution errors and avoids trying direct reads when recovering column names might require replay. Learning a missing collation is covered by a row-visit test.
* The translator prepares and executes in one call. A function can raise a missing-collation error from a nested query after execution starts. Replaying the outer SELECT in that case called a function three times for two rows. Translated cursors now resolve collations up front and propagate the first failure. They read table definitions one at a time on the first translated cursor after a schema change. A prepare-only comparison preserves a comparator supplied by the caller.
* DBAL 2 accepts `setAttribute(1000, false)` on the wrapped connection for single SELECTs, including its emulated prepares. `1000` is the numeric MySQL buffering option when the MySQL constant is unavailable. The adapter returns zero for streaming `rowCount()` and rejects seeking. Use `closeCursor()` or `free()` on a partially consumed statement. Explicit `fetchAll()` still requests the remaining rows as an array.
* Multi-statement DBAL calls, writes and ordinary buffered requests retain their existing handling. Explicit engine cursors reject writes, multiple statements and answers without a streamable statement, including cached metadata and `LAST_INSERT_ID()`. The portable mysqli adapter remains buffered even for `USE_RESULT`. It does not expose `mysqli_use_result()` semantics.

## Correctness

The [initial parity check](https://github.com/erseco/mysql-shim/commit/0fe6ebcf39f651e34b1922416eadb532dd401e97) and the regression run after guarding translated cursors used the pinned WordPress 3.2.1 translator. Each route executed the same 1,964 reference statements on a buffered database and a separate disposable database using cursors for SELECT. The comparison includes column names, computed flags, typed rows, writes and errors.

| Route | Direct reads | Translated reads | Matching SELECT errors | Explicitly unsupported | Differences among supported queries |
| --- | ---: | ---: | ---: | ---: | ---: |
| Normal dispatch | 725 | 683 | 7 | 17 | 0 |
| Forced translator | 0 | 1,408 | 7 | 17 | 0 |

The 17 unsupported queries are 12 insert-ID requests and five information-schema reads. The cursor preserves the buffered adapter's existing DECIMAL behavior. A separate DBAL comparison with real MySQL 8.4.13 and MariaDB 11.8.10 returned `10.25` and `-2.5` as floats in the shim, where PDO MySQL returned strings `'10.25'` and `'-2.50'`. Switching buffering modes did not change this difference.

```sh
sh bin/build-dist.sh .cache/cursor
php tests/stream/cursor-parity.php .cache/cursor
npm install --ignore-scripts --no-save --no-package-lock @php-wasm/node@3.1.72 @php-wasm/universal@3.1.72
VERIFY=1 PASSES=2 node tests/stream/matrix.mjs cli .cache/cursor 513 128
VERIFY=1 PASSES=2 node tests/stream/matrix.mjs 8.3 .cache/cursor 513 128
```

Verification mode checks row counts, order, exact typed SHA-256 digests, direct and translated statement counts and the selected module. It omits performance results. The CLI and Node runs with [#44](https://github.com/erseco/mysql-shim/pull/44) included eight modes and produced one matching digest for all 32 exports.

## Reproducing the memory comparison

Run on an idle host. Each round starts a fresh process for every mode. The controller reverses each pair and rotates the starting position. `PASSES` controls consecutive exports on the same connection. Keep those observations together when comparing rounds. Set `BASELINE` to a clean installed copy built from `5206cc7` to use that code for the buffered arm. Otherwise all portable arms use the indicated installation.

```sh
PASSES=3 node tests/stream/matrix.mjs cli .cache/cursor 20000 1024 10 > .cache/native.jsonl
PASSES=3 node tests/stream/matrix.mjs 8.3 .cache/cursor 20000 1024 10 > .cache/wasm.jsonl
```

`MODES` can restrict the default list of `buffered,cursor,generator,batch,translated,pdo`. The batch consumes up to 64 rows from the same cursor. The generator is the cursor's iterator. Every arm consumes the same `SELECT *` over a disposable in-memory table in a single pass and hashes each serialized row. The harness asserts increasing integer IDs because the #44 query shape does not allow an ORDER BY. A warm-up loads metadata before the measured export. Both runtimes disable OPcache for the comparison.

To include #44, use a PHP build with mysqlnd, mysqli and pdo_mysql and an isolated checkout of [the exact experiment](https://github.com/erseco/mysql-shim/commit/3a2e169b619c7127789a6ee3a5dbc747a7d5348e) at `$LAB`. Point `$BASELINE` at the integrated baseline installation. The copy and module targets must be fresh. The stock Node 8.3 runtime in the pinned package already provides the MySQL frontend modules. Pass only the JSPI bridge manifest from the [experimental WASM build](https://github.com/erseco/mysql-shim/pull/42) with #44's plugin.

```sh
n="$LAB/tests/native/mysqlnd"
sh "$n/build.sh" "$PWD/.cache/module"
cp -R "$BASELINE" .cache/mysqlnd
patch -d .cache/mysqlnd -p1 --fuzz=0 < "$n/cursor.patch"
export BASELINE PASSES=3
node tests/stream/matrix.mjs cli .cache/cursor 20000 1024 10 .cache/mysqlnd "$n/Session.php" .cache/module/modules/mysqlnd_bridge.so
node tests/stream/matrix.mjs 8.3 .cache/cursor 20000 1024 10 .cache/mysqlnd "$n/Session.php" "$MANIFEST"
```

`mysqlnd` must report one pull per row plus EOF. `mysqlnd-buffered` must report none. The backend verifies the sentinel host, disposable database and bridge module. A successful portable fallback cannot qualify.

`extraPeakPhpBytes` measures the increase in live Zend peak after loading the fixture, available from PHP 8.2. `extraAllocatedPhpBytes` counts additional allocator pages. Process peak RSS includes fixture creation and the runtime. Node records the linear memory size before and after the export and host CPU between those markers. The digest sink keeps no result set or SQL output in JavaScript. These metrics do not isolate SQLite's own heap. Sorts and temporary tables can still use memory proportional to the data.

## EasyAdmin

Use [Omeka S 4.3.0](https://github.com/omeka/omeka-s/releases/tag/v4.3.0), [Common 3.4.98](https://github.com/Daniel-KM/Omeka-S-module-Common/releases/tag/3.4.98) and [EasyAdmin 3.4.55](https://github.com/Daniel-KM/Omeka-S-module-EasyAdmin/releases/tag/3.4.55). EasyAdmin refers directly to `PDO::MYSQL_ATTR_USE_BUFFERED_QUERY`. Its unchanged PHP code needs pdo_mysql for the constant even when using the portable driver.

```sh
# $OMEKA is the extracted release root. $BACKUP is EasyAdmin/src/Job/DatabaseBackup.php.
php tests/stream/easyadmin.php .cache/cursor "$OMEKA" "$BACKUP" 20000
node tests/stream/wasm.mjs 8.3 "$PWD/.cache/cursor" easyadmin 20000 "$OMEKA" "$BACKUP" cursor
php tests/stream/easyadmin.php .cache/cursor "$OMEKA" "$BACKUP" restore
node tests/stream/wasm.mjs 8.3 "$PWD/.cache/cursor" easyadmin restore "$OMEKA" "$BACKUP" cursor
sh tests/stream/omeka.sh .cache/cursor "$OMEKA_ZIP" "$COMMON_ZIP" "$EASYADMIN_ZIP"
```

* The table writer uses the actual `exportTableData()`, verifies the active buffering setting, checks the INSERT header, IDs and values, and discards output after hashing. For a baseline, supply its installed copy and specify `buffered` as the last argument. EasyAdmin itself accumulates up to 500 SQL tuples. The 503-row correctness fixture wrote 520,229 bytes, including a largest chunk of 516,892 bytes, with matching digests on CLI and Node.
* `restore` interrupts a 501-row export after the first batch and verifies immediate table reuse. It then invokes EasyAdmin's PHP gzip writer on two synthetic tables, replays the generated SQL into a fresh file, reopens it and verifies hashes and foreign keys. This passed on PHP 8.4.29 CLI with SQLite 3.55.0 and PHP-WASM 8.3.37 with SQLite 3.51.0. The sample includes multilingual text, a 64 KiB field, binary bytes and NULL.
* `omeka.sh` verifies all three archive checksums, installs a disposable Omeka site, activates both modules, creates a multilingual item with HTML media and calls the real `DatabaseBackup::perform()` job with default options and mysqldump off PATH. A separate process restores only that generated SQL. A fresh application request reauthenticates and reads the item and related media. On native PHP 8.4.29 this passed with 106 restore statements, 31 tables, 48 foreign-key columns and identical typed content for 411 rows across 28 tables. EasyAdmin excludes the contents of the three remaining tables.

The restore probes use a fixture-only SQL reader. They do not establish support for arbitrary dumps, stored routines, external media files, EasyAdmin's UI, or a full installed-site restore in a browser.
