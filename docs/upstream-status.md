# What is waiting upstream

Upstream is [WordPress/sqlite-database-integration](https://github.com/WordPress/sqlite-database-integration).
This library installs its release 3.2.1, and [stays on it for now](adr/0002-stay-on-the-pinned-translator.md). A patch leaves
`bin/patch-translator.php` when a release has the fix and the library moves to it.

Checked on 2026-12-27 against trunk `13cf432`: none of the 28 patches that there were is unnecessary there. Each one makes tests
fail when it is left out, and so do the thirteen that came later: the six of the column lengths, the five of the rows that change, `current-date-keyword` and `update-list-default`. That trunk has the two lines that
`current-date-keyword` removes and the one that `update-list-default` comes after, and they were not tried there.

## Before moving to the release after 3.2.1

In the same commit, because an old rewriting gives wrong answers there without an error:

1. In `Rewriter`, stop rewriting `GROUP_CONCAT()` without `DISTINCT`. That release translates `SEPARATOR` and several values
   ([#637](https://github.com/WordPress/sqlite-database-integration/pull/637)), and reads the `GROUP_CONCAT(x, s)` that `Rewriter` writes as two values: `1/2` becomes `1/,2/`. The rewriting of
   `GROUP_CONCAT(DISTINCT x SEPARATOR s)` has to stay, because upstream refuses it.
2. In `Accents::order()`, add `SEPARATOR` to the words that end an `ORDER BY`: `LIMIT|FOR|LOCK`, and an `S` next to `FL`. Without
   it, `GROUP_CONCAT(name ORDER BY name SEPARATOR ';')` gives `beto;zoe;álvaro`, and MySQL `álvaro;beto;zoe`.
3. Change the texts that `RewriterTest` expects of `GROUP_CONCAT()`.
4. Make `translator-speed.diff` again. Its pieces 4, 6, 7, 9 and 10 do not find their text on trunk, because [#667](https://github.com/WordPress/sqlite-database-integration/pull/667) changed it.
5. Pin by checksum: trunk still says that it is version 3.2.1.

With these changes the suite passes on trunk, and the recorded sessions of the three applications (245,380 statements) get the
same answers as on 3.2.1. On 3.2.1 itself, steps 1 and 2 are wrong.

## The patches

- **Upstream**: an open pull request has the fix. The patch goes with the release that has it.
- **Keep**: a fix for everybody that nobody has proposed yet.
- **Adapter**: it is about what only this library has. It stays.

A patch of the first two classes may call `Calls` too: `update-with-outer-join`, `delete-tables`,
`having-without-group-by` and the two of the value counts do. Upstream, the fix carries that code.

| Patch | Effect without it | Class | Upstream |
|---|---|---|---|
| `update-with-outer-join`, `update-list-source`, `update-list-value` | `UPDATE … JOIN … USING` writes every row; outer joins skip rows | Upstream | [#681](https://github.com/WordPress/sqlite-database-integration/pull/681), by us. When several rows match, it stores the last one, and the servers the first: change that before, or one test fails |
| `month-arithmetic` | January 31 plus a month is March 2 | Upstream | [#683](https://github.com/WordPress/sqlite-database-integration/pull/683), by us |
| `auto-increment-name` | `SELECT AUTO_INCREMENT FROM information_schema.TABLES` fails | Upstream | [#684](https://github.com/WordPress/sqlite-database-integration/pull/684), by us |
| `insert-query-source` and the metadata read in `insert-query-value-count` | `INSERT … SELECT` and `REPLACE … SELECT` can evaluate the source twice before writing the first row | Keep | Not reported yet |
| `insert-query-columns` | SQLite can assign a different name to the sixth repeated field each time it prepares an `INSERT … SELECT` | Keep | Not reported yet |
| `insert-value-count`, `insert-query-value-count` | `INSERT INTO t (a) VALUES (1, 2)` stores the row and drops the 2 | Upstream | [#688](https://github.com/WordPress/sqlite-database-integration/pull/688), by us; taken from commit `5f0792e` |
| `table-collation`, `column-default-collation`, `show-create-collation` | A table takes the collation of its first column, and its columns do not take the one of the table; `SHOW CREATE TABLE` leaves out `COLLATE utf8mb4_bin`, and a renamed table loses it | Upstream | [#689](https://github.com/WordPress/sqlite-database-integration/pull/689), by us |
| `drop-table-constraints` | A dropped table cannot be created again | Upstream | [#645](https://github.com/WordPress/sqlite-database-integration/pull/645) |
| `alter-drop-missing` | `ALTER TABLE` silently accepts a missing column, key or check and applies the remaining changes | Keep | |
| `alter-column-position`, `alter-change-missing` | `ALTER TABLE` ignores `FIRST` and `AFTER`, misses unknown columns and leaves gaps in ordinal positions after a drop | Keep | |
| `alter-original-types`, `alter-copy-types`, `alter-copy-arguments`, `alter-copy-columns` | Reuse the column metadata to convert temporal values during an `ALTER TABLE` copy, without reinterpreting unchanged columns | Adapter | Not reported yet |
| `append-nullable-column` | Append a single nullable numeric or binary column without copying the data or rebuilding indexes | Adapter | Not reported yet |
| `show-create-missing`, `show-index-missing` | `SHOW CREATE TABLE` and `SHOW INDEX` give no rows for an absent table instead of error 1146 | Keep | |
| `show-spatial-key`, `show-index-order` | `SHOW CREATE TABLE` prints a spatial key with an invalid prefix length and ahead of earlier ordinary keys | Keep | |
| `update-join-condition`, `show-index-condition`, `show-condition` | `UPDATE … JOIN … WHERE a OR b` changes rows that do not match the join; `SHOW INDEX` and `SHOW COLUMNS … WHERE a OR b` list other tables | Upstream | [#675](https://github.com/WordPress/sqlite-database-integration/pull/675); taken from commit `d93b8de` |
| `delete-with-alias`, `delete-tables`, `delete-with-one-alias` | `DELETE a FROM t AS a` fails; with the same alias in a subquery, rows of the wrong table are deleted; `DELETE FROM t x` fails | Upstream | [#665](https://github.com/WordPress/sqlite-database-integration/pull/665); the last two taken from commit `a2e4edb` |
| `session-defaults`, `session-default-value`, `set-utf8-names` | Fresh connections report NULL for autocommit, foreign key checks, UTC and connection encoding. `SET NAMES` leaves the UTF-8 session variables unchanged | Keep | |
| `binary-column-collation` | `_bin` columns ignore case, also in unique keys | Keep | [#456](https://github.com/WordPress/sqlite-database-integration/issues/456), planned, no pull request |
| `having-without-group-by` | Rows are lost, or an error | Keep | [#682](https://github.com/WordPress/sqlite-database-integration/issues/682), reported by us |
| `column-key` | The first column of a unique key with several columns has the `COLUMN_KEY` `UNI`, and not `MUL` | Keep | Not reported yet |
| `add-date-function` | `ADDDATE()` and `SUBDATE()` with an `INTERVAL` are syntax errors | Keep | Not reported yet |
| `add-column-implicit-default` | `ALTER TABLE t ADD x INT NOT NULL` fails when the table has rows. The servers give them 0 | Keep | Not reported yet |
| `current-date-keyword` | `CURRENT_DATE` and `CURRENT_TIME` without parentheses are unknown columns | Keep | Not reported yet |
| `ignore-invalid-dates` | With `IGNORE`, a zero date can still abort a write in strict mode | Keep | Not reported yet |
| `time-precision`, `store-time` | SQLite reads a duration as a time of day or a Julian day number. Use the column precision and SQL modes when storing a MySQL `TIME` | Adapter | Not reported yet |
| `store-datetime` | Evaluate a `DATE`, `DATETIME` or `TIMESTAMP` expression once per row. Round or truncate to the column precision and check the UTC range of a `TIMESTAMP` | Adapter | Not reported yet |
| `temporal-default-modes`, `temporal-default-driver`, `temporal-signed-default`, `temporal-literal-default` | Normalize temporal defaults in the information schema under the current SQL modes before creating the SQLite column | Adapter | Not reported yet |
| `automatic-default`, `automatic-update-type`, `automatic-update-arguments`, `automatic-update`, `automatic-column-clock`, `automatic-update-value`, `automatic-sqlite-default`, `show-automatic-default`, `show-automatic-update` | Preserve fractional seconds in automatic timestamps and share one clock across rows and explicit calls to `NOW(p)` | Adapter | Not reported yet |
| `insert-ignore-null`, `update-ignore-null` | `IGNORE` skips rows when a required column receives NULL, instead of storing its type default | Keep | Not reported yet |
| `insert-list-default`, `insert-set-default`, `insert-omitted-default`, `insert-enum-default` | An empty row and explicit defaults in INSERT and REPLACE are syntax errors. IGNORE skips rows with omitted required fields | Keep | |
| `update-list-default` | `UPDATE … SET column = DEFAULT` stores the text of a default that is an expression, or fails: `'CURRENT_TIMESTAMP'` is no date | Keep | Not reported yet |
| `function-calls`, `keyword-function-calls` | Hooks for `Calls`, the functions that upstream lacks or gets wrong | Adapter | Partly in open pull requests, such as [#583](https://github.com/WordPress/sqlite-database-integration/pull/583) |
| `trim-function` | `TRIM(LEADING 'x' FROM y)` fails | Adapter | [#588](https://github.com/WordPress/sqlite-database-integration/pull/588), conflicts with trunk |
| `substring-function` | Position 0 and some negative positions give other text | Adapter | Not reported yet |
| `geometry-types` | Two different points are equal, as in a text column | Adapter | No geometry functions there |
| `empty-information-schema-tables` | Tables such as `VIEWS` do not exist | Adapter | Not reported yet |
| `decimal-zero-precision` | `DECIMAL(0,0)` takes the default precision of 10 | Keep | Not reported yet |
| `column-limit-check`, `column-default-length`, `insert-column-length`, `insert-column-limit`, `update-column-length`, `update-column-limit` | Length limits, numeric ranges and clipping on permissive writes. Hooks for `ColumnLimits` | Adapter | Not reported yet. Trunk has it as a `TODO` in `cast_value_for_saving()` |
| `replace-affected-rows` | Let `InsertIds` count the rows that `REPLACE` deletes inside the statement transaction | Adapter | Not reported yet |
| `changed-rows`, `update-list-value`, `update-changed-rows`, `update-changed-rows-condition`, `upsert-changed-rows` | Hooks for `ChangedRows`: the affected rows are the ones that the statement finds, and an upsert does not tell which rows it updated | Adapter | Not reported yet |
| `translator-speed.diff`, 15 pieces | The same answers, more slowly: parsing takes most of the time of a simple statement | Speed | [#667](https://github.com/WordPress/sqlite-database-integration/pull/667), merged after 3.2.1, and three drafts in our fork: [4](https://github.com/erseco/sqlite-database-integration/pull/4), [5](https://github.com/erseco/sqlite-database-integration/pull/5) and [6](https://github.com/erseco/sqlite-database-integration/pull/6) |

**17 of the 40 go** when a release has the eight open pull requests, and 23 stay: 17 adapters and 6 fixes, 116 lines added and 26
removed. Each of the eight was tried on trunk without our patch: only #681 changes a result.

## Outside the patches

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
in the translator. It is from 26 December 2026, when the library was `mysql-shim` and
the cache was a prototype that could make most of the direct path unnecessary. The
translator here has a cache of that kind now, from `translator-speed.diff`. The chart
was not measured again.
