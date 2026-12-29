# 3. Keep the portable engine and stream exports on the original connection

**Accepted on 2026-12-28** by the project owner.

## Context

Moodle, Omeka S and FacturaScripts rely on MySQL syntax and driver behavior. Their
Playgrounds run PHP with SQLite in the browser. The same library must also
work in ordinary PHP. We wanted to reduce time spent translating statements,
use the original application drivers where practical and keep a large export
from filling the PHP heap.

## Decision

Keep one portable PHP engine. Execute compatible statements directly on PDO
SQLite and use the pinned WordPress MySQL-on-SQLite translator when needed.
Keep the portable mysqli and Doctrine adapters. Use the existing value reader
for complete literals in expression lists. An explicit [forward-only
cursor](../experiments/portable-cursors.md) lets the engine and DBAL 2 read a
single SELECT incrementally on the same connection and transaction. Ordinary
queries, mysqli, counts and seeking retain buffered behavior.

## Evidence and alternatives

* [32 matched Chromium rounds per application](https://github.com/erseco/mysql-sqlite-bridge/blob/2435cd690948930dbcdf578c4555b49572e46ce5/tests/native/apps/CONTROLLED.md#chromium-workflows)
  found no clear workflow advantage for mysqlnd. Its paired median savings
  were +0.84% on Moodle, −0.71% on Omeka S and −0.25% on FacturaScripts.
  The intervals all included zero. [SQL replay](https://github.com/erseco/mysql-sqlite-bridge/blob/2435cd690948930dbcdf578c4555b49572e46ce5/tests/native/apps/CONTROLLED.md#sql-replay)
  showed faster execution for some captures, including Moodle on Node.
* Both official clients worked on the in-process plugin. It [bypassed
  396 lines of host adapters](https://github.com/erseco/mysql-sqlite-bridge/blob/2435cd690948930dbcdf578c4555b49572e46ce5/tests/native/apps/COMPARISON.md#what-the-original-drivers-bypass)
  and Omeka's driver override. Snapshot generation and browser fallback
  still require the portable path. No application file was eliminated.
  Direct replacements duplicate driver APIs. The [mysqli prototype](https://github.com/erseco/mysql-sqlite-bridge/blob/4e92e8851bb50c00079a0ac12896aa7d3456e366/tests/native/mysqli/README.md)
  returned different DECIMAL types. The [PDO MySQL prototype](https://github.com/erseco/mysql-sqlite-bridge/blob/a088b8b9a8d747c16548e6cd622a3b2cf161c1f9/tests/native/pdo/README.md)
  ran Omeka but [failed the EasyAdmin export](https://github.com/erseco/mysql-sqlite-bridge/blob/2435cd690948930dbcdf578c4555b49572e46ce5/tests/native/apps/RESULTS.md#easyadmin-export).
* [Dynamic JSPI modules](https://github.com/erseco/mysql-sqlite-bridge/blob/2435cd690948930dbcdf578c4555b49572e46ce5/tests/native/apps/COMPARISON.md#cost-of-the-alternatives)
  with both clients added 97,547 gzip bytes before packaging. The plugin
  changes 16 process-wide mysqlnd methods and depends on PHP internals.
  Stock Safari 26.4 ran portable PHP with Asyncify. Loading the clients
  there required a custom static build in our tests. A second distribution
  would add compiler, ABI and browser checks for every upgrade.
* Optional C scanning, classification, SQLite callbacks and [native Unicode
  weights](https://github.com/erseco/mysql-sqlite-bridge/blob/99fb45996e8ff9fe4529e1040de12d9535f7d376/tests/native/unicode/results.md)
  improved individual operations. The [earlier application trials](https://github.com/erseco/mysql-sqlite-bridge/blob/2435cd690948930dbcdf578c4555b49572e46ce5/tests/native/apps/README.md#paired-results)
  did not demonstrate a repeatable overall gain to justify shipping them.
* [20,000 ordered 1 KiB rows](https://github.com/erseco/mysql-sqlite-bridge/blob/2435cd690948930dbcdf578c4555b49572e46ce5/tests/native/apps/CONTROLLED.md#streaming-and-exports)
  raised peak live Zend allocations by 30,471,552 bytes buffered, 7,224
  direct and 21,984 translated in CLI. The direct cursor delivered 319,000
  rows/s and the historical native cursor 315,000 rows/s with the same digest.
  Delegating to PHP also worked, but still needed native result management.
  SQLite temporary storage and exported files have separate costs.

## Consequences

Keep the differential tests, workload tools, [statement insert-ID fix](https://github.com/erseco/mysql-sqlite-bridge/commit/9e9e8b2eb21dbd1fb4ca0107e0b7ffa6b2bae181)
and [unbound marker protection](https://github.com/erseco/mysql-sqlite-bridge/commit/1b5687288bbd33c0c3a49f6467a002c6f42cc587).
[Known MySQL differences](../known-differences.md)
and application-specific setup remain. [The expression change in #41](https://github.com/erseco/mysql-sqlite-bridge/blob/2435cd690948930dbcdf578c4555b49572e46ce5/tests/native/apps/CONTROLLED.md#where-41-helps)
saved a paired median of 126 ms during FacturaScripts installation, with no
established improvement across complete browser workflows.
[Browser checks](https://github.com/erseco/mysql-sqlite-bridge/blob/2435cd690948930dbcdf578c4555b49572e46ce5/tests/native/apps/CONTROLLED.md#browser-compatibility)
record the Firefox confirmation failures on both builds and verify that
the manufacturer, invoice and credit survived reopening.

Reconsider native code if a new application needs unsupported official driver
behavior, repeated end-to-end measurements show a material gain, or shared
clients would remove substantial maintenance across applications. Recheck
upstream WASM support and total distribution cost at that point.

## Index safety is independent

Switching the PHP case map can invalidate an existing SQLite index even without
a native module. With the same SQLite 3.55.0, PHP 8.3.38 accepted U+1C89 and
U+1C8A as separate keys. On PHP 8.4.29 the index returned one row where a scan
returned two. [The disposable reproduction](https://github.com/erseco/mysql-sqlite-bridge/blob/2435cd690948930dbcdf578c4555b49572e46ce5/tests/collation-index.php)
checks lookup, order, integrity and the collision. Before migrating, test a
copy with the intended comparator and check for collisions without using the
affected index. Resolve ambiguous keys explicitly. Do not silently change a
collation or rebuild a unique index during connection setup.
