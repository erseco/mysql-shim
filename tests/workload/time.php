<?php

declare(strict_types=1);

/**
 * Times the statements of a trace on several installed copies of the library, each run in a process of its own:
 *
 *     php tests/workload/time.php <trace> <rounds> <name>=<copy> <name>=<copy> … [--json=<file>]
 *
 * The trace has to start with an empty database. The copies take turns, and all of them have to give the same
 * answers to be compared. "--child" is for the processes that it starts.
 */
if ($argv[1] === '--child') {
    [, , $trace, $copy] = $argv;
    require $copy . '/autoload.php';
    require __DIR__ . '/lib.php';
    $statements = [];
    foreach (read_trace($trace) as $entry) {
        $statements[] = $entry['sql'];
    }
    $file = (string) tempnam(sys_get_temp_dir(), 'shim');
    $cpu = getrusage();
    $start = hrtime(true);
    $engine = MysqlShim\Engine::open($file, ['database' => 'replay', 'mysql_version' => 80400]);
    $answers = hash_init('md5');
    $ms = ['direct' => 0.0, 'translated' => 0.0, 'canned' => 0.0, '' => 0.0];
    $before = $engine->stats();
    $all = [];
    foreach ($statements as $sql) {
        $at = hrtime(true);
        try {
            $result = $engine->query($sql);
            $answer = [$result->columns, $result->rows, $result->affectedRows, $result->insertId];
        } catch (MysqlShim\QueryException $e) {
            $answer = [$e->errno];
        }
        $took = (hrtime(true) - $at) / 1e6;
        $after = $engine->stats();
        $path = (string) array_key_first(array_diff_assoc($after, $before));
        $before = $after;
        $ms[$path] += $took;
        $all[] = $took;
        if (preg_match('~\b(?:NOW|CURRENT_TIMESTAMP|UNIX_TIMESTAMP|RAND|UUID|CURDATE|VERSION)\b|SHOW\s+(?:TABLE\s+STATUS|CREATE)|TABLES\b~i', $sql) !== 1) {
            hash_update($answers, serialize($answer));
        }
    }
    $total = (hrtime(true) - $start) / 1e6;
    $used = getrusage();
    sort($all);
    unlink($file);
    echo json_encode(['total' => $total, 'cpu' => ($used['ru_utime.tv_sec'] - $cpu['ru_utime.tv_sec']) * 1e3 + ($used['ru_utime.tv_usec'] - $cpu['ru_utime.tv_usec']) / 1e3,
        'ms' => $ms, 'stats' => $engine->stats(), 'median' => $all[count($all) >> 1], 'p95' => $all[(int) (count($all) * 0.95)], 'p99' => $all[(int) (count($all) * 0.99)],
        'peak' => memory_get_peak_usage() / 1048576, 'answers' => hash_final($answers), 'n' => count($all)]);
    exit;
}

[, $trace, $rounds] = $argv;
$copies = $runs = [];
$json = null;
foreach (array_slice($argv, 3) as $argument) {
    [$name, $value] = explode('=', $argument, 2);
    $name === '--json' ? $json = $value : $copies[$name] = $value;
}
$flags = getenv('PHP_FLAGS') ?: '-d opcache.enable_cli=0';
for ($i = 0; $i < (int) $rounds; ++$i) {
    foreach ($i % 2 === 0 ? $copies : array_reverse($copies, true) as $name => $copy) {
        $output = (string) shell_exec(escapeshellarg(PHP_BINARY) . " -d memory_limit=1G $flags " . escapeshellarg(__FILE__) . ' --child ' . escapeshellarg($trace) . ' ' . escapeshellarg($copy));
        $runs[$name][] = json_decode($output, true) ?? throw new RuntimeException("$name failed: $output");
    }
}
$median = static function (array $values): float {
    sort($values);

    return (float) $values[count($values) >> 1];
};
$table = [];
foreach ($runs as $name => $list) {
    $table[$name] = ['statements' => $list[0]['n']] + array_map(static fn (string $key): float => round($median(array_column($list, $key)), 3), ['total' => 'total', 'cpu' => 'cpu', 'median' => 'median', 'p95' => 'p95', 'p99' => 'p99', 'peak MB' => 'peak'])
        + ['min' => round(min(array_column($list, 'total')), 1), 'max' => round(max(array_column($list, 'total')), 1), 'stats' => $list[0]['stats'], 'answers' => $list[0]['answers']];
}
$first = (string) array_key_first($table);
printf("PHP %s, %d rounds, milliseconds (median of the rounds)\n%-14s %9s %9s %8s %8s %8s %7s  %-19s %-46s %s\n", PHP_VERSION, $rounds, basename(dirname($trace)), 'total', 'cpu', 'median', 'p95', 'p99', 'MB', 'total min-max', 'paths', 'answers');
foreach ($table as $name => $row) {
    printf("%-14s %9.1f %9.1f %8.3f %8.3f %8.3f %7.1f  %-19s %-46s %s\n", $name, $row['total'], $row['cpu'], $row['median'], $row['p95'], $row['p99'], $row['peak MB'], $row['min'] . '-' . $row['max'], json_encode($row['stats']), $row['answers'] === $table[$first]['answers'] ? 'same' : 'DIFFERENT');
}
if ($json !== null) {
    file_put_contents($json, json_encode(['php' => PHP_VERSION, 'flags' => $flags, 'trace' => basename($trace), 'variants' => $table], JSON_PRETTY_PRINT));
}
