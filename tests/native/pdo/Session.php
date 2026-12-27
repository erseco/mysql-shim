<?php

declare(strict_types=1);

namespace MysqlShim\Tests\Native;

use MysqlShim\Engine;
use MysqlShim\ParameterBinder;
use MysqlShim\QueryException;
use MysqlShim\Result;
use MysqlShim\SqlScanner;

/** Explicit preload for an isolated test process. No registration in the package. */
final class Session
{
    public bool $inTransaction = false;
    public int $insertId = 0;

    private function __construct(private readonly Engine $engine) {}

    public static function open(string $dsn): self
    {
        $database = getenv('MYSQL_SQLITE_BRIDGE_DBNAME', true);
        $path = getenv('MYSQL_SQLITE_BRIDGE_PATH', true);
        if (!$database || !preg_match('/^[a-zA-Z0-9_]+$/D', $database)
            || !$path || ($path !== ':memory:' && !str_starts_with($path, '/')) || str_contains($path, ';')) {
            throw new \PDOException('Configure an explicit database and SQLite file for the experiment.');
        }

        $allowed = [
            'host' => ['localhost', '127.0.0.1'],
            'dbname' => [$database],
            'port' => ['3306'],
            'charset' => ['utf8mb4', 'utf8'],
        ];
        foreach (explode(';', rtrim($dsn, ';')) as $field) {
            [$key, $value] = explode('=', $field, 2) + [1 => ''];
            if (!in_array($value, $allowed[$key] ?? [], true)) {
                throw new \PDOException('Unsupported or duplicate field in experimental PDO DSN.');
            }
            unset($allowed[$key]);
        }
        if (isset($allowed['host']) || isset($allowed['dbname'])) {
            throw new \PDOException('Both localhost and the configured database are required.');
        }

        $options = ['database' => $database] + (defined('MYSQL_SQLITE_BRIDGE_OPTIONS') ? MYSQL_SQLITE_BRIDGE_OPTIONS : []);
        if (defined('MYSQL_SHIM_TRANSLATOR')) {
            $options['translator'] = MYSQL_SHIM_TRANSLATOR;
        }

        return new self(Engine::open($path, $options));
    }

    /** Return only SQL failures to PDO. Let all other exceptions propagate. */
    public function run(string $sql, bool|array $action): Result|QueryException
    {
        try {
            if (is_array($action)) {
                $sql = self::bind($sql, $action);
            }
            $statements = str_contains($sql, ';') ? SqlScanner::split($sql) : [];
            if (count($statements) > 1 && $action !== true) {
                throw new QueryException('Multiple result sets are unsupported.', 'IM001');
            }
            $first = null;
            foreach (count($statements) > 1 ? $statements : [$sql] as $statement) {
                $result = $this->engine->query($statement);
                $first ??= $result;
                $this->insertId = $result->insertId;
            }

            return $first;
        } catch (QueryException $e) {
            return $e;
        } finally {
            // DDL can commit even when execution fails. PDO also checks this flag during shutdown.
            $this->inTransaction = $this->engine->inTransaction();
        }
    }

    /** PDO's generic emulation can replace ? inside a backtick identifier or a # comment. */
    private static function bind(string $sql, array $params): string
    {
        $position = 0;
        $used = [];
        $replace = static function (array $match) use ($params, &$position, &$used): string {
            $key = $match[0] === '?' ? $position++ : $match[0];
            if (!isset($params[$key])) {
                throw new QueryException('Missing bound parameter.', 'HY093', 2031);
            }
            $used[$key] = true;
            [$type, $value] = $params[$key];
            $value = $value === null ? null : match ($type) {
                \PDO::PARAM_NULL => null,
                \PDO::PARAM_INT => (int) $value,
                \PDO::PARAM_BOOL => (bool) $value,
                \PDO::PARAM_LOB => $value,
                \PDO::PARAM_STR => (string) $value,
                default => throw new QueryException('Unsupported parameter type.', 'IM001'),
            };

            return ParameterBinder::literal($value, $type === \PDO::PARAM_LOB);
        };
        $sql = SqlScanner::replaceOutsideLiterals($sql, static fn (string $plain): string => (string) preg_replace_callback(
            '~\?|(?<![:A-Za-z0-9_]):[A-Za-z_][A-Za-z0-9_]*~',
            $replace,
            $plain,
        ));
        if (count($used) !== count($params) || ($position > 0 && $position !== count($params))) {
            throw new QueryException('Extra or mixed bound parameters.', 'HY093', 2031);
        }

        return $sql;
    }

    public static function quote(string $value, bool $binary): string
    {
        return ParameterBinder::literal($value, $binary);
    }

    public function timeout(mixed $seconds): bool
    {
        // sqlite3_busy_timeout receives a signed int in milliseconds.
        return is_int($seconds) && $seconds >= 0 && $seconds <= 2147483
            && $this->engine->pdo()->setAttribute(\PDO::ATTR_TIMEOUT, $seconds);
    }

    public function attribute(int $attribute): string|array|\PDO
    {
        return match ($attribute) {
            \PDO::ATTR_SERVER_VERSION => $this->engine->query('SELECT VERSION()')->rows[0][0],
            \PDO::ATTR_CLIENT_VERSION => 'mysql_sqlite on SQLite ' . $this->engine->pdo()->getAttribute(\PDO::ATTR_SERVER_VERSION),
            10000 => $this->engine->stats(),
            10001 => $this->engine->pdo(),
            default => throw new \InvalidArgumentException('Unsupported driver attribute.'),
        };
    }
}
