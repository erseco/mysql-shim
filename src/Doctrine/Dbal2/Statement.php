<?php

declare(strict_types=1);

namespace MysqlSqliteBridge\Doctrine\Dbal2;

use Doctrine\DBAL\Driver\Result as DriverResult;
use Doctrine\DBAL\Driver\Statement as DriverStatement;
use Doctrine\DBAL\Driver\StatementIterator;
use Doctrine\DBAL\FetchMode;
use Doctrine\DBAL\ParameterType;
use MysqlSqliteBridge\Cursor;
use MysqlSqliteBridge\ParameterBinder;
use MysqlSqliteBridge\QueryException;
use MysqlSqliteBridge\Result;
use MysqlSqliteBridge\SqlScanner;

/**
 * A statement whose parameters are written into the SQL when it runs, as the
 * MySQL drivers do when they emulate prepared statements.
 *
 * @implements \IteratorAggregate<mixed, mixed>
 */
final class Statement implements \IteratorAggregate, DriverStatement, DriverResult
{
    /** @var array<int|string, mixed> */
    private array $values = [];
    /** @var array<int|string, bool> */
    private array $binary = [];
    /** @var list<string> */
    private array $columns = [];
    private ?Result $result = null;
    private ?Cursor $cursor = null;
    private int $position = 0;
    private int $affectedRows = 0;
    private int $fetchMode = FetchMode::MIXED;

    public function __construct(private readonly Connection $connection, private readonly string $sql) {}

    /**
     * {@inheritdoc}
     */
    public function bindValue($param, $value, $type = ParameterType::STRING)
    {
        $this->values[$param] = match (true) {
            $value === null => null,
            $type === ParameterType::INTEGER => (int) $value,
            $type === ParameterType::BOOLEAN => (bool) $value,
            default => $value,
        };
        $this->binary[$param] = $type === ParameterType::BINARY || $type === ParameterType::LARGE_OBJECT;

        return true;
    }

    /**
     * {@inheritdoc}
     */
    public function bindParam($param, &$variable, $type = ParameterType::STRING, $length = null)
    {
        $this->values[$param] = &$variable;
        $this->binary[$param] = $type === ParameterType::BINARY || $type === ParameterType::LARGE_OBJECT;

        return true;
    }

    /**
     * {@inheritdoc}
     */
    public function execute($params = null)
    {
        if ($this->cursor !== null) {
            $this->free();
        }
        $values = $this->values;
        $binary = $this->binary;
        if ($params !== null) {
            // Like PDO: a list is numbered from one, and every value is a string.
            $values = array_is_list($params) && $params !== [] ? array_combine(range(1, count($params)), $params) : $params;
            $binary = [];
        }

        try {
            $sql = ParameterBinder::bind($this->sql, $values, $binary);
        } catch (QueryException $e) {
            throw Exception::from($e);
        }
        if (!$this->connection->buffered() && preg_match('~^\s*SELECT\b~i', SqlScanner::scan($sql)->skeleton) === 1
            && count(SqlScanner::split($sql)) === 1) {
            $this->result = null;
            $result = $this->connection->select($sql);
        } else {
            $result = $this->connection->run($sql);
        }
        $this->columns = $result->columns;
        if ($result instanceof Cursor) {
            $this->cursor = $result;
            $this->affectedRows = 0;

            return true;
        }
        $this->result = $result;
        $this->affectedRows = $result->hasRows ? count($result->rows) : $result->affectedRows;
        $this->position = 0;

        return true;
    }

    /**
     * {@inheritdoc}
     *
     * @return int
     */
    public function rowCount()
    {
        return $this->affectedRows;
    }

    /**
     * {@inheritdoc}
     */
    public function columnCount()
    {
        return count($this->columns);
    }

    /**
     * {@inheritdoc}
     */
    public function closeCursor()
    {
        $this->free();

        return true;
    }

    public function free(): void
    {
        $this->cursor?->close();
        $this->cursor = null;
        $this->result = null;
        $this->position = 0;
    }

    /**
     * {@inheritdoc}
     */
    public function setFetchMode($fetchMode, $arg2 = null, $arg3 = null)
    {
        $this->fetchMode = (int) $fetchMode;

        return true;
    }

    /**
     * {@inheritdoc}
     */
    public function fetch($fetchMode = null, $cursorOrientation = \PDO::FETCH_ORI_NEXT, $cursorOffset = 0)
    {
        if ($this->cursor !== null) {
            if ($cursorOrientation !== \PDO::FETCH_ORI_NEXT || $cursorOffset !== 0) {
                throw new \InvalidArgumentException('An unbuffered result only supports forward reads.');
            }
            $row = $this->fetchCursor($this->cursor);
            return $row === false ? false : $this->shape($row, $fetchMode ?? $this->fetchMode);
        }
        if (!isset($this->result->rows[$this->position])) {
            return false;
        }

        return $this->shape($this->result->rows[$this->position++], $fetchMode ?? $this->fetchMode);
    }

    /**
     * {@inheritdoc}
     */
    public function fetchAll($fetchMode = null, $fetchArgument = null, $ctorArgs = null)
    {
        $mode = $fetchMode ?? $this->fetchMode;
        $all = [];
        if ($this->cursor !== null) {
            while (($row = $this->fetchCursor($this->cursor)) !== false) {
                $all[] = $mode === FetchMode::COLUMN ? ($row[(int) $fetchArgument] ?? null) : $this->shape($row, $mode);
            }
            return $all;
        }
        while (isset($this->result->rows[$this->position])) {
            $row = $this->result->rows[$this->position++];
            $all[] = $mode === FetchMode::COLUMN ? ($row[(int) $fetchArgument] ?? null) : $this->shape($row, $mode);
        }

        return $all;
    }

    /**
     * {@inheritdoc}
     */
    public function fetchColumn($columnIndex = 0)
    {
        if ($this->cursor !== null) {
            $row = $this->fetchCursor($this->cursor);
            return $row === false ? false : ($row[$columnIndex] ?? null);
        }
        if (!isset($this->result->rows[$this->position])) {
            return false;
        }

        return $this->result->rows[$this->position++][$columnIndex] ?? null;
    }

    /**
     * {@inheritdoc}
     */
    public function fetchNumeric()
    {
        return $this->fetch(FetchMode::NUMERIC);
    }

    /**
     * {@inheritdoc}
     */
    public function fetchAssociative()
    {
        return $this->fetch(FetchMode::ASSOCIATIVE);
    }

    /**
     * {@inheritdoc}
     */
    public function fetchOne()
    {
        return $this->fetchColumn();
    }

    /**
     * {@inheritdoc}
     */
    public function fetchAllNumeric(): array
    {
        return $this->fetchAll(FetchMode::NUMERIC);
    }

    /**
     * {@inheritdoc}
     */
    public function fetchAllAssociative(): array
    {
        return $this->fetchAll(FetchMode::ASSOCIATIVE);
    }

    /**
     * {@inheritdoc}
     */
    public function fetchFirstColumn(): array
    {
        return $this->fetchAll(FetchMode::COLUMN);
    }

    /**
     * {@inheritdoc}
     *
     * @return string|null
     */
    public function errorCode()
    {
        return $this->connection->errorCode();
    }

    /**
     * {@inheritdoc}
     */
    public function errorInfo()
    {
        return $this->connection->errorInfo();
    }

    public function getIterator(): \Traversable
    {
        return $this->cursor === null ? new StatementIterator($this) : $this->iterate($this->cursor);
    }

    private function iterate(Cursor $cursor): \Generator
    {
        try {
            while (($row = $this->fetchCursor($cursor)) !== false) {
                yield $this->shape($row, $this->fetchMode);
            }
        } finally {
            $cursor->close();
        }
    }

    /**
     * @param list<mixed> $row
     */
    private function shape(array $row, int $mode): mixed
    {
        if ($mode === FetchMode::NUMERIC) {
            return $row;
        }
        if ($mode === FetchMode::COLUMN) {
            return $row[0] ?? null;
        }

        $named = [];
        foreach ($row as $i => $value) {
            if ($mode === FetchMode::MIXED) {
                $named[$i] = $value;
            }
            $named[$this->columns[$i]] = $value;
        }
        if ($mode === FetchMode::STANDARD_OBJECT) {
            return (object) $named;
        }
        if ($mode === FetchMode::ASSOCIATIVE || $mode === FetchMode::MIXED) {
            return $named;
        }

        throw new \InvalidArgumentException('Unsupported fetch mode ' . $mode . '.');
    }

    private function fetchCursor(Cursor $cursor): array|false
    {
        try {
            return $cursor->fetch();
        } catch (QueryException $error) {
            throw $this->connection->failed($error);
        }
    }
}
