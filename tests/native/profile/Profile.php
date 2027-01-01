<?php

declare(strict_types=1);

namespace MysqlSqliteBridge;

/** Loaded only by an instrumented, disposable copy. Nested time belongs to the innermost category. */
final class Profile
{
    private static array $calls = [];
    private static array $ns = [];
    public static int $accounted = 0;
    public static string $trigger = 'other';

    public static function count(string $key): void
    {
        self::$calls[$key] = (self::$calls[$key] ?? 0) + 1;
    }

    public static function end(string $key, int $start, int $before): void
    {
        $exclusive = hrtime(true) - $start - (self::$accounted - $before);
        self::$accounted += $exclusive;
        self::$ns[$key] = (self::$ns[$key] ?? 0) + $exclusive;
        self::count($key);
    }

    public static function report(): array
    {
        return ['calls' => self::$calls, 'ms' => array_map(static fn (int $ns): float => $ns / 1e6, self::$ns)];
    }

    public static function callback(string $key, callable $call): \Closure
    {
        // Reflection keeps SQLite's weak scalar coercion when invoking a typed PHP callback.
        $function = new \ReflectionFunction($call(...));

        return static function (...$args) use ($key, $function) {
            $before = self::$accounted;
            $start = hrtime(true);
            try {
                return $function->invokeArgs($args);
            } finally {
                self::end($key, $start, $before);
            }
        };
    }

    public static function query(\PDO $pdo, string $sql, array $params = []): \PDOStatement
    {
        return self::execute(self::prepare($pdo, $sql), $params);
    }

    public static function prepare(\PDO $pdo, string $sql): \PDOStatement
    {
        $before = self::$accounted;
        $start = hrtime(true);
        try {
            return $pdo->prepare($sql);
        } finally {
            self::end('prepare', $start, $before);
        }
    }

    public static function execute(\PDOStatement $statement, ?array $params): \PDOStatement
    {
        $before = self::$accounted;
        $start = hrtime(true);
        try {
            $statement->execute($params);

            return $statement;
        } finally {
            self::end('execute', $start, $before);
        }
    }
}
