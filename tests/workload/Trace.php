<?php

declare(strict_types=1);

namespace MysqlSqliteBridge;

/** Not part of the library: instrument.php copies it into an installed copy. */
final class Trace
{
    private const FILE = __TRACE__;

    /** Why SQLite refused the direct attempt of the statement that is running. */
    public static ?string $refused = null;
    private static ?string $request = null;

    /** @param \Closure(string): (Result|Cursor) $run */
    public static function record(Engine $engine, string $sql, \Closure $run): Result|Cursor
    {
        self::$request ??= bin2hex(random_bytes(4));
        self::$refused = null;
        $before = $engine->stats();
        $entry = ['request' => self::$request, 'step' => trim((string) @file_get_contents(self::FILE . '.step'))];
        $entry += mb_check_encoding($sql, 'UTF-8') ? ['sql' => $sql] : ['base64' => base64_encode($sql)];
        $start = hrtime(true);
        try {
            $result = $run($sql);
            $entry['ms'] = (hrtime(true) - $start) / 1e6;
            $entry += $result instanceof Cursor ? ['cursor' => true] : ['rows' => count($result->rows), 'affected' => $result->affectedRows, 'id' => $result->insertId];

            return $result;
        } catch (QueryException $e) {
            $entry['ms'] = (hrtime(true) - $start) / 1e6;
            $entry['error'] = [$e->errno, $e->sqlState, $e->getMessage()];
            throw $e;
        } finally {
            $entry['path'] = array_key_first(array_filter($engine->stats(), static fn (int $n, string $path): bool => $n > $before[$path], ARRAY_FILTER_USE_BOTH));
            $entry['refused'] = self::$refused;
            $entry['peak'] = memory_get_peak_usage();
            $entry['from'] = self::callers();
            @file_put_contents(self::FILE, json_encode(array_filter($entry, static fn (mixed $v): bool => $v !== null && $v !== ''), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX);
        }
    }

    /** @return list<string> The nearest calls outside the library and the database layers of the applications. */
    private static function callers(): array
    {
        $calls = [];
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 40) as $call) {
            $file = strtr($call['file'] ?? '', '\\', '/');
            if ($file !== '' && !str_starts_with($file, dirname(__DIR__) . '/') && preg_match('~/mysql-shim/|/lib/dml/|/lib/ddl/|/doctrine/(?:dbal|orm)/|/Base/DataBase|mysqli\.php$~', $file) !== 1) {
                $calls[] = implode('/', array_slice(explode('/', $file), -3)) . ':' . ($call['line'] ?? 0);
            }
        }

        return array_slice($calls, 0, 3);
    }
}
