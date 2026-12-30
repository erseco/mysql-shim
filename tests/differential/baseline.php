<?php

declare(strict_types=1);

/**
 * Compares the engine with the answers of answers/ and tells where it differs.
 *
 *     php tests/differential/baseline.php            What is not in baseline.json, or no longer happens. Fails if there is any.
 *     php tests/differential/baseline.php --write    Writes baseline.json and BASELINE.md. Read the change before committing it.
 *     php tests/differential/baseline.php --json     Prints what baseline.json would be, for wasm.mjs.
 *
 * collations.json is the same for an engine that was opened with "mysql_collations". It is checked and written with
 * baseline.json, and BASELINE.md tells what the option changes.
 */

namespace MysqlSqliteBridge\Tests\Differential;

if (!class_exists(\MysqlSqliteBridge\Engine::class)) {
    require __DIR__ . '/../../autoload.php';
}
require_once __DIR__ . '/harness.php';
require_once __DIR__ . '/report.php';

$recorded = recorded();
$found = [];
foreach (BASELINES as $file => $options) {
    $found[$file] = [];
    foreach (scenarios() as $name => $scenario) {
        $differs = mismatches($scenario, array_map(static fn (array $server): array => $server['scenarios'][$name], $recorded), $options);
        if ($differs !== []) {
            $found[$file][$name] = $differs;
        }
    }
}

$mode = $argv[1] ?? '';
if ($mode === '--json') {
    echo json($found['baseline.json'], 2), "\n";
} elseif ($mode === '--write') {
    foreach ($found as $file => $baseline) {
        file_put_contents(__DIR__ . '/' . $file, json($baseline, 2) . "\n");
        echo $file, ': ', count($baseline), ' scenarios of ', count(scenarios()), " differ from a server.\n";
    }
    file_put_contents(__DIR__ . '/BASELINE.md', report($found['baseline.json'], $recorded, $found['collations.json']));
} else {
    $drift = 0;
    foreach ($found as $file => $baseline) {
        $known = json_decode((string) file_get_contents(__DIR__ . '/' . $file), true, 512, JSON_THROW_ON_ERROR);
        foreach (array_keys($baseline + $known) as $name) {
            foreach (array_keys(($baseline[$name] ?? []) + ($known[$name] ?? [])) as $step) {
                if (($baseline[$name][$step] ?? null) !== ($known[$name][$step] ?? null)) {
                    ++$drift;
                    echo $file, ': ', $name, ', statement ', $step, "\n    known: ", json_encode($known[$name][$step] ?? null, JSON_UNESCAPED_UNICODE), "\n    now:   ", json_encode($baseline[$name][$step] ?? null, JSON_UNESCAPED_UNICODE), "\n";
                }
            }
        }
    }
    echo $drift, ' statements are not as ', implode(' and ', array_keys(BASELINES)), " say.\n";
    exit($drift === 0 ? 0 : 1);
}
