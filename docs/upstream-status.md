# What is waiting upstream

Upstream is [WordPress/sqlite-database-integration](https://github.com/WordPress/sqlite-database-integration).
This library installs its release 3.2.1. A patch leaves `bin/patch-translator.php`
when a release has the fix and the library moves to it.

Checked on 2026-12-27 against trunk `13cf432`: every patch still applies there, and none is unnecessary yet.

**Before moving to the release after 3.2.1**, take the rewriting of `GROUP_CONCAT(x SEPARATOR s)` out of `Rewriter` in the
same commit. That release translates it ([#637](https://github.com/WordPress/sqlite-database-integration/pull/637)), and reads
the `GROUP_CONCAT(x, s)` that `Rewriter` writes as two values: `1/2` becomes `1/,2/`, without an error. The rewriting of
`GROUP_CONCAT(DISTINCT x SEPARATOR s)` has to stay, because upstream refuses it.

| Patch | Effect without it | Upstream |
|---|---|---|
| `update-with-outer-join`, `update-list-source`, `update-list-value` | `UPDATE … JOIN … USING` writes every row; outer joins skip rows | [#681](https://github.com/WordPress/sqlite-database-integration/pull/681), open, by us |
| `month-arithmetic` | January 31 plus a month is March 2 | [#683](https://github.com/WordPress/sqlite-database-integration/pull/683), open, by us |
| `auto-increment-name` | `SELECT AUTO_INCREMENT FROM information_schema.TABLES` fails | [#684](https://github.com/WordPress/sqlite-database-integration/pull/684), open, by us |
| `having-without-group-by` | Rows are lost, or an error | [#682](https://github.com/WordPress/sqlite-database-integration/issues/682), reported by us |
| `drop-table-constraints` | A dropped table cannot be created again | [#645](https://github.com/WordPress/sqlite-database-integration/pull/645), open |
| `trim-function` | `TRIM(LEADING 'x' FROM y)` fails | [#588](https://github.com/WordPress/sqlite-database-integration/pull/588), open |
| `update-join-condition`, `show-index-condition`, `show-condition` | `UPDATE … JOIN … WHERE a OR b` changes rows that do not match the join; `SHOW COLUMNS … WHERE a OR b` lists other tables | [#675](https://github.com/WordPress/sqlite-database-integration/pull/675), open; taken from commit `d93b8de` |
| `delete-with-alias`, `delete-tables`, `delete-with-one-alias` | `DELETE a FROM t AS a` fails; with the same alias in a subquery, rows of the wrong table are deleted; `DELETE FROM t x` fails | [#665](https://github.com/WordPress/sqlite-database-integration/pull/665), open; the last two taken from commit `a2e4edb` |
| `binary-column-collation`, `table-collation`, `column-default-collation` | `_bin` columns ignore case | [#456](https://github.com/WordPress/sqlite-database-integration/issues/456), no PR |
| `substring-function` | Position 0 and some negative positions give other text | Not reported yet |
| `insert-value-count`, `insert-query-value-count` | `INSERT INTO t (a) VALUES (1, 2)` stores the row and drops the 2 | [#688](https://github.com/WordPress/sqlite-database-integration/pull/688), open, by us; taken from commit `5f0792e` |
| `add-date-function` | `ADDDATE()` and `SUBDATE()` with an `INTERVAL` are syntax errors | Not reported yet |
| `add-column-implicit-default` | `ALTER TABLE t ADD x INT NOT NULL` fails when the table has rows. The servers give them 0 | Not reported yet |
| `show-create-collation` | `SHOW CREATE TABLE` leaves out `COLLATE utf8mb4_bin`, and a renamed table loses it | Not reported yet |
| `function-calls`, `keyword-function-calls` | Hooks for `Calls`, the functions that upstream lacks | Partly in open PRs, such as [#583](https://github.com/WordPress/sqlite-database-integration/pull/583) |
| `empty-information-schema-tables` | Tables such as `VIEWS` do not exist | Not reported yet |
| `translator-speed.diff` | The same answers, more slowly: parsing takes most of the time of a simple statement | [#667](https://github.com/WordPress/sqlite-database-integration/pull/667), merged after 3.2.1, and three drafts in our fork: [4](https://github.com/erseco/sqlite-database-integration/pull/4), [5](https://github.com/erseco/sqlite-database-integration/pull/5) and [6](https://github.com/erseco/sqlite-database-integration/pull/6) |

Outside the patches:

| Code here | Upstream |
|---|---|
| `SchemaChanges`: `ALTER TABLE` keeps the rows that reference the table | [#615](https://github.com/WordPress/sqlite-database-integration/pull/615), open. It turns the foreign keys on after every `ALTER`, also after `SET foreign_key_checks = 0`: with a release that has it, look at `SchemaChanges` and `Engine` first |
| `InsertIds` | [#674](https://github.com/WordPress/sqlite-database-integration/pull/674), open; it leaves out upserts that update a row |
| `GROUP_CONCAT … SEPARATOR` in `Rewriter` | [#637](https://github.com/WordPress/sqlite-database-integration/pull/637), merged after 3.2.1 |
| `CONCAT()` in `Calls`: `CONCAT('ab', 1 + 1)` gave 1 | [#686](https://github.com/WordPress/sqlite-database-integration/pull/686), open |
| `SchemaChanges`: `ALTER TABLE … RENAME COLUMN` fails | Not reported yet |
| `<=>` and `!` | [#673](https://github.com/WordPress/sqlite-database-integration/pull/673), open |
| `Expressions`: a date column compared with a number, as in `day = 20240105` | [#687](https://github.com/WordPress/sqlite-database-integration/issues/687), reported by us |
| `PassthroughPolicy`: speed | [#652](https://github.com/WordPress/sqlite-database-integration/issues/652), open |

[This chart](ast-cache.svg) compares the direct path with a cache of syntax trees
in the translator, a prototype that could make most of the direct path unnecessary.
