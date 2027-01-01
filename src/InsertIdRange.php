<?php

declare(strict_types=1);

namespace MysqlSqliteBridge;

/** @internal The numbers reserved by an INSERT that mixes supplied and generated ids. */
final class InsertIdRange
{
    public ?int $first = null;
    public int $end = 0;
    public int $attempted;
    private int $previous;

    public function __construct(public int $last, private int $left) {}

    public function next(?int $id): int
    {
        $this->previous = $this->last;
        if ($id === null) {
            if ($this->last === PHP_INT_MAX) {
                throw new QueryException('Failed to read auto-increment value from storage engine', 'HY000', 1467);
            }
            $id = ++$this->last;
            $this->first ??= $id;
            // An explicit id can jump past the reservation. InnoDB reserves the unused part again.
            if ($id > $this->end) {
                $this->end = $id + min($this->left - 1, PHP_INT_MAX - $id);
            }
        } else {
            $this->last = max($id, $this->last);
        }
        // Rows preceding the first generated id do not consume the reservation.
        if ($this->end > 0) {
            --$this->left;
        }

        return $this->attempted = $id;
    }

    /** The next row can use a skipped id. The reservation for the whole statement stays. */
    public function skip(): void
    {
        if ($this->first > $this->previous) {
            $this->first = null;
        }
        $this->last = $this->previous;
    }
}
