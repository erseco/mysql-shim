<?php

declare(strict_types=1);

use MysqlShim\Engine;

// php tests/stream/bench.php <installed copy> <buffered|cursor|pdo> <rows> <bytes per row>
[$script, $dist, $mode, $rowCount, $rowBytes] = $argv + [null, null, null, null, null];
if (!in_array($mode, ['buffered', 'cursor', 'pdo'], true) || !is_dir((string) $dist)
    || filter_var($rowCount, FILTER_VALIDATE_INT) === false || filter_var($rowBytes, FILTER_VALIDATE_INT) === false
    || (int) $rowCount < 1 || (int) $rowBytes < 1) {
    fwrite(STDERR, "Usage: php $script <installed copy> <buffered|cursor|pdo> <rows> <bytes per row>\n");
    exit(2);
}
require $dist . '/autoload.php';
$engine = Engine::open(':memory:', ['translator' => $dist . '/translator/load.php']);
$pdo = $engine->pdo();
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_NUM);
$pdo->exec('CREATE TABLE payload (id INTEGER PRIMARY KEY, label TEXT)');
$insert = $pdo->prepare('INSERT INTO payload VALUES (?, ?)');
$payload = str_repeat('x', (int) $rowBytes);
$pdo->beginTransaction();
for ($i = 1; $i <= (int) $rowCount; ++$i) {
    $insert->execute([$i, $payload]);
}
$pdo->commit();
unset($insert, $payload);
$engine->query('SELECT id FROM payload WHERE id = 0');
$engine->cursor('SELECT id FROM payload WHERE id = 0')->close();
$pdo->query('SELECT id FROM payload WHERE id = 0')->closeCursor();

if (function_exists('memory_reset_peak_usage')) {
    memory_reset_peak_usage();
}
$startMemory = memory_get_usage();
$start = hrtime(true);
$sql = 'SELECT id, label FROM payload ORDER BY id';
$rows = match ($mode) {
    'buffered' => $engine->query($sql)->rows,
    'cursor' => $engine->cursor($sql),
    'pdo' => $pdo->query($sql),
};
$hash = hash_init('sha256');
$count = 0;
$first = null;
foreach ($rows as $row) {
    $first ??= hrtime(true);
    hash_update($hash, serialize($row));
    ++$count;
}
if ($rows instanceof \MysqlShim\Cursor) {
    $rows->close();
} elseif ($rows instanceof \PDOStatement) {
    $rows->closeCursor();
}
$end = hrtime(true);
if ($count !== (int) $rowCount) {
    throw new RuntimeException("Expected $rowCount rows, got $count");
}
$usage = function_exists('getrusage') ? getrusage() : false;
echo json_encode([
    'mode' => $mode,
    'rows' => $count,
    'bytesPerRow' => (int) $rowBytes,
    'php' => PHP_VERSION,
    'sqlite' => $pdo->getAttribute(PDO::ATTR_SERVER_VERSION),
    'firstRowMs' => round(($first - $start) / 1e6, 3),
    'totalMs' => round(($end - $start) / 1e6, 3),
    'extraPeakPhpBytes' => function_exists('memory_reset_peak_usage') ? memory_get_peak_usage() - $startMemory : null,
    'peakAllocatedPhpBytes' => memory_get_peak_usage(true),
    'processPeakBytes' => $usage && PHP_OS_FAMILY !== 'Emscripten'
        ? $usage['ru_maxrss'] * (PHP_OS_FAMILY === 'Darwin' ? 1 : 1024) : null,
    'digest' => hash_final($hash),
], JSON_THROW_ON_ERROR), "\n";
