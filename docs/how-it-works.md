# Connection options and query handling

`MysqlSqliteBridge\Engine::open($path, $options)` opens a PDO SQLite connection. Use a
writable database file or `:memory:`. The engine returns a `Result` from `query()`
and reports SQL errors through `QueryException` with `errno` and `sqlState`.
The mysqli adapter records errors on the connection and returns `false`.
The global `mysqli` class of `mysqli.php` takes the path of the file as the host. It
opens the engine with the database name of the application, or `app` without one, and
with version 8.4.0. Its `multi_query()` runs an `INSERT … VALUES` of more than 32 KB in several
batches, inside a transaction or a savepoint: for the caller it is one statement, and all of its rows
go in or none.

| Option | Meaning |
|---|---|
| `database` | Database name visible to MySQL statements. The default is `moodle` |
| `mysql_version` | Emulated integer version, for example `80400` for 8.4.0. The default is the translator's, 8.0.38 |
| `sql_mode` | Requested SQL modes within the range the library emulates. The default is the one of MySQL 8.0 |
| `variables` | Values for `SHOW VARIABLES LIKE 'name'`, with the whole name, and for a `SELECT` of one `@@name` and nothing else |
| `pragmas` | SQLite PRAGMAs to apply at connection setup. `foreign_keys` is set to `ON` after them |
| `mysql_collations` | Set to `true` to give the text columns of new tables [the collation they have in MySQL](#the-collations-of-mysql). A text is read as an INI file writes it: `"1"`, `"on"`, `"yes"` and `"true"` set it, and `"0"`, `"off"`, `"no"`, `"false"` and `""` do not |
| `passthrough` | Set to `false` to disable direct execution when checking translation |
| `found_rows` | Set to `true` to count the rows that a write matches, as `CLIENT_FOUND_ROWS` and `PDO::MYSQL_ATTR_FOUND_ROWS` do. By default it counts the rows that change, like MySQL. A text is read as an INI file writes it: `"1"`, `"on"`, `"yes"` and `"true"` set it, and `"0"`, `"off"`, `"no"`, `"false"` and `""` do not |
| `translator` | Loader path, normally the bundled `translator/load.php` |

## Execution

1. `SqlScanner` distinguishes literals, comments and quoted identifiers. The engine
   rejects unbound parameter markers in text queries. `CannedAnswers` handles
   selected variables and empty metadata lists. Named locks are functions of the connection.
2. `Rewriter` adapts syntax including `GROUP_CONCAT`, binary `LIKE`, `REGEXP` and
   MySQL limits. A statement with `MATCH … AGAINST` also loads `Searches`, which
   finds the table of each search in the tree that the translator's parser makes,
   and `FullText`, which ranks its rows. `Accents` makes `LIKE` and `ORDER BY` ignore
   accents by default. An explicit `COLLATE` on either side of `LIKE` can preserve
   accents (`utf8mb4_0900_as_ci`) or also case (`utf8mb4_0900_as_cs` or `_bin`).
   `Expressions` uses column types to handle
   numeric coercion, dates, bitwise precedence, ENUM and SET positions, rounding
   and assignment order. A complete literal before a comma or closing parenthesis
   can skip operator parsing while retaining the same value conversion.
3. `PassthroughPolicy` recognizes a conservative subset of direct statements.
   The engine reuses decisions for matching shapes until the schema or SQL mode
   changes. For a simple full-table sort on a text column with `LIMIT`, SQLite orders ordinary
   ASCII with `NOCASE`. Only the other values need a PHP sort key.
   The engine can also reuse decisions for a row of string literals containing valid
   `YYYY-MM-DD HH:MM:SS` values. Each write still checks the values of columns
   such as `TIMESTAMP` and `AUTO_INCREMENT` against their storage rules.
   Other statements use the patched WordPress translator. Both paths operate
   on the same connection. `Functions` and `Collations` register the required SQLite
   callbacks, and `Geometry` those of the `ST_` functions, at the first statement
   that names one. `Calls` handles selected functions during translation.
4. `SchemaChanges` handles table changes, including implicit commits, foreign key
   handling during table rebuilds, `RENAME TABLE`, `CREATE TABLE … LIKE` and
   `CREATE TABLE … SELECT`. `ColumnLimits` writes the `CHECK` constraints with
   which SQLite refuses a text that is longer than its column, refuses a `DEFAULT`
   that is, and looks at the rows when an `ALTER TABLE` makes a column smaller.
   `InsertIds` tracks the session's `LAST_INSERT_ID()` separately from the
   adapter's statement insert ID. `ChangedRows` gives an `UPDATE` a condition that
   skips the rows that already hold its values, so that the affected rows are the
   rows that changed, in the same single statement. When the
   translator writes the statement, it asks for that condition with the values that
   it has already translated, and an upsert reports its rows in the same way.
   A session store can send a single row of literals with `ON DUPLICATE KEY UPDATE`
   on a fresh connection. When the bridge can write it directly and the table uses
   MySQL text comparisons, a savepoint protects the write if a comparison fails.
5. The ordinary result holds column metadata and buffered rows. For an eligible
   read, `cursor()` keeps the original statement open and fetches one row at a time.
   An error after execution starts must propagate without replaying the cursor.
   See [cursor ownership and adapter behavior](experiments/portable-cursors.md).

With `ANSI_QUOTES` or `PIPES_AS_CONCAT` in the SQL mode, including `ANSI`, step 3 always
uses the translator. Step 2 still rewrites a `SELECT` unless it contains a double quote
under `ANSI_QUOTES` or the `||` operator under `PIPES_AS_CONCAT`. This lets plain reads
keep decimal scales and use `DIV` without mistaking a column name for a string or
concatenation for a logical OR. Writes go to the translator as written.

The library collects SQLite statistics when PHP destroys the engine, after the
file reaches 1 MB and again when it doubles. That is at the end of the request,
or when PHP collects cycles: the engine refers to itself, so setting its variable
to `null` does not release the file, and neither does `close()` of the mysqli
adapter. It avoids waiting for another writer. See [known differences](known-differences.md) before relying
on server-specific behavior.

## The collations of MySQL

A text column is `TEXT COLLATE NOCASE` in the SQLite file, and `NOCASE` only takes `a` and `A` for the same
letter: `name = 'jose'` does not find `José`, and a unique key takes both. With `'mysql_collations' => true`, a
table that the connection creates gets, for each text column, a collation that compares as the one the column
has in MySQL:

| Collation of the column in MySQL | In the SQLite file |
|---|---|
| `utf8mb4_unicode_ci`, `utf8mb4_unicode_520_ci`, `utf8mb4_general_ci`, `utf8mb4_spanish_ci`, `utf8mb4_0900_ai_ci` | `COLLATE mysql_unicode_ci` and so on: a comparator in PHP, with the keys that `WEIGHT_STRING()` of MySQL 8.4 gives to every character |
| One that ends in `_bin` and ignores the spaces at the end, such as `utf8mb4_bin` | `COLLATE RTRIM`, which is SQLite's own |
| Any other one, such as `utf8mb4_0900_bin`, `utf8mb3_unicode_ci` or `latin1_swedish_ci` | What it is without the option: `BINARY` when it ends in `_bin`, `NOCASE` when it does not |

`=`, `<>`, `IN`, joins, `GROUP BY`, `DISTINCT` and the unique and primary keys of such a column follow
that collation, with no change in the statement: `name = 'jose'` finds `José` and `jose `, and the unique key
refuses them with error 1062. A `SELECT` can also request one of these comparisons explicitly, as in
`name COLLATE utf8mb4_bin = 'x'`, even without the option. `SHOW CREATE TABLE` and `information_schema` give the
names of MySQL, with and without it. [Known differences](known-differences.md) lists what the option does not
change, and [decision record 6](adr/0006-give-text-columns-their-collation-on-request.md) says why it is not the
default: every comparison of two texts of such a column is a call of PHP.

When reading a supported text column, `GROUP BY`, `SELECT DISTINCT`, `COUNT(DISTINCT name)` and
`UNION` can use its MySQL comparison even on a table written without the option. For a plain column
stored with `NOCASE`, grouping and counting distinct values can compute one key per row. When the
index itself has the MySQL collation, SQLite can group by the indexed column directly. None of these
reads changes the table or which rows a unique key accepts.

Give the option to `Engine::open()`, in `driverOptions` with Doctrine, or in `mysqli::$options` with the
[global `mysqli` class](../README.md#like-mysqli). It counts for the tables that are created with it, so it has to be
there before the application creates its own.

The option only decides how a table is created:

- A table keeps the collations that it was created with. Opening a database changes nothing in it, and
  `ALTER TABLE`, `OPTIMIZE TABLE` and `RENAME TABLE` write a table again with the kind of collations that it had,
  whatever the option of the connection. `CREATE TABLE … LIKE` and `CREATE TABLE … SELECT` create a table, so
  they follow the option. A database can have tables of both kinds.
- Which kind a table is, is read from its columns, and only from the ones of the table above that the option
  writes in another way: a text of one of the five collations, or of a `_bin` one that ignores the spaces. A
  number, a date, `JSON` and a text of any other collation are written the same with and without the option, so
  a table that has nothing else is of neither kind: a column that `ALTER TABLE` adds to it gets what the
  connection that adds it asks for, as in a new table.
- Any connection of this library reads and writes a table of either kind, with or without the option. One without it
  gets the comparators when SQLite asks for one, which is before it runs the statement, or when the application
  takes the PDO with `$engine->pdo()`. For a file that has no such table they are never there, and cost nothing.
- Another program does not have them, and neither has an older release of this library:
  see [below](#going-back-to-an-older-release) before one of them opens the file.

`$engine->migrateCollations()` gives these collations to the tables that do not have them, and returns their
names. `$engine->migrateCollations(false)` gives every table the collations of release 0.3.0 again, which is the
way back for a file that such a program has to open.

- It first looks, without using an index, for two rows that a unique or primary key would now take for the same
  one. If there are any, it changes nothing and throws a `QueryException` with number 1062 and the table, the key
  and the two texts: `Duplicate entry 'José' for key 'people.name_ux': with the collations of MySQL it is the same
  text as 'jose'. Change one of the two rows and migrate again. No table has changed.` Which row stays is for the
  application to decide. Going back does not look for them first: the collations of the release only take for one
  text what the ones of MySQL take for two after a NUL. Two rows such as `"a\0b"` and `"a\0c"` in a unique key make
  it fail with number 1105 when it reaches their table.
- By default each table is written again in a transaction of its own, with its rows, its next `AUTO_INCREMENT` id, and
  the keys, checks and foreign keys that statements of MySQL gave it. A table that cannot be written again stays
  as it was and the call throws; the tables before it stay migrated, and calling again goes on with the rest.
- Use `$engine->migrateCollations(atomic: true)` to rebuild all tables in one transaction. If a later table
  fails, earlier changes roll back too. This holds the write lock for longer and may need more disk space for
  the journal. Use `$engine->migrateCollations(false, true)` for the same guarantee on the way back.
- A foreign key compares with the collation of the table that it points at. A row that references `José` as `jose`
  would reference nothing after going back, and an `ON DELETE CASCADE` would no longer reach it. So the call stops
  at the table that is referenced, which stays as it was, with number 1452, the two tables, the columns and the
  `rowid` of the row. A row that referenced nothing before the call does not stop it, nor does a foreign key to
  columns that are not a unique key, which SQLite cannot check.
- A table that would lose something stays as it was too, and the error names what it is: a trigger or an index
  that was made through `$engine->pdo()`, or the `CHECK` or the foreign key of a table that another program made.
  So does a table that a view reads. Drop it, migrate, and make it again. The rest of a definition that another
  program wrote is not looked at: a `DEFAULT` that is an expression becomes a text, and an `"id" INTEGER PRIMARY KEY`
  no longer gives an id to a row without one, which is then error 1048.
- It looks at the tables that the engine created. It may not know one that was made in another way: that table
  stays as it is, and is not in the list that the call returns. Temporary tables are not migrated. While one has
  the name of a table that the call would migrate, the call throws and changes nothing.
- It does not run inside a transaction, whoever opened it: the engine, with `START TRANSACTION` or with
  `autocommit` off, or the application through `$engine->pdo()`. It then throws a `QueryException` with number
  1192, no table has changed, and the transaction is still open.
- The file keeps the pages of the old tables until a `VACUUM`.

The keys are in `src/collations`, 75 KB for the five collations. They are the same in every PHP: which texts are
one does not depend on what its mbstring knows of the letters. The comparators do call three functions of mbstring:
`mb_str_split()` to read the files, and `mb_ord()` and `mb_chr()` for the key of a syllable of Hangul.

PHP may not come back from a comparator: a file cannot be read, the handler of a signal calls `exit()`, or the time or
the memory limit is reached. SQLite cannot be told. It takes every two texts that are left for the same one and ends
the statement, so a `DELETE` with a `WHERE` would delete every row.

- So a write that may compare two texts in PHP runs in a transaction of its own, or in a savepoint of the one that is
  open, and only stays when it comes back. That is every write of a connection that has the comparators, and in any
  other one only an `UPDATE` or a `DELETE` that names a collation. When the comparator fails with an exception, the
  statement is an error and changes nothing, and what the transaction did before it is there, as in MySQL.
- After `exit()` or a limit, the connection undoes the write when it closes. What runs at shutdown may send another
  statement before that, as Moodle does to write its session. The engine then undoes the whole transaction first, as
  the server does when it loses a connection. After the time limit SQLite takes the write for one that is still
  running, and what runs at shutdown cannot write: the error is `SQL statements in progress`.
- A connection with the option reads the five files when it opens, and `Engine::open()` throws a `QueryException`
  with number 2019 when one is not there or a function is missing. After that it asks nothing of the disk: the
  files may change or go away under a process that is running.
- A connection without the option reads nothing when it opens, and a file when it first compares two different
  texts of a column that needs it. While that file cannot be read, a statement that needs it is a `QueryException`
  with number 2019, and the other ones work. PHP 8.1 also writes a warning for each comparison that was left.
- What the application runs itself through `$engine->pdo()` is not looked after. The exception comes out of `exec()` or
  `query()`, and SQLite has already committed the statement when there was no transaction. In one that the application
  began, with `beginTransaction()` or `BEGIN`, the wrong rows are there until it rolls them back, and a `COMMIT` keeps
  them.
- A PHP without one of the three functions has no comparators, and SQLite answers
  `no such collation sequence: mysql_unicode_ci` to whatever would need one.

### Going back to an older release

Call `$engine->migrateCollations(false)` with this release first. It gives every table the collations of release
0.3.0 again, which that release, `sqlite3` and PDO alone understand. They do not have the comparators, and this is
what happens when one of them opens a file that still has a table with the collations of MySQL:

- What compares a text of such a table fails with `no such collation sequence: mysql_unicode_ci`: `=`, `IN`,
  `GROUP BY`, `DISTINCT`, a foreign key, and `PRAGMA integrity_check` of the whole file. So does `ORDER BY` of the text
  in `sqlite3` and in PDO alone, a write of a text that has an index, or the removal of its row, and
  `SELECT COUNT(*)` from a table that has such an index, because SQLite counts there.
- Reading by a number works, and so does a write of a text in a column without an index. The text is written right.
- **Release 0.3.0 changes such a table without an error.** Its `ALTER TABLE`, `OPTIMIZE TABLE` and `RENAME TABLE`
  write the table again with `NOCASE` and `BINARY`, and answer that all went well. That undoes the migration for that
  table, and does not look for the rows that then reference nothing. `migrateCollations()` of this release migrates
  it again.
