<?php

declare(strict_types=1);

use MysqlShim\Engine;
use MysqlShim\Mysqli\Connection;
use MysqlShim\Tests\Mysqli\Session;

function verify_sample(bool $ok): void
{
    if (!$ok) {
        throw new RuntimeException('Unexpected benchmark result');
    }
}

function cpu_us(): int
{
    $usage = getrusage();

    return 1000000 * ($usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec'])
        + $usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec'];
}

/** @param list<float> $samples */
function metric(array $samples): array
{
    $sorted = $samples;
    sort($sorted);
    $n = count($sorted);

    return [
        'median' => ($sorted[intdiv($n - 1, 2)] + $sorted[intdiv($n, 2)]) / 2,
        'p95' => $sorted[(int) ceil(0.95 * $n) - 1], 'raw' => $samples,
    ];
}

function open_link(string $backend): Connection|mysqli
{
    return match ($backend) {
        'portable' => new Connection(Engine::open(':memory:', ['database' => 'lab', 'mysql_version' => 80400]), '8.4.0-sqlite'),
        'mysqli' => new mysqli('localhost', '', '', 'lab'),
    };
}

function fixture(Connection|mysqli $db): void
{
    verify_sample($db->query('CREATE TABLE book (id INT NOT NULL PRIMARY KEY, label VARCHAR(100) NOT NULL, amount INT NOT NULL)'));
    for ($i = 0; $i < 1000; $i += 100) {
        $rows = [];
        for ($j = $i; $j < $i + 100; ++$j) {
            $rows[] = "($j,'niño $j',$j)";
        }
        verify_sample($db->query('INSERT INTO book VALUES ' . implode(',', $rows)));
    }
}

$start = hrtime(true);
$backend = $argv[2] ?? null;
require $argv[1] . '/autoload.php';
if ($backend !== 'portable') {
    verify_sample(phpversion('mysqli') === '0.1.0-sqlite-dev');
    require __DIR__ . '/Session.php';
    putenv('MYSQL_SQLITE_BRIDGE_PATH=:memory:');
    putenv('MYSQL_SQLITE_BRIDGE_DBNAME=lab');
} else {
    verify_sample(!extension_loaded('mysqli'));
}
if ($backend !== null) {
    $prepared = hrtime(true);
    $db = open_link($backend);
    $connected = hrtime(true);
    verify_sample($db->query('SELECT 1')->fetch_row() === ['1']);
    echo json_encode([
        'backend' => $backend, 'autoload_us' => ($prepared - $start) / 1000,
        'open_us' => ($connected - $prepared) / 1000, 'first_query_us' => (hrtime(true) - $connected) / 1000,
        'peak_php_bytes' => memory_get_peak_usage(true),
    ], JSON_THROW_ON_ERROR), "\n";
    exit;
}

$links = [];
foreach (['portable', 'mysqli'] as $name) {
    $links[$name] = open_link($name);
    fixture($links[$name]);
}
$sql = 'SELECT id, label, amount FROM book WHERE id = 42';
$scan = 'SELECT id, label, amount FROM book ORDER BY id';
$all = $links['portable']->query($scan)->fetch_all();
verify_sample(count($all) === 1000 && $all === $links['mysqli']->query($scan)->fetch_all());
$expected = $all[42];
verify_sample($expected === ['42', 'niño 42', '42']);
$statement = $links['mysqli']->prepare('SELECT id, label, amount FROM book WHERE id = ?');
$id = 42;
$statement->bind_param('i', $id);
$work = [
    'point' => [100, static function ($db) use ($sql, $expected): void {
        verify_sample($db->query($sql)->fetch_row() === $expected);
    }],
    'fetch_1000' => [5, static function ($db) use ($scan, $all): void {
        verify_sample($db->query($scan)->fetch_all() === $all);
    }],
    'update' => [100, static function ($db): void {
        verify_sample($db->query('UPDATE book SET amount=amount+1 WHERE id=2') && $db->affected_rows === 1);
    }],
    'transaction' => [20, static function ($db): void {
        verify_sample($db->query('START TRANSACTION'));
        verify_sample($db->query("INSERT INTO book VALUES (1000,'additional',1)"));
        verify_sample($db->query('DELETE FROM book WHERE id=7') && $db->affected_rows === 1);
        verify_sample($db->query('ROLLBACK'));
    }],
    'prepared' => [100, static function () use ($statement): void {
        verify_sample($statement->execute() && $statement->get_result()->fetch_row() === [42, 'niño 42', 42]);
    }],
];
$results = [];
foreach ($work as $test => [$iterations, $operation]) {
    $samples = [];
    for ($round = -2; $round < 30; ++$round) {
        $order = $test === 'prepared' ? ['mysqli'] : ($round % 2 ? ['mysqli', 'portable'] : ['portable', 'mysqli']);
        foreach ($order as $name) {
            $db = $links[$name];
            gc_collect_cycles();
            $cpu = cpu_us();
            $start = hrtime(true);
            for ($i = 0; $i < $iterations; ++$i) {
                $operation($db);
            }
            $elapsed = hrtime(true) - $start;
            $cpu = cpu_us() - $cpu;
            if ($round >= 0) {
                $samples[$name]['wall'][] = round($elapsed / (1000 * $iterations), 3);
                $samples[$name]['cpu'][] = round($cpu / $iterations, 3);
            }
        }
    }
    foreach ($samples as $name => $series) {
        $results[$test][$name] = ['iterations' => $iterations] + array_map('metric', $series);
    }
}
foreach ($links as $db) {
    verify_sample($db->query('SELECT COUNT(*), SUM(amount) FROM book')->fetch_row() === ['1000', '502700']);
}
$diagnostics = mysqli_sqlite_diagnostics($links['mysqli']);
verify_sample($links['portable']->engine()->stats()['direct'] > 0 && $diagnostics['routes']['direct'] > 0);
echo json_encode([
    'backend' => 'paired', 'unit' => 'us/operation', 'environment' => $diagnostics,
    'system' => php_uname('s') . ' ' . php_uname('m'), 'opcache_cli' => ini_get('opcache.enable_cli'),
    'journal' => Session::$last->get()->engine->pdo()->query('PRAGMA journal_mode')->fetchColumn(),
    'peak_php_bytes' => memory_get_peak_usage(true), 'peak_rss_kib' => getrusage()['ru_maxrss'],
    'checksums' => ['rows_sha256' => hash('sha256', serialize($all))], 'tests' => $results,
], JSON_THROW_ON_ERROR), "\n";
