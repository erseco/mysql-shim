# Connection options and query handling

`MysqlSqliteBridge\Engine::open($path, $options)` opens a PDO SQLite connection. Use a
writable database file or `:memory:`. The engine returns a `Result` from `query()`
and reports SQL errors through `QueryException` with `errno` and `sqlState`.
The mysqli adapter records errors on the connection and returns `false`.

| Option | Meaning |
|---|---|
| `database` | Database name visible to MySQL statements |
| `mysql_version` | Emulated integer version, for example `80400` for 8.4.0 |
| `sql_mode` | Requested SQL modes within the range the library emulates |
| `variables` | Values for `SHOW VARIABLES` and `@@name` |
| `pragmas` | SQLite PRAGMAs to apply at connection setup |
| `passthrough` | Set to `false` to disable direct execution when checking translation |
| `translator` | Loader path, normally the bundled `translator/load.php` |

## Execution

1. `SqlScanner` distinguishes literals, comments and quoted identifiers. The engine
   rejects unbound parameter markers in text queries. `CannedAnswers` handles
   selected variables, named locks and empty metadata lists.
2. `Rewriter` adapts syntax including `GROUP_CONCAT`, binary `LIKE`, `REGEXP`,
   `MATCH … AGAINST` and MySQL limits. `Expressions` uses column types to handle
   numeric coercion, dates, bitwise precedence, ENUM and SET positions, rounding
   and assignment order. A complete literal before a comma or closing parenthesis
   can skip operator parsing while retaining the same value conversion.
3. `PassthroughPolicy` recognizes a conservative subset of direct statements.
   The engine can reuse eligibility decisions for matching shapes until a schema
   change. Other statements use the patched WordPress translator. Both paths operate
   on the same connection. `Functions` and `Collations` register the required SQLite
   callbacks. `Calls` handles selected functions during translation.
4. `SchemaChanges` handles table changes, including implicit commits, foreign key
   handling during table rebuilds, `RENAME TABLE`, `CREATE TABLE … LIKE` and
   `CREATE TABLE … SELECT`. `ColumnLimits` writes the `CHECK` constraints with
   which SQLite refuses a text that is longer than its column, refuses a `DEFAULT`
   that is, and looks at the rows when an `ALTER TABLE` makes a column smaller. `InsertIds` tracks the session's
   `LAST_INSERT_ID()` separately from the adapter's statement insert ID.
5. The ordinary result holds column metadata and buffered rows. For an eligible
   read, `cursor()` keeps the original statement open and fetches one row at a time.
   An error after execution starts must propagate without replaying the cursor.
   See [cursor ownership and adapter behavior](experiments/portable-cursors.md).

For file databases the library collects SQLite statistics when a connection
closes after the file reaches 1 MB and again when it doubles. It avoids waiting
for another writer. See [known differences](known-differences.md) before relying
on server-specific behavior.
