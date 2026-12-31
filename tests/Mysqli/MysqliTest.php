<?php

declare(strict_types=1);

namespace MysqlSqliteBridge\Tests\Mysqli;

use MysqlSqliteBridge\Collations;
use MysqlSqliteBridge\Mysqli\Mysqli;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A long statement is run in batches, and must do what MySQL does with it whole.
 */
final class MysqliTest extends TestCase
{
    private const UPSERT = 'ON DUPLICATE KEY UPDATE c = 2';

    private static function connection(): Mysqli
    {
        $db = new Mysqli(':memory:', 'nobody', 'nothing', 'fs', 3306);
        self::script($db, 'CREATE TABLE t (a INTEGER NOT NULL AUTO_INCREMENT, b VARCHAR(50), c DOUBLE, PRIMARY KEY (a)) ENGINE=InnoDB');
        self::assertSame('', $db->error);

        return $db;
    }

    protected function tearDown(): void
    {
        Mysqli::$options = [];
    }

    /** The application writes "new mysqli(…)", so what the host asks for cannot be an argument. */
    public function testTheOptionsOfTheHost(): void
    {
        $name = static function (): string {
            $db = new Mysqli(':memory:', 'nobody', 'nothing', 'fs');
            $db->query('CREATE TABLE people (name VARCHAR(9) COLLATE utf8mb4_unicode_ci)');
            self::assertSame(['fs', '8.4.0', '8.4.0'], [self::value($db, 'DATABASE()'), self::value($db, '@@version'), self::value($db, 'LEFT(VERSION(), 5)')]);

            return Collations::columns($db->engine()->pdo(), 'people')['name'];
        };

        self::assertSame([], Mysqli::$options);
        self::assertSame('NOCASE', $name());
        // What the class sets is not for the host to change.
        Mysqli::$options = ['mysql_collations' => true, 'database' => 'other', 'mysql_version' => 80036, 'variables' => ['version' => '5.7.1']];
        self::assertSame('mysql_unicode_ci', $name());
        Mysqli::$options = [];
        self::assertSame('NOCASE', $name());
    }

    /** As with reporting off, the constructor does not throw. */
    public function testAnOptionThatThisPhpCannotGiveIsAConnectionThatFails(): void
    {
        $usable = new \ReflectionProperty(Collations::class, 'usable');
        $before = $usable->getValue();
        $usable->setValue(null, false);
        try {
            self::assertSame([0, null], [($db = new Mysqli(':memory:'))->connect_errno, $db->connect_error]);
            Mysqli::$options = ['mysql_collations' => true];
            $db = new Mysqli(':memory:');
            self::assertSame([2019, 'The collations of MySQL need the mbstring extension of PHP'], [$db->connect_errno, $db->connect_error]);
        } finally {
            $usable->setValue(null, $before);
        }
    }

    /** A batch whose comparator fails is the statement that fails: see tests/BrokenCollationsTest.php. */
    public function testALongInsertWhoseCollationCannotBeReadIsAnError(): void
    {
        Mysqli::$options = ['mysql_collations' => true];
        $db = new Mysqli(':memory:', 'nobody', 'nothing', 'fs');
        $db->query('CREATE TABLE people (a INTEGER NOT NULL AUTO_INCREMENT, b VARCHAR(50) COLLATE utf8mb4_unicode_ci, c DOUBLE, PRIMARY KEY (a), KEY (b))');
        $pdo = $db->engine()->pdo();
        $compare = (new \ReflectionMethod(Collations::class, 'exact'))->invoke(null, 'missing');
        $pdo instanceof \Pdo\Sqlite ? $pdo->createCollation('mysql_unicode_ci', $compare) : $pdo->sqliteCreateCollation('mysql_unicode_ci', $compare);

        foreach ([1, 2] as $time) {
            self::assertFalse($db->multi_query('INSERT INTO people (a, b, c) VALUES ' . self::rows(4000)), (string) $time);
            self::assertSame([2019, 'HY000', -1], [$db->errno, $db->sqlstate, $db->affected_rows]);
        }
        self::assertSame('0', self::value($db, 'COUNT(*)', 'FROM people'));
        self::assertFalse($db->engine()->inTransaction());
    }

    /** How MysqlEngine::exec() of FacturaScripts runs a script. */
    private static function script(Mysqli $db, string $sql): bool
    {
        if ($db->multi_query($sql)) {
            while ($db->more_results() && $db->next_result());
        }

        return $db->errno === 0;
    }

    private static function value(Mysqli $db, string $expression, string $from = ''): string
    {
        return (string) $db->query("SELECT $expression AS v $from")->fetch_assoc()['v'];
    }

    /** Rows with what separates rows, inside a text. */
    private static function rows(int $count): string
    {
        return implode(',', array_map(static fn (int $i): string => "($i,'a),(b;''x\\'y\\\\$i',-1.5)", range(1, $count)));
    }

    /** @return list<string> */
    private static function batches(string $sql): array
    {
        return (new \ReflectionMethod(Mysqli::class, 'batches'))->invoke(null, $sql);
    }

    /** @return iterable<string, array{string, string}> */
    public static function longInserts(): iterable
    {
        foreach (['INSERT INTO t (`a`,`b`,`c`) VALUES', 'INSERT INTO `t` VALUES', 'insert ignore into t values'] as $head) {
            foreach (['', self::UPSERT] as $tail) {
                yield "$head … $tail" => [$head, $tail];
            }
        }
    }

    #[DataProvider('longInserts')]
    public function testABatchIsTheSameStatementWithSomeOfTheRows(string $head, string $tail): void
    {
        $rows = self::rows(4000);
        $batches = self::batches(rtrim("$head $rows $tail"));

        self::assertCount((int) ceil(strlen($rows) / 32768), $batches);
        $joined = [];
        foreach ($batches as $batch) {
            self::assertStringStartsWith("$head (", $batch);
            self::assertTrue(str_ends_with($batch, $tail));
            self::assertLessThan(32768 + 200, strlen($batch));
            $joined[] = trim(substr($batch, strlen($head), strlen($batch) - strlen($head) - strlen($tail)));
        }
        self::assertSame($rows, implode(',', $joined));
    }

    /** @return iterable<string, array{string}> */
    public static function wholeStatements(): iterable
    {
        yield 'a short one' => ['INSERT INTO t VALUES (1,2,3),(4,5,6)'];
        yield 'an expression in a row' => ['INSERT INTO t VALUES ' . self::rows(4000) . ',(NOW(),1,2)'];
        yield 'an alias of the rows' => ['INSERT INTO t VALUES ' . self::rows(4000) . ' AS new ON DUPLICATE KEY UPDATE c = new.c'];
        yield 'a comment in a row' => ['INSERT INTO t VALUES ' . self::rows(4000) . ',(1,2,3 -- )' . "\n)"];
        yield 'another statement' => ['UPDATE t SET b = ' . "'" . str_repeat('x', 40000) . "'"];
        // The limit is what is longer than this, and not what is as long.
        yield 'as long as a batch' => [str_pad('INSERT INTO t VALUES (1,2,3),(4,5,6)', 32768)];
    }

    #[DataProvider('wholeStatements')]
    public function testOtherStatementsAreNotSplit(string $sql): void
    {
        self::assertSame([$sql], self::batches($sql));
    }

    public function testATextThatIsLongerThanItsColumnIsRefused(): void
    {
        $db = self::connection();

        self::assertFalse(self::script($db, "INSERT INTO t (b) VALUES ('fits'); INSERT INTO t (b) VALUES ('" . str_repeat('ñ', 51) . "'); INSERT INTO t (b) VALUES ('never')"));
        self::assertSame([1406, '22001', "Data too long for column 'b'"], [$db->errno, $db->sqlstate, $db->error]);
        self::assertTrue(self::script($db, "INSERT INTO t (b) VALUES ('" . str_repeat('ñ', 50) . "')"));
        self::assertSame('2', self::value($db, 'COUNT(*)', 'FROM t'));
    }

    public function testALongStatementThatFailsInsertsNothing(): void
    {
        $db = self::connection();
        $db->query('INSERT INTO t (b) VALUES (\'first\')');
        $db->query('DELETE FROM t');

        self::assertFalse(self::script($db, 'INSERT INTO t VALUES ' . self::rows(4000) . ",(1,'repeated',1)"));
        self::assertSame(1062, $db->errno);
        self::assertSame('UNIQUE constraint failed: t.a', $db->error);
        self::assertSame('23000', $db->sqlstate);
        self::assertSame(-1, $db->affected_rows);
        self::assertFalse($db->engine()->inTransaction());
        self::assertSame('0', self::value($db, 'COUNT(*)', 'FROM t'));
        self::assertSame('1', self::value($db, 'LAST_INSERT_ID()'));
    }

    public function testALongStatementThatFailsLeavesTheTransactionOfTheApplication(): void
    {
        $db = self::connection();
        $db->query('START TRANSACTION');
        $db->query("INSERT INTO t VALUES (9000,'mine',1)");

        self::assertFalse(self::script($db, 'INSERT INTO t VALUES ' . self::rows(4000) . ",(1,'repeated',1); DELETE FROM t"));
        self::assertTrue($db->engine()->inTransaction());
        self::assertSame('mine', self::value($db, 'b', 'FROM t'));
        // It can go on, and what comes after the statement that fails was not run.
        self::assertTrue(self::script($db, 'INSERT INTO t VALUES ' . self::rows(4000)));
        self::assertTrue($db->engine()->inTransaction());
        $db->query('ROLLBACK');
        self::assertSame('0', self::value($db, 'COUNT(*)', 'FROM t'));
    }

    public function testTheCountersAreTheOnesOfTheWholeStatement(): void
    {
        $db = self::connection();
        $db->query("INSERT INTO t VALUES (9000,'before',1)");
        $rows = implode(',', array_map(static fn (int $i): string => "(NULL,'" . str_repeat('x', 20) . "$i',1)", range(1, 3000)));

        self::assertTrue($db->multi_query("INSERT INTO t VALUES $rows"));
        self::assertFalse($db->more_results());
        self::assertSame(3000, $db->affected_rows);
        self::assertSame(9001, $db->insert_id);
        self::assertSame('9001', self::value($db, 'LAST_INSERT_ID()'));
        self::assertFalse($db->engine()->inTransaction());

        // The rows bring their own ids: the last one that was generated does not change.
        $db->query('DELETE FROM t');
        self::assertTrue(self::script($db, 'INSERT INTO t VALUES ' . self::rows(4000)));
        self::assertSame(4000, $db->affected_rows);
        self::assertSame(4000, $db->insert_id);
        self::assertSame('9001', self::value($db, 'LAST_INSERT_ID()'));

        // Only the second batch has a row without one. Its first row does not fit a VARCHAR(50).
        $db->query('DELETE FROM t');
        $db->query('ALTER TABLE t MODIFY b LONGTEXT');
        self::assertTrue(self::script($db, "INSERT INTO t VALUES (1,'" . str_repeat('x', 40000) . "',1),(NULL,'last',1)"));
        self::assertSame('last', self::value($db, 'b', 'FROM t WHERE a = LAST_INSERT_ID()'));
    }

    public function testAfterSetAutocommitTheApplicationCanUndoALongStatement(): void
    {
        $db = self::connection();
        $db->query('SET autocommit = 0');

        self::assertTrue(self::script($db, 'INSERT INTO t VALUES ' . self::rows(4000)));
        $db->query('ROLLBACK');
        self::assertSame('0', self::value($db, 'COUNT(*)', 'FROM t'));
    }

    public function testALongStatementDoesNotStartWhileAnotherProcessWrites(): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'mysqli');
        try {
            $db = new Mysqli($file);
            $db->query('CREATE TABLE t (a INTEGER NOT NULL AUTO_INCREMENT, b VARCHAR(50), c DOUBLE, PRIMARY KEY (a))');
            $db->query("INSERT INTO t (b) VALUES ('first')");
            $db->engine()->pdo()->exec('PRAGMA busy_timeout = 0');
            $other = new \PDO('sqlite:' . $file);
            $other->exec('BEGIN IMMEDIATE');

            self::assertFalse($db->multi_query('INSERT INTO t (a, b, c) VALUES ' . self::rows(4000)));
            self::assertStringContainsString('locked', $db->error);
            self::assertNotSame(0, $db->errno);
            $other->exec('ROLLBACK');
            self::assertSame('1', self::value($db, 'LAST_INSERT_ID()'));
            self::assertSame('1', self::value($db, 'COUNT(*)', 'FROM t'));
        } finally {
            unlink($file);
        }
    }

    public function testAnotherQueryForgetsTheRestOfALongScript(): void
    {
        $script = "SELECT 1; INSERT INTO t VALUES (1,'" . str_repeat('x', 40000) . "',1)";
        foreach (['query' => ['SELECT 2'], 'close' => []] as $method => $arguments) {
            $db = self::connection();
            self::assertTrue($db->multi_query($script));
            self::assertTrue($db->more_results());

            self::assertNotFalse($db->$method(...$arguments));
            self::assertFalse($db->more_results());
            self::assertFalse($db->next_result());
            self::assertSame('0', self::value($db, 'COUNT(*)', 'FROM t'));
        }
    }

    public function testALongScriptRunsItsStatementsOneAfterAnother(): void
    {
        $db = self::connection();
        $long = str_repeat('x', 40000);

        self::assertTrue($db->multi_query("INSERT INTO t VALUES (1,'a',1) -- $long\n;\nSELECT b FROM t; INSERT INTO t VALUES (2,'b',1) # last\n;"));
        self::assertTrue($db->more_results());
        self::assertTrue($db->next_result());
        self::assertSame(['b' => 'a'], $db->store_result()->fetch_assoc());
        self::assertTrue($db->next_result());
        self::assertFalse($db->more_results());
        self::assertFalse($db->next_result());
        self::assertSame('2', self::value($db, 'COUNT(*)', 'FROM t'));
    }

    public function testAShortScriptGoesToTheConnection(): void
    {
        $db = self::connection();

        self::assertTrue($db->multi_query("INSERT INTO t VALUES (1,'a',1); INSERT INTO t VALUES (2,'b',1)"));
        self::assertTrue($db->more_results());
        self::assertTrue($db->next_result());
        self::assertFalse($db->more_results());
        self::assertSame('2', self::value($db, 'COUNT(*)', 'FROM t'));
    }

    public function testTheRestIsTheOneOfTheConnection(): void
    {
        $db = self::connection();

        self::assertSame('8.4.0-sqlite', $db->server_info);
        self::assertSame(80400, $db->server_version);
        self::assertSame(0, $db->connect_errno);
        self::assertNull($db->connect_error);
        self::assertSame('8.4.0', self::value($db, '@@version'));
        self::assertSame('2', self::value($db, '1 /*!80400 + 1 */ /*!80401 + 1 */'));
        self::assertSame('fs', self::value($db, 'DATABASE()'));
        self::assertTrue(isset($db->errno));
        self::assertFalse(isset($db->nothing));
        self::assertTrue($db->set_charset('utf8mb4'));
        self::assertSame('utf8mb4', $db->character_set_name());
        self::assertSame("it\\'s", $db->escape_string("it's"));
        self::assertSame("it\\'s", $db->real_escape_string("it's"));
        self::assertSame('', $db->escape_string(null));
    }

    public function testTheUserAndTheDatabaseMayBeMissing(): void
    {
        foreach ([new Mysqli(':memory:'), new Mysqli(':memory:', null, null, null, null, null), new Mysqli(':memory:', '', '', '')] as $db) {
            self::assertTrue($db->query('CREATE TABLE t (a INTEGER NOT NULL AUTO_INCREMENT, PRIMARY KEY (a))'), $db->error);
            self::assertSame('app', self::value($db, 'DATABASE()'));
        }
    }

    public function testAFileThatCannotBeOpenedIsAnErrorOfTheConnection(): void
    {
        $db = new Mysqli(sys_get_temp_dir() . '/missing/' . bin2hex(random_bytes(4)) . '/app.sqlite');

        self::assertSame(2002, $db->connect_errno);
        self::assertStringContainsString('unable to open database file', (string) $db->connect_error);
    }

    public function testANewStatementDiscardsPendingBatches(): void
    {
        $db = self::connection();
        foreach (['begin_transaction', 'commit', 'rollback', 'REAL_QUERY'] as $method) {
            self::assertTrue($db->multi_query('SELECT 1; INSERT INTO t VALUES ' . self::rows(4000)));
            self::assertTrue($db->more_results());
            self::assertTrue($method === 'REAL_QUERY' ? $db->$method('SELECT 2') : $db->$method());
            self::assertFalse($db->more_results());
        }
        self::assertSame('2', $db->store_result()->fetch_column());
    }

    public function testWithoutAutocommitTheApplicationStillOpensItsTransactions(): void
    {
        $db = self::connection();

        self::assertTrue($db->autocommit(false));
        self::assertSame('0', self::value($db, 'COUNT(*)', 'FROM t'));
        self::assertFalse($db->engine()->inTransaction());
    }

    /** Another PHP, because the class is a global one. */
    public function testTheGlobalClassTakesThePlaceOfTheExtension(): void
    {
        $file = dirname(__DIR__, 2) . '/mysqli.php';
        $code = 'try { require $argv[1]; } catch (LogicException $e) { exit($e->getMessage()); }'
            . ' $db = new mysqli(":memory:"); echo $db instanceof mysqli ? "mysqli " : "", $db->query("SELECT 1 + 1 AS n")->fetch_assoc()["n"], " ", MYSQLI_USE_RESULT;';
        exec(escapeshellarg(PHP_BINARY) . ' -d xdebug.mode=off -r ' . escapeshellarg($code) . ' ' . escapeshellarg($file), $output, $status);

        self::assertSame(0, $status);
        self::assertSame(
            [extension_loaded('mysqli') ? 'Turn off the mysqli extension: its class is the one that the application would use.' : 'mysqli 2 1'],
            $output,
        );
    }
}
