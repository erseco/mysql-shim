<?php

declare(strict_types=1);

namespace MysqlShim;

/** One SQLite statement, consumed once without retaining earlier rows. */
final class Cursor implements \IteratorAggregate
{
    public function __construct(
        private ?\PDOStatement $statement,
        public readonly array $columns,
        public readonly array $computed,
    ) {}

    public function fetch(): array|false
    {
        if ($this->statement === null) {
            return false;
        }
        try {
            $row = $this->statement->fetch(\PDO::FETCH_NUM);
        } catch (\PDOException $error) {
            $this->close();
            throw QueryException::from($error);
        }
        $error = $this->statement->errorInfo();
        if (($error[0] ?? \PDO::ERR_NONE) !== \PDO::ERR_NONE) {
            $this->close();
            throw new QueryException((string) ($error[2] ?? 'The row could not be read'), (string) $error[0], (int) ($error[1] ?? 1105));
        }
        if ($row === false) {
            $this->close();
        }

        return $row;
    }

    public function close(): void
    {
        $statement = $this->statement;
        $this->statement = null;
        $statement?->closeCursor();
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
