<?php

declare(strict_types=1);

namespace MysqlSqliteBridge\Tests;

use MysqlSqliteBridge\Engine;
use MysqlSqliteBridge\Statistics;
use PHPUnit\Framework\TestCase;

final class StatisticsTest extends TestCase
{
    private string $file;
    private \PDO $pdo;

    protected function setUp(): void
    {
        $this->file = (string) tempnam(sys_get_temp_dir(), 'shim');
        $this->pdo = $this->connect();
        $this->pdo->exec('CREATE TABLE small (id INTEGER PRIMARY KEY, name TEXT)');
        $this->pdo->exec('CREATE INDEX small_name ON small (name)');
        $this->pdo->exec("INSERT INTO small VALUES (1, 'a'), (2, 'b')");
        $this->pdo->exec('CREATE TABLE large (id INTEGER PRIMARY KEY, a INT, b INT, t TEXT)');
        $this->pdo->exec('CREATE INDEX large_a ON large (a)');
        $this->pdo->exec('CREATE INDEX large_b ON large (b)');
    }

    protected function tearDown(): void
    {
        unset($this->pdo);
        unlink($this->file);
    }

    private function connect(): \PDO
    {
        // As the engine does. From PHP 8.5 on, the other way has the old names of the methods, with a warning.
        return method_exists(\PDO::class, 'connect') ? \PDO::connect('sqlite:' . $this->file) : new \PDO('sqlite:' . $this->file);
    }

    /** With 1 KB in each row. In "a" there is only one value, and in "b" all of them are different. */
    private function grow(int $rows): void
    {
        $this->pdo->exec("WITH RECURSIVE s (n) AS (SELECT 1 UNION ALL SELECT n + 1 FROM s WHERE n < $rows) INSERT INTO large (a, b, t) SELECT 1, n + (SELECT COUNT(*) FROM large), printf('%.1000c', 'x') FROM s");
    }

    /** @return array<string, string> */
    private function statistics(): array
    {
        return $this->pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE name = 'sqlite_stat1'")->fetchColumn() == 0
            ? [] : $this->pdo->query('SELECT COALESCE(idx, tbl), stat FROM sqlite_stat1 ORDER BY 1')->fetchAll(\PDO::FETCH_KEY_PAIR);
    }

    private function plan(string $sql): string
    {
        return implode("\n", $this->connect()->query('EXPLAIN QUERY PLAN ' . $sql)->fetchAll(\PDO::FETCH_COLUMN, 3));
    }

    public function testAFileOfOneMegabyteGetsThem(): void
    {
        $this->grow(200);
        Statistics::refresh($this->pdo);
        self::assertSame([], $this->statistics());

        $this->grow(1800);
        $this->pdo->exec('CREATE INDEX large_ab ON large (a, b)');
        $this->pdo->exec('CREATE TABLE plain AS SELECT id FROM large');
        Statistics::refresh($this->pdo);
        // An index with one value for 2,000 rows is a little worse than SQLite supposes, and a small table has none.
        $statistics = $this->statistics();
        self::assertGreaterThan(500, (int) $statistics['mysql_shim_pages']);
        unset($statistics['mysql_shim_pages']);
        self::assertSame(['large_a', 'large_ab', 'large_b'], array_keys($statistics));
        self::assertMatchesRegularExpression('~^1048576 1\d,1048576 1\d 1,1048576 1$~D', implode(',', $statistics));
        self::assertStringContainsString('INDEX small_name', $this->plan("SELECT id FROM small WHERE name = 'a'"));
        self::assertStringContainsString('INDEX large_a', $this->plan('SELECT t FROM large WHERE a = 1'));
    }

    public function testTheyAreMadeAgainWhenTheFileIsTwiceAsLarge(): void
    {
        $this->grow(2000);
        Statistics::refresh($this->pdo);
        $before = $this->statistics();
        self::assertStringContainsString('INDEX large_b', $this->plan('SELECT t FROM large WHERE a = 1 AND b = 2'));
        $other = $this->connect();
        $version = $other->query('PRAGMA data_version')->fetchColumn();
        Statistics::refresh($this->pdo);
        self::assertSame($version, $other->query('PRAGMA data_version')->fetchColumn());

        $this->grow(1000);
        Statistics::refresh($this->pdo);
        self::assertSame($before, $this->statistics());

        $this->grow(1100);
        Statistics::refresh($this->pdo);
        self::assertNotSame($before, $this->statistics());
        self::assertEquals($this->pdo->query('PRAGMA page_count')->fetchColumn(), $this->statistics()['mysql_shim_pages']);
    }

    /** Another program may have made them, and they say how small a table is. */
    public function testTheOnesOfAnotherProgramAreMadeAgain(): void
    {
        $this->grow(2000);
        $this->pdo->exec('ANALYZE');
        self::assertSame(['2000 2000', '2 1'], [$this->statistics()['large_a'], $this->statistics()['small_name']]);
        Statistics::refresh($this->pdo);
        self::assertSame(['large_a', 'large_b', 'mysql_shim_pages'], array_keys($this->statistics()));
        self::assertMatchesRegularExpression('~^1048576 1\d$~D', $this->statistics()['large_a']);
    }

    public function testHowBadAnIndexIs(): void
    {
        self::assertSame([1, 9, 10, 11, 11, 12, 12, 13, 18, 27], array_map(Statistics::softened(...), [1, 9, 10, 11, 20, 21, 30, 80, 2000, 1000000]));
    }

    /** With 1, 10, 30 and 1,000 rows for each value. */
    public function testTheBetterOfTwoBadIndexesStaysTheBetterOne(): void
    {
        $this->pdo->exec('CREATE TABLE t (id INTEGER PRIMARY KEY, one INT, ten INT, thirty INT, thousand INT, x TEXT)');
        foreach (['thousand', 'thirty', 'ten', 'one'] as $column) {
            $this->pdo->exec("CREATE INDEX t_$column ON t ($column)");
        }
        $this->pdo->exec("WITH RECURSIVE s (n) AS (SELECT 0 UNION ALL SELECT n + 1 FROM s WHERE n < 5999) INSERT INTO t SELECT n, n, n / 10, n / 30, n / 1000, printf('%.400c', 'x') FROM s");
        Statistics::refresh($this->pdo);
        $each = array_map(static fn (string $stat): int => (int) explode(' ', $stat)[1], array_intersect_key($this->statistics(), ['t_one' => 1, 't_ten' => 1, 't_thirty' => 1, 't_thousand' => 1]));
        self::assertSame([1, 10], [$each['t_one'], $each['t_ten']]);
        self::assertGreaterThan($each['t_ten'], $each['t_thirty']);
        self::assertGreaterThan($each['t_thirty'], $each['t_thousand']);
        self::assertLessThan(20, $each['t_thousand']);
        self::assertStringContainsString('INDEX t_thirty', $this->plan('SELECT x FROM t WHERE thousand = 1 AND thirty = 40'));
    }

    public function testNobodyWaitsForAConnectionThatIsWriting(): void
    {
        $this->grow(2000);
        $writer = $this->connect();
        $writer->exec('BEGIN IMMEDIATE');
        $start = hrtime(true);
        Statistics::refresh($this->pdo);
        self::assertLessThan(1e9, hrtime(true) - $start);
        $writer->exec('COMMIT');
        self::assertSame([], $this->statistics());
    }

    /** It only shows when they are saved. */
    public function testAConnectionThatIsReadingLeavesNothingHalfDone(): void
    {
        $this->grow(2000);
        $reader = $this->connect();
        $reading = $reader->query('SELECT id FROM large');
        $reading->fetch();
        Statistics::refresh($this->pdo);
        self::assertTrue($this->pdo->beginTransaction());
        $this->pdo->rollBack();
        $reading = null;
        self::assertSame([], $this->statistics());
    }

    public function testTheTransactionOfAnotherIsNotTouched(): void
    {
        $this->grow(2000);
        $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_SILENT);
        $this->pdo->exec('BEGIN');
        $this->pdo->exec('DELETE FROM small');
        Statistics::refresh($this->pdo);
        self::assertSame(\PDO::ERRMODE_SILENT, $this->pdo->getAttribute(\PDO::ATTR_ERRMODE));
        $this->pdo = $this->connect();
        self::assertSame([], $this->statistics());
        self::assertEquals(2, $this->pdo->query('SELECT COUNT(*) FROM small')->fetchColumn());
    }

    public function testTheTimeoutStaysAsItWas(): void
    {
        $this->grow(2000);
        $this->pdo->exec('PRAGMA busy_timeout = 1234');
        Statistics::refresh($this->pdo);
        self::assertEquals([1234, 400], [$this->pdo->query('PRAGMA busy_timeout')->fetchColumn(), $this->pdo->query('PRAGMA analysis_limit')->fetchColumn()]);
        self::assertNotSame([], $this->statistics());
    }

    public function testAFileThatCannotBeWritten(): void
    {
        $this->grow(2000);
        $this->pdo->exec('PRAGMA query_only = 1');
        Statistics::refresh($this->pdo);
        self::assertSame([], $this->statistics());
        self::assertTrue($this->pdo->beginTransaction());
    }

    public function testAFileThatIsNotADatabase(): void
    {
        file_put_contents($other = $this->file . '-other', str_repeat('This is not a database. ', 100));
        try {
            $pdo = new \PDO('sqlite:' . $other);
            $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_WARNING);
            Statistics::refresh($pdo);
            self::assertSame(\PDO::ERRMODE_WARNING, $pdo->getAttribute(\PDO::ATTR_ERRMODE));
        } finally {
            unlink($other);
        }
    }

    public function testAnEngineMakesThemAtItsEnd(): void
    {
        $this->grow(2000);
        $engine = Engine::open($this->file, ['translator' => MYSQL_SHIM_TRANSLATOR]);
        $engine->query('CREATE TABLE t (id INT)');
        self::assertSame([], $this->statistics());
        unset($engine);
        gc_collect_cycles();
        self::assertNotSame([], $this->statistics());

        self::assertSame([['large'], ['small'], ['t']], Engine::open($this->file, ['translator' => MYSQL_SHIM_TRANSLATOR])->query('SHOW TABLES')->rows);
    }
}
