<?php

declare(strict_types=1);

/**
 * Many statements that compare dates, made by combining what they compare with the place where
 * they do it. The tables have columns with the same names and other types, so that a column that
 * is taken for the one of another table gives a wrong answer.
 *
 * record-dates.php writes in dates.json what the servers answer. Each group has its tables and
 * its statements; a statement that writes is a pair with the query that reads the result, and
 * is rolled back. The README has the comparisons that are known to be different: they are not here.
 *
 * @return array<string, array{setup: list<string>, statements: list<string|array{string, string}>}>
 */
return (static function (): array {
    $tables = [
        "SET sql_mode = 'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO'",
        'CREATE TABLE u (id INT PRIMARY KEY, day DATE, made DATETIME, ts TIMESTAMP NULL, n INT, name VARCHAR(20), price DECIMAL(8,1), KEY idx (day), KEY m (n)) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci',
        'CREATE TABLE m (id INT PRIMARY KEY, day VARCHAR(20), made INT, ts DATE, n DATE, name VARCHAR(20) COLLATE utf8mb4_bin, price VARCHAR(9)) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci',
        'CREATE TABLE b (id INT PRIMARY KEY, uid INT)',
        "INSERT INTO u VALUES (1, '2024-01-05', '2024-01-05 10:20:30', '2024-01-05 10:20:30', 5, 'Ana', 1.5), (2, '2024-02-29', '2024-02-29 23:59:59', NULL, 240101, 'ana', 2.5),"
            . " (3, '2023-12-31', '2023-12-31 00:00:00', '1999-06-01 08:00:00', 20240105, 'Bob', NULL), (4, NULL, NULL, NULL, NULL, NULL, 0), (5, '1999-06-01', '2024-01-05 00:00:00', '2024-01-01 00:00:00', 0, '', 10)",
        "INSERT INTO m VALUES (1, '10', 7, '2024-01-05', '2023-12-31', 'Ana', '3'), (2, '3', 8, '1999-06-01', '2024-01-05', 'ANA', '10'), (3, '700', 3, NULL, '2024-02-29', 'bob', 'x'), (4, '-10', NULL, '2024-02-29', NULL, NULL, NULL)",
        'INSERT INTO b VALUES (1, 1), (2, 2), (3, 3), (4, 5)',
    ];

    // What is compared. The % is where the name of the table goes.
    $onU = [
        '%day < 3000', '%day >= 240101', '%day = 20240105', "%day = '2024-1-5'", '%day BETWEEN 20240101 AND 20240201', '%day NOT BETWEEN 3000 AND 20240131',
        "%day IN (20240105, '2024-02-29')", '%day + 1 > 20240106', '%made > 20240105', "%made <= '2024-01-05'", '%ts < 3000', "%name = 'ANA'", '%n > 5', '%made BETWEEN %day AND 20240201',
    ];
    $onM = [
        '%day > 5', "%day = '10'", '%day + 1 > 5', '%made > 5', '%ts > 3000', '%n < 240101', "%name = 'ANA'", "%day BETWEEN '1' AND '2'", '%ts = 20240105', '%price < 5',
    ];
    $as = static fn (string $condition, string $table): string => str_replace('%', $table === '' ? '' : $table . '.', $condition);

    // Every condition in every place, each time with another one next to it.
    $combine = static function (array $places) use ($onU, $onM): array {
        $statements = [];
        foreach ($places as $place) {
            foreach (range(0, max(count($onU), count($onM)) * 2 - 1) as $i) {
                $statements[] = $place($onU[$i % count($onU)], $onM[($i + intdiv($i, count($onU)) * 3) % count($onM)]);
            }
        }

        return array_values(array_unique($statements, SORT_REGULAR));
    };

    $columns = 'id, day, made, ts, n, name, price';
    $places = [
        static fn (string $u, string $m): string => "SELECT id FROM u WHERE {$as($u, '')}",
        static fn (string $u, string $m): string => "SELECT id FROM m WHERE {$as($m, '')}",
        static fn (string $u, string $m): string => "SELECT u.id FROM u WHERE {$as($u, 'u')}",
        static fn (string $u, string $m): string => 'SELECT `id` FROM `u` WHERE ' . preg_replace('~%(\w+)~', '`$1`', $u) . ' AND id IN (SELECT id FROM m WHERE ' . preg_replace('~%(\w+)~', '`$1`', $m) . ')',
        static fn (string $u, string $m): string => 'SELECT X.ID FROM u X WHERE ' . strtoupper($as($u, 'x')) . ' OR X.ID IN (SELECT ID FROM m WHERE ' . strtoupper($as($m, '')) . ')',
        // Subqueries in WHERE.
        static fn (string $u, string $m): string => "SELECT id FROM u WHERE {$as($u, '')} AND id IN (SELECT id FROM m WHERE {$as($m, '')})",
        static fn (string $u, string $m): string => "SELECT id FROM u WHERE id IN (SELECT id FROM m WHERE {$as($m, '')}) AND {$as($u, '')}",
        static fn (string $u, string $m): string => "SELECT id FROM m WHERE {$as($m, '')} AND id IN (SELECT id FROM u WHERE {$as($u, '')})",
        static fn (string $u, string $m): string => "SELECT id FROM u WHERE EXISTS (SELECT 1 FROM m WHERE m.id = u.id AND {$as($m, '')} AND {$as($u, 'u')})",
        static fn (string $u, string $m): string => "SELECT id FROM m WHERE NOT EXISTS (SELECT 1 FROM u WHERE m.id = u.id AND {$as($m, 'm')} AND {$as($u, '')})",
        static fn (string $u, string $m): string => "SELECT x.id FROM u x WHERE x.id IN (SELECT x.id FROM m x WHERE {$as($m, 'x')}) AND {$as($u, 'x')}",
        static fn (string $u, string $m): string => "SELECT x.id FROM m x WHERE {$as($m, 'x')} AND x.id IN (SELECT x.id FROM u x WHERE {$as($u, 'x')})",
        static fn (string $u, string $m): string => "SELECT id FROM u WHERE EXISTS (SELECT 1 FROM b WHERE b.uid = u.id AND EXISTS (SELECT 1 FROM m WHERE m.id = b.id AND {$as($m, 'm')} AND {$as($u, 'u')}))",
        static fn (string $u, string $m): string => "SELECT id FROM u WHERE EXISTS (SELECT 1 FROM b WHERE b.uid = u.id AND {$as($u, '')})",
        // In what is selected.
        static fn (string $u, string $m): string => "SELECT id, {$as($u, '')} AS c FROM u",
        static fn (string $u, string $m): string => "SELECT id, (SELECT COUNT(*) FROM m WHERE {$as($m, '')}) AS c FROM u WHERE {$as($u, '')}",
        static fn (string $u, string $m): string => "SELECT id, (SELECT COUNT(*) FROM m WHERE m.id <= u.id AND {$as($m, '')} AND {$as($u, 'u')}) AS c FROM u",
        static fn (string $u, string $m): string => "SELECT id, (SELECT COUNT(*) FROM b WHERE b.uid = u.id AND {$as($u, '')}) AS c FROM u",
        static fn (string $u, string $m): string => "SELECT id, CASE WHEN {$as($u, '')} THEN 'yes' ELSE 'no' END AS c, EXISTS (SELECT 1 FROM m WHERE m.id = u.id AND {$as($m, '')}) AS e FROM u",
        static fn (string $u, string $m): string => "SELECT SUM(CASE WHEN {$as($u, '')} THEN 1 ELSE 0 END) AS c, COUNT(IF({$as($u, 'u')}, 1, NULL)) AS e FROM u",
        // UNION.
        static fn (string $u, string $m): string => "SELECT id FROM u WHERE {$as($u, '')} UNION ALL SELECT id + 10 FROM m WHERE {$as($m, '')}",
        static fn (string $u, string $m): string => "SELECT id FROM m WHERE {$as($m, '')} UNION SELECT id + 10 FROM u WHERE {$as($u, '')}",
        static fn (string $u, string $m): string => "SELECT t.id, {$as($u, 't')} AS c FROM u t UNION ALL SELECT t.id + 10, {$as($m, 't')} FROM m t",
        // Joins.
        static fn (string $u, string $m): string => "SELECT u.id FROM u JOIN m ON m.id = u.id WHERE {$as($u, 'u')} AND {$as($m, 'm')}",
        static fn (string $u, string $m): string => "SELECT u.id, m.id FROM u LEFT JOIN m ON m.id = u.id AND {$as($m, 'm')} AND {$as($u, 'u')}",
        static fn (string $u, string $m): string => "SELECT u.id FROM u, m WHERE m.id = u.id AND ({$as($u, 'u')} OR {$as($m, 'm')})",
        static fn (string $u, string $m): string => "SELECT u.id FROM (u JOIN b ON b.uid = u.id) WHERE {$as($u, 'u')} AND {$as($u, '')}",
        static fn (string $u, string $m): string => "SELECT b.id FROM b LEFT JOIN (u JOIN m ON m.id = u.id AND {$as($m, 'm')}) ON b.uid = u.id WHERE {$as($u, 'u')}",
        static fn (string $u, string $m): string => "SELECT id FROM u WHERE id IN (SELECT m.id FROM (m JOIN b ON b.id = m.id) WHERE {$as($m, '')}) AND {$as($u, '')}",
        static fn (string $u, string $m): string => "SELECT id FROM u USE INDEX (idx) WHERE {$as($u, '')}",
        static fn (string $u, string $m): string => "SELECT x.id FROM u x IGNORE INDEX (m, idx) JOIN b ON b.uid = x.id WHERE {$as($u, 'x')} AND {$as($u, '')}",
        // Subqueries in FROM.
        static fn (string $u, string $m): string => "SELECT id FROM (SELECT * FROM u) q WHERE {$as($u, '')}",
        static fn (string $u, string $m): string => "SELECT q.id FROM (SELECT * FROM u) AS q WHERE {$as($u, 'q')} AND q.id IN (SELECT id FROM m WHERE {$as($m, '')})",
        static fn (string $u, string $m): string => "SELECT id FROM (SELECT $columns FROM u) q WHERE {$as($u, '')} AND EXISTS (SELECT 1 FROM m WHERE m.id = q.id AND {$as($m, 'm')})",
        static fn (string $u, string $m): string => "SELECT id FROM (SELECT $columns FROM m) q WHERE {$as($m, '')} AND id IN (SELECT id FROM u WHERE {$as($u, '')})",
        static fn (string $u, string $m): string => "SELECT u.id FROM u JOIN (SELECT $columns FROM m WHERE {$as($m, '')}) q ON q.id = u.id WHERE {$as($u, 'u')}",
        static fn (string $u, string $m): string => "SELECT u.id FROM u JOIN (SELECT * FROM m) q ON q.id = u.id WHERE {$as($u, 'u')} AND {$as($m, 'q')}",
        static fn (string $u, string $m): string => "SELECT id FROM (SELECT * FROM (SELECT $columns FROM u) p) q WHERE {$as($u, 'q')} AND id < (SELECT COUNT(*) + 3 FROM m WHERE {$as($m, '')})",
        static fn (string $u, string $m): string => "SELECT id FROM (SELECT $columns FROM u WHERE id < 3 UNION ALL SELECT $columns FROM u WHERE id >= 3) q WHERE {$as($u, '')}",
        static fn (string $u, string $m): string => "SELECT q.id FROM (SELECT x.* FROM u x JOIN m ON m.id = x.id) q WHERE {$as($u, 'q')}",
        static fn (string $u, string $m): string => "WITH q AS (SELECT * FROM u) SELECT id FROM q WHERE {$as($u, '')}",
        static fn (string $u, string $m): string => "WITH q AS (SELECT $columns FROM u), r AS (SELECT * FROM m WHERE {$as($m, '')}) SELECT q.id FROM q JOIN r ON r.id = q.id WHERE {$as($u, 'q')}",
        static fn (string $u, string $m): string => "WITH q (id, day, made, ts, n, name, price) AS (SELECT $columns FROM u) SELECT x.id FROM q x WHERE {$as($u, 'x')} AND x.id IN (SELECT id FROM m WHERE {$as($m, '')})",
        static fn (string $u, string $m): string => "WITH RECURSIVE q AS (SELECT $columns, 1 AS k FROM u UNION ALL SELECT $columns, k + 1 FROM q WHERE k < 2) SELECT id, k FROM q WHERE {$as($u, '')}",
        static fn (string $u, string $m): string => "SELECT q.id FROM ((SELECT $columns FROM u) q JOIN b ON b.uid = q.id) WHERE {$as($u, 'q')}",
        static fn (string $u, string $m): string => "SELECT b.id FROM b LEFT JOIN (SELECT $columns FROM u UNION SELECT $columns FROM u WHERE {$as($u, '')}) q ON q.id = b.uid AND {$as($u, 'q')} JOIN m ON m.id = b.id AND {$as($m, 'm')}",
        static fn (string $u, string $m): string => "SELECT q.id FROM (SELECT id, MAX(day) AS day, MIN(made) AS made, MAX(ts) AS ts, MAX(n) AS n, MIN(name) AS name FROM u GROUP BY id) q WHERE {$as($u, 'q')} AND q.id IN (SELECT id FROM m WHERE {$as($m, '')})",
        static fn (string $u, string $m): string => "SELECT id FROM (SELECT id, DATE(day) AS day, IF(id > 0, made, NULL) AS made, COALESCE(ts, ts) AS ts, n + 0 AS n, CONCAT(name, '') AS name FROM u) q WHERE {$as($u, '')}",
        static fn (string $u, string $m): string => "SELECT q.id FROM ((SELECT $columns FROM u)) q WHERE {$as($u, 'q')} AND q.id IN (((SELECT id FROM m WHERE {$as($m, '')})))",
        static fn (string $u, string $m): string => "SELECT id FROM (SELECT shim_dates.u.* FROM u JOIN b ON b.uid = u.id) q WHERE {$as($u, '')}",
        static fn (string $u, string $m): string => "SELECT q.id FROM (SELECT x.id, m.price, x.day, x.made, x.ts, x.n, x.name FROM shim_dates.u x JOIN shim_dates.m ON m.id = x.id) q WHERE {$as($u, 'q')}",
        // Without a name: MySQL gives it the text of the expression.
        static fn (string $u, string $m): string => 'SELECT q.id FROM (SELECT id, MAX(day), MAX(made), MAX(ts), MAX(n), MAX(name) FROM u GROUP BY id) q WHERE ' . preg_replace('~%(\w+)~', 'q.`MAX($1)`', $u),
        static fn (string $u, string $m): string => 'SELECT id FROM (SELECT id, MIN(day), MIN(made), MIN(ts), MIN(n), MIN(name), MIN(price) FROM m GROUP BY id) q WHERE ' . preg_replace('~%(\w+)~', '`MIN($1)`', $m),
        // With the name of the other table.
        static fn (string $u, string $m): string => "WITH m AS (SELECT * FROM u) SELECT id FROM m WHERE {$as($u, '')}",
        static fn (string $u, string $m): string => "SELECT m.id FROM (SELECT * FROM u) m WHERE {$as($u, 'm')} AND m.id IN (SELECT u.id FROM m u WHERE {$as($m, 'u')})",
        static fn (string $u, string $m): string => "SELECT q.id FROM (WITH m AS (SELECT * FROM u) SELECT * FROM m WHERE {$as($u, 'm')}) q JOIN m ON m.id = q.id AND {$as($m, 'm')}",
        // HAVING, GROUP BY and ORDER BY.
        static fn (string $u, string $m): string => 'SELECT id, day AS x_day, made AS x_made, ts AS x_ts, n AS x_n, name AS x_name FROM u HAVING ' . str_replace('%', 'x_', $u),
        static fn (string $u, string $m): string => 'SELECT id, MAX(day) AS x_day, MAX(made) AS x_made, MIN(ts) AS x_ts, MAX(n) AS x_n, MAX(name) AS x_name FROM u GROUP BY id HAVING ' . str_replace('%', 'x_', $u),
        static fn (string $u, string $m): string => "SELECT $columns FROM u HAVING {$as($u, '')}",
        static fn (string $u, string $m): string => "SELECT id FROM u WHERE id IN (SELECT id FROM m WHERE {$as($m, '')}) ORDER BY {$as($u, '')}, id",
        static fn (string $u, string $m): string => "SELECT COUNT(*) AS c, {$as($u, '')} AS k FROM u GROUP BY {$as($u, '')}",
        // With names that are other columns of the table.
        static fn (string $u, string $m): string => "SELECT id, day AS made, made AS n, ts AS name, n AS day, name AS ts FROM u HAVING {$as($u, '')}",
        static fn (string $u, string $m): string => "SELECT id, day AS made, made AS n, ts AS name, n AS day, name AS ts FROM m GROUP BY id, day, made, ts, n, name HAVING {$as($m, '')}",
        static fn (string $u, string $m): string => 'SELECT id, MAX(day) AS made, MAX(made) AS n, MAX(ts) AS name, MAX(n) AS day, MAX(name) AS ts FROM u GROUP BY id HAVING ' . preg_replace('~%(\\w+)~', 'MAX($1)', $u),
        static fn (string $u, string $m): string => "SELECT id, day AS made, made AS n, ts AS name, n AS day, name AS ts FROM u ORDER BY {$as($u, '')}, id",
        static fn (string $u, string $m): string => "SELECT id, day AS made, made AS n, ts AS name, n AS day, name AS ts FROM m ORDER BY {$as($m, '')} DESC, id",
        static fn (string $u, string $m): string => "SELECT u.id, u.n AS day, u.name AS made, u.day AS ts, u.made AS n, u.ts AS name FROM u JOIN m ON m.id = u.id GROUP BY u.id, m.day, m.made, m.ts, m.n, m.name HAVING {$as($m, '')}",
        // With a column that two tables share.
        static fn (string $u, string $m): string => "WITH z (id, uid, day, made, ts, n, name, price) AS (SELECT * FROM (SELECT id, id AS uid FROM m) p JOIN u USING (id)) SELECT id FROM z WHERE {$as($u, '')}",
        static fn (string $u, string $m): string => "WITH z (id, uid, day, made, ts, n, name, price) AS (SELECT * FROM (SELECT id, id AS uid FROM m) p NATURAL JOIN (SELECT * FROM u) r) SELECT id FROM z WHERE {$as($u, '')}",
        static fn (string $u, string $m): string => "SELECT id FROM (SELECT * FROM (SELECT id, id AS uid FROM u) p NATURAL JOIN m UNION ALL SELECT id, id, day, made, ts, n, name, price FROM m WHERE id < 0) q WHERE {$as($m, 'q')}",
    ];

    $writes = [
        static fn (string $u, string $m): array => ["UPDATE u SET n = 99 WHERE {$as($u, '')}", 'SELECT id, n FROM u'],
        static fn (string $u, string $m): array => ["UPDATE u SET n = 99 WHERE {$as($u, '')} AND id IN (SELECT id FROM m WHERE {$as($m, '')})", 'SELECT id, n FROM u'],
        static fn (string $u, string $m): array => ["UPDATE u USE INDEX (idx) SET n = 99, day = 20240105 WHERE {$as($u, '')}", 'SELECT id, n, day FROM u'],
        static fn (string $u, string $m): array => ["UPDATE u JOIN m ON m.id = u.id SET u.n = 99 WHERE {$as($u, 'u')} AND {$as($m, 'm')}", 'SELECT id, n FROM u'],
        static fn (string $u, string $m): array => ["UPDATE IGNORE u SET n = (90 + 9) WHERE {$as($u, '')}", 'SELECT id, n FROM u'],
        static fn (string $u, string $m): array => ["UPDATE u JOIN (SELECT * FROM m) q ON q.id = u.id SET u.price = q.id + 0.26 WHERE {$as($u, 'u')} AND {$as($m, 'q')}", 'SELECT id, price FROM u'],
        static fn (string $u, string $m): array => ["UPDATE u SET n = CASE WHEN {$as($u, '')} THEN 1 ELSE 2 END", 'SELECT id, n FROM u'],
        static fn (string $u, string $m): array => ["DELETE FROM u WHERE {$as($u, '')}", 'SELECT id FROM u'],
        static fn (string $u, string $m): array => ["DELETE FROM u WHERE NOT ({$as($u, '')})", 'SELECT id FROM u'],
        static fn (string $u, string $m): array => ["DELETE FROM m WHERE {$as($m, '')} AND id IN (SELECT id FROM u WHERE {$as($u, '')})", 'SELECT id FROM m'],
        static fn (string $u, string $m): array => ["DELETE u FROM u JOIN m ON m.id = u.id WHERE {$as($u, 'u')} AND {$as($m, 'm')}", 'SELECT id FROM u'],
        static fn (string $u, string $m): array => ["INSERT INTO b (id, uid) SELECT id + 10, id FROM u WHERE {$as($u, '')} AND id IN (SELECT id FROM m WHERE {$as($m, '')})", 'SELECT id, uid FROM b'],
        static fn (string $u, string $m): array => ["INSERT INTO m (id, day, n) SELECT id + 10, id, day FROM u WHERE {$as($u, '')}", 'SELECT id, day, n FROM m'],
    ];

    // Values and operators.
    $numbers = ['0', '5', '101', '1231', '3000', '240101', '240105', '700101', '991231', '20240105', '20240101', '20240100', '20240230', '20241301', '99999999', '240105102030', '20240105102030', '20240105000000', '-1', '3000.5', '1000101',
        '20240105.0', '20240105.5', '240106.0', '20240230.0', '20241301.0', '99999999.0', '20240105102030.0', '20240105102030.5', '101.0', '0.5', '.5', '5.', '2.0240105e7', '20240106e0', '2.4e2', '+20240105', '(20240106)', '020240105', '-20240105.0'];
    $compared = [];
    foreach ($numbers as $number) {
        foreach (['day', 'made', 'ts'] as $column) {
            foreach ($number === '0' ? ['<', '>=', '<>'] : ['=', '<', '>=', '<>'] as $operator) {
                $compared[] = "SELECT id FROM u WHERE $column $operator $number";
            }
        }
        array_push(
            $compared,
            "SELECT id FROM u WHERE $number < day",
            "SELECT id FROM u WHERE $number >= made",
            "SELECT id FROM u WHERE day <=> $number",
            "SELECT id FROM u WHERE day IN ($number, 20240229)",
            "SELECT id FROM u WHERE made NOT IN ($number, 20240105102030)",
            "SELECT id, day > $number AS c FROM u",
            "SELECT id FROM u WHERE n >= $number",
            "SELECT id FROM m WHERE day > $number",
            "SELECT id FROM u WHERE COALESCE(day, '2000-01-01') > $number",
            "SELECT MAX(day) > $number AS c, MIN(made) < $number AS e FROM u",
        );
    }
    $withZeros = array_merge(array_slice($tables, 1), ["SET sql_mode = ''", "INSERT INTO u (id, day, made, n) VALUES (6, '0000-00-00', '0000-00-00 00:00:00', 1), (7, '2024-00-00', '2024-01-00 00:00:00', 2)"]);

    // Times.
    $times = [];
    foreach (['0', '3', '100', '3000', '102030', '102031', '235959', "'10:20:30'", '20240105', '-5', '3000.5'] as $number) {
        foreach (['%s < #', '%s >= #', '# > %s', '%s + 0 > #', '%s NOT BETWEEN 5 AND #', 'MAX(%s) > #', '(SELECT MAX(at) FROM w x WHERE x.id = w.id) <= #'] as $form) {
            if (($number === "'10:20:30'" && $form === '%s + 0 > #') || ($number === '20240105' && str_contains($form, 'BETWEEN'))) {
                // A text that is not a number, and a number that is not a time: see the README.
                continue;
            }
            $times[] = 'SELECT id FROM w GROUP BY id, at HAVING ' . str_replace(['%s', '#'], ['at', $number], $form);
            $times[] = 'SELECT id FROM (SELECT id, at FROM w) q WHERE ' . str_replace(['MAX(%s)', '%s', '#', 'w.id'], ['TIME(at)', 'at', $number, 'q.id'], $form);
        }
    }

    // BETWEEN, with bounds of every type.
    $between = [];
    $bounds = ['day', 'made', 'ts', "'2024-01-01'", "'2024-01-31 23:59:59'", '20240110', '240110', '3000', "'2099-12-31'", "DATE('2024-01-31')", "CAST('2024-01-31' AS DATETIME)"];
    foreach (['day', 'made', 'ts', 'DATE(made)', '20240105', "'2024-02-29'"] as $value) {
        foreach ($bounds as $low) {
            foreach ($bounds as $high) {
                if ($low === $high || count(array_filter([$value, $low, $high], static fn (string $part): bool => preg_match('~^(?:day|made|ts)$|made~', $part) === 1)) === 0) {
                    continue;
                }
                $between[] = "SELECT id FROM u WHERE $value BETWEEN $low AND $high";
                $between[] = "SELECT id FROM u WHERE $value NOT BETWEEN $low AND $high";
            }
        }
    }

    // What may be around a comparison.
    $around = [];
    foreach ([
        'day < 3000', 'day = 20240105', "day = '2024-1-5'", 'day <> 240105', 'day BETWEEN 3000 AND 20240131', 'day NOT BETWEEN 3000 AND 20240131', "'2024-01-15' BETWEEN day AND made", "'2024-01-15' NOT BETWEEN day AND made",
        'day IN (20240105, 3000)', 'day NOT IN (20240105, 240229)', "name NOT BETWEEN 'A' AND 'B'", 'day <=> 20240105', 'day IS NULL', "made > '2024-01-05'", 'n > day', "ts BETWEEN day AND '2024-01-05'",
    ] as $condition) {
        foreach ([
            '%s IS NULL', '%s IS NOT NULL', 'NOT %s', 'NOT (%s)', '(%s) + 1', '-(%s)', '%s AND id > 1', 'id > 1 AND %s', '%s OR id = 1', 'id = 1 OR %s', '(%s) = 1', '(%s) IN (0, 2)', 'IF(%s, 1, 0)', 'IFNULL(%s, 9)',
            'CASE WHEN %s THEN 1 ELSE 0 END', 'CASE (%s) WHEN 1 THEN 5 ELSE 6 END', '%s AND %1$s', 'NOT %s AND NOT %1$s', '(%s) IS TRUE', 'NOT %s IS NULL', '(%s) BETWEEN 0 AND 0', 'COALESCE(NULL, %s)',
        ] as $form) {
            $around[] = 'SELECT id, ' . sprintf($form, $condition) . ' AS c FROM u';
            $around[] = 'SELECT id FROM u WHERE ' . sprintf($form, $condition);
        }
    }

    // A subquery that gives a value, inside a query with the same names.
    $values = [];
    foreach ([
        ['m', 'u', ['day', 'MAX(day)', 'made', 'ts', 'n', 'name', 'price', 'COALESCE(day, 0)', 'm.day', '`day`']],
        ['u', 'm', ['day', 'MAX(day)', 'made', 'ts', 'n', 'name', 'DATE(made)', 'u.day', '`day`', 'IFNULL(day, DATE(made))']],
    ] as [$inner, $outer, $selected]) {
        foreach ($selected as $value) {
            $query = "(SELECT $value FROM $inner WHERE $inner.id = $outer.id)";
            $sameAlias = '(SELECT x.' . trim(preg_replace('~.*\.|.*\(|\W.*~', '', $value), '`') . " FROM $inner x WHERE x.id = 1)";
            foreach (['%s + 1', '%s > 5', '%s > 3000', '%s = 20240105', "%s = 'ANA'", "%s = '2024-1-5'", '%s BETWEEN 3000 AND 20240131', '%s IN (20240105, 10)', '%s IS NULL', 'COALESCE(%s, 1) + 1', 'day = %s', $outer === 'u' && ($value === 'ts' || $value === 'n') ? 'day < %s' : 'NOT day = %s', 'CASE %s WHEN 20240105 THEN 1 ELSE 0 END'] as $form) {
                $values[] = 'SELECT id, ' . sprintf($form, $query) . " AS c FROM $outer";
                $values[] = "SELECT id FROM $outer WHERE " . sprintf($form, $query);
                if (preg_match('~^\w+$~D', $value) === 1) {
                    $values[] = 'SELECT x.id, ' . str_replace('day', 'x.day', sprintf(str_replace('%s', "\0", $form))) . " AS c FROM $outer x";
                    $values[count($values) - 1] = str_replace("\0", $sameAlias, $values[count($values) - 1]);
                }
            }
        }
    }

    // A column of a subquery that is not what its name was in the table.
    $renamed = [];
    foreach ([
        'SELECT id, made AS day FROM u', 'SELECT id, n AS day FROM u', 'SELECT id, name AS day FROM u', 'SELECT id, ts AS day FROM m', 'SELECT id, day FROM m', 'SELECT id, DATE(made) AS day FROM u', 'SELECT id, CONCAT(day, \'\') AS day FROM u',
        'SELECT id, MAX(day) AS day FROM u GROUP BY id', 'SELECT id, day + 0 AS day FROM u', 'SELECT id, COALESCE(day, \'2024-01-05\') AS day FROM u', 'SELECT id, day FROM u UNION ALL SELECT id + 10, day FROM u', 'SELECT id, ts AS day FROM m UNION ALL SELECT id + 10, day FROM u',
        'SELECT id, day FROM m UNION ALL SELECT id + 10, name FROM u', 'SELECT u.id, m.day FROM u JOIN m ON m.id = u.id', 'SELECT u.id, u.day FROM u JOIN m ON m.id = u.id', 'SELECT m.id, u.day FROM m LEFT JOIN u ON u.id = m.id AND u.day > 3000', 'SELECT id, (SELECT MAX(day) FROM u) AS day FROM m',
        'SELECT id, day FROM (SELECT id, ts AS day FROM m) p', 'SELECT p.* FROM (SELECT id, made AS day FROM u) p', 'SELECT DISTINCT id, day FROM u', 'SELECT id, day FROM u ORDER BY id LIMIT 3',
        // With a time and without it.
        'SELECT id, day FROM u UNION ALL SELECT id + 10, made FROM u', 'SELECT id, made AS day FROM u UNION ALL SELECT id + 10, ts FROM m', 'SELECT id, day FROM (SELECT id, ts AS day FROM m UNION ALL SELECT id + 10, ts FROM u) p UNION ALL SELECT id + 20, day FROM u',
        'SELECT id, COALESCE(day, made) AS day FROM u', 'SELECT id, IF(id > 2, day, made) AS day FROM u', 'SELECT id, CASE WHEN id > 2 THEN ts ELSE day END AS day FROM u', 'SELECT id, GREATEST(day, made) AS day FROM u',
    ] as $query) {
        // A number with a text that is not one is another matter.
        $asText = str_contains($query, 'n AS day') || str_contains($query, 'day + 0') ? "day <= '20240105'" : "day <= '2024-01-05'";
        foreach (['day < 3000', 'day > 5', 'day = 20240105', 'day >= 240101', "day = '2024-1-5'", 'day BETWEEN 20240101 AND 20240131', $asText, 'day IN (20240105, 10)', "day = '10'"] as $condition) {
            $renamed[] = "SELECT id FROM ($query) q WHERE $condition";
            $renamed[] = 'SELECT q.id FROM (' . $query . ') q WHERE ' . str_replace('day', 'q.day', $condition) . ' AND q.id IN (SELECT id FROM m WHERE day > 5 UNION SELECT id FROM u WHERE day > 3000 UNION SELECT id + 10 FROM b)';
            $renamed[] = "WITH q AS ($query) SELECT id FROM q WHERE $condition";
            $renamed[] = "SELECT id, $condition AS c FROM ($query) q";
            $renamed[] = 'SELECT b.id FROM b JOIN (' . $query . ') q ON q.id = b.id AND ' . str_replace('day', 'q.day', $condition);
        }
    }

    // Two columns, and nothing else in the statement that needs a change.
    $columns = [];
    foreach (['day', 'made', 'tm', 'n', 'x.day', '`tm`', 'x . made', '(day)', 'DATE(made)'] as $left) {
        foreach (['day', 'made', 'tm', 'n', 'x.n', '`x` . `day`', '(n)', '0', '5', '-5', '3000', '20240105.5', 'NULL'] as $right) {
            // A time next to a date is a time of today, so the answer changes every day.
            if (preg_match('~tm\b.*(?:day|made|2024)|(?:day|made).*tm\b~', "$left $right") === 1) {
                continue;
            }
            foreach (["$left = $right", "$left != $right", "$left<>$right", "NOT $left = $right", "$left < $right", "$left IN ($right)", "$left NOT IN ($right)", "$left IN (7, $right, 20240105)", "$left NOT IN ($right, 5)", "$left BETWEEN $right AND n", "$left NOT BETWEEN 5 AND $right"] as $condition) {
                $columns[] = "SELECT id FROM x WHERE $condition";
                $columns[] = "SELECT id, $condition AS c FROM x";
                $columns[] = "SELECT id FROM x ORDER BY $condition, id";
                $columns[] = ["DELETE FROM x WHERE $condition", 'SELECT id FROM x'];
            }
        }
    }
    foreach (['20240229', "'2024-2-29'", '20240229000000', "'2024-02-29 10:00:00'", '20240105', '5', "'x'", 'NULL', '20240229100000'] as $constant) {
        foreach (['day, made', 'made, day', 'day, made, n', 'n, made, day', 'day, NULL', 'made, day, 5', "'x', day", 'DATE(made), made', 'day'] as $list) {
            foreach (["$constant IN ($list)", "$constant NOT IN ($list)", "NOT $constant IN ($list) AND id > 1", "($constant) IN ($list) IS NULL"] as $condition) {
                $columns[] = "SELECT id FROM x WHERE $condition";
                $columns[] = "SELECT id, $condition AS c FROM x";
            }
        }
    }
    foreach (['day', 'made', 'tm', 'n'] as $left) {
        foreach (['day', 'made', 'tm', 'n'] as $right) {
            $columns[] = "SELECT x.id, y.id AS o FROM x JOIN x y ON x.$left = y.$right";
            $columns[] = "SELECT x.id, y.id AS o FROM x LEFT JOIN x y ON y.$left IN (x.$right) AND y.id > x.id";
            $columns[] = "SELECT id FROM x WHERE EXISTS (SELECT 1 FROM b WHERE x.$left = x.$right)";
            $columns[] = "SELECT id, $left AS a, $right b FROM x ORDER BY a = b, id";
            $columns[] = "SELECT id, $left AS a FROM x ORDER BY a IN (5, $right) DESC, id";
            $columns[] = "SELECT MAX(id), $left IN ($right) AS c FROM x GROUP BY c ORDER BY c IN (1), 1";
        }
    }

    // The names that a query gives, in the subqueries of its HAVING and its ORDER BY.
    // Columns that two tables share with different types, and names that a statement does not give.
    $shared = [];
    [$dates, $texts, $numbers] = ['(SELECT day, id FROM u) p', "(SELECT id AS i, CONCAT(day, '') AS day, name AS w FROM u) r", '(SELECT id AS j, id * 1000 AS v FROM u) s'];
    foreach (['day = 20240105', "day = '2024-1-5'", 'day > 20240106', 'day <= 240105', 'day IN (20240105, 5)', 'day BETWEEN 3000 AND 20240105', 'day + 0 > 20240105', 'YEAR(day) = 2024', 'NOT day < 20240229'] as $condition) {
        foreach (["$dates JOIN $texts USING (day)", "$dates NATURAL JOIN $texts", "$dates LEFT JOIN $texts USING (day)", "$dates JOIN ($texts JOIN $numbers ON i = j) USING (day)", "$dates JOIN ($numbers JOIN $texts ON i = j AND day <> 'x') USING (day)", "$dates NATURAL JOIN ($texts JOIN $numbers ON i = j AND day > '1')", "($dates JOIN $numbers ON id = j) JOIN $texts USING (day)"] as $from) {
            $shared[] = "SELECT id FROM $from WHERE $condition";
            $shared[] = "SELECT id, day FROM $from HAVING $condition";
            $shared[] = "SELECT q.day FROM (SELECT p.day FROM $from) q WHERE $condition";
        }
        foreach (["$dates JOIN ($numbers JOIN $texts ON i = j) USING (day)" => 'day, id, j, v, i, w', "$dates JOIN ($texts JOIN $numbers ON i = j) USING (day)" => 'day, id, i, w, j, v', "$dates NATURAL JOIN ($texts JOIN $numbers ON i = j)" => 'day, id, i, w, j, v'] as $from => $names) {
            $shared[] = "WITH z ($names) AS (SELECT * FROM $from) SELECT id, v FROM z WHERE $condition AND v > '900' AND w <> 5";
        }
        $shared[] = "WITH z (j, v, day, id, i, w) AS (SELECT * FROM $numbers JOIN ($dates NATURAL JOIN $texts) ON id = j) SELECT id, v FROM z WHERE $condition AND v > '900' AND w <> 5";
        $shared[] = "WITH z (id, day) AS (SELECT * FROM (SELECT u.id, MAX(u.day) FROM u GROUP BY u.id) q) SELECT id FROM z WHERE $condition";
        $shared[] = 'SELECT id FROM (SELECT u.id, MAX(u.day) FROM u GROUP BY u.id) q WHERE ' . str_replace('day', 'q.`MAX(u.day)`', $condition);
        $shared[] = 'SELECT id, day AS `the.day` FROM u HAVING ' . str_replace('day', '`the.day`', $condition);
        foreach (['(u.day)', 'u.day', '`u`.`day`', '((day))'] as $written) {
            $shared[] = "SELECT q.day FROM (SELECT $written FROM u UNION SELECT u.ts FROM m u) q WHERE $condition";
            $shared[] = "SELECT q.day FROM (SELECT DISTINCT $written FROM u WHERE $condition) q WHERE $condition";
        }
    }
    foreach (['u.name', '`u`.`name`', '(u.name)', 'name'] as $written) {
        $shared[] = "SELECT q.name FROM (SELECT $written FROM u UNION SELECT m.name FROM m) q";
        $shared[] = "WITH q AS (SELECT $written FROM u UNION SELECT (m.name) FROM m) SELECT name FROM q WHERE name = 'ANA'";
        $shared[] = "SELECT q.name FROM (SELECT DISTINCT $written FROM u WHERE id > '0') q WHERE q.name LIKE 'a%'";
    }

    $given = [];
    foreach ([
        'n + 0' => ["c > '9'", 'c = 5', "c BETWEEN '5' AND '10'", "c IN ('5', 240101)"], 'day' => ['c = 20240105', 'c < 3000', 'c <= 20240229', "c IN ('2024-1-5', 20231231)"], 'made' => ['c > 20240105', "c <= '2024-01-05'", 'c = 20231231'],
        'DATE(made)' => ['c = 20240105', 'c + 1 > 20240106'], "CONCAT(name, '')" => ["c = 'ANA'", "c > 'b'"], 'name' => ["c = 'ANA'", "c IN ('bob', 'x')"], 'COALESCE(day, made) + 0' => ['c > 20240105000000', "c > '9'"],
    ] as $value => $conditions) {
        foreach ($conditions as $condition) {
            foreach (['u', '(SELECT * FROM u) q'] as $from) {
                $given[] = "SELECT id, $value AS c FROM $from HAVING EXISTS (SELECT 1 FROM b WHERE $condition)";
                $given[] = "SELECT id, $value AS c FROM $from HAVING (SELECT COUNT(*) FROM b WHERE b.id IN (SELECT id FROM b WHERE $condition)) > 0";
                $given[] = "SELECT id, $value AS c FROM $from HAVING IFNULL((SELECT MAX(id) FROM b WHERE $condition), 0) > 0 AND id > 0";
                $given[] = "SELECT id, $value AS c FROM $from HAVING NOT EXISTS ((SELECT 1 FROM b WHERE $condition) UNION (SELECT 1 FROM b WHERE c IS NULL))";
                $given[] = "SELECT id, $value AS c FROM $from ORDER BY (SELECT $condition), id";
                $given[] = "SELECT id, $value AS c FROM $from ORDER BY (SELECT COUNT(*) FROM b WHERE $condition) DESC, id";
            }
        }
    }

    // Values that are stored.
    $stored = [];
    $all = 'SELECT id, day, made, n, name, price FROM u';
    foreach (['20240105', "'2024-1-5'", "'20240105'", 'NULL', 'made', 'DATE(made)', "'2024-02-30'", '20240230', '(SELECT ts FROM m WHERE m.id = 1)', "'2024-01-05 10:20:30'"] as $value) {
        $stored[] = ["UPDATE u SET day = $value WHERE id = 3", $all];
        $stored[] = ["UPDATE u IGNORE INDEX (m) SET day = $value WHERE id = 3", $all];
        $stored[] = ["UPDATE u x SET x.day = $value WHERE x.id IN (SELECT id FROM m WHERE day > 5)", $all];
        $stored[] = ["UPDATE u SET made = $value WHERE day > 20240101", $all];
        if (!str_contains($value, 'made')) {
            $stored[] = ["INSERT INTO u (id, day, price, n) VALUES (9, $value, 1.26, '7')", $all];
            $stored[] = ["INSERT INTO u (id, day) VALUES (1, $value) ON DUPLICATE KEY UPDATE day = $value, n = n + 1", $all];
            $stored[] = ["REPLACE INTO u (id, day) VALUES (1, $value)", $all];
            $stored[] = ["INSERT INTO m (id, day) VALUES (9, $value)", 'SELECT id, day FROM m'];
        }
    }
    foreach (['INSERT INTO u (id, day) SELECT id + 10, ts FROM m WHERE ts > 3000', 'INSERT INTO u (id, day) SELECT id + 10, ts FROM m WHERE id IN (SELECT id FROM u WHERE day > 20240101)', 'UPDATE u JOIN m ON m.id = u.id SET u.day = m.ts, u.price = 1.26 WHERE m.day > 5', 'UPDATE u SET price = 1.26, n = 2.5 WHERE day < 20240105', 'UPDATE u USE INDEX (idx) SET price = 1.26, n = 2.5 WHERE day < 20240105'] as $write) {
        $stored[] = [$write, $all];
    }

    // What is stored is found again, however it is written.
    $zeros = [];
    $dates = ['20240000', '20240100', '240100', '20240000000000', '20240100102030', '240105', '20240105102030', "'2024-00-00'", "'2024-1-0'", "'20240000'", "'0000-00-00'", "'2024-01-00 10:20:30'", '20240230'];
    foreach ($dates as $written) {
        foreach ($dates as $sought) {
            $zeros[] = ["UPDATE u SET day = $written WHERE id = 3", "SELECT id, day FROM u WHERE day = $sought"];
            $zeros[] = ["INSERT INTO u (id, made) VALUES (9, $written)", "SELECT id, made FROM u WHERE made = $sought"];
        }
        $zeros[] = ["UPDATE u SET day = $written, made = $written WHERE id = 3", 'SELECT id, day, made FROM u WHERE day BETWEEN 20240000 AND 20240100 OR made > 20240000'];
    }

    // Temporary tables that hide the others, with the types swapped.
    $hidden = array_merge($tables, [
        'CREATE TEMPORARY TABLE u (id INT PRIMARY KEY AUTO_INCREMENT, day VARCHAR(20), made INT, ts DATE, n DATE, name VARCHAR(20), price DECIMAL(8,3))',
        "INSERT INTO u VALUES (1, '10', 7, '2024-01-05', '2023-12-31', 'Ana', 1.234), (2, '3', 8, '1999-06-01', '2024-01-05', 'ANA', 2), (3, '20240105', 3, NULL, '2024-02-29', 'bob', 3)",
        'CREATE TEMPORARY TABLE own (id INT PRIMARY KEY AUTO_INCREMENT, day DATE, made DATETIME, price DECIMAL(8,1), n INT)',
        "INSERT INTO own VALUES (1, '2024-01-05', '2024-01-05 10:20:30', 1.5, 5), (2, '1999-06-01', '1999-06-01 00:00:00', 2.5, 20240105)",
    ]);
    $temporary = [];
    foreach (['day > 5', "day = '20240105'", 'day = 20240105', 'ts > 3000', 'ts = 20240105', 'n >= 240101', 'made > 5', "name = 'ANA'", "day BETWEEN '1' AND '2'", 'price = 1.234'] as $condition) {
        $temporary[] = "SELECT id FROM u WHERE $condition";
        $temporary[] = 'SELECT x.id FROM u x JOIN m ON m.id = x.id WHERE x.' . $condition;
        $temporary[] = "SELECT id FROM m WHERE id IN (SELECT id FROM u WHERE $condition)";
        $temporary[] = ["UPDATE u SET price = 1.2345 WHERE $condition", 'SELECT id, price FROM u'];
        $temporary[] = ["DELETE FROM u WHERE $condition", 'SELECT id FROM u'];
    }
    foreach (['day < 3000', 'day > 3000', 'day = 20240105', 'day >= 240101', 'made > 20240105', "made >= '2024-1-5'", 'day BETWEEN 3000 AND 20240131', 'n > day'] as $condition) {
        $temporary[] = "SELECT id FROM own WHERE $condition";
        $temporary[] = 'SELECT own.id FROM own JOIN m ON m.id = own.id WHERE own.' . str_replace('> day', '> own.day', $condition) . ' AND m.day > 5';
        $temporary[] = ["DELETE FROM own WHERE $condition", 'SELECT id FROM own'];
    }
    array_push(
        $temporary,
        ["INSERT INTO u (day, price) VALUES ('20240105', 1.2345)", 'SELECT day, price, id = LAST_INSERT_ID() AS l FROM u'],
        ["INSERT INTO u (day, price) VALUES ('2024-02-31', 1.2345)", 'SELECT day, price, id = LAST_INSERT_ID() AS l FROM u'],
        ['INSERT INTO own (day, price, n) VALUES (20240105, 1.26, 2)', 'SELECT day, price, n, id = LAST_INSERT_ID() AS l FROM own'],
        ["INSERT INTO own (day, price, n) VALUES ('2024-1-5', '1.26', '2')", 'SELECT day, price, n FROM own'],
        ["INSERT INTO own (id, day) VALUES (50, '2024-01-05')", 'SELECT id, day FROM own'],
        ['UPDATE own SET day = 20240106, price = 1.26 WHERE id = 1', 'SELECT id, day, price FROM own'],
        ["INSERT INTO own (id, n) VALUES (1, 7) ON DUPLICATE KEY UPDATE n = n + 1, day = '2024-1-7'", 'SELECT day, n FROM own'],
        ['INSERT INTO own (day, n) SELECT ts, id FROM m WHERE ts > 3000', 'SELECT day, n FROM own'],
    );

    return [
        'values, strict' => ['setup' => $tables, 'statements' => $compared],
        'values, strict without NO_ZERO_IN_DATE' => ['setup' => array_merge($tables, ["SET sql_mode = 'STRICT_ALL_TABLES'"]), 'statements' => $compared],
        'values, not strict' => ['setup' => $withZeros, 'statements' => $compared],
        'times' => ['setup' => ['CREATE TABLE w (id INT PRIMARY KEY, at TIME)', "INSERT INTO w VALUES (1, '10:20:30'), (2, '00:00:03'), (3, '23:59:59'), (4, NULL), (5, '00:00:00')"], 'statements' => $times],
        'between' => ['setup' => $tables, 'statements' => $between],
        'places' => ['setup' => $tables, 'statements' => $combine($places)],
        'writes' => ['setup' => $tables, 'statements' => $combine($writes)],
        'two columns' => ['setup' => [$tables[0], $tables[3], $tables[6], 'CREATE TABLE x (id INT PRIMARY KEY, day DATE, made DATETIME, tm TIME, n BIGINT, KEY d (day), KEY m (n)) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci',
            "INSERT INTO x VALUES (1, '2024-01-05', '2024-01-05 10:20:30', '10:20:30', 20240105), (2, '2024-02-29', '2024-02-29 00:00:00', '00:00:05', 5), (3, '1999-06-01', NULL, NULL, 102030), (4, '2024-02-29', '2024-02-29 10:00:00', '10:00:00', 20240229100000), (5, NULL, '1999-06-01 08:00:00', '00:00:00', NULL)"], 'statements' => $columns],
        'around' => ['setup' => $tables, 'statements' => $around],
        'values of subqueries' => ['setup' => $tables, 'statements' => $values],
        'columns of subqueries' => ['setup' => $tables, 'statements' => $renamed],
        'names in subqueries' => ['setup' => $tables, 'statements' => $given],
        'names that two tables share' => ['setup' => $tables, 'statements' => $shared],
        'stored' => ['setup' => $tables, 'statements' => $stored],
        'stored, not strict' => ['setup' => array_merge($tables, ["SET sql_mode = ''"]), 'statements' => $zeros],
        'stored, strict without NO_ZERO_IN_DATE' => ['setup' => array_merge($tables, ["SET sql_mode = 'STRICT_ALL_TABLES'"]), 'statements' => $zeros],
        'stored, not strict without zeros' => ['setup' => array_merge($tables, ["SET sql_mode = 'NO_ZERO_IN_DATE,NO_ZERO_DATE'"]), 'statements' => $zeros],
        'temporary tables' => ['setup' => $hidden, 'statements' => $temporary],
    ];
})();
