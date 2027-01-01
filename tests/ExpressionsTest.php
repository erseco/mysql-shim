<?php

declare(strict_types=1);

namespace MysqlSqliteBridge\Tests;

use MysqlSqliteBridge\Engine;
use MysqlSqliteBridge\Expressions;
use MysqlSqliteBridge\Rewriter;
use MysqlSqliteBridge\ScannedSql;
use MysqlSqliteBridge\Schema;
use MysqlSqliteBridge\SqlScanner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The rewrites that depend on the type of a column. RewriterTest has the ones that do
 * not, and MysqlReferenceTest checks that all of them give the right rows.
 */
final class ExpressionsTest extends TestCase
{
    /** Name, MySQL type, scale and extra attributes of the columns of the tables. */
    private const TABLES = [
        'a' => [
            ['id', 'int', 0, 'auto_increment'], ['n', 'bigint', 0, ''], ['x', 'varchar', null, ''], ['lt', 'longtext', null, ''],
            ['d', 'decimal', 3, ''], ['r', 'double', null, ''], ['made', 'datetime', null, ''], ['day', 'date', null, ''],
        ],
        'Mixed' => [['Price', 'decimal', 2, ''], ['Note', 'varchar', null, '']],
        'b' => [['id', 'int', 0, ''], ['a_id', 'int', 0, ''], ['x', 'int', 0, ''], ['name', 'varchar', null, ''], ['raw', 'blob', null, '']],
        'c' => [
            ['t', 'varchar', null, ''], ['bin', 'varchar', null, ''], ['num', 'int', 0, ''],
            ['made', 'datetime', null, ''], ['day', 'date', null, ''], ['stamp', 'timestamp', null, ''],
        ],
    ];

    private static function schema(): Schema
    {
        $pdo = mysql_shim_test_pdo();
        $storage = ['int' => 'INTEGER', 'bigint' => 'INTEGER', 'decimal' => 'REAL', 'double' => 'REAL', 'blob' => 'BLOB'];
        foreach (self::TABLES as $table => $columns) {
            $definition = array_map(static fn (array $column): string => '"' . $column[0] . '" ' . ($storage[$column[1]] ?? 'TEXT') . ($column[0] === 'bin' ? ' COLLATE BINARY' : ''), $columns);
            $pdo->exec('CREATE TABLE ' . $table . " (\n" . implode(",\n", $definition) . "\n)");
        }

        return new Schema($pdo, static fn (string $table): array => self::TABLES[$table] ?? []);
    }

    private static function rewrite(string $sql, bool $roundIntegers = false): string
    {
        return Rewriter::rewrite($sql, SqlScanner::scan($sql), self::schema(), $roundIntegers);
    }

    public function testTheConnectionCollationIsLocalToSelectComparisons(): void
    {
        $schema = self::schema();
        $schema->connectionCollation = 'utf8mb4_general_ci';
        $rewrite = static fn (string $sql): string => Rewriter::rewrite($sql, SqlScanner::scan($sql), $schema);
        self::assertSame(" SELECT 'É' COLLATE mysql_general_ci = 'e' AS b", $rewrite(" SELECT 'É' = 'e' AS b"));
        self::assertSame("UPDATE a SET x = 'seen' WHERE 'É' COLLATE NOCASE = 'e'", $rewrite("UPDATE a SET x = 'seen' WHERE 'É' = 'e'"));
        self::assertSame("SELECT GREATEST('é','e') AS name", $rewrite("SELECT GREATEST('é','e') AS name"));
    }

    /** @return iterable<string, array{string, string}> */
    public static function typedProvider(): iterable
    {
        // A text column and a number.
        yield 'range of a text column' => ['SELECT 1 FROM a WHERE x > 18', 'SELECT 1 FROM a WHERE x + 0 > 18'];
        yield 'range of a text column, number first' => ['SELECT 1 FROM a WHERE 18 <= `a`.`x`', 'SELECT 1 FROM a WHERE 18 <= `a`.`x` + 0'];
        yield 'range of a numeric column' => ['SELECT 1 FROM a WHERE n > 18 AND d < 1.5', 'SELECT 1 FROM a WHERE n > 18 AND d < 1.5'];
        yield 'equality with a text column reads the numeric prefix' => ['SELECT 1 FROM a WHERE x = 18 AND x > 1', 'SELECT 1 FROM a WHERE x + 0 = 18 AND x + 0 > 1'];
        yield 'equality with a text parameter keeps the index' => ["SELECT 1 FROM a WHERE x = '18' AND x > 1", "SELECT 1 FROM a WHERE x = '18' AND x + 0 > 1"];
        yield 'a numeric list with a text column' => ['SELECT 1 FROM a WHERE x IN (5, NULL, 7)', 'SELECT 1 FROM a WHERE x + 0 IN (5, NULL, 7)'];
        yield 'equality of a text column with a computed number' => ['SELECT 1 FROM a WHERE x = n / 2', 'SELECT 1 FROM a WHERE x + 0 = n * 1.0 / 2'];
        yield 'text column between numbers' => ['SELECT 1 FROM a WHERE x BETWEEN 4 AND 30', 'SELECT 1 FROM a WHERE x + 0 BETWEEN 4 AND 30'];
        yield 'text column between a string and a number' => ["SELECT 1 FROM a WHERE x NOT BETWEEN '4' AND 30", 'SELECT 1 FROM a WHERE x + 0 NOT BETWEEN 4 AND 30'];
        yield 'text column between strings' => ["SELECT 1 FROM a WHERE x BETWEEN '4' AND '30' AND n + 1 > 2", "SELECT 1 FROM a WHERE x BETWEEN '4' AND '30' AND n + 1 > 2"];
        yield 'the table decides' => ['SELECT 1 FROM a JOIN b ON b.a_id = a.id WHERE a.x > 1 AND b.x > 1', 'SELECT 1 FROM a JOIN b ON b.a_id = a.id WHERE a.x + 0 > 1 AND b.x > 1'];
        yield 'the alias of the table' => ['SELECT 1 FROM b AS a, a AS b WHERE a.x > 1 AND b.x > 1', 'SELECT 1 FROM b AS a, a AS b WHERE a.x > 1 AND b.x + 0 > 1'];
        yield 'a name in several tables' => ['SELECT 1 FROM a, b WHERE x > 1 AND name > 2 AND n > 3', 'SELECT 1 FROM a, b WHERE x + 0 > 1 AND name + 0 > 2 AND n > 3'];
        yield 'a column nobody knows' => ['SELECT 1 FROM a WHERE nope > 1 AND c.x > 1', 'SELECT 1 FROM a WHERE nope > 1 AND c.x > 1'];
        yield 'before the table is known' => ['SELECT x > 18 FROM a', 'SELECT x + 0 > 18 AS `x > 18` FROM a'];
        yield 'another name for the column' => ['SELECT x AS k, n AS m FROM a HAVING k > 18 AND m > 18', 'SELECT x AS k, n AS m FROM a HAVING k + 0 > 18 AND m > 18'];
        yield 'the name of another column' => ['SELECT n AS x FROM a HAVING x > 18', 'SELECT n AS x FROM a HAVING (n) > 18'];
        yield 'a column of a subquery' => ['SELECT 1 FROM (SELECT x AS k, n AS m FROM a) q WHERE q.k > 18 AND q.m > 18', 'SELECT 1 FROM (SELECT x AS k, n AS m FROM a) q WHERE q.k + 0 > 18 AND q.m > 18'];
        yield 'one name for two columns' => ['SELECT 1 FROM (SELECT x AS k FROM a) p, (SELECT n AS k FROM a) q WHERE q.k > 18', 'SELECT 1 FROM (SELECT x AS k FROM a) p, (SELECT n AS k FROM a) q WHERE q.k > 18'];

        // The type of an expression comes from its columns.
        yield 'coalesce of numbers' => ["SELECT 1 FROM a WHERE COALESCE(n, 0) > '5'", 'SELECT 1 FROM a WHERE COALESCE(n, 0) > 5'];
        yield 'coalesce of strings' => ["SELECT 1 FROM a WHERE COALESCE(x, '') > '5'", "SELECT 1 FROM a WHERE COALESCE(x, '') > '5'"];
        yield 'coalesce of both' => ["SELECT 1 FROM a WHERE COALESCE(n, 'none') > '5'", "SELECT 1 FROM a WHERE CAST(COALESCE(n, 'none') AS CHAR) > '5'"];
        yield 'coalesce of both, string first' => ["SELECT 1 FROM a WHERE '5' <= IFNULL(n, x)", "SELECT 1 FROM a WHERE '5' <= CAST(IFNULL(n, x) AS CHAR)"];
        yield 'coalesce of both, equality' => ["SELECT 1 FROM a WHERE IFNULL(n, x) = '5'", "SELECT 1 FROM a WHERE IFNULL(n, x) IN ('5', 5)"];
        yield 'coalesce of both, in a list' => ["SELECT 1 FROM a WHERE IFNULL(n, x) IN ('5', 6)", "SELECT 1 FROM a WHERE IFNULL(n, x) COLLATE NOCASE IN ('5', 5, 6, '6')"];
        yield 'coalesce of both, in a range' => ["SELECT 1 FROM a WHERE IFNULL(n, x) BETWEEN '5' AND '7'", "SELECT 1 FROM a WHERE CAST(IFNULL(n, x) AS CHAR) COLLATE NOCASE BETWEEN '5' AND '7'"];
        yield 'coalesce of both, in a range of numbers' => ['SELECT 1 FROM a WHERE IFNULL(n, x) BETWEEN 5 AND 7', 'SELECT 1 FROM a WHERE IFNULL(n, x) + 0 BETWEEN 5 AND 7'];
        yield 'coalesce of both with a text column' => ['SELECT 1 FROM a WHERE IFNULL(n, x) = lt', 'SELECT 1 FROM a WHERE CAST(IFNULL(n, x) AS CHAR) = lt'];
        yield 'a text column with a coalesce of both' => ['SELECT 1 FROM a WHERE lt = IFNULL(n, x)', 'SELECT 1 FROM a WHERE lt = CAST(IFNULL(n, x) AS CHAR)'];
        yield 'coalesce of coalesces' => ["SELECT 1 FROM a WHERE IFNULL(IFNULL(n, x), 'z') > '5'", "SELECT 1 FROM a WHERE CAST(IFNULL(IFNULL(n, x), 'z') AS CHAR) > '5'"];
        yield 'if skips its condition' => ["SELECT 1 FROM a WHERE IF(x, n, 0) > '5'", 'SELECT 1 FROM a WHERE IF(x, n, 0) > 5'];
        yield 'if with a null' => ["SELECT 1 FROM a WHERE IF(x, n, NULL) > '5'", 'SELECT 1 FROM a WHERE IF(x, n, NULL) > 5'];
        yield 'case' => ["SELECT 1 FROM a WHERE CASE WHEN x THEN n ELSE r END > '5'", 'SELECT 1 FROM a WHERE CASE WHEN x THEN n ELSE r END > 5'];
        yield 'case of nobody knows what' => ["SELECT 1 FROM a WHERE CASE WHEN x THEN nope ELSE r END > '5'", "SELECT 1 FROM a WHERE mysql_compare(quote(CASE WHEN x THEN nope ELSE r END), '5') > 0"];
        yield 'max of a text column' => ["SELECT 1 FROM a HAVING MAX(x) > '5' AND MAX(n) > '5' AND MAX(x) > 5", "SELECT 1 FROM a HAVING MAX(x) > '5' AND MAX(n) > 5 AND MAX(x) + 0 > 5"];
        yield 'subquery' => ["SELECT 1 FROM b WHERE (SELECT n FROM a WHERE a.id = b.id) > '5'", 'SELECT 1 FROM b WHERE (SELECT n FROM a WHERE a.id = b.id) > 5'];
        yield 'name of an expression used before it is known' => [
            "SELECT q.k > '5' FROM (SELECT COALESCE(n, 0) AS k FROM a) q",
            "SELECT q.k > 5 AS `q.k > '5'` FROM (SELECT COALESCE(n, 0) AS k FROM a) q",
        ];

        // NULLIF compares, but a function does not convert.
        yield 'nullif of a text column and a number' => ['SELECT NULLIF(x, 0) FROM a', 'SELECT CASE WHEN x + 0 = 0 THEN NULL ELSE x END AS `NULLIF(x, 0)` FROM a'];
        yield 'nullif of a number and a string' => ["SELECT NULLIF(n, '0') FROM a", "SELECT CASE WHEN n = '0' THEN NULL ELSE n END AS `NULLIF(n, '0')` FROM a"];
        yield 'nullif of an expression and a string' => ["SELECT NULLIF(n + 1, '0') FROM a", "SELECT CASE WHEN n + 1 = 0 THEN NULL ELSE n + 1 END AS `NULLIF(n + 1, '0')` FROM a"];
        yield 'nullif of the same type' => ["SELECT NULLIF(n, 0), NULLIF(x, '') FROM a", "SELECT NULLIF(n, 0), NULLIF(x, '') FROM a"];

        // Strings that look like a date and are not one for their column.
        yield 'date in a text column' => ["SELECT 1 FROM a WHERE x = '2024-1-5'", "SELECT 1 FROM a WHERE x = CONCAT('2024', '-1-5')"];
        yield 'date in a text column, date first' => ["SELECT 1 FROM a WHERE '2024-1-5' <> a.x", "SELECT 1 FROM a WHERE CONCAT('2024', '-1-5') <> a.x"];
        yield 'date in a list' => ["SELECT 1 FROM a WHERE x IN ('x', '2024-1-5')", "SELECT 1 FROM a WHERE x IN ('x', CONCAT('2024', '-1-5'))"];
        yield 'date in a range' => ["SELECT 1 FROM a WHERE x BETWEEN '2024-1-5' AND '2024-1-6'", "SELECT 1 FROM a WHERE x BETWEEN CONCAT('2024', '-1-5') AND CONCAT('2024', '-1-6')"];
        yield 'date in a date column' => ["SELECT 1 FROM a WHERE made = '2024-1-5 1:2:3' OR day = '2024-1-5'", "SELECT 1 FROM a WHERE made = '2024-01-05 01:02:03' OR day = '2024-01-05'"];
        yield 'date in a column nobody knows' => ["SELECT 1 FROM a WHERE nope = '2024-1-5'", "SELECT 1 FROM a WHERE nope = '2024-1-5'"];
        yield 'date in the select list' => ["SELECT x = '2024-1-5' FROM a", "SELECT x = CONCAT('2024', '-1-5') AS `x = '2024-1-5'` FROM a"];

        // What is stored.
        yield 'stored date in a text column' => [
            "INSERT INTO a (x, lt, day, made) VALUES ('2024-1-5', '2024-01-01T10:00:00Z', '2024-1-5', '2024-1-5 1:2:3')",
            "INSERT INTO a (x, lt, day, made) VALUES (CONCAT('2024', '-1-5'), CONCAT('2024', '-01-01T10:00:00Z'), '2024-01-05', '2024-01-05 01:02:03')",
        ];
        yield 'stored date in an update' => ["UPDATE a SET x = '2024-1-5', day = '2024-1-5'", "UPDATE a SET x = CONCAT('2024', '-1-5'), day = '2024-01-05'"];
        yield 'stored date in an update of two tables' => ["UPDATE a JOIN b ON b.a_id = a.id SET a.x = '2024-1-5', a.day = '2024-1-5'", "UPDATE a JOIN b ON b.a_id = a.id SET a.x = CONCAT('2024', '-1-5'), a.day = '2024-01-05'"];
        yield 'decimals that fit' => ["INSERT INTO a (d) VALUES (1.5), ('2.125'), (3)", "INSERT INTO a (d) VALUES (1.5), ('2.125'), (3)"];
        yield 'decimals that do not fit' => ["INSERT INTO a (d) VALUES (1.23456), ('-2.0005'), (NULL), (DEFAULT)", "INSERT INTO a (d) VALUES (1.235), ('-2.001'), (NULL), (DEFAULT)"];
        yield 'expression in a decimal column' => ['UPDATE a SET d = d * 1.1, r = r * 1.1', 'UPDATE a SET d = ROUND(ROUND(d * 1.1, 4), 3), r = r * 1.1'];
        yield 'column in a decimal column' => ["UPDATE a SET d = r, x = '1.23456'", "UPDATE a SET d = ROUND(r, 3), x = '1.23456'"];
        yield 'text in a decimal column' => ["UPDATE a SET d = 'x', n = 1.5", "UPDATE a SET d = 'x', n = 2"];
        yield 'decimals in an integer column' => ["INSERT INTO a (n, x) VALUES ('1.7', '1.7'), (-2.5, 2.5)", "INSERT INTO a (n, x) VALUES ('2', '1.7'), (-3, '2.5')"];
        yield 'without a list of columns' => ["INSERT INTO b VALUES (1, 2.5, 3, '2024-1-5')", "INSERT INTO b VALUES (1, 3, 3, CONCAT('2024', '-1-5'))"];
        yield 'replace' => ['REPLACE INTO a (n) VALUES (1.5)', 'REPLACE INTO a (n) VALUES (2)'];
        yield 'insert from a query' => ['INSERT INTO a (id, d) SELECT id, r FROM a', 'INSERT INTO a (id, d) SELECT id, ROUND(r, 3) FROM a'];
        yield 'insert from a query with a subquery' => [
            'INSERT INTO a (d) SELECT r FROM a WHERE id IN (SELECT a_id FROM b)',
            'INSERT INTO a (d) SELECT ROUND(r, 3) FROM a WHERE id IN (SELECT a_id FROM b)',
        ];
        yield 'on duplicate key' => [
            "INSERT INTO a (id, d) VALUES (1, 2) ON DUPLICATE KEY UPDATE d = d + 0.0001, x = '2024-1-5'",
            "INSERT INTO a (id, d) VALUES (1, 2) ON DUPLICATE KEY UPDATE d = ROUND(ROUND(d + 0.0001, 4), 3), x = CONCAT('2024', '-1-5')",
        ];
        yield 'a table nobody knows' => ["INSERT INTO nope (d) VALUES (1.23456), ('2024-1-5')", "INSERT INTO nope (d) VALUES (1.23456), ('2024-1-5')"];
        yield 'a condition is not an assignment' => ['UPDATE a SET n = 1 WHERE d = 1.23456', 'UPDATE a SET n = 1 WHERE d = 1.23456'];

        // How the parts of a statement are read.
        yield 'order by an alias' => [
            "SELECT COUNT(*) AS c FROM a GROUP BY x ORDER BY c > '1', x > 1",
            'SELECT COUNT(*) AS c FROM a GROUP BY x ORDER BY c > 1, x + 0 > 1',
        ];
        yield 'group by an alias' => [
            "SELECT n + 1 AS c FROM a GROUP BY c > '1' ORDER BY 1",
            'SELECT n + 1 AS c FROM a GROUP BY c > 1 ORDER BY 1',
        ];
        yield 'straight join' => [
            'SELECT 1 FROM b STRAIGHT_JOIN a ON a.id = b.a_id WHERE a.x > 1',
            'SELECT 1 FROM b JOIN a ON a.id = b.a_id WHERE a.x + 0 > 1',
        ];
        yield 'straight join after select' => [
            "SELECT STRAIGHT_JOIN n + 1 > '5' FROM a",
            "SELECT  n + 1 > 5 AS `n + 1 > '5'` FROM a",
        ];
        yield 'left join' => [
            'SELECT 1 FROM b LEFT OUTER JOIN a ON a.id = b.a_id AND a.x > 1 WHERE a.x > 1',
            'SELECT 1 FROM b LEFT OUTER JOIN a ON a.id = b.a_id AND a.x + 0 > 1 WHERE a.x + 0 > 1',
        ];
        yield 'comma after on' => [
            'SELECT 1 FROM b JOIN b c ON c.id = b.id, a WHERE a.x > 1',
            'SELECT 1 FROM b JOIN b c ON c.id = b.id, a WHERE a.x + 0 > 1',
        ];
        yield 'index hint' => [
            'SELECT 1 FROM a use index (idx) WHERE x > 1 AND n > 1',
            'SELECT 1 FROM a use index (idx) WHERE x + 0 > 1 AND n > 1',
        ];
        yield 'index hint after an alias' => [
            'SELECT 1 FROM a t FORCE INDEX (idx) JOIN b ON b.id = t.id WHERE t.x > 1',
            'SELECT 1 FROM a t FORCE INDEX (idx) JOIN b ON b.id = t.id WHERE t.x + 0 > 1',
        ];
        yield 'alias without spaces' => [
            'SELECT 1 FROM a AS`q` WHERE `q`.x > 1',
            'SELECT 1 FROM a AS`q` WHERE `q`.x + 0 > 1',
        ];
        yield 'alias in capitals' => [
            'SELECT 1 FROM a AS Q WHERE q.X > 1 AND Q.n > 1',
            'SELECT 1 FROM a AS Q WHERE q.X + 0 > 1 AND Q.n > 1',
        ];
        yield 'cte in capitals' => [
            "WITH Q AS (SELECT COUNT(*) AS C FROM a) SELECT 1 FROM q AS z WHERE Z.c > '1'",
            'WITH Q AS (SELECT COUNT(*) AS C FROM a) SELECT 1 FROM q AS z WHERE Z.c > 1',
        ];
        yield 'cte with names' => [
            "WITH q (name, c) AS (SELECT x, COUNT(*) FROM a GROUP BY x) SELECT name FROM q WHERE c > '1' AND name > '1' AND q.name > 1",
            "WITH q (name, c) AS (SELECT x, COUNT(*) FROM a GROUP BY x) SELECT name FROM q WHERE c > 1 AND name > '1' AND q.name + 0 > 1",
        ];
        yield 'recursive cte' => [
            "WITH RECURSIVE r (n) AS (SELECT 1 UNION ALL SELECT n + 1 FROM r WHERE n < '5') SELECT n FROM r WHERE r.n > '3'",
            'WITH RECURSIVE r (n) AS (SELECT 1 UNION ALL SELECT n + 1 FROM r WHERE n < 5) SELECT n FROM r WHERE r.n > 3',
        ];
        yield 'two ctes' => [
            "WITH p AS (SELECT n + 1 AS k FROM a), q AS (SELECT x AS k2 FROM a) SELECT 1 FROM p, q WHERE p.k > '1' AND q.k2 > 1",
            'WITH p AS (SELECT n + 1 AS k FROM a), q AS (SELECT x AS k2 FROM a) SELECT 1 FROM p, q WHERE p.k > 1 AND q.k2 + 0 > 1',
        ];
        yield 'columns in capitals' => [
            "INSERT INTO a (D, X) VALUES (1.23456, '2024-1-5')",
            "INSERT INTO a (D, X) VALUES (1.235, CONCAT('2024', '-1-5'))",
        ];
        yield 'table in capitals' => [
            "INSERT INTO Mixed (Price) VALUES (1) ON DUPLICATE KEY UPDATE Mixed.Price = Mixed.Price * 1.1, NOTE = '2024-1-5'",
            "INSERT INTO Mixed (Price) VALUES (1) ON DUPLICATE KEY UPDATE Mixed.Price = ROUND(ROUND(Mixed.Price * 1.1, 3), 2), NOTE = CONCAT('2024', '-1-5')",
        ];
        yield 'update in capitals' => [
            "UPDATE Mixed SET MIXED.PRICE = price * 1.1, Note = '2024-1-5'",
            "UPDATE Mixed SET MIXED.PRICE = ROUND(ROUND(price * 1.1, 3), 2), Note = CONCAT('2024', '-1-5')",
        ];
        yield 'insert without a list in capitals' => [
            "INSERT INTO Mixed VALUES (1.005, '2024-1-5')",
            "INSERT INTO Mixed VALUES (1.01, CONCAT('2024', '-1-5'))",
        ];
        yield 'update without spaces' => [
            "UPDATE a SET d=d*1.1,x='2024-1-5'",
            "UPDATE a SET d=ROUND(ROUND(d*1.1, 4), 3),x=CONCAT('2024', '-1-5')",
        ];
        yield 'row with spaces' => [
            "INSERT INTO a ( d , x ) VALUES ( 1.23456 , '2024-1-5' ) , ( DEFAULT , DEFAULT )",
            "INSERT INTO a ( d , x ) VALUES ( 1.235 , CONCAT('2024', '-1-5') ) , ( DEFAULT , DEFAULT )",
        ];
        yield 'values of the new row' => [
            'INSERT INTO a (d) VALUES (1) ON DUPLICATE KEY UPDATE d = VALUES(d) * 1.1, x = VALUES(x), n = VALUES(n)',
            'INSERT INTO a (d) VALUES (1) ON DUPLICATE KEY UPDATE d = ROUND(VALUES(d) * 1.1, 3), x = VALUES(x), n = VALUES(n)',
        ];
        yield 'insert set' => [
            "INSERT INTO a SET d = 1.23456, x = '2024-1-5'",
            "INSERT INTO a SET d = 1.235, x = CONCAT('2024', '-1-5')",
        ];
        yield 'digits of a sum, a product and a remainder' => [
            'SELECT ROUND(d * 2.5, 3), ROUND(d * n, 1), ROUND(2 * n, 1), ROUND(d % 0.3, 1), ROUND(-d + 0.1, 1), ROUND(d - 0.125, 2) FROM a',
            'SELECT ROUND(ROUND(d * 2.5, 4), 3) AS `ROUND(d * 2.5, 3)`, ROUND(ROUND(d * n, 3), 1) AS `ROUND(d * n, 1)`, ROUND(2 * n, 1), ROUND(ROUND(MOD(d, 0.3), 3), 1) AS `ROUND(d % 0.3, 1)`, ROUND(ROUND(-d + 0.1, 3), 1) AS `ROUND(-d + 0.1, 1)`, ROUND(ROUND(d - 0.125, 3), 2) AS `ROUND(d - 0.125, 2)` FROM a',
        ];
        yield 'digits of a quotient' => [
            'SELECT ROUND(d / 3, 2), ROUND(n / 0.25, 2), ROUND(0.25 / n, 2), ROUND(n / 3, 2) FROM a',
            'SELECT ROUND(ROUND(d * 1.0 / 3, 7), 2) AS `ROUND(d / 3, 2)`, ROUND(ROUND(n * 1.0 / 0.25, 4), 2) AS `ROUND(n / 0.25, 2)`, ROUND(ROUND(0.25 / n, 6), 2) AS `ROUND(0.25 / n, 2)`, ROUND(ROUND(n * 1.0 / 3, 4), 2) AS `ROUND(n / 3, 2)` FROM a',
        ];
        yield 'digits of a cast' => [
            'SELECT ROUND(CAST(x AS DECIMAL(8,3)) + 0.1, 2), ROUND(CAST(x AS DECIMAL) + 0.1, 0), ROUND(CAST(x AS DECIMAL(9)) + 0.15, 1), ROUND(CAST(x AS DOUBLE), 1) FROM a',
            'SELECT ROUND(ROUND(ROUND(x, 3) + 0.1, 3), 2) AS `ROUND(CAST(x AS DECIMAL(8,3)) + 0.1, 2)`, ROUND(ROUND(ROUND(x, 0) + 0.1, 1), 0) AS `ROUND(CAST(x AS DECIMAL) + 0.1, 0)`, ROUND(ROUND(ROUND(x, 0) + 0.15, 2), 1) AS `ROUND(CAST(x AS DECIMAL(9)) + 0.15, 1)`, MYSQL_ROUND_DOUBLE(CAST(x AS DOUBLE), 1) AS `ROUND(CAST(x AS DOUBLE), 1)` FROM a',
        ];
        yield 'digits of what adds or counts rows' => [
            'SELECT ROUND(AVG(n), 2), ROUND(AVG(d), 2), ROUND(SUM(d), 1), ROUND(COUNT(*) + 0.15, 1), ROUND(ABS(d), 1) FROM a',
            'SELECT ROUND(ROUND(AVG(n), 4), 2) AS `ROUND(AVG(n), 2)`, ROUND(ROUND(AVG(d), 7), 2) AS `ROUND(AVG(d), 2)`, ROUND(ROUND(SUM(d), 3), 1) AS `ROUND(SUM(d), 1)`, ROUND(ROUND(COUNT(*) + 0.15, 2), 1) AS `ROUND(COUNT(*) + 0.15, 1)`, ROUND(ROUND(ABS(d), 3), 1) AS `ROUND(ABS(d), 1)` FROM a',
        ];
        yield 'digits of what chooses a value' => [
            'SELECT ROUND(IFNULL(d + 0.1, NULL), 1), ROUND(COALESCE(NULL, d + 0.1, 0), 1), ROUND(IF(n > 1, d + 0.1, 0.125), 2) FROM a',
            'SELECT ROUND(ROUND(IFNULL(d + 0.1, NULL), 3), 1) AS `ROUND(IFNULL(d + 0.1, NULL), 1)`, ROUND(ROUND(COALESCE(NULL, d + 0.1, 0), 3), 1) AS `ROUND(COALESCE(NULL, d + 0.1, 0), 1)`, ROUND(ROUND(IF(n > 1, d + 0.1, 0.125), 3), 2) AS `ROUND(IF(n > 1, d + 0.1, 0.125), 2)` FROM a',
        ];
        yield 'digits of what is already rounded' => [
            'SELECT ROUND(ROUND(d + 0.1, 5), 1), FORMAT(d + 0.1, 1) FROM a',
            'SELECT ROUND(ROUND(ROUND(ROUND(d + 0.1, 3), 5), 3), 1) AS `ROUND(ROUND(d + 0.1, 5), 1)`, FORMAT(ROUND(d + 0.1, 3), 1) AS `FORMAT(d + 0.1, 1)` FROM a',
        ];
        yield 'a decimal that is computed, compared' => [
            'SELECT 1 FROM a WHERE d + 0.1 = 0.3',
            'SELECT 1 FROM a WHERE ROUND(d + 0.1, 3) = 0.3',
        ];
        yield 'two that are computed, compared' => [
            'SELECT 1 FROM a WHERE d * 3 > n + 0.5',
            'SELECT 1 FROM a WHERE ROUND(d * 3, 3) > ROUND(n + 0.5, 1)',
        ];
        yield 'a quotient compared' => [
            'SELECT 1 FROM a WHERE n / 3 = 0.3',
            'SELECT 1 FROM a WHERE MYSQL_EXACT((n * 1.0 / 3) * 1.0) = 0.3',
        ];
        yield 'a rounded quotient compared' => [
            'SELECT 1 FROM a WHERE ROUND(n / 3) > 2',
            'SELECT 1 FROM a WHERE ROUND(ROUND(n * 1.0 / 3, 4), 0) > 2',
        ];
        yield 'a rounded quotient and more, compared' => [
            'SELECT 1 FROM a WHERE round(n / 3) + 1 > 2',
            'SELECT 1 FROM a WHERE MYSQL_EXACT((ROUND(ROUND(n * 1.0 / 3, 4), 0) + 1) * 1.0) > 2',
        ];
        yield 'an average compared' => [
            'SELECT n FROM a GROUP BY n HAVING AVG(d) > 1.5 AND avg(d) < 9 AND FLOOR(AVG(d)) = 2',
            'SELECT n FROM a GROUP BY n HAVING MYSQL_EXACT((AVG(d)) * 1.0) > 1.5 AND MYSQL_EXACT((avg(d)) * 1.0) < 9 AND FLOOR(AVG(d)) = 2',
        ];
        yield 'twelve digits' => [
            'SELECT 1 FROM a WHERE n + 0.123456789012 = 1',
            'SELECT 1 FROM a WHERE ROUND(n + 0.123456789012, 12) = 1',
        ];
        yield 'more digits than a float has' => [
            'SELECT 1 FROM a WHERE n + 0.1234567890123 = 1',
            'SELECT 1 FROM a WHERE n + 0.1234567890123 = 1',
        ];
        yield 'only a complete floating-point literal can be formatted before SQLite reads it' => [
            'SELECT CONCAT(1e-300) AS a, LENGTH((1e15)) AS b, CONCAT(r + 0e0) AS c, CONCAT(r) AS d FROM a',
            "SELECT CONCAT('1e-300') AS a, LENGTH(MYSQL_DOUBLE_TEXT((1e15), 22)) AS b, CONCAT(MYSQL_DOUBLE_TEXT(r + 0e0, 22)) AS c, CONCAT(MYSQL_DOUBLE_TEXT(r, 24)) AS d FROM a",
        ];
        yield 'a DOUBLE compared' => [
            'SELECT 1 FROM a WHERE d + 1e0 = 0.3',
            'SELECT 1 FROM a WHERE d + 1e0 = 0.3',
        ];
        yield 'a column compared as it is' => [
            'SELECT 1 FROM a WHERE d = 0.3',
            'SELECT 1 FROM a WHERE d = 0.3',
        ];
        yield 'a decimal compared with a text' => [
            'SELECT 1 FROM a WHERE d + 0.1 = x',
            'SELECT 1 FROM a WHERE d + 0.1 = x + 0',
        ];
        yield 'digits of a subquery' => [
            'SELECT q.s FROM (SELECT SUM(d) AS s, n FROM a GROUP BY n) q WHERE q.s = 0.3 AND q.s + 0.1 = 0.4',
            'SELECT q.s FROM (SELECT SUM(d) AS s, n FROM a GROUP BY n) q WHERE ROUND(q.s, 3) = 0.3 AND ROUND(q.s + 0.1, 3) = 0.4',
        ];
        yield 'an integer column gives what it holds' => [
            'UPDATE a SET n = d, d = n + 0.1',
            'UPDATE a SET n = d, d = ROUND(CAST(ROUND(d, 0) AS SIGNED) + 0.1, 3)',
        ];
        yield 'a rounded number is given' => [
            'UPDATE a SET n = 2.5, d = n',
            'UPDATE a SET n = 3, d = ROUND((3), 3)',
        ];
        yield 'a negative number is given' => [
            'UPDATE a SET n = -3, d = n',
            'UPDATE a SET n = -3, d = ROUND((-3), 3)',
        ];
        yield 'a rounded DOUBLE is given' => [
            'UPDATE a SET n = 2.5e0, d = n',
            'UPDATE a SET n = 2, d = ROUND((2), 3)',
        ];
        yield 'a text is given' => [
            "UPDATE a SET x = '5', d = x",
            "UPDATE a SET x = '5', d = ('5')",
        ];
        yield 'an integer and a qualified name' => [
            'UPDATE a SET n = n + 1, d = a.n',
            'UPDATE a SET n = n + 1, d = ROUND(CAST(ROUND(n + 1, 0) AS SIGNED), 3)',
        ];
        yield 'numbers as the column keeps them' => [
            "INSERT INTO a (d, n) VALUES (1.23, 5), (1.234, 5), (1.2345, 1.5), ('1.2345', '1.5'), ('x1.2345', 1), ('1.2345x', 1), (-1.23456, -1.5), (.12345, 1e2)",
            "INSERT INTO a (d, n) VALUES (1.23, 5), (1.234, 5), (1.235, 2), ('1.235', '2'), ('x1.2345', 1), ('1.2345x', 1), (-1.235, -2), (0.123, 100)",
        ];
        yield 'as many decimals as the column' => [
            "INSERT INTO a (d) VALUES (1.234), (1.2345), ('1.2'), ('1.2345'), (12.3e1)",
            "INSERT INTO a (d) VALUES (1.234), (1.235), ('1.2'), ('1.235'), (123.000)",
        ];
        yield 'null in capitals' => [
            'INSERT INTO a (d, n) VALUES (null, null), (default, default)',
            'INSERT INTO a (d, n) VALUES (null, null), (default, default)',
        ];
        yield 'subquery as a value' => [
            'INSERT INTO a (d) VALUES ((SELECT r FROM a LIMIT 1))',
            'INSERT INTO a (d) VALUES (ROUND((SELECT r FROM a LIMIT 1), 3))',
        ];
        yield 'insert in parentheses' => [
            'INSERT INTO a (d) (SELECT r FROM a WHERE x > 1)',
            'INSERT INTO a (d) SELECT ROUND(r, 3) FROM a WHERE x + 0 > 1',
        ];
        yield 'alias of a number' => [
            "SELECT 5 AS k, 'x' AS l, NULL AS m FROM a HAVING k > '4' AND l > '4' AND m > '4'",
            "SELECT 5 AS k, 'x' AS l, NULL AS m FROM a HAVING k > 4 AND l > '4' AND mysql_compare(quote(m), '4') > 0",
        ];
        yield 'alias as a string' => [
            "SELECT n + 1 'k', x 'l' FROM a HAVING k > '4' AND l > 4",
            "SELECT n + 1 'k', x 'l' FROM a HAVING k > 4 AND l + 0 > 4",
        ];
        yield 'alias without spaces around' => [
            "SELECT n + 1 AS`k` FROM a HAVING `k` > '4'",
            'SELECT n + 1 AS`k` FROM a HAVING `k` > 4',
        ];
        yield 'alias without as' => [
            "SELECT n + 1 k, n m FROM a HAVING k > '4' AND K < '9' AND m > '4'",
            "SELECT n + 1 k, n m FROM a HAVING k > 4 AND K < 9 AND m > '4'",
        ];
        yield 'one name, number first' => [
            'SELECT 1 FROM (SELECT n AS k FROM a) p, (SELECT x AS k FROM a) q WHERE p.k > 18',
            'SELECT 1 FROM (SELECT n AS k FROM a) p, (SELECT x AS k FROM a) q WHERE p.k > 18',
        ];
        yield 'one name, two types' => [
            "SELECT 1 FROM (SELECT n + 1 AS k FROM a) p, (SELECT CONCAT(x) AS k FROM a) q WHERE p.k > '18'",
            'SELECT 1 FROM (SELECT n + 1 AS k FROM a) p, (SELECT CONCAT(x) AS k FROM a) q WHERE p.k > 18',
        ];
        yield 'column of a subquery in capitals' => [
            "SELECT 1 FROM (SELECT n + 1 AS k FROM a) Q WHERE Q.K > '18' AND q.k < '20'",
            'SELECT 1 FROM (SELECT n + 1 AS k FROM a) Q WHERE Q.K > 18 AND q.k < 20',
        ];
        yield 'unknown column of a subquery' => [
            "SELECT 1 FROM (SELECT * FROM (SELECT z.* FROM nobody_knows z) p) q WHERE q.k > '18' AND q.k > 18 AND k > 18",
            "SELECT 1 FROM (SELECT * FROM (SELECT z.* FROM nobody_knows z) p) q WHERE mysql_compare(quote(q.k), '18') > 0 AND q.k + 0 > 18 AND k > 18",
        ];
        yield 'column of a star' => [
            "SELECT 1 FROM (SELECT y.*, 'a' AS lit FROM (SELECT a.*, n + 1 AS k FROM a) y) q WHERE q.k > '18' AND n > '5' AND q.x > 5 AND q.lit > 5 AND lt > 5",
            "SELECT 1 FROM (SELECT y.*, 'a' AS lit FROM (SELECT a.*, n + 1 AS k FROM a) y) q WHERE q.k > 18 AND n > '5' AND q.x + 0 > 5 AND q.lit + 0 > 5 AND lt + 0 > 5",
        ];
        yield 'column without an alias' => [
            "SELECT 1 FROM (SELECT COUNT(*), n + 1, CONCAT(x, 'a'), MAX(day) FROM a) q WHERE q.`COUNT(*)` > '3' AND `n + 1` = '3' AND q.`CONCAT(x, 'a')` > 3 AND q.`MAX(day)` = '2024-1-5'",
            "SELECT 1 FROM (SELECT COUNT(*), n + 1, CONCAT(x, 'a'), MAX(day) FROM a) q WHERE q.`COUNT(*)` > 3 AND `n + 1` = 3 AND q.`CONCAT(x, 'a')` + 0 > 3 AND q.`MAX(day)` = '2024-01-05'",
        ];
        yield 'query in more parentheses' => [
            "WITH p AS (((SELECT COUNT(*) AS c FROM a))) SELECT 1 FROM ((SELECT day, n + 1 AS k FROM a)) q, p WHERE q.day = 20240105 AND k > '5' AND p.c > '3'",
            "WITH p AS (((SELECT COUNT(*) AS c FROM a))) SELECT 1 FROM ((SELECT day, n + 1 AS k FROM a)) q, p WHERE q.day = '2024-01-05' AND k > 5 AND p.c > 3",
        ];
        yield 'star with the name of the database' => [
            "SELECT 1 FROM (SELECT Moodle.`A`.*, b.* FROM a, b) q WHERE q.lt > 5 AND q.name > 5 AND q.d > '5'",
            "SELECT 1 FROM (SELECT Moodle.`A`.*, b.* FROM a, b) q WHERE q.lt + 0 > 5 AND q.name + 0 > 5 AND q.d > '5'",
        ];
        yield 'the name of another column, by clause' => [
            "SELECT n AS x, x AS n FROM a WHERE x > 5 GROUP BY day HAVING x > 5 AND MAX(x) > 5 AND n > 5 ORDER BY x > 5, MAX(n) > '5', x",
            'SELECT n AS x, x AS n FROM a WHERE x + 0 > 5 GROUP BY day HAVING (n) > 5 AND MAX(x) + 0 > 5 AND (x) + 0 > 5 ORDER BY x + 0 > 5, MAX(n) > 5, x',
        ];
        yield 'the name of a column of GROUP BY' => [
            'SELECT n + 1 AS x, a.id AS id FROM a GROUP BY a.x, id HAVING x > 5 AND id > 5 AND GROUP_CONCAT(x ORDER BY x) > 5',
            'SELECT n + 1 AS x, a.id AS id FROM a GROUP BY a.x, id HAVING (a.x) + 0 > 5 AND id > 5 AND GROUP_CONCAT(x ORDER BY x) + 0 > 5',
        ];
        yield 'the name of a column of GROUP BY that two tables have' => [
            "SELECT a.id + 1 AS x, a.x AS name FROM a JOIN b ON b.id = a.id GROUP BY a.id, b.x HAVING x > '5' AND name > 5",
            "SELECT a.id + 1 AS x, a.x AS name FROM a JOIN b ON b.id = a.id GROUP BY a.id, b.x HAVING (b.x) > '5' AND (a.x) + 0 > 5",
        ];
        yield 'a binary column in one query of a union' => [
            "SELECT CONCAT(t, '') k, num, t FROM c UNION SELECT CONCAT(bin, ''), num, bin FROM c ORDER BY 1, k, 2",
            "SELECT CONCAT(t, '') COLLATE `BINARY` k, num, t COLLATE `BINARY` AS `t` FROM c UNION SELECT CONCAT(bin, ''), num, bin FROM c ORDER BY 1, k COLLATE `BINARY`, 2",
        ];
        yield 'a binary column after a star of a union' => [
            "(SELECT q.*, CONCAT(t, '') k FROM (SELECT num, day FROM c) q, c) EXCEPT (SELECT 1, 2, bin FROM c)",
            "SELECT q.*, CONCAT(t, '') COLLATE `BINARY` k FROM (SELECT num, day FROM c) q, c EXCEPT SELECT 1, 2, bin FROM c",
        ];
        yield 'a star of a subquery without repeated rows' => [
            "SELECT DISTINCT q.*, CONCAT(t, '') k FROM (SELECT t FROM c) q UNION SELECT q.*, t FROM (SELECT t FROM c) q",
            "SELECT DISTINCT q.*, CONCAT(t, '') COLLATE NOCASE k FROM (SELECT t FROM c) q UNION SELECT q.*, t FROM (SELECT t FROM c) q",
        ];
        yield 'a computed column of a subquery with a binary one' => [
            "SELECT 1 FROM (SELECT DISTINCT CONCAT(t, '') AS k FROM c) q JOIN c ON q.k = c.bin AND q.k = c.t",
            "SELECT 1 FROM (SELECT DISTINCT CONCAT(t, '') COLLATE NOCASE AS k FROM c) q JOIN c ON q.k COLLATE `BINARY` = c.bin AND q.k = c.t",
        ];
        yield 'a union that may start with the query that is not binary' => [
            'SELECT MAX(k), COUNT(DISTINCT q.k) FROM (SELECT t AS k, bin AS l FROM c UNION ALL SELECT bin, bin FROM c) q WHERE k = l AND l = k GROUP BY k, l ORDER BY k',
            'SELECT MAX(k COLLATE `BINARY`) AS `MAX(k)`, COUNT(DISTINCT q.k COLLATE `BINARY`) AS `COUNT(DISTINCT q.k)` FROM (SELECT t AS k, bin AS l FROM c UNION ALL SELECT bin, bin FROM c) q WHERE k COLLATE `BINARY` = l AND l = k GROUP BY k COLLATE `BINARY`, l ORDER BY k COLLATE `BINARY`',
        ];
        yield 'numbers and strings in a union' => [
            "SELECT 1 FROM (SELECT num AS k FROM c UNION ALL SELECT CONCAT(t, '') FROM c) q, c WHERE k = c.t AND CONCAT(k, '') = k",
            "SELECT 1 FROM (SELECT num AS k FROM c UNION ALL SELECT CONCAT(t, '') FROM c) q, c WHERE CAST(k AS CHAR) = c.t AND CONCAT(k, '') COLLATE NOCASE = CAST(k AS CHAR)",
        ];
        yield 'the repeated rows of another query are not of the union' => [
            "SELECT DISTINCT CONCAT(t, '') FROM c WHERE t IN (SELECT bin FROM c UNION ALL SELECT CONCAT(t, '') FROM c)",
            "SELECT DISTINCT CONCAT(t, '') COLLATE NOCASE AS `CONCAT(t, '')` FROM c WHERE t IN (SELECT bin FROM c UNION ALL SELECT CONCAT(t, '') FROM c)",
        ];
        foreach (['JOIN %s USING (`ID`)', 'NATURAL JOIN %s', 'NATURAL LEFT JOIN %s'] as $join) {
            $from = '(SELECT id, x AS k FROM a) p ' . sprintf($join, '(SELECT id, day, n FROM a) r');
            yield "star with a shared column: $join" => [
                "WITH q (i, k, d, m) AS (SELECT * FROM $from) SELECT 1 FROM q WHERE k > 5 AND d > 3000 AND m > '5'",
                "WITH q (i, k, d, m) AS (SELECT * FROM $from) SELECT 1 FROM q WHERE k + 0 > 5 AND (REPLACE(d, '-', '') + 0) > 3000 AND m > '5'",
            ];
        }
        foreach (["JOIN (b JOIN c ON b.name = c.t AND day <> 'x') USING (day)", "NATURAL JOIN (b JOIN c ON b.name = c.t AND day <> 'x')", 'JOIN b USING (day)', 'NATURAL LEFT JOIN b'] as $join) {
            $from = "(SELECT x, CONCAT(day, '') AS day FROM a) p $join";
            yield "a column with two types that two tables share is the one of the first: $join" => [
                "SELECT 1 FROM $from WHERE day > 5",
                str_replace("day <> 'x'", "day COLLATE NOCASE <> 'x'", "SELECT 1 FROM $from WHERE day + 0 > 5"),
            ];
        }
        yield 'a column of a union keeps its name' => [
            'SELECT c.t, (c.t), `c`.`t`, ((t)) FROM c UNION SELECT bin, bin, bin, bin FROM c',
            'SELECT c.t COLLATE `BINARY` AS `t`, (c.t) COLLATE `BINARY` AS `t`, `c`.`t` COLLATE `BINARY` AS `t`, ((t)) COLLATE `BINARY` AS `t` FROM c UNION SELECT bin, bin, bin, bin FROM c',
        ];
        yield 'the second query of a union reads the names outside' => [
            'SELECT 1 FROM a WHERE EXISTS (SELECT 1 FROM (SELECT x AS day FROM a) q WHERE day > 5 UNION (SELECT 1 FROM b WHERE day = 20240105))',
            "SELECT 1 FROM a WHERE EXISTS (SELECT 1 FROM (SELECT x AS day FROM a) q WHERE day + 0 > 5 UNION SELECT 1 FROM b WHERE day = '2024-01-05')",
        ];
        yield 'a column with two types in a union' => [
            "SELECT 1 FROM (SELECT x FROM a UNION ALL SELECT num FROM c) q WHERE x > 5 AND x > '5'",
            "SELECT 1 FROM (SELECT x FROM a UNION ALL SELECT num FROM c) q WHERE x + 0 > 5 AND CAST(x AS CHAR) > '5'",
        ];
        yield 'order of a union' => [
            "SELECT x FROM a UNION SELECT CONCAT(name, '') FROM b ORDER BY x",
            "SELECT x FROM a UNION SELECT CONCAT(name, '') COLLATE NOCASE AS `CONCAT(name, '')` FROM b ORDER BY x COLLATE NOCASE",
        ];
        yield 'a name of WITH, only in its query' => [
            'SELECT 1 FROM (WITH a AS (SELECT num AS x FROM c) SELECT x FROM a WHERE x > 5) q JOIN a ON a.x > 5 AND q.x > 5',
            'SELECT 1 FROM (WITH a AS (SELECT num AS x FROM c) SELECT x FROM a WHERE x > 5) q JOIN a ON a.x + 0 > 5 AND q.x > 5',
        ];
        yield 'index hints' => [
            'UPDATE a USE INDEX FOR ORDER BY (b, c) IGNORE KEY (mixed) SET d = 1.26666, day = 20240105 WHERE x > 5 AND id IN (1, 2)',
            "UPDATE a USE INDEX FOR ORDER BY (b, c) IGNORE KEY (mixed) SET d = 1.267, day = '2024-01-05' WHERE x + 0 > 5 AND id IN (1, 2)",
        ];
        yield 'not an index hint' => [
            'UPDATE IGNORE a SET d = 1.26666, n = (1 + 2) WHERE day = 20240105',
            "UPDATE IGNORE a SET d = 1.267, n = (1 + 2) WHERE day = '2024-01-05'",
        ];
        yield 'partitions' => [
            'SELECT 1 FROM a PARTITION (b, c) WHERE x > 5 AND day = 20240105',
            "SELECT 1 FROM a PARTITION (b, c) WHERE x + 0 > 5 AND day = '2024-01-05'",
        ];
        yield 'union without spaces' => [
            '(SELECT 1)UNION ALL(SELECT 2)',
            'SELECT 1 UNION ALL SELECT 2',
        ];
        yield 'union with spaces' => [
            '( SELECT 1 )  UNION  DISTINCT  ( SELECT 2 )',
            ' SELECT 1   UNION  DISTINCT   SELECT 2 ',
        ];
        yield 'union of queries with an end' => [
            '(SELECT id FROM a ORDER BY id LIMIT 1) UNION (SELECT id FROM b LIMIT 1) ORDER BY id',
            'SELECT * FROM (SELECT id FROM a ORDER BY id LIMIT 1) AS _q1 UNION SELECT * FROM (SELECT id FROM b LIMIT 1) AS _q2 ORDER BY id',
        ];
        yield 'union of unions' => [
            '((SELECT 1) UNION (SELECT 2)) UNION ALL (SELECT 3)',
            'SELECT * FROM (SELECT 1 UNION SELECT 2) AS _q1 UNION ALL SELECT 3',
        ];
        yield 'except and intersect' => [
            '(SELECT id FROM a) EXCEPT (SELECT id FROM b) ',
            'SELECT id FROM a EXCEPT SELECT id FROM b ',
        ];
        yield 'intersect' => [
            '(SELECT id FROM a) INTERSECT (SELECT id FROM b)',
            'SELECT id FROM a INTERSECT SELECT id FROM b',
        ];
        yield 'one query in parentheses' => [
            '(SELECT x > 1 FROM a);',
            'SELECT x + 0 > 1 AS `x > 1` FROM a;',
        ];
        yield 'one query with a limit' => [
            '(SELECT id FROM a) LIMIT 1',
            'SELECT id FROM a LIMIT 1',
        ];
        yield 'union in a subquery' => [
            "SELECT 1 FROM ((SELECT 1 AS k) UNION (SELECT 2)) q WHERE q.k > '1'",
            'SELECT 1 FROM (SELECT 1 AS k UNION SELECT 2) q WHERE q.k > 1',
        ];
        yield 'union with values around' => [
            'SELECT id FROM a UNION(SELECT 1)ORDER BY 1',
            'SELECT id FROM a UNION SELECT 1 ORDER BY 1',
        ];
        yield 'or of conditions' => [
            "SELECT 1 FROM a WHERE (n = 1 OR n = 2) = '1' AND (n IS NULL) = '0' AND (NOT n) = '1' AND (x LIKE 'a%') <> '0'",
            "SELECT 1 FROM a WHERE (n = 1 OR n = 2) = 1 AND (n IS NULL) = 0 AND (NOT n) = 1 AND (x LIKE 'a%') <> 0",
        ];
        yield 'one value in parentheses' => [
            "SELECT 1 FROM a WHERE (n + 1) = '5' AND ((x)) > 5 AND ('5') < n + 1",
            'SELECT 1 FROM a WHERE (n + 1) = 5 AND ((x)) + 0 > 5 AND 5 < n + 1',
        ];
        yield 'pipes without spaces' => [
            'SELECT 1 FROM a WHERE n||id AND n&&id',
            'SELECT 1 FROM a WHERE n OR id AND n AND id',
        ];
        yield 'pipes with spaces' => [
            'SELECT 1 FROM a WHERE n || id && n',
            'SELECT 1 FROM a WHERE n OR id AND n',
        ];
        yield 'interval' => [
            "SELECT 1 FROM a WHERE (made + INTERVAL 1 DAY) > '5' AND (made - INTERVAL n + 1 HOUR) < '5' AND x > 5",
            "SELECT 1 FROM a WHERE (made + INTERVAL 1 DAY) > '5' AND (made - INTERVAL n + 1 HOUR) < '5' AND x + 0 > 5",
        ];
        yield 'interval before more' => [
            "SELECT NOW() - INTERVAL 1 DAY, x > 5, (NOW() + INTERVAL '1' MONTH) > '5' FROM a",
            "SELECT NOW() - INTERVAL 1 DAY, x + 0 > 5 AS `x > 5`, (NOW() + INTERVAL '1' MONTH) > '5' FROM a",
        ];
        yield 'distinct aggregates' => [
            "SELECT 1 FROM a HAVING MAX(DISTINCT x) > '5' AND MAX(DISTINCT n) > '5' AND COUNT(DISTINCT x, n) > '5'",
            "SELECT 1 FROM a HAVING MAX(DISTINCT x) > '5' AND MAX(DISTINCT n) > 5 AND COUNT(DISTINCT CASE WHEN x IS NOT NULL AND n IS NOT NULL THEN CONCAT(quote(x), ',', quote(n)) END COLLATE NOCASE) > 5",
        ];
        yield 'list without spaces' => [
            "SELECT 1 FROM a WHERE n + 1 IN('5') AND n + 1 IN  ('5' , 6 , '7' )",
            'SELECT 1 FROM a WHERE n + 1 IN(5) AND n + 1 IN  (5 , 6 , 7 )',
        ];
        yield 'list of unknown' => [
            "SELECT 1 FROM a WHERE SUBSTRING(x, 1) IN ('5', 6, 'a', 1.5, -2) AND nope(x) NOT IN ('5')",
            "SELECT 1 FROM a WHERE mysql_substring(x, 1) COLLATE NOCASE IN ('5', 6, '6', 'a', 1.5, '1.5', -2, '-2') AND nope(x) COLLATE NOCASE NOT IN ('5', 5)",
        ];
        yield 'list with expressions' => [
            "SELECT 1 FROM a WHERE n + 1 IN (1 + 1, n, '5') AND x IN (n + 1, 'a')",
            "SELECT 1 FROM a WHERE n + 1 IN (1 + 1, n, 5) AND x IN (n + 1, 'a')",
        ];
        yield 'string in a list of strings' => [
            "SELECT 1 FROM a WHERE '5' IN ('5', x) AND '5' IN (lt, x)",
            "SELECT 1 FROM a WHERE ('5' IN ('5', x) OR 5 IN ('5', x)) AND ('5' IN (lt, x) OR 5 IN (lt, x))",
        ];
        yield 'string in a list with numbers' => [
            "SELECT 1 FROM a WHERE '5' IN (5, x) AND '5' NOT IN (x, 6) AND '5' IN (x, n + 1)",
            "SELECT 1 FROM a WHERE ('5' IN (5, x) OR 5 IN (5, x)) AND ('5' NOT IN (x, 6) AND 5 NOT IN (x, 6)) AND ('5' IN (x, n + 1) OR 5 IN (x, n + 1))",
        ];
        yield 'list of rows' => [
            "SELECT 1 FROM a WHERE (n, x) IN ((1, '2'), (3, '4')) AND (n + 1, x) = (1, '2')",
            "SELECT 1 FROM a WHERE (n, x) IN ((1, '2'), (3, '4')) AND (n + 1, x) = (1, '2')",
        ];
        yield 'decimal division' => [
            'SELECT 5.5 / 2, a.n / 2, n / 2.5, 10 + n * 2 / 3, n / 2 / 2, n % 2 / 3 FROM a',
            'SELECT 5.5 / 2, a.n * 1.0 / 2 AS `a.n / 2`, n * 1.0 / 2.5 AS `n / 2.5`, 10 + n * 2 * 1.0 / 3 AS `10 + n * 2 / 3`, n * 1.0 / 2 * 1.0 / 2 AS `n / 2 / 2`, n % 2 * 1.0 / 3 AS `n % 2 / 3` FROM a',
        ];
        yield 'divisions with DIV' => [
            'SELECT 10 + n * 2 DIV 3, n MOD 2 + 1, 7 DIV 2 DIV 2 FROM a',
            'SELECT 10 + mysql_div(n * 2, 3) AS `10 + n * 2 DIV 3`, n % 2 + 1 AS `n MOD 2 + 1`, mysql_div(mysql_div(7, 2), 2) AS `7 DIV 2 DIV 2` FROM a',
        ];
        yield 'bits' => [
            "SELECT n & 1 = '1', n | 1 = '1', n << 1 = '2', n >> 1 = '2' FROM a",
            "SELECT n & 1 = 1 AS `n & 1 = '1'`, n | 1 = 1 AS `n | 1 = '1'`, n << 1 = 2 AS `n << 1 = '2'`, n >> 1 = 2 AS `n >> 1 = '2'` FROM a",
        ];
        yield 'signs' => [
            "SELECT -n > '5', - 5 < '6', ~n > '5', +n = '5', - -n > '5', -'5' > '6' FROM a",
            "SELECT -n > 5 AS `-n > '5'`, - 5 < 6 AS `- 5 < '6'`, ~n > 5 AS `~n > '5'`, +n = 5 AS `+n = '5'`, - -n > 5 AS `- -n > '5'`, -'5' > 6 AS `-'5' > '6'` FROM a",
        ];
        yield 'binary' => [
            "SELECT BINARY x > 5, BINARY x = '5' FROM a",
            "SELECT BINARY x + 0 > 5 AS `BINARY x > 5`, BINARY x = '5' FROM a",
        ];
        yield 'collation' => [
            "SELECT 1 FROM a WHERE x COLLATE utf8mb4_bin > 5 AND SUBSTRING(x, 1) COLLATE utf8mb4_bin = '5'",
            "SELECT 1 FROM a WHERE x COLLATE RTRIM + 0 > 5 AND mysql_substring(x, 1) COLLATE RTRIM = '5'",
        ];
        yield 'two strings in a row' => [
            "SELECT 1 FROM a WHERE n + 1 = '1' '2' AND x = 'a' 'b' 'c'",
            "SELECT 1 FROM a WHERE n + 1 = '1' '2' + 0 AND x = 'a' 'b' 'c'",
        ];
        yield 'strings with a character set' => [
            "SELECT 1 FROM a WHERE n + 1 = _utf8mb4'5' AND x > N'5'",
            "SELECT 1 FROM a WHERE n + 1 = _utf8mb4'5' + 0 AND x > N'5'",
        ];
        yield 'string next to a word' => [
            "SELECT 1 FROM a WHERE'5'<n+1 AND n+1 BETWEEN'5'AND'7'",
            'SELECT 1 FROM a WHERE 5<n+1 AND n+1 BETWEEN 5 AND 7',
        ];
        yield 'dates' => [
            "SELECT 1 FROM a WHERE made > DATE '2024-01-05' AND made > TIMESTAMP'2024-01-05 10:00:00' AND x > 5",
            "SELECT 1 FROM a WHERE made > CONCAT('2024-01-05', ' 00:00:00') AND made > '2024-01-05 10:00:00' AND x + 0 > 5",
        ];
        yield 'substring positions and lengths' => [
            "SELECT SUBSTRING(x FROM 2 FOR 3) AS a, LEFT(x,n) AS b, MID(x,1,'2x') AS c, SUBSTRING(x,2,2.5e0) AS d FROM a",
            "SELECT mysql_substring(x, 2, 3) AS a, mysql_substring(x, 1, (n) * 1.0) AS b, mysql_substring(x, 1, mysql_signed(quote('2x'))) AS c, mysql_substring(x, 2, (MYSQL_ROUND_DOUBLE(2.5e0)) * 1.0) AS d FROM a",
        ];
        yield 'only a binary expression with a possible numeric fallback needs a cast' => [
            'SELECT LEFT(raw,1) AS b, RIGHT(IFNULL(BINARY name,123456789012),2) AS d FROM b',
            'SELECT mysql_substring_bytes(raw, 1, 1) AS b, mysql_right_bytes(CAST(IFNULL(BINARY name,123456789012) AS CHAR), 2) AS d FROM b',
        ];
        yield 'invalid slices stay for the parser' => [
            'SELECT SUBSTRING(x, 2 FROM 3),LEFT(x),SUBSTR(x,1,2,3) FROM a',
            'SELECT SUBSTRING(x, 2 FROM 3),LEFT(x),SUBSTR(x,1,2,3) FROM a',
        ];
        yield 'functions with the name of a clause' => [
            "SELECT LEFT(x, 1) > 5, RIGHT (x, 1) > 5, REPLACE(x, 'a', 'b') > 5, INSERT(x, 1, 1, 'b') > 5, MOD(n, 2) = '1' FROM a",
            "SELECT mysql_substring(x, 1, 1) + 0 > 5 AS `LEFT(x, 1) > 5`, RIGHT (x, 1) + 0 > 5 AS `RIGHT (x, 1) > 5`, REPLACE(x, 'a', 'b') + 0 > 5 AS `REPLACE(x, 'a', 'b') > 5`, INSERT(x, 1, 1, 'b') + 0 > 5 AS `INSERT(x, 1, 1, 'b') > 5`, MOD(n, 2) = 1 AS `MOD(n, 2) = '1'` FROM a",
        ];
        yield 'casts to numbers' => [
            "SELECT CAST(x AS SIGNED) > '5', cast(x as decimal(10, 2)) > '5', CONVERT(x, UNSIGNED) > '5', CAST(x AS UNSIGNED INTEGER) = '5' FROM a",
            "SELECT CAST(x AS SIGNED) > 5 AS `CAST(x AS SIGNED) > '5'`, ROUND(x, 2) > 5 AS `cast(x as decimal(10, 2)) > '5'`, CONVERT(x, UNSIGNED) > 5 AS `CONVERT(x, UNSIGNED) > '5'`, CAST(x AS UNSIGNED INTEGER) = 5 AS `CAST(x AS UNSIGNED INTEGER) = '5'` FROM a",
        ];
        yield 'casts to strings' => [
            "SELECT CAST(n AS CHAR) > 5, CAST(n AS CHAR(5)) = 5, CONVERT(x USING utf8mb4) > 5, CAST(CONCAT('REAL', x) AS CHAR) > '5' FROM a",
            "SELECT CAST(n AS CHAR) + 0 > 5 AS `CAST(n AS CHAR) > 5`, mysql_substring(CAST(n AS CHAR), 1, 5) + 0 = 5 AS `CAST(n AS CHAR(5)) = 5`, CONVERT(x USING utf8mb4) + 0 > 5 AS `CONVERT(x USING utf8mb4) > 5`, CAST(CONCAT('REAL', x) AS CHAR) > '5' FROM a",
        ];
        yield 'nullif of several types' => [
            "SELECT NULLIF(n + 1, 'a') > '5', NULLIF(CONCAT(x), 1) > 5, NULLIF(n, n) FROM a",
            "SELECT CASE WHEN n + 1 = 'a' + 0 THEN NULL ELSE n + 1 END > 5 AS `NULLIF(n + 1, 'a') > '5'`, CASE WHEN CONCAT(x) + 0 = 1 THEN NULL ELSE CONCAT(x) END + 0 > 5 AS `NULLIF(CONCAT(x), 1) > 5`, NULLIF(n, n) FROM a",
        ];
        yield 'functions of strings and numbers' => [
            "SELECT CONCAT(x, n) > 5, LENGTH(x) > '5', NOPE(x) > '5', NOPE(x) > 5, NOW() > '5' FROM a",
            "SELECT CONCAT(x, n) + 0 > 5 AS `CONCAT(x, n) > 5`, LENGTH(x) > 5 AS `LENGTH(x) > '5'`, mysql_compare(quote(NOPE(x)), '5') > 0 AS `NOPE(x) > '5'`, NOPE(x) + 0 > 5 AS `NOPE(x) > 5`, NOW() > '5' FROM a",
        ];
        yield 'window' => [
            "SELECT ROW_NUMBER() OVER (ORDER BY n + 1 > '5') > '5', SUM(n) OVER w > '5' FROM a WINDOW w AS (PARTITION BY x)",
            "SELECT ROW_NUMBER() OVER (ORDER BY n + 1 > 5) > 5 AS `ROW_NUMBER() OVER (ORDER BY n + 1 > '5') > '5'`, SUM(n) OVER w > 5 AS `SUM(n) OVER w > '5'` FROM a WINDOW w AS (PARTITION BY x)",
        ];
        yield 'null and numbers' => [
            "SELECT COALESCE(NULL, n) > '5', COALESCE(NULL, NULL) > '5', COALESCE(NULL, x) > 5, IFNULL(TRUE, 1) > '5' FROM a",
            "SELECT COALESCE(NULL, n) > 5 AS `COALESCE(NULL, n) > '5'`, mysql_compare(quote(COALESCE(NULL, NULL)), '5') > 0 AS `COALESCE(NULL, NULL) > '5'`, COALESCE(NULL, x) + 0 > 5 AS `COALESCE(NULL, x) > 5`, IFNULL(TRUE, 1) > 5 AS `IFNULL(TRUE, 1) > '5'` FROM a",
        ];
        yield 'case with a condition as subject' => [
            "SELECT CASE n > 6 AND x WHEN '1' THEN 1 WHEN 0 THEN 2 END FROM a",
            "SELECT CASE WHEN (n > 6 AND x) = 1 THEN 1 WHEN (n > 6 AND x) = 0 THEN 2 END AS `CASE n > 6 AND x WHEN '1' THEN 1 WHEN 0 THEN 2 END` FROM a",
        ];
        yield 'case with conditions as values' => [
            "SELECT CASE n + 1 WHEN '1' THEN 1 WHEN n OR id THEN 2 ELSE 3 END > '5' FROM a",
            "SELECT CASE WHEN n + 1 = 1 THEN 1 WHEN n + 1 = (n OR id) THEN 2 ELSE 3 END > 5 AS `CASE n + 1 WHEN '1' THEN 1 WHEN n OR id THEN 2 ELSE 3 END > '5'` FROM a",
        ];
        yield 'case that needs nothing' => [
            "SELECT CASE n WHEN 1 THEN 'a' WHEN 2 THEN 'b' END, CASE x WHEN 'a' THEN 1 END > '5', CASE x WHEN 'a' THEN 'b' ELSE n END > '5' FROM a",
            "SELECT CASE n WHEN 1 THEN 'a' WHEN 2 THEN 'b' END, CASE x WHEN 'a' THEN 1 END > 5 AS `CASE x WHEN 'a' THEN 1 END > '5'`, CAST(CASE x WHEN 'a' THEN 'b' ELSE n END AS CHAR) > '5' AS `CASE x WHEN 'a' THEN 'b' ELSE n END > '5'` FROM a",
        ];
        yield 'a numeric case must still compare as a number' => [
            'SELECT CASE WHEN x THEN 1.50 ELSE 2.350 END FROM a',
            'SELECT CASE WHEN x THEN 1.50 ELSE 2.350 END FROM a',
        ];
        yield 'a text choice without decimals keeps its spacing' => [
            "SELECT IFNULL(  n,  'n/a'  ) FROM a",
            "SELECT IFNULL(  n,  'n/a'  ) FROM a",
        ];
        yield 'case with spaces' => [
            "SELECT CASE  n + 1  WHEN  '5'  THEN  1  ELSE  2  END FROM a",
            "SELECT CASE  WHEN  n + 1 = 5  THEN  1  ELSE  2  END AS `CASE  n + 1  WHEN  '5'  THEN  1  ELSE  2  END` FROM a",
        ];
        yield 'case in a case' => [
            "SELECT CASE WHEN CASE WHEN n > 1 THEN 1 ELSE 0 END = '1' THEN 'a' ELSE 'b' END FROM a",
            "SELECT CASE WHEN CASE WHEN n > 1 THEN 1 ELSE 0 END = 1 THEN 'a' ELSE 'b' END AS `CASE WHEN CASE WHEN n > 1 THEN 1 ELSE 0 END = '1' THEN 'a' ELSE 'b' END` FROM a",
        ];
        yield 'range of an unknown value' => [
            "SELECT 1 FROM a WHERE SUBSTRING(x, 1) BETWEEN '4' AND '6' AND SUBSTRING(x, 1) NOT BETWEEN '4' AND '6' AND SUBSTRING(x, 1) BETWEEN 'a' AND '6' AND SUBSTRING(x, 1) BETWEEN '4' AND 'b'",
            "SELECT 1 FROM a WHERE mysql_substring(x, 1) COLLATE NOCASE BETWEEN '4' AND '6' AND mysql_substring(x, 1) COLLATE NOCASE NOT BETWEEN '4' AND '6' AND mysql_substring(x, 1) COLLATE NOCASE BETWEEN 'a' AND '6' AND mysql_substring(x, 1) COLLATE NOCASE BETWEEN '4' AND 'b'",
        ];
        yield 'range of a string' => [
            "SELECT 1 FROM a WHERE '5' BETWEEN n AND 10 AND '5' BETWEEN '1' AND x AND '5' BETWEEN 1 AND x AND 'a' BETWEEN 1 AND x",
            "SELECT 1 FROM a WHERE 5 BETWEEN n AND 10 AND '5' BETWEEN '1' AND x AND 5 BETWEEN 1 AND x + 0 AND 'a' + 0 BETWEEN 1 AND x + 0",
        ];
        yield 'range with columns' => [
            "SELECT 1 FROM a WHERE n + 1 BETWEEN x AND 100 AND n BETWEEN x AND lt AND x BETWEEN 1 AND CONCAT(x, 0) AND n + 1 BETWEEN n AND '7'",
            'SELECT 1 FROM a WHERE n + 1 BETWEEN x + 0 AND 100 AND n BETWEEN x AND lt AND x + 0 BETWEEN 1 AND CONCAT(x, 0) + 0 AND n + 1 BETWEEN n AND 7',
        ];
        yield 'range of a date' => [
            "SELECT 1 FROM a WHERE made BETWEEN '2024-1-5' AND '2024-1-6' AND lt NOT BETWEEN '2024-1-5' AND NOW()",
            "SELECT 1 FROM a WHERE made BETWEEN '2024-01-05 00:00:00' AND '2024-01-06 00:00:00' AND lt NOT BETWEEN CONCAT('2024', '-1-5') AND NOW()",
        ];
        yield 'null-safe' => [
            "SELECT n <=> '5', x <=> 5, n + 1 <=> '5', '5' <=> n + 1, SUBSTRING(x, 1) <=> '5' FROM a",
            "SELECT COALESCE(n = '5', n IS NULL AND '5' IS NULL) AS `n <=> '5'`, COALESCE(x + 0 = 5, x + 0 IS NULL AND 5 IS NULL) AS `x <=> 5`, COALESCE(n + 1 = 5, n + 1 IS NULL AND '5' IS NULL) AS `n + 1 <=> '5'`, COALESCE(5 = n + 1, '5' IS NULL AND n + 1 IS NULL) AS `'5' <=> n + 1`, COALESCE(mysql_substring(x, 1) = '5', mysql_substring(x, 1) IS NULL AND '5' IS NULL) AS `SUBSTRING(x, 1) <=> '5'` FROM a",
        ];
        yield 'negation' => [
            'SELECT !n, ! n = 1, !(n > 1), !!n, !n + 1 FROM a',
            'SELECT (NOT n) AS `!n`, (NOT n) = 1 AS `! n = 1`, (NOT (n > 1)) AS `!(n > 1)`, (NOT (NOT n)) AS `!!n`, (NOT n) + 1 AS `!n + 1` FROM a',
        ];
        yield 'several comparisons' => [
            "SELECT n + 1 > '5' = '1', 1 = n + 1 > '5' FROM a",
            "SELECT n + 1 > 5 = 1 AS `n + 1 > '5' = '1'`, 1 = n + 1 > 5 AS `1 = n + 1 > '5'` FROM a",
        ];
        yield 'quantified' => [
            'SELECT 1 FROM a WHERE n = ANY (SELECT id FROM b) AND x > ALL (SELECT x FROM b)',
            'SELECT 1 FROM a WHERE n = ANY (SELECT id FROM b) AND x > ALL (SELECT x FROM b)',
        ];
        yield 'exists' => [
            'SELECT 1 FROM a WHERE EXISTS (SELECT 1 FROM b WHERE b.id = a.id AND b.name > 5) AND NOT EXISTS (SELECT 1 FROM b)',
            'SELECT 1 FROM a WHERE EXISTS (SELECT 1 FROM b WHERE b.id = a.id AND b.name + 0 > 5) AND NOT EXISTS (SELECT 1 FROM b)',
        ];
        yield 'subquery compared with a string' => [
            "SELECT 1 FROM b WHERE (SELECT COUNT(*) FROM a) > '5' AND (SELECT x FROM a LIMIT 1) > 5 AND (SELECT n, x FROM a LIMIT 1) = (1, '2')",
            "SELECT 1 FROM b WHERE (SELECT COUNT(*) FROM a) > 5 AND (SELECT x FROM a LIMIT 1) + 0 > 5 AND (SELECT n, x FROM a LIMIT 1) = (1, '2')",
        ];
        yield 'extract' => [
            "SELECT EXTRACT(YEAR FROM made) = '2024', TRIM(LEADING 'a' FROM x) > 5, x > 5 FROM a",
            "SELECT YEAR(made) = 2024 AS `EXTRACT(YEAR FROM made) = '2024'`, TRIM(LEADING 'a' FROM x) + 0 > 5 AS `TRIM(LEADING 'a' FROM x) > 5`, x + 0 > 5 AS `x > 5` FROM a",
        ];
        yield 'text column against text expression' => [
            "SELECT 1 FROM a WHERE x > CONCAT(n, '') AND n > CONCAT(x) AND n = CONCAT(x) AND CONCAT(x) = n",
            "SELECT 1 FROM a WHERE x > CONCAT(n, '') AND n > CONCAT(x) AND n = CONCAT(x) AND CONCAT(x) = n",
        ];
        yield 'delete' => [
            "DELETE FROM a WHERE x > 5 AND n + 1 = '5'",
            'DELETE FROM a WHERE x + 0 > 5 AND n + 1 = 5',
        ];
        yield 'delete of two tables' => [
            'DELETE a FROM a JOIN b ON b.a_id = a.id WHERE a.x > 5 AND b.x > 5',
            'DELETE a FROM a JOIN b ON b.a_id = a.id WHERE a.x + 0 > 5 AND b.x > 5',
        ];
        yield 'date in a list of a table in capitals' => [
            "SELECT 1 FROM Mixed WHERE NOTE IN ('2024-1-5') AND mixed.Note = '2024-1-5' AND nope.Note = '2024-1-5'",
            "SELECT 1 FROM Mixed WHERE NOTE IN (CONCAT('2024', '-1-5')) AND mixed.Note = CONCAT('2024', '-1-5') AND nope.Note = '2024-1-5'",
        ];
        yield 'date with two tables' => [
            "SELECT 1 FROM a, b WHERE name = '2024-1-5' AND day = '2024-1-5' AND x = '2024-1-5'",
            "SELECT 1 FROM a, b WHERE name = CONCAT('2024', '-1-5') AND day = '2024-01-05' AND x = CONCAT('2024', '-1-5')",
        ];
        // The collation of what is computed, and dates.
        yield 'union of an expression' => [
            "SELECT CONCAT(t, '') FROM c UNION SELECT t FROM c",
            "SELECT CONCAT(t, '') COLLATE NOCASE AS `CONCAT(t, '')` FROM c UNION SELECT t FROM c",
        ];
        yield 'union in lower case' => [
            "SELECT t FROM c union SELECT CONCAT(t, '') k FROM c",
            "SELECT t FROM c union SELECT CONCAT(t, '') COLLATE NOCASE k FROM c",
        ];
        yield 'union of three' => [
            "SELECT CONCAT(t, '') k FROM c UNION ALL SELECT t FROM c UNION SELECT CONCAT(t, '') FROM c",
            "SELECT CONCAT(t, '') COLLATE NOCASE k FROM c UNION ALL SELECT t FROM c UNION SELECT CONCAT(t, '') COLLATE NOCASE AS `CONCAT(t, '')` FROM c",
        ];
        yield 'union with all the rows' => [
            "SELECT CONCAT(t, '') FROM c UNION ALL SELECT CONCAT(t, '') FROM c WHERE num > '1' + 1",
            "SELECT CONCAT(t, '') FROM c UNION ALL SELECT CONCAT(t, '') FROM c WHERE num > '1' + 1",
        ];
        yield 'except and intersect of a text' => [
            "SELECT CONCAT(t, '') k FROM c EXCEPT SELECT t FROM c INTERSECT SELECT CONCAT(t, 'x') k FROM c",
            "SELECT CONCAT(t, '') COLLATE NOCASE k FROM c EXCEPT SELECT t FROM c INTERSECT SELECT CONCAT(t, 'x') COLLATE NOCASE k FROM c",
        ];
        yield 'union of queries in parentheses' => [
            "(SELECT CONCAT(t, '') k FROM c) UNION (SELECT t FROM c) ORDER BY k",
            "SELECT CONCAT(t, '') COLLATE NOCASE k FROM c UNION SELECT t FROM c ORDER BY k COLLATE NOCASE",
        ];
        yield 'union of queries in parentheses with all the rows' => [
            "(SELECT CONCAT(t, '') k FROM c) UNION ALL (SELECT CONCAT(t, '') k FROM c) ORDER BY 1",
            "SELECT CONCAT(t, '') k FROM c UNION ALL SELECT CONCAT(t, '') k FROM c ORDER BY 1",
        ];
        yield 'union in a table and not outside' => [
            "SELECT CONCAT(q.k, '') k FROM (SELECT CONCAT(t, '') k FROM c UNION SELECT t FROM c) q",
            "SELECT CONCAT(q.k, '') k FROM (SELECT CONCAT(t, '') COLLATE NOCASE k FROM c UNION SELECT t FROM c) q",
        ];
        yield 'union outside and not in a table' => [
            "SELECT CONCAT(q.k, '') k FROM (SELECT CONCAT(t, '') k FROM c) q UNION SELECT t FROM c",
            "SELECT CONCAT(q.k, '') COLLATE NOCASE k FROM (SELECT CONCAT(t, '') k FROM c) q UNION SELECT t FROM c",
        ];
        yield 'union of a binary column' => [
            "SELECT CONCAT(bin, '') k FROM c UNION SELECT bin FROM c",
            "SELECT CONCAT(bin, '') COLLATE `BINARY` k FROM c UNION SELECT bin FROM c",
        ];
        yield 'union of a binary column, and a query that compares before' => [
            "SELECT bin k FROM c UNION SELECT DISTINCT CONCAT(t, '') FROM c UNION SELECT t k FROM c GROUP BY k",
            "SELECT bin k FROM c UNION SELECT DISTINCT CONCAT(t, '') COLLATE NOCASE AS `CONCAT(t, '')` FROM c UNION SELECT t k FROM c GROUP BY k",
        ];
        foreach (['SELECT DISTINCT t k FROM c', 'SELECT t k FROM c GROUP BY k', "SELECT t k FROM c HAVING k = 'x'"] as $first) {
            yield "union with a binary column after: $first" => ["$first UNION SELECT bin FROM c GROUP BY 1", "$first UNION SELECT bin FROM c GROUP BY 1"];
        }
        yield 'distinct keeps its place' => [
            "SELECT DISTINCT SQL_NO_CACHE CONCAT(t, '') k, num FROM c WHERE t IN (SELECT CONCAT(t, '') FROM c)",
            "SELECT DISTINCT CONCAT(t, '') COLLATE NOCASE k, num FROM c WHERE t IN (SELECT CONCAT(t, '') FROM c)",
        ];
        yield 'the position of a computed text' => [
            "SELECT num, CONCAT(t, '') k, 5 FROM c GROUP BY 2, 1, 3 ORDER BY 2 DESC, 1",
            "SELECT num, CONCAT(t, '') k, 5 FROM c GROUP BY 2 COLLATE NOCASE, 1, 3 ORDER BY 2 COLLATE NOCASE DESC, 1",
        ];
        yield 'window of a text' => [
            "SELECT ROW_NUMBER() OVER (PARTITION BY CONCAT(t, ''), num ORDER BY CONCAT(t, '') DESC) k, SUM(num) OVER (ORDER BY num) FROM c",
            "SELECT ROW_NUMBER() OVER (PARTITION BY CONCAT(t, '') COLLATE NOCASE, num ORDER BY CONCAT(t, '') COLLATE NOCASE DESC) k, SUM(num) OVER (ORDER BY num) FROM c",
        ];
        yield 'binary column and a computed text' => [
            "SELECT 1 FROM c WHERE bin = CONCAT(t, '') AND t = CONCAT(bin, '') AND CONCAT(bin, '') < t AND CONCAT(bin, '') = CONCAT(t, '')",
            "SELECT 1 FROM c WHERE bin = CONCAT(t, '') AND t COLLATE `BINARY` = CONCAT(bin, '') AND CONCAT(bin, '') COLLATE `BINARY` < t AND CONCAT(bin, '') = CONCAT(t, '')",
        ];
        yield 'binary column and its own values' => [
            "SELECT 1 FROM c WHERE CONCAT(bin, '') = 'a' AND CONCAT(bin, '') IN ('a', t) AND CONCAT(t, '') IN ('a', bin) AND CONCAT(t, '') BETWEEN 'a' AND bin",
            "SELECT 1 FROM c WHERE CONCAT(bin, '') = 'a' AND CONCAT(bin, '') IN ('a', t) AND CONCAT(t, '') IN ('a', bin) AND CONCAT(t, '') BETWEEN 'a' AND bin",
        ];
        yield 'binary column in a function' => [
            "SELECT CASE WHEN num THEN bin ELSE t END = t k, IF(num, t, '') = t l, (bin) = (CONCAT(t, '')) m FROM c",
            "SELECT CASE WHEN num THEN bin ELSE t END COLLATE `BINARY` = t k, IF(num, t, '') = t l, (bin) = (CONCAT(t, '')) m FROM c",
        ];
        yield 'binary column like' => [
            "SELECT 1 FROM c WHERE CONCAT(bin, '') LIKE 'a%' AND CONCAT(t, '') LIKE 'a%' AND CONCAT(bin, '') NOT LIKE 'a%' AND bin LIKE BINARY 'a%'",
            "SELECT 1 FROM c WHERE CONCAT(bin, '') LIKE BINARY 'a%' AND CONCAT(t, '') LIKE 'a%' AND CONCAT(bin, '') NOT LIKE BINARY 'a%' AND bin LIKE BINARY 'a%'",
        ];
        yield 'bytes like' => [
            "SELECT 1 FROM b WHERE raw LIKE 'a%' AND b.raw NOT LIKE name AND name LIKE raw AND raw REGEXP 'a' AND raw = name",
            "SELECT 1 FROM b WHERE CAST(raw AS CHAR) LIKE BINARY 'a%' AND CAST(b.raw AS CHAR) NOT LIKE BINARY name AND name LIKE BINARY raw AND raw REGEXP BINARY 'a' AND CAST(raw AS CHAR) COLLATE `BINARY` = name",
        ];
        yield 'the bytes of a geometry, and what is not' => [
            'SELECT 1 FROM b WHERE ST_BUFFER(raw, 1) = name AND ST_EXTERIORRING(raw) = name AND ST_SRID(raw, 0) = name AND ST_SRID(raw) = name AND ST_SRID(raw, 0, 1) = name AND X_ST_ASWKB(raw) = name AND ST_ASWKBS(raw) = name',
            // A text is never equal to bytes for SQLite. The last two are no functions of the library: only their argument is bytes.
            'SELECT 1 FROM b WHERE CAST(ST_BUFFER(raw, 1) AS CHAR) = name AND CAST(ST_EXTERIORRING(raw) AS CHAR) = name AND CAST(ST_SRID(raw, 0) AS CHAR) = name AND ST_SRID(raw) = name AND ST_SRID(raw, 0, 1) = name AND X_ST_ASWKB(raw) COLLATE `BINARY` = name AND ST_ASWKBS(raw) COLLATE `BINARY` = name',
        ];
        yield 'binary column by another name' => [
            "SELECT CONCAT(bin, '') k, CONCAT(t, '') l FROM c HAVING k = 'a' AND l = 'a'",
            "SELECT CONCAT(bin, '') k, CONCAT(t, '') l FROM c HAVING k = 'a' AND l COLLATE NOCASE = 'a'",
        ];
        yield 'collation in the statement' => [
            "SELECT 1 FROM c WHERE CONCAT(t, '') COLLATE utf8mb4_bin = t AND CONCAT(t, '') COLLATE utf8mb4_general_ci = bin AND BINARY t = CONCAT(t, '')",
            "SELECT 1 FROM c WHERE CONCAT(t, '') COLLATE RTRIM = t AND CONCAT(t, '') COLLATE mysql_general_ci = bin AND BINARY t = CONCAT(t, '')",
        ];
        yield 'binary casts count bytes and keep their own comparison' => [
            'SELECT DISTINCT BINARY t AS b, CAST(t AS BINARY) AS c, CHAR_LENGTH(t COLLATE utf8mb4_bin) AS n, CHARACTER_LENGTH(CAST(t AS BINARY)) AS m, STRCMP(t, CAST(t AS BINARY)) AS k FROM c WHERE t = BINARY bin OR t = CAST(bin AS BINARY)',
            'SELECT DISTINCT BINARY t AS b, CAST(t AS BINARY) AS c, mysql_char_length(t COLLATE RTRIM) AS n, OCTET_LENGTH(CAST(t AS BINARY)) AS m, STRCMP(t COLLATE `BINARY`, CAST(t AS BINARY)) AS k FROM c WHERE t = BINARY bin OR t = CAST(bin AS BINARY)',
        ];
        yield 'a calculated slice length is evaluated once' => [
            "SELECT LEFT(COALESCE(name,raw),GET_LOCK('slice',0)) AS b FROM b",
            "SELECT mysql_substring_bytes(CAST(COALESCE(name,raw) AS CHAR), 1, GET_LOCK('slice',0)) AS b FROM b",
        ];
        yield 'format the decimal before slicing its text' => [
            'SELECT CAST(d AS CHAR(4)) k FROM a',
            'SELECT mysql_substring(MYSQL_DECIMAL_TEXT((d) * 1.0, 3), 1, 4) k FROM a',
        ];
        yield 'numeric casts retain the scale used to count digits' => [
            'SELECT CHAR_LENGTH(CAST(d AS DEC(6,2))) AS a, CHAR_LENGTH(CAST(d AS NUMERIC(8,3))) AS b, ROUND(CAST(d AS FLOAT)) AS c, ROUND(CAST(d AS REAL)) AS d FROM a',
            'SELECT CHAR_LENGTH(MYSQL_DECIMAL_TEXT((ROUND(d, 2)) * 1.0, 2)) AS a, CHAR_LENGTH(MYSQL_DECIMAL_TEXT((ROUND(d, 3)) * 1.0, 3)) AS b, MYSQL_ROUND_DOUBLE(CAST(d AS FLOAT), 0) AS c, MYSQL_ROUND_DOUBLE(CAST(d AS REAL), 0) AS d FROM a',
        ];
        yield 'collation of a cast' => [
            "SELECT 1 FROM c WHERE CAST(t AS BINARY) = CONCAT(t, '') AND CAST(bin AS CHAR(2)) = 'a' AND CAST(t AS CHAR(2)) = 'a' AND CONVERT(bin USING utf8mb4) = t",
            "SELECT 1 FROM c WHERE CAST(t AS BINARY) = CONCAT(t, '') AND mysql_substring(CAST(bin AS CHAR), 1, 2) COLLATE NOCASE = 'a' AND mysql_substring(CAST(t AS CHAR), 1, 2) COLLATE NOCASE = 'a' AND CONVERT(bin USING utf8mb4) = t",
        ];
        yield 'texts written in other ways' => [
            "SELECT 1 FROM c WHERE x'41' = CONCAT(t, '') AND _utf8mb4'a' = CONCAT(t, '') AND N'a' = t",
            "SELECT 1 FROM c WHERE CAST(x'41' AS CHAR) = CONCAT(t, '') AND _utf8mb4'a' COLLATE NOCASE = CONCAT(t, '') AND N'a' = t",
        ];
        yield 'functions that compare' => [
            "SELECT GREATEST(t, bin) k, LEAST(t, 'a') l, FIELD(t, bin, 'a') m, STRCMP(CONCAT(t, ''), bin) n FROM c",
            "SELECT GREATEST(t COLLATE `BINARY`, bin) k, LEAST(t, 'a') l, FIELD(t COLLATE `BINARY`, bin, 'a') m, STRCMP(CONCAT(t, '') COLLATE `BINARY`, bin) n FROM c",
        ];
        yield 'minimum of a binary column' => [
            "SELECT MIN(CONCAT(bin, '')) k, MAX(CONCAT(t, '') ) l, COUNT(DISTINCT CONCAT(bin, '')) m, COUNT(DISTINCT CONCAT(t, '')) n FROM c",
            "SELECT MIN(CONCAT(bin, '')) k, MAX(CONCAT(t, '') COLLATE NOCASE) l, COUNT(DISTINCT CONCAT(bin, '')) m, COUNT(DISTINCT CONCAT(t, '') COLLATE NOCASE) n FROM c",
        ];
        yield 'columns that hold dates' => [
            'SELECT 1 FROM c WHERE day < made AND made > day AND day < stamp AND made < stamp AND day <= day AND made < num',
            "SELECT 1 FROM c WHERE CONCAT(day, ' 00:00:00') < made AND made > CONCAT(day, ' 00:00:00') AND CONCAT(day, ' 00:00:00') < stamp AND made < stamp AND day <= day AND (REPLACE(REPLACE(REPLACE(made, '-', ''), ':', ''), ' ', '') + 0) < num",
        ];
        yield 'dates that are computed' => [
            "SELECT 1 FROM c WHERE DATE(made) = '2024-1-5' AND made = DATE(stamp) AND NOW() > '2024-1-5' AND LAST_DAY(day) < 20240105 AND CAST(stamp AS DATETIME) = '2024-1-5'",
            "SELECT 1 FROM c WHERE DATE(made) = '2024-01-05' AND made = CONCAT(DATE(stamp), ' 00:00:00') AND NOW() > '2024-01-05 00:00:00' AND LAST_DAY(day) < '2024-01-05' AND stamp = '2024-01-05 00:00:00'",
        ];
        yield 'the time now, in the words that need no parentheses' => [
            'SELECT 1 FROM c WHERE made = CURRENT_DATE AND day < UTC_TIMESTAMP AND made >= utc_date AND day = LOCALTIME AND CURRENT_DATE > 20240105 AND made = `CURRENT_DATE`',
            "SELECT 1 FROM c WHERE made = CONCAT(CURRENT_DATE, ' 00:00:00') AND CONCAT(day, ' 00:00:00') < UTC_TIMESTAMP AND made >= CONCAT(utc_date, ' 00:00:00') AND CONCAT(day, ' 00:00:00') = LOCALTIME AND CURRENT_DATE > '2024-01-05' AND made = `CURRENT_DATE`",
        ];
        yield 'the time now, in its other words' => [
            'SELECT 1 FROM c WHERE day < CURRENT_TIMESTAMP AND day < LOCALTIMESTAMP AND made = UTC_DATE() AND day < SYSDATE() AND day < UTC_TIMESTAMP() AND CURRENT_TIME > 100000 AND UTC_TIME > 100000 AND CURTIME() > 100000',
            "SELECT 1 FROM c WHERE CONCAT(day, ' 00:00:00') < CURRENT_TIMESTAMP AND CONCAT(day, ' 00:00:00') < LOCALTIMESTAMP AND made = CONCAT(UTC_DATE(), ' 00:00:00') AND CONCAT(day, ' 00:00:00') < SYSDATE() AND CONCAT(day, ' 00:00:00') < UTC_TIMESTAMP() AND (REPLACE(CURRENT_TIME, ':', '') + 0) > 100000 AND (REPLACE(UTC_TIME, ':', '') + 0) > 100000 AND (REPLACE(CURTIME(), ':', '') + 0) > 100000",
        ];
        yield 'dates that move' => [
            "SELECT 1 FROM c WHERE day + INTERVAL 1 DAY = '2024-1-5' AND day - INTERVAL 1 HOUR = '2024-1-5' AND DATE_ADD(made, INTERVAL num DAY) > '2024-1-5' AND SUBDATE('2024-01-09', INTERVAL 1 MINUTE) > made AND DATE_ADD('2024-01-09', INTERVAL 1 DAY) > made",
            "SELECT 1 FROM c WHERE day + INTERVAL 1 DAY = '2024-01-05' AND day - INTERVAL 1 HOUR = '2024-01-05 00:00:00' AND DATE_ADD(made, INTERVAL num DAY) > '2024-01-05 00:00:00' AND SUBDATE('2024-01-09', INTERVAL 1 MINUTE) > made AND CONCAT(DATE_ADD('2024-01-09', INTERVAL 1 DAY), ' 00:00:00') > made",
        ];
        yield 'dates with their type' => [
            "SELECT 1 FROM c WHERE made > DATE '2024-01-05' AND TIMESTAMP  '2024-01-05 00:00:00' = CONCAT(t, '') AND TIME(made) > '10:00'",
            "SELECT 1 FROM c WHERE made > CONCAT('2024-01-05', ' 00:00:00') AND '2024-01-05 00:00:00' = CONCAT(t, '') AND TIME(made) > '10:00'",
        ];
        yield 'dates as numbers' => [
            'SELECT day + 0 k, made * 1 l, CAST(day AS SIGNED) m, made - day n, -day o FROM c WHERE day + 1 > 20240105',
            "SELECT (REPLACE(day, '-', '') + 0) + 0 k, (REPLACE(REPLACE(REPLACE(made, '-', ''), ':', ''), ' ', '') + 0) * 1 l, CAST((REPLACE(day, '-', '') + 0) AS SIGNED) m, (REPLACE(REPLACE(REPLACE(made, '-', ''), ':', ''), ' ', '') + 0) - (REPLACE(day, '-', '') + 0) n, -(REPLACE(day, '-', '') + 0) o FROM c WHERE (REPLACE(day, '-', '') + 0) + 1 > 20240105",
        ];
        yield 'casts of dates' => [
            "SELECT CAST('2024-1-5' AS DATE) k, CAST(20240105 AS DATETIME) l, CAST('x' AS DATE) m, CAST(made AS TIME) n, CAST(day AS DATE) o, CAST(t AS DATETIME) p, CONVERT(made, DATE) q FROM c",
            "SELECT '2024-01-05' k, '2024-01-05 00:00:00' l, DATE('x') m, TIME(made) n, day o, DATE_FORMAT(t, '%Y-%m-%d %H:%i:%s') p, DATE(made) q FROM c",
        ];
        yield 'casts to a number' => [
            "SELECT CAST(num AS SIGNED) k, CAST(num * 1.5 AS SIGNED INTEGER) l, CAST(t AS UNSIGNED) m, CAST('5' AS SIGNED) n, CAST(1.5 AS SIGNED) o, CAST(7 AS SIGNED) p, CAST(1e3 AS SIGNED) q, CAST(t AS DECIMAL(10, 2)) r, CAST(num AS DECIMAL) s, CAST(t AS DOUBLE) u, CAST(num > 1 AND t AS SIGNED) v FROM c",
            "SELECT CAST(num AS SIGNED) k, CAST(ROUND(num * 1.5) AS SIGNED) l, CAST(t AS UNSIGNED) m, CAST('5' AS SIGNED) n, CAST(ROUND(1.5) AS SIGNED) o, CAST(7 AS SIGNED) p, CAST(MYSQL_ROUND_DOUBLE(1e3) AS SIGNED) q, ROUND(t, 2) r, ROUND(num, 0) s, CAST(t AS DOUBLE) u, CAST(ROUND((num > 1 AND t)) AS SIGNED) v FROM c",
        ];
        yield 'more bits' => [
            'SELECT 1 | 2 & 3 k, 1 << 2 + 1 l, num ^ 2 * 3 m, (1 | 2) + 3 n, 5 - (3 | num) o, 1 & (2 | 4) p, ~num | 1 q, num | (num >> 1) & 7 r',
            'SELECT 1 | (2 & 3) k, 1 << 2 + 1 l, CAST(bitxor(CAST(num AS CHAR), CAST(2 AS CHAR)) AS SIGNED) * 3 m, (1 | 2) + 3 n, 5 - (3 | num) o, 1 & (2 | 4) p, ~num | 1 q, num | ((num >> 1) & 7) r',
        ];
        yield 'more signs' => [
            "SELECT -num k, - 5 l, +t m, -t > 5 n, -(num) o, - CONCAT(t, '1') p FROM c",
            "SELECT -num k, - 5 l, +t m, -t > 5 n, -(num) o, - CONCAT(t, '1') p FROM c",
        ];
        yield 'dates that are chosen' => [
            "SELECT 1 FROM c WHERE MAX(made) = '2024-1-5' AND COALESCE(day, NULL) = '2024-1-5' AND IF(num, day, day) = '2024-1-5' AND NULLIF(day, t) = '2024-1-5' AND GREATEST(day, made) = '2024-1-5' AND ELT(num, day) = '2024-1-5' AND IFNULL(t, day) = '2024-1-5'",
            "SELECT 1 FROM c WHERE MAX(made) = '2024-01-05 00:00:00' AND COALESCE(day, NULL) = '2024-01-05' AND IF(num, day, day) = '2024-01-05' AND NULLIF(day, t) = '2024-01-05' AND CONCAT(GREATEST(day, made), SUBSTRING(' 00:00:00', LENGTH(GREATEST(day, made)) - 9)) = '2024-01-05 00:00:00' AND ELT(num, day) COLLATE NOCASE = CONCAT('2024', '-1-5') AND IFNULL(t, day) COLLATE NOCASE = CONCAT('2024', '-1-5')",
        ];
        yield 'dates with and without a time' => [
            'SELECT 1 FROM (SELECT day AS d FROM c UNION ALL SELECT made FROM c) q WHERE d > 20240105 AND d + 0 > 5 AND d IN (20240105) AND CAST(d AS SIGNED) > 5 AND DATE_ADD(d, INTERVAL 1 HOUR) = 20240105',
            "SELECT 1 FROM (SELECT day AS d FROM c UNION ALL SELECT made FROM c) q WHERE CONCAT(d, SUBSTRING(' 00:00:00', LENGTH(d) - 9)) > '2024-01-05 00:00:00' AND (REPLACE(REPLACE(REPLACE(CONCAT(d, SUBSTRING(' 00:00:00', LENGTH(d) - 9)), '-', ''), ':', ''), ' ', '') + 0) + 0 > 5 AND CONCAT(d, SUBSTRING(' 00:00:00', LENGTH(d) - 9)) IN ('2024-01-05 00:00:00') AND CAST((REPLACE(REPLACE(REPLACE(CONCAT(d, SUBSTRING(' 00:00:00', LENGTH(d) - 9)), '-', ''), ':', ''), ' ', '') + 0) AS SIGNED) > 5 AND DATE_ADD(d, INTERVAL 1 HOUR) = '2024-01-05 00:00:00'",
        ];
        yield 'names given to a subquery of HAVING' => [
            "SELECT num + 0 AS k FROM c HAVING EXISTS (SELECT 1 FROM a WHERE k > '5' AND id IN (SELECT id FROM a WHERE k > '6')) AND EXISTS ((SELECT 1 FROM a WHERE k > '7') UNION (SELECT 1 FROM a WHERE k > '8'))",
            'SELECT num + 0 AS k FROM c HAVING EXISTS (SELECT 1 FROM a WHERE k > 5 AND id IN (SELECT id FROM a WHERE k > 6)) AND EXISTS (SELECT 1 FROM a WHERE k > 7 UNION SELECT 1 FROM a WHERE k > 8)',
        ];
        yield 'names given to a subquery of ORDER BY' => [
            "SELECT num + 0 AS k FROM c ORDER BY (SELECT k > '5'), (SELECT 1 FROM a WHERE k > '6')",
            "SELECT num + 0 AS k FROM c ORDER BY (SELECT k > 5 AS `k > '5'`), (SELECT 1 FROM a WHERE k > 6)",
        ];
        yield 'names not given to a subquery of WHERE' => [
            "SELECT num + 0 AS k FROM c WHERE EXISTS (SELECT 1 FROM a WHERE k > '5')",
            "SELECT num + 0 AS k FROM c WHERE EXISTS (SELECT 1 FROM a WHERE k > '5')",
        ];
        yield 'dates of a case' => [
            "SELECT 1 FROM c WHERE CASE WHEN num THEN day ELSE NULL END = '2024-1-5' AND CASE WHEN num THEN day ELSE t END = '2024-1-5' AND CASE num WHEN 1 THEN made END = '2024-1-5'",
            "SELECT 1 FROM c WHERE CASE WHEN num THEN day ELSE NULL END = '2024-01-05' AND CASE WHEN num THEN day ELSE t END COLLATE NOCASE = CONCAT('2024', '-1-5') AND CASE num WHEN 1 THEN made END = '2024-01-05 00:00:00'",
        ];
        yield 'dates of a query' => [
            "SELECT 1 FROM c WHERE (SELECT MAX(day) FROM c) = '2024-1-5' AND made > (SELECT day FROM c LIMIT 1) AND (SELECT t FROM c LIMIT 1) = '2024-1-5' AND (SELECT CONCAT(t, '') FROM c LIMIT 1) = '2024-1-5' AND (SELECT day FROM c UNION SELECT day FROM c) = '2024-1-5'",
            "SELECT 1 FROM c WHERE (SELECT MAX(day) FROM c) = '2024-01-05' AND made > CONCAT((SELECT day FROM c LIMIT 1), ' 00:00:00') AND (SELECT t FROM c LIMIT 1) COLLATE NOCASE = CONCAT('2024', '-1-5') AND (SELECT CONCAT(t, '') FROM c LIMIT 1) COLLATE NOCASE = CONCAT('2024', '-1-5') AND (SELECT day FROM c UNION SELECT day FROM c) = '2024-01-05'",
        ];
        yield 'a date next to a computed text' => [
            "SELECT 1 FROM c WHERE CONCAT(day, '') = '2024-1-5' AND '2024-1-5' <> LOWER(t) AND CONCAT(day, '') IN ('2024-1-5', 'a') AND CONCAT(day, '') BETWEEN '2024-1-5' AND '2024-1-6' AND own(day) = '2024-1-5'",
            "SELECT 1 FROM c WHERE CONCAT(day, '') COLLATE NOCASE = CONCAT('2024', '-1-5') AND CONCAT('2024', '-1-5') COLLATE NOCASE <> LOWER(t) AND CONCAT(day, '') COLLATE NOCASE IN (CONCAT('2024', '-1-5'), 'a') AND CONCAT(day, '') COLLATE NOCASE BETWEEN CONCAT('2024', '-1-5') AND CONCAT('2024', '-1-6') AND own(day) COLLATE NOCASE = '2024-1-5'",
        ];
    }

    /** Each one reads the previous one twice, so this only ends if every name is looked up once. */
    public function testManyQueriesThatReadTheSame(): void
    {
        $sql = 'WITH c0 AS (SELECT CONCAT(x) AS k FROM a)';
        for ($i = 1; $i <= 40; ++$i) {
            $sql .= ", c$i AS (SELECT k FROM c" . ($i - 1) . ' UNION ALL SELECT * FROM c' . ($i - 1) . ')';
        }
        self::assertSame("$sql SELECT 1 FROM c40 WHERE k + 0 > 5", self::rewrite("$sql SELECT 1 FROM c40 WHERE k > 5"));
    }

    /** Each query changes the place of every column, so that each name depends on all the others. */
    public function testARecursiveQueryThatMovesItsColumns(): void
    {
        $columns = static fn (int $first): string => implode(', ', array_map(static fn (int $i): string => 'c' . (($i + $first) % 20), range(0, 19)));
        $sql = "WITH RECURSIVE t ({$columns(0)}) AS (SELECT " . implode(', ', range(1, 20));
        foreach ([1, 2, 3] as $first) {
            $sql .= " UNION ALL SELECT {$columns($first)} FROM t";
        }
        self::assertSame("$sql) SELECT c0 FROM t WHERE c0 > 3 AND c1 > 3", self::rewrite("$sql) SELECT c0 FROM t WHERE c0 > '3' AND c1 > '3'"));
    }

    #[DataProvider('typedProvider')]
    public function testUsesTheTypesOfTheColumns(string $sql, string $expected): void
    {
        self::assertSame($expected, self::rewrite($sql));
    }

    public function testNoTokensLeaveNothingToRewrite(): void
    {
        $literals = [];
        self::assertSame('', Expressions::rewrite('', $literals));
    }

    public function testOnlyACompleteLiteralCanSkipTheOperators(): void
    {
        // Both paths produce the same SQL. Check the cursor too, without a timing assertion.
        $read = \Closure::bind(static function (string $sql): array {
            $literals = [];
            $pass = new Expressions($sql, $literals, null, false, []);

            return [$pass->listedValue()['text'] ?? null, $pass->at];
        }, null, Expressions::class);
        self::assertNotNull($read);
        foreach (["\x003\x00", '12.30', '2.5e0', 'NuLl'] as $literal) {
            foreach ([',', ')'] as $end) {
                self::assertSame([$literal, 1], $read($literal . $end));
            }
        }
        foreach (['', '12.30', 'n,', '?,', '(),', '2+3,', 'NULL IS NULL,', "\x000\x00\x001\x00,"] as $expression) {
            self::assertSame([null, 0], $read($expression));
        }
    }

    public function testOnlyQuotedFractionsBoundForFloatingPointColumnsCanSkipRounding(): void
    {
        $engine = Engine::open(':memory:', ['translator' => MYSQL_SHIM_TRANSLATOR]);
        $engine->query('CREATE TABLE a (id INT, x VARCHAR(10), r DOUBLE, f FLOAT, d DECIMAL(8,3), day DATE)');
        $schema = new Schema($engine->pdo(), static fn (string $table): array => []);
        $insert = "INSERT INTO `a` (`id`, x, `R`) VALUES ('1', 'A', '-.125'), ('2', 'B', '2E-3');";
        $scan = SqlScanner::scan($insert);
        self::assertFalse(Rewriter::hasExpressions($scan, $schema));
        self::assertSame(self::numbered($scan), self::expressions($scan, $schema));
        self::assertFalse(Rewriter::hasExpressions(SqlScanner::scan(strtolower(str_replace('`R`', 'f', $insert))), $schema));
        self::assertTrue(Rewriter::hasExpressions($scan));
        self::assertNull(Rewriter::shape($scan));

        foreach ([
            str_replace("'2'", "'2.5'", $insert),
            str_replace('`R`', 'd', $insert),
            str_replace('x,', 'day,', $insert),
            str_replace("'2E-3'", "'2024-01-05'", $insert),
            str_replace("'2E-3'", "ROUND('2E-3')", $insert),
            str_replace("'B', ", '', $insert),
            str_replace('x, ', '', $insert),
            str_replace("'A'", '?', $insert),
            str_replace('`a`', 'missing', $insert),
            $insert . $insert,
        ] as $sql) {
            self::assertTrue(Rewriter::hasExpressions(SqlScanner::scan($sql), $schema), $sql);
        }
        self::assertSame("INSERT INTO a (r, n) VALUES ('1.2','2'),('5.8','-4')", self::rewrite("INSERT INTO a (r, n) VALUES ('1.2','2'),('5.8','-3.5')"));
    }

    public function testStoredLiteralsKeepScaleTypesAndAssignmentOrder(): void
    {
        self::assertSame(
            "INSERT INTO Mixed (Price, Note) VALUES ('-1.26', NULL), (20.00, '20%'), (ROUND(ROUND(19.995 + 1, 3), 2), 'A' 'B')",
            self::rewrite("INSERT INTO Mixed (Price, Note) VALUES ('-1.255', NULL), (19.995, '20%'), (19.995 + 1, 'A' 'B')"),
        );
        self::assertSame(
            "UPDATE a SET d='3.142', n = 2, x = NULL, r = (2) + ('3.142') WHERE n = 4",
            self::rewrite("UPDATE a SET d='3.14159', n = 2.5e0, x = NULL, r = n + d WHERE n = 4"),
        );
        self::assertSame(
            "INSERT INTO a (n, made, x, d) VALUES (2,'2026-03-05 00:00:00',x'00FF','-11.000')",
            self::rewrite("INSERT INTO a (n, made, x, d) VALUES (2.5e0,'2026-03-05',x'00FF','-10.9999')"),
        );
    }

    public function testRoundsExpressionsInIntegerColumnsOnlyWhenAsked(): void
    {
        $sql = "UPDATE a SET x = n * 1.3, n = n * 1.3, d = 1, id = '5' WHERE n * 1.3 > 2";

        self::assertSame("UPDATE a SET x = MYSQL_DECIMAL_TEXT((n * 1.3) * 1.0, 1), n = n * 1.3, d = 1, id = '5' WHERE ROUND(n * 1.3, 1) > 2", self::rewrite($sql));
        self::assertSame("UPDATE a SET x = MYSQL_DECIMAL_TEXT((n * 1.3) * 1.0, 1), n = ROUND(ROUND(n * 1.3, 1), 0), d = 1, id = '5' WHERE ROUND(n * 1.3, 1) > 2", self::rewrite($sql, true));
        // Without anything else to rewrite.
        self::assertSame('UPDATE a SET n = ROUND(r, 0)', self::rewrite('UPDATE a SET n = r', true));
        self::assertSame('UPDATE a SET n = r /*!40000 */', self::rewrite('UPDATE a SET n = r /*!40000 */', true));
    }

    /** @return iterable<string, array{string}> */
    public static function statementProvider(): iterable
    {
        foreach (['rewritten' => RewriterTest::rewriteProvider(), 'untouched' => RewriterTest::untouchedProvider(), 'typed' => self::typedProvider()] as $group => $statements) {
            foreach ($statements as $name => [$sql]) {
                yield $group . ': ' . $name => [$sql];
            }
        }
        $cases = require __DIR__ . '/reference/cases.php';
        foreach ([...$cases['queries'], ...array_column($cases['writes'], 0)] as $sql) {
            yield $sql => [$sql];
        }
    }

    public function testGroupingUsesAKeyOnlyWithAnIncompatibleStorageOrder(): void
    {
        foreach ([false, true] as $mysql) {
            $db = Engine::open(':memory:', ['translator' => MYSQL_SHIM_TRANSLATOR, 'mysql_collations' => $mysql]);
            $db->query('CREATE TABLE labels (label VARCHAR(20) COLLATE utf8mb4_unicode_ci, KEY ix (label))');
            $schema = new Schema($db->pdo(), static fn (): array => []);
            $key = $mysql ? 'label COLLATE mysql_unicode_ci' : 'mysql_group_key(label, 224)';
            self::assertSame("SELECT label FROM labels GROUP BY $key", self::expressions(SqlScanner::scan('SELECT label FROM labels GROUP BY label'), $schema));
            self::assertSame("SELECT COUNT(DISTINCT $key) AS n FROM labels", self::expressions(SqlScanner::scan('SELECT COUNT(DISTINCT label) AS n FROM labels'), $schema));
            self::assertSame('SELECT DISTINCT label COLLATE mysql_unicode_ci AS `label` FROM labels', self::expressions(SqlScanner::scan('SELECT DISTINCT label FROM labels'), $schema));
            self::assertSame('SELECT label FROM labels ORDER BY label', self::expressions(SqlScanner::scan('SELECT label FROM labels ORDER BY label'), $schema));
        }
    }

    public function testOnlyReadingNeedsTheComparatorOfAnExpression(): void
    {
        $engine = Engine::open(':memory:', ['translator' => MYSQL_SHIM_TRANSLATOR]);
        $engine->query('CREATE TABLE a (x VARCHAR(8), n INT)');
        $schema = new Schema($engine->pdo(), static fn (string $table): array => []);
        $scan = SqlScanner::scan('  SeLeCt x AS name FROM a GROUP BY x COLLATE utf8mb4_unicode_ci');
        self::assertTrue(Rewriter::hasExpressions($scan, $schema));
        self::assertFalse(Rewriter::hasExpressions($scan));
        self::assertFalse(Rewriter::hasExpressions(SqlScanner::scan('DELETE FROM a WHERE x COLLATE utf8mb4_unicode_ci IS NULL'), $schema));
        self::assertTrue(Rewriter::hasExpressions(SqlScanner::scan('SELECT x FROM a GROUP BY x'), $schema));
        self::assertTrue(Rewriter::hasExpressions(SqlScanner::scan('SELECT DISTINCT x FROM a'), $schema));
        self::assertFalse(Rewriter::hasExpressions(SqlScanner::scan('SELECT n FROM a GROUP BY n'), $schema));
        $sql = 'SELECT x FROM a ORDER BY x COLLATE utf8mb4_spanish_ci';
        self::assertSame($sql, self::rewrite($sql));
    }

    /** A date and any other value, in any order and place, so that the answer does not depend on the rest of the statement. */
    public function testTheQuickTestSeesEveryComparisonOfADate(): void
    {
        $engine = Engine::open(':memory:', ['translator' => MYSQL_SHIM_TRANSLATOR]);
        $engine->query('CREATE TABLE t (id INT, `the day` DATE, made DATETIME, at TIME, n INT, s TEXT)');
        $schema = new Schema($engine->pdo(), static fn (string $table): array => []);
        $dates = ['`the day`', 't.made', 'at', 't . made', '`t` . `the day`', '(made)', 'DATE(made)', 'NOW()', 'CURRENT_DATE', 'utc_timestamp', 'CURRENT_TIME', 'LOCALTIME'];
        $others = ['n', 't.n', '`n`', '(n)', 's', 'id', '0', '5', '-5', '1.5', '20240105', "'5'", "'2024-1-5'", 'NULL', 'TRUE', 'n + 1', ...$dates];
        $wrong = [];
        foreach ($dates as $date) {
            foreach ($others as $other) {
                foreach ([[$date, $other], [$other, $date]] as [$a, $b]) {
                    foreach (["$a = $b", "$a=$b", "$a != $b", "$a<>$b", "$a < $b", "$a <=> $b", "$a IN ($b)", "$a NOT IN(7, $b)", "$a IN ($b, 'x')", "$a BETWEEN $b AND 9", "$a NOT BETWEEN 'a' AND $b"] as $condition) {
                        foreach (["SELECT s FROM t WHERE $condition", "DELETE FROM t WHERE id > 1 AND $condition", "SELECT s FROM t ORDER BY $condition", 'SELECT `the day` AS d, n AS k FROM t ORDER BY ' . str_replace(['`the day`', 't.n'], ['d', 'k'], $condition)] as $sql) {
                            $scan = SqlScanner::scan($sql);
                            if (!Rewriter::hasExpressions($scan, $schema) && self::numbered($scan) !== self::expressions($scan, $schema)) {
                                $wrong[] = $sql;
                            }
                        }
                    }
                }
            }
        }
        self::assertSame([], $wrong);

        // It has to say no to a search without dates, which is most of them.
        foreach (['SELECT made FROM t WHERE id = 5 ORDER BY made', "SELECT * FROM t JOIN t u ON t.id = u.n WHERE t.s = 'x' AND u.id IN (1, 2)", 'SELECT `the day` FROM t WHERE n IN (id, 5) AND s IS NULL'] as $sql) {
            self::assertFalse(Rewriter::hasExpressions(SqlScanner::scan($sql), $schema), $sql);
        }
    }

    public function testTheQuickTestOnlyConsidersCollationsOfPossibleJoinAndGroupKeys(): void
    {
        $engine = Engine::open(':memory:', ['translator' => MYSQL_SHIM_TRANSLATOR]);
        $schema = new Schema($engine->pdo(), static fn (string $table): array => []);
        self::assertTrue($schema->needsCollation(['a'], ['id'], true));

        $engine->query('CREATE TABLE a (id INT, title TEXT, n INT) DEFAULT CHARSET=utf8mb4');
        $engine->query('CREATE TABLE b (id INT, title TEXT, code TEXT COLLATE utf8mb4_bin) DEFAULT CHARSET=utf8mb4');
        $engine->query('CREATE TABLE keys1 (id VARCHAR(30) COLLATE utf8mb4_bin, oldname TEXT CHARACTER SET latin1)');
        foreach ([
            'SELECT a.title FROM a GROUP BY a.id' => false,
            'SELECT b.title FROM b GROUP BY B.ID ORDER BY b.title' => false,
            'SELECT a.title FROM a group by a.id' => false,
            'SELECT a.title FROM a GROUP BY a.TITLE' => true,
            'SELECT a.title FROM a GROUP BY a.id, a.title' => true,
            'SELECT DISTINCT a.title FROM a GROUP BY a.id' => true,
            'SELECT a.title AS id FROM a GROUP BY id' => true,
            'SELECT * FROM a JOIN b ON a.id = b.id' => false,
            'SELECT b.code FROM a JOIN b ON a.title = b.title' => false,
            'SELECT * FROM a JOIN b ON b.code = a.n' => false,
            'SELECT * FROM a JOIN b ON a.n = b.code' => false,
            'SELECT * FROM a JOIN b ON a.title = b.code' => true,
            'SELECT * FROM a JOIN keys1 k ON k.id = a.title' => true,
            'SELECT * FROM a JOIN keys1 k ON a.title = k.oldname' => true,
            'SELECT * FROM a WHERE title IN (SELECT oldname FROM keys1)' => true,
            'SELECT a.title FROM a WHERE a.id = 7' => false,
            '  select a.id FROM a WHERE title = 7' => true,
            "SELECT a.id FROM a WHERE title = '7'" => false,
            'SELECT * FROM keys1 WHERE id IN (NULL, 5)' => true,
            'SELECT title FROM a WHERE id IN (1, 2)' => false,
            'SELECT id FROM a WHERE title != -2' => true,
            'SELECT a.id FROM a WHERE title NOT IN (5, 6)' => true,
            'DELETE FROM a WHERE title = 7' => false,
        ] as $sql => $expected) {
            self::assertSame($expected, Rewriter::hasExpressions(SqlScanner::scan($sql), $schema), $sql);
        }
    }

    /** The same with the columns whose type counts, next to the ones whose type does not. */
    public function testTheQuickTestKnowsWhichColumnsMatter(): void
    {
        $engine = Engine::open(':memory:', ['translator' => MYSQL_SHIM_TRANSLATOR]);
        $engine->query('CREATE TABLE t (id INT, n INT, d DECIMAL(8, 2), s VARCHAR(9), `a text` TEXT, b VARCHAR(9) COLLATE utf8mb4_bin, made DATETIME, h VARBINARY(9))');
        $schema = new Schema($engine->pdo(), static fn (string $table): array => []);
        $columns = ['n', 't.d', 's', '`a text`', 't . s', 'b', '`t`.`b`', 'made', 'h', '(s)', '(b)', 'LOWER(b)', "CONCAT(s, 'x')", 'COALESCE(b, s)', 'q.s',
            'BINARY s', "BINARY 'A'", "x'41'", "_binary'A'", "_utf8mb4 'A'", "'A'", 's COLLATE utf8mb4_bin'];
        $conditions = ['%s > 5', '%s<5', '%s <> 5', '%s >= -5', '%s <= .5', '%s BETWEEN 1 AND 5', '%s NOT BETWEEN n AND 5', '%s = 5', '%s IN (1, 5)', "%s > '5'", '%s < n', 'n > %s', '%s < made', '%s > 20240105',
            "n > 5 AND %s = 'x'", "s LIKE 'a' AND 'x' = %s", "%s = _binary'x'", "b'1' = %s", 's LIKE %s', 's not rlike %s',
            "%s LIKE 'a%%'", "%s NOT LIKE 'a%%'", "%s\nLIKE 'a'", "%s REGEXP 'a'", '%s NOT RLIKE s', "'a' LIKE %s", '%s IS NULL'];
        $queries = ['SELECT id FROM t WHERE %s', "SELECT id FROM t WHERE n = 1 AND (%s OR s = 'x')", 'DELETE FROM t WHERE %s', 'UPDATE t SET n = 1 WHERE %s', 'SELECT t.id FROM t JOIN t q ON %s',
            'SELECT COUNT(*) FROM (SELECT id FROM t WHERE %s) x', 'SELECT COUNT(*) AS k FROM (SELECT n FROM t GROUP BY n) x', 'SELECT q.id FROM (SELECT b AS s, id FROM t) q WHERE %s', 'SELECT id FROM t WHERE id IN (SELECT n FROM t WHERE %s)'];
        $wrong = [];
        $passes = $total = 0;
        foreach ($queries as $query) {
            foreach ($conditions as $condition) {
                foreach ($columns as $column) {
                    $scan = SqlScanner::scan($sql = sprintf($query, sprintf($condition, $column)));
                    ++$total;
                    if (Rewriter::hasExpressions($scan, $schema)) {
                        ++$passes;
                    } elseif (self::numbered($scan) !== self::expressions($scan, $schema)) {
                        $wrong[] = $sql;
                    }
                }
            }
        }
        self::assertSame([], $wrong);
        self::assertLessThan($total * 0.75, $passes);
        // Grouping a text changes the number of rows even when no one uses the values.
        self::assertTrue(Rewriter::hasExpressions(SqlScanner::scan('SELECT COUNT(*) AS k FROM (SELECT s FROM t GROUP BY s) x;'), $schema));

        foreach (["UPDATE t SET n = 5, s = 'x', d = 7, b = NULL WHERE id = 1", "SELECT id FROM t WHERE n > 5 AND s LIKE 'a%'", 'SELECT COUNT(*) AS k FROM (SELECT n FROM t GROUP BY n) x;', 'SELECT id FROM t WHERE d BETWEEN 1 AND 5 AND n < id',
            "SELECT b, h FROM t WHERE s LIKE 'a%' AND t.s NOT LIKE s",  'SELECT id FROM t WHERE id = 100115'] as $sql) {
            self::assertFalse(Rewriter::hasExpressions(SqlScanner::scan($sql), $schema), $sql);
        }
    }

    /**
     * A read needs the pass for the scale of what it selects: a DECIMAL column by its name, a number with decimals, or all
     * the columns of a table that has a DECIMAL. It is not something to change, so the statement is as plain as before.
     */
    public function testTheQuickTestKnowsWhatIsSelectedFromADecimal(): void
    {
        $engine = Engine::open(':memory:', ['translator' => MYSQL_SHIM_TRANSLATOR]);
        $engine->query('CREATE TABLE t (id INT, n INT, d DECIMAL(8, 2), s VARCHAR(9))');
        $engine->query('CREATE TABLE u (id INT, n INT, s VARCHAR(9))');
        $schema = new Schema($engine->pdo(), static fn (string $table): array => []);
        foreach (['SELECT d FROM t', 'SELECT id, t.d AS x FROM t WHERE id = 1', 'SELECT `D` FROM t', 'select id from t where n in (select d from t)', 'SELECT n, (SELECT MAX(d) FROM t q WHERE q.id = t.id) FROM t',
            'SELECT 1.5', 'SELECT id, .5 AS half FROM t', 'SELECT IFNULL(n, 0.0) FROM t', 'SELECT id FROM t WHERE n IN (SELECT 2.5)', '(SELECT d FROM t) UNION (SELECT n FROM t)', 'WITH w AS (SELECT d FROM t) SELECT id FROM u',
            // All the columns of a table that has one.
            'SELECT * FROM t WHERE d = 5', 'select * from T', 'SELECT DISTINCT * FROM `t`', 'SELECT t.* FROM t', 'SELECT u.id, t . * , u.n FROM u JOIN t ON t.id = u.id', 'SELECT id, * FROM t', 'SELECT x.* FROM (SELECT * FROM t) x', 'SELECT x.* FROM (SELECT n FROM t) x',
            'SELECT (SELECT * FROM t) FROM u', 'select (select * from t) from u', 'SELECT u.*,q.n FROM u JOIN t q ON q.id = u.id', "SELECT *\nFROM t"] as $sql) {
            self::assertTrue(Rewriter::hasDecimals(SqlScanner::scan($sql), $schema), $sql);
        }
        // What a row is looked for with is not read, and a star may be a product or a count.
        foreach (['SELECT * FROM u WHERE n = 5', 'SELECT u.* FROM u', 'SELECT id, n FROM t WHERE d = 5 AND n = 1.5', 'SELECT COUNT(n), (n) FROM t WHERE d = 5', 'SELECT id FROM t WHERE n = 1.5', 'SELECT t.id FROM t WHERE id = 15',
            'SELECT id AS v1 FROM t WHERE n = 2', 'SELECT s FROM t LIMIT 5', 'UPDATE t SET n = 1 WHERE id = 2', 'SELECT COUNT(*) FROM t', 'SELECT n * 2, COUNT(*) AS k FROM t', 'SELECT n * id FROM t', 'SELECT COUNT( * ), n FROM t',
            'SHOW COLUMNS FROM t', 'SET @x = 1.5', 'EXPLAIN SELECT d FROM t', 'CREATE TABLE z AS SELECT 1.5 AS half', 'DESCRIBE t',
            // Only the engine knows the server version and can expand an executable comment.
            'SELECT d FROM t /*!40100 FORCE INDEX (PRIMARY) */', 'SELECT 1.5 /*!, 2 */', 'SELECT * /*! */ FROM t'] as $sql) {
            self::assertFalse(Rewriter::hasDecimals(SqlScanner::scan($sql), $schema), $sql);
        }
        // Without the tables, only the numbers tell.
        // A name that is a DECIMAL in a table that the statement does not name: Moodle has a "value" like that, and reads
        // the one of its settings, a text, in every request. It must not pay for reading the statement.
        self::assertFalse(Rewriter::hasDecimals(SqlScanner::scan('SELECT id, d FROM other WHERE id = 1'), $schema));
        self::assertTrue(Rewriter::hasDecimals(SqlScanner::scan('SELECT d FROM other JOIN `T` ON `T`.id = other.id'), $schema));
        self::assertTrue(Rewriter::hasDecimals(SqlScanner::scan('SELECT x.d FROM (SELECT * FROM t) x'), $schema));
        self::assertFalse(Rewriter::hasDecimals(SqlScanner::scan('SELECT d FROM t')));
        self::assertFalse(Rewriter::hasDecimals(SqlScanner::scan('SELECT * FROM t')));
        self::assertTrue(Rewriter::hasDecimals(SqlScanner::scan('SELECT 1.5 FROM t')));

        // The pass has nothing to change in them: they are plain, with what it found.
        foreach (['SELECT d, id FROM t WHERE id = 5' => [2, 0], 'SELECT * FROM t' => [0, 0, 2, null], 'SELECT n, 0.50 FROM u' => [0, 2], 'SELECT * FROM u' => [], 'SELECT n FROM u' => []] as $sql => $expected) {
            $scan = SqlScanner::scan($sql);
            [$doubles, $isPlain, $scales] = [[], false, []];
            self::assertFalse(Rewriter::hasExpressions($scan, $schema), $sql);
            self::assertSame($sql, Rewriter::rewrite($sql, $scan, $schema, false, $doubles, $isPlain, $scales), $sql);
            self::assertTrue($isPlain, $sql);
            self::assertSame($expected, $scales, $sql);
        }
        // And one that it does change is not plain.
        $scan = SqlScanner::scan($sql = 'SELECT d / 3 FROM t');
        self::assertNotSame($sql, Rewriter::rewrite($sql, $scan, $schema, false, $doubles, $isPlain, $scales));
        self::assertFalse($isPlain);
    }

    /** The digits after the point that MySQL gives to each column of a result: -1 and -2 are a DOUBLE, and null is not a number or not known. */
    public function testTheScaleOfEachColumnThatAStatementGives(): void
    {
        $engine = Engine::open(':memory:', ['translator' => MYSQL_SHIM_TRANSLATOR]);
        $engine->query('CREATE TABLE t (id INT, n INT, d DECIMAL(8, 2), r DECIMAL(15, 6), f DOUBLE, s VARCHAR(9))');
        $schema = new Schema($engine->pdo(), static fn (string $table): array => []);
        foreach ([
            'SELECT d, r, n, f, s, d * r, n / 2, 1.5, NULL, d + f FROM t' => [[2, 6, 0, -1, null, 8, 4, 1, null, -1], [null, null, null, null, null, null, null, 1, null, null]],
            // The columns of a star, when its table is known.
            'SELECT t.*, d + 1 FROM t' => [[0, 0, 2, 6, -1, null, 2], ['*', null]],
            'SELECT 0.5, x.*, t.d FROM t JOIN t x ON x.id = t.id' => [[1, 0, 0, 2, 6, -1, null, 2], [1, '*', null]],
            'SELECT 1.5, t.*, 2.25 FROM missing t' => [[1, '*', 2], [1, '*', 2]],
            // The longest one of a UNION, and a DOUBLE if any query gives one.
            'SELECT d FROM t UNION SELECT r FROM t' => [[6], [null]],
            'SELECT d FROM t UNION SELECT f FROM t' => [[-1], [null]],
            'SELECT d FROM t UNION SELECT s FROM t' => [[null], [null]],
            'SELECT d, 1 FROM t UNION ALL SELECT n, 2.5 FROM t UNION ALL SELECT r, 3 FROM t' => [[6, 1], [null, 1]],
            // A star that is not known hides which columns of a UNION go together.
            'SELECT 1.5, t.* FROM missing t UNION SELECT 2.25, 1 FROM u' => [[], []],
            'SELECT (SELECT MAX(d) FROM t) AS m, (SELECT r FROM t LIMIT 1) FROM t' => [[2, 6], [null, null]],
            // MySQL rounds to the digits that it is asked for, and does not add any.
            'SELECT ROUND(d), ROUND(d, 1), ROUND(d, 5), ROUND(d, -1), ROUND(r, 2), TRUNCATE(r, 3), TRUNCATE(d, 4), ROUND(f, 2), ROUND(d, n), ROUND(n, 2), ROUND(d, 2), ROUND(r,  4 ) FROM t'
                => [['0', 1, 2, '0', 2, 3, 2, -2, 2, 0, 2, 4], array_fill(0, 12, null)],
            'SELECT MIN(d), MAX(r), SUM(d), AVG(d), COUNT(d), ABS(d), COALESCE(d, r), IF(n > 1, d, r) FROM t' => [[2, 6, 2, 6, 0, 2, 6, 6], [null, null, null, null, 0, null, null, null]],
            'SELECT SUM(n), AVG(n), COUNT(n), ROUND(d,0), ROUND(n), SUM(f), MIN(n) FROM t' => [['0', 4, 0, '0', 0, -1, 0], [null, null, 0, null, null, null, null]],
            'SELECT 1., ROUND(2.5) * 2, 2 * ROUND(2.5), CAST(5 AS DECIMAL(8,0))' => [array_fill(0, 4, '0'), array_fill(0, 4, '0')],
            'SELECT (1.50), -(2.5), (0.125) + 1, 3 FROM t;' => [[2, 1, 3, 0], [2, 1, 3, 0]],
            // FORMAT() gives a text, and it is as it was.
            'SELECT FORMAT(d, 1), FORMAT(r, 0) FROM t' => [[2, 6], [null, null]],
            // Nothing for a statement that the pass does not read.
            'SELECT id FROM t WHERE n = 2' => [[], []],
        ] as $sql => $expected) {
            foreach ([$schema, null] as $i => $tables) {
                [$doubles, $isPlain, $scales] = [[], false, ['not set']];
                Rewriter::rewrite($sql, SqlScanner::scan($sql), $tables, false, $doubles, $isPlain, $scales);
                self::assertSame($expected[$i], $scales, $sql);
            }
        }
    }

    /** The quick test may only say no to a statement that would come out as it went in. */
    #[DataProvider('statementProvider')]
    public function testTheQuickTestMissesNothing(string $sql): void
    {
        $scan = SqlScanner::scan($sql);
        if (Rewriter::hasExpressions($scan, self::schema()) || !$scan->terminated || str_contains($scan->skeleton, "\0") || preg_match('~^\s*(?:CREATE|SET)\b~i', $sql) === 1) {
            $this->expectNotToPerformAssertions();

            return;
        }

        self::assertSame(self::numbered($scan), self::expressions($scan, self::schema()));
    }

    private static function numbered(ScannedSql $scan): string
    {
        $parts = explode('?', $scan->skeleton);
        $numbered = array_shift($parts);
        foreach ($parts as $i => $part) {
            $numbered .= "\0" . $i . "\0" . $part;
        }

        return $numbered;
    }

    private static function expressions(ScannedSql $scan, Schema $schema): string
    {
        $literals = $scan->literals;

        return Expressions::rewrite(self::numbered($scan), $literals, $schema);
    }
}
