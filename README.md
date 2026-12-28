# mysql-shim

[![CI](https://github.com/erseco/mysql-shim/actions/workflows/ci.yml/badge.svg)](https://github.com/erseco/mysql-shim/actions/workflows/ci.yml)
[![Coverage](https://codecov.io/gh/erseco/mysql-shim/graph/badge.svg)](https://codecov.io/gh/erseco/mysql-shim)
[![Mutation score: 90% or more](https://img.shields.io/badge/mutation%20score-%E2%89%A5%2090%25-brightgreen)](infection.json5)
[![PHPStan level 5](https://img.shields.io/badge/PHPStan-level%205-brightgreen)](phpstan.neon.dist)
[![PHP 8.1 or later](https://img.shields.io/badge/PHP-%E2%89%A5%208.1-777bb4)](composer.json)
[![Dependabot](https://img.shields.io/badge/Dependabot-enabled-025e8c?logo=dependabot)](.github/dependabot.yml)
[![License: GPL-2.0-or-later](https://img.shields.io/badge/license-GPL--2.0--or--later-blue)](LICENSE)

**Run PHP applications written for MySQL on a SQLite file, fast.** No server, no `mysqli`
or `pdo_mysql` extension, and no changes in their SQL.

![Time to run all the SQL of a session of Moodle, FacturaScripts and Omeka S in PHP-WASM: Moodle, 24.7 s with mysql-shim and 151.4 s with the translator alone; FacturaScripts, 11.5 s and 49.8 s; Omeka S, 16.5 s and 52.0 s](docs/performance.svg)

- **Fast.** What SQLite reads like MySQL goes straight to it, without translating it: in
  PHP-WASM, a `SELECT` by primary key takes 37 µs instead of 856. [All the
  numbers](#performance), also where it is slower.
- **The answers of MySQL.** Every pull request compares more than 1,300 statements, in two ways of
  running them, with what MariaDB 11.8 and MySQL 8.4 answer. The SQL of whole sessions of Moodle,
  Omeka S and FacturaScripts leaves the same data as on a real server, apart from the ids in one
  table of statistics.
- **Everything else works too.** DDL, `information_schema` and the syntax that only MySQL has go
  through the [WordPress MySQL-on-SQLite translator](https://github.com/WordPress/sqlite-database-integration),
  on the same connection, with fixes and faster parsing.

It was made for PHP-WASM playgrounds, where PHP runs in the browser. It is meant for one user
and one connection. It is not a MySQL server: see the
[known differences](#known-differences-from-mysql).

It is a transitional library: generic fixes go to the translator first, and
leave this repository when they are released there. See
[why it exists](docs/adr/0001-keep-a-small-transitional-library.md) and
[what is waiting upstream](docs/upstream-status.md).

Used by [moodle-playground](https://github.com/ateeducacion/moodle-playground),
[omeka-s-playground](https://github.com/ateeducacion/omeka-s-playground) and
[facturascripts-playground](https://github.com/erseco/facturascripts-playground).

## Requirements

PHP 8.1 or later with integers of 64 bits, which PHP-WASM has, and `pdo_sqlite`, `mbstring` and
`ctype`. SQLite 3.37 or later; the last day of a month in `DATE_ADD()` needs 3.46. The Doctrine
driver is for DBAL 2.13, and does not work with DBAL 3 or 4.

## Entry points

| Class | For |
|---|---|
| `MysqlShim\Engine` | `Engine::open($file, $options)->query($sql)` returns a `Result`; throws `QueryException` with MySQL's `errno` and `SQLSTATE`. |
| `MysqlShim\Mysqli\Connection` | The part of `mysqli` that Moodle's `mysqli_native_moodle_database` uses. |
| `MysqlShim\Doctrine\Dbal2\Driver` | A Doctrine DBAL 2.13 driver (`driverClass`), used by Omeka S. Needs the `path` connection parameter. |

`Engine::open()` options: `translator` (path to the translator's `load.php`;
defaults to `translator/load.php` next to `src/`), `database`, `mysql_version`
(integer, e.g. `80400`), `pragmas`, `passthrough` (`false` sends every statement
through the translator), `sql_mode`, `variables` (answers for `SHOW VARIABLES`
and `@@name`).

When a connection to a file of 1 MB or more ends, and again each time that the file is twice as
large, SQLite makes statistics, so that it chooses the right index. It does not wait for another
connection that is writing.

## How a statement is handled

1. `SqlScanner` reads it once: string literals, comments, quoted identifiers.
2. `CannedAnswers` replies to what needs no database: `SET … TRANSACTION`,
   `GET_LOCK`/`RELEASE_LOCK`/`IS_FREE_LOCK`, `SHOW VARIABLES LIKE`, `@@name`, and
   the lists that are always empty here (`SHOW TRIGGERS`, `SHOW EVENTS`,
   `SHOW STATUS`, `SHOW WARNINGS`, …).
3. `Rewriter` changes what neither SQLite nor the translator accepts:
   `GROUP_CONCAT(… SEPARATOR …)`, `GROUP_CONCAT(DISTINCT …)`, `POSITION(a IN b)`,
   `^`, binary `LIKE` and `REGEXP`, custom `ESCAPE`, `MATCH … AGAINST` and the
   unsigned 64-bit `LIMIT`. `Expressions` then makes SQLite evaluate the rest as
   MySQL does, with the column types that `Schema` gives it: numbers compared
   with strings, dates written in other ways, the collation of a text that is
   computed, `/`, `DIV`, `MOD`, `<=>`, `!`, `||` as OR, the precedence of the bit
   operators, `CAST`, names in `HAVING`, the parentheses of a `UNION`,
   `COUNT(DISTINCT a, b)`, and the rounding of what is stored in integer and
   decimal columns. A column without an alias keeps the name that MySQL gives it.
4. `PassthroughPolicy` decides whether it may run directly. It is deliberately
   narrow: a short allow-list of functions, no MySQL-only operator, and writes
   only in strict mode into tables whose column types need no conversion.
   For a statement that needs no rewriting, both answers are kept until a table
   changes, and count for the same statement with other values.
5. Otherwise, or if SQLite rejects the direct attempt, the translator runs it.
   It asks `Calls` first for the functions that it lacks or gets wrong.
6. `SchemaChanges` stands in front of the translator for the statements that
   change tables. Like MySQL, they commit the open transaction. That also lets it
   suspend the foreign keys while a table is rebuilt: SQLite deletes the rows of
   a table that it drops, and with the foreign keys on that reaches the rows of
   other tables. It refuses to drop or empty a table that another one
   references, and it runs `RENAME TABLE`, `CREATE TABLE … LIKE` and
   `CREATE TABLE … SELECT`.
7. `InsertIds` keeps what `LAST_INSERT_ID()` and the connection answer after an
   `INSERT`.

`Functions` registers on the PDO connection what the direct path needs: Unicode
`LOWER`/`UPPER`, and the helpers the rewriter calls. `Collations` adds the common ones
of MySQL, and any other when SQLite asks for it.

## Performance

The [controlled browser comparison](tests/native/apps/CONTROLLED.md) found no clear
workflow advantage for mysqlnd. The [portable cursor](docs/experiments/portable-cursors.md)
reduced the extra PHP peak for 20,000 ordered 1 KiB rows from 30.5 MB to 7.2 kB
on the direct CLI path. See [the architecture decision](docs/adr/0003-keep-the-portable-engine.md).

The earlier chart at the top covers all the SQL that three applications sent in a recorded session, run again
on an empty database. Each request of the application is a new PHP request, which loads the
classes, opens the file and forgets everything at the end.

| | Requests | Statements | Translator, WASM | mysql-shim, WASM | | Translator, native | mysql-shim, native | |
|---|--:|--:|--:|--:|--:|--:|--:|--:|
| Moodle 5.3 | 122 | 116,386 | 151.4 s | 24.7 s | 6.1× | 63.3 s | 11.6 s | 5.5× |
| FacturaScripts 2026.85 | 8 | 94,837 | 49.8 s | 11.5 s | 4.3× | 24.4 s | 4.9 s | 5.0× |
| Omeka S 4.3 | 271 | 34,157 | 52.0 s | 16.5 s | 3.1× | 26.4 s | 10.0 s | 2.6× |

A session installs the application and its plugins or modules, and uses them. Most of it is work
that an application does once: in PHP-WASM, the SQL of the median request of Moodle takes 39 ms
instead of 69, and of Omeka S 11 ms instead of 30. FacturaScripts only has scripts of the command
line, which say little about a page.

The translator alone refuses 10,163 statements more than mysql-shim in FacturaScripts, because it has
no `LAST_INSERT_ID()`, 1,853 more in Omeka S and 271 more in Moodle. A statement that is refused takes
little time. The translator was not asked for the names of the columns either, which take it two
queries each. So its times are the best that it can have.

Simple statements gain the most, because parsing them takes longer than running them. Reading
many rows takes the same, and **sorting many texts takes longer**: here `Álava` comes before
`Burgos`, as in MySQL, and the translator alone puts it after `Zamora`.

<details>
<summary>Each kind of statement, and how it was measured</summary>

| Statement | Translator, WASM | mysql-shim, WASM | | Translator, native | mysql-shim, native | |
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

The median of nine rounds, and of three for the sessions, which differ by 2% at most. Each round
is in new processes or a new PHP instance, with the order changed between rounds, and the same
SQLite journal for both. The time is the one of PHP from before it loads the first class to the
last answer. The translator is its release 3.2.1. WASM is PHP 8.3 with SQLite 3.51 in
`@php-wasm/node`, not in a browser, with the file cache of opcache, as in a playground. Native is
PHP 8.4 CLI with SQLite 3.55, without opcache. Both on an Apple M4. The answers about the last
tables that were asked for are remembered until a table changes: that is why
`information_schema.columns` is so fast here.

To repeat it, [`bench.php`](tests/workload/bench.php) times each kind of statement, and
[`sessions.php`](tests/workload/sessions.php) what
[`instrument.php`](tests/workload/instrument.php) recorded. The recorded sessions are not in this
repository: they have the data of the applications. [`bench.mjs`](tests/workload/bench.mjs) runs both in PHP-WASM.

</details>

## Known differences from MySQL

- One connection: named locks are always granted; nothing ever blocks.
- `LIKE` and `ORDER BY` ignore the case and the accents, as in MySQL. `=`, `IN`,
  `GROUP BY`, `DISTINCT` and unique keys only ignore the case of ASCII letters:
  `name = 'Jose'` does not find `José`. So does an `ORDER BY` in a `UNION`, by a
  name that a subquery gives, or by a position after a `*`. Columns with bytes or a `_bin` collation, and what is
  computed from them, are case-sensitive. When such a column is compared with an
  ordinary one with `=` or `IN`, and nothing is computed, the one on the left
  decides. Rows, as in `(a, b) = (1, 'x')`, are compared byte by byte. A `UNION`
  whose first query has `DISTINCT`, `GROUP BY`, `HAVING` or `LIMIT` compares the
  texts like that query, although another one has a `_bin` column. Older versions
  of SQLite, such as 3.46, ignore the `DISTINCT` of the other queries.
- `LIKE` and `ORDER BY` ignore the case of what is computed from a column with bytes, as in
  `CONCAT(raw, 'x') LIKE 'a%'`. `LIKE` also ignores the one of such a column when a text column of any table
  has the same name, and in a statement that reads from a subquery, or has `WITH` or `HAVING`.
- `COLLATE x` counts, with the letters of their own that Spanish, Swedish and Danish have, such
  as the ñ. Those of other languages sort like `utf8mb4_0900_ai_ci`. The collation of a column
  only counts if it ends in `_bin`.
- What gives values of a `DATE` and a `DATETIME`, such as `UNION` or `COALESCE()`,
  shows the `DATE` without a time, and `DISTINCT` takes it for another value.
- A date in a row, or next to `IN (SELECT …)`, is only equal to a value of its own
  type: `day IN (SELECT n FROM t)` does not find the number 20240105.
- A `TIME` is compared with a `DATE` or a `DATETIME` as text. For MySQL it is a time
  of today.
- `DATETIME`, `TIMESTAMP` and `TIME` columns do not keep the fraction of a second,
  not even as `DATETIME(3)`. It is dropped and not rounded.
- A date is compared as text with a text that is not a constant, such as a
  `VARCHAR` column, or whose year has two digits, as in `'240101'`. MySQL reads a
  date in that text.
- `=` between a date and a number of less than six digits is never true, and MySQL
  reads `0` as `0000-00-00` and `101` as `2000-01-01`. The other comparisons do.
- A number that is computed, as in `made > 20240100 + 5`, or that is in a column,
  is compared with a `DATETIME` as a number, and MySQL reads a date in some of them.
- `day BETWEEN 20240101 AND 99999999` gives the later days. MySQL gives none, as
  for any limit that is not a date, or a time for a `TIME`.
- A comparison never fails: MySQL in strict mode refuses an `UPDATE` or a `DELETE`
  with `day < 3000`, because 3000 is not a date.
- `SELECT *` from `a JOIN b USING (x)`, or from a `NATURAL JOIN`, gives the columns
  in the order of the tables. MySQL puts first the ones that they share.
- `VARCHAR` lengths are not enforced, nor the range of a number: a `TINYINT` keeps 300. A
  `DOUBLE(20,8)` or a `FLOAT(7,3)` keeps every digit.
- `rowid`, `oid` and `_rowid_` can be read in any table, because they are SQLite's names for
  its key. Assigning one is error 1054, as in MySQL.
- Numbers follow SQLite: 64-bit signed integers, no unsigned types. Decimals
  are stored with the digits of their column but shown without the final zeros
  (`2.5`, not `2.50000`), and a division shows all its digits. What does not fit an
  integer or decimal column, or is not in an `ENUM`, is stored and not refused.
- JSON is written without white space, and `->` compares its result as JSON text.
- `UNION` may keep the last of two texts that are equal except for the case.
- A string is a number for a comparison only when all of it is one. MySQL also
  reads `'12abc'` as 12 and `'abc'` as 0.
- Two columns of different types that are not dates, and a text column with `=` or `IN` and a
  number (`code = 5` does not find `'05'`), are compared by SQLite's rules, so
  that indexes can be used.
- `GROUP BY … WITH ROLLUP` is refused. So is a function that is in neither
  SQLite, the translator nor `Calls`.
- `SET foreign_key_checks` inside a transaction takes effect when it ends.
- Affected rows count what the statement matched: an `UPDATE` that changes
  nothing gives 1 and not 0, and `REPLACE` or `ON DUPLICATE KEY UPDATE` give 1
  and not 2.
- `ON DUPLICATE KEY UPDATE` that updates a row leaves an `insert_id` of 0 when it
  assigns the `AUTO_INCREMENT` column or writes to a temporary table.
  Then `lastInsertId()` of the `PDO` object itself gives -1.
  `VALUES (…) AS new` is an error.
- An `ENUM` or a `SET` is its position when it is compared with a number, in a calculation and in
  `CAST(kind AS UNSIGNED)`. Not when a value of the list may be the position of another one, as in
  `ENUM('0','1')`: `flag = 1` finds the `'1'` there, and MySQL the first value. A number that is written is
  stored as it is, and shows as that number, but it counts as the position. Everywhere else the column is
  its text: `ORDER BY kind` sorts by the text, and MySQL by the position (use `kind + 0`), `WHERE kind`,
  `SUM(kind)` and other functions read a number in the text, and so do `kind IN (SELECT n …)`, `USING` and
  a `CHECK`.
- `0x41 = 'A'` is false, and so is a binary column compared with a number. `x'41' = 'A'` is true.
- Trailing spaces count: `'a ' = 'a'` is false. It is true in MySQL with the older
  collations, such as `utf8mb4_unicode_ci`.
- `LEFT()`, `RIGHT()`, `REPEAT()` and `LPAD()` cut a length with decimals instead
  of rounding it, and `TIMEDIFF()` drops the fraction of a second.
- `CONCAT(5 / 2)` gives `2.5`, and MySQL gives `2.5000`. A `DOUBLE` without decimals has them
  in a text: `CONCAT(d, 'x')` gives `3.0x`, and not `3x`. `CONCAT(ROUND(d), 'x')` gives `3x`.
- `GROUP_CONCAT(DISTINCT … ORDER BY …)` sorts text that looks like a number as a
  number.
- The date that `DATE_ADD()` gives is not equal to one without zeros, as `'2024-1-6'`. It and
  `ADDDATE()` take `'2024-02-30'` for the first of March and not for `NULL`, do not read a date in
  the number `20240105`, and drop the fraction of a second. `ADDDATE()` rounds 2.5 days to 3, also
  when it is a `DOUBLE`, which MySQL rounds to 2.
- The index that a foreign key needs in the child table can be dropped. SQLite does not use it.
- `INSERT()`, the function, and `XOR` are errors. So is an `UPDATE` that reads a column
  after giving it a random value: `SET a = UUID(), b = a`.
- A full disk undoes the whole transaction, and not only the statement that fails with
  error 1114. When a row references another one twice, once with `ON DELETE CASCADE`,
  which of the two foreign keys counts first may not be the same.
- `ADD COLUMN … AFTER` and `FIRST` put the column at the end, which shows in
  `SELECT *` and in an `INSERT` without a list of columns. Dropping a column, an
  index or a foreign key that does not exist is not an error.
- These fail with an error: an `UPDATE` that writes to two tables, `INSERT
  IGNORE` with a row that breaks a foreign key, `RENAME COLUMN` or
  `RENAME TO` among other changes, `= ANY (…)`, `> ALL (…)`, `DEFAULT` in a list of values, `INSERT INTO t () VALUES ()`,
  `@variable := value` inside a query, `EXTRACT()` of two parts
  (`YEAR_MONTH`), generated columns, the date `0000-00-00`,
  and the spatial functions, except the ones that store a geometry and read it back:
  `ST_GeomFromText()`, `ST_PointFromText()`, `ST_AsBinary()`, `ST_AsText()`,
  `ST_GeometryType()`, `ST_SRID()`, `ST_X()` and `ST_Y()`. The column keeps the
  bytes that MySQL keeps, but it does not refuse a text. Of the reference systems that
  have the latitude first, only 4326 does here.
- There are no views, triggers, routines or events. `information_schema` has
  their tables, empty.
- `MATCH … AGAINST` finds the words that InnoDB finds with its default settings, for which `de` or `la`
  are nothing, with `+`, `-`, `word*` and quoted phrases in boolean mode. It ignores the case and
  the accents, also in a column with a `_bin` collation, where MySQL does not. `ß` is not `ss`, nor `œ`
  the same as `oe`. There is no relevance weighting, so rows may come in another order. Parentheses, `>`, `<`
  and `~` are ignored, and a query with a mistake is not an error.

## Installing

The package is not on Packagist yet. To try the distribution branch in a project with a `composer.json`, run

```sh
composer config repositories.mysql-shim vcs https://github.com/erseco/mysql-shim
composer require erseco/mysql-shim:dev-feat/composer-package
```

Switch to `dev-main` only after the distribution changes land. Earlier tags omit the translator.
This branch includes the patched WordPress code in `translator/`. It requires no plugins,
installation scripts or runtime downloads. See [the distribution decision](docs/adr/0004-distribute-the-patched-translator.md).

Without Composer:

```sh
bin/build-dist.sh <target-directory>
```

copies `autoload.php`, `src/` and `translator/` into the target. `require` the target's `autoload.php`
before the first query.

With Xdebug on, a long statement can go over `xdebug.max_nesting_level` (256) in
the translator, and fails with error 1105. Raise it, or set `xdebug.mode=off`.

Each release has the same copy as a ZIP, with its `SHA256SUMS`.
`bin/build-release.sh <version> <directory>` builds it again from the tag.

## Development

```sh
composer install
composer test             # PHPUnit
composer lint             # coding standard; composer fix applies it
composer analyse          # PHPStan
composer mutation         # Infection; needs pcov or Xdebug
composer mutation -- --git-diff-lines --git-diff-base=origin/main   # only the lines that change, as in a pull request
```

A pull request only has mutants for the lines of `src/` that it changes, and `main` for all the code.
To test all of it before a merge, for example with a new version of Infection, run the
workflow by hand: `gh workflow run ci.yml --ref <branch>`.

`translator/` is the pinned release of the WordPress translator with our patches. Nobody edits it by
hand: change `bin/patch-translator.php` and the date in it, or the version in `bin/build-translator.sh`,
run `bin/build-translator.sh` and commit the result. CI builds it again and compares every byte.

`sh tests/consumer/run.sh` checks ten external installations of the current commit. It uses
separate Composer caches, reopens each database and checks a read-only installation. The
`no-dev-no-scripts` case streams 32,768 rows of 1 KiB under a 32 MiB PHP memory limit.

Every change to what a statement does needs a test that runs it on both paths
(`passthrough` on and off) and expects the same rows: see the equivalence
corpus in `tests/EngineTest.php`.

PHP's Unicode case map affects persisted SQLite indexes that use `mysql_fold`.
Run `php8.3 tests/collation-index.php php8.3` as a control, then
`php8.4 tests/collation-index.php php8.3` to reproduce the change on a fresh fixture.
PHP 8.4 considers U+1C89 and U+1C8A equal. The old unique index misses a row and
returns a different order from a scan. Keep the case map consistent across readers
and writers. Check for collisions without using the index before planning any rebuild.

`tests/reference/` holds what a real server answers to the statements of
`cases.php` and to the lists of `scripts.php`, each of which runs on a database
of its own. After adding one, record the answers again:

```sh
docker run --rm -d --name shim-reference -e MARIADB_ROOT_PASSWORD=x -e MARIADB_DATABASE=shim \
  -p 127.0.0.1:33999:3306 mariadb:11.8
php tests/reference/record.php 'mysql:host=127.0.0.1;port=33999;dbname=shim' root x
```

`dates.php` makes thousands of statements that compare dates, in every place where
a column may be. Only what MariaDB and MySQL answer alike counts, so it needs both:

```sh
docker run --rm -d --name shim-reference-mysql -e MYSQL_ROOT_PASSWORD=x -p 127.0.0.1:33998:3306 mysql:8.4
php tests/reference/record-dates.php 'mysql:host=127.0.0.1;port=33999' 'mysql:host=127.0.0.1;port=33998' root x
```

## Licence

This project's code is [GPL-2.0-or-later](LICENSE). The [patched translator](translator/README.txt)
comes from WordPress. See [third-party notices](THIRD-PARTY-NOTICES.txt) for the separate
MySQL Workbench terms and [the outstanding distribution review](docs/adr/0004-distribute-the-patched-translator.md).
