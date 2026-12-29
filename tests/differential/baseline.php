<?php

declare(strict_types=1);

/**
 * Compares the engine with the answers of answers/ and tells where it differs.
 *
 *     php tests/differential/baseline.php            What is not in baseline.json, or no longer happens. Fails if there is any.
 *     php tests/differential/baseline.php --write    Writes baseline.json and BASELINE.md. Read the change before committing it.
 *     php tests/differential/baseline.php --json     Prints what baseline.json would be, for wasm.mjs.
 */

namespace MysqlSqliteBridge\Tests\Differential;

if (!class_exists(\MysqlSqliteBridge\Engine::class)) {
    require __DIR__ . '/../../autoload.php';
}
require_once __DIR__ . '/harness.php';
require_once __DIR__ . '/report.php';

$recorded = recorded();
$baseline = [];
foreach (scenarios() as $name => $scenario) {
    $found = mismatches($scenario, array_map(static fn (array $server): array => $server['scenarios'][$name], $recorded));
    if ($found !== []) {
        $baseline[$name] = $found;
    }
}

$mode = $argv[1] ?? '';
if ($mode === '--json') {
    echo json($baseline, 2), "\n";
} elseif ($mode === '--write') {
    file_put_contents(__DIR__ . '/baseline.json', json($baseline, 2) . "\n");
    file_put_contents(__DIR__ . '/BASELINE.md', report($baseline, $recorded));
    echo count($baseline), ' scenarios of ', count(scenarios()), " differ from a server.\n";
} else {
    $known = json_decode((string) file_get_contents(__DIR__ . '/baseline.json'), true, 512, JSON_THROW_ON_ERROR);
    $drift = 0;
    foreach (array_keys($baseline + $known) as $name) {
        foreach (array_keys(($baseline[$name] ?? []) + ($known[$name] ?? [])) as $step) {
            if (($baseline[$name][$step] ?? null) !== ($known[$name][$step] ?? null)) {
                ++$drift;
                echo $name, ', statement ', $step, "\n    known: ", json_encode($known[$name][$step] ?? null, JSON_UNESCAPED_UNICODE), "\n    now:   ", json_encode($baseline[$name][$step] ?? null, JSON_UNESCAPED_UNICODE), "\n";
            }
        }
    }
    echo $drift, " statements are not as baseline.json says.\n";
    exit($drift === 0 ? 0 : 1);
}
