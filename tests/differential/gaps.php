<?php

declare(strict_types=1);

/**
 * Why the engine does not answer a scenario like the servers. Each scenario of cases/ that has a difference
 * names its reasons, and BASELINE.md lists the differences under them.
 *
 * "documented" is how the entry of docs/known-differences.md that tells it begins, or null when none does.
 *
 * @return array<string, array{title: string, documented: string|null}>
 */
return [
    'unicode-equality' => [
        'title' => '`=`, `<>`, `IN`, `GROUP BY`, `DISTINCT`, `UNION` and unique keys take two texts for the same one only when they differ in the case of ASCII letters',
        'documented' => '`LIKE` and `ORDER BY` ignore the case and the accents',
    ],
    'letter-order' => [
        'title' => '`<`, `>`, `BETWEEN`, `MIN()` and `MAX()` put a letter with an accent, or one such as `ø`, after `z`',
        'documented' => 'With the option `mysql_collations`',
    ],
    'trailing-spaces' => [
        'title' => 'Spaces at the end of a text count in a comparison and in a unique key',
        'documented' => 'Trailing spaces count',
    ],
    'column-limits' => [
        'title' => 'The range of a number is not enforced on a write, nor the bytes of a `TEXT` or a `BLOB`, nor a text after a NUL character, and an `ALTER TABLE` to fewer decimals does not round the rows',
        'documented' => 'The range of a number is not enforced when it is written',
    ],
    'copied-text' => [
        'title' => 'MySQL answers 1265, and not 1406, to a text that it copies from a column, or from the temporary table of a query, into a shorter column, also when only the spaces at its end do not fit. MariaDB answers as for any other text, and so does the engine',
        'documented' => 'MySQL, and not MariaDB, answers 1265 and not 1406',
    ],
    'cut-then-read' => [
        'title' => 'When the mode is not strict and an `UPDATE` cuts a text to its column, the assignments after it read the whole text',
        'documented' => 'When the mode is not strict and an `UPDATE` cuts a text',
    ],
    'number-as-text' => [
        'title' => 'A number with decimals or an exponent that is written into a text column is measured, and kept, as SQLite writes it',
        'documented' => 'A text that is longer than its',
    ],
    'check-constraint-error' => [
        'title' => 'A row that breaks a `CHECK` constraint is error 19 with SQLSTATE 23000, which are the ones of SQLite. MySQL answers 3819 with HY000, and MariaDB 4025 with 23000',
        'documented' => 'A row that breaks a `CHECK` constraint',
    ],
    'new-check-unseen' => [
        'title' => 'An `ALTER TABLE` that cuts a text, when the mode is not strict, and adds a `CHECK` constraint in the same statement does not look at the rows for the new constraint',
        'documented' => 'An `ALTER TABLE` that makes a column smaller',
    ],
    'spatial-functions' => [
        'title' => 'The spatial functions that measure or build geometries, such as `ST_Distance()`, `ST_Contains()` and `ST_Collect()`, are errors, and so are `ST_Buffer()` of anything but a point and, with a reference system other than 0, both it and `ST_Intersects()`',
        'documented' => 'These fail with an error',
    ],
    'fulltext-prefix' => [
        'title' => 'A word with `*` counts the first, in alphabetical order, of the words of a row that start like it, and it is also found in a search that has a phrase',
        'documented' => '`MATCH … AGAINST` searches and ranks as InnoDB does',
    ],
    'fulltext-deleted-rows' => [
        'title' => 'The weight of a word comes from the rows that have it now: InnoDB also counts a row that was deleted, and one as it was before an `UPDATE`, unless the search is one word',
        'documented' => '`MATCH … AGAINST` searches and ranks as InnoDB does',
    ],
    'fulltext-first-rows' => [
        'title' => 'A boolean search with a `LIMIT` and no order gives the best rows, as MariaDB does. MySQL sorts the first rows that its index gives',
        'documented' => '`MATCH … AGAINST` searches and ranks as InnoDB does',
    ],
    'fulltext-unsupported' => [
        'title' => '`WITH QUERY EXPANSION`, and a distance after a phrase of a boolean search, are errors',
        'documented' => '`MATCH … AGAINST` searches and ranks as InnoDB does',
    ],
    'decimal-display' => [
        'title' => 'A `DECIMAL` has no zeros of its scale when it becomes a text inside the statement, as in `CONCAT()`, `CAST(… AS CHAR)` and `GROUP_CONCAT()`;'
            . ' with more than 15 digits it is the number that SQLite keeps; `IF()` and `CASE` show every row with their longest scale, as MariaDB does;'
            . ' next to a text in `IFNULL()`, `IF()`, `CASE` or a `UNION`, and as a subquery in a calculation, it is a number;'
            . ' and with `ANSI_QUOTES` or an executable comment it is a number without its scale',
        'documented' => 'A `DECIMAL` is read with the digits of its scale',
    ],
    'result-types' => [
        'title' => 'A `DECIMAL` without digits after the point, and what the servers compute as one, such as the `SUM()` of integers and `ROUND(x)`, is a number in PHP and not a text',
        'documented' => 'A `DECIMAL` is read with the digits of its scale',
    ],
    'affected-rows' => [
        'title' => 'An `UPDATE` counts the rows it matched, also the ones it left as they were, when a new value may not be the same if it is worked out twice,'
            . ' and with `ORDER BY`, `LIMIT`, `IGNORE`, an alias, a column given twice, a `BLOB`, the spaces that a `CHAR` drops,'
            . ' and a date, a time or a year that is given anything but `NULL` or a literal in the form of its type',
        'documented' => 'Affected rows are the rows that changed',
    ],
    'upsert-affected-rows' => [
        'title' => '`ON DUPLICATE KEY UPDATE` counts 2, and gives its id, for a row that it leaves as it was, when a new value may not be the same if it is worked out twice',
        'documented' => 'Affected rows are the rows that changed',
    ],
    'replace-affected-rows' => [
        'title' => '`REPLACE` counts 1 for each row that it writes, and not the rows that it deletes too',
        'documented' => 'Affected rows are the rows that changed',
    ],
    'alter-affected-rows' => [
        'title' => 'An `ALTER TABLE` that rewrites a table counts no rows',
        'documented' => null,
    ],
    'insert-id' => [
        'title' => '`LAST_INSERT_ID()` keeps its value after an `INSERT` of several rows that fails, or whose first row brings an id that is not a plain number, and it may be'
            . ' the id of another row after an `INSERT IGNORE` of which some rows bring their own',
        'documented' => 'The id of an `INSERT` is the first one that it generated',
    ],
    'refused-row-id' => [
        'title' => 'A row that a unique key refuses takes no `AUTO_INCREMENT` id, and the next row gets the one that the servers skip',
        'documented' => 'A row that a unique key refuses',
    ],
    'upsert-insert-id' => [
        'title' => '`ON DUPLICATE KEY UPDATE` gives no id for the row when it gives the `AUTO_INCREMENT` column a value that is built from another assignment',
        'documented' => '`ON DUPLICATE KEY UPDATE` that updates a row leaves an `insert_id` of 0',
    ],
    'unused-ids' => [
        'title' => 'The ids that are taken and not used are not the same ones, so the next id may be another number: the servers lose some after rows that bring their own id'
            . ' and keep the ones of a `ROLLBACK`, and the engine loses the one of a row that is ignored or updated',
        'documented' => 'The id of an `INSERT` is the first one that it generated',
    ],
    'text-functions' => [
        'title' => '`STRCMP()`, `FIELD()`, `MIN()` and `MAX()` of a text, and a `LIKE` between two literals on the direct path, compare byte by byte',
        'documented' => null,
    ],
    'servers-disagree' => [
        'title' => 'MySQL and MariaDB do not give the same answer, and the engine gives the one of MySQL',
        'documented' => null,
    ],
    'warnings' => [
        'title' => '`SHOW WARNINGS` never has rows',
        'documented' => null,
    ],
    'drop-missing' => [
        'title' => '`ALTER TABLE … DROP COLUMN` of a column that the table does not have is not an error',
        'documented' => '`ADD COLUMN … AFTER` and `FIRST` put the column at the end',
    ],
    'current-user' => [
        'title' => '`CURRENT_USER` is an error, with and without parentheses: the engine has no users',
        'documented' => '`GROUP BY … WITH ROLLUP` is refused',
    ],
    'time-precision' => [
        'title' => 'The time now has no fraction of a second, also when one is asked for, as in `NOW(3)`',
        'documented' => '`DATETIME`, `TIMESTAMP` and `TIME` columns do not keep the fraction of a second',
    ],
    'missing-parent-table' => [
        'title' => 'A foreign key to a table that does not exist is taken, in `CREATE TABLE` and in `ALTER TABLE`. Until that table is there, a row for the table with the key is error 1146,'
            . ' also when the key is `NULL`',
        'documented' => 'A foreign key to a table that does not exist',
    ],
    'session-variables' => [
        'title' => 'A system variable that the engine does not keep is `NULL` until a `SET` gives it a value, as `@@autocommit`, `@@time_zone` and `@@collation_connection` are,'
            . ' and so is one that no server has, which is error 1193 there, also in a `SET`',
        'documented' => 'A system variable that the library does not keep',
    ],
    'show-create-table' => [
        'title' => '`SHOW CREATE TABLE` writes a `SPATIAL KEY` with a length, and before the keys that were declared before it. Like MariaDB, and unlike MySQL, it leaves out the collation of'
            . ' a text column that has the one of its table',
        'documented' => '`SHOW CREATE TABLE` writes a `SPATIAL KEY`',
    ],
    'decimal-digits' => [
        'title' => 'A `DECIMAL` is a `REAL` of SQLite, which has 15 digits: a longer number is read, compared and added as the nearest one that fits',
        'documented' => 'A `DECIMAL` is read with the digits of its scale',
    ],
    'letters-order' => [
        'title' => '`ORDER BY` puts a letter that is not another one with an accent, such as `ß`, `œ`, `æ`, `đ`, `ł` and `ø`, after the `z`, and `utf8mb4_unicode_ci` puts it with `ss`, `oe`,'
            . ' `ae`, `d`, `l` and `o`',
        'documented' => 'A letter that is not another one with an accent',
    ],
    'accents-by-name' => [
        'title' => '`ORDER BY` minds the accents when its name is also an alias of the statement, or comes after an operator that is a word, such as `BINARY`; `LIKE` ignores them with any'
            . ' `COLLATE` but a `_bin` one, and shows `mysql_fold()` in the name of its column',
        'documented' => '`ORDER BY` minds the accents when the name that it sorts by is also an alias',
    ],
    'autocommit-transaction' => [
        'title' => 'With `SET autocommit = 0` a transaction is open after the next statement, whatever it does. For the servers it opens with the first one that reads or writes a table',
        'documented' => '`autocommit(false)` of the global `mysqli` class does nothing',
    ],
];
