# Known differences from MySQL

- Named locks are local to a connection. `GET_LOCK()` counts repeated acquisitions and never waits.
  `IS_FREE_LOCK()`, `IS_USED_LOCK()`, `RELEASE_LOCK()` and `RELEASE_ALL_LOCKS()` see only that connection's locks,
  even when two connections open the same file. `CONNECTION_ID()` identifies a live connection in the PHP process.
  When several processes open one file,
  there is one writer at a time: another write waits for it, for the 60 seconds of PDO's timeout unless
  `busy_timeout` is among the `pragmas`, and then fails with error 1205. MySQL only makes a write wait for the
  rows that another one holds.
- `LIKE` ignores case and accents according to the supported collation for a column of a single table
  and a literal pattern, two literals after `SET NAMES`, or an explicit `COLLATE`. For example, `Łódź`
  matches `'lodz'` under `utf8mb4_unicode_520_ci` and `utf8mb4_0900_ai_ci`. Each `_` takes one character,
  so `æ` matches `'_'` but does not match `'ae'`. With a join or a computed value whose collation the
  bridge cannot tell, the simpler accent folding still treats `ł`, `ø` and `đ` as distinct letters. On ordinary
  text columns `=`, `IN` and unique keys only ignore the case of ASCII letters:
  `name = 'Jose'` does not find `José`. So does an `ORDER BY` in a `UNION`, by a
  name that a subquery gives, or by a position after a `*`. Columns with bytes or a `_bin` collation, and what is
  computed from them, are case-sensitive. In a `SELECT` comparing two text columns of the same character set,
  the `_bin` collation takes precedence on either side. Rows of constants or of what is computed, as in `(1, 'x') = (1, 'X')` or
  `(id, LOWER(name)) = (2, 'JOSE')`, are compared byte by byte. A text is not equal to bytes that come from a
  subquery or from the other query of a `UNION`: `name IN (SELECT raw …)` finds nothing. A `UNION`
  whose first query has `DISTINCT`, `GROUP BY`, `HAVING` or `LIMIT` compares the
  texts like that query, although another one has a `_bin` column. Older versions
  of SQLite, such as 3.46, ignore the `DISTINCT` of the other queries.
- `ORDER BY` on a text column of a single table uses the column's collation for common Latin letters in the
  supported UTF-8 families. With `utf8mb4_unicode_ci`, `Straße` and `Strasse` tie, and `æ` sorts after `az`
  and before `b`. With `utf8mb4_0900_ai_ci`, `æ` ties with `ae`. Both modes compare past embedded NULs.
  The Unicode families ignore a NUL and `utf8mb4_general_ci` gives it a weight.
  When sorting and comparing ranges, a shorter string in a padded collation compares
  as if it ended with spaces. For example, `'a\t'` sorts before `'a'` in `utf8mb4_general_ci`
  and after it in `utf8mb4_0900_ai_ci`. Expressions,
  joins and columns of unknown collation can still put `ß` and `æ` after `z`. Control characters, punctuation
  and other scripts can sort differently from MySQL.
- With the option `mysql_collations`, the text columns of the tables that are created with it compare as in MySQL
  with `=`, `<>`, `IN`, joins, `GROUP BY`, `DISTINCT` and in a unique key: see
  [the collations of MySQL](how-it-works.md#the-collations-of-mysql). What this list says about `=` and about
  trailing spaces is then only true of:
  - A column whose collation is not `utf8mb4_unicode_ci`, `utf8mb4_unicode_520_ci`, `utf8mb4_general_ci`,
    `utf8mb4_spanish_ci`, `utf8mb4_0900_ai_ci` or one that ends in `_bin`. The ones of `utf8mb3` are not among
    them, nor `uca1400_ai_ci` of MariaDB, which is also what MariaDB uses for `utf8mb4_0900_ai_ci`: here that
    name is the collation of MySQL.
  - A table that was created without the option and has not been migrated.
  - Expressions that mix different collations. In a `SELECT`, `CONCAT()`, `TRIM()`,
    `COALESCE()`, `LOWER()`, `UPPER()` and related functions can keep the collation of the column they read.
    The same applies to `STRCMP()`, `FIELD()`, `FIND_IN_SET()`, `NULLIF()` and a simple `CASE` with
    text alternatives, even without the option. All the `WHEN` texts in that `CASE` share a
    comparison. `FIND_IN_SET()` counts trailing spaces even when `=` ignores them. When `FIELD()` looks up a
    literal in binary columns, the bridge keeps MariaDB's byte comparison. MySQL uses the literal's collation.
  - Literals compared under a connection collation outside the supported families. For example,
    `SELECT 'José' = 'jose'` uses the connection collation. The bridge starts with `utf8mb4_general_ci`,
    as PDO with `charset=utf8mb4` does on MySQL 8.4. Use `SET NAMES utf8mb4 COLLATE utf8mb4_0900_ai_ci`
    to match the collation that `mysqli::set_charset()` selects.
  - A `UNION` with a star in the first query, or two incompatible explicit collations. Otherwise
    `SELECT 'JOSE' UNION SELECT name FROM people` compares with the collation of `name` in either order,
    even without the option. For comparisons, joins, `IN (SELECT …)` and `UNION`, a binary collation
    wins within one character set. Between `utf8mb4` and `latin1` or `ascii` the bridge uses the
    supported `utf8mb4` collation.
    Incompatible nonbinary collations of the same character set still use the one on the left where MySQL
    would return error 1267.
  - A `CHECK` that names a collation, as in `CHECK (name COLLATE utf8mb4_unicode_ci <> 'x')`. It compares as MySQL
    for a connection with the option, and as the release for one without it, which can write a row that the other
    refuses, as `'x '`. With such a row, a connection with the option cannot write the table again.

  In a `SELECT`, text ranges (`<`, `>`, `BETWEEN`), `MIN()` and `MAX()` use the same Latin letter order as
  `ORDER BY` when the column has a supported collation. SQLite may scan more rows when an index uses a
  different order. A key is built one character at a time, so pairs of characters with a weight of their own
  in some scripts can still sort differently. The option does not change `LIKE`.
- `LIKE` and `ORDER BY` ignore the case of what is computed from a column with bytes, as in
  `CONCAT(raw, 'x') LIKE 'a%'`. `LIKE` also ignores the one of such a column when a text column of any table
  has the same name, and in a statement that reads from a subquery, or has `WITH` or `HAVING`.
  The other way round, a text column tells the accents apart in `LIKE` and `ORDER BY` when a column with a
  `_bin` collation of any table has its name, and in `ORDER BY` also when a number column has it.
- In a `SELECT`, `GROUP BY`, `DISTINCT` and `COUNT(DISTINCT name)` use the MySQL keys listed above
  with either setting. `COUNT(DISTINCT a, b)` compares each column with its own key and skips rows
  with a `NULL` in either column. A star and a position after a star can still compare differently.
  An explicit `COLLATE` can also use those keys for equality. For example,
  `name COLLATE utf8mb4_unicode_ci = 'strasse'` matches `Straße`. For padded binary collations such as `utf8mb4_bin`, trailing spaces do not count.
  A comparison with a different collation from the index can require a scan. Writes and constraints
  keep the comparator registered on the connection. For sorting, Spanish, Swedish and Danish have
  letters of their own such as ñ. Other languages sort like `utf8mb4_0900_ai_ci`.
- What gives values of a `DATE` and a `DATETIME`, such as `UNION` or `COALESCE()`,
  shows the `DATE` without a time, and `DISTINCT` takes it for another value.
- `EXTRACT()` with a compound unit reads a date written as text like a `DATE` column. For a time unit
  MySQL may read the leading digits of that text as a time instead.
- A date in a row, or next to `IN (SELECT …)`, is only equal to a value of its own
  type: `day IN (SELECT n FROM t)` does not find the number 20240105.
- A `TIME` is compared with a `DATE` or a `DATETIME` as text. For MySQL it is a time
  of today.
- A `TIME` column accepts signed durations up to `838:59:59`, including `'1:2:3'`, `'1 02:03:04'` and
  `140709` for `14:07:09`. Writes round to the declared precision, or truncate with
  `TIME_TRUNCATE_FRACTIONAL`. It is still sorted and compared as text, so negative and three-digit
  hours can sort out of order. `t > '9:00'` can miss matching rows. The bridge does not recognize all
  the malformed values that MySQL reads up to the first invalid character with `IGNORE`.
- A `TIME` is one of today where it is stored as a date, in `CAST()`, in `DATE()` and with an `INTERVAL` of days. Any
  other function that reads a date, as `YEAR()` or `LAST_DAY()`, takes a day of 2000. So does a text that looks like a time
  with an `INTERVAL`, `'10:20:30' + INTERVAL 1 HOUR`, which is `NULL` for MySQL. In a column of dates such a text is a date
  with the year first, as in MySQL, and `'10:11:12.5'`, where MySQL takes the 5 for the hour, is error 1292.
- A write to `DATE`, `DATETIME` or `TIMESTAMP` reads a numeric `101` as `2000-01-01`. The string
  `'101'` is invalid. Compact strings such as `'240229'` and `'240229235959.5'` work, but not every
  separator that MySQL accepts. A `DATE` rounds the time to whole seconds before dropping it.
  The second example becomes `2024-03-01`, or `2024-02-29` with `TIME_TRUNCATE_FRACTIONAL`.
- Explicit writes to `DATETIME(p)` and `TIMESTAMP(p)` round to zero through six fractional digits.
  `TIME_TRUNCATE_FRACTIONAL` truncates instead, as MariaDB does by default. A `TIMESTAMP` uses the
  UTC range from `1970-01-01 00:00:01` to `2038-01-19 03:14:07.999999`. A comparison with a literal
  pads it to the column precision. Mixed expressions and old rows without those zeros can still
  compare as text. Opening an older database does not rewrite it or recover discarded fractions.
  `DEFAULT CURRENT_TIMESTAMP(p)` and `ON UPDATE CURRENT_TIMESTAMP(p)` use the same instant
  as `NOW(p)` across the statement. Their precision must match the column. Writes directly to
  SQLite outside the bridge get defaults with millisecond precision padded with zeros.
  In queries, `NOW(p)`, `CURTIME(p)` and their aliases share the same UTC time with up to six
  fractional digits. `SYSDATE(p)` reads the clock at each call. These explicit precisions require
  expression rewriting. With string inputs, `TIMEDIFF()`,
  two-argument `TIMESTAMP()` and `TIMESTAMPDIFF()` can use all six digits.
  `TIMESTAMPDIFF(MICROSECOND, a, b)` gives a signed integer, and larger units count only whole intervals.
- `YEAR()` returns an integer, as it does with PDO on MySQL and MariaDB. The comparison with
  MySQL records a type difference because it classifies MySQL's `YEAR` metadata as text.
- `TO_DAYS()`, `TO_SECONDS()` and `WEEK()` accept dates with hyphens and compact dates with six or eight
  digits. They reject some relaxed spellings that MySQL accepts, such as a date with slashes. `FROM_DAYS()`
  returns the zero date for a day in year zero. No warning is recorded for an invalid date.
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
- A text that is longer than its `CHAR`, `VARCHAR`, `BINARY` or `VARBINARY` column is refused, or cut when the
  mode is not strict or the statement has `IGNORE`, as in MySQL. The message of the error names the column and
  not the row: it is `Data too long for column 'name'`, and MySQL adds ` at row 2`, which SQLite does not tell.
  `LENGTH()`, `OCTET_LENGTH()` and `BIT_LENGTH()` count the full value, including embedded NULs.
  `CHAR_LENGTH()` and `CHARACTER_LENGTH()` count characters on both sides of a NUL in text
  literals and columns, and bytes in binary columns and binary casts. For those inputs,
  `LEFT`, `RIGHT`, `SUBSTR`, `SUBSTRING` and `MID` also count characters or bytes as appropriate.
  For example, `LEFT('é\0海', 2)` returns `é` followed by a NUL and `LEFT(BINARY 'é', 1)`
  returns just the first byte (`C3`). Binary strings keep their bytes through case conversion,
  concatenation and trimming. `UNHEX` accepts odd numbers of digits and returns `NULL` for invalid
  digits. `TO_BASE64` wraps at 76 characters. `FROM_BASE64` rejects incomplete groups.
  With a text column and a binary column, `CHAR_LENGTH(COALESCE(title, raw))` counts
  characters on rows with a title and bytes on rows that fall back to the binary column.
  This also works for slices with literal positions and lengths. A calculated length
  may still make `LEFT(COALESCE(title, raw), n)` count bytes in a title.
  A slice of malformed UTF-8 keeps the original bytes. Mixing such a binary literal
  with text in `CONCAT` can return a string where MySQL reports error 3854.
  Writes to `CHAR` and `VARCHAR` through the bridge also count past a NUL. SQLite constraints
  on their own, including a `CHECK` that uses
  `CHAR_LENGTH()`, stop at that character.
  A numeric literal is formatted before measuring the text. A `VARCHAR(5)` accepts
  `1e3` as `1000` and refuses `100 / 4`, which MySQL 8.4 writes as `25.000000000`. The extra digits
  of a quotient are kept for decimal literals when the divisor without its point fits in a PHP integer
  multiplied by ten. Calculated operands still use the scale of a `SELECT` and SQLite precision.
- `TINYTEXT`, `TEXT` and `MEDIUMTEXT` and their `BLOB` counterparts have limits of 255, 65,535 and
  16,777,215 bytes, including embedded NULs. Strict writes refuse oversized values with error 1406
  unless only trailing spaces overflow a text column. With `IGNORE` or in permissive mode, binary
  strings keep the first bytes and text keeps complete UTF-8 characters. The same applies when
  shortening a column in permissive mode, even where MySQL's `ALTER TABLE` cuts inside a character.
  SQLite's own size limit comes first for `LONGTEXT` and `LONGBLOB`.
- Newly created or rebuilt tables enforce integer and `DECIMAL` ranges. In strict mode, a value
  outside the range after rounding gives error 1264 (22003). The message names the column and omits
  the row number. With `IGNORE` or in permissive mode, values are clipped to the nearest bound.
  For example, 300 in a signed `TINYINT` becomes 127. SQLite's 64-bit signed integer and floating-point
  limits still apply. Very large decimals may round to the same value as the column limit. A
  `DOUBLE(20,8)` or `FLOAT(7,3)` does not enforce the declared scale.
- A `DEFAULT` that is longer than its `CHAR`, `VARCHAR`, `BINARY` or `VARBINARY` column is error 1067, as in
  MySQL. The spaces at the end of the default of a text that are too many are cut, which MariaDB refuses for a
  `VARCHAR`, and `SHOW CREATE TABLE` still shows them. A default that is a number out of the range of its
  column, or an expression, is not looked at. A table of an earlier version of this library that has such a
  default answers that error to whatever makes it again, until `ALTER TABLE … ALTER COLUMN … SET DEFAULT` gives
  the column another one.
- An `ALTER TABLE` that makes a column smaller than what its rows hold is refused, or cuts them when the mode is
  not strict, as in MySQL: for the lengths above and for the range of an integer or a `DECIMAL`.
  The row that the error tells is counted in the order in which SQLite keeps the rows, which is not always the
  one of the key. A smaller `DECIMAL` scale rounds the stored values. One that only
  gives a column another name, or a type that holds all that its type did, does not look at its rows, so a
  number that is out of the range of its column stays as it is. When the same statement shortens a column
  and adds a `CHECK`, the new constraint must hold for the resulting rows. In permissive mode, a single
  update applies all cuts and rounding together, so a constraint comparing two columns sees both final
  values. A violation undoes the entire change.
- A row that breaks a `CHECK` constraint gives MySQL error 3819 with SQLSTATE HY000. MariaDB gives 4025
  with 23000. `OPTIMIZE TABLE` and `REPAIR TABLE` can still report SQLite's error in a result row.
- MySQL, and not MariaDB, answers 1265 and not 1406 to a text that it copies from a column, or from the temporary
  table of a query, into a shorter column, also when only the spaces at its end do not fit. Here it is 1406, and
  those spaces are cut.
- Later assignments in a single-table `UPDATE` read a `CHAR` or `VARCHAR` value after the length limit.
  `CHAR` writes and defaults discard trailing spaces. Existing rows are not rewritten when a file opens.
  Other conversions such as truncating a `BLOB` can still leave later assignments reading the original value.
- A table that an earlier version of this library created is not measured until it is made again: by an
  `ALTER TABLE` that changes its columns or its indexes, a `RENAME TABLE`, an `OPTIMIZE TABLE` or a `REPAIR TABLE`.
  The last two change nothing else. Until then it takes a text that is longer than its column, but for what
  MySQL cuts: when the mode is not strict or the statement has `IGNORE`, the text is cut for this table too.
  Its rows keep what they have, including overlong text and out-of-range numbers. Once the table is made again, such
  a row cannot be written with that text: an `UPDATE` that names the column is error 1406, also when it gives
  the column the text that it has, as an application that saves whole records does. Find those rows with
  `SELECT … WHERE CHAR_LENGTH(col) > n`, or `LENGTH(col)` for a byte limit, and shorten them.
  `PRAGMA integrity_check` on the file tells of them too, as `CHECK constraint failed in` the table.
  An `ALTER TABLE` can preserve these older values while still enforcing application `CHECK` constraints.
- `rowid`, `oid` and `_rowid_` can be read in any table, because they are SQLite's names for
  its key. Assigning one is error 1054, as in MySQL.
- Integer arithmetic uses SQLite's signed 64-bit range. An `UNSIGNED` column checks its lower bound,
  but `BIGINT UNSIGNED` cannot hold the full range of MySQL. An `ENUM` can still store an unlisted value.
  A number above 9223372036854775807 is refused with error 1366, except 18446744073709551615, which is stored
  as 9223372036854775807. `~0` is -1.
- A `DECIMAL` is read with the digits of its scale, as a string, which is what MySQL gives:
  `1.50`, `0.10` and `-15.00` from a `DECIMAL(10,2)`. **This is a change:** it was a number
  in PHP, `1.5`, and code that tests it with `is_float()` or compares it with `===` to a number
  has to change. So is what MySQL works out as a `DECIMAL` from columns and from numbers that
  are written with decimals: `SUM(price)` gives `140.30`, `price * 2` gives `107.94`, `price / 3`
  gives `17.990000` and `10 / 4` gives `2.5000`; and the same after `AVG()`, `MIN()`, `MAX()`,
  `ROUND()`, `TRUNCATE()`, `ABS()`, `MOD()`, `COALESCE()`, `IFNULL()`, `NULLIF()`, `GREATEST()`, `LEAST()`,
  `LAG()`, `LEAD()`, `FIRST_VALUE()`, `LAST_VALUE()`, `NTH_VALUE()` and `CAST(… AS DECIMAL(p,s))`,
  through a subquery, a `UNION`, a star and another name. A branch that gives `NULL` leaves
  the scale alone. With a `DECIMAL(10,2)` price of 1.50, `(SELECT MAX(price) FROM items) + 1`
  gives `2.50`. Half is rounded away from zero. As of 0.4.2 a scale of zero also gives a string,
  including `DECIMAL(10,0)`, `ROUND(price)` and the `SUM()` of integers. `COUNT(*)` stays an integer.
  `CONCAT`, `CONCAT_WS`, `GROUP_CONCAT(price)`, `CAST(price AS CHAR)`, `CONVERT(price, CHAR)`
  and the length functions also keep the scale. For a `DECIMAL(10,2)` with a value of −15,
  `CONCAT(price, ' EUR')` gives `-15.00 EUR` and `LENGTH(price)` gives 6. What is not the same:
  it is stored as a `REAL` of SQLite, which has 15 digits. A column that shows more of them, such as
  a `NUMERIC(32,16)`, still has the zeros of its scale when its number is written with 15 digits
  or fewer, so 42 is read as `42.0000000000000000`; a number with more is read as the number that
  SQLite keeps, and not as a string: `12345678901234567890.1234567891` in a `DECIMAL(30,10)` is
  `12345678901234567000`, an integer above 2^53 loses its last digits, it is also compared and added as the number
  that SQLite keeps, so `value = 9007199254740993` does not find the row that was stored with it.
  Leading zeros do not count towards the 15 significant digits. A product like `0.1 * 0.10000000 * 0.10000000`
  is read as `0.00100000000000000`. A number rounded on storage can still look exact:
  `99999999999999.999999` in a `DECIMAL(20,6)` is read as `100000000000000.000000`.
  `IF()` and `CASE` whose values
  have different scales show the longest one in every row, as MariaDB does, so
  `IF(price > 0, price, 0)` gives `0.00` where MySQL gives `0`; `ROUND(price, 4)` of a
  `DECIMAL(10,2)` gives `53.97`, as MySQL does, and MariaDB gives `53.9700`. A text alternative
  keeps each decimal's own scale in `IFNULL(price, 'n/a')`, `IF()`, `COALESCE()`, `CASE` and
  explicit values of a `UNION`. In a `SELECT`, the configured MySQL version determines which parts
  of an executable comment are read. An index hint such as `/*!40100 FORCE INDEX (PRIMARY) */`
  keeps the scale of the selected columns. When a change in quoting prevents rewriting the
  statement, the result can still be the number `1.5`.
- JSON is written without white space, and `->` compares its result as JSON text.
- `UNION` may keep the last of two texts that are equal except for the case.
- In a `SELECT`, a string literal compared with a numeric literal or computed number uses its
  numeric prefix. For example, `'12abc' = 12` and `'abc' = 0` are true. Two strings still compare as text.
  Comparisons with a numeric column and comparisons in writes may require a fully numeric string.
  A partial number does not generate MySQL's truncation warning.
- In a `SELECT`, `code = 5` and `code IN (5, 6)` can find `'05'`, `' 5'` and `'5x'` in a text column.
  Converting each row to a number prevents an index lookup on that column. To look up the exact text
  with the index, use `code = '5'`. Lists mixing numbers and strings, comparisons between columns of
  different types other than dates, and equality in writes still follow SQLite's rules in some cases.
- `GROUP BY … WITH ROLLUP` is refused. So is a function that is in neither
  SQLite, the translator nor `Calls`. `CURRENT_USER` and `USER()` are two of them:
  the engine has no users.
- `SET foreign_key_checks` inside a transaction takes effect when it ends.
- A foreign key to a table that does not exist fails with error 1824 in `CREATE TABLE` and `ALTER TABLE`,
  as in MySQL. MariaDB gives 1005. A schema import can create the child first with `foreign_key_checks = 0`.
  Once checks resume, SQLite needs the parent table even for a `NULL` key. Until it exists, an `INSERT`,
  `DELETE` or `UPDATE` of the key can give error 1146.
- A session starts with `@@autocommit` and `@@foreign_key_checks` set to 1, `@@time_zone` set to
  `+00:00` and the UTF-8 settings of a PDO connection using `utf8mb4` and `utf8mb4_general_ci`.
  `SET NAMES` for UTF-8 sets the client, connection and results character sets and the connection
  collation. Other encodings are ignored. The bridge still exchanges UTF-8, uses UTC for the clock
  and compares literals as described above. `SET` of a session variable to `DEFAULT` restores the
  initial bridge value when it has one.
- A system variable that the library does not keep, such as `@@max_allowed_packet`, is `NULL` until
  a `SET` gives it a value. One that does not exist is `NULL` too, and can be set, where MySQL
  answers error 1193. `@@sql_mode` and `@@version` have their values. A `SELECT` can read
  `@@innodb_ft_min_token_size`, `@@innodb_ft_max_token_size`, `@@innodb_ft_enable_stopword` and
  the variables in the connection's `variables` option in any order, with or without aliases.
  The two token sizes are global. Asking for either with `@@SESSION` or `@@LOCAL` gives error 1238.
  Mixing these settings with other expressions or reading them from a table can still give `NULL`.
- With `ANSI_QUOTES` or `PIPES_AS_CONCAT` in `sql_mode`, including `ANSI`, a `SELECT` still uses the
  usual expression rules unless it contains a double quote with `ANSI_QUOTES` or a `||` operator with
  `PIPES_AS_CONCAT`. In those cases the translator reads it as written, so integer division can lose
  its decimals and `DIV` can fail. Writes also go to the translator as written. An `UPDATE` then
  reads the old value of a column it has just assigned.
- `SHOW WARNINGS` lists text and binary truncations in `INSERT` and `REPLACE`, and the last query error.
  `SHOW ERRORS` lists just the error. Both keep up to 64 messages per connection. Their `COUNT(*)` forms
  and `@@warning_count` and `@@error_count` give the counts before that limit. Reading the variables
  clears the messages. Repeating either `SHOW` keeps them. Other warnings, such as a skipped duplicate,
  a truncated `UPDATE` or a number outside its range, are missing. `SHOW STATUS` has no rows.
- A file is one database: `select_db()` of the mysqli classes gives `true` and changes nothing, also for a name
  that does not exist, and `USE` with another name, except `information_schema`, is error 1105, and not 1049.
- The mysqli classes have no `prepare()`. A call to it is an `Error` of PHP.
  `begin_transaction()`, `commit()` and `rollback()` accept a name but refuse nonzero flags with error 1235.
  There are no `mysqli_*()` functions. Only the global class of `mysqli.php` is a `mysqli` for a type declaration:
  a `Connection` is not, nor a result a `mysqli_result`, and there is no `mysqli_sql_exception`.
  `close()` does not release the file: PHP does, at the end of the request or when it collects cycles.
- `autocommit(false)` of the global `mysqli` class does nothing: what is not between `START TRANSACTION` and
  `COMMIT` is committed. With `SET autocommit = 0` a read of a table starts a transaction. A plain
  `SELECT` without a table, such as `SELECT @@autocommit` or `SELECT 1 FROM DUAL`, leaves it closed.
- When a statement fails, `query()` of the mysqli classes answers `false`. The mysqli of PHP throws a
  `mysqli_sql_exception` since PHP 8.1 unless the application turns that off, so code that only catches the exception
  goes on after an error here. There is no `mysqli_report()`, no `MYSQLI_REPORT_*` and no `mysqli_driver`. A result has
  no `fetch_fields()` or `fetch_field()`.
- The id of an `INSERT` is the first one that it generated, as in MySQL, also when some of its rows bring
  their own id as a plain integer or a quoted integer. With `NO_AUTO_VALUE_ON_ZERO`, an explicit zero or
  `DEFAULT` for the id stores zero. A missing id or `NULL` still generates one.
  In an `INSERT ... VALUES` that omits the id, a duplicate key error still reserves the ids of the list.
  A multi-row insert that fails after writing a row can also change `LAST_INSERT_ID()` even though SQLite
  undoes the rows. The engine detects this by a change in SQLite's last row id. If it already held that
  number from another table, the engine can miss the change.
- With `INSERT IGNORE` and `ON DUPLICATE KEY UPDATE`, a row that was skipped or updated leaves its id for
  the next row of the list. The next statement starts after the whole reservation. This applies to lists
  of values without subqueries or triggers. For an upsert, it requires named columns that omit the id
  and an update that does not use it. Other forms can leave gaps between rows.
  A list mixing supplied and generated ids reserves one number per row at the first generated id.
  If a larger supplied id takes a later row beyond this range, the unused part is reserved again.
  In a translated `INSERT`, the bridge observes each computed id once and discards skipped rows.
  On the direct path it looks up the first generated id after the statement, so outside a transaction
  it may see a row added by another connection.
- After `ROLLBACK` or `ROLLBACK TO SAVEPOINT`, the bridge restores the highest id of each
  auto-increment column. When PHP releases an engine opened with `Engine::open()`, it does the same
  for an unfinished transaction unless the application has called `pdo()`. A PDO supplied to the
  constructor or returned by `pdo()` can outlive the engine, so the caller still owns its transaction.
  If that connection closes without a rollback, or another writer takes the file before the bridge can
  restore the counter, SQLite can reuse ids.
- Affected rows are the rows that changed, which is what MySQL counts unless the client asks for the rows that
  match: an `UPDATE` does not count a row that it leaves as it was, and `ON DUPLICATE KEY UPDATE` counts 1 for
  a row that it adds, 2 for one that it changes and 0 for one that it leaves. **This is a change:** an `UPDATE`
  used to count every row that it matched, and an upsert 1 for each row. The option `found_rows` of
  `Engine::open()` counts the rows that match, as `CLIENT_FOUND_ROWS`, `MYSQLI_CLIENT_FOUND_ROWS` and
  `PDO::MYSQL_ATTR_FOUND_ROWS` do: then an upsert counts 1 for a row that it leaves. The Doctrine driver takes
  it, or `PDO::MYSQL_ATTR_FOUND_ROWS`, in `driverOptions`; the global `mysqli` class has no place for it.
  Without the option an `UPDATE` still counts the rows that match, and an upsert 2 for a row that it leaves
  (with the option too, where MySQL counts 1), when a new value may not be the same if it is worked out twice:
  an assignment to a variable, a subquery other than a simple `(SELECT literal)`, or a function
  outside a short list. A simple read such as `SET v = @one` uses the session value, so a row
  that already has that value counts as unchanged.
  The list includes `ABS()`, integer `CAST()`, `COALESCE()`, `CONCAT()`, `GREATEST()`, `IF()`, `IFNULL()`,
  `LEAST()`, `LOWER()`, `NULLIF()`, `ROUND()`, `TRIM()`, `UPPER()` and `VALUES()`. Simple comparisons,
  arithmetic and `CASE` also work. The last assignment to a column determines its final value.
  An `UPDATE` with `ORDER BY` or `LIMIT` selects the matching rows before excluding unchanged ones.
  Some expressions remain outside this check, including `UPPER()` and `LOWER()` of a number, `ROUND()`
  of a `DOUBLE` and assignments to names in double quotes under `ANSI_QUOTES`. An `UPDATE` of several
  tables or a database-qualified table still counts matches.
  For assignments that can be compared, the translator compares the bytes, dates, times and years as
  they will be stored, after conversion and truncation. `ALTER TABLE … MODIFY` and `CHANGE` convert
  dates, times and years as the rows are copied, before checking unique keys. A literal temporal
  default is converted when the column is defined, including an `ALTER COLUMN … SET DEFAULT`.
  An `UPDATE` can skip unchanged literal defaults. A generated default such as `UUID()` is evaluated once per row.
  Other values can count as changed too, including an `ENUM` or a `SET` in other letters or in another
  order, a `JSON` with other spaces (which MariaDB counts too), and 0.3 given to a `DOUBLE` that holds
  `0.1 + 0.2`. An `ENUM` or a `SET` that is
  given the number 2 does change because it keeps the text `'2'`. The other way round, a
  `DOUBLE` that holds `-0.0` and is given 0 stays as it is and does not count, as in MariaDB; MySQL writes the
  0. A row that an `UPDATE` leaves as it was is not written, so a trigger that was made in SQLite through
  `pdo()` does not run for it, and in MySQL a trigger runs for every row that matches; with `found_rows` every
  row is written. `ROW_COUNT()` gives what the last statement counted.
- `FOUND_ROWS()` counts the rows of the last result after `LIMIT`. With `SQL_CALC_FOUND_ROWS` it counts
  all matching rows before the limit. For a streaming cursor without that option, only rows read so far count.
  Writes leave the last count in place. MySQL can instead report how many rows an `UPDATE` matched.
- `REPLACE` counts each row it inserts and each row it deletes, even if several keys conflict with the
  same row. If SQLite triggers are installed through `pdo()`, it compares the table size before and
  after the statement to preserve those triggers' behaviour. This can take longer on a large table.
  Cascading deletes or triggers that also change the number of rows in the same table can affect the count.
- For `ALTER TABLE … MODIFY` and `CHANGE`, the affected-row count follows MySQL's usual copy rules.
  A type change, a shorter `VARCHAR` or `VARBINARY`, or a wider one that crosses the 255-byte length
  boundary counts every row once. A rename, a new position, or a wider integer display alone counts none.
  Changing the collation of an indexed column counts the rows as in MySQL. MariaDB can report zero.
  The count uses the rows present here, which can differ after a write the server would have refused.
  This is an estimate of which operations would use a copy. The engine does not implement InnoDB's
  choice of algorithm for every table option, index or storage format.
  For a single nullable numeric or binary column at the end of a table, without a non-null
  default, key or extra constraint, the bridge can use SQLite's `ADD COLUMN` directly.
  This preserves indexes and SQLite triggers. SQLite can still scan rows to check a new limit.
  An older table missing column limits still goes through a rebuild.
- An upsert that changes the `AUTO_INCREMENT` column reports the resulting id for expressions such
  as `id = id + 100` and `n = n + 1, id = id + n`. It also supports `id = LAST_INSERT_ID(id)`.
  For a new id that cannot safely be evaluated twice, `insert_id` can still be 0. `VALUES (…) AS new`
  is an error.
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
- `CONCAT(5 / 2)` keeps all four fractional digits and gives `2.5000`. For a `DOUBLE` column with
  the value 3, `CONCAT(d, 'x')` gives `3x` and `LENGTH(d)` gives 1. The length functions and
  `CAST(… AS CHAR)` also use the short exponent of MySQL, so `CHAR_LENGTH(1e15)` gives 4.
  A `FLOAT` column gives six significant digits in these conversions. SQLite still stores the
  number in double precision, so calculations on it can differ. Some builds of SQLite can
  lose the sign of a stored zero or round the last digits of a very small or large value.
- `GROUP_CONCAT(DISTINCT … ORDER BY …)` sorts text that looks like a number as a
  number.
- A text that is written like a date without zeros, as `'2024-1-6'`, becomes `'2024-01-06'`, except next to a
  text column or as the value that one gets: `SELECT '2024-1-6'` gives `2024-01-06`, `'2024-01-06' = '2024-1-6'`
  is true, and `CONCAT('2024-1-8')` stores `2024-01-08` in a `VARCHAR`. So what `DATE_ADD()` gives from a text,
  as in `DATE_ADD('2024-01-05', INTERVAL 1 DAY)`, is equal to `'2024-1-6'` too. For MySQL they are two texts. It and
  `ADDDATE()` take `'2024-02-30'` for the first of March and not for `NULL`, do not read a date in
  the number `20240105`, and drop the fraction of a second. `ADDDATE()` rounds 2.5 days to 3, also
  when it is a `DOUBLE`, which MySQL rounds to 2. `INTERVAL 2.5 DAY` is cut to 2, and MySQL rounds it to 3.
- In strict mode with `NO_ZERO_DATE`, the default, writing `0000-00-00` to a `DATE`, `DATETIME` or
  `TIMESTAMP` gives error 1292. With `INSERT IGNORE` or `UPDATE IGNORE`, zero dates and invalid date
  literals such as `'2024-02-30'` are stored as zero dates. No warning is recorded. An invalid literal
  `DEFAULT`, including a zero date under these modes, gives error 1067. A default written as an
  expression can still give a value in a different format.
- With `INSERT IGNORE` and `UPDATE IGNORE`, a `NOT NULL` column given `NULL` gets the default of its type,
  even when a different default is declared. An omitted column keeps its declared default. The bridge
  does not record the warning. Spatial columns have no implicit default.
- Not checked: `ONLY_FULL_GROUP_BY`, although `@@sql_mode` has it (`SELECT k, id FROM t GROUP BY k` gives a
  row), a `READ ONLY` transaction, which writes, and the content of a `JSON` column. A system variable that
  does not exist is `NULL` and not error 1193.
- The index that a foreign key needs in the child table can be dropped. SQLite does not use it.
- An `UPDATE` fails if it reads a column
  after giving it a random value: `SET a = UUID(), b = a`. After `SET a = DEFAULT`, `b = a` gives `b` the value
  that `a` had before the `UPDATE`.
- A full disk undoes the whole transaction, and not only the statement that fails with
  error 1114. When a row references another one twice, once with `ON DELETE CASCADE`,
  which of the two foreign keys counts first may not be the same.
- These fail with an error: an `UPDATE` that writes to two tables, `INSERT
  IGNORE` with a row that breaks a foreign key, `RENAME COLUMN` or
  `RENAME TO` among other changes, `= ANY (…)`, `> ALL (…)`, `DEFAULT(column)` inside an expression,
  `@variable := value` inside a query, generated columns,
  and the spatial functions, except the ones that store a geometry and read it back:
  the [MySQL constructors from WKT](https://dev.mysql.com/doc/refman/8.4/en/gis-wkt-functions.html)
  including the multi-geometry and collection forms, `Point()`, `ST_AsBinary()`, `ST_AsWKB()`,
  `ST_AsText()`, `ST_AsWKT()`, `ST_AsGeoJSON()`,
  `ST_GeometryType()`, `ST_SRID()`, `ST_X()`, `ST_Y()`, `ST_NumPoints()` and `ST_ExteriorRing()`,
  and the spatial operations described below. The column keeps the
  bytes that MySQL keeps, but it does not refuse a text. Of the reference systems that
  have the latitude first, only 4326 does here. `ST_SRID()` with a second argument, which MariaDB
  does not have, changes the number as MySQL does, and no coordinate. For 4326 it refuses a
  longitude or a latitude out of range with the errors 3731 and 3732 of MySQL, which stop the whole
  `UPDATE`. Both the WKT constructors and `ST_SRID()` round numeric SRIDs, read the initial
  integer from text and reject values outside 0 through 4294967295. Within that range
  there is no list of reference systems here, and MySQL refuses
  the ones that it does not know, and looks at the range for every geographic one, such as 4269.
  The text constructors also check coordinates in 4326, with errors 3616 for longitude and
  3617 for latitude. For example, `ST_GeomFromText('POINT(200 100)', 4326)` fails with 3617.
  The constructors, `ST_AsText()`, `ST_AsWKT()`, `ST_AsBinary()` and `ST_AsWKB()` accept
  `axis-order=long-lat`, `axis-order=lat-long` and `axis-order=srid-defined` as in MySQL.
  An explicit order changes the coordinates only in 4326.
  Bytes with a coordinate that is not a finite number have no text, and what computes with them
  is error 3037, as in MySQL, which writes a 0 for one in the ring of a polygon.
- `ST_Collect()` groups geometries for the maps in Omeka Mapping as in MySQL. MariaDB 11.8
  lacks this function. `DISTINCT` compares the stored bytes. Window calls with `OVER` are unsupported.
- `ST_AsGeoJSON()` writes longitude first for SRID 4326. It accepts a decimal limit and the
  bounding box and CRS flags. Spacing and the decimal point in whole coordinates follow
  MySQL 8.4. MariaDB writes a more compact representation.
- `ST_Centroid()` uses the highest dimension in a collection. It averages points, weights line
  segments by length and subtracts holes from polygons. It supports SRIDs 0 and 3857.
  An empty collection gives `NULL` and SRID 4326 gives error 3618, as in MySQL 8.4.
- `ST_ConvexHull()` supports Cartesian SRIDs 0 and 3857. A single distinct point gives a point,
  collinear vertices give a line, and an empty collection gives `NULL`. Almost collinear points
  can give a different hull at the limits of floating-point precision. MariaDB can list the same
  vertices in reverse order.
- `ST_Distance()` takes points and multipoints in Cartesian reference systems 0 and 3857.
  `ST_Distance_Sphere()` takes points and multipoints in 0 (longitude and latitude in degrees) and
  4326 (latitude first in text by default). It gives the shortest great-circle distance in metres,
  using the MySQL radius for each system or the positive radius in the third argument.
  Ellipsoidal distances and the optional unit of `ST_Distance()` are unsupported.
- `ST_Length()`, `ST_Area()`, `ST_Envelope()`, `MBRIntersects()`, `MBRDisjoint()`, `MBRContains()` and `MBRWithin()`
  support Cartesian coordinates in reference systems 0 and 3857. The optional unit argument of a measurement
  is unsupported. In 4326 the four MBR predicates and `ST_Intersects()`, `ST_Disjoint()`,
  `ST_Contains()` and `ST_Within()` also compare two points. They give `NULL` for an empty
  collection. In 4326 the MBR predicates also accept a rectangle aligned with the axes,
  without holes, narrower than 180 degrees and clear of the poles and the date line.
  The bounds include the curvature of the edges between equal latitudes. Rounding can put
  a point on the eastern edge just inside or outside in MySQL. The bridge counts it as a
  boundary point. Other geographic bounding boxes give error 1235.
- In 4326, `ST_Contains()`, `ST_Within()`, `ST_Intersects()` and `ST_Disjoint()` also test a
  point against one polygon, including holes. The polygon must span less than 180 degrees
  of longitude without crossing the date line or reaching the poles. The edges follow
  geodesics. Close to a vertex, answers can differ. Tests against MySQL found this within
  about 11 cm of a concave corner on the same meridian.
- In 0 and 3857, `ST_Contains()` and `ST_Within()` test points and multipoints against a single
  point, line or polygon, including holes. A line or polygon can be tested for containment only
  in one convex polygon without holes or repeated adjacent vertices. Other combinations that
  would require a full test of the edges give error 1235.
- In 4326, `ST_Buffer()` takes a point and a radius in metres. The polygon starts at the
  southern vertex and has 32 sides. Its coordinates can differ slightly from MySQL, especially
  near the poles. The limits on point-in-polygon tests above still apply to this polygon.
- In 0 and 3857, `ST_Buffer()`, `ST_Intersects()` and `ST_Disjoint()` are available. `ST_Buffer()`
  takes a point, a two-point line or an axis-aligned rectangle without holes. The line has round ends.
  A positive radius rounds the corners of the rectangle. A negative one insets its sides and can leave
  an empty geometry collection. The coordinates of the arcs can differ from MySQL by rounding.
  A third argument is error 1582, as in MariaDB. MySQL accepts an `ST_Buffer_Strategy()`
  and says 1210 for anything else, as in `ST_Buffer(g, 1, 2)`. For a point the bridge gives the
  polygon of MySQL 8.4, with its 32 corners and
  the same bytes, and not the one of 126 corners of MariaDB: a feature next to the edge of a radius
  is found or not as in MySQL, which is not always as in MariaDB. As in MySQL, a radius of
  magnitude at most 0.00000000001 gives the input back. For a point or line a larger negative
  radius is error 1210. For a point, a positive radius under
  0.000000008435, or lost in the rounding of the coordinates, is error 3035, because the polygon
  has no area. So is one so large that a corner is beyond the numbers of a `DOUBLE`. A radius or a
  reference system written as `0x02` or `b'10'` is read as 0, as in any calculation here, so
  `ST_Buffer(g, 0x02)` gives the point back; MySQL reads 2. Through the Doctrine driver, a radius
  that is a float keeps its 17 digits, and `pdo_mysql` sends 14 of them: the last bits of the
  corners can differ from the ones of a site on MySQL.
  `ST_Intersects()` takes points, lines and polygons, with holes, and many of them in
  one geometry. Like MySQL, and unlike MariaDB, it takes two numbers that differ in their last bit
  for the same one, and it is error 3033 for two different reference systems. It may not answer as
  MySQL for shapes smaller than 0.00000001, or for a line with two consecutive points that differ
  in their last bit only: of random pairs of those, about one answer in 6,000 was another. It
  compares segments only in groups whose bounding boxes overlap. If every group overlaps every
  other group, doubling the number of corners in both polygons can still take four times as long.
  Collections one inside another some 20,000 times are error 1105, and bytes with many more can end
  PHP, as they can in `ST_AsText()`.
- `SHOW CREATE TABLE` leaves out the collation of a text column when it is the one of the table,
  as MariaDB does. MySQL may write it explicitly.
- There are no views, triggers, routines or events. `information_schema` has
  their tables, empty.
- What is about the server, and not about the data of the one database, is refused with error 1105: `EXPLAIN`
  of a query, `DO`, `PREPARE` and `EXECUTE`, `SET GLOBAL`, `LOAD DATA`, `HANDLER`, `FLUSH`, `KILL`,
  `CREATE DATABASE`, `GRANT`, `CREATE USER`, `XA`, and `SHOW PROCESSLIST`, `ENGINES`, `CHARACTER SET`,
  `PLUGINS`, `PRIVILEGES` or `OPEN TABLES`. `SELECT … INTO` a variable or a file, and `DROP DATABASE`, are
  syntax errors. `EXPLAIN` of a table is answered, like `DESCRIBE`.
- `MATCH … AGAINST` searches and ranks as InnoDB does with its default settings, in natural language and in
  boolean mode: words of 3 to 84 letters that are not in its list of stop words, `+`, `-`, `~`, `<`, `>`,
  parentheses, `word*` and quoted phrases. A search with a mistake is error 1064, one with more than 32 groups
  is error 209, a phrase with more than 128 words of the index is error 191, columns that no `FULLTEXT` index
  has exactly are error 1191, and words that depend on a column are error 1210. The rows that match are the ones
  that match in MySQL 8.4, and the relevance is the same `DOUBLE`, digit by digit, while every row of the table
  is as it was inserted. Where the number is not the same, or the rows are not, or their order:
  - After a `DELETE` or an `UPDATE`, InnoDB goes on counting the row as it was among the rows that have a
    word, until `OPTIMIZE TABLE`, in every search but that of a single word. The engine counts the rows that
    the table has. The same rows are found, a search of one word sorts them alike, and one of several words
    may sort them in another way, because the words do not weigh the same.
  - MySQL takes the number of rows of the table from the statistics of InnoDB, which are an estimate after
    an `INSERT` of several rows or an `ALTER TABLE`, until `ANALYZE TABLE`. The engine counts the rows, as
    MariaDB does.
  - For `word*`, in a row with several words that start like that, InnoDB counts how often the row has the
    one that its index gives first, which depends on what the index has in memory. The engine counts the
    first one in alphabetical order.
  - In MySQL, and not in MariaDB, `word*` in a search that also has a phrase does not find the rows that the
    index still has in memory. The engine finds them.
  - The rows that a transaction has written and not committed are searched, and InnoDB does not search them.
  - Without an `ORDER BY`, the servers give the rows best first whenever they read them from the index of the
    search. The engine does it for a `SELECT` of one table whose `WHERE` has the search as one of the conditions
    that `AND` joins, alone or as `MATCH … > number` (also `>=`, and the number first with `<` or `<=`); the
    first such search sorts. It does not where the servers also do: a join that they start at the searched
    table, a derived table, an `IN (SELECT …)`, a part of a `UNION` without parentheses, `DISTINCT`,
    `GROUP_CONCAT()`, a `HAVING` without groups, an index hint that leaves them that index, and in MySQL a
    window function and the groups of a `GROUP BY`. There the rows come as SQLite reads the table, and a
    `LIMIT` may keep others. Rows with the same relevance come as SQLite reads them, which is the order of the
    table or of another index, and on the servers in the order in which they were indexed.
  - With a `LIMIT`, those are the best rows here and in MariaDB. MySQL 8.4 does not give them for a search in
    boolean mode without `+`, `-` or a phrase that is the whole `WHERE` and whose relevance the statement does
    not use anywhere else: it takes the first rows that it indexed, as many as the `LIMIT` needs, and sorts only
    those.
  - The table of a `MATCH` is one that the `FROM` of its own query reads, also through a derived table or a
    `WITH` name that gives its columns, by any name. A subquery with `UNION`, `EXCEPT`, `INTERSECT`, `DISTINCT`,
    `GROUP BY`, `HAVING`, `LIMIT`, a total or a window function is error 1214, as in MySQL; MariaDB gives 1191 or
    1214. A `MATCH` on the columns of a table of an enclosing query is error 1210 as in MySQL; MariaDB answers it.
  - In `INSERT … VALUES … ON DUPLICATE KEY UPDATE` the relevance is the one of the row that is there; the servers
    give -1 whatever it has. A `MATCH` in the `VALUES` themselves is error 1054, and -1 on the servers.
  - The relevance that a scalar subquery gives, `SELECT (SELECT MATCH … FROM …)`, is written with 15 digits, and
    with all of them on the servers.
  - A table of another engine is searched with the rules of InnoDB. MyISAM, which a temporary table needs for
    a `FULLTEXT` index in MySQL, has its own relevance, takes words from 4 letters, and in natural language
    leaves out a word that half of the rows have.
  - The same column twice in a `MATCH` is error 1191; the servers take it. A `MATCH` in `HAVING` on columns
    that the query does not select is answered; the servers give error 1054.
  - A positive distance after a boolean phrase such as `"apple banana" @4` looks for the indexed words
    in any order within four words. Short words and stop words occupy positions. The distance may span
    columns. A distance of zero searches for the phrase itself.
  - `WITH QUERY EXPANSION` adds the indexed words of matching documents to a second natural-language
    search. It reads the table twice and uses the words that are in it now, including uncommitted changes
    on this connection. The number of words in the matching documents affects memory use.
  - A phrase with thousands of words that the index does not have between two that it has gives error
    1235 (the servers find nothing).
  - `ß` is not `ss`, nor `œ` the same as `oe`.
