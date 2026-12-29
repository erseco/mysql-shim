# Known differences from MySQL

- One connection: named locks are always granted; nothing ever blocks. Only a lock function that is alone in
  its `SELECT` is answered: `SELECT GET_LOCK('a', 0), 2` gives the text `1=1`, and `IS_FREE_LOCK('a') + 0` is
  error 1305. When several processes open one file,
  there is one writer at a time: another write waits for it, for the 60 seconds of PDO's timeout unless
  `busy_timeout` is among the `pragmas`, and then fails with error 1205. MySQL only makes a write wait for the
  rows that another one holds.
- `LIKE` and `ORDER BY` ignore the case and the accents, as in MySQL. A letter that is not another one with an
  accent, such as `ł`, `ø`, `đ` or `æ`, is a letter of its own that sorts after the `z`, as with
  `utf8mb4_general_ci`. With `utf8mb4_unicode_ci` MySQL sorts it next to `l`, `o`, `d` or `a`, and with
  `utf8mb4_unicode_520_ci` or `utf8mb4_0900_ai_ci` it also finds `Łódź` with `LIKE 'lodz'`. `=`, `IN`,
  `GROUP BY`, `DISTINCT` and unique keys only ignore the case of ASCII letters:
  `name = 'Jose'` does not find `José`. So does an `ORDER BY` in a `UNION`, by a
  name that a subquery gives, or by a position after a `*`. Columns with bytes or a `_bin` collation, and what is
  computed from them, are case-sensitive. When such a column is compared with an
  ordinary one with `=` or `IN`, and nothing is computed, the one on the left
  decides. Rows of constants or of what is computed, as in `(1, 'x') = (1, 'X')` or
  `(id, LOWER(name)) = (2, 'JOSE')`, are compared byte by byte. A text is not equal to bytes that come from a
  subquery or from the other query of a `UNION`: `name IN (SELECT raw …)` finds nothing. A `UNION`
  whose first query has `DISTINCT`, `GROUP BY`, `HAVING` or `LIMIT` compares the
  texts like that query, although another one has a `_bin` column. Older versions
  of SQLite, such as 3.46, ignore the `DISTINCT` of the other queries.
- `LIKE` and `ORDER BY` ignore the case of what is computed from a column with bytes, as in
  `CONCAT(raw, 'x') LIKE 'a%'`. `LIKE` also ignores the one of such a column when a text column of any table
  has the same name, and in a statement that reads from a subquery, or has `WITH` or `HAVING`.
  The other way round, a text column tells the accents apart in `LIKE` and `ORDER BY` when a column with a
  `_bin` collation of any table has its name, and in `ORDER BY` also when a number column has it.
- `COLLATE x` counts, with the letters of their own that Spanish, Swedish and Danish have, such
  as the ñ. Those of other languages sort like `utf8mb4_0900_ai_ci`. The collation of a column
  only counts if it ends in `_bin`.
- What gives values of a `DATE` and a `DATETIME`, such as `UNION` or `COALESCE()`,
  shows the `DATE` without a time, and `DISTINCT` takes it for another value.
- A date in a row, or next to `IN (SELECT …)`, is only equal to a value of its own
  type: `day IN (SELECT n FROM t)` does not find the number 20240105.
- A `TIME` is compared with a `DATE` or a `DATETIME` as text. For MySQL it is a time
  of today.
- A `TIME` column only takes `HH:MM:SS` up to `23:59:59`. A number, as `140709`, or a text of digits is stored
  as `12:00:00` without an error, and `'24:00:00'` as `00:00:00`. `'1:2:3'`, `'25:00:00'` and a negative time are
  error 1292. It is compared with a text as text: `t > '9:00'` finds nothing.
- `DATETIME`, `TIMESTAMP` and `TIME` columns do not keep the fraction of a second,
  not even as `DATETIME(3)`. It is dropped and not rounded.
- A date is compared as text with a text that is not a constant, such as a
  `VARCHAR` column, or whose year has two digits, as in `'240101'`. MySQL reads a
  date in that text.
- A number that is computed, as in `made > 20240100 + 5` or `day = 100 + 1`, or that is in a column,
  is compared with a `DATE` or a `DATETIME` as a number, and MySQL reads a date in some of them.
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
  A number above 9223372036854775807 is refused with error 1366, except 18446744073709551615, which is stored
  as 9223372036854775807. `~0` is -1.
- JSON is written without white space, and `->` compares its result as JSON text.
- `UNION` may keep the last of two texts that are equal except for the case.
- A string is a number for a comparison only when all of it is one. MySQL also
  reads `'12abc'` as 12 and `'abc'` as 0.
- Two columns of different types that are not dates, and a text column with `=`, `<>` or `IN` and a
  number (`code = 5` does not find `'05'`), are compared by SQLite's rules, so
  that indexes can be used.
- `GROUP BY … WITH ROLLUP` is refused. So is a function that is in neither
  SQLite, the translator nor `Calls`.
- `SET foreign_key_checks` inside a transaction takes effect when it ends.
- With `ANSI_QUOTES` or `PIPES_AS_CONCAT` in `sql_mode`, and so with `ANSI`, a statement goes to the translator
  as it is written, and much of this list does not describe it: `LIKE` and `ORDER BY` tell the accents apart, a
  date is not equal to a number, nor an `ENUM` to its position, a division of two integer columns has no decimals, an
  `UPDATE` reads the old value of a column that it has just assigned, and `DIV` or
  `GROUP_CONCAT(… SEPARATOR …)` are syntax errors. With `ANSI_QUOTES` alone, `||` joins two texts, and in MySQL
  it is `OR`.
- `SHOW WARNINGS`, `SHOW ERRORS` and `SHOW STATUS` have no rows, and `@@warning_count` is `NULL`: after a
  statement that MySQL ends with a warning, such as an `INSERT IGNORE` that skips a row, there is nothing to
  read. `SHOW COUNT(*) WARNINGS` is an error.
- A file is one database: `select_db()` of the mysqli classes gives `true` and changes nothing, also for a name
  that does not exist, and `USE` with another name, except `information_schema`, is error 1105, and not 1049.
- The mysqli classes have no `prepare()`, `begin_transaction()`, `commit()`, `rollback()` nor `real_query()`: a
  call to one of them is an `Error` of PHP. A transaction is written with `START TRANSACTION` and `COMMIT`.
  There are no `mysqli_*()` functions. Only the global class of `mysqli.php` is a `mysqli` for a type declaration:
  a `Connection` is not, nor a result a `mysqli_result`, and there is no `mysqli_sql_exception`.
  `close()` does not release the file: PHP does, at the end of the request or when it collects cycles.
- `autocommit(false)` of the global `mysqli` class does nothing: what is not between `START TRANSACTION` and
  `COMMIT` is committed. `SET autocommit = 0` does work.
- After an `INSERT` where only some of the rows have an id of their own, `LAST_INSERT_ID()` may not be the first
  one that was generated.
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
- `0x41 = 'A'` is false, and so is a binary column compared with a number. `x'41' = 'A'` is true. A literal
  such as `0x10` or `0b101` is bytes everywhere and never a number: `0x10 + 0` is 0, `flags & 0x04` finds no row,
  `SET flags = flags | 0x08` changes nothing, and an integer column refuses `0x10` with error 1366.
- Trailing spaces count: `'a ' = 'a'` is false. It is true in MySQL with the older
  collations, such as `utf8mb4_unicode_ci`.
- `LEFT()`, `RIGHT()`, `REPEAT()` and `LPAD()` cut a length with decimals instead
  of rounding it, and `TIMEDIFF()` drops the fraction of a second.
- `CONCAT(5 / 2)` gives `2.5`, and MySQL gives `2.5000`. A `DOUBLE` without decimals has them
  in a text: `CONCAT(d, 'x')` gives `3.0x`, and not `3x`. `CONCAT(ROUND(d), 'x')` gives `3x`.
- `GROUP_CONCAT(DISTINCT … ORDER BY …)` sorts text that looks like a number as a
  number.
- A text that is written like a date without zeros, as `'2024-1-6'`, becomes `'2024-01-06'`, except next to a
  text column or as the value that one gets: `SELECT '2024-1-6'` gives `2024-01-06`, `'2024-01-06' = '2024-1-6'`
  is true, and `CONCAT('2024-1-8')` stores `2024-01-08` in a `VARCHAR`. So what `DATE_ADD()` gives from a text,
  as in `DATE_ADD('2024-01-05', INTERVAL 1 DAY)`, is equal to `'2024-1-6'` too. For MySQL they are two texts. It and
  `ADDDATE()` take `'2024-02-30'` for the first of March and not for `NULL`, do not read a date in
  the number `20240105`, and drop the fraction of a second. `ADDDATE()` rounds 2.5 days to 3, also
  when it is a `DOUBLE`, which MySQL rounds to 2. `INTERVAL 2.5 DAY` is cut to 2, and MySQL rounds it to 3.
- The date `0000-00-00` is refused where MySQL refuses it, in a strict mode with `NO_ZERO_DATE`, which is the
  default. As the `DEFAULT` of a column it is accepted there too, and MySQL gives error 1067. `INSERT IGNORE` refuses it
  as well, where MySQL stores it with a warning, and in a `TIMESTAMP` the error is 1105 and not 1292.
- `INSERT IGNORE` skips a row that has a `NULL` for a `NOT NULL` column. MySQL stores it with the default of
  the type.
- Not checked: `ONLY_FULL_GROUP_BY`, although `@@sql_mode` has it (`SELECT k, id FROM t GROUP BY k` gives a
  row), a `READ ONLY` transaction, which writes, and the content of a `JSON` column. A system variable that
  does not exist is `NULL` and not error 1193, and `SHOW INDEX` or `SHOW CREATE TABLE` of a table that does not
  exist have no rows, where MySQL gives error 1146.
- The index that a foreign key needs in the child table can be dropped. SQLite does not use it.
- `INSERT()`, the function, and `XOR` are errors. So is an `UPDATE` that reads a column
  after giving it a random value: `SET a = UUID(), b = a`.
- A full disk undoes the whole transaction, and not only the statement that fails with
  error 1114. When a row references another one twice, once with `ON DELETE CASCADE`,
  which of the two foreign keys counts first may not be the same.
- `ADD COLUMN … AFTER` and `FIRST` put the column at the end, which shows in
  `SELECT *` and in an `INSERT` without a list of columns. Dropping a column, an
  index or a foreign key that does not exist with `ALTER TABLE` is not an error. `DROP INDEX … ON` is, as in
  MySQL.
- These fail with an error: an `UPDATE` that writes to two tables, `INSERT
  IGNORE` with a row that breaks a foreign key, `RENAME COLUMN` or
  `RENAME TO` among other changes, `= ANY (…)`, `> ALL (…)`, `DEFAULT` in a list of values, `INSERT INTO t () VALUES ()`,
  `@variable := value` inside a query, `EXTRACT()` of two parts
  (`YEAR_MONTH`), generated columns,
  and the spatial functions, except the ones that store a geometry and read it back:
  `ST_GeomFromText()`, `ST_PointFromText()`, `ST_AsBinary()`, `ST_AsText()`,
  `ST_GeometryType()`, `ST_SRID()`, `ST_X()` and `ST_Y()`. The column keeps the
  bytes that MySQL keeps, but it does not refuse a text. Of the reference systems that
  have the latitude first, only 4326 does here.
- There are no views, triggers, routines or events. `information_schema` has
  their tables, empty.
- What is about the server, and not about the data of the one database, is refused with error 1105: `EXPLAIN`
  of a query, `DO`, `PREPARE` and `EXECUTE`, `SET GLOBAL`, `LOAD DATA`, `HANDLER`, `FLUSH`, `KILL`,
  `CREATE DATABASE`, `GRANT`, `CREATE USER`, `XA`, and `SHOW PROCESSLIST`, `ENGINES`, `CHARACTER SET`,
  `PLUGINS`, `PRIVILEGES` or `OPEN TABLES`. `SELECT … INTO` a variable or a file, and `DROP DATABASE`, are
  syntax errors. `EXPLAIN` of a table is answered, like `DESCRIBE`.
- `MATCH … AGAINST` finds the words that InnoDB finds with its default settings, for which `de` or `la`
  are nothing, with `+`, `-`, `word*` and quoted phrases in boolean mode. It ignores the case and
  the accents, also in a column with a `_bin` collation, where MySQL does not. `ß` is not `ss`, nor `œ`
  the same as `oe`. There is no relevance weighting, so rows may come in another order. Parentheses, `>`, `<`
  and `~` are ignored, and a query with a mistake is not an error.
