# Performance

## Controlled Playground measurements

The [controlled report](https://github.com/erseco/mysql-sqlite-bridge/blob/2435cd690948930dbcdf578c4555b49572e46ce5/tests/native/apps/CONTROLLED.md)
includes versions, input revisions, raw observations and reproduction commands.
P1 was the portable engine before #41. P2 added the literal fast path.
Each workflow comparison used 32 matched Chromium rounds. Each SQL time below
is a median of ten complete replays, in milliseconds, including adapter and row
consumption time. SQL replays exclude browser startup and application rendering.

| Playground | CLI P1 → P2 | Node PHP-WASM P1 → P2 | Paired Chromium workflow saving | Median interval |
|---|---:|---:|---:|---:|
| Moodle 5.3 | 3,195.0 → 3,289.3 | 6,470.8 → 6,416.6 | −0.42% | −6.92% to +2.64% |
| Omeka S | 908.3 → 910.5 | 538.3 → 521.2 | +0.03% | −0.61% to +1.67% |
| FacturaScripts | 1,104.0 → 1,067.6 | 1,644.4 → 1,583.3 | +0.70% | −0.19% to +2.75% |

The paired metric compares the two implementations within each round.
All three workflow intervals cross zero. The FacturaScripts installation
phase alone improved by 126 ms (5.05%, interval +0.71% to +6.49%, 23/32 faster).
The historical mysqlnd comparisons also showed no consistent workflow benefit.
See [ADR 0003](adr/0003-keep-the-portable-engine.md).

## Streaming

A 20,000-row ordered read with 1 KiB per row produced matching digests.
Incremental live Zend peaks in bytes were as follows.

| Environment | Buffered | Direct cursor | Translated cursor |
|---|---:|---:|---:|
| PHP CLI | 30,471,552 | 7,224 | 21,984 |
| Node PHP-WASM | 30,463,344 | 7,096 | 21,688 |

These peaks measure PHP allocations after fixture setup. They exclude SQLite
workspace, browser memory and final export storage. The [cursor evaluation](experiments/portable-cursors.md)
explains where results can still be buffered and what recovery tests covered.

## Full-text search

SQLite has no index for `MATCH … AGAINST` here. Each search of a statement reads the columns of the index
from every row of the table, once, and keeps the relevance of each row until the statement ends. The time
grows with the table, and so does the memory.

`tests/fulltext/bench.php` makes a table of documents of 66 words and times five statements on it. The numbers
are the median of seven passes in milliseconds, five in PHP-WASM, on an Apple M4 with PHP 8.4.29 and with
PHP-WASM 8.4 on Node 26, for the library before the search and the relevance of InnoDB and after them.

| Statement | 1,000 documents | 10,000 | 50,000 | 50,000 in PHP-WASM |
|---|---:|---:|---:|---:|
| Boolean search with groups, sorted by relevance | 8.7 → 4.4 | 86.0 → 41.8 | 449.0 → 216.2 | 1,364.9 → 404.8 |
| Natural language, sorted by relevance | 4.9 → 3.1 | 49.1 → 28.9 | 255.5 → 151.8 | 723.5 → 257.8 |
| `word*`, sorted by relevance | 1.9 → 1.9 | 17.0 → 15.8 | 90.6 → 84.1 | 196.9 → 182.1 |
| Phrase, sorted by relevance | 2.3 → 2.7 | 15.3 → 16.5 | 81.8 → 88.2 | 172.1 → 177.8 |
| `COUNT(*)` of a boolean search | 2.1 → 2.2 | 22.5 → 21.3 | 112.8 → 113.3 | 292.3 → 225.4 |

At 50,000 documents three statements are faster, by 7% to 52%, the count takes the same, and the phrase 8%
more (18% at 1,000 documents): a phrase now also looks for each of its words, which the relevance needs. The
two copies do not do the same work. The older one ignored the groups and had no relevance, so only the count
returns the same rows in both.

The older copy kept nothing of a search. This one keeps a hash of 16 bytes and the relevance of every row of
the table until the statement ends, and while the search runs, the rows that have each of its words. At its
peak a search added 0.1 to 0.2 MB of PHP memory at 1,000 documents, 1.4 to 2.0 MB at 10,000 and 5.9 to
11.1 MB at 50,000: about 120 bytes for each row of the table, and more for the rows that have a word.

## Earlier comparison with WordPress alone

The earlier sessions used the original name `mysql-shim` and a different harness.
Each session started on an empty database. Each request opened its own connection.
The wall clock included PHP class loading through the last result. The application
captures include installation and setup. They cannot be combined with the query
timers above.

![Earlier SQL replay under Node PHP-WASM. The following table gives the times.](performance.svg)

| Capture | Requests | Statements | Translator, WASM | Bridge, WASM | Ratio | Translator, CLI | Bridge, CLI | Ratio |
|---|--:|--:|--:|--:|--:|--:|--:|--:|
| Moodle 5.3 | 122 | 116,386 | 151.4 s | 24.7 s | 6.1× | 63.3 s | 11.6 s | 5.5× |
| FacturaScripts 2026.85 | 8 | 94,837 | 49.8 s | 11.5 s | 4.3× | 24.4 s | 4.9 s | 5.0× |
| Omeka S 4.3 | 271 | 34,157 | 52.0 s | 16.5 s | 3.1× | 26.4 s | 10.0 s | 2.6× |

The translator alone refused 10,163 additional statements in FacturaScripts,
1,853 in Omeka S and 271 in Moodle. It also skipped column-name retrieval. The
ratios describe these specific replays with different behavior. Text sorting took
longer with the bridge, which ordered `Álava` before `Burgos` in this example.

<details>
<summary>Each kind of statement, and how it was measured</summary>

| Statement | Translator, WASM | Bridge, WASM | Ratio | Translator, CLI | Bridge, CLI | Ratio |
|---|--:|--:|--:|--:|--:|--:|
| information_schema.columns | 1.3 ms | 23 µs | 57× | 504 µs | 4 µs | 126× |
| SELECT with a join | 1.1 ms | 45 µs | 24× | 428 µs | 13 µs | 32× |
| SELECT by primary key | 856 µs | 37 µs | 23× | 322 µs | 8 µs | 39× |
| INSERT of 500 rows | 91.9 ms | 4.3 ms | 21× | 37.5 ms | 1.2 ms | 30× |
| UPDATE by primary key | 670 µs | 37 µs | 18× | 256 µs | 12 µs | 20× |
| INSERT of one row | 614 µs | 55 µs | 11× | 237 µs | 25 µs | 9.5× |
| SELECT by a text, sorted | 1.5 ms | 147 µs | 10× | 570 µs | 33 µs | 17× |
| DELETE by primary key | 219 µs | 34 µs | 6.4× | 88 µs | 13 µs | 7.0× |
| INSERT with a DATETIME | 471 µs | 125 µs | 3.8× | 184 µs | 47 µs | 3.9× |
| GROUP BY of 5,000 rows | 3.0 ms | 1.8 ms | 1.7× | 942 µs | 457 µs | 2.1× |
| CREATE TABLE | 1.4 ms | 1.0 ms | 1.3× | 558 µs | 423 µs | 1.3× |
| SELECT of 10,000 rows | 3.7 ms | 3.3 ms | 1.1× | 1.6 ms | 1.4 ms | 1.1× |
| ORDER BY of 20,000 numbers | 3.6 ms | 3.3 ms | 1.1× | 870 µs | 680 µs | 1.3× |
| ALTER TABLE | 1.9 ms | 2.0 ms | 1.0× | 673 µs | 701 µs | 1.0× |
| ORDER BY of 20,000 texts | 3.8 ms | 9.9 ms | 0.4× | 878 µs | 3.5 ms | 0.3× |

Medians used nine rounds for individual statements and three for whole sessions.
Runs alternated order on an Apple M4 with the same journal settings, each in a
fresh process or runtime. PHP-WASM used PHP 8.3, SQLite 3.51 and an OPcache file
cache in Node. CLI used PHP 8.4 with SQLite 3.55 and no OPcache. Repeated metadata
lookups used the schema cache. The translator version was 3.2.1.

See [statement timings](https://github.com/erseco/mysql-sqlite-bridge/blob/2435cd690948930dbcdf578c4555b49572e46ce5/tests/workload/bench.php),
[session runner](https://github.com/erseco/mysql-sqlite-bridge/blob/2435cd690948930dbcdf578c4555b49572e46ce5/tests/workload/sessions.php),
[instrumentation](https://github.com/erseco/mysql-sqlite-bridge/blob/2435cd690948930dbcdf578c4555b49572e46ce5/tests/workload/instrument.php)
and [Node runner](https://github.com/erseco/mysql-sqlite-bridge/blob/2435cd690948930dbcdf578c4555b49572e46ce5/tests/workload/bench.mjs).
Original application traces remain private.

</details>
