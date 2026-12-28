<?php

declare(strict_types=1);

namespace MysqlShim\Tests\Mysqlnd;

use MysqlShim\Engine;
use MysqlShim\Numbers;
use MysqlShim\ParameterBinder;
use MysqlShim\QueryException;
use MysqlShim\SqlScanner;

final class Session
{
    public static ?\WeakReference $last = null;
    public static int $pulls = 0;
    private array $pending = [];

    public readonly Engine $engine;

    private function __construct(
        private readonly string $path,
        private readonly string $database,
        private readonly bool $installer,
    ) {
        if (!$installer) {
            $this->engine = $this->connect();
        }
        self::$last = \WeakReference::create($this);
    }

    public static function open(string $database): ?self
    {
        $path = getenv('MYSQL_SQLITE_BRIDGE_PATH', true);
        $target = getenv('MYSQL_SQLITE_BRIDGE_DBNAME', true);
        $installer = $database === '' && defined('MYSQL_SQLITE_BRIDGE_INSTALL') && MYSQL_SQLITE_BRIDGE_INSTALL === true;
        if (!$path || ($path !== ':memory:' && !str_starts_with($path, '/')) || str_contains($path, ';')
            || !$target || !preg_match('/^[a-zA-Z0-9_]+$/D', $target)
            || ($installer ? $path === ':memory:' : $database !== $target)) {
            return null;
        }

        return new self($path, $target, $installer);
    }

    public function __destruct()
    {
        // Engine callbacks form cycles. Release a writer at disconnect, before cycle collection.
        if (isset($this->engine) && $this->engine->inTransaction()) {
            $this->engine->query('ROLLBACK');
        }
    }

    private function connect(): Engine
    {
        $options = defined('MYSQL_SQLITE_BRIDGE_OPTIONS') ? MYSQL_SQLITE_BRIDGE_OPTIONS : [];

        return Engine::open($this->path, ['database' => $this->database, 'mysql_version' => 80400]
            + $options + ['pragmas' => ['journal_mode = WAL', 'synchronous = NORMAL']]);
    }

    public static function number(float $value, bool $exact): string
    {
        return Numbers::text($value, $exact);
    }

    /** Read the original statement once. PDO SQLite before 8.5 can report an error as a short result. */
    public static function read(\PDOStatement $cursor, bool $all): array|false|null
    {
        try {
            if (!$all) {
                ++self::$pulls;
            }
            $data = $all ? $cursor->fetchAll(\PDO::FETCH_NUM) : $cursor->fetch(\PDO::FETCH_NUM);
            if (($all || $data === false) && !in_array($cursor->errorCode(), [null, \PDO::ERR_NONE], true)) {
                return null;
            }

            return $data;
        } catch (\PDOException) {
            return null;
        }
    }

    public function countParams(string $sql): int
    {
        $count = 0;
        SqlScanner::replaceOutsideLiterals($sql, static function (string $plain) use (&$count): string {
            $count += substr_count($plain, '?');

            return $plain;
        });

        return $count;
    }

    /** A null statement advances a batch. Only an explicit mysqli multi_query enables it. */
    public function run(?string $sql, array|bool $params): array
    {
        try {
            if ($sql !== null) {
                if (str_contains($sql, ';')) {
                    $statements = SqlScanner::split($sql);
                    if (!$statements || ($params !== true && count($statements) !== 1)) {
                        throw new QueryException('Expected one statement', '42000', 1064);
                    }
                    $this->pending = array_reverse($statements);
                    $sql = array_pop($this->pending);
                }
            } else {
                $sql = array_pop($this->pending) ?? throw new QueryException('No next result', 'HY000', 2014);
            }
            // The FacturaScripts installer starts with no selected database.
            if ($this->installer) {
                if ($params === false && $sql === "CREATE DATABASE IF NOT EXISTS $this->database") {
                    try {
                        $this->engine ??= $this->connect();
                    } catch (\PDOException) {
                        throw new QueryException('Could not create the configured database', 'HY000', 1006);
                    }

                    return [false, 0, [], [], 0, 0, false, []];
                }
                if ($params !== false || !isset($this->engine) || $sql !== "SHOW TABLES FROM $this->database") {
                    throw new QueryException('No database selected', '3D000', 1046);
                }
            }
            // Text protocol has no bindings. SQLite would silently substitute NULL.
            if (!is_array($params) && str_contains($sql, '?') && $this->countParams($sql) > 0) {
                throw new QueryException('Unexpected parameter marker', '42000', 1064);
            }
            // The caller chooses store_result or use_result only after mysqli_real_query.
            // Keep the statement open just for the form used by EasyAdmin's table export.
            $deferred = $params === false && str_starts_with($sql, 'SELECT * FROM `')
                && preg_match('~^SELECT \* FROM `[A-Za-z0-9_]+`$~D', $sql) === 1
                && property_exists($this->engine, 'deferRows');
            if ($deferred) {
                $this->engine->deferRows = true;
            }
            try {
                $result = $this->engine->query(is_array($params) ? ParameterBinder::bind($sql, $params) : $sql);
            } finally {
                if ($deferred) {
                    $this->engine->deferRows = false;
                }
            }

            return [$this->engine->inTransaction(), 0, $result->columns, $result->cursor ?? $result->rows, $result->affectedRows, $result->insertId, (bool) $this->pending, $result->computed];
        } catch (QueryException $error) {
            $this->pending = [];

            return [isset($this->engine) && $this->engine->inTransaction(), $error->errno, $error->sqlState, $error->getMessage()];
        }
    }
}
