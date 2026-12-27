<?php

declare(strict_types=1);

use MysqlShim\Engine;
use MysqlShim\Profile;
use MysqlShim\QueryException;
use MysqlShim\SqlScanner;

require __DIR__ . '/observed.php';
// The parent keeps the selected statements in a private pipe, in trace order, with duplicates.
if ($argv[2] === '--select') {
    foreach (read_trace($argv[3]) as $entry) {
        $skeleton = SqlScanner::scan($entry['sql'])->skeleton;
        if (searches($skeleton) && !preg_match('~;\s*\S|\bINTO\b~i', $skeleton)) {
            echo base64_encode($entry['sql']), "\n";
        }
    }
    exit;
}

[, $copy, $database, $snapshot, $mode, $rounds] = $argv;
$diagnostic = (int) $rounds === 0;
if ($diagnostic !== class_exists(Profile::class)) {
    throw new RuntimeException('Keep callback instrumentation out of the timing runs');
}
if (!is_file($snapshot) || extension_loaded('mysql_sqlite_bridge') !== ($mode !== 'php')) {
    throw new RuntimeException('Unexpected fixture or backend');
}
if (function_exists('opcache_get_status') && opcache_get_status(false)) {
    throw new RuntimeException('Unexpected OPcache');
}

$queries = array_map('base64_decode', file('php://stdin', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
if (!$queries) {
    throw new RuntimeException('No search queries');
}

$engine = Engine::open($snapshot, ['database' => $database, 'mysql_version' => 80400,
    'pragmas' => ['journal_mode=WAL', 'synchronous=NORMAL', 'query_only=ON']]);
$db = $engine->pdo();
if ($db->query('PRAGMA journal_mode')->fetchColumn() !== 'wal' || $db->query('PRAGMA synchronous')->fetchColumn() !== 1
    || $db->query('PRAGMA query_only')->fetchColumn() !== 1) {
    throw new RuntimeException('Unexpected SQLite settings');
}
$stats = static fn (): array => $mode === 'php' ? [] : mysql_sqlite_bridge_stats();
if ($mode !== 'php' && ($stats()['connections'] !== 1 || isset($stats()['native_unicode']) !== ($mode === 'native'))) {
    throw new RuntimeException('Unexpected accelerator');
}
$samples = [];
for ($i = -1; $i < max(1, (int) $rounds); ++$i) {
    if ($diagnostic && $i === 0) {
        $initial = Profile::report()['calls'];
    }
    $hash = hash_init('sha256');
    $rows = $elapsed = 0;
    $errors = [];
    $before = $stats();
    foreach ($queries as $sql) {
        try {
            $start = $diagnostic ? 0 : hrtime(true);
            $result = $engine->query($sql);
            if (!$diagnostic) {
                $elapsed += hrtime(true) - $start;
            }
            $rows += count($result->rows);
            hash_update($hash, serialize([$result->columns, $result->rows]));
        } catch (QueryException $error) {
            $errors[$error->errno] = ($errors[$error->errno] ?? 0) + 1;
            hash_update($hash, serialize([$error->sqlState, $error->errno]));
        }
    }
    $after = $stats();
    $current = hash_final($hash);
    $expected ??= $current;
    if ($expected !== $current) {
        throw new RuntimeException('Unstable search answers');
    }
    if (!$diagnostic && $i >= 0) {
        $samples[] = $elapsed / 1e6;
    }
}
$counters = [];
foreach (['comparisons', 'functions', 'unicode', 'native_folds', 'native_unicode'] as $name) {
    if (isset($after[$name])) {
        $counters[$name] = $after[$name] - $before[$name];
    }
}
$callbacks = null;
if ($diagnostic) {
    $callbacks = ['php_scalars' => 0, 'php_comparisons' => 0, 'php_scalar_folds' => 0, 'native_fallbacks' => $counters['unicode'] ?? 0];
    foreach (Profile::report()['calls'] as $name => $count) {
        $count -= $initial[$name] ?? 0;
        if (str_starts_with($name, 'cmp:')) {
            $callbacks['php_comparisons'] += $count;
        } elseif (str_starts_with($name, 'fn:')) {
            $callbacks['php_scalars'] += $count;
            if ($name === 'fn:mysql_fold') {
                $callbacks['php_scalar_folds'] += $count;
            }
        }
    }
    $callbacks['total'] = $callbacks['php_scalars'] + $callbacks['php_comparisons'] + $callbacks['native_fallbacks'];
}
$rss = getrusage()['ru_maxrss'];
echo json_encode(['searches' => count($queries), 'php' => PHP_VERSION, 'sqlite' => $db->getAttribute(PDO::ATTR_SERVER_VERSION),
    'peak_php_bytes' => memory_get_peak_usage(), 'peak_rss_bytes' => $rss * (PHP_OS === 'Darwin' ? 1 : 1024)]
    + compact('rows', 'errors', 'expected', 'samples', 'counters', 'callbacks'), JSON_THROW_ON_ERROR), "\n";
