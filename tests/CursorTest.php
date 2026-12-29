<?php

declare(strict_types=1);

namespace MysqlSqliteBridge\Tests;

use MysqlSqliteBridge\Cursor;
use MysqlSqliteBridge\QueryException;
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
