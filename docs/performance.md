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
from every row of the table, once, and keeps the relevance of each row until the statement ends, or until a
cursor gives its last row, is closed or is gone. A statement that writes reads them before it changes a row.
Words that are not a literal, such as a variable or `CONCAT()`, are asked with a `SELECT` of their own before
that, so no statement holds the text of the table. The time grows with the table, and so does the memory.

`tests/fulltext/bench.php` makes a table of documents of 66 words and times five statements on it. The numbers
are the median of seven passes in milliseconds, five in PHP-WASM, on an Apple M4 with PHP 8.4.29 and with
PHP-WASM 8.4 on Node 26, for the library before the search and the relevance of InnoDB and after them.

| Statement | 1,000 documents | 10,000 | 50,000 | 50,000 in PHP-WASM |
|---|---:|---:|---:|---:|
| Boolean search with groups, sorted by relevance | 8.8 → 4.7 | 85.9 → 43.7 | 439.8 → 230.1 | 1,364.3 → 447.8 |
| Natural language, sorted by relevance | 4.9 → 3.3 | 48.5 → 30.9 | 247.3 → 164.8 | 722.6 → 295.3 |
| `word*`, sorted by relevance | 1.9 → 2.1 | 17.1 → 18.0 | 88.4 → 98.9 | 196.7 → 220.0 |
| Phrase, sorted by relevance | 2.3 → 2.9 | 15.1 → 18.4 | 79.7 → 100.5 | 172.2 → 208.9 |
| `COUNT(*)` of a boolean search | 2.1 → 2.4 | 21.3 → 23.3 | 111.8 → 127.2 | 292.1 → 263.1 |

At 50,000 documents two statements are faster, by 33% and 48%, and three are slower: `word*` by 12%, the count
by 14% and the phrase by 26%. A phrase now also looks for each of its words, which the relevance needs, and
every search keeps and looks up the relevance of each row. The two copies do not do the same work. The older
one ignored the groups and had no relevance, so only the count returns the same rows in both.

These numbers are from before the table of a search was found in the parsed statement. That adds about 0.2 ms to
each statement with a search, whatever the size of the table: 0.3 ms of 5.0 at 1,000 documents, and nothing that can
be told from the noise at 50,000 and 100,000. The rows and the memory are the same.

The phrase grows faster than the table: from 50,000 to 100,000 documents it went from 101 to 386 ms, and in the
older copy from 80 to 230 ms. Why was not looked into, so take it as a ceiling for large tables.

A search with a `LIMIT` and no `ORDER BY` gives the best rows, as MariaDB does, and as MySQL does but for some
searches in boolean mode (see the [known differences](known-differences.md)). So it asks for the relevance of
every row: on 100,000 short rows it took 124 ms, the same as with the `ORDER BY` written. The older copy
stopped at the first ten rows that had the word, in 0.3 ms, and they were not the best ones.

The older copy kept nothing of a search. This one keeps 24 bytes for every row of the table while the
statement runs, a hash of 16 bytes and the relevance, and for the rows that have a word of the search what the
relevance of InnoDB needs: how often each word is in the row, and its rank. All of it is freed when the
statement ends, and with a cursor. At its peak a search of the five above added 0.1 to 0.2 MB of PHP
memory at 1,000 documents, 0.6 to 1.5 MB at 10,000, 1.6 to 8.3 MB at 50,000 and 4.6 to 17.8 MB at 100,000.

The peak depends on how many rows have the words. On a table of rows of one sentence, a `COUNT(*)` added:

| Rows of the table | A word that one row in a thousand has | One that a tenth of the rows have | Three words that nine rows in ten have |
|---|---:|---:|---:|
| 10,000 | 0.5 MB | 0.6 MB | 4.6 MB |
| 100,000 | 2.8 MB | 3.7 MB | 37.1 MB |
| 250,000 | 6.5 MB | 8.4 MB | 74.9 MB |

That is 27 to 39 bytes for each row of a large table when few rows have the words, and 310 to 390 when most
have them. There is no ceiling: the three statements ran at 250,000 rows with the default `memory_limit` of
128 MB, and a search of common words on a larger table can pass it. They took 276, 306 and 993 ms there.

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
