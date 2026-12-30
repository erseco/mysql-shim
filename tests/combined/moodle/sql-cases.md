# Minimal SQL cases from the Moodle runs

Each case is the shortest sequence that shows a difference seen through Moodle: schema,
data, statement, parameters, what Moodle expected and what the bridge answered on the
baseline (B0, 0a37fdd). They are written to be replayed on MySQL 8.4, MariaDB 11.8 and
the bridge. Statements are as the connection received them (Moodle's MySQL driver
puts the parameters into the text itself), so "parameters" is "none" unless said.

Session, as the Playground's driver opens it: `sql_mode = STRICT_ALL_TABLES`, version
reported 8.4.0, database collation `utf8mb4_unicode_ci`, engine InnoDB.

## M-01 `=` between two text columns: letters that differ only in case, outside ASCII

- Moodle 5.3.2+ (Build: 20261215), core, `lib/dml/tests/dml_test.php`
  `core\dml_test::test_sql_equal`, last assertion (line 4097): `sql_equal('name', 'name2',
  false, false)`, that is, not case-sensitive and not accent-sensitive.
- Schema and data:

```sql
CREATE TABLE phpu_test_table (
  id BIGINT(10) NOT NULL auto_increment,
  name VARCHAR(255) COLLATE utf8mb4_unicode_ci,
  name2 VARCHAR(255) COLLATE utf8mb4_unicode_ci,
  CONSTRAINT PRIMARY KEY (id)
) ENGINE = InnoDB DEFAULT COLLATE = utf8mb4_unicode_ci ROW_FORMAT=Compressed;
INSERT INTO phpu_test_table (name,name2) VALUES('one','one');
INSERT INTO phpu_test_table (name,name2) VALUES('ONE','ONE');
INSERT INTO phpu_test_table (name,name2) VALUES('two','TWO');
INSERT INTO phpu_test_table (name,name2) VALUES('öne','one');
INSERT INTO phpu_test_table (name,name2) VALUES('öne','ÖNE');
```

- Statement: `SELECT * FROM phpu_test_table WHERE name = name2`
- Moodle expected: at least 4 rows ("there are 4 records with CI/AI names matching").
  With `utf8mb4_unicode_ci` all 5 rows match on MySQL.
- Bridge (B0): 3 rows, and the test fails with "Failed asserting that 3 is equal to 4 or
  is greater than 4". `('öne','ÖNE')` and `('öne','one')` are not found.
- Same test, the statement before it: `SELECT * FROM phpu_test_table WHERE name = 'one'`
  gives 2 rows on the bridge (`one`, `ONE`); MySQL gives 4, the two `öne` included. The
  test only asks for 2 or more there, so it does not fail on it.
- The other eight statements of the test agree with what the test expects
  (`name COLLATE utf8mb4_bin = 'one'` 1 row, `<> 'one'` 4, `= name2` 2;
  `LOWER(name) COLLATE utf8mb4_bin = LOWER('one')` 2, `<>` 3, `= LOWER(name2)` 4).
- Documented in the bridge as a known difference ("`=` … only ignore the case of ASCII
  letters").

## M-02 `ALTER TABLE … MODIFY` to a shorter `VARCHAR` than the data in it

- Moodle 5.3.2+ (Build: 20261215), core, `lib/ddl/tests/ddl_test.php`
  `core\ddl_test::test_change_field_precision` (line 1192, "Exception expected").
- Schema and data (the other columns of the test's table do not matter):

```sql
CREATE TABLE phpu_test_table1 (
  id BIGINT(10) NOT NULL auto_increment,
  course BIGINT(10) NOT NULL DEFAULT 0,
  secondname VARCHAR(30) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  CONSTRAINT PRIMARY KEY (id)
) ENGINE = InnoDB DEFAULT COLLATE = utf8mb4_unicode_ci;
INSERT INTO phpu_test_table1 (course,secondname) VALUES('1','first record');
INSERT INTO phpu_test_table1 (course,secondname) VALUES('2','second record');
ALTER TABLE phpu_test_table1 MODIFY COLUMN secondname VARCHAR(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '';
```

- Statement: `ALTER TABLE phpu_test_table1 MODIFY COLUMN secondname VARCHAR(10) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT ''`
- Moodle expected: an error (`ddl_change_structure_exception`), because `'first record'`
  (12 characters) and `'second record'` (13) do not fit in 10. MySQL in strict mode
  refuses it.
- Bridge (B0): the statement succeeds, no error number, and the test fails with
  "Exception expected". The step before it, to `VARCHAR(20)`, is right to succeed.
- Documented in the bridge as a known difference ("`VARCHAR` lengths are not enforced").

## M-03 `UNIQUE KEY` on a `utf8mb4_unicode_ci` column: letters that differ only in an accent

- Moodle 5.3.2+ (Build: 20261215), core, `lib/dml/tests/dml_test.php`
  `core\dml_test::test_unique_index_collation_trouble`. Seen by comparing with MySQL
  8.4.13: the test passes on the bridge and fails on MySQL (the test itself warns that
  an accent-insensitive collation makes the unique index accent-insensitive).
- Schema and data:

```sql
CREATE TABLE phpu_test_table (
  id BIGINT(10) NOT NULL auto_increment,
  name VARCHAR(255) COLLATE utf8mb4_unicode_ci,
  CONSTRAINT PRIMARY KEY (id),
  UNIQUE KEY phpu_testtabl_nam_uix (name)
) ENGINE = InnoDB DEFAULT COLLATE = utf8mb4_unicode_ci ROW_FORMAT=Compressed;
INSERT INTO phpu_test_table (name) VALUES('aaa');
INSERT INTO phpu_test_table (name) VALUES('AAA');
```

- Statement: `INSERT INTO phpu_test_table (name) VALUES('aäa')`
- MySQL 8.4.13: the second insert fails with 1062 `Duplicate entry 'AAA' for key
  'phpu_test_table.phpu_testtabl_nam_uix'`, and so does the statement: 1062 `Duplicate
  entry 'aäa' for key 'phpu_test_table.phpu_testtabl_nam_uix'`.
- Bridge (B0): the second insert fails with 1062 too, with another text (`UNIQUE
  constraint failed: phpu_test_table.name`); the statement succeeds, and so does
  `INSERT … VALUES('aáa')` after it. The unique key tells `aaa` from `aäa`, which this
  collation does not on MySQL. Same root as M-01: only ASCII case is folded.
- Effect in Moodle: none seen (Moodle wants the accent-sensitive answer); a dump made
  from the bridge can hold rows that MySQL refuses to load under this collation.

## M-04 `NUMERIC(10,5)` values come back without their scale

- Moodle 5.3.2+ (Build: 20261215), core gradebook and quiz, seen in the browser run
  (`core-flows.mjs`, stage "gradebook"): `grade_grades.finalgrade` and `quiz_grades.grade`
  are `NUMERIC(10,5)` and read `7.125`, `10`, `27.125`. Reduced and compared with MySQL
  8.4.13 with the same statements through `mysqli`:

```sql
CREATE TABLE b8_dec (
  id BIGINT(10) NOT NULL auto_increment,
  g NUMERIC(10,5),
  q NUMERIC(10,5) NOT NULL DEFAULT 0,
  CONSTRAINT PRIMARY KEY (id)
) ENGINE = InnoDB DEFAULT COLLATE = utf8mb4_unicode_ci;
INSERT INTO b8_dec (g, q) VALUES (7.125, 10), (9.99999, 0), (NULL, 1.5);
```

- Statements: `SELECT g, q FROM b8_dec ORDER BY id` and
  `SELECT SUM(g), MAX(q), g + q FROM b8_dec WHERE id = 1`
- MySQL 8.4.13: `["7.12500","10.00000"], ["9.99999","0.00000"], [null,"1.50000"]` and
  `["7.12500","10.00000","17.12500"]`.
- Bridge (B0): `["7.125","10"], ["9.99999","0"], [null,"1.5"]` and
  `["7.125","10","17.125"]`. The numbers are equal; the text is not.
- Effect in Moodle: none seen. Moodle turns grades into floats before it compares or
  shows them (the grader report shows 27.13, the quiz 10.00). Code that compares the
  strings, or that shows them as they come, would differ.
- Documented in the bridge as a known difference ("Decimals are … shown without the
  final zeros").
- Compared since with the same Moodle on native MySQL 8.4.13 (`results/native-mysql.json`):
  the eight pages opened (grader report, user report, gradebook setup, single view, quiz
  report, quiz questions, quiz settings, question form) and the web service of the user
  report show the same digits on both. The course backup differs: Moodle writes the text
  that it reads, so `gradebook.xml`, `grades.xml` and `quiz.xml` have `7.125`, `10` and `1`
  where MySQL's have `7.12500`, `10.00000` and `1.0000000`. The bridge restores its own.

## M-05 `mysqli_result::fetch_fields()` is missing in the lookalike

- Not from Moodle (its driver does not call it): seen from the test probe, which asked
  the connection under Moodle's driver for the names of a result's columns.
- Statement: any `SELECT`, then `$result->fetch_fields()`.
- MySQL (`mysqli`): an array of objects with `name`, `table`, `type`, …
- Bridge (B0): `Error: Call to undefined method MysqlSqliteBridge\Mysqli\Result::fetch_fields()`.

## M-06 `SELECT @@innodb_ft_…` answers NULL, and Moodle's search finds other pages

- Moodle 5.3.2+ (Build: 20261215), core, `search/engine/simpledb/classes/engine.php`,
  `get_fulltext_query()` and `get_mysql_stopwords()`: before it writes a search, Moodle
  asks which words the server does not index, and leaves them out. Seen on
  `/search/index.php`, compared with native MySQL 8.4.13.
- Statements: `SELECT @@innodb_ft_min_token_size`, `SELECT @@innodb_ft_enable_stopword`,
  `SELECT @@innodb_ft_server_stopword_table`
- MySQL 8.4.13: `3`, `1`, `NULL`. Bridge (B0, and pre1): `NULL`, `NULL`, `NULL`. Moodle
  reads that as "every word is indexed".
- Effect, with one page "Fotosíntesis" ("La fotosíntesis convierte la luz …") in the course:

| typed | AGAINST on MySQL | result | AGAINST on the bridge | result |
| --- | --- | --- | --- | --- |
| `what luz` | `+luz*` | the page | `+what* +luz*` | nothing |
| `the fotosíntesis` | `+fotosíntesis*` | the page | `+the* +fotosíntesis*` | nothing |
| `l'energía` | no search is sent | nothing | `+l*` | the page |
| `la`, `how` | no search is sent | nothing | `+la*`, `+how*` | nothing |

- The other 11 of the 16 searches send the same text and find the same. `MATCH … AGAINST`
  itself agreed with MySQL in 12 boolean searches sent to both, `+what*`, `+the*`, `+la*`
  and `+l*` among them.
- The lead says that it is fixed on the branch of PR 6; not verified here. The searches are
  in `core-flows.mjs` (stage "global search", `shown` and `asked`), to repeat on the candidate.

## M-07 `ALTER TABLE … ADD … AFTER …` puts the column at the end

- mod_customcert 2026100500 upgraded to 2026100510 (`core-flows.mjs`, flow "upgrade").
  Its upgrade adds `notifystudents` after `emailstudents` and `keeplocalcopy` after
  `language`; Moodle writes that as `AFTER` (`lib/ddl/sql_generator.php`, line 716).
- Reduced: `CREATE TABLE c (id BIGINT(10) NOT NULL auto_increment, a VARCHAR(10), z
  VARCHAR(10), CONSTRAINT PRIMARY KEY (id)) ENGINE = InnoDB;` then
  `ALTER TABLE c ADD b VARCHAR(10) DEFAULT NULL AFTER a`, `SHOW COLUMNS FROM c`.
- MySQL 8.4.13: `id, a, b, z`. Bridge (B0, pre1): `id, a, z, b`.
- Effect in Moodle: none seen (it names its columns); the upgraded `customcert` has its
  columns in another order than a fresh install, and on MySQL in the same.
- Documented in the bridge as a known difference.

## Not SQL: a second connection to the same file

`core\dml_test::test_concurent_transactions`, `test_session_locks`,
`test_get_server_info_dbfamily_mysql` and `core\ddl_test::test_concurrent_temp_tables`
open a second connection with the same settings. The Playground's driver opens the
file with `locking_mode=EXCLUSIVE`, so the second `Engine::open()` fails with
`SQLSTATE[HY000]: General error: 5 database is locked` and Moodle reports
`dml_connection_exception`. These four tests end in error before sending any statement
of their own; they are reported apart and never as passed.

## Not SQL: the installer in the browser (a bundle built with `MYSQL_SNAPSHOT=0`)

Two things stop Moodle 5.3.2+ from installing in the browser in `?db=mysql` at the host's
commit 2cad6d1, and neither is a statement:

- The host's installer (`__install_database.php`, stage "core") loads
  `lib/xmldb/xmldb_file.php` without `lib/ddllib.php` and ends with
  `Class "xmldb_object" not found` before it sends any SQL; the next stages then read
  `Table 'mdl_config' doesn't exist`. The same `require` alone fails in the PHP CLI.
- With that file loaded first (`identity.mjs --load-ddllib`, in the browser only and
  labelled), the stages "core" (267 `CREATE TABLE` statements), "plugins" and "themes"
  finish through the bridge, and "finalize" stops in `admin_apply_default_settings()`:
  `Allowed memory size of 536870912 bytes exhausted (tried to allocate 2293760 bytes) in
  lib/classes/string_manager_standard.php:142`. Whether the default mode does the same is
  not known: every bundle has a snapshot for it, so its installer never runs.

## On the final candidate (c4680b0, checksum 684e2978…22c6)

`sql-cases.php` and `sql-cases.mjs` send these cases (68 statements, with M-08 and M-09 below) natively and in the
browser; both gave the same answers. `results/final/sql-cases.json` has every statement with the answer of MySQL
8.4.13, B0, the candidate and the candidate with `mysql_collations`. As MySQL (value or error number): 37, 56 and 64.

| case | candidate | with `mysql_collations` |
| --- | --- | --- |
| M-01 `=`, `IN`, `DISTINCT`, `GROUP BY` and accents | as B0 (documented) | as MySQL |
| M-02 `MODIFY` to a shorter `VARCHAR` | fixed: 1265 with MySQL's text | the same |
| M-03 a unique key and accents | as B0 (documented) | as MySQL: 1062 |
| M-04 the scale of a decimal | fixed | the same |
| M-05 `fetch_fields()` | as B0: missing | the same |
| M-06 `@@innodb_ft_…`, and what Moodle's search finds | fixed when a statement asks for one variable, as Moodle does; `SELECT @@a, @@b` is still `NULL, NULL` (documented) | the same |
| M-07 `ADD … AFTER` | as B0 (documented) | the same |
| M-08 a text longer than its column (new) | fixed: 1406, and the spaces at the end are cut | the same |
| M-09 counts, ids, `CURRENT_DATE` (new) | fixed: `UPDATE` 0 rows when nothing changes; upsert 0, 2 and 1; `ROW_COUNT()`; `CURRENT_DATE` without parentheses | the same |

The text of 1062 names the column and not the key, and that of 1406 has no "at row 1".
