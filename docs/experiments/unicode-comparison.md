# Unicode comparison strategies

How `=`, `<>`, `IN`, `NOT IN`, joins, `GROUP BY`, `DISTINCT`, `UNION` and unique keys on a text column could follow
the MySQL collation of the column, measured before anything was decided.
[Decision record 6](../adr/0006-give-text-columns-their-collation-on-request.md) has the decision. The scripts are in
[`tests/unicode`](../../tests/unicode/README.md), and this document says what they gave. Nothing in `src/` changed.

## What is compared

Release 0.3.0 writes a text column as `TEXT COLLATE NOCASE`, and one with a `_bin` collation as `TEXT COLLATE BINARY`.
SQLite's `NOCASE` only folds the 26 letters of ASCII, so `name = 'jose'` does not find `José`, and a unique key takes
both. `LIKE` and `ORDER BY` are rewritten by the engine and are not part of this experiment.

| Id | Schema of a text column | What a statement has to say | PHP |
| --- | --- | --- | --- |
| S0 | `COLLATE NOCASE`: the release | nothing | none for `=` |
| S1 | the same | nothing | the connection replaces `NOCASE` with a comparator |
| S2 | `COLLATE mysql_<family>`, and SQLite's `RTRIM` for `_bin` | nothing | a comparator for each family |
| S3 | as S0, with the index on `mysql_key_<family>(column)` | every comparison is one of keys, and a literal is folded before | a deterministic function |
| S3g | as S0, with the key in a generated `STORED` column and an ordinary index on it | every comparison is one of that column | the function, when a row is written |
| S4 | as S3, on `CASE WHEN column GLOB '*[^ -~]*' OR column GLOB '* ' THEN mysql_key_<family>(column) ELSE column END COLLATE NOCASE` | every comparison is one of that expression | the function, for a text that is not printable ASCII or ends in a space |

S1 to S4 are the four strategies that were asked for; S3g is the stored form of the third one. No fifth strategy
came out of the reading.

All of them compare **keys**: two texts are the same one for a collation when their keys are the same bytes. The
comparator of S1 and S2 is `$a === $b ? 0 : strcmp(key($a), key($b))`, with the cache that the library already has
for named collations. Two keys were measured:

- **table**: `tests/unicode/weights.php` asks a real MySQL 8.4.13 for `WEIGHT_STRING()` of every code point and
  writes, for each family, the characters whose key is not themselves. A character with the weights of `s` twice gets
  `ss`; one with no weight gets nothing; the texts are cut at their last space where the collation pads. It never asks
  mbstring. The tables are in `tests/unicode/keys`:

  | Family | Characters with a key of their own | Bytes of the PHP file | gzip |
  | --- | ---: | ---: | ---: |
  | `utf8mb4_unicode_ci` | 4,899 | 62,028 | 19,621 |
  | `utf8mb4_unicode_520_ci` | 7,967 | 91,672 | 31,136 |
  | `utf8mb4_general_ci` | 1,082 | 9,396 | 3,451 |
  | `utf8mb4_spanish_ci` | 4,898 | 62,046 | 19,624 |
  | `utf8mb4_0900_ai_ci` | 20,588 | 441,010 | 85,109 |

  MariaDB 11.8.10 gives every code point the same key in the first four. Its `utf8mb4_0900_ai_ci` is another
  collation, `uca1400_ai_ci`, and 11,839 code points get another key there.

  The library does not ship these files. `tests/unicode/pack.php` writes `src/collations` from them, 75,341 bytes
  for the five, with the same key for every code point: a table there has the characters of each key as one text,
  only where it differs from the table it starts from, and computes the syllables of Hangul.
- **mb**: `Accents::fold()` of the release, which asks mbstring for the lower case, and then loses the last spaces.

## Method

The protocol was written before the first measurement: the strategies, the shapes, the sizes, the repetitions, three
gates that reject a strategy and the order of what ranks the rest. "Departures from the protocol", below, lists what
was not done as written.

- **Correctness** is against the answers of MySQL 8.4 that `tests/differential/answers` has, in the eleven scenarios
  that compare texts: the references of FacturaScripts, `sql_equal()` of Moodle, the exact property filter of
  Omeka S, and the shared ones.
- **Time** was measured on one machine, an Apple M4 with 16 GB, one process at a time: PHP 8.3.38 and PHP 8.4.29
  with SQLite 3.55.0, and PHP-WASM 8.3.37 of `@php-wasm/node` 3.1.72 under Node 26 with SQLite 3.51.0. A virtual
  machine of that computer, which is not part of the experiment, used about a fifth of a core.
- **The tables**: `items(id, name, code, tag, n)` with an index on `name`, a unique key on `code` and nothing on
  `tag`, which has 100 values, with four rows for each name; and `refs(id, name)` with a tenth of the rows. 1,000 and
  100,000 rows. `ascii` data, and `mixed`, where 30 of 100 texts have a letter that is not ASCII and 2 of 100 end in a
  space. No two texts are the same one only for the collation, so every strategy answers with the same rows.
- A cell is a strategy, a size, a kind of data and a runtime, in a process of its own: five rounds in each native PHP
  and three in PHP-WASM, the strategies taking turns. A time is the median of the rounds. Inside a round a shape runs
  1,000 times when it is a lookup or an `INSERT`, 20 times when it reads the table of 100,000 rows, 200 times with
  1,000 rows, and once when it is the load or the build of an index.

## Correctness

### Statements, on SQLite

`correctness.php templates` writes each statement as SQLite gets it from the engine today, and then as each strategy
needs it. 125 statements of the eleven scenarios compare texts, and the release answers 72 of them in another way
than MySQL 8.4. The statements of S0 written here give what the engine gives on its direct path, all 125.

| Strategy | Like MySQL, table key | Fixed | Broken | Like MySQL, mb key | Fixed | Broken | Operands to wrap | Statements to write again |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| S0 | 53 | | | 53 | | | 0 | 0 |
| S1 | 113 | 62 | 2 | 97 | 46 | 2 | 0 | 0 |
| S2 | 125 | 72 | 0 | 101 | 50 | 2 | 3 | 0 |
| S3 | 125 | 72 | 0 | 101 | 50 | 2 | 62 | 6 |
| S3g | 103 | 62 | 12 | 79 | 40 | 14 | 62 | 6 |
| S4 | 125 | 72 | 0 | 101 | 50 | 2 | 62 | 6 |

- S1 has one comparator for every column. With the one of `utf8mb4_unicode_ci` it cannot tell a `general_ci`
  column, where `ß` is `s` and not `ss`, or a `spanish_ci` one, where `ñ` is not `n`: that is the 2 it breaks. It
  cannot ignore the last spaces of a `_bin` column either.
- S3g answers 12 `SELECT *` with a column more, the one of the key. SQLite cannot hide a stored column.
- With the mb key no strategy can say that `ß` is `ss`, `œ` is `oe` or `ı` is `i`, and it takes `ñ` for `n` in a
  `spanish_ci` column.
- The 3 operands of S2 are the two literals of `'José' = 'jose'`, which have no column: the engine writes
  `COLLATE NOCASE` after one of them today and would write the collation of the connection.
- The 6 statements to write again for S3 and S4 are `DISTINCT`, `UNION` and `MIN()`/`MAX()` of a text, which compare
  what they give and not a key: they become a `GROUP BY` of the key or a subquery with `ORDER BY` and `LIMIT 1`.

### Statements, through the engine

`correctness.php engine` runs every scenario of `tests/differential`, 380 statements, on both paths. It can only do
it for the strategies that do not change a statement. S1 replaces `NOCASE` in the connection of the engine. S2 runs
the engine with a copy of the translator in which one line writes the collation of MySQL where it writes `NOCASE`.
Of the eleven scenarios, 77 statements differ from MySQL 8.4 in the baseline, with `LIKE`, `ORDER BY` and the
errors that are not comparisons.

| Strategy | Fixed of the 77 | Still unlike | Unlike now, and not before |
| --- | ---: | ---: | ---: |
| S0 | 0 | 77 | 0 |
| S1 | 59 | 18 | 10 |
| S2, `_bin` as `BINARY` | 66 | 11 | 8 |
| S2, `_bin` as `RTRIM` | 68 | 9 | 8 |

Both paths give the same. The 8 statements that S2 makes unlike MySQL are all about an id: MySQL does not use again
the `AUTO_INCREMENT` id of an `INSERT` that a unique key refused, and SQLite does. The release never refused those
rows, so the ids were the same by chance. Any strategy that makes the unique key right shows this. S1 has those 8
and `spanish = 'pena'` twice.

These counts, and every time in this document, were taken with the library and the 29 scenarios of pull request
[#58](https://github.com/erseco/mysql-sqlite-bridge/pull/58), at commit `5c315ce`. This branch also has the
scenarios of #66 and #67, and there the same command reads 926 statements, of which 79 differ with S0. The
strategies fix the same statements, 0, 59, 66 and 68. S2 leaves 13 and 11 unlike and makes 5 unlike, and not 11, 9
and 8, because of one scenario, "the database is the same after it is opened again": #66 refuses its row that is
too long, as the servers do, so three of its ids already differ with S0.

Of the 9 that stay unlike with S2: 2 are ids again, 2 are the rows that an upsert and a `REPLACE` say they changed,
2 are the comparisons of two literals, and 3 are types and an error of the scenario that opens the database again,
which are not comparisons.

### Keys against the servers

`corpus.php` stores 5,000 texts of 1 to 6 characters in a column of each family, on MySQL 8.4.13 and on
MariaDB 11.8.10, and asks which ones the server takes for the same one. The alphabet has ASCII, accented Latin
letters, `ß œ æ İ ı ĳ`, Greek, Cyrillic, ligatures, full-width forms, combining marks, four kinds of space, two
emoji, U+1C89 and U+1C8A. Both servers give the same classes.

| Family | Classes of the server | Texts that the table key puts in another class | With the mb key |
| --- | ---: | ---: | ---: |
| `utf8mb4_unicode_ci` | 3,848 | 0 | 293 |
| `utf8mb4_unicode_520_ci` | 3,809 | 0 | 396 |
| `utf8mb4_general_ci` | 3,934 | 0 | 84 |
| `utf8mb4_spanish_ci` | 3,854 | 0 | 306 |
| `utf8mb4_0900_ai_ci` | 3,835 | 0 | 391 |

### What no strategy says

- A key is made one character at a time. A collation that gives two characters together a weight of their own is
  not followed there. The alphabet above has no such pair, and `utf8mb4_0900_ai_ci` has them for a few scripts.
- The keys say which texts are the same, not which one comes first: `<`, `BETWEEN`, `MIN()` and `ORDER BY` follow
  the bytes of the keys.
- `LIKE` is as it was.
- The collation of two literals is the one of the connection, which depends on how the application connects: PDO
  with `charset=utf8mb4` gets `utf8mb4_general_ci` from MySQL 8.4.13, and `mysqli::set_charset()` gets
  `utf8mb4_0900_ai_ci`.

## Cost

The whole tables are at the end. These are the times of S0 with 100,000 rows of ASCII data, in milliseconds, and how
many times slower each strategy is.

| Shape | S0 in PHP-WASM | S2 | S3 | S3g | S4 | S0 in PHP 8.4 | S2 | S3 | S3g | S4 |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| point lookup by code | 0.018 | 1.57 | 0.98 | 0.97 | 0.99 | 0.0038 | 2.3 | 1.0 | 1.0 | 1.1 |
| point lookup by name | 0.015 | 1.78 | 0.99 | 0.95 | 1.01 | 0.0045 | 2.2 | 1.0 | 1.0 | 1.1 |
| `INSERT` of one row | 0.0052 | 4.16 | 1.14 | 1.27 | 1.18 | 0.0016 | 5.8 | 1.3 | 1.4 | 1.3 |
| bulk load | 540 | 3.78 | 1.15 | 1.32 | 1.17 | 179 | 5.0 | 1.2 | 1.4 | 1.2 |
| build of the index on `name` | 66.1 | 8.95 | 1.52 | 0.60 | 1.53 | 22.5 | 11 | 1.8 | 0.9 | 1.6 |
| join on `name` | 13.2 | 8.90 | 1.30 | 0.79 | 1.46 | 3.36 | 15 | 1.5 | 0.9 | 1.6 |
| `name <> ?` | 9.06 | 8.21 | 1.44 | 1.12 | 9.42 | 2.34 | 13 | 1.4 | 1.5 | 12 |
| `tag = ?`, no index | 11.0 | 4.65 | 6.21 | 0.87 | 3.99 | 2.96 | 7.4 | 7.6 | 1.1 | 5.7 |
| `GROUP BY tag`, no index | 103 | 6.33 | 0.99 | 0.41 | 1.32 | 27.6 | 9.3 | 1.3 | 0.6 | 1.5 |
| `SELECT DISTINCT tag` | 33.2 | 7.69 | 3.12 | 1.30 | 4.07 | 10.2 | 10 | 3.8 | 1.9 | 4.4 |

Calls of PHP in one execution, with 100,000 rows:

| Shape | S2 | S3 | S3g | S4, ASCII | S4, mixed |
| --- | ---: | ---: | ---: | ---: | ---: |
| point lookup by code | 16.8 | 0 | 0 | 0 | 0 |
| point lookup by name | 21.1 | 0 | 0 | 0 | 0 |
| `INSERT` of one row | 34.6 | 2 | 3 | 0 | 0.62 |
| bulk load | 3,172,881 | 200,000 | 310,000 | 0 | 62,000 |
| build of the index on `name` | 956,130 | 100,000 | 0 | 0 | 31,000 |
| join on `name` | 211,599 | 10,000 | 0 | 0 | 3,100 |
| `tag = ?`, no index | 100,000 | 100,000 | 0 | 0 | 31,000 |
| `GROUP BY tag`, no index | 1,621,805 | 100,000 | 0 | 0 | 31,000 |

What they say:

- **S2 pays for every comparison**, also with ASCII data: a lookup in an index of 100,000 texts is 17 to 21 calls of
  PHP. A call costs about 0.3 microseconds in PHP 8.4 and 0.6 in PHP-WASM. A lookup is 1.6 to 1.8 times slower in
  PHP-WASM and 2.2 to 2.3 in PHP 8.4; an `INSERT` in a table with two text indexes, 4.2 and 5.8 times; a load, 3.8
  and 5 times; what sorts or reads the whole table, 4.6 to 15 times.
- S1 has the same comparator and the same calls as S2, and is 10 to 25% faster: the comparator of S2 in `lib.php`
  is inside a function that reads the table of the family the first time, which is one call more for each
  comparison. S1's column is what S2 costs without that function.
- **S3 and S4 look up a key with no call of PHP**, and with ASCII data S4 never calls it. They pay where the
  index does not help: S3 is 6 to 8 times slower in `tag = ?`, where it calls the function for each row; S4 is 4 to 6
  times slower there, and 9 to 12 in `name <> ?`, because it evaluates two `GLOB` for each row.
- **S3g** reads faster than the release where it sorts keys that are already folded, and its database is 41%
  larger: 13.7 MB and not 9.7 MB with 100,000 rows. The others have the size of S0.
- Every strategy sorts `ORDER BY name LIMIT 50` from the index, which the release cannot: it calls `mysql_fold()`
  for each row, 47.6 ms in PHP-WASM with 100,000 rows against 0.02 ms.
- Reading the table of a family is paid once in a process, when its first text is compared: 0.7 ms and 545 KB for
  `utf8mb4_unicode_ci` in native PHP, 2.3 ms in PHP-WASM; 4.3 ms and 2.4 MB for `utf8mb4_0900_ai_ci`, 6.8 ms in
  PHP-WASM. That is the loader of `lib.php`, which is not written to be fast.

## Persistence

### One PHP writes, another one reads

`persist.php cross` makes a table with a unique key in PHP 8.3.38 and reads it in PHP 8.4.29, and the reverse. The
lower case of 27 characters is not the same in the two: U+1C89, U+A7CB, U+A7CC, U+A7DA, U+A7DC and U+10D50 to
U+10D65. The table has each of them, what each PHP takes for its lower case, and nine ordinary words.

| Key | Strategy | 8.4 writes, 8.3 reads | 8.3 writes, 8.4 reads |
| --- | --- | --- | --- |
| table | S1, S2, S3, S4 | `integrity_check` is `ok`; the index and a scan give every lookup the same rows | the same |
| mb | S1, S2 | 3 problems, the first `row 10 missing from index`; 3 lookups find other rows through the index | 28 problems, the first `non-unique entry in index`; 54 lookups; 27 pairs of rows are one text for the reader |
| mb | S3, S4 | 27 problems; 54 lookups | 27 problems; 54 lookups; 27 pairs |

`digest.php` hashes the key of every code point and of the 5,000 texts. With the table key the five PHP that were
tried print one digest for each family: native 8.3.38 and 8.4.29, and PHP-WASM 8.1.34, 8.3.37 and 8.5.13. With the mb
key there are three: one for 8.1 and 8.3, one for 8.4 and one for 8.5.

So every strategy needs the table: a key that comes from mbstring changes with PHP, and has changed twice since 8.3.
With the table nothing has to be stored about the PHP that wrote a file. The table itself must not change under a
name that a file already has.

### A SQLite without the library

`persist.php plain` makes a table with a unique key with the engine, lets each strategy rebuild it, and opens the
file with the `sqlite3` of the system (3.51.0), with PDO alone, and with the code of the release on both paths.

| The file of | `sqlite3` and PDO alone | Release 0.3.0 |
| --- | --- | --- |
| S0 | everything works | everything works |
| S1 | **5 of 9 lookups find their row**, the `INSERT` works, `integrity_check` says `row 3 missing from index` | the same |
| S2, `mysql_unicode_ci` | the count and a read by id work, and so does `.dump`; a lookup, an `INSERT` and `integrity_check` fail with `no such collation sequence: mysql_unicode_ci` | the same, as error 1 (HY000) |
| S3, S4 | reads and lookups work, with the equality of `NOCASE`; an `INSERT` and `integrity_check` fail with `unknown function: mysql_key_unicode_ci()` | the same |
| S2, with the name `utf8mb4_unicode_ci` | fails as S2 | **opens it without an error**: 8 of 9 lookups, the `INSERT` works, `row 3 missing from index` |

The last line is why a collation of S2 cannot have the name of the one of MySQL: the release has a comparator with
that name, which is not the one of the table, and it would read and write the index with it.

## Existing databases

`existing.php` makes a database with the engine of this branch, whose `src/` is the one of release 0.3.0: a table
with a unique key on a `utf8mb4_unicode_ci` column and 100,000 rows, 4.55 MB, where three pairs are one text for
MySQL: `jose` and `José`, `a` and `a `, `strasse` and `Straße`. Then each strategy opens a copy. Median of three
runs, in milliseconds.

| | S1 | S2 | S3 | S4 |
| --- | --- | --- | --- | --- |
| How the file is known to be old | nothing in it tells | the definition of the table says `COLLATE NOCASE` | the definition of the index has no key | as S3 |
| Before any rebuild | **13 of 46 lookups give other rows through the index; `integrity_check` has 100 problems** | consistent, with the equality of the release | consistent; a lookup reads the whole index | as S3 |
| What is rebuilt | `REINDEX` | the table, since SQLite cannot change the collation of a column | the index | the index |
| Rebuild with the pairs, PHP 8.4 | fails after 165 | fails after 213 | fails after 37.9 | fails after 37.4 |
| Rebuild without them, PHP 8.3 / 8.4 / PHP-WASM | 218 / 224 / 536 | 269 / 273 / 681 | 46.8 / 46.2 / 120 | 46.9 / 46.1 / 130 |
| Size afterwards | 4.55 MB | 6.69 MB until `VACUUM` | 4.55 MB | 4.55 MB |

- **The pairs are found before anything is rebuilt**, with no index:
  `SELECT … FROM products NOT INDEXED GROUP BY mysql_key_unicode_ci(reference) HAVING COUNT(*) > 1`. It finds exactly
  the three in 58 ms in native PHP and 172 ms in PHP-WASM, with 100,000 calls. The same query with the collation
  and not the function takes 226 to 277 ms in native PHP, with 0.9 to 1 million calls.
- **A rebuild that fails changes nothing**: the error is `UNIQUE constraint failed: products.reference`, or
  `index 'products__reference_uix'` for S3 and S4, and the rows and the schema are the ones of before in every
  strategy. It is one transaction.
- After one row of each pair is deleted every rebuild works, `integrity_check` is `ok` and the 46 lookups give the
  same rows through the index and without it.

## The rule of the protocol

Gates, which reject a strategy whatever comes after:

| Gate | S1 | S2 | S3 | S4 |
| --- | --- | --- | --- | --- |
| G1: a file of the release, opened with no rebuild, is consistent; a plain SQLite never gets fewer rows without an error | **fails both** | passes | passes | passes |
| G2: a file of PHP 8.3 is right for PHP 8.4 and the reverse | with the table key | with the table key | with the table key | with the table key |
| G3: the pairs are found before a rebuild, and a rebuild that fails loses nothing | passes | passes | passes | passes |

Then, what the protocol flags in PHP-WASM with ASCII data, in the 34 cells of the two sizes: a common shape more
than 1.5 times slower than S0 or with any call of PHP, and any other shape more than 3 times slower.

| | S2 | S3 | S3g | S4 |
| --- | ---: | ---: | ---: | ---: |
| Flags | 29 | 9 | 4 | 6 |
| Which | every shape but `ORDER BY` with 100,000 rows, and 13 of the 17 with 1,000 | the load, the `INSERT` and the join, which call PHP; `tag = ?`; `DISTINCT tag` | the load and the `INSERT`, which call PHP | `name <> ?`, `tag = ?`, the join with 1,000 rows, `DISTINCT tag` |

The protocol says that a strategy can only be the behaviour of every database if it passes the gates with no action
of the user, breaks nothing and has no flag. None does: every one has flags, and every one has to rebuild an
existing database, which stops when two rows have become the same text. So whatever is chosen is **opt-in**.

By the order of the protocol the statements fixed come first, where S2, S3 and S4 are level on SQLite, and then the
flags, where S4 is first. The decision record chooses S2 and says why it does not follow that order.

## Departures from the protocol

- The table key was described as "the canonical text of the weights" of each character. A first run gave tables of
  a million entries, because a character that the collation does not list has two weights that tell which one it
  is. Now such a pair counts as one weight, and a character with a weight that no other one has is its own key.
  This was changed for the size of the tables, before any result existed.
- The texts of `corpus.php` come from `md5()` of a counter and not from a linear generator, so that they are the
  same where an integer has 32 bits. The comparison with the servers was run again with these texts.
- `persist.php plain` was written to open files that each strategy made alone. The translator of the release dies
  with a `TypeError` when it meets a table that it does not know with an index on an expression, so the files are
  now made by the engine and rebuilt by each strategy, as `existing.php` does. The case "S2 with the name of MySQL"
  was added then.
- S3g is not in the persistence and existing-database runs: it was only to be measured for cost and size.
- `existing.php` ran three times in each runtime; the protocol did not say how many.
- What a table costs to read was not in the protocol. It was measured afterwards, five times in each runtime.

## Limits of the evidence

- There is no trace of an application here: the tables and the queries are made up. What a page of Moodle or of
  Omeka S pays was not measured.
- One machine, and PHP-WASM under Node, where the database is a file of the memory of the runtime. A browser was
  not tried.
- Only S0, S1 and S2 ran through the engine. S3 and S4 were only tried as statements on SQLite, written by hand.
- The rebuild of a table was measured with one table of three columns, with no foreign key.
- A collation of MariaDB that MySQL does not have, such as `uca1400_ai_ci`, has no table.

## Whole tables

Written by `tests/unicode/report.php` from the runs. `native-8.3` and `native-8.4` are the PHP of the system, and
`wasm-8.3` is PHP-WASM.

### native-8.3

PHP 8.3.38, SQLite 3.55.0, 5 rounds. Milliseconds for one execution: median (lowest–highest).

#### 1,000 rows, ascii

| Shape | S0 | S1 | S2 | S3 | S3g | S4 |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| bulk load | 1.66 (1.57–1.83) | 4.86 (4.58–4.94) | 6.13 (5.71–6.21) | 2.64 (2.60–2.77) | 3.09 (2.93–3.36) | 2.00 (1.84–2.04) |
| build of the index on name | 0.225 (0.203–0.255) | 1.26 (1.20–1.29) | 1.55 (1.45–1.56) | 0.420 (0.405–0.429) | 0.237 (0.216–0.293) | 0.366 (0.346–0.382) |
| build of the unique index on code | 0.205 (0.197–0.232) | 1.14 (1.05–1.15) | 1.30 (1.23–1.33) | 0.393 (0.387–0.399) | 0.199 (0.187–0.208) | 0.335 (0.320–0.351) |
| point lookup by code | 0.0035 (0.0031–0.0035) | 0.0050 (0.0046–0.0051) | 0.0054 (0.0049–0.0055) | 0.0035 (0.0035–0.0036) | 0.0035 (0.0033–0.0037) | 0.0036 (0.0033–0.0036) |
| point lookup by name | 0.0037 (0.0033–0.0038) | 0.0058 (0.0052–0.0059) | 0.0063 (0.0058–0.0064) | 0.0038 (0.0035–0.0039) | 0.0038 (0.0038–0.0040) | 0.0039 (0.0036–0.0040) |
| IN of ten names | 0.012 (0.011–0.013) | 0.037 (0.033–0.037) | 0.043 (0.040–0.044) | 0.013 (0.012–0.013) | 0.013 (0.013–0.013) | 0.013 (0.013–0.014) |
| name <> ? | 0.025 (0.023–0.026) | 0.189 (0.173–0.191) | 0.224 (0.218–0.226) | 0.030 (0.028–0.031) | 0.029 (0.028–0.030) | 0.239 (0.230–0.243) |
| tag = ? | 0.028 (0.025–0.029) | 0.178 (0.163–0.183) | 0.210 (0.205–0.212) | 0.234 (0.223–0.236) | 0.027 (0.027–0.028) | 0.165 (0.160–0.169) |
| range of name | 0.0036 (0.0033–0.0038) | 0.0070 (0.0063–0.0072) | 0.0076 (0.0072–0.0077) | 0.0038 (0.0035–0.0039) | 0.0038 (0.0038–0.010) | 0.0039 (0.0038–0.0040) |
| join on name | 0.026 (0.023–0.026) | 0.215 (0.196–0.217) | 0.268 (0.261–0.273) | 0.047 (0.045–0.048) | 0.023 (0.023–0.026) | 0.044 (0.043–0.044) |
| GROUP BY name | 0.039 (0.035–0.040) | 0.155 (0.143–0.156) | 0.196 (0.188–0.196) | 0.041 (0.041–0.042) | 0.042 (0.042–0.042) | 0.044 (0.043–0.044) |
| GROUP BY tag | 0.168 (0.154–0.172) | 1.23 (1.17–1.25) | 1.56 (1.50–1.58) | 0.301 (0.291–0.303) | 0.095 (0.093–0.096) | 0.308 (0.302–0.313) |
| COUNT(DISTINCT name) | 0.028 (0.026–0.029) | 0.141 (0.136–0.144) | 0.183 (0.173–0.186) | 0.031 (0.031–0.032) | 0.031 (0.031–0.032) | 0.034 (0.033–0.034) |
| DISTINCT tag | 0.106 (0.096–0.108) | 0.837 (0.790–0.840) | 1.02 (1.00–1.03) | 0.310 (0.301–0.316) | 0.105 (0.102–0.107) | 0.319 (0.312–0.322) |
| UNION of tag | 0.217 (0.197–0.219) | 1.26 (1.21–1.28) | 1.56 (1.54–1.58) | 0.380 (0.373–0.384) | 0.175 (0.172–0.180) | 0.388 (0.373–0.390) |
| ORDER BY name LIMIT 50 | 0.161 (0.151–0.163) | 0.0057 (0.0052–0.0058) | 0.0058 (0.0057–0.0061) | 0.0061 (0.0060–0.0063) | 0.0061 (0.0060–0.0061) | 0.0060 (0.0056–0.0062) |
| INSERT of one row | 0.0014 (0.0013–0.0014) | 0.0049 (0.0046–0.0049) | 0.0058 (0.0056–0.0058) | 0.0019 (0.0018–0.0019) | 0.0021 (0.0021–0.0022) | 0.0017 (0.0016–0.0018) |

#### 1,000 rows, mixed

| Shape | S0 | S1 | S2 | S3 | S3g | S4 |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| bulk load | 1.68 (1.64–1.75) | 5.14 (4.80–5.31) | 6.47 (5.94–6.50) | 2.93 (2.75–2.96) | 3.42 (3.11–3.45) | 2.89 (2.74–3.03) |
| build of the index on name | 0.225 (0.220–0.238) | 1.27 (1.23–1.34) | 1.49 (1.46–1.56) | 0.484 (0.460–0.504) | 0.220 (0.207–0.242) | 0.491 (0.467–0.519) |
| build of the unique index on code | 0.244 (0.234–0.255) | 1.11 (1.03–1.14) | 1.31 (1.26–1.35) | 0.458 (0.442–0.469) | 0.188 (0.182–0.207) | 0.435 (0.403–0.448) |
| point lookup by code | 0.0034 (0.0032–0.0035) | 0.0050 (0.0045–0.0051) | 0.0054 (0.0049–0.0055) | 0.0035 (0.0033–0.0035) | 0.0034 (0.0033–0.0036) | 0.0036 (0.0033–0.0037) |
| point lookup by name | 0.0038 (0.0034–0.0038) | 0.0057 (0.0052–0.0058) | 0.0063 (0.0058–0.0064) | 0.0039 (0.0035–0.0039) | 0.0039 (0.0036–0.0040) | 0.0039 (0.0035–0.0040) |
| IN of ten names | 0.013 (0.011–0.013) | 0.037 (0.034–0.038) | 0.044 (0.043–0.045) | 0.014 (0.013–0.014) | 0.014 (0.013–0.014) | 0.014 (0.013–0.014) |
| name <> ? | 0.025 (0.024–0.025) | 0.189 (0.180–0.194) | 0.229 (0.225–0.232) | 0.031 (0.030–0.031) | 0.029 (0.028–0.029) | 0.367 (0.347–0.374) |
| tag = ? | 0.030 (0.029–0.031) | 0.178 (0.170–0.183) | 0.212 (0.211–0.216) | 0.293 (0.290–0.294) | 0.027 (0.027–0.028) | 0.276 (0.263–0.286) |
| range of name | 0.0036 (0.0033–0.0036) | 0.0071 (0.0064–0.0072) | 0.0077 (0.0076–0.0078) | 0.0039 (0.0038–0.0039) | 0.0038 (0.0038–0.0039) | 0.0038 (0.0035–0.0039) |
| join on name | 0.026 (0.026–0.026) | 0.218 (0.204–0.220) | 0.272 (0.268–0.279) | 0.053 (0.053–0.053) | 0.023 (0.023–0.024) | 0.057 (0.057–0.058) |
| GROUP BY name | 0.039 (0.038–0.039) | 0.159 (0.153–0.159) | 0.202 (0.199–0.204) | 0.042 (0.042–0.042) | 0.042 (0.041–0.043) | 0.044 (0.043–0.044) |
| GROUP BY tag | 0.183 (0.179–0.185) | 1.31 (1.28–1.31) | 1.68 (1.61–1.70) | 0.362 (0.357–0.367) | 0.095 (0.095–0.096) | 0.418 (0.400–0.424) |
| COUNT(DISTINCT name) | 0.029 (0.028–0.029) | 0.144 (0.144–0.145) | 0.185 (0.180–0.188) | 0.032 (0.032–0.032) | 0.031 (0.031–0.032) | 0.033 (0.033–0.034) |
| DISTINCT tag | 0.104 (0.103–0.108) | 0.870 (0.839–0.880) | 1.09 (1.06–1.11) | 0.374 (0.368–0.376) | 0.108 (0.107–0.109) | 0.430 (0.418–0.438) |
| UNION of tag | 0.230 (0.224–0.233) | 1.32 (1.28–1.34) | 1.66 (1.64–1.68) | 0.441 (0.433–0.444) | 0.179 (0.179–0.181) | 0.505 (0.491–0.508) |
| ORDER BY name LIMIT 50 | 0.390 (0.375–0.391) | 0.0057 (0.0056–0.0058) | 0.0057 (0.0056–0.0058) | 0.0061 (0.0060–0.0062) | 0.0060 (0.0059–0.0061) | 0.0060 (0.0060–0.0061) |
| INSERT of one row | 0.0015 (0.0015–0.0015) | 0.0052 (0.0051–0.0053) | 0.0060 (0.0059–0.0061) | 0.0020 (0.0020–0.0021) | 0.0024 (0.0024–0.0025) | 0.0022 (0.0020–0.0022) |

#### 100,000 rows, ascii

| Shape | S0 | S1 | S2 | S3 | S3g | S4 |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| bulk load | 171 (166–175) | 738 (720–741) | 856 (851–858) | 213 (212–215) | 250 (249–251) | 210 (207–220) |
| build of the index on name | 22.5 (21.6–22.6) | 218 (213–221) | 253 (249–256) | 40.5 (39.9–41.3) | 21.9 (21.0–22.7) | 37.0 (36.3–51.9) |
| build of the unique index on code | 22.2 (21.7–22.6) | 195 (193–210) | 226 (223–229) | 38.9 (38.1–39.3) | 20.9 (20.6–21.4) | 35.4 (34.7–36.7) |
| point lookup by code | 0.0037 (0.0033–0.0037) | 0.0078 (0.0075–0.0079) | 0.0084 (0.0082–0.0085) | 0.0038 (0.0038–0.0040) | 0.0038 (0.0034–0.0039) | 0.0040 (0.0039–0.0041) |
| point lookup by name | 0.0044 (0.0041–0.0045) | 0.0090 (0.0089–0.0092) | 0.0100 (0.0098–0.010) | 0.0046 (0.0043–0.0046) | 0.0045 (0.0043–0.0046) | 0.0047 (0.0045–0.0048) |
| IN of ten names | 0.014 (0.013–0.015) | 0.057 (0.057–0.058) | 0.066 (0.066–0.067) | 0.015 (0.015–0.015) | 0.015 (0.015–0.015) | 0.016 (0.016–0.016) |
| name <> ? | 2.36 (2.27–2.37) | 26.9 (26.3–27.1) | 30.8 (30.4–30.9) | 3.26 (3.23–3.30) | 3.41 (3.38–3.45) | 28.0 (27.5–28.2) |
| tag = ? | 2.97 (2.93–3.00) | 17.6 (17.0–17.7) | 20.8 (20.5–20.9) | 23.5 (23.4–23.5) | 3.21 (3.16–3.24) | 16.7 (16.3–16.9) |
| range of name | 0.017 (0.017–0.018) | 0.177 (0.174–0.178) | 0.213 (0.208–0.218) | 0.029 (0.029–0.030) | 0.029 (0.028–0.029) | 0.030 (0.028–0.031) |
| join on name | 3.36 (3.28–3.44) | 40.7 (40.3–41.2) | 49.3 (48.8–49.9) | 5.18 (5.16–5.19) | 2.84 (2.82–2.96) | 5.18 (5.13–5.23) |
| GROUP BY name | 3.80 (3.74–3.82) | 22.4 (22.2–22.8) | 26.7 (26.5–27.1) | 4.28 (4.22–4.35) | 4.26 (4.18–4.33) | 4.50 (4.46–4.66) |
| GROUP BY tag | 27.5 (27.2–27.6) | 192 (189–197) | 250 (245–253) | 37.5 (37.3–37.7) | 16.9 (16.5–18.3) | 41.8 (41.2–42.1) |
| COUNT(DISTINCT name) | 2.76 (2.74–2.92) | 21.0 (20.8–21.2) | 25.1 (24.6–25.4) | 3.27 (3.22–3.39) | 3.26 (3.17–3.30) | 3.43 (3.41–3.48) |
| DISTINCT tag | 10.2 (10.1–10.3) | 82.4 (80.5–83.2) | 102 (101–102) | 39.9 (39.6–40.1) | 19.8 (19.4–23.6) | 44.5 (44.0–44.8) |
| UNION of tag | 28.4 (28.3–28.6) | 195 (192–199) | 250 (245–254) | 47.3 (46.8–47.8) | 28.5 (27.5–31.8) | 52.7 (52.4–52.8) |
| ORDER BY name LIMIT 50 | 15.4 (15.0–15.7) | 0.0061 (0.0055–0.0063) | 0.0061 (0.0061–0.0063) | 0.0065 (0.0060–0.0068) | 0.0067 (0.0060–0.0068) | 0.0066 (0.0060–0.0068) |
| INSERT of one row | 0.0016 (0.0015–0.0016) | 0.0076 (0.0075–0.0077) | 0.0090 (0.0088–0.0091) | 0.0020 (0.0020–0.0020) | 0.0023 (0.0023–0.0023) | 0.0020 (0.0019–0.0020) |

#### 100,000 rows, mixed

| Shape | S0 | S1 | S2 | S3 | S3g | S4 |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| bulk load | 184 (183–185) | 768 (761–775) | 901 (889–904) | 236 (234–237) | 281 (278–285) | 242 (241–259) |
| build of the index on name | 23.6 (23.3–24.1) | 237 (235–238) | 274 (273–281) | 46.6 (46.4–47.3) | 21.4 (21.2–22.1) | 49.7 (49.2–50.0) |
| build of the unique index on code | 29.6 (29.2–29.7) | 216 (215–219) | 252 (251–256) | 45.0 (44.4–45.7) | 22.1 (21.1–28.6) | 44.6 (44.4–45.3) |
| point lookup by code | 0.0037 (0.0034–0.0038) | 0.0081 (0.0080–0.0085) | 0.0090 (0.0089–0.0090) | 0.0040 (0.0038–0.0042) | 0.0040 (0.0037–0.0041) | 0.0042 (0.0040–0.0042) |
| point lookup by name | 0.0045 (0.0044–0.0046) | 0.0097 (0.0095–0.010) | 0.011 (0.011–0.011) | 0.0046 (0.0044–0.0047) | 0.0046 (0.0045–0.0047) | 0.0047 (0.0046–0.0048) |
| IN of ten names | 0.015 (0.015–0.015) | 0.062 (0.061–0.063) | 0.072 (0.071–0.073) | 0.016 (0.015–0.016) | 0.016 (0.016–0.017) | 0.017 (0.017–0.017) |
| name <> ? | 2.35 (2.33–2.37) | 29.9 (29.8–30.1) | 33.8 (33.4–34.6) | 3.22 (3.19–3.32) | 3.48 (3.42–3.67) | 40.5 (40.3–40.7) |
| tag = ? | 3.22 (3.20–3.28) | 17.7 (17.4–17.7) | 21.5 (21.1–21.9) | 29.5 (29.3–29.8) | 3.19 (3.17–3.21) | 27.8 (27.6–27.9) |
| range of name | 0.017 (0.017–0.017) | 0.181 (0.177–0.182) | 0.216 (0.215–0.219) | 0.029 (0.029–0.029) | 0.029 (0.028–0.029) | 0.029 (0.029–0.030) |
| join on name | 3.39 (3.38–3.43) | 44.1 (43.5–44.6) | 52.9 (52.3–53.5) | 5.76 (5.74–5.79) | 2.83 (2.80–2.88) | 6.49 (6.47–6.55) |
| GROUP BY name | 3.85 (3.83–3.94) | 25.7 (25.6–25.7) | 30.0 (30.0–30.1) | 4.25 (4.22–4.28) | 4.26 (4.21–4.31) | 4.46 (4.43–4.50) |
| GROUP BY tag | 29.5 (29.5–29.6) | 199 (197–201) | 258 (258–260) | 43.3 (42.9–43.3) | 16.7 (16.3–17.2) | 52.3 (52.0–52.8) |
| COUNT(DISTINCT name) | 2.78 (2.77–2.81) | 24.2 (23.9–24.6) | 28.4 (28.4–28.5) | 3.20 (3.17–3.30) | 3.26 (3.25–3.35) | 3.44 (3.39–3.49) |
| DISTINCT tag | 10.3 (10.1–10.5) | 86.0 (85.4–86.2) | 109 (108–110) | 46.2 (45.7–46.4) | 19.9 (19.5–20.0) | 55.5 (55.1–55.8) |
| UNION of tag | 30.2 (30.1–30.3) | 198 (196–201) | 257 (255–260) | 53.4 (53.4–53.8) | 28.6 (28.1–28.7) | 64.1 (63.9–64.8) |
| ORDER BY name LIMIT 50 | 38.1 (37.8–38.1) | 0.0061 (0.0055–0.0062) | 0.0062 (0.0060–0.0063) | 0.0065 (0.0060–0.0067) | 0.0066 (0.0064–0.0068) | 0.0065 (0.0060–0.0067) |
| INSERT of one row | 0.0016 (0.0016–0.0017) | 0.0079 (0.0076–0.0081) | 0.0093 (0.0092–0.0095) | 0.0021 (0.0021–0.0022) | 0.0026 (0.0025–0.0026) | 0.0020 (0.0020–0.0024) |

### native-8.4

PHP 8.4.29, SQLite 3.55.0, 5 rounds. Milliseconds for one execution: median (lowest–highest).

#### 1,000 rows, ascii

| Shape | S0 | S1 | S2 | S3 | S3g | S4 |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| bulk load | 1.71 (1.68–1.77) | 5.01 (4.93–5.04) | 6.30 (6.25–6.40) | 2.81 (2.78–2.85) | 3.17 (3.14–3.22) | 2.03 (1.99–2.07) |
| build of the index on name | 0.232 (0.205–0.253) | 1.32 (1.30–1.32) | 1.56 (1.53–1.62) | 0.419 (0.410–0.421) | 0.218 (0.208–0.291) | 0.391 (0.377–0.401) |
| build of the unique index on code | 0.211 (0.199–0.221) | 1.15 (1.11–1.17) | 1.33 (1.30–1.36) | 0.394 (0.392–0.396) | 0.189 (0.183–0.215) | 0.349 (0.332–0.356) |
| point lookup by code | 0.0035 (0.0034–0.0036) | 0.0051 (0.0050–0.0051) | 0.0054 (0.0054–0.0055) | 0.0036 (0.0035–0.0037) | 0.0036 (0.0035–0.0037) | 0.0036 (0.0035–0.0037) |
| point lookup by name | 0.0037 (0.0037–0.0038) | 0.0058 (0.0058–0.0058) | 0.0064 (0.0063–0.0065) | 0.0039 (0.0038–0.0040) | 0.0039 (0.0038–0.0040) | 0.0039 (0.0038–0.0040) |
| IN of ten names | 0.013 (0.012–0.013) | 0.038 (0.037–0.038) | 0.044 (0.044–0.045) | 0.013 (0.013–0.014) | 0.013 (0.013–0.013) | 0.014 (0.014–0.014) |
| name <> ? | 0.025 (0.025–0.026) | 0.192 (0.187–0.196) | 0.227 (0.226–0.233) | 0.031 (0.030–0.031) | 0.029 (0.028–0.029) | 0.240 (0.237–0.243) |
| tag = ? | 0.028 (0.028–0.028) | 0.183 (0.182–0.187) | 0.215 (0.209–0.221) | 0.230 (0.227–0.231) | 0.027 (0.026–0.028) | 0.169 (0.166–0.173) |
| range of name | 0.0037 (0.0036–0.0037) | 0.0072 (0.0070–0.0073) | 0.0078 (0.0077–0.0078) | 0.0040 (0.0039–0.0040) | 0.0040 (0.0039–0.0040) | 0.0040 (0.0039–0.0040) |
| join on name | 0.026 (0.026–0.027) | 0.218 (0.214–0.224) | 0.275 (0.273–0.278) | 0.046 (0.046–0.047) | 0.023 (0.023–0.024) | 0.044 (0.044–0.044) |
| GROUP BY name | 0.039 (0.038–0.039) | 0.156 (0.155–0.159) | 0.199 (0.198–0.202) | 0.042 (0.042–0.042) | 0.042 (0.041–0.042) | 0.044 (0.043–0.044) |
| GROUP BY tag | 0.168 (0.167–0.171) | 1.27 (1.25–1.28) | 1.60 (1.59–1.62) | 0.295 (0.292–0.301) | 0.093 (0.093–0.096) | 0.307 (0.305–0.310) |
| COUNT(DISTINCT name) | 0.028 (0.028–0.029) | 0.143 (0.142–0.144) | 0.182 (0.181–0.188) | 0.032 (0.031–0.032) | 0.031 (0.031–0.032) | 0.034 (0.033–0.034) |
| DISTINCT tag | 0.106 (0.105–0.107) | 0.858 (0.853–0.873) | 1.04 (1.03–1.08) | 0.307 (0.300–0.312) | 0.104 (0.102–0.106) | 0.319 (0.316–0.323) |
| UNION of tag | 0.216 (0.215–0.217) | 1.30 (1.29–1.32) | 1.61 (1.58–1.62) | 0.373 (0.368–0.376) | 0.174 (0.173–0.178) | 0.388 (0.385–0.390) |
| ORDER BY name LIMIT 50 | 0.165 (0.162–0.168) | 0.0059 (0.0058–0.0060) | 0.0059 (0.0058–0.0061) | 0.0063 (0.0062–0.0063) | 0.0062 (0.0062–0.0063) | 0.0063 (0.0062–0.0065) |
| INSERT of one row | 0.0015 (0.0015–0.0015) | 0.0051 (0.0050–0.0051) | 0.0059 (0.0059–0.0063) | 0.0019 (0.0019–0.0019) | 0.0022 (0.0022–0.0022) | 0.0018 (0.0018–0.0019) |

#### 1,000 rows, mixed

| Shape | S0 | S1 | S2 | S3 | S3g | S4 |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| bulk load | 1.78 (1.74–1.85) | 5.30 (5.22–5.41) | 6.65 (6.55–6.68) | 3.06 (3.03–3.09) | 3.54 (3.41–3.57) | 3.14 (3.11–3.29) |
| build of the index on name | 0.231 (0.218–0.254) | 1.35 (1.33–1.39) | 1.59 (1.58–1.60) | 0.487 (0.480–0.490) | 0.213 (0.208–0.228) | 0.513 (0.502–0.554) |
| build of the unique index on code | 0.248 (0.239–0.268) | 1.19 (1.14–1.21) | 1.41 (1.39–1.43) | 0.459 (0.455–0.466) | 0.196 (0.180–0.217) | 0.442 (0.415–0.455) |
| point lookup by code | 0.0035 (0.0035–0.0036) | 0.0052 (0.0051–0.0052) | 0.0055 (0.0054–0.0056) | 0.0036 (0.0036–0.0037) | 0.0036 (0.0035–0.0037) | 0.0036 (0.0036–0.0038) |
| point lookup by name | 0.0038 (0.0038–0.0039) | 0.0060 (0.0059–0.0060) | 0.0065 (0.0064–0.0065) | 0.0039 (0.0039–0.0040) | 0.0039 (0.0039–0.0040) | 0.0040 (0.0039–0.0040) |
| IN of ten names | 0.013 (0.013–0.013) | 0.038 (0.038–0.040) | 0.045 (0.044–0.046) | 0.014 (0.014–0.014) | 0.014 (0.014–0.014) | 0.015 (0.015–0.015) |
| name <> ? | 0.025 (0.025–0.026) | 0.194 (0.191–0.202) | 0.230 (0.227–0.233) | 0.031 (0.030–0.035) | 0.029 (0.029–0.029) | 0.368 (0.364–0.373) |
| tag = ? | 0.031 (0.030–0.032) | 0.186 (0.179–0.189) | 0.218 (0.216–0.219) | 0.290 (0.285–0.291) | 0.027 (0.027–0.028) | 0.275 (0.274–0.282) |
| range of name | 0.0037 (0.0036–0.0039) | 0.0072 (0.0071–0.0075) | 0.0078 (0.0077–0.0079) | 0.0039 (0.0039–0.0040) | 0.0039 (0.0039–0.0040) | 0.0039 (0.0039–0.0040) |
| join on name | 0.026 (0.026–0.027) | 0.223 (0.221–0.231) | 0.277 (0.274–0.280) | 0.052 (0.052–0.053) | 0.023 (0.023–0.024) | 0.057 (0.057–0.057) |
| GROUP BY name | 0.040 (0.039–0.040) | 0.161 (0.161–0.170) | 0.204 (0.203–0.205) | 0.042 (0.041–0.045) | 0.042 (0.042–0.042) | 0.044 (0.043–0.044) |
| GROUP BY tag | 0.184 (0.182–0.192) | 1.34 (1.31–1.35) | 1.71 (1.68–1.99) | 0.358 (0.351–0.368) | 0.094 (0.093–0.100) | 0.414 (0.412–0.421) |
| COUNT(DISTINCT name) | 0.029 (0.028–0.029) | 0.148 (0.146–0.149) | 0.189 (0.186–0.220) | 0.032 (0.032–0.036) | 0.032 (0.031–0.032) | 0.033 (0.033–0.034) |
| DISTINCT tag | 0.105 (0.103–0.106) | 0.897 (0.890–0.921) | 1.13 (1.12–1.14) | 0.373 (0.370–0.375) | 0.107 (0.105–0.109) | 0.425 (0.422–0.434) |
| UNION of tag | 0.231 (0.229–0.231) | 1.36 (1.36–1.37) | 1.70 (1.70–1.72) | 0.444 (0.438–0.447) | 0.178 (0.177–0.180) | 0.506 (0.499–0.515) |
| ORDER BY name LIMIT 50 | 0.393 (0.391–0.406) | 0.0059 (0.0059–0.0060) | 0.0059 (0.0059–0.0060) | 0.0064 (0.0063–0.0064) | 0.0063 (0.0061–0.0063) | 0.0063 (0.0062–0.0063) |
| INSERT of one row | 0.0016 (0.0015–0.0016) | 0.0054 (0.0053–0.0055) | 0.0063 (0.0062–0.0063) | 0.0021 (0.0021–0.0022) | 0.0025 (0.0025–0.0025) | 0.0023 (0.0022–0.0023) |

#### 100,000 rows, ascii

| Shape | S0 | S1 | S2 | S3 | S3g | S4 |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| bulk load | 179 (177–179) | 750 (749–751) | 890 (881–894) | 217 (214–222) | 257 (253–268) | 215 (213–218) |
| build of the index on name | 22.5 (22.1–22.6) | 219 (217–223) | 258 (254–259) | 39.5 (38.8–39.7) | 21.2 (21.1–22.2) | 37.1 (36.8–37.6) |
| build of the unique index on code | 22.2 (21.8–22.5) | 199 (198–205) | 234 (233–239) | 38.0 (37.8–38.9) | 21.0 (20.6–21.3) | 34.9 (34.7–35.8) |
| point lookup by code | 0.0038 (0.0037–0.0038) | 0.0080 (0.0080–0.0081) | 0.0088 (0.0087–0.0088) | 0.0039 (0.0039–0.0040) | 0.0038 (0.0037–0.0040) | 0.0041 (0.0040–0.0042) |
| point lookup by name | 0.0045 (0.0045–0.0046) | 0.0093 (0.0091–0.0094) | 0.010 (0.010–0.010) | 0.0046 (0.0046–0.0047) | 0.0047 (0.0046–0.0048) | 0.0048 (0.0047–0.0049) |
| IN of ten names | 0.015 (0.015–0.015) | 0.058 (0.058–0.059) | 0.068 (0.068–0.070) | 0.015 (0.015–0.016) | 0.016 (0.015–0.016) | 0.016 (0.016–0.017) |
| name <> ? | 2.34 (2.32–2.37) | 26.9 (26.8–27.0) | 31.2 (30.7–31.2) | 3.25 (3.18–3.26) | 3.47 (3.42–3.58) | 27.9 (27.5–28.3) |
| tag = ? | 2.96 (2.93–2.98) | 18.0 (17.8–18.1) | 21.9 (21.6–22.0) | 22.6 (22.5–22.8) | 3.21 (3.17–3.29) | 16.8 (16.4–16.9) |
| range of name | 0.018 (0.017–0.018) | 0.177 (0.174–0.185) | 0.221 (0.216–0.222) | 0.029 (0.029–0.030) | 0.029 (0.028–0.029) | 0.030 (0.029–0.030) |
| join on name | 3.36 (3.35–3.37) | 41.5 (41.1–41.6) | 50.0 (49.6–50.3) | 5.09 (5.01–5.12) | 2.86 (2.81–3.02) | 5.21 (5.14–5.25) |
| GROUP BY name | 3.80 (3.76–3.89) | 22.8 (22.7–22.9) | 26.9 (26.8–27.1) | 4.25 (4.15–4.45) | 4.23 (4.20–4.53) | 4.44 (4.41–4.45) |
| GROUP BY tag | 27.6 (27.5–27.9) | 197 (195–200) | 258 (257–261) | 36.4 (36.1–36.8) | 16.9 (16.4–17.2) | 41.7 (41.2–41.9) |
| COUNT(DISTINCT name) | 2.76 (2.74–2.85) | 21.3 (21.2–21.4) | 25.3 (25.2–25.4) | 3.21 (3.19–3.38) | 3.25 (3.21–3.32) | 3.39 (3.36–3.45) |
| DISTINCT tag | 10.2 (10.2–10.3) | 83.5 (82.9–84.3) | 106 (105–108) | 38.9 (38.3–39.3) | 19.2 (18.9–20.0) | 44.4 (44.2–44.7) |
| UNION of tag | 28.5 (28.3–28.6) | 200 (196–201) | 256 (255–260) | 46.9 (46.4–47.7) | 28.2 (27.8–28.7) | 52.5 (52.4–52.8) |
| ORDER BY name LIMIT 50 | 15.6 (15.5–15.8) | 0.0063 (0.0063–0.0065) | 0.0064 (0.0063–0.0064) | 0.0068 (0.0068–0.0069) | 0.0069 (0.0068–0.0069) | 0.0068 (0.0068–0.0069) |
| INSERT of one row | 0.0016 (0.0016–0.0017) | 0.0079 (0.0078–0.0080) | 0.0092 (0.0090–0.0093) | 0.0020 (0.0020–0.0021) | 0.0023 (0.0023–0.0024) | 0.0020 (0.0020–0.0020) |

#### 100,000 rows, mixed

| Shape | S0 | S1 | S2 | S3 | S3g | S4 |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| bulk load | 190 (190–192) | 789 (785–796) | 914 (909–928) | 242 (239–251) | 286 (284–296) | 251 (248–272) |
| build of the index on name | 23.5 (23.2–23.9) | 242 (241–244) | 279 (272–281) | 45.8 (45.4–45.9) | 21.9 (20.5–22.2) | 49.4 (48.6–50.8) |
| build of the unique index on code | 29.4 (28.8–29.6) | 221 (219–236) | 257 (254–262) | 43.9 (43.7–45.3) | 21.7 (21.0–22.5) | 44.7 (44.3–45.7) |
| point lookup by code | 0.0038 (0.0037–0.0040) | 0.0084 (0.0083–0.0085) | 0.0091 (0.0090–0.0092) | 0.0041 (0.0040–0.0042) | 0.0041 (0.0040–0.0043) | 0.0043 (0.0042–0.0043) |
| point lookup by name | 0.0046 (0.0045–0.0048) | 0.010 (0.0097–0.010) | 0.011 (0.011–0.011) | 0.0047 (0.0046–0.0047) | 0.0048 (0.0047–0.0048) | 0.0048 (0.0047–0.0049) |
| IN of ten names | 0.015 (0.015–0.015) | 0.063 (0.062–0.064) | 0.072 (0.071–0.073) | 0.016 (0.016–0.017) | 0.017 (0.016–0.017) | 0.017 (0.017–0.017) |
| name <> ? | 2.34 (2.33–2.38) | 30.5 (30.2–30.6) | 34.0 (33.6–34.2) | 3.24 (3.18–3.66) | 3.50 (3.48–3.55) | 40.6 (40.1–43.9) |
| tag = ? | 3.23 (3.20–3.26) | 18.1 (18.0–18.3) | 21.7 (21.6–22.0) | 29.1 (28.6–29.2) | 3.19 (3.18–3.26) | 28.0 (27.5–28.2) |
| range of name | 0.017 (0.017–0.018) | 0.182 (0.181–0.184) | 0.218 (0.216–0.222) | 0.029 (0.028–0.032) | 0.029 (0.028–0.030) | 0.030 (0.029–0.030) |
| join on name | 3.40 (3.36–3.43) | 44.8 (44.6–44.9) | 53.3 (53.1–53.6) | 5.68 (5.64–5.78) | 2.85 (2.81–2.86) | 6.54 (6.48–6.55) |
| GROUP BY name | 3.88 (3.84–3.96) | 26.0 (26.0–26.3) | 30.3 (30.2–30.6) | 4.25 (4.22–4.62) | 4.29 (4.24–4.34) | 4.48 (4.43–4.61) |
| GROUP BY tag | 29.6 (29.4–29.7) | 204 (204–206) | 263 (262–266) | 42.3 (42.1–43.3) | 16.7 (16.6–17.1) | 52.7 (52.0–53.0) |
| COUNT(DISTINCT name) | 2.78 (2.77–2.84) | 24.8 (24.5–25.0) | 28.6 (28.4–28.7) | 3.18 (3.13–3.59) | 3.31 (3.27–3.41) | 3.42 (3.36–3.44) |
| DISTINCT tag | 10.2 (10.1–10.3) | 89.8 (89.2–90.5) | 112 (111–113) | 45.5 (45.3–46.1) | 20.0 (19.3–21.2) | 55.4 (55.1–55.7) |
| UNION of tag | 30.4 (30.1–30.6) | 204 (204–208) | 266 (262–268) | 53.2 (52.9–54.2) | 28.5 (28.0–30.8) | 63.9 (63.8–64.7) |
| ORDER BY name LIMIT 50 | 38.6 (38.4–39.0) | 0.0063 (0.0061–0.0063) | 0.0063 (0.0062–0.0065) | 0.0068 (0.0068–0.0073) | 0.0068 (0.0068–0.0084) | 0.0068 (0.0068–0.0069) |
| INSERT of one row | 0.0017 (0.0017–0.0017) | 0.0082 (0.0081–0.0083) | 0.0096 (0.0094–0.0098) | 0.0022 (0.0021–0.0022) | 0.0027 (0.0026–0.0028) | 0.0021 (0.0021–0.0022) |

### wasm-8.3

PHP 8.3.37, SQLite 3.51.0, 3 rounds. Milliseconds for one execution: median (lowest–highest).

#### 1,000 rows, ascii

| Shape | S0 | S1 | S2 | S3 | S3g | S4 |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| bulk load | 9.46 (8.60–12.3) | 21.0 (20.8–21.7) | 25.3 (25.3–26.4) | 15.5 (15.1–20.5) | 16.8 (16.8–17.4) | 10.4 (10.4–10.5) |
| build of the index on name | 1.14 (1.00–1.23) | 3.30 (3.25–3.34) | 3.83 (3.82–4.81) | 1.87 (1.70–3.97) | 0.824 (0.821–0.829) | 1.84 (1.79–1.84) |
| build of the unique index on code | 1.04 (0.916–2.85) | 2.79 (2.78–2.81) | 3.32 (3.29–3.35) | 1.73 (1.49–3.06) | 2.53 (2.47–4.46) | 1.61 (1.57–1.62) |
| point lookup by code | 0.017 (0.017–0.017) | 0.020 (0.020–0.020) | 0.021 (0.020–0.022) | 0.017 (0.017–0.018) | 0.017 (0.017–0.018) | 0.018 (0.017–0.018) |
| point lookup by name | 0.015 (0.014–0.015) | 0.019 (0.019–0.019) | 0.020 (0.019–0.020) | 0.015 (0.014–0.015) | 0.015 (0.015–0.016) | 0.015 (0.015–0.015) |
| IN of ten names | 0.039 (0.039–0.039) | 0.089 (0.089–0.091) | 0.106 (0.105–0.106) | 0.038 (0.038–0.040) | 0.039 (0.039–0.040) | 0.042 (0.042–0.043) |
| name <> ? | 0.104 (0.104–0.106) | 0.438 (0.434–0.456) | 0.544 (0.543–0.544) | 0.134 (0.133–0.138) | 0.105 (0.105–0.108) | 0.708 (0.704–0.711) |
| tag = ? | 0.114 (0.111–0.115) | 0.426 (0.421–0.442) | 0.524 (0.523–0.526) | 0.695 (0.692–0.700) | 0.101 (0.101–0.104) | 0.439 (0.438–0.440) |
| range of name | 0.013 (0.013–0.013) | 0.021 (0.020–0.021) | 0.023 (0.022–0.023) | 0.014 (0.014–0.014) | 0.014 (0.014–0.014) | 0.014 (0.014–0.015) |
| join on name | 0.100 (0.100–0.101) | 0.498 (0.497–0.518) | 0.641 (0.640–0.644) | 0.158 (0.158–0.159) | 0.090 (0.090–0.091) | 0.160 (0.158–0.163) |
| GROUP BY name | 0.169 (0.166–0.170) | 0.400 (0.400–0.416) | 0.505 (0.504–0.507) | 0.194 (0.192–0.196) | 0.195 (0.192–0.198) | 0.217 (0.217–0.218) |
| GROUP BY tag | 0.662 (0.657–0.663) | 3.13 (3.12–3.23) | 4.06 (4.05–4.07) | 0.918 (0.918–0.926) | 0.311 (0.307–0.313) | 0.988 (0.985–0.991) |
| COUNT(DISTINCT name) | 0.120 (0.120–0.121) | 0.354 (0.350–0.366) | 0.451 (0.448–0.454) | 0.136 (0.134–0.136) | 0.141 (0.138–0.142) | 0.163 (0.162–0.164) |
| DISTINCT tag | 0.348 (0.345–0.355) | 2.04 (2.02–2.11) | 2.61 (2.60–2.61) | 0.927 (0.918–0.929) | 0.325 (0.323–0.327) | 1.00 (0.995–1.00) |
| UNION of tag | 0.611 (0.605–0.613) | 2.28 (2.26–2.33) | 2.84 (2.84–2.85) | 1.18 (1.18–1.18) | 0.591 (0.587–0.596) | 1.31 (1.30–1.31) |
| ORDER BY name LIMIT 50 | 0.505 (0.500–0.515) | 0.019 (0.019–0.020) | 0.019 (0.018–0.019) | 0.020 (0.020–0.020) | 0.020 (0.020–0.020) | 0.021 (0.020–0.021) |
| INSERT of one row | 0.0045 (0.0045–0.0045) | 0.012 (0.012–0.012) | 0.014 (0.014–0.014) | 0.0055 (0.0055–0.0055) | 0.0065 (0.0064–0.0065) | 0.0054 (0.0054–0.0055) |

#### 1,000 rows, mixed

| Shape | S0 | S1 | S2 | S3 | S3g | S4 |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| bulk load | 12.7 (9.56–12.9) | 23.9 (22.6–24.5) | 26.9 (25.9–27.4) | 16.6 (16.6–17.7) | 21.3 (18.5–23.9) | 19.4 (17.2–20.5) |
| build of the index on name | 1.16 (1.11–1.49) | 3.30 (3.16–3.46) | 3.84 (3.79–3.90) | 2.11 (2.08–3.38) | 0.780 (0.747–0.785) | 2.11 (2.10–2.41) |
| build of the unique index on code | 1.07 (1.05–2.52) | 2.76 (2.75–2.77) | 3.35 (3.33–3.37) | 3.76 (1.99–4.25) | 0.711 (0.630–1.61) | 1.66 (1.60–3.81) |
| point lookup by code | 0.017 (0.017–0.018) | 0.021 (0.020–0.021) | 0.021 (0.021–0.022) | 0.018 (0.018–0.018) | 0.018 (0.017–0.018) | 0.018 (0.018–0.019) |
| point lookup by name | 0.014 (0.014–0.015) | 0.019 (0.019–0.019) | 0.020 (0.020–0.020) | 0.016 (0.015–0.016) | 0.015 (0.015–0.016) | 0.016 (0.015–0.016) |
| IN of ten names | 0.039 (0.039–0.040) | 0.091 (0.091–0.091) | 0.107 (0.106–0.107) | 0.041 (0.041–0.041) | 0.041 (0.041–0.043) | 0.045 (0.045–0.045) |
| name <> ? | 0.105 (0.104–0.107) | 0.438 (0.437–0.440) | 0.542 (0.538–0.544) | 0.136 (0.135–0.136) | 0.109 (0.109–0.111) | 1.06 (1.05–1.08) |
| tag = ? | 0.119 (0.119–0.120) | 0.422 (0.421–0.424) | 0.519 (0.518–0.523) | 0.843 (0.829–0.853) | 0.103 (0.101–0.103) | 0.773 (0.769–0.773) |
| range of name | 0.014 (0.013–0.014) | 0.021 (0.020–0.021) | 0.022 (0.022–0.022) | 0.014 (0.014–0.014) | 0.014 (0.014–0.014) | 0.014 (0.014–0.015) |
| join on name | 0.100 (0.100–0.101) | 0.501 (0.500–0.505) | 0.641 (0.640–0.642) | 0.175 (0.172–0.176) | 0.090 (0.090–0.090) | 0.195 (0.194–0.201) |
| GROUP BY name | 0.168 (0.167–0.170) | 0.406 (0.403–0.407) | 0.504 (0.502–0.519) | 0.196 (0.195–0.197) | 0.195 (0.194–0.197) | 0.218 (0.216–0.220) |
| GROUP BY tag | 0.696 (0.677–0.696) | 3.19 (3.18–3.20) | 4.13 (4.12–4.13) | 1.08 (1.07–1.08) | 0.310 (0.310–0.312) | 1.31 (1.30–1.33) |
| COUNT(DISTINCT name) | 0.120 (0.119–0.122) | 0.353 (0.353–0.355) | 0.451 (0.450–0.453) | 0.137 (0.136–0.138) | 0.142 (0.140–0.142) | 0.162 (0.160–0.163) |
| DISTINCT tag | 0.344 (0.343–0.399) | 2.05 (2.05–2.05) | 2.63 (2.62–2.64) | 1.08 (1.07–1.08) | 0.324 (0.324–0.326) | 1.32 (1.30–1.35) |
| UNION of tag | 0.592 (0.589–0.610) | 2.29 (2.29–2.29) | 2.86 (2.85–2.87) | 1.33 (1.33–1.34) | 0.585 (0.582–0.588) | 1.62 (1.61–1.65) |
| ORDER BY name LIMIT 50 | 0.778 (0.768–0.787) | 0.019 (0.019–0.020) | 0.019 (0.019–0.020) | 0.020 (0.020–0.020) | 0.020 (0.020–0.020) | 0.020 (0.020–0.021) |
| INSERT of one row | 0.0050 (0.0048–0.0050) | 0.013 (0.013–0.013) | 0.015 (0.015–0.015) | 0.0063 (0.0063–0.0064) | 0.0073 (0.0073–0.0073) | 0.0068 (0.0067–0.0068) |

#### 100,000 rows, ascii

| Shape | S0 | S1 | S2 | S3 | S3g | S4 |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| bulk load | 540 (536–540) | 1719 (1697–1730) | 2041 (2035–2056) | 619 (613–621) | 712 (697–713) | 630 (626–630) |
| build of the index on name | 66.1 (65.7–66.9) | 501 (491–508) | 592 (587–593) | 101 (100–103) | 39.5 (38.3–39.7) | 101 (101–102) |
| build of the unique index on code | 64.8 (64.5–65.7) | 478 (476–486) | 571 (566–571) | 102 (102–104) | 41.3 (41.2–41.5) | 94.1 (94.0–95.7) |
| point lookup by code | 0.018 (0.017–0.018) | 0.025 (0.025–0.026) | 0.028 (0.027–0.028) | 0.017 (0.017–0.018) | 0.017 (0.016–0.018) | 0.018 (0.017–0.018) |
| point lookup by name | 0.015 (0.015–0.015) | 0.024 (0.024–0.025) | 0.027 (0.027–0.028) | 0.015 (0.015–0.016) | 0.015 (0.015–0.015) | 0.016 (0.015–0.016) |
| IN of ten names | 0.042 (0.042–0.043) | 0.136 (0.134–0.137) | 0.159 (0.159–0.160) | 0.041 (0.041–0.041) | 0.041 (0.039–0.041) | 0.047 (0.046–0.047) |
| name <> ? | 9.06 (8.87–9.11) | 63.5 (62.7–64.5) | 74.4 (74.1–74.6) | 13.0 (13.0–13.8) | 10.2 (10.1–10.2) | 85.3 (85.3–85.8) |
| tag = ? | 11.0 (10.6–11.2) | 41.9 (41.4–42.1) | 51.3 (51.2–52.3) | 68.5 (68.2–68.9) | 9.59 (9.53–9.60) | 44.0 (43.8–44.1) |
| range of name | 0.096 (0.094–0.096) | 0.432 (0.430–0.436) | 0.534 (0.531–0.534) | 0.131 (0.127–0.132) | 0.127 (0.124–0.129) | 0.144 (0.142–0.144) |
| join on name | 13.2 (13.1–13.3) | 95.8 (95.7–97.1) | 118 (118–118) | 17.3 (17.3–17.5) | 10.5 (10.4–10.5) | 19.3 (19.2–19.7) |
| GROUP BY name | 15.8 (15.7–15.9) | 58.1 (57.3–58.8) | 69.0 (68.4–69.0) | 18.6 (18.5–18.6) | 18.6 (18.5–18.6) | 20.5 (20.3–20.7) |
| GROUP BY tag | 103 (103–104) | 494 (490–499) | 655 (654–655) | 103 (102–103) | 42.2 (41.9–42.3) | 136 (135–136) |
| COUNT(DISTINCT name) | 11.1 (11.1–11.2) | 52.7 (52.1–53.8) | 63.5 (63.4–63.5) | 13.2 (13.1–13.2) | 13.3 (13.2–13.6) | 15.4 (15.3–15.6) |
| DISTINCT tag | 33.2 (33.0–34.0) | 199 (199–202) | 255 (255–256) | 104 (103–104) | 43.3 (42.6–43.4) | 135 (135–136) |
| UNION of tag | 60.3 (59.8–60.7) | 223 (223–224) | 279 (279–280) | 129 (129–131) | 70.6 (70.4–71.0) | 167 (167–167) |
| ORDER BY name LIMIT 50 | 47.6 (47.5–48.0) | 0.020 (0.020–0.025) | 0.024 (0.020–0.024) | 0.026 (0.025–0.027) | 0.027 (0.026–0.027) | 0.027 (0.026–0.027) |
| INSERT of one row | 0.0052 (0.0052–0.0052) | 0.018 (0.018–0.018) | 0.022 (0.021–0.022) | 0.0059 (0.0058–0.0059) | 0.0065 (0.0063–0.0066) | 0.0061 (0.0061–0.0061) |

#### 100,000 rows, mixed

| Shape | S0 | S1 | S2 | S3 | S3g | S4 |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| bulk load | 580 (580–582) | 1803 (1798–1804) | 2128 (2127–2128) | 688 (686–688) | 787 (787–790) | 743 (743–745) |
| build of the index on name | 68.6 (68.4–69.2) | 567 (565–572) | 665 (665–669) | 115 (115–117) | 39.5 (39.4–39.6) | 136 (136–137) |
| build of the unique index on code | 91.0 (90.7–93.1) | 527 (524–531) | 623 (621–633) | 117 (115–118) | 41.6 (41.4–41.8) | 126 (126–127) |
| point lookup by code | 0.017 (0.017–0.018) | 0.027 (0.027–0.028) | 0.029 (0.028–0.029) | 0.017 (0.017–0.018) | 0.017 (0.017–0.018) | 0.017 (0.017–0.018) |
| point lookup by name | 0.016 (0.015–0.016) | 0.026 (0.026–0.026) | 0.028 (0.028–0.029) | 0.015 (0.015–0.015) | 0.015 (0.015–0.015) | 0.015 (0.015–0.016) |
| IN of ten names | 0.043 (0.043–0.043) | 0.147 (0.145–0.149) | 0.169 (0.168–0.170) | 0.043 (0.043–0.044) | 0.043 (0.043–0.045) | 0.048 (0.048–0.049) |
| name <> ? | 9.07 (9.06–9.07) | 71.7 (71.5–72.4) | 82.3 (82.0–82.3) | 13.1 (13.0–13.1) | 9.99 (9.56–10.0) | 120 (120–120) |
| tag = ? | 11.2 (11.1–11.3) | 41.4 (41.2–41.8) | 51.0 (51.0–51.1) | 83.4 (83.2–84.9) | 9.60 (9.12–9.60) | 76.0 (75.9–76.2) |
| range of name | 0.093 (0.093–0.095) | 0.433 (0.432–0.436) | 0.530 (0.527–0.533) | 0.128 (0.126–0.129) | 0.128 (0.122–0.128) | 0.144 (0.144–0.145) |
| join on name | 12.7 (12.7–12.8) | 103 (103–103) | 125 (125–125) | 18.7 (18.7–19.1) | 9.99 (9.81–10.0) | 22.6 (22.6–22.9) |
| GROUP BY name | 15.9 (15.8–16.0) | 66.3 (66.0–66.9) | 77.0 (76.8–77.1) | 18.7 (18.6–18.7) | 18.4 (18.3–18.5) | 20.5 (20.5–20.6) |
| GROUP BY tag | 107 (107–108) | 499 (498–499) | 663 (661–666) | 117 (117–119) | 42.2 (42.1–42.3) | 169 (169–169) |
| COUNT(DISTINCT name) | 11.2 (11.1–11.2) | 61.3 (60.6–61.6) | 71.4 (71.4–71.9) | 13.1 (12.6–13.1) | 13.4 (13.2–13.4) | 15.4 (15.4–15.5) |
| DISTINCT tag | 33.7 (33.2–33.7) | 202 (202–203) | 260 (258–261) | 118 (118–120) | 43.8 (43.7–43.8) | 169 (169–169) |
| UNION of tag | 59.8 (59.1–60.3) | 226 (226–226) | 285 (283–285) | 144 (143–147) | 70.5 (70.1–70.7) | 199 (198–200) |
| ORDER BY name LIMIT 50 | 74.0 (73.7–74.6) | 0.021 (0.020–0.025) | 0.021 (0.021–0.021) | 0.026 (0.025–0.032) | 0.027 (0.026–0.027) | 0.027 (0.027–0.028) |
| INSERT of one row | 0.0054 (0.0054–0.0056) | 0.019 (0.019–0.019) | 0.022 (0.022–0.022) | 0.0063 (0.0062–0.0064) | 0.0074 (0.0073–0.0075) | 0.0064 (0.0064–0.0065) |

### Times slower than S0 in wasm-8.3

The median of a strategy over the median of S0. In bold what the protocol flags: with ASCII data, a common shape (bulk load, point lookup by code, point lookup by name, join on name, INSERT of one row) more than 1.5 times slower or with any call of PHP, and any other shape more than 3 times slower.

#### 1,000 rows, ascii

| Shape | S1 | S2 | S3 | S3g | S4 |
| --- | ---: | ---: | ---: | ---: | ---: |
| bulk load | **2.22** | **2.68** | **1.64** | **1.78** | 1.10 |
| build of the index on name | 2.90 | **3.36** | 1.64 | 0.72 | 1.61 |
| build of the unique index on code | 2.68 | **3.19** | 1.67 | 2.43 | 1.55 |
| point lookup by code | **1.18** | **1.24** | 1.01 | 1.02 | 1.03 |
| point lookup by name | **1.28** | **1.37** | 1.04 | 1.05 | 1.06 |
| IN of ten names | 2.31 | 2.74 | 0.99 | 1.02 | 1.09 |
| name <> ? | **4.19** | **5.20** | 1.28 | 1.01 | **6.78** |
| tag = ? | **3.75** | **4.61** | **6.12** | 0.89 | **3.86** |
| range of name | 1.54 | 1.68 | 1.04 | 1.05 | 1.07 |
| join on name | **5.00** | **6.42** | **1.59** | 0.91 | **1.60** |
| GROUP BY name | 2.37 | 2.99 | 1.15 | 1.16 | 1.29 |
| GROUP BY tag | **4.72** | **6.12** | 1.39 | 0.47 | 1.49 |
| COUNT(DISTINCT name) | 2.95 | **3.75** | 1.13 | 1.17 | 1.36 |
| DISTINCT tag | **5.87** | **7.50** | 2.67 | 0.93 | 2.88 |
| UNION of tag | **3.73** | **4.66** | 1.93 | 0.97 | 2.15 |
| ORDER BY name LIMIT 50 | 0.04 | 0.04 | 0.04 | 0.04 | 0.04 |
| INSERT of one row | **2.65** | **3.13** | **1.22** | **1.42** | 1.19 |

#### 1,000 rows, mixed

| Shape | S1 | S2 | S3 | S3g | S4 |
| --- | ---: | ---: | ---: | ---: | ---: |
| bulk load | 1.88 | 2.12 | 1.30 | 1.68 | 1.52 |
| build of the index on name | 2.85 | 3.31 | 1.82 | 0.67 | 1.82 |
| build of the unique index on code | 2.57 | 3.12 | 3.50 | 0.66 | 1.54 |
| point lookup by code | 1.22 | 1.24 | 1.05 | 1.05 | 1.06 |
| point lookup by name | 1.30 | 1.40 | 1.07 | 1.07 | 1.07 |
| IN of ten names | 2.30 | 2.72 | 1.04 | 1.05 | 1.15 |
| name <> ? | 4.16 | 5.15 | 1.29 | 1.04 | 10 |
| tag = ? | 3.55 | 4.36 | 7.09 | 0.87 | 6.50 |
| range of name | 1.52 | 1.66 | 1.04 | 1.03 | 1.07 |
| join on name | 5.00 | 6.39 | 1.75 | 0.90 | 1.94 |
| GROUP BY name | 2.42 | 3.00 | 1.16 | 1.16 | 1.30 |
| GROUP BY tag | 4.58 | 5.93 | 1.55 | 0.45 | 1.88 |
| COUNT(DISTINCT name) | 2.93 | 3.75 | 1.14 | 1.18 | 1.34 |
| DISTINCT tag | 5.97 | 7.65 | 3.14 | 0.94 | 3.85 |
| UNION of tag | 3.87 | 4.83 | 2.25 | 0.99 | 2.73 |
| ORDER BY name LIMIT 50 | 0.02 | 0.03 | 0.03 | 0.03 | 0.03 |
| INSERT of one row | 2.57 | 3.02 | 1.28 | 1.48 | 1.36 |

#### 100,000 rows, ascii

| Shape | S1 | S2 | S3 | S3g | S4 |
| --- | ---: | ---: | ---: | ---: | ---: |
| bulk load | **3.19** | **3.78** | **1.15** | **1.32** | 1.17 |
| build of the index on name | **7.57** | **8.95** | 1.52 | 0.60 | 1.53 |
| build of the unique index on code | **7.38** | **8.80** | 1.57 | 0.64 | 1.45 |
| point lookup by code | **1.41** | **1.57** | 0.98 | 0.97 | 0.99 |
| point lookup by name | **1.58** | **1.78** | 0.99 | 0.95 | 1.01 |
| IN of ten names | **3.20** | **3.75** | 0.96 | 0.97 | 1.10 |
| name <> ? | **7.01** | **8.21** | 1.44 | 1.12 | **9.42** |
| tag = ? | **3.80** | **4.65** | **6.21** | 0.87 | **3.99** |
| range of name | **4.51** | **5.58** | 1.37 | 1.32 | 1.50 |
| join on name | **7.24** | **8.90** | **1.30** | 0.79 | 1.46 |
| GROUP BY name | **3.69** | **4.37** | 1.18 | 1.18 | 1.30 |
| GROUP BY tag | **4.77** | **6.33** | 0.99 | 0.41 | 1.32 |
| COUNT(DISTINCT name) | **4.75** | **5.72** | 1.19 | 1.20 | 1.39 |
| DISTINCT tag | **6.01** | **7.69** | **3.12** | 1.30 | **4.07** |
| UNION of tag | **3.70** | **4.64** | 2.15 | 1.17 | 2.77 |
| ORDER BY name LIMIT 50 | <0.01 | <0.01 | <0.01 | <0.01 | <0.01 |
| INSERT of one row | **3.46** | **4.16** | **1.14** | **1.27** | 1.18 |

#### 100,000 rows, mixed

| Shape | S1 | S2 | S3 | S3g | S4 |
| --- | ---: | ---: | ---: | ---: | ---: |
| bulk load | 3.11 | 3.67 | 1.19 | 1.36 | 1.28 |
| build of the index on name | 8.26 | 9.69 | 1.68 | 0.58 | 1.99 |
| build of the unique index on code | 5.79 | 6.84 | 1.29 | 0.46 | 1.39 |
| point lookup by code | 1.54 | 1.65 | 0.98 | 1.00 | 1.00 |
| point lookup by name | 1.65 | 1.82 | 0.96 | 0.97 | 0.98 |
| IN of ten names | 3.42 | 3.94 | 1.01 | 1.01 | 1.12 |
| name <> ? | 7.91 | 9.07 | 1.44 | 1.10 | 13 |
| tag = ? | 3.71 | 4.56 | 7.47 | 0.86 | 6.80 |
| range of name | 4.66 | 5.71 | 1.37 | 1.38 | 1.55 |
| join on name | 8.10 | 9.80 | 1.47 | 0.78 | 1.78 |
| GROUP BY name | 4.16 | 4.84 | 1.17 | 1.16 | 1.29 |
| GROUP BY tag | 4.65 | 6.18 | 1.10 | 0.39 | 1.58 |
| COUNT(DISTINCT name) | 5.48 | 6.39 | 1.18 | 1.20 | 1.38 |
| DISTINCT tag | 6.01 | 7.72 | 3.50 | 1.30 | 5.02 |
| UNION of tag | 3.77 | 4.76 | 2.41 | 1.18 | 3.32 |
| ORDER BY name LIMIT 50 | <0.01 | <0.01 | <0.01 | <0.01 | <0.01 |
| INSERT of one row | 3.48 | 4.12 | 1.15 | 1.36 | 1.18 |

### Calls of PHP in one execution

A comparator of a collation or a function, counted inside it.

#### 1,000 rows, ascii

| Shape | S0 | S1 | S2 | S3 | S3g | S4 |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| bulk load | 0 | 17,938 | 17,938 | 2,000 | 3,100 | 0 |
| build of the index on name | 0 | 6,578 | 6,578 | 1,000 | 0 | 0 |
| build of the unique index on code | 0 | 5,931 | 5,931 | 1,000 | 0 | 0 |
| point lookup by code | 0 | 10.07 | 10.07 | 0 | 0 | 0 |
| point lookup by name | 0 | 14.08 | 14.08 | 0 | 0 | 0 |
| IN of ten names | 0 | 165.59 | 165.59 | 0 | 0 | 0 |
| name <> ? | 0 | 1,000 | 1,000 | 0 | 0 | 0 |
| tag = ? | 0 | 1,000 | 1,000 | 1,000 | 0 | 0 |
| range of name | 0 | 18.99 | 18.99 | 0 | 0 | 0 |
| join on name | 0 | 1,376 | 1,376 | 100 | 0 | 0 |
| GROUP BY name | 0 | 999 | 999 | 0 | 0 | 0 |
| GROUP BY tag | 0 | 9,335 | 9,335 | 1,000 | 0 | 0 |
| COUNT(DISTINCT name) | 0 | 999 | 999 | 0 | 0 | 0 |
| DISTINCT tag | 0 | 5,736 | 5,736 | 1,000 | 0 | 0 |
| UNION of tag | 0 | 8,826 | 8,826 | 1,000 | 0 | 0 |
| ORDER BY name LIMIT 50 | 1,000 | 0 | 0 | 0 | 0 | 0 |
| INSERT of one row | 0 | 21.84 | 21.84 | 2 | 3 | 0 |

#### 1,000 rows, mixed

| Shape | S0 | S1 | S2 | S3 | S3g | S4 |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| bulk load | 0 | 17,966 | 17,966 | 2,000 | 3,100 | 622 |
| build of the index on name | 0 | 6,578 | 6,578 | 1,000 | 0 | 312 |
| build of the unique index on code | 0 | 5,931 | 5,931 | 1,000 | 0 | 310 |
| point lookup by code | 0 | 10.08 | 10.08 | 0 | 0 | 0 |
| point lookup by name | 0 | 14.09 | 14.09 | 0 | 0 | 0 |
| IN of ten names | 0 | 165.42 | 165.42 | 0 | 0 | 0 |
| name <> ? | 0 | 1,000 | 1,000 | 0 | 0 | 312 |
| tag = ? | 0 | 1,000 | 1,000 | 1,000 | 0 | 310 |
| range of name | 0 | 18.98 | 18.98 | 0 | 0 | 0 |
| join on name | 0 | 1,377 | 1,377 | 100 | 0 | 32 |
| GROUP BY name | 0 | 999 | 999 | 0 | 0 | 0 |
| GROUP BY tag | 0 | 9,335 | 9,335 | 1,000 | 0 | 310 |
| COUNT(DISTINCT name) | 0 | 999 | 999 | 0 | 0 | 0 |
| DISTINCT tag | 0 | 5,736 | 5,736 | 1,000 | 0 | 310 |
| UNION of tag | 0 | 8,826 | 8,826 | 1,000 | 0 | 310 |
| ORDER BY name LIMIT 50 | 1,000 | 0 | 0 | 0 | 0 | 0 |
| INSERT of one row | 0 | 21.89 | 21.89 | 2 | 3 | 0.62 |

#### 100,000 rows, ascii

| Shape | S0 | S1 | S2 | S3 | S3g | S4 |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| bulk load | 0 | 3,172,881 | 3,172,881 | 200,000 | 310,000 | 0 |
| build of the index on name | 0 | 956,130 | 956,130 | 100,000 | 0 | 0 |
| build of the unique index on code | 0 | 923,344 | 923,344 | 100,000 | 0 | 0 |
| point lookup by code | 0 | 16.81 | 16.81 | 0 | 0 | 0 |
| point lookup by name | 0 | 21.14 | 21.14 | 0 | 0 | 0 |
| IN of ten names | 0 | 220.99 | 220.99 | 0 | 0 | 0 |
| name <> ? | 0 | 100,000 | 100,000 | 0 | 0 | 0 |
| tag = ? | 0 | 100,000 | 100,000 | 100,000 | 0 | 0 |
| range of name | 0 | 1,017.70 | 1,017.70 | 0 | 0 | 0 |
| join on name | 0 | 211,599 | 211,599 | 10,000 | 0 | 0 |
| GROUP BY name | 0 | 99,999 | 99,999 | 0 | 0 | 0 |
| GROUP BY tag | 0 | 1,621,805 | 1,621,805 | 100,000 | 0 | 0 |
| COUNT(DISTINCT name) | 0 | 99,999 | 99,999 | 0 | 0 | 0 |
| DISTINCT tag | 0 | 580,926 | 580,926 | 100,000 | 0 | 0 |
| UNION of tag | 0 | 1,575,619 | 1,575,619 | 100,000 | 0 | 0 |
| ORDER BY name LIMIT 50 | 100,000 | 0 | 0 | 0 | 0 | 0 |
| INSERT of one row | 0 | 34.58 | 34.58 | 2 | 3 | 0 |

#### 100,000 rows, mixed

| Shape | S0 | S1 | S2 | S3 | S3g | S4 |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| bulk load | 0 | 3,171,706 | 3,171,706 | 200,000 | 310,000 | 62,000 |
| build of the index on name | 0 | 957,388 | 957,388 | 100,000 | 0 | 31,000 |
| build of the unique index on code | 0 | 918,925 | 918,925 | 100,000 | 0 | 31,000 |
| point lookup by code | 0 | 16.81 | 16.81 | 0 | 0 | 0 |
| point lookup by name | 0 | 21.05 | 21.05 | 0 | 0 | 0 |
| IN of ten names | 0 | 219.91 | 219.91 | 0 | 0 | 0 |
| name <> ? | 0 | 100,000 | 100,000 | 0 | 0 | 31,000 |
| tag = ? | 0 | 100,000 | 100,000 | 100,000 | 0 | 31,000 |
| range of name | 0 | 1,017.70 | 1,017.70 | 0 | 0 | 0 |
| join on name | 0 | 210,539 | 210,539 | 10,000 | 0 | 3,100 |
| GROUP BY name | 0 | 99,999 | 99,999 | 0 | 0 | 0 |
| GROUP BY tag | 0 | 1,621,805 | 1,621,805 | 100,000 | 0 | 31,000 |
| COUNT(DISTINCT name) | 0 | 99,999 | 99,999 | 0 | 0 | 0 |
| DISTINCT tag | 0 | 580,926 | 580,926 | 100,000 | 0 | 31,000 |
| UNION of tag | 0 | 1,575,619 | 1,575,619 | 100,000 | 0 | 31,000 |
| ORDER BY name LIMIT 50 | 100,000 | 0 | 0 | 0 | 0 | 0 |
| INSERT of one row | 0 | 34.47 | 34.47 | 2 | 3 | 0.62 |

### Size of the database in bytes

After the load and the two indexes.

| Rows and data | S0 | S1 | S2 | S3 | S3g | S4 |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| 1,000 ascii | 114,688 | 114,688 | 114,688 | 114,688 | 155,648 | 114,688 |
| 1,000 mixed | 114,688 | 114,688 | 114,688 | 114,688 | 155,648 | 114,688 |
| 100,000 ascii | 9,703,424 | 9,703,424 | 9,703,424 | 9,703,424 | 13,725,696 | 9,703,424 |
| 100,000 mixed | 9,875,456 | 9,875,456 | 9,875,456 | 9,809,920 | 13,762,560 | 9,809,920 |

### Plans

`EXPLAIN QUERY PLAN` with 100,000 rows. The strategies that share a plan are on one line.

- point lookup by code
  - S0, S1, S2: `SEARCH items USING COVERING INDEX items_code (code=?)`
  - S3, S4: `SEARCH items USING INDEX items_code (<expr>=?)`
  - S3g: `SEARCH items USING INDEX items_code (code__k=?)`
- point lookup by name
  - S0, S1, S2: `SEARCH items USING COVERING INDEX items_name (name=?)`
  - S3, S4: `SEARCH items USING COVERING INDEX items_name (<expr>=?)`
  - S3g: `SEARCH items USING INDEX items_name (name__k=?)`
- IN of ten names
  - S0, S1, S2: `SEARCH items USING COVERING INDEX items_name (name=?)`
  - S3, S4: `SEARCH items USING COVERING INDEX items_name (<expr>=?)`
  - S3g: `SEARCH items USING INDEX items_name (name__k=?)`
- name <> ?
  - S0, S1, S2, S3: `SCAN items USING COVERING INDEX items_name`
  - S3g: `SCAN items`
  - S4: `SCAN items USING INDEX items_name`
- tag = ?
  - S0, S1, S2, S3, S3g, S4: `SCAN items`
- range of name
  - S0, S1, S2: `SEARCH items USING COVERING INDEX items_name (name>? AND name<?)`
  - S3, S4: `SEARCH items USING COVERING INDEX items_name (<expr>>? AND <expr><?)`
  - S3g: `SEARCH items USING INDEX items_name (name__k>? AND name__k<?)`
- join on name
  - S0, S1, S2: `SCAN r / SEARCH i USING COVERING INDEX items_name (name=?)`
  - S3, S4: `SCAN r / SEARCH i USING COVERING INDEX items_name (<expr>=?)`
  - S3g: `SCAN r / SEARCH i USING INDEX items_name (name__k=?)`
- GROUP BY name
  - S0, S1, S2, S3, S4: `CO-ROUTINE (subquery-1) / SCAN items USING COVERING INDEX items_name / SCAN (subquery-1)`
  - S3g: `CO-ROUTINE (subquery-1) / SCAN items USING INDEX items_name / SCAN (subquery-1)`
- GROUP BY tag
  - S0, S1, S2, S3, S3g, S4: `CO-ROUTINE (subquery-1) / SCAN items / USE TEMP B-TREE FOR GROUP BY / SCAN (subquery-1)`
- COUNT(DISTINCT name)
  - S0, S1, S2, S3, S4: `SCAN items USING COVERING INDEX items_name`
  - S3g: `SCAN items USING INDEX items_name`
- DISTINCT tag
  - S0, S1, S2: `CO-ROUTINE (subquery-1) / SCAN items / USE TEMP B-TREE FOR DISTINCT / SCAN (subquery-1)`
  - S3, S3g, S4: `CO-ROUTINE (subquery-1) / SCAN items / USE TEMP B-TREE FOR GROUP BY / SCAN (subquery-1)`
- UNION of tag
  - S0, S1, S2: `CO-ROUTINE (subquery-2) / MERGE (UNION) / LEFT / SCAN items / USE TEMP B-TREE FOR ORDER BY / RIGHT / SCAN items / USE TEMP B-TREE FOR ORDER BY / SCAN (subquery-2)`
  - S3, S3g, S4: `CO-ROUTINE (subquery-3) / CO-ROUTINE (subquery-2) / COMPOUND QUERY / LEFT-MOST SUBQUERY / SCAN items / UNION ALL / SCAN items / SCAN (subquery-2) / USE TEMP B-TREE FOR GROUP BY / SCAN (subquery-3)`
- ORDER BY name LIMIT 50
  - S0: `SCAN items USING COVERING INDEX items_name / USE TEMP B-TREE FOR ORDER BY`
  - S1, S2, S3, S4: `SCAN items USING COVERING INDEX items_name`
  - S3g: `SCAN items USING INDEX items_name`
