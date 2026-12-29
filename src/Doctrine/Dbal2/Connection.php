<?php

declare(strict_types=1);

namespace MysqlSqliteBridge\Doctrine\Dbal2;

use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Driver\ServerInfoAwareConnection;
use Doctrine\DBAL\ParameterType;
use MysqlSqliteBridge\Cursor;
use MysqlSqliteBridge\Engine;
use MysqlSqliteBridge\ParameterBinder;
use MysqlSqliteBridge\QueryException;
use MysqlSqliteBridge\Result;
use MysqlSqliteBridge\SqlScanner;

/**
 * Doctrine DBAL 2 driver connection on top of the engine.
 */
final class Connection implements DriverConnection, ServerInfoAwareConnection
{
    // PDO::MYSQL_ATTR_USE_BUFFERED_QUERY is absent when pdo_mysql is not loaded.
    private const MYSQL_BUFFERED_QUERY = 1000;

    private int $lastInsertId = 0;
    /** @var \WeakReference<Result>|null */
    private ?\WeakReference $firstRowset = null;
    private ?QueryException $lastError = null;
    private bool $buffered = true;

    public function __construct(private readonly Engine $engine) {}

    public function engine(): Engine
    {
        return $this->engine;
    }

    /** Run one SELECT without keeping its rows, or with them when the engine has the answer itself. */
    public function select(string $sql): Cursor|Result
    {
        try {
            $result = $this->engine->select($sql);
        } catch (QueryException $error) {
            throw $this->failed($error);
        }
        $this->lastError = null;
        // An open SELECT has no ID of its own. The engine keeps LAST_INSERT_ID().
        $this->firstRowset = null;
        $this->lastInsertId = 0;

        return $result;
    }

    public function failed(QueryException $error): Exception
    {
        $this->lastError = $error;

        return Exception::from($error);
    }

    public function buffered(): bool
    {
        return $this->buffered;
    }

    /**
     * Run what an application sends in one call. If it holds several statements, the result
     * is that of the first one, as pdo_mysql gives it.
     *
     * @param bool $reportAll Whether an error in the other statements is reported: PDO::exec()
     *                        does it, and PDO::query() does not.
     *
     * @throws Exception
     */
    public function run(string $sql, bool $reportAll = false): Result
    {
        $statements = str_contains($sql, ';') ? SqlScanner::split($sql) : [];
        if (count($statements) < 2) {
            return $this->runOne($sql);
        }

        $first = $this->runOne(array_shift($statements));
        try {
            foreach ($statements as $statement) {
                $this->runOne($statement);
            }
        } catch (Exception $e) {
            if ($reportAll) {
                throw $e;
            }
        }

        if (!$reportAll) {
            // query() exposes the first ID until the statement releases its result.
            // Give even a cached schema answer its own lifetime. Rows are shared.
            $first = clone $first;
            $this->firstRowset = \WeakReference::create($first);
        }

        return $first;
    }

    /**
     * Run one statement and remember what a client would ask about afterwards.
     *
     * @throws Exception
     */
    private function runOne(string $sql): Result
    {
        try {
            $result = $this->engine->query($sql);
        } catch (QueryException $e) {
            throw $this->failed($e);
        }
        $this->lastError = null;
        $this->firstRowset = null;
        // PDO reports the current statement's ID. The engine keeps LAST_INSERT_ID() for the session.
        $this->lastInsertId = $result->insertId;

        return $result;
    }

    /**
     * {@inheritdoc}
     */
    public function prepare($sql)
    {
        return new Statement($this, (string) $sql);
    }

    /**
     * {@inheritdoc}
     */
    public function query()
    {
        $statement = $this->prepare((string) func_get_arg(0));
        $statement->execute();

        return $statement;
    }

    /**
     * {@inheritdoc}
     */
    public function quote($value, $type = ParameterType::STRING)
    {
        return ParameterBinder::literal((string) $value, $type === ParameterType::BINARY || $type === ParameterType::LARGE_OBJECT);
    }

    /**
     * {@inheritdoc}
     *
     * @return int
     */
    public function exec($sql)
    {
        return $this->run((string) $sql, true)->affectedRows;
    }

    /**
     * {@inheritdoc}
     *
     * @return string
     */
    public function lastInsertId($name = null)
    {
        return (string) ($this->firstRowset?->get()->insertId ?? $this->lastInsertId);
    }

    /**
     * {@inheritdoc}
     */
    public function beginTransaction()
    {
        $this->run('START TRANSACTION');

        return true;
    }

    /**
     * {@inheritdoc}
     */
    public function commit()
    {
        $this->run('COMMIT');

        return true;
    }

    /**
     * {@inheritdoc}
     */
    public function rollBack()
    {
        $this->run('ROLLBACK');

        return true;
    }

    public function inTransaction(): bool
    {
        // Not our own flag: a statement that changes a table ends the transaction.
        return $this->engine->inTransaction();
    }

    /**
     * {@inheritdoc}
     */
    public function errorCode()
    {
        return $this->lastError?->sqlState;
    }

    /**
     * {@inheritdoc}
     */
    public function errorInfo()
    {
        return $this->lastError === null
            ? ['00000', null, null]
            : [$this->lastError->sqlState, $this->lastError->errno, $this->lastError->getMessage()];
    }

    /**
     * {@inheritdoc}
     */
    public function getServerVersion()
    {
        return explode('-', (string) $this->getAttribute(\PDO::ATTR_SERVER_VERSION))[0];
    }

    /**
     * The PDO attributes an application may read from the wrapped connection,
     * as pdo_mysql would answer them. Anything else is null.
     */
    public function getAttribute(int $attribute): string|bool|null
    {
        return match ($attribute) {
            self::MYSQL_BUFFERED_QUERY => $this->buffered,
            \PDO::ATTR_SERVER_VERSION => (string) $this->engine->query('SELECT VERSION()')->rows[0][0],
            \PDO::ATTR_CLIENT_VERSION => 'MySQL SQLite Bridge on SQLite ' . $this->engine->pdo()->getAttribute(\PDO::ATTR_SERVER_VERSION),
            \PDO::ATTR_DRIVER_NAME => 'mysql',
            default => null,
        };
    }

    /** The MySQL buffering option selects a cursor for eligible reads; other options are accepted as before. */
    public function setAttribute(int $attribute, mixed $value): bool
    {
        if ($attribute === self::MYSQL_BUFFERED_QUERY) {
            $this->buffered = (bool) $value;
        }
        return true;
    }

    /**
     * {@inheritdoc}
     */
    public function requiresQueryForServerVersion()
    {
        return true;
    }
}
