<?php

declare(strict_types=1);

namespace MysqlSqliteBridge\Tests;

use MysqlSqliteBridge\Cursor;
use MysqlSqliteBridge\Engine;
use MysqlSqliteBridge\QueryException;
use MysqlSqliteBridge\Result;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CursorTest extends TestCase
{
    public function testClosingAndInterruptedIterationReleaseTheStatement(): void
    {
        $statement = new CursorStatement([[1], [2]]);
        $cursor = new Cursor($statement, ['id'], [false]);
        foreach ($cursor as $row) {
            self::assertSame([1], $row);
            break;
        }
        self::assertSame(1, $statement->closes);
        self::assertFalse($cursor->fetch());

        $statement = new CursorStatement([[1]]);
        $cursor = new Cursor($statement, ['id'], [false]);
        self::assertSame([1], $cursor->fetch());
        self::assertFalse($cursor->fetch());
        self::assertSame(1, $statement->closes);

        $statement = new CursorStatement([[1]]);
        $cursor = new Cursor($statement, ['id'], [false]);
        unset($cursor);
        self::assertSame(1, $statement->closes);
    }

    public function testADecimalIsWrittenWithItsScaleWhenARowIsFetched(): void
    {
        $rows = [[1.5, 2, null, 'x', 1.239, 0.1], [0.125, -3, 4.5, 2.5, 7.0, 0.2]];
        $cursor = new Cursor(new CursorStatement($rows), ['a', 'b', 'c', 'd', 'e', 'f'], [], [0 => 2, 1 => 1, 2 => 3, 3 => 2, 4 => 2]);
        self::assertSame(['1.50', '2.0', null, 'x', '1.24', 0.1], $cursor->fetch());
        self::assertSame(['0.13', '-3.0', '4.500', '2.50', '7.00', 0.2], $cursor->fetch());
        self::assertFalse($cursor->fetch());

        $cursor = new Cursor(new CursorStatement($rows), ['a', 'b', 'c', 'd', 'e', 'f'], []);
        self::assertSame($rows, iterator_to_array($cursor));
    }

    public function testPlainNamesQuotedLiteralsAndAliasesInOneResult(): void
    {
        $pdo = mysql_shim_test_pdo();
        $sql = "SELECT 1 AS id, 'it''s', '' AS ``, 'x' || 'y', 2 AS `old_name`, 'old_name', 3 AS `'line'\n`";
        foreach ([false, true] as $stream) {
            $result = Result::read($pdo->query($sql), [], ['old_name' => 'new_name'], $stream);
            self::assertSame(['id', "it's", '', "'x' || 'y'", 'new_name', 'old_name', "'line'\n"], $result->columns);
            self::assertSame([[1, "it's", '', 'xy', 2, 'old_name', 3]], $result instanceof Cursor ? iterator_to_array($result) : $result->rows);
        }
    }

    /** @return iterable<string, array{list<int|string|null>, list<mixed>}> */
    public static function scalesProvider(): iterable
    {
        yield 'whole decimals and integers' => [['0', 0, '0', 0], ['2', 2.5, '4', 4.25]];
        yield 'one for each column' => [[2, null, 0, 3], ['1.50', 2.5, 3.5, '4.250']];
        yield 'more digits than the scale' => [[0, 0, 1, 1], [1.5, 2.5, '3.5', '4.3']];
        yield 'fewer than the columns' => [[2, 2, 2], [1.5, 2.5, 3.5, 4.25]];
        yield 'more than the columns' => [[2, 2, 2, 2, 2], [1.5, 2.5, 3.5, 4.25]];
        yield 'none' => [[], [1.5, 2.5, 3.5, 4.25]];
        yield 'before a star' => [[2, '*'], ['1.50', 2.5, 3.5, 4.25]];
        yield 'after a star' => [['*', 3], [1.5, 2.5, 3.5, '4.250']];
        yield 'around a star' => [[2, '*', 1, 3], ['1.50', 2.5, '3.5', '4.250']];
        yield 'around a star without columns' => [[2, 1, '*', 1, 3], ['1.50', '2.5', '3.5', '4.250']];
        yield 'around two stars' => [[2, '*', 5, '*', 3], ['1.50', 2.5, 3.5, '4.250']];
        yield 'more than the columns around a star' => [[2, 2, 2, '*', 2, 2], [1.5, 2.5, 3.5, 4.25]];
        yield 'a DOUBLE' => [[-1, -2, 2, 2], [1.5, 2.5, '3.50', '4.25']];
    }

    /** @param list<int|string|null> $scales */
    #[DataProvider('scalesProvider')]
    public function testTheScalesOfAStatementGoToTheColumnsOfItsResult(array $scales, array $row): void
    {
        $pdo = mysql_shim_test_pdo();
        $sql = 'SELECT 1.5 AS a, 2.5 AS b, 3.5 AS c, 4.25 AS d';

        self::assertSame([$row], Result::read($pdo->query($sql), [], [], false, $scales)->rows);
        self::assertSame([$row], iterator_to_array(Result::read($pdo->query($sql), [], [], true, $scales)));
    }

    /** A scale is never taken by the name of a column: it may be the name of another one. */
    public function testTheColumnsOfAStarThatIsNotKnownAreLeftAsTheyAre(): void
    {
        $engine = Engine::open(':memory:', ['translator' => MYSQL_SHIM_TRANSLATOR]);
        $engine->query('CREATE TABLE t (id INT, price DECIMAL(10,2), rate DECIMAL(15,6), n INT)');
        $engine->query('INSERT INTO t VALUES (1, 1.5, 2, 3)');
        $pdo = $engine->pdo();
        $sql = 'SELECT 0.5 AS price, t.*, rate AS price, 0.25 AS rate FROM t';

        // Only the values around the star, by their places.
        self::assertSame([['0.500', 1, 1.5, 2.0, 3, 2.0, '0.2500']], Result::read($pdo->query($sql), [], [], false, [3, '*', null, 4])->rows);
        self::assertSame([['0.500', 1, 1.5, 2.0, 3, 2.0, '0.2500']], iterator_to_array(Result::read($pdo->query($sql), [], [], true, [3, '*', null, 4])));
        // And none without the scales: the statement was not read.
        self::assertSame([[0.5, 1, 1.5, 2.0, 3, 2.0, 0.25]], Result::read($pdo->query($sql))->rows);
    }

    public function testStatementErrorAfterFetchIsNotReportedAsEndOfRows(): void
    {
        $statement = new CursorStatement([], ['HY000', 10, 'disk I/O error']);
        $cursor = new Cursor($statement, [], []);
        try {
            $cursor->fetch();
            self::fail('The failed read must throw');
        } catch (QueryException $error) {
            self::assertSame('HY000', $error->sqlState);
            self::assertSame(10, $error->errno);
            self::assertSame('disk I/O error', $error->getMessage());
        }
        self::assertSame(1, $statement->closes);
        self::assertFalse($cursor->fetch());

        $incomplete = new CursorStatement([], ['HY000']);
        try {
            (new Cursor($incomplete, [], []))->fetch();
            self::fail('An incomplete SQLite error must still fail');
        } catch (QueryException $error) {
            self::assertSame('The row could not be read', $error->getMessage());
            self::assertSame(1105, $error->errno);
        }
    }

    public function testThrownFetchErrorsReleaseTheStatement(): void
    {
        foreach ([new \RuntimeException('consumer failed'), new \PDOException('read failed')] as $failure) {
            $statement = new CursorStatement([$failure]);
            $cursor = new Cursor($statement, [], []);
            try {
                $cursor->fetch();
                self::fail('The exception must be propagated');
            } catch (\RuntimeException $error) {
                self::assertSame($failure, $failure instanceof \PDOException ? $error->getPrevious() : $error);
            }
            self::assertSame(1, $statement->closes);
            self::assertFalse($cursor->fetch());
        }
    }
}

final class CursorStatement extends \PDOStatement
{
    public int $closes = 0;

    /** @param list<list<mixed>|\Throwable> $rows */
    public function __construct(private array $rows, private array $error = ['00000', null, null]) {}

    public function fetch(int $mode = \PDO::FETCH_DEFAULT, int $cursorOrientation = \PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        $row = array_shift($this->rows);
        if ($row instanceof \Throwable) {
            throw $row;
        }

        return $row ?? false;
    }

    public function errorInfo(): array
    {
        return $this->error;
    }

    public function closeCursor(): bool
    {
        ++$this->closes;
        return true;
    }
}
