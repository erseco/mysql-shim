<?php

declare(strict_types=1);

/**
 * What a connection that never compares with a collation of collations/ pays for having them: the time to register
 * the collations, to open an engine, to create a table of the release, and to write and read it. "first" and "asked"
 * are for a connection with the option: the first one of a process, which reads the files of collations/, and the
 * ones that come after it. Run it in two checkouts of the library, one before the change and one after it, and compare:
 *
 *     php tests/unicode/connect.php
 *     node tests/unicode/wasm.mjs 8.3 connect.php
 *
 * It prints one line of JSON with the median of each, in microseconds.
 */

namespace MysqlSqliteBridge\Tests\Unicode;

use MysqlSqliteBridge\Collations;
use MysqlSqliteBridge\Engine;

require_once __DIR__ . '/../../autoload.php';

/** @param \Closure(): (\Closure(): mixed) $prepare Gives what is timed, after what is not. */
$median = static function (int $times, \Closure $prepare): float {
    $took = [];
    for ($i = 0; $i < $times; ++$i) {
        $work = $prepare();
        $start = hrtime(true);
        $work();
        $took[] = hrtime(true) - $start;
    }
    sort($took);

    return round($took[intdiv($times, 2)] / 1000, 2);
};

$columns = implode(', ', array_map(static fn (int $n): string => 'c' . $n . ' VARCHAR(40)', range(1, 20)));
$table = static fn (string $name): string => 'CREATE TABLE ' . $name . ' (id INT AUTO_INCREMENT PRIMARY KEY, ' . $columns . ', KEY (c1)) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
$engine = static function () use ($table): Engine {
    $engine = Engine::open(':memory:', ['database' => 'app']);
    // The first table of a connection also pays for the tables of the translator.
    $engine->query($table('warm'));

    return $engine;
};

echo json_encode([
    'php' => PHP_VERSION,
    'register' => $median(20000, static function (): \Closure {
        $pdo = method_exists(\PDO::class, 'connect') ? \PDO::connect('sqlite::memory:') : new \PDO('sqlite::memory:');

        return static fn () => Collations::register($pdo);
    }),
    'open' => $median(2000, static fn (): \Closure => static fn (): Engine => Engine::open(':memory:', ['database' => 'app'])),
    'first' => $median(1, static fn (): \Closure => static fn (): Engine => Engine::open(':memory:', ['database' => 'app', 'mysql_collations' => true])),
    'asked' => $median(2000, static fn (): \Closure => static fn (): Engine => Engine::open(':memory:', ['database' => 'app', 'mysql_collations' => true])),
    'create' => $median(300, static function () use ($engine, $table): \Closure {
        $open = $engine();

        return static fn () => $open->query($table('t'));
    }),
    'use' => $median(300, static function () use ($engine): \Closure {
        $open = $engine();

        return static function () use ($open): void {
            for ($i = 0; $i < 50; ++$i) {
                $open->query("INSERT INTO warm (c1, c2) VALUES ('name " . $i . "', 'x')");
                $open->query("SELECT id FROM warm WHERE c1 = 'NAME " . $i . "'");
            }
        };
    }),
], JSON_THROW_ON_ERROR), "\n";
