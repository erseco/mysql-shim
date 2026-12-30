# 6. Give text columns the collation of MySQL, on request

Date: 2026-12-29. Status: accepted. The option is `mysql_collations` of `Engine::open()` and the migration is
`Engine::migrateCollations()`: see [the collations of MySQL](../how-it-works.md#the-collations-of-mysql).

## Context

A text column is `TEXT COLLATE NOCASE` in the SQLite file, and `NOCASE` only folds the 26 letters of ASCII. So
`name = 'jose'` does not find `José`, `GROUP BY` and `DISTINCT` keep them apart, and a unique key takes both, where
MySQL with `utf8mb4_unicode_ci` takes them for one text. When this was decided, the baseline of `tests/differential`
had 77 statements that differ from MySQL 8.4 for this in the scenarios of Moodle, Omeka S, FacturaScripts and the
shared ones.

Two things make it more than a rewrite of statements:

- What an index holds depends on how texts compare. A database that was written with one comparison and is read
  with another gives wrong answers without an error. [Decision record 3](0003-keep-the-portable-engine.md) already
  says not to change a collation or rebuild a unique index when a connection opens.
- The lower case that mbstring gives is not the same in every PHP. U+1C89 and U+1C8A are two texts for PHP 8.3 and
  one for PHP 8.4.

[The experiment](../experiments/unicode-comparison.md) compared four strategies, with a protocol written before
measuring. S1 replaces `NOCASE` in the connection. S2 gives a column a collation with a name of its own and a
comparator in PHP. S3 rewrites every comparison as one of keys, `mysql_key(column) = 'key'`, with an index on that
expression. S4 is S3 where the key of a text of printable ASCII is the text itself, so that PHP is not called for it.

## Decision

1. **S2.** A text column whose MySQL collation has a table gets a collation of SQLite with a name of its own, such
   as `mysql_unicode_ci`. A column with a `_bin` collation that pads gets SQLite's `RTRIM`. Statements stay as they
   are: SQLite itself compares the column with its collation in `=`, `<>`, `IN`, joins, `GROUP BY`, `DISTINCT`,
   `UNION`, `MIN()`, `MAX()` and every index.
2. **The key of a text comes from a table that the library ships**, made from `WEIGHT_STRING()` of MySQL 8.4 for
   every code point, and never from mbstring. The comparator is `strcmp()` of two keys.
3. **Opt-in.** The option `mysql_collations` of `Engine::open()` asks for these collations in the tables that the
   connection creates. Without it the library writes what release 0.3.0 writes. A file that has such a column is read
   right by any process of this version or a later one, with or without the option: SQLite says that it does not know
   the collation before it runs a statement that needs it, and the engine gives the connection the five comparators
   and runs the statement again, as it does for the collations that a statement names. A connection gets them at once
   when it opens with the option, or when the application takes its PDO. One to a file without such tables never has
   them.
4. **An existing database is never changed by opening it.** An explicit call, `Engine::migrateCollations()`,
   migrates it, table by table. Before it rebuilds anything it looks for the rows that a unique or primary key
   would now take for one text, without the index, and if there is any it stops with an error of MySQL, 1062, that
   names the table, the key and the texts. Each table is rebuilt in one transaction.
5. **A name in a file never changes its meaning.** The collations of the columns do not have the names of MySQL,
   which the release already gives to comparators of its own, for a collation that a statement names. If a table
   of keys ever has to change, it gets a new name and the old one stays. The comparators with the names of MySQL
   are the ones of MySQL in a connection with the option, and the ones of the release in any other. They are never
   the collation of a column or of an index: the library writes neither with them, and it refuses the generated
   columns, the indexes on an expression and the views where a statement could leave one. A `CHECK` can name one,
   and it keeps no order.

## Evidence

All of it is in [the experiment](../experiments/unicode-comparison.md), with the commands.

- **Correct through the engine with one line.** With a copy of the translator that writes the collation of MySQL
  where it writes `NOCASE`, the engine answers 68 of the 77 statements like MySQL 8.4, on both paths, with no
  change in `src/`. Of the other 9, 2 compare two literals, which have no column; 4 are ids and counts of changed
  rows after the unique key refused a row; and 3 are types and an error that have nothing to do with a collation.
- **The table is right where mbstring is not.** Of 5,000 texts stored on MySQL 8.4.13 and MariaDB 11.8.10, the table
  key puts every one in the class of the server, for the five families. The folding of the release puts 84 to 396 in
  another class. With the table, the 72 statements that compare texts are all answered like MySQL on SQLite; with
  the folding of the release, 50.
- **The same in every PHP.** A digest of the key of every code point is the same in PHP 8.3.38, 8.4.29 and PHP-WASM
  8.1, 8.3 and 8.5. With mbstring there are three digests in those five, and a database written by 8.3 and read by
  8.4 has 28 problems in `integrity_check` and 54 lookups that find other rows through the index. With the table
  there are none, both ways.
- **Loud for anyone else, but for one thing.** `sqlite3`, PDO alone and release 0.3.0 can read by id a table
  with `COLLATE mysql_unicode_ci`, and `.dump` works. A lookup by the text, a write of a text that has an index, a
  `COUNT(*)` that SQLite does in that index and `integrity_check` fail with `no such collation sequence: mysql_unicode_ci`. A write of a text without an index
  works, and is right. But `ALTER TABLE`, `OPTIMIZE TABLE` and `RENAME TABLE` of release 0.3.0 write the table again
  from what its translator knows, with `NOCASE` and `BINARY`, and answer that all went well: the migration of that
  table is undone in silence, with the foreign keys that only the collation of MySQL satisfies. The way to give a
  file back to that release is `migrateCollations(false)`, which looks for them.
- **Nothing is lost when a migration stops.** In a database of the release with 100,000 rows and three pairs that
  become one text, the query without the index finds exactly the three in 58 ms, 172 ms in PHP-WASM. The rebuild
  with the pairs in place fails with `UNIQUE constraint failed`, and the rows and the schema are the ones of
  before. Without them it takes 273 ms, 681 ms in PHP-WASM.

## Cost

A comparison is a call of PHP, also when the texts are ASCII. With 100,000 rows, against release 0.3.0:

| | PHP-WASM 8.3 | PHP 8.4 |
| --- | ---: | ---: |
| Lookup by a unique text key, 17 calls | 0.018 to 0.028 ms, 1.6 times | 0.0038 to 0.0088 ms, 2.3 times |
| `INSERT` of a row with two text indexes, 35 calls | 0.0052 to 0.022 ms, 4.2 times | 0.0016 to 0.0092 ms, 5.8 times |
| Load of 100,000 rows | 0.54 to 2.04 s, 3.8 times | 0.18 to 0.89 s, 5 times |
| Build of an index on a text | 66 to 592 ms, 9 times | 22.5 to 258 ms, 11 times |
| Join of 10,000 rows on a text | 13.2 to 118 ms, 8.9 times | 3.4 to 50 ms, 15 times |
| `GROUP BY` of a text with no index | 103 to 655 ms, 6.3 times | 27.6 to 258 ms, 9.3 times |

Between a tenth and a quarter of the time of S2 is the way the experiment wrote its comparator, with one more
function around it. The table of a family is read once in a process: 0.7 ms and 0.5 MB for `utf8mb4_unicode_ci`, 2.3 ms in
PHP-WASM. The size of the database does not change. `ORDER BY` of such a column can come from the index with no call
of PHP, where the release calls PHP for every row.

A connection that never compares with them pays for having the five comparators: 2.0 µs in PHP 8.3, 1.9 µs in PHP
8.4 and 5.4 µs in PHP-WASM 8.3, once, when it opens. The change that added them also stopped reading what the
names of the other sixteen collations say again for every connection, which gives back more than that:
`Engine::open()` takes 26.7 µs where it took 27.7 in PHP 8.3, 25.5 for 25.8 in PHP 8.4 and 63.4 for 68.7 in
PHP-WASM 8.3. Creating a table of twenty text columns, and fifty writes and reads of it, take what they took,
within the 1% that five rounds differ by. `tests/unicode/connect.php` measures it in two checkouts.

A connection with the option reads the five files when it opens, so that a missing one is an error there. The first one
of a process takes 0.29 ms in PHP 8.3, 0.27 ms in PHP 8.4 and 1.0 ms in PHP-WASM 8.3, without OPcache. The next ones
take 1 µs more than a connection without the option, and 3 µs in PHP-WASM. A web server that starts every request
with nothing in memory pays for the first one in every request.

A comparator is PHP, and PHP can end inside it. So a write that may ask one is between a savepoint and its release, or
in the transaction that the translator has for each write, which five rounds of a write do not tell from the one
without it: 0.13 ms for an `INSERT` and 0.10 ms for an `UPDATE` by the key, without waiting for the disk. A file that has
no such table has no savepoint. To know it, the first direct write of a connection asks for it, and again when a table
has changed: 0.02 ms in a file with one table, and 0.5 ms in one with 450, where that first write takes 2.8 ms.

This is why it is opt-in. The protocol flagged, in PHP-WASM with ASCII data, a common shape more than 1.5 times
slower or with any call of PHP, and any other shape more than 3 times slower: S2 has 29 flags in 34 cells. The
protocol also asked that a strategy for every database needs no action of the user, and every strategy has to
rebuild an existing database, which stops when two rows have become the same text.

## What it does not solve

- A key is made one character at a time. Where a collation gives two characters together a weight of their own it
  is not followed; `utf8mb4_0900_ai_ci` has such pairs in a few scripts. The experiment did not try them.
- The keys say which texts are the same, not which one comes first. `<`, `BETWEEN` and the order of an index follow
  the bytes of the keys, which is right for a Latin letter and its accents and not for everything else.
- `LIKE` stays as it is.
- Two literals are compared with the collation of the connection, and the servers do not agree on which one that
  is: PDO with `charset=utf8mb4` gets `utf8mb4_general_ci` from MySQL 8.4, and `mysqli::set_charset()` gets
  `utf8mb4_0900_ai_ci`.
- When a unique key refuses a row, MySQL does not use its `AUTO_INCREMENT` id again and SQLite does. The release
  never refused those rows; now 8 statements of the scenarios get another id. It is another difference, which this
  one hid.
- A collation that has no table, such as `uca1400_ai_ci` of MariaDB, whose `utf8mb4_0900_ai_ci` is that one too,
  and the ones of `utf8mb3`. One family is never used for another.
- A column that is not migrated compares as in release 0.3.0. A database can have both kinds.
- What is computed from a column, as `CONCAT(name, '')`, and `STRCMP()`, compare as in release 0.3.0: the library
  writes `COLLATE NOCASE` for them. A column with a `_bin` collation compared with one without follows the one on
  the left, as in the release, where MySQL follows the `_bin` one. Both were found while building it, and
  `tests/differential/cases/unicode.php` has the first.

## Existing databases

- Opening one changes nothing, with or without the option: its columns say `COLLATE NOCASE` and are compared as
  before. That definition is how an old table is known; no mark has to be stored. `ALTER TABLE`, `OPTIMIZE TABLE`
  and `RENAME TABLE` write a table again with the kind of collations that it had, whatever the connection asked.
  Only a column that the option writes in another way tells the kind: a date and `JSON` are `COLLATE NOCASE` in
  both, so a table of ids and dates is of neither, and a text column that is added to it follows the connection.
- The migration rebuilds the table, because SQLite cannot change the collation of a column: a new table, the rows,
  the old one dropped, the name and the indexes again. A file of 4.55 MB was 6.69 MB afterwards, until `VACUUM`.
- The rows that become one text are found first, with
  `GROUP BY column COLLATE mysql_<family> HAVING COUNT(*) > 1` and no index, for every table before any of them
  changes. The application or its owner decides which one stays; the library does not.
- Release 0.3.0 cannot compare the texts of a migrated table, and says so: `no such collation sequence`. It does
  write the table again without its collations when it alters it, and says nothing. Going back is the reverse
  migration, `migrateCollations(false)`. It needs no search for two rows that become one: the collations of the
  release only do that to two texts that differ after a NUL, and the unique key then refuses the second one. It
  can leave a row that references another one without it, because fewer texts are the same, so it stops at the
  table that such a row references.
- A migration, in either way, does not lose what the library does not know of: a table with a trigger or an index
  that was made through the PDO, or with a `CHECK` or a foreign key of another program, stays as it was, with an
  error that names it.

## Alternatives rejected

- **S1, replacing `NOCASE` in the connection.** It fails the first gate. A database of the release opened this way,
  before any rebuild, gives other rows through the index in 13 of 46 lookups and has 100 problems in
  `integrity_check`. After `REINDEX`, any SQLite without the library, and release 0.3.0, finds 5 of 9 rows by their
  text and inserts without an error. Nothing in the file says which comparison built its indexes. It also has one
  comparator for every column: it breaks `spanish = 'pena'`, and cannot tell `general_ci` from `unicode_ci`.
- **S4, the hybrid, and S3.** They are the cheap ones: a lookup with no call of PHP, 0.98 to 1.01 times the release;
  an `INSERT`, 1.14 to 1.18; 6 and 9 flags where S2 has 29. A migration only builds an index, 46 ms and not 273. **By
  the order that the protocol gave, flags before rewriting, S4 comes first, and this record does not follow it.**
  The reason is what the protocol ranked last: 62 of the 125 statements need an operand wrapped and 6 have to be
  written again, on both paths, and a comparison that the rewriter does not find, or whose column it takes for
  another one, answers as today with no error. The library finds columns by their name across tables for `LIKE`
  and `ORDER BY`, and `docs/known-differences.md` lists where that is not enough. With S2 there is nothing to find.
  S3 and S4 could not run through the engine at all without that rewriter, so their 72 statements are only fixed in
  statements written by hand. They are also 4 to 12 times slower than the release where the index does not help,
  `tag = ?` and `name <> ?`.
- **S3g, the key in a stored column.** The fastest to read and the largest: 41% more bytes. `SELECT *` shows the
  column, which broke 12 statements, and SQLite cannot add a stored column to a table, so it needs the rebuild of
  S2 and the rewriter of S3.
- **The folding of the release as the key**, in any strategy. It changes with PHP, and it cannot say that `ß` is
  `ss`.
- **The names of MySQL for the collations.** Release 0.3.0 has a comparator named `utf8mb4_unicode_ci`. It opens
  such a file without an error, finds 8 of 9 rows and inserts.

## Consequences

- The library has the tables of keys in `src/collations`, the option, the comparators, the migration and its error,
  and the translator asks `Collations` what to write for a text column. `Schema` takes a column with `RTRIM` for
  one of bytes, as one with `BINARY`. `Expressions`, `Calls` and `Accents` did not change: they write
  `COLLATE NOCASE` for what is computed and not for a column, which is the limit above.
- The package grows by 91 KB, of which 75 KB are the tables: 35 KB for `utf8mb4_unicode_ci`, 22 KB for
  `utf8mb4_unicode_520_ci`, 12 KB for `utf8mb4_0900_ai_ci`, 6 KB for `utf8mb4_general_ci` and 250 bytes for
  `utf8mb4_spanish_ci`. A table has the characters of each key as one text, only where it differs from the table
  it starts from, and the syllables of Hangul are computed. As the arrays of the experiment they were 62, 92, 441,
  9 and 62 KB. The ZIP of what `bin/build-dist.sh` copies goes from 345 KB to 390 KB.
- `utf8mb4_0900_ai_ci` is there because it is what a column gets when neither it nor its table names a collation.
  Moodle and Omeka S create their tables with `utf8mb4_unicode_ci`, and FacturaScripts with
  `utf8mb4_unicode_520_ci`.
- `docs/known-differences.md` keeps its line about `=` for a database without the option, and has the limits above
  for one with it. `tests/differential/collations.json` tells what an engine with the option still answers in
  another way than the servers.
