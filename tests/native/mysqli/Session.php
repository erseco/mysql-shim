<?php

declare(strict_types=1);

namespace MysqlShim\Tests\Mysqli;

use MysqlShim\Engine;
use MysqlShim\Numbers;
use MysqlShim\ParameterBinder;
use MysqlShim\QueryException;
use MysqlShim\SqlScanner;

/** The PHP boundary for the isolated mysqli extension. Never included by the library. */
final class Session
{
    public static ?\WeakReference $last = null;
    private array $pending = [];

    public readonly Engine $engine;

    private function __construct(
        private readonly string $path,
        private readonly string $database,
        private readonly bool $installer,
    ) {
        if (!$this->installer) {
            $this->engine = $this->connect();
        }
        self::$last = \WeakReference::create($this);
    }

    public static function open(string $database): ?self
    {
        $path = getenv('MYSQL_SQLITE_BRIDGE_PATH', true);
        $allowed = getenv('MYSQL_SQLITE_BRIDGE_DBNAME', true);
        $installer = $database === '' && defined('MYSQL_SQLITE_BRIDGE_INSTALL') && MYSQL_SQLITE_BRIDGE_INSTALL === true;
        if (!$path || ($path !== ':memory:' && !str_starts_with($path, '/')) || str_contains($path, ';')
            || !$allowed || !preg_match('/^[a-zA-Z0-9_]+$/D', $allowed)
            || ($installer ? $path === ':memory:' : $database !== $allowed)) {
            return null;
        }
        try {
            return new self($path, $allowed, $installer);
        } catch (\PDOException) {
            return null;
        }
    }

    private function connect(): Engine
    {
        $options = ['database' => $this->database, 'mysql_version' => 80400] + (defined('MYSQL_SQLITE_BRIDGE_OPTIONS') ? MYSQL_SQLITE_BRIDGE_OPTIONS : []);
        if (defined('MYSQL_SHIM_TRANSLATOR')) {
            $options['translator'] = MYSQL_SHIM_TRANSLATOR;
        }

        return Engine::open($this->path, $options);
    }

    public function __destruct()
    {
        if (isset($this->engine) && $this->engine->inTransaction()) {
            $this->engine->query('ROLLBACK');
        }
    }

    public function diagnostics(): array
    {
        return [
            'module' => phpversion('mysqli'), 'php' => PHP_VERSION, 'integer_bytes' => PHP_INT_SIZE,
            'sqlite' => isset($this->engine) ? $this->engine->pdo()->getAttribute(\PDO::ATTR_SERVER_VERSION) : null,
            'routes' => isset($this->engine) ? $this->engine->stats() : null,
        ];
    }

    public static function parameters(string $sql): int
    {
        if (count(SqlScanner::split($sql)) !== 1) {
            return -1;
        }
        $count = 0;
        $named = false;
        SqlScanner::replaceOutsideLiterals($sql, static function (string $plain) use (&$count, &$named): string {
            $named = $named || preg_match('~(?<![:A-Za-z0-9_]):[A-Za-z_]~', $plain);
            $count += substr_count($plain, '?');

            return $plain;
        });

        return $named ? -1 : $count;
    }

    /** Normalize parameters on each execute. The statement owns the bound references. */
    private static function bind(string $sql, array $binding): string
    {
        [$types, $values, $chunks] = $binding;
        $params = $binary = [];
        foreach ($values as $i => $value) {
            $type = $types[$i];
            $binary[$i] = $type === 'b';
            $value = $chunks[$i] ?? $value;
            if ($value !== null && !is_scalar($value)) {
                throw new QueryException('Expected scalar values or null.', 'HY093', 2031);
            }
            $params[$i] = $value === null ? null : match ($type) {
                'i' => (int) $value,
                'd' => (float) $value,
                's', 'b' => (string) $value,
            };
        }

        return ParameterBinder::bind($sql, $params, $binary);
    }

    public static function number(float $value, bool $exact): string
    {
        return Numbers::text($value, $exact);
    }

    /** One response per statement. The C side takes references to the original row and column arrays. */
    public function execute(string $sql, ?array $binding): array
    {
        if (str_contains($sql, ';') && count(SqlScanner::split($sql)) !== 1) {
            return [1064, '42000', 'Use multi_query for multiple statements.'];
        }
        // FacturaScripts' installer opens a connection without selecting a schema. Only
        // these two exact commands are meaningful here. SQL never supplies a file name.
        if ($this->installer) {
            $command = rtrim($sql, "; \t\r\n");
            if ($binding === null && $command === "CREATE DATABASE IF NOT EXISTS $this->database") {
                try {
                    $this->engine ??= $this->connect();
                } catch (\PDOException) {
                    return [1006, 'HY000', 'Cannot create the explicitly configured SQLite file'];
                }

                return [0, [], [], [], 0, 0, $this->pending !== []];
            }
            if ($binding !== null || !isset($this->engine) || $command !== "SHOW TABLES FROM $this->database") {
                $this->pending = [];

                return [1046, '3D000', 'No database selected'];
            }
        }
        try {
            $result = $this->engine->query($binding === null ? $sql : self::bind($sql, $binding));

            return [0, $result->columns, $result->rows, $result->computed, $result->affectedRows, $result->insertId, $this->pending !== []];
        } catch (QueryException $error) {
            $this->pending = [];

            return [$error->errno, $error->sqlState, $error->getMessage()];
        }
    }

    public function batch(string $sql): array
    {
        $this->pending = SqlScanner::split($sql);

        return $this->next();
    }

    public function next(): array
    {
        if (!$this->pending) {
            return [1065, '42000', 'Query was empty'];
        }

        return $this->execute(array_shift($this->pending), null);
    }
}
