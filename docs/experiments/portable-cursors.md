# Portable result streaming experiment

## Buffering path

`Engine::query()` calls `Result::read()`, which calls `PDOStatement::fetchAll()` before the result reaches either adapter. `Doctrine\Dbal2\Statement` then copies the rows into its own array. `Mysqli\Connection` also converts and copies every row. The WordPress translator returns a statement for ordinary translated SELECT queries; its underlying PDO SQLite statement can be read directly. Metadata lookup happens before fetching rows.

`Engine::cursor()` keeps that PDO SQLite statement and reads one row per `fetch()` call. It accepts one SELECT statement. The caller must close a partially consumed cursor, either with `close()` or by exhausting iteration. `Doctrine\Dbal2\Connection::setAttribute(1000, false)` enables this path for SELECT queries, matching the numeric value of `PDO::MYSQL_ATTR_USE_BUFFERED_QUERY`. Other statements remain buffered. The existing `Engine::query()` and default Doctrine behavior remain buffered.

No second connection, pagination or query replay is involved. Both direct and translated SELECT statements share the same PDO connection. The portable mysqli adapter still buffers results. A SELECT handled without a PDO statement, such as a canned answer, reports an unsupported streaming operation. Random access and a final row count are unavailable while streaming.

## Reproduce

Build an installed copy with `bin/build-dist.sh <directory>` and use the same PHP version for all comparisons. Run each mode in a separate process, alternate the order and compare output digests:

```sh
php tests/stream/bench.php <directory> buffered 20000 1024
php tests/stream/bench.php <directory> cursor 20000 1024
php tests/stream/bench.php <directory> pdo 20000 1024
```

The optional EasyAdmin probe calls the actual `DatabaseBackup::exportTableData()` method from a separately provided EasyAdmin 3.4.55 checkout. It writes output chunks to an incremental hash instead of retaining the export:

```sh
php tests/stream/easyadmin.php <directory> <Omeka S directory> <EasyAdmin DatabaseBackup.php> 20000
```

EasyAdmin refers to `PDO::MYSQL_ATTR_USE_BUFFERED_QUERY` directly, so that probe needs `pdo_mysql` loaded even though the library's cursor and Doctrine adapter need only PDO SQLite. A PHP-WASM runtime without that constant needs a small application integration change. This probe tests the table writer. It does not validate archive creation, restoration or a reopened Omeka installation.

`extraPeakPhpBytes` measures Zend allocations after the data is loaded. It excludes the SQLite heap, process RSS, WebAssembly linear memory and any final export sink. SQLite may materialize ORDER BY and other operations internally. No fixed total-memory ceiling is claimed.
