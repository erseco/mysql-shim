# How a statement is handled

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

When a connection to a file of 1 MB or more ends, and again each time that the file is twice as
large, SQLite makes statistics, so that it chooses the right index. It does not wait for another
connection that is writing.
