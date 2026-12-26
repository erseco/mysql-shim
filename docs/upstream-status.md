# What is waiting upstream

Upstream is [WordPress/sqlite-database-integration](https://github.com/WordPress/sqlite-database-integration).
This library installs its release 3.2.1. A patch leaves `bin/patch-translator.php`
when a release has the fix and the library moves to it.

Checked on 2026-12-26 against trunk `13cf432`.

| Patch | Effect without it | Upstream |
|---|---|---|
| `update-with-outer-join`, `update-list-source`, `update-list-value` | `UPDATE … JOIN … USING` writes every row; outer joins skip rows | [#681](https://github.com/WordPress/sqlite-database-integration/pull/681), open, by us |
| `month-arithmetic` | January 31 plus a month is March 2 | [#683](https://github.com/WordPress/sqlite-database-integration/pull/683), open, by us |
| `auto-increment-name` | `SELECT AUTO_INCREMENT FROM information_schema.TABLES` fails | [#684](https://github.com/WordPress/sqlite-database-integration/pull/684), open, by us |
| `having-without-group-by` | Rows are lost, or an error | [#682](https://github.com/WordPress/sqlite-database-integration/issues/682), reported by us |
| `drop-table-constraints` | A dropped table cannot be created again | [#645](https://github.com/WordPress/sqlite-database-integration/pull/645), open |
| `trim-function` | `TRIM(LEADING 'x' FROM y)` fails | [#588](https://github.com/WordPress/sqlite-database-integration/pull/588), open |
| `delete-with-alias` | `DELETE a FROM t AS a` fails | [#665](https://github.com/WordPress/sqlite-database-integration/pull/665), open |
| `binary-column-collation`, `table-collation`, `column-default-collation` | `_bin` columns ignore case | [#456](https://github.com/WordPress/sqlite-database-integration/issues/456), no PR |
| `substring-function` | Position 0 and some negative positions give other text | Not reported yet |
| `function-calls`, `keyword-function-calls` | Hooks for `Calls`, the functions that upstream lacks | Partly in open PRs, such as [#583](https://github.com/WordPress/sqlite-database-integration/pull/583) |
| `empty-information-schema-tables` | Tables such as `VIEWS` do not exist | Not reported yet |

Outside the patches:

| Code here | Upstream |
|---|---|
| `SchemaChanges`: `ALTER TABLE` keeps the rows that reference the table | [#615](https://github.com/WordPress/sqlite-database-integration/pull/615), open |
| `InsertIds` | [#674](https://github.com/WordPress/sqlite-database-integration/pull/674), open; it leaves out upserts that update a row |
| `GROUP_CONCAT … SEPARATOR` in `Rewriter` | [#637](https://github.com/WordPress/sqlite-database-integration/pull/637), merged after 3.2.1 |
| `CONCAT()` in `Calls`: `CONCAT('ab', 1 + 1)` gave 1 | [#686](https://github.com/WordPress/sqlite-database-integration/pull/686), open |
| `SchemaChanges`: `ALTER TABLE … RENAME COLUMN` fails | Not reported yet |
| `<=>` and `!` | [#673](https://github.com/WordPress/sqlite-database-integration/pull/673), open |
| `Expressions`: a date column compared with a number, as in `day = 20240105` | [#687](https://github.com/WordPress/sqlite-database-integration/issues/687), reported by us |
| `PassthroughPolicy`: speed | [#652](https://github.com/WordPress/sqlite-database-integration/issues/652), open |

[This chart](ast-cache.svg) compares the direct path with a cache of syntax trees
in the translator, a prototype that could make most of the direct path unnecessary.
