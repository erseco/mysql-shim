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
| `passthrough` | Set to `false` to disable direct execution when checking translation |
| `translator` | Loader path, normally the bundled `translator/load.php` |

## Execution

1. `SqlScanner` distinguishes literals, comments and quoted identifiers. The engine
   rejects unbound parameter markers in text queries. `CannedAnswers` handles
   selected variables, named locks and empty metadata lists.
2. `Rewriter` adapts syntax including `GROUP_CONCAT`, binary `LIKE`, `REGEXP`,
   `MATCH … AGAINST` and MySQL limits. `Accents` makes `LIKE` and `ORDER BY` ignore
   accents, except in a column with a `_bin` collation. `Expressions` uses column types to handle
   numeric coercion, dates, bitwise precedence, ENUM and SET positions, rounding
   and assignment order. A complete literal before a comma or closing parenthesis
   can skip operator parsing while retaining the same value conversion.
3. `PassthroughPolicy` recognizes a conservative subset of direct statements.
   The engine can reuse eligibility decisions for matching shapes until a schema
   change. Other statements use the patched WordPress translator. Both paths operate
   on the same connection. `Functions` and `Collations` register the required SQLite
   callbacks, and `Geometry` those of the `ST_` functions, at the first statement
   that names one. `Calls` handles selected functions during translation.
4. `SchemaChanges` handles table changes, including implicit commits, foreign key
   handling during table rebuilds, `RENAME TABLE`, `CREATE TABLE … LIKE` and
   `CREATE TABLE … SELECT`. `InsertIds` tracks the session's `LAST_INSERT_ID()`
   separately from the adapter's statement insert ID.
5. The ordinary result holds column metadata and buffered rows. For an eligible
   read, `cursor()` keeps the original statement open and fetches one row at a time.
   An error after execution starts must propagate without replaying the cursor.
   See [cursor ownership and adapter behavior](experiments/portable-cursors.md).

With `ANSI_QUOTES` or `PIPES_AS_CONCAT` in the SQL mode, and so with `ANSI`, a double
quote and `||` do not mean what steps 2 and 3 read. The engine skips the rewriting of
step 2 and the direct execution of step 3 then, and the translator gets each statement
as the application wrote it. The answers that
step 2 corrects are those of the translator alone: `LIKE` tells accents apart, a
division of two integer columns has no decimals, and `DIV` is a syntax error.

The library collects SQLite statistics when PHP destroys the engine, after the
file reaches 1 MB and again when it doubles. That is at the end of the request,
or when PHP collects cycles: the engine refers to itself, so setting its variable
to `null` does not release the file, and neither does `close()` of the mysqli
adapter. It avoids waiting for another writer. See [known differences](known-differences.md) before relying
on server-specific behavior.
