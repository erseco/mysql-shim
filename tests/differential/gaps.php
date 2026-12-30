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
    'trailing-spaces' => [
        'title' => 'Spaces at the end of a text count in a comparison and in a unique key',
        'documented' => 'Trailing spaces count',
    ],
    'column-limits' => [
        'title' => 'The length of a text column and the range of a number are not enforced, on a write or when the column is made smaller',
        'documented' => '`VARCHAR` lengths are not enforced, nor the range of a number',
    ],
    'spatial-functions' => [
        'title' => 'The spatial functions that compare or build geometries, such as `ST_Buffer()` and `ST_Intersects()`, are errors',
        'documented' => 'These fail with an error',
    ],
    'fulltext-boolean' => [
        'title' => 'A boolean full-text search ignores parentheses, `>`, `<` and `~`, and takes a query with a mistake',
        'documented' => '`MATCH … AGAINST` finds the words that InnoDB finds',
    ],
    'fulltext-relevance' => [
        'title' => '`MATCH … AGAINST` as a value is not the relevance of InnoDB, so rows sorted by it may come in another order',
        'documented' => '`MATCH … AGAINST` finds the words that InnoDB finds',
    ],
    'decimal-display' => [
        'title' => 'A `DECIMAL` shows without the zeros of its scale, and what is computed from it with all its digits',
        'documented' => 'Numbers follow SQLite',
    ],
    'result-types' => [
        'title' => 'A `DECIMAL`, and what the servers compute as one, such as `SUM()` and a division, is a number in PHP and not a text',
        'documented' => null,
    ],
    'affected-rows' => [
        'title' => 'An `UPDATE` counts the rows it matched, also the ones it left as they were',
        'documented' => 'Affected rows count what the statement matched',
    ],
    'upsert-affected-rows' => [
        'title' => '`ON DUPLICATE KEY UPDATE` and `REPLACE` count 1 for a row that they change, and not 2, and 1 for a row that they leave as it was, and not 0',
        'documented' => 'Affected rows count what the statement matched',
    ],
    'alter-affected-rows' => [
        'title' => 'An `ALTER TABLE` that rewrites a table counts no rows',
        'documented' => null,
    ],
    'insert-id' => [
        'title' => 'The id after an `INSERT` of several rows of which some are ignored, updated or bring their own, and after a `ROLLBACK`, is not always the one of the servers',
        'documented' => 'After an `INSERT` where only some of the rows have an id of their own',
    ],
    'row-count' => [
        'title' => '`ROW_COUNT()` is an error',
        'documented' => '`GROUP BY … WITH ROLLUP` is refused',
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
];
