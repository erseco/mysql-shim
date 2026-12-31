<?php

declare(strict_types=1);

namespace MysqlSqliteBridge\Tests\Mysqli;

use MysqlSqliteBridge\Engine;
use MysqlSqliteBridge\Mysqli\Connection;
use MysqlSqliteBridge\Mysqli\Result;
use PHPUnit\Framework\TestCase;

final class ConnectionTest extends TestCase
{
    private static function connection(): Connection
    {
        $connection = new Connection(Engine::open(':memory:', ['translator' => MYSQL_SHIM_TRANSLATOR]), '8.4.0-test');
        $connection->query('CREATE TABLE t (id BIGINT NOT NULL auto_increment, name VARCHAR(20) NOT NULL DEFAULT \'\','
            . ' score DOUBLE, note LONGTEXT, PRIMARY KEY (id), UNIQUE KEY t_name (name))');

        return $connection;
    }

    public function testANewConnectionIsClean(): void
    {
        $connection = new Connection(Engine::open(':memory:', ['translator' => MYSQL_SHIM_TRANSLATOR]), '8.4.0-test');

        self::assertSame('8.4.0-test', $connection->server_info);
        self::assertSame('', $connection->error);
        self::assertSame(0, $connection->errno);
        self::assertSame('00000', $connection->sqlstate);
        self::assertSame(0, $connection->insert_id);
        self::assertSame(0, $connection->affected_rows);
        self::assertNull($connection->connect_error);
        self::assertSame(0, $connection->connect_errno);
        self::assertSame(0, $connection->field_count);
    }

    public function testWritesReturnTrueAndSetCounters(): void
    {
        $connection = self::connection();

        self::assertTrue($connection->query("INSERT INTO t (name) VALUES ('a'), ('b')"));
        // The first one, like MySQL.
        self::assertSame(1, $connection->insert_id);
        self::assertSame(2, $connection->affected_rows);
        self::assertSame(0, $connection->field_count);

        self::assertTrue($connection->query("UPDATE t SET score = 1 WHERE name = 'a'"));
        self::assertSame(1, $connection->affected_rows);
        self::assertSame(0, $connection->insert_id);
    }

    /** The counters of mysqli on MySQL, where a row that is left as it was does not count. */
    public function testTheCountersTellTheRowsThatChange(): void
    {
        foreach ([[], ['passthrough' => false]] as $options) {
            $connection = new Connection(Engine::open(':memory:', $options + ['translator' => MYSQL_SHIM_TRANSLATOR]), '8.4.0-test');
            $connection->query('CREATE TABLE c (id INT AUTO_INCREMENT PRIMARY KEY, k VARCHAR(20) NOT NULL UNIQUE, v INT NOT NULL DEFAULT 0)');
            foreach ([
                // Statement, affected_rows, insert_id.
                ["INSERT INTO c (k, v) VALUES ('a', 1), ('b', 1), ('c', 2)", 3, 1],
                ['UPDATE c SET v = 1', 1, 0],
                ['UPDATE c SET v = 1', 0, 0],
                ["INSERT INTO c (k, v) VALUES ('a', 1) ON DUPLICATE KEY UPDATE v = VALUES(v)", 0, 0],
                ["INSERT INTO c (k, v) VALUES ('a', 5) ON DUPLICATE KEY UPDATE v = VALUES(v)", 2, 1],
            ] as [$sql, $rows, $id]) {
                self::assertTrue($connection->query($sql));
                self::assertSame([$rows, $id], [$connection->affected_rows, $connection->insert_id], $sql);
            }
            // The id is the one of the first row that got one: the upserts took numbers, as they do in MySQL.
            foreach ([
                ["INSERT INTO c (k, v) VALUES ('a', 5), ('b', 6), ('d', 7) ON DUPLICATE KEY UPDATE v = VALUES(v)", 'd'],
                ["INSERT INTO c (id, k) VALUES (NULL, 'e'), (50, 'f'), (NULL, 'g')", 'e'],
            ] as [$sql, $k]) {
                self::assertTrue($connection->query($sql));
                self::assertSame(3, $connection->affected_rows);
                self::assertSame([['3', $k]], $connection->query('SELECT ROW_COUNT(), k FROM c WHERE id = ' . $connection->insert_id)->fetch_all(), $sql);
            }
            self::assertSame([['-1']], $connection->query('SELECT ROW_COUNT()')->fetch_all());

            $found = new Connection(Engine::open(':memory:', $options + ['translator' => MYSQL_SHIM_TRANSLATOR, 'found_rows' => true]), '8.4.0-test');
            $found->query('CREATE TABLE c (id INT AUTO_INCREMENT PRIMARY KEY, k VARCHAR(20) NOT NULL UNIQUE, v INT NOT NULL DEFAULT 0)');
            $found->query("INSERT INTO c (k, v) VALUES ('a', 1), ('b', 1)");
            self::assertTrue($found->query('UPDATE c SET v = 1'));
            self::assertSame(2, $found->affected_rows);
            self::assertTrue($found->query("INSERT INTO c (k, v) VALUES ('a', 1) ON DUPLICATE KEY UPDATE v = VALUES(v)"));
            self::assertSame(1, $found->affected_rows);
        }
    }

    public function testSelectReturnsAResultWithStringsLikeTheTextProtocol(): void
    {
        $connection = self::connection();
        $connection->query("INSERT INTO t (name, score, note) VALUES ('a', 1.5, NULL), ('b', 2, 'x')");

        $result = $connection->query('SELECT id, name, score, note FROM t ORDER BY id', Connection::USE_RESULT);

        self::assertInstanceOf(Result::class, $result);
        self::assertSame(2, $result->num_rows);
        self::assertSame(4, $result->field_count);
        self::assertSame(4, $connection->field_count);
        self::assertSame(2, $connection->affected_rows);
        self::assertSame(['id' => '1', 'name' => 'a', 'score' => '1.5', 'note' => null], $result->fetch_assoc());
        self::assertSame(['id' => '2', 'name' => 'b', 'score' => '2', 'note' => 'x'], $result->fetch_assoc());
        self::assertNull($result->fetch_assoc());
        self::assertNull($result->fetch_assoc());
    }

    public function testEveryFetchStyle(): void
    {
        $connection = self::connection();
        $connection->query("INSERT INTO t (name) VALUES ('a'), ('b'), ('c'), ('d')");
        $result = $connection->query('SELECT id, name FROM t ORDER BY id');

        self::assertSame(['1', 'a'], $result->fetch_row());
        $object = $result->fetch_object();
        self::assertInstanceOf(\stdClass::class, $object);
        self::assertSame(['id' => '2', 'name' => 'b'], (array) $object);
        self::assertSame([0 => '3', 'id' => '3', 1 => 'c', 'name' => 'c'], $result->fetch_array());
        self::assertSame(['4', 'd'], $result->fetch_array(Result::NUM));
        self::assertNull($result->fetch_row());
        self::assertNull($result->fetch_object());
        self::assertNull($result->fetch_array());

        self::assertTrue($result->data_seek(3));
        self::assertSame(['id' => '4', 'name' => 'd'], $result->fetch_array(Result::ASSOC));
        self::assertFalse($result->data_seek(4));
        self::assertFalse($result->data_seek(-1));
        self::assertTrue($result->data_seek(0));

        self::assertSame([['1', 'a'], ['2', 'b'], ['3', 'c'], ['4', 'd']], $result->fetch_all());
        self::assertSame([], $result->fetch_all());
        $result->data_seek(2);
        self::assertSame([['id' => '3', 'name' => 'c'], ['id' => '4', 'name' => 'd']], $result->fetch_all(Result::ASSOC));
        $result->data_seek(3);
        self::assertSame([[0 => '4', 'id' => '4', 1 => 'd', 'name' => 'd']], $result->fetch_all(Result::BOTH));
    }

    public function testFetchColumnDistinguishesNullFromTheEnd(): void
    {
        $result = self::connection()->query('SELECT 1 a, NULL b UNION ALL SELECT 2, 3');
        foreach ([-1 => 'greater than or equal to 0', 2 => 'less than the number of fields'] as $index => $message) {
            try {
                $result->fetch_column($index);
                self::fail('Invalid column accepted');
            } catch (\ValueError $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
        self::assertNull($result->fetch_column(1));
        self::assertSame('2', $result->fetch_column());
        self::assertFalse($result->fetch_column());
        $result->data_seek(1);
        self::assertSame('3', $result->fetch_column(1));
    }

    public function testIterationRewindsAndSharesTheFetchPosition(): void
    {
        $result = self::connection()->query('SELECT 1 a, NULL b UNION ALL SELECT 2, 3');
        self::assertSame('1', $result->fetch_column());
        foreach ($result as $key => $row) {
            self::assertSame(0, $key);
            self::assertSame(['a' => '1', 'b' => null], $row);
            break;
        }
        self::assertSame([['2', '3']], $result->fetch_all());
        self::assertSame([['a' => '1', 'b' => null], ['a' => '2', 'b' => '3']], iterator_to_array($result));
        self::assertNull($result->fetch_row());
        $result->free();
        self::assertSame([], iterator_to_array($result));
    }

    public function testDuplicateColumnNamesKeepTheLastValueByName(): void
    {
        $result = self::connection()->query("SELECT 'first' AS a, 'second' AS a");

        self::assertSame(['a' => 'second'], $result->fetch_assoc());
        $result->data_seek(0);
        self::assertSame(['first', 'second'], $result->fetch_row());
    }

    public function testClosingAResultReleasesItsRows(): void
    {
        $connection = self::connection();
        $connection->query("INSERT INTO t (name) VALUES ('a')");
        $result = $connection->query('SELECT id FROM t');

        $result->close();

        self::assertNull($result->fetch_assoc());
        self::assertSame(0, $result->num_rows);

        $again = $connection->query('SELECT id FROM t');
        $again->free();
        self::assertNull($again->fetch_row());
        $third = $connection->query('SELECT id FROM t');
        $third->free_result();
        self::assertNull($third->fetch_row());
    }

    public function testRawDeleteWithAnUnboundParameterReturnsAnErrorWithoutDeletingRows(): void
    {
        $connection = self::connection();
        $connection->query("INSERT INTO t (name) VALUES ('a'), ('b')");

        self::assertFalse($connection->query('DELETE FROM t WHERE ? IS NULL'));
        self::assertSame([1064, '42000', -1], [$connection->errno, $connection->sqlstate, $connection->affected_rows]);
        self::assertSame(['2'], $connection->query('SELECT COUNT(*) FROM t')->fetch_row());
    }

    public function testErrorsReturnFalseAndAreKeptUntilTheNextStatement(): void
    {
        $connection = self::connection();
        $connection->query("INSERT INTO t (name) VALUES ('a')");

        self::assertFalse($connection->query("INSERT INTO t (name) VALUES ('a')"));
        self::assertStringContainsString('UNIQUE constraint failed', $connection->error);
        self::assertSame('23000', $connection->sqlstate);
        self::assertNotSame(0, $connection->errno);
        self::assertSame(-1, $connection->affected_rows);
        self::assertSame(0, $connection->insert_id);

        self::assertFalse($connection->query('SELECT * FROM missing'));
        self::assertSame("Table 'missing' doesn't exist", $connection->error);
        self::assertSame(1146, $connection->errno);
        self::assertSame('42S02', $connection->sqlstate);

        self::assertInstanceOf(Result::class, $connection->query('SELECT 1'));
        self::assertSame('', $connection->error);
        self::assertSame(0, $connection->errno);
        self::assertSame('00000', $connection->sqlstate);
    }

    public function testRealQueryBuffersOneStatementForStoreResult(): void
    {
        $db = self::connection();
        self::assertTrue($db->real_query("INSERT INTO t (name) VALUES ('a;b'), ('b')"));
        self::assertFalse($db->store_result());
        self::assertSame(2, $db->affected_rows);
        self::assertTrue($db->real_query('SELECT id, name FROM t ORDER BY id'));
        self::assertSame([-1, 2], [$db->affected_rows, $db->field_count]);
        self::assertSame([['1', 'a;b'], ['2', 'b']], $db->store_result()->fetch_all());
        self::assertSame(2, $db->affected_rows);
        self::assertFalse($db->store_result());
        self::assertFalse($db->real_query('SELECT 1; DELETE FROM t'));
        self::assertFalse($db->more_results());
        self::assertFalse($db->real_query('SELECT * FROM missing'));
        self::assertSame(1146, $db->errno);
        self::assertFalse($db->store_result());
        self::assertSame('2', $db->query('SELECT COUNT(*) FROM t')->fetch_column());
    }

    public function testExplicitTransactionsUseTheEnginesTransaction(): void
    {
        foreach ([true, false] as $passthrough) {
            $db = new Connection(Engine::open(':memory:', ['passthrough' => $passthrough]), '8.4.0');
            $db->query('CREATE TABLE t (id INT PRIMARY KEY)');
            self::assertTrue($db->begin_transaction(name: 'test'));
            self::assertTrue($db->engine()->inTransaction());
            self::assertTrue($db->query('INSERT INTO t VALUES (1)'));
            self::assertTrue($db->commit());
            self::assertFalse($db->engine()->inTransaction());
            self::assertTrue($db->begin_transaction());
            self::assertTrue($db->query('INSERT INTO t VALUES (2)'));
            foreach (['begin_transaction', 'commit', 'rollback'] as $method) {
                self::assertFalse($db->$method(1));
                self::assertSame([1235, '42000'], [$db->errno, $db->sqlstate]);
                self::assertTrue($db->engine()->inTransaction());
            }
            self::assertTrue($db->rollback());
            self::assertFalse($db->engine()->inTransaction());
            self::assertSame([['1']], $db->query('SELECT id FROM t')->fetch_all());
        }
    }

    public function testMultiQueryRunsStatementsOneByOne(): void
    {
        $connection = self::connection();

        self::assertTrue($connection->multi_query(
            "INSERT INTO t (name) VALUES ('a;b');\n;\nINSERT INTO t (name) VALUES ('c') ; SELECT name FROM t ORDER BY id",
        ));
        self::assertSame(1, $connection->insert_id);
        self::assertFalse($connection->store_result());
        self::assertTrue($connection->more_results());
        self::assertSame(1, $connection->engine()->pdo()->query('SELECT COUNT(*) FROM t')->fetchColumn());

        self::assertTrue($connection->next_result());
        self::assertSame(2, $connection->insert_id);
        self::assertTrue($connection->more_results());

        self::assertTrue($connection->next_result());
        self::assertFalse($connection->more_results());
        $result = $connection->store_result();
        self::assertInstanceOf(Result::class, $result);
        self::assertSame([['a;b'], ['c']], $result->fetch_all());
        self::assertFalse($connection->store_result());

        self::assertFalse($connection->next_result());
    }

    public function testMultiQueryStopsAtTheFirstError(): void
    {
        $connection = self::connection();

        self::assertTrue($connection->multi_query(
            "INSERT INTO t (name) VALUES ('a'); INSERT INTO t (name) VALUES ('a'); INSERT INTO t (name) VALUES ('z')",
        ));
        self::assertTrue($connection->more_results());
        self::assertFalse($connection->next_result());
        self::assertStringContainsString('UNIQUE', $connection->error);
        self::assertFalse($connection->more_results());
        self::assertSame([['1']], $connection->query('SELECT COUNT(*) FROM t')->fetch_all());
    }

    public function testMultiQueryFailsWhenTheFirstStatementFails(): void
    {
        $connection = self::connection();

        self::assertFalse($connection->multi_query("SELECT * FROM missing; INSERT INTO t (name) VALUES ('a')"));
        self::assertSame(1146, $connection->errno);
        self::assertFalse($connection->more_results());
        self::assertSame([['0']], $connection->query('SELECT COUNT(*) FROM t')->fetch_all());
    }

    public function testAnEmptyMultiQueryIsAnError(): void
    {
        $connection = self::connection();

        self::assertFalse($connection->multi_query(" ; \n"));
        self::assertSame('Query was empty', $connection->error);
        self::assertSame(1065, $connection->errno);
        self::assertSame('42000', $connection->sqlstate);
        self::assertFalse($connection->more_results());
    }

    public function testANewQueryDropsPendingStatements(): void
    {
        $connection = self::connection();
        $connection->multi_query("SELECT 1; INSERT INTO t (name) VALUES ('a')");

        $connection->multi_query('SELECT 2');

        self::assertFalse($connection->more_results());
        self::assertSame([['2']], $connection->store_result()->fetch_all());
    }

    public function testEscapedStringsRoundTrip(): void
    {
        $connection = self::connection();
        $value = "it's a \"test\" \\ with\nnew\rline, nul\0 and ctrl-z\x1a %_";

        $escaped = $connection->real_escape_string($value);

        self::assertSame("it\\'s a \\\"test\\\" \\\\ with\\nnew\\rline, nul\\0 and ctrl-z\\Z %_", $escaped);
        self::assertSame($escaped, $connection->escape_string($value));
        self::assertTrue($connection->query("INSERT INTO t (name, note) VALUES ('k', '" . $connection->real_escape_string("it's \\ back\nslash") . "')"));
        self::assertSame([["it's \\ back\nslash"]], $connection->query('SELECT note FROM t')->fetch_all());
    }

    public function testHousekeepingCallsSucceed(): void
    {
        $connection = self::connection();

        self::assertTrue($connection->set_charset('utf8mb4'));
        self::assertSame('utf8mb4', $connection->character_set_name());
        self::assertTrue($connection->options(0, 5));
        self::assertTrue($connection->ping());
        self::assertTrue($connection->select_db('moodle'));
        self::assertSame('8.4.0-test', $connection->get_server_info());
        self::assertTrue($connection->close());
    }

    public function testTheEngineIsReachable(): void
    {
        $engine = Engine::open(':memory:', ['translator' => MYSQL_SHIM_TRANSLATOR]);

        self::assertSame($engine, (new Connection($engine, 'x'))->engine());
    }

    /** As mysqli gives them from MySQL: FacturaScripts read 1.5 and 1 from a DECIMAL(10,2), and they are 1.50 and 1.00. */
    public function testADecimalHasTheDigitsOfItsScale(): void
    {
        $connection = self::connection();
        $connection->query('CREATE TABLE detail (id INT PRIMARY KEY, price DECIMAL(10,2), qty DECIMAL(10,3), ratio DOUBLE)');
        $connection->query('INSERT INTO detail VALUES (1, 1.5, 2, 0.5), (2, 1, 0.125, 2), (3, NULL, NULL, NULL)');

        self::assertSame([['1', '1.50', '2.000', '0.5'], ['2', '1.00', '0.125', '2'], ['3', null, null, null]], $connection->query('SELECT * FROM detail ORDER BY id')->fetch_all());
        self::assertSame(['price' => '1.50', 'total' => '3.00000', 'tax' => '0.63'], $connection->query('SELECT price, price * qty AS total, ROUND(price * qty * 0.21, 2) AS tax FROM detail WHERE id = 1')->fetch_assoc());
        self::assertSame(['2.50', '1.250000', '2.125', '2.5'], $connection->query('SELECT SUM(price), AVG(price), SUM(qty), SUM(ratio) FROM detail')->fetch_row());
        $result = $connection->query('SELECT price FROM detail ORDER BY id', Connection::USE_RESULT);
        self::assertSame(['1.50'], $result->fetch_row());
        self::assertSame(['1.00'], $result->fetch_row());
        self::assertSame([null], $result->fetch_row());
        $result->free();
    }

    /** Every digit is what MySQL 8.4 and MariaDB 11.8 give. An application rounds the sum to cents: 992.24, and not 992.25. */
    public function testDoublesAreAddedInOrderAndHaveEveryDigit(): void
    {
        $connection = self::connection();
        $connection->query('CREATE TABLE l (id INT PRIMARY KEY, x DOUBLE, d DECIMAL(10,3), g INT)');
        $connection->query('INSERT INTO l VALUES (1, 752.56, 752.56, 1), (2, 239.685, 239.685, 1), (3, 0.1, 0.1, 2), (4, 0.2, 0.2, 2), (5, NULL, NULL, 3)');
        foreach ([
            'SELECT SUM(x), AVG(x), SUM(d), SUM(x) * 1, sum(x + 1) FROM l WHERE g = 1' => [['992.2449999999999', '496.12249999999995', '992.245', '992.2449999999999', '994.2449999999999']],
            'SELECT g, SUM(x), SUM(DISTINCT x), AVG(x) FROM l GROUP BY g ORDER BY SUM(x) DESC' => [['1', '992.2449999999999', '992.2449999999999', '496.12249999999995'], ['2', '0.30000000000000004', '0.30000000000000004', '0.15000000000000002'], ['3', null, null, null]],
            'SELECT id, SUM(x) OVER (ORDER BY id) AS w FROM l WHERE g = 1' => [['1', '752.56'], ['2', '992.2449999999999']],
            // The sum of a DECIMAL(10,3) has its three digits.
            'SELECT 0.1 + 0.2, 0.1e0 + 0.2e0, SUM(d) + 0.1 FROM l WHERE g = 2' => [['0.3', '0.30000000000000004', '0.400']],
            'SELECT q.s FROM (SELECT SUM(x) AS s FROM l WHERE g = 1) q' => [['992.2449999999999']],
            'SELECT SUM(x), ROUND(SUM(x), 2) FROM l WHERE id > 9' => [[null, null]],
            // An integer, which a function gets in 32 bits before PHP 8.4.
            'SELECT SUM(IFNULL(x, 3000000000)), AVG(IF(id = 5, 3000000000, x)) FROM l WHERE id IN (1, 5)' => [['3000000752.56', '1500000376.28']],
            'SELECT ROUND(SUM(x), 2) AS total FROM l HAVING total > 100' => [['992.54']],
            'SELECT SUM(x) FROM l HAVING SUM(x) > 100 AND AVG(x) > 1' => [['992.545']],
            'SELECT SUM(x) FROM l HAVING SUM(x) > 1000' => [],
            'SELECT SUM(v) FROM (SELECT IFNULL(x, 3000000000) AS v FROM l WHERE id IN (1, 5)) q' => [['3000000752.56']],
            'WITH q AS (SELECT x AS v FROM l WHERE id = 1 UNION ALL SELECT 3000000000) SELECT SUM(v) FROM q' => [['3000000752.56']],
            // MariaDB shows 0.30, and MySQL every digit of the first one.
            'SELECT SUM(ROUND(x, 2)), ROUND(x, 2) + ROUND(x, 1) FROM l WHERE g = 2 GROUP BY g' => [['0.3', '0.2']],
            // Only the main query, and all the ones of a UNION.
            'WITH q AS (SELECT SUM(x) AS s FROM l) SELECT 0.1 + 0.2 FROM q' => [['0.3']],
            'WITH q AS (SELECT g, x FROM l WHERE g = 1) SELECT SUM(x) FROM q' => [['992.2449999999999']],
            'SELECT 1e0 UNION ALL SELECT 0.1 + 0.2' => [['1'], ['0.3']],
            'SELECT SUM(x) FROM l WHERE g = 1 UNION ALL SELECT SUM(x) FROM l WHERE g = 2' => [['992.2449999999999'], ['0.30000000000000004']],
        ] as $sql => $rows) {
            self::assertSame($rows, $connection->query($sql)->fetch_all(), $sql);
        }
        self::assertSame(["SUM(IF(id = 1, x, 'ñ'))" => '752.56'], $connection->query("SELECT SUM(IF(id = 1, x, 'ñ')) FROM l")->fetch_assoc());
        self::assertSame(["SUM(x * LENGTH('ñ')) + (1)" => '1506.12'], $connection->query("SELECT SUM(x * LENGTH('ñ')) + (1) FROM l WHERE id = 1")->fetch_assoc());
        // A column of another table with the name of this one, and decimals that do not come from ROUND().
        $connection->query('CREATE TABLE f (x DOUBLE(10,2), z DOUBLE)');
        $connection->query('INSERT INTO f VALUES (0.1, 0.1), (0.2, 0.2)');
        self::assertSame([['0.3', '0.3', '1.3', '0.30000000000000004', '0.6000000000000001']], $connection->query('SELECT SUM(x), SUM(x * 2) - SUM(x), SUM(x) + 1, SUM(z), SUM(x + z) FROM f')->fetch_all());
        self::assertSame([['0.3']], $connection->query('SELECT SUM(v) FROM (SELECT x AS v FROM f) q')->fetch_all());
        self::assertSame([['0.30000000000000004']], $connection->query('SELECT SUM(x) FROM l WHERE g = 2')->fetch_all());
        self::assertSame([['0.30000000000000004']], $connection->query('SELECT SUM(IF(ROUND(x) < 1, x, 0)) FROM l WHERE g = 2')->fetch_all());
        self::assertSame([['0.3', '0.30000000000000004']], $connection->query('SELECT SUM(IFNULL(ROUND(x, 2), 0)), MAX(x) + MIN(x) FROM l WHERE g = 2')->fetch_all());
        self::assertSame([['0.3', '-0.3', '-0.3', '-0.30000000000000004']], $connection->query('SELECT SUM(CASE WHEN x > 0 THEN x ELSE 0 END), -SUM(x), SUM(-x), -SUM(z) FROM f')->fetch_all());
        $connection->query('CREATE TABLE w (x DOUBLE(10,0))');
        $connection->query('INSERT INTO w VALUES (3)');
        self::assertSame([['0.3']], $connection->query('SELECT x * 0.1 FROM w')->fetch_all());
        // From another database.
        [$database] = $connection->query('SELECT DATABASE()')->fetch_row();
        $connection->query('USE information_schema');
        self::assertSame([['0.30000000000000004', '0.3']], $connection->query("SELECT SUM(z), SUM(x) FROM $database.f")->fetch_all());
    }

    public function testNumbersDoNotDependOnThePrecisionOfPhp(): void
    {
        $connection = self::connection();
        $connection->query("INSERT INTO t (name, score) VALUES ('a', 1234567890.1234567), ('b', 0.00001), ('c', 3)");
        $precision = ini_get('precision');
        try {
            // Moodle sets it.
            ini_set('precision', '14');
            self::assertSame(
                [['1234567890.1234567'], ['0.00001'], ['3']],
                $connection->query('SELECT score FROM t ORDER BY name')->fetch_all(),
            );
            // What is computed does not show the error of a float.
            self::assertSame([['0.3', '0.00001']], $connection->query('SELECT 0.1 + 0.2, MIN(score) FROM t')->fetch_all());
        } finally {
            ini_set('precision', $precision);
        }
    }
}
