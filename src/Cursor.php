<?php

declare(strict_types=1);

namespace MysqlSqliteBridge;

/** One SQLite statement, consumed once without retaining earlier rows. */
final class Cursor implements \IteratorAggregate
{
    /** Runs when no row will be read: at the end, or when the cursor is closed or gone. */
    public ?\Closure $atEnd = null;

    /** @param \Closure(): void|null $ended Runs when the last row has been read, and throws if the rows were not all of them. */
    public function __construct(
        private ?\PDOStatement $statement,
        public readonly array $columns,
        public readonly array $computed,
        /** @var array<int, array{int, bool}> See Result::withDecimals(). */
        private readonly array $decimals = [],
        private readonly ?\Closure $ended = null,
    ) {}

    public function fetch(): array|false
    {
        if ($this->statement === null) {
            return false;
        }
        try {
            $row = $this->statement->fetch(\PDO::FETCH_NUM);
        } catch (\Throwable $error) {
            $this->close();
            throw $error instanceof \PDOException ? QueryException::from($error) : $error;
        }
        if ($row !== false) {
            return $this->decimals === [] ? $row : Result::withDecimals($row, $this->decimals);
        }
        // Before PHP 8.5 a failed SQLite step can look like the end of the result.
        $error = $this->statement->errorInfo();
        $this->close();
        if (($error[0] ?? \PDO::ERR_NONE) !== \PDO::ERR_NONE) {
            throw new QueryException((string) ($error[2] ?? 'The row could not be read'), (string) $error[0], (int) ($error[1] ?? 1105));
        }
        if ($this->ended !== null) {
            ($this->ended)();
        }

        return false;
    }

    public function close(): void
    {
        $statement = $this->statement;
        $this->statement = null;
        $statement?->closeCursor();
        [$atEnd, $this->atEnd] = [$this->atEnd, null];
        if ($atEnd !== null) {
            $atEnd();
        }
    }

    public function getIterator(): \Traversable
    {
        try {
            while (($row = $this->fetch()) !== false) {
                yield $row;
            }
        } finally {
            $this->close();
        }
    }

    public function __destruct()
    {
        $this->close();
    }
}
