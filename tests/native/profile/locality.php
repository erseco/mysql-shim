<?php

declare(strict_types=1);

require __DIR__ . '/../../workload/lib.php';
require $argv[1] . '/load.php';

// Count only. Never use shape() to rewrite or prepare SQL.
$last = null;
$sqls = $shapes = $recent = [];
$count = $repeated = $hits = $requests = 0;
foreach (read_trace($argv[2]) as $entry) {
    if ($entry['request'] !== $last) {
        $last = $entry['request'];
        ++$requests;
        $recent = [];
    }
    $key = hash('sha256', $entry['sql'], true);
    ++$count;
    if (isset($sqls[$key])) {
        ++$repeated;
    } else {
        $sqls[$key] = true;
        $shapes[hash('sha256', shape($entry['sql']), true)] = true;
    }
    if (isset($recent[$key])) {
        ++$hits;
        unset($recent[$key]);
    } elseif (count($recent) === 32) {
        unset($recent[array_key_first($recent)]);
    }
    $recent[$key] = true;
}
echo json_encode([
    'trace' => hash_file('sha256', $argv[2]), 'distinctShapes' => count($shapes),
    'distinctSql' => count($sqls), 'requestLocalLru32' => $hits,
] + compact('requests', 'count', 'repeated'), JSON_THROW_ON_ERROR), "\n";
