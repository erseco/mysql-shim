<?php

declare(strict_types=1);

use MysqlShim\Engine;

require __DIR__ . '/corpus.php';
require $argv[1] . '/autoload.php';

function server(string $key): PDO
{
    $port = (int) getenv($key . '_PORT');
    $password = getenv('MYSQL_ROOT_PASSWORD');
    verify($port > 0 && $port <= 65535 && $password !== false && $password !== '', 'Use reference.sh');
    for ($i = 0; $i < 240; ++$i) {
        try {
            return new PDO("mysql:host=127.0.0.1;port=$port;dbname=shim;charset=utf8mb4", 'root', $password);
        } catch (PDOException) {
            usleep(500000);
        }
    }

    throw new RuntimeException("Disposable $key did not start");
}

function differences(array $expected, array $actual): array
{
    $comparison = ['equality' => 0, 'direction' => 0];
    $examples = [];
    foreach ($expected['comparison'] as $i => $row) {
        foreach ($row as $j => $a) {
            $b = $actual['comparison'][$i][$j];
            if ($j <= $i || $a === $b) {
                continue;
            }
            $kind = $a && $b ? 'direction' : 'equality';
            ++$comparison[$kind];
            if (count($examples[$kind] ?? []) < 3) {
                $examples[$kind][] = [$i, $j, $a, $b];
            }
        }
    }
    unset($expected['comparison']);
    $different = [];
    foreach ($expected as $test => $result) {
        if ($actual[$test] !== $result) {
            $different[] = $test;
        }
    }

    return $comparison + ['different' => $different, 'examples' => $examples];
}

$engine = Engine::open(':memory:');
$db = $engine->pdo();
$local = [];
$names = $db->query('PRAGMA collation_list')->fetchAll(PDO::FETCH_COLUMN, 1);
foreach ([...NAMES, 'lab_icu', 'lab_icu_es', 'lab_icu_trad', 'lab_utf8proc'] as $name) {
    if (str_starts_with($name, 'lab_') && !in_array($name, $names, true)) {
        continue;
    }
    $local[$name] = exercise($db, $name);
}
$report = ['labels' => LABELS, 'pairs' => count(LABELS) * (count(LABELS) - 1) / 2, 'extra' => EXTRA, 'php' => PHP_VERSION,
    'sqlite' => $db->getAttribute(PDO::ATTR_SERVER_VERSION)];
foreach (['MYSQL', 'MARIADB'] as $key) {
    $mysql = server($key);
    $version = $mysql->query('SELECT VERSION()')->fetchColumn();
    foreach (NAMES as $name) {
        try {
            $charset = $name === 'utf8_unicode_ci' ? 'utf8' : 'utf8mb4';
            $mysql->exec("SET NAMES $charset COLLATE $name");
        } catch (PDOException $error) {
            if ((int) $error->errorInfo[1] !== 1273) {
                throw $error;
            }
            $report['servers'][$version][$name] = ['unsupported' => true];
            continue;
        }
        $answers = exercise($mysql, $name, true);
        $count = count($answers['comparison']);
        $result = ['connection' => $mysql->query('SELECT @@collation_connection')->fetchColumn(), 'pairs' => $count * ($count - 1) / 2,
            'distinct' => $answers['distinct'], 'compact' => differences($answers, $local[$name]),
            'like' => ['server' => $answers['like'], 'sqlite' => $local[$name]['like'], 'rewritten' => rewrittenLike($name)]];
        $icu = match ($name) {
            'utf8mb4_spanish_ci', 'utf8mb4_es_0900_ai_ci' => 'lab_icu_es',
            'utf8mb4_spanish2_ci', 'utf8mb4_es_trad_0900_ai_ci' => 'lab_icu_trad',
            'utf8mb4_bin', 'utf8_unicode_ci' => null,
            default => 'lab_icu',
        };
        if (isset($local[$icu])) {
            $result['icu'] = differences($answers, $local[$icu]);
        }
        if ($icu === 'lab_icu' && isset($local['lab_utf8proc'])) {
            $result['utf8proc'] = differences($answers, $local['lab_utf8proc']);
        }
        if (str_contains($name, '0900')) {
            $extra = ['server' => signs($mysql, $name), 'compact' => signs($db, $name)];
            verify($extra['server'][0] === $answers['comparison'][25][26], 'Inconsistent server collation');
            if (isset($local[$icu])) {
                $extra['icu'] = signs($db, $icu);
            }
            $result['extra'] = $extra;
        }
        $report['servers'][$version][$name] = $result;
    }
}
$stats = $report['stats'] = mysql_sqlite_bridge_stats();
verify($stats['native_unicode'] > 0 && $stats['unicode'] === 0 && !($stats['library_errors'] ?? 0), 'Unexpected callbacks');
echo json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), "\n";
