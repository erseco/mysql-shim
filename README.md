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

![Time to run the SQL of Moodle, FacturaScripts and Omeka S in PHP-WASM: Moodle, 2.1 s with mysql-shim and 21.4 s with the translator alone; FacturaScripts, 2.2 s and 11.9 s; Omeka S, 1.5 s and 6.0 s](docs/performance.svg)

- **Fast.** What SQLite reads like MySQL goes straight to it, without translating it: in
  PHP-WASM, a `SELECT` by primary key takes 57 µs instead of 981. [All the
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

The chart at the top is the SQL that each application sent, run again on an empty database: the
first 12,000 statements of the installation of Moodle 5.3, and the installation and first use of
FacturaScripts 2026.85 (10,108 statements) and Omeka S 4.3 (2,478).

The translator alone fails on some of them: 1,685 of FacturaScripts, because it has no
`LAST_INSERT_ID()`, 24 `SET` of Moodle, and the full-text search of Omeka S.

Simple statements gain the most, because parsing them takes longer than running them. Reading
many rows takes the same, and **sorting many texts takes longer**: here `Álava` comes before
`Burgos`, as in MySQL, and the translator alone puts it after `Zamora`.

<details>
<summary>Each kind of statement, and how it was measured</summary>

| Statement | Translator, WASM | mysql-shim, WASM | | Translator, native | mysql-shim, native | |
|---|--:|--:|--:|--:|--:|--:|
| information_schema.columns | 1.5 ms | 24 µs | 64× | 505 µs | 4 µs | 126× |
| INSERT of 500 rows | 109.7 ms | 4.5 ms | 24× | 37.4 ms | 1.3 ms | 30× |
| SELECT by primary key | 981 µs | 57 µs | 17× | 321 µs | 14 µs | 23× |
| UPDATE by primary key | 765 µs | 63 µs | 12× | 257 µs | 20 µs | 13× |
| SELECT with a join | 1.3 ms | 109 µs | 12× | 432 µs | 29 µs | 15× |
| SELECT by a text, sorted | 1.7 ms | 167 µs | 10× | 573 µs | 35 µs | 16× |
| INSERT of one row | 696 µs | 82 µs | 8.5× | 239 µs | 33 µs | 7.3× |
| DELETE by primary key | 254 µs | 54 µs | 4.7× | 88 µs | 19 µs | 4.7× |
| INSERT with a DATETIME | 530 µs | 132 µs | 4.0× | 185 µs | 45 µs | 4.1× |
| GROUP BY of 5,000 rows | 3.2 ms | 1.8 ms | 1.8× | 947 µs | 463 µs | 2.0× |
| CREATE TABLE | 1.5 ms | 1.1 ms | 1.4× | 557 µs | 400 µs | 1.4× |
| SELECT of 10,000 rows | 3.8 ms | 3.2 ms | 1.2× | 1.6 ms | 1.5 ms | 1.1× |
| ORDER BY of 20,000 numbers | 3.7 ms | 3.5 ms | 1.1× | 862 µs | 699 µs | 1.2× |
| ALTER TABLE | 2.0 ms | 2.0 ms | 1.0× | 673 µs | 672 µs | 1.0× |
| ORDER BY of 20,000 texts | 3.8 ms | 10.1 ms | 0.4× | 881 µs | 3.6 ms | 0.2× |

The median of nine rounds, each in a new process or PHP instance, with the order changed between
rounds and the same SQLite journal for both. The translator is its release 3.2.1. WASM is PHP
8.3 with SQLite 3.51 in `@php-wasm/node`, not in a browser. Native is PHP 8.4 CLI with SQLite
3.55, without opcache. Both on an Apple M4. The answers about the last tables that were asked for
are remembered until a table changes: that is why `information_schema.columns` is so fast here.

To repeat it: [`tests/workload/bench.php`](tests/workload/bench.php), and
[`bench.mjs`](tests/workload/bench.mjs) for PHP-WASM.

</details>

## Known differences from MySQL

- One connection: named locks are always granted; nothing ever blocks.
- `LIKE` and `ORDER BY` ignore the case and the accents, as in MySQL. `=`, `IN`,
  `GROUP BY`, `DISTINCT` and unique keys only ignore the case of ASCII letters:
  `name = 'Jose'` does not find `José`. So does an `ORDER BY` in a `UNION`, by a
  name that a subquery gives, or by a position after a `*`. Columns declared with a `_bin` collation, and what is
  computed from them, are case-sensitive. When such a column is compared with an
  ordinary one with `=` or `IN`, and nothing is computed, the one on the left
  decides. Rows, as in `(a, b) = (1, 'x')`, are compared byte by byte. A `UNION`
  whose first query has `DISTINCT`, `GROUP BY`, `HAVING` or `LIMIT` compares the
  texts like that query, although another one has a `_bin` column. Older versions
  of SQLite, such as 3.46, ignore the `DISTINCT` of the other queries.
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

The package is not on Packagist yet, so Composer has to know the repository:

```sh
composer config repositories.mysql-shim vcs https://github.com/erseco/mysql-shim
composer require erseco/mysql-shim:dev-main
```

Not a version: v0.2.0 and the ones before it install without an error, but without the translator, and
do not work through Composer.

The translator is in the package, in `translator/`, with the fixes already in place. Nothing is
downloaded or changed later, and it needs no script, plugin or other package. See [how it is
distributed](docs/adr/0003-distribute-the-patched-translator.md).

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

`tests/consumer/run.sh` installs the last commit as an unrelated project does, in nine ways, and uses it.

Every change to what a statement does needs a test that runs it on both paths
(`passthrough` on and off) and expects the same rows: see the equivalence
corpus in `tests/EngineTest.php`.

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

[GPL-2.0-or-later](LICENSE), like the translator, so that a fix can move there. The
translator is a separate work by the WordPress contributors, and `translator/` holds it with our
changes. Its [README.txt](translator/README.txt) says the version, the authors and where its grammar
comes from.
