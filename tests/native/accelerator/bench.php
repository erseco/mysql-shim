<?php

declare(strict_types=1);

use MysqlShim\Collations;
use MysqlShim\Functions;
use MysqlShim\PassthroughPolicy;
use MysqlShim\Rewriter;
use MysqlShim\ScannedSql;
use MysqlShim\SqlScanner;

require __DIR__ . '/../../../autoload.php';

if (!isset($argv[1]) || !is_file($argv[1])) {
    throw new RuntimeException('Supply the path of the measured module for its build identifier');
}

function cpu(): int
{
    $usage = getrusage();

    return ($usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec']) * 1000000
        + $usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec'];
}

/** Warm both implementations twice. Alternate which runs first in each pair. */
function measure(Closure $portable, Closure $native, int $loops = 1): array
{
    for ($i = 0; $i < 2; ++$i) {
        if (serialize($portable()) !== serialize($native())) {
            throw new RuntimeException('Different answers');
        }
    }

    $runs = ['php' => $portable, 'native' => $native];
    $samples = [];
    for ($i = 0; $i < 30; ++$i) {
        foreach ($runs as $name => $run) {
            $cpu = cpu();
            $wall = hrtime(true);
            for ($n = 0; $n < $loops; ++$n) {
                $run();
            }
            $samples[$name]['wall'][] = round((hrtime(true) - $wall) / (1000 * $loops), 3);
            $samples[$name]['cpu'][] = round((cpu() - $cpu) / $loops, 3);
        }
        $runs = array_reverse($runs, true);
    }
    foreach ($samples as $name => $sample) {
        $sorted = $sample['wall'];
        sort($sorted);
        $samples[$name]['median'] = round(($sorted[14] + $sorted[15]) / 2, 3);
        $samples[$name]['p95'] = $sorted[28];
    }

    return ['loops' => $loops] + $samples;
}

$measurements = [];
$statements = ['read' => 'SELECT id, label FROM items WHERE id = 42',
    'write' => "UPDATE items SET label = 'A\\'s', code = 'x' WHERE id = 42;",
    'join' => 'SELECT i.id, t.name FROM items i JOIN tags t ON i.tag = t.id WHERE i.id = 42 ORDER BY i.id',
    'nested' => "SELECT UPPER(COALESCE(label, 'No label')) FROM items WHERE id IN (1, 2, 3)",
    'batch' => 'INSERT INTO items (id, label) VALUES ' . implode(',', array_map(static fn (int $i): string => "($i, 'Item $i')", range(1, 500)))];
foreach ($statements as $name => $sql) {
    $loops = $name === 'batch' ? 8 : 5000;
    $measurements["scan-$name"] = measure(
        static fn (): ScannedSql => SqlScanner::scan($sql),
        static fn (): ScannedSql => new ScannedSql(...mysql_sqlite_bridge_scan($sql)),
        $loops,
    );
}

// Measure only the two groups of patterns the C prefilter can bypass.
$skeletons = array_map(static fn (string $sql): string => SqlScanner::scan($sql)->skeleton, $statements);
unset($skeletons['batch']);
foreach (['RISKY' => PassthroughPolicy::class, 'EXPRESSIONS' => Rewriter::class] as $constant => $class) {
    $patterns = (new ReflectionClass($class))->getConstant($constant);
    $classify = static function (bool $native) use ($patterns, $constant, $skeletons): int {
        $matched = 0;
        foreach ($skeletons as $skeleton) {
            if ($native && mysql_sqlite_bridge_classify($skeleton, $constant === 'EXPRESSIONS')) {
                continue;
            }
            foreach ($patterns as $pattern) {
                if (preg_match($pattern, $skeleton) === 1) {
                    ++$matched;
                    break;
                }
            }
        }

        return $matched;
    };
    $measurements[strtolower($constant) . '-four'] = measure(static fn (): int => $classify(false), static fn (): int => $classify(true), 500);
}

$php = method_exists(PDO::class, 'connect') ? PDO::connect('sqlite::memory:') : new PDO('sqlite::memory:');
Functions::register($php);
Collations::register($php);
$native = mysql_sqlite_bridge_open('sqlite::memory:', 3);
$labels = ['Águila', 'straße', 'á', 'Ελλάδα', 'الإسكندرية', 'Ítem', 'Nandu', 'Zebra', '東京', 'ñu'];
foreach ([$php, $native] as $db) {
    $db->exec('CREATE TABLE items (id INTEGER PRIMARY KEY, label TEXT, mixed TEXT)');
    $insert = $db->prepare('INSERT INTO items VALUES (?, ?, ?)');
    $db->beginTransaction();
    for ($i = 1; $i <= 20000; ++$i) {
        $suffix = ($i * 7919) % 20000;
        $insert->execute([$i, "Item $suffix", $labels[$suffix % count($labels)] . " $suffix"]);
    }
    $db->commit();
}
foreach (['label', 'mixed'] as $column) {
    $queries = ['collate-fold' => "SELECT id FROM items ORDER BY $column COLLATE mysql_fold, id LIMIT 50",
        'collate-bin' => "SELECT id FROM items ORDER BY $column COLLATE utf8mb4_bin, id LIMIT 50",
        'sort-fold' => "SELECT id FROM items ORDER BY mysql_fold($column), id LIMIT 50"];
    foreach (['lower', 'upper', 'mysql_soundex'] as $fn) {
        $queries[$fn] = "SELECT SUM(LENGTH($fn($column))) FROM items";
    }
    foreach ($queries as $name => $sql) {
        $measurements["$name-$column"] = measure(
            static fn (): array => $php->query($sql)->fetchAll(PDO::FETCH_NUM),
            static fn (): array => $native->query($sql)->fetchAll(PDO::FETCH_NUM),
        );
    }
}
$stats = mysql_sqlite_bridge_stats();
foreach (['scans', 'classifications', 'plain', 'functions', 'comparisons', 'unicode'] as $counter) {
    if (!$stats[$counter]) {
        throw new RuntimeException("No $counter");
    }
}
echo json_encode([
    'backend' => ['php', 'native'], 'unit' => 'us per call', 'php' => PHP_VERSION,
    'module_sha256' => hash_file('sha256', $argv[1]), 'module_bytes' => filesize($argv[1]),
    'sqlite' => $php->getAttribute(PDO::ATTR_SERVER_VERSION), 'opcache' => (bool) ini_get('opcache.enable_cli'),
    'platform' => PHP_OS . ' ' . php_uname('m'), 'integer_bytes' => PHP_INT_SIZE, 'peak_php_bytes' => memory_get_peak_usage(),
    'stats' => $stats, 'samples' => $measurements,
], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), "\n";
