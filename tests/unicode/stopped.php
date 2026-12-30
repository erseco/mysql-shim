<?php

declare(strict_types=1);

/**
 * Runs statements in a PHP that does not come back from a comparator: see tests/BrokenCollationsTest.php.
 *
 *     php tests/unicode/stopped.php <translator> <file> <direct> <how> <statements before> <statement> <statements at shutdown>
 *
 * The comparator of utf8mb4_unicode_ci is the one of the library, and its fourth comparison of the statement stops PHP in
 * the way that <how> says. Statements are separated by a semicolon. It prints "finished" if the statement comes back, and
 * what the ones at shutdown answer. The statement "migrateCollations" is the call of the engine.
 */

use MysqlSqliteBridge\Collations;
use MysqlSqliteBridge\Engine;

require __DIR__ . '/../../autoload.php';

[, $translator, $file, $direct, $how, $before, $statement, $after] = $argv;
$engine = Engine::open($file, ['translator' => $translator, 'database' => 'app', 'passthrough' => (bool) $direct, 'mysql_collations' => true]);

if ($how === 'a signal') {
    pcntl_async_signals(true);
    // As core_shutdown_manager of Moodle.
    pcntl_signal(SIGTERM, static fn () => exit(1));
}

$left = null;
$compare = (new ReflectionMethod(Collations::class, 'exact'))->invoke(null, 'unicode_ci');
$stop = static function () use ($how): void {
    if ($how === 'a signal') {
        posix_kill((int) getmypid(), SIGTERM);
    } elseif ($how === 'the memory limit') {
        ini_set('memory_limit', (string) (memory_get_usage(true) + 4_000_000));
        str_repeat('x', 100_000_000);
    } elseif ($how === 'the time limit') {
        set_time_limit(1);
    }
    // The signal and the time limit come here.
    for (;;);
};
$comparator = static function (string $a, string $b) use ($compare, $stop, &$left): int {
    if ($left !== null && --$left === 0) {
        $stop();
    }

    return $compare($a, $b);
};
$pdo = $engine->pdo();
$pdo instanceof \Pdo\Sqlite ? $pdo->createCollation('mysql_unicode_ci', $comparator) : $pdo->sqliteCreateCollation('mysql_unicode_ci', $comparator);

register_shutdown_function(static function () use ($engine, $after, &$left): void {
    $left = null;
    foreach (array_filter(explode(';', $after)) as $sql) {
        try {
            echo $engine->query($sql)->affectedRows, ' ';
        } catch (Throwable $e) {
            echo $e->getMessage(), ' ';
        }
    }
});

foreach (array_filter(explode(';', $before)) as $sql) {
    $engine->query($sql);
}
$left = 4;
$statement === 'migrateCollations' ? $engine->migrateCollations() : $engine->query($statement);
echo 'finished ';
