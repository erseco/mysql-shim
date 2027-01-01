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

## The series of December 2026 on the three Playgrounds

Release 0.3.0 against the eight changes after it together: lengths of text columns, spatial functions, the
collations of MySQL as an option (off here), full-text search, the scale of a `DECIMAL`, the counts and the ids of a
write. Every round uses a new browser profile, runs the same work on both, one after the other, in the order AB, BA, BA,
AB, on an Apple M4 that did nothing else. 32 pairs in Chromium 161, and 10 in Firefox 162 and in WebKit 27.2. The limit, set
before measuring, was 5%. The change is the ratio of the medians, with the 95% interval of the paired ratios in Chromium.

| Playground and flow | Release | Series | Chromium | Firefox | WebKit |
|---|---:|---:|---:|---:|---:|
| Moodle 5.3, cold start | 6,498 ms | 6,548 ms | +0.8% [−0.6%, +1.8%] | +2.0% | −0.4% |
| Moodle 5.3, create a course | 5,010 ms | 5,120 ms | +2.2% [+1.4%, +2.9%] | +2.2% | +2.3% |
| Moodle 5.3, attempt a quiz | 5,292 ms | 5,463 ms | +3.2% [+2.6%, +5.5%] | +1.7% | +2.6% |
| Moodle 5.3, open the site again | 5,579 ms | 5,591 ms | +0.2% [−0.8%, +2.7%] | +0.6% | +1.2% |
| Omeka S 4.3, cold start | 2,153 ms | 2,183 ms | +1.4% [−1.8%, +3.1%] | −0.9% | −3.2% |
| Omeka S 4.3, create items with values | 4,319 ms | 4,359 ms | +0.9% [−2.2%, +2.7%] | +0.3% | +0.5% |
| Omeka S 4.3, search for an exact value | 1,880 ms | 1,890 ms | +0.5% [+0.1%, +1.1%] | +0.1% | +1.0% |
| Omeka S 4.3, 12 full-text searches | 1,453 ms | 1,503 ms | +3.4% [+3.1%, +3.7%] | +2.8% | +2.9% |
| Omeka S 4.3, open the site again | 1,421 ms | 1,427 ms | +0.4% [−0.4%, +1.3%] | +1.3% | +1.4% |
| FacturaScripts 2026.85, cold start, with its install | 3,157 ms | 3,210 ms | +1.7% [+1.0%, +2.3%] | +1.8% | +2.1% |
| FacturaScripts 2026.85, create a customer | 584 ms | 592 ms | +1.4% [−0.6%, +3.0%] | +1.6% | +0.3% |
| FacturaScripts 2026.85, create a product | 1,955 ms | 1,966 ms | +0.5% [−0.2%, +1.7%] | +0.2% | +0.5% |
| FacturaScripts 2026.85, create an invoice | 2,075 ms | 2,092 ms | +0.8% [+0.3%, +1.3%] | +0.2% | +0.8% |
| FacturaScripts 2026.85, open the site again | 1,122 ms | 1,146 ms | +2.1% [+0.7%, +4.3%] | +2.8% | +0.3% |

No flow passes the limit by its median. The interval of the quiz in Chromium reaches 5.5%, so there the limit is not ruled
out. What stays over 2% has these causes:

- **Moodle, a course and a quiz, and FacturaScripts opened again.** The first statement of a request makes SQLite read the
  schema, which is longer with the limits of the text columns: 1.0 ms for each request in PHP-WASM with the 499 tables of
  Moodle. The quiz also reads and writes grades, which come with their scale now.
- **Omeka S, a full-text search.** Some 4 ms for each request with one. What such a request does now and did not do before
  is to find the table of the search in the parsed statement and to work out the relevance of InnoDB, with more code to
  load. How the 4 ms divide was not measured.

The radius search of the Mapping module failed in the 52 rounds of the release and in none of the series, so it has no time
to compare: it takes 785 ms in Chromium.

| | Release | Series |
|---|---:|---:|
| WebAssembly memory, median of Chromium: Moodle, Omeka S, FacturaScripts | 280.6, 174.9, 96.7 MB | 280.6, 168.2, 96.7 MB |
| Database after the rounds, bytes | 10,149,888, 827,392, 2,789,376 | 10,186,752, 827,392, 2,801,664 |
| The application that the browser downloads, bytes | 57,276,771, 9,990,928, 5,035,095 | 57,334,907, 10,048,312, 5,092,240 |
| PHP files of the library, bytes | 1,286,192 | 1,524,740 |

300 requests and 20 exports of 20,000 rows, one after another in the same PHP-WASM instance, leave the memory as it was: a peak of
5.9 MB for a request of the series and 5.7 of the release, the same in the first ten and in the last ten.

### Statement by statement

The same pairs with the statements of [tests/workload/bench.php](../tests/workload/bench.php), 32 in PHP 8.4 without OPcache and 16 in
PHP-WASM 8.3, and the statements that each application sent in a recorded session, install included, each request in a new
PHP. These have no page to draw, so the library weighs more in them than in the table above.

| Statement | PHP: release | Series | Change | PHP-WASM: release | Series | Change |
|---|---:|---:|---:|---:|---:|---:|
| **`UPDATE` by primary key** | 12.5 µs | 18.8 µs | **+50%** | 37.8 µs | 54.5 µs | **+44%** |
| `ALTER TABLE` | 702 µs | 766 µs | +9.1% | 2.01 ms | 2.18 ms | +8.6% |
| `INSERT` of one row | 25.1 µs | 26.7 µs | +6.4% | 54.8 µs | 59.0 µs | +7.7% |
| `INSERT` with a `DATETIME` | 43.5 µs | 46.3 µs | +6.4% | 119 µs | 124 µs | +4.0% |
| `SELECT` by primary key | 8.3 µs | 8.8 µs | +6.0% | 37.3 µs | 39.1 µs | +4.8% |
| `SELECT` by a text, sorted | 31.8 µs | 33.3 µs | +4.7% | 142 µs | 150 µs | +5.4% |
| `DELETE` by primary key | 12.5 µs | 13.0 µs | +4.0% | 33.8 µs | 35.0 µs | +3.4% |
| `SELECT` with a join | 13.3 µs | 13.8 µs | +3.8% | 44.9 µs | 46.6 µs | +3.7% |
| `CREATE TABLE`, `INSERT` of 500 rows | 426 µs, 1.21 ms | 436 µs, 1.23 ms | +2.3%, +1.5% | 1.05, 4.20 ms | 1.07, 4.23 ms | +1.1%, +0.8% |
| Reads of 5,000 to 20,000 rows, sorts, `GROUP BY` | | | −0.5% to +0.6% | | | −1.1% to +0.3% |

An `UPDATE` gets a condition so that it counts the rows that change, as MySQL does. The option `found_rows` counts the ones
that match, and then there is no condition.

| Session | Statements | PHP: release | Series | Change | PHP-WASM: release | Series | Change | Median request in PHP-WASM |
|---|---:|---:|---:|---:|---:|---:|---:|---:|
| Moodle 5.3 | 65,725 | 8.18 s | 8.75 s | +7% | 14.50 s | 15.57 s | +7% | 13.1 → 14.2 ms |
| Omeka S 4.3 | 6,365 | 4.79 s | 5.14 s | +7% | 3.12 s | 3.39 s | +9% | 6.6 → 7.0 ms |
| FacturaScripts 2026.85 | 12,603 | 3.05 s | 3.18 s | +4% | 4.74 s | 4.90 s | +3% | 8.6 → 9.7 ms |

The peak of PHP memory in the sessions grows by 0 to 0.4 MB, of 9 to 50.

The rounds are in [tests/combined/results](../tests/combined/results/TIMING.md), with how to repeat them in
[tests/combined](../tests/combined/README.md).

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
from every row of the table and keeps the relevance of each row until the statement ends, or until a
cursor gives its last row, is closed or is gone. `WITH QUERY EXPANSION` makes an extra pass to collect the
indexed words of the first matching documents. A statement that writes reads them before it changes a row.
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

For `WITH QUERY EXPANSION`, the first pass collects the new words. The second keeps eight bytes per
matching document for each added word, four for the row number and four for how often it occurs. The
engine adds their weights in word order so a change in the order of the documents does not change the
rounding of the score.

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
The table is from 27 December 2026 (commit `5378018`), and its samples are not in the repository.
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
