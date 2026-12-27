<?php

declare(strict_types=1);

use MysqlShim\Tests\Mysqli\Session;

function check(bool $ok, string $test): void
{
    if (!$ok) {
        throw new RuntimeException($test);
    }
}

$file = '/tmp/visits.db';
check(extension_loaded('mysql_sqlite_bridge') === $native, 'Unexpected accelerator state');
if ($native) {
    check(mysql_sqlite_bridge_stats()['connections'] === 0, 'Previous request leaked its counters');
}
check(is_file($file) === ($visit > 1), 'Missing or shared database');
putenv('MYSQL_SQLITE_BRIDGE_PATH=' . $file);
putenv('MYSQL_SQLITE_BRIDGE_DBNAME=lab');
if ($backend === 'mysqli') {
    require '/copy/autoload.php';
    require '/copy/tests/native/driver/Session.php';
    check(phpversion('mysqli') === '0.1.0-sqlite-dev', 'Expected the isolated mysqli build');
    $module = 'mysqli';
    $db = new mysqli('localhost', '', '', 'lab');
    $pdo = Session::$last->get()->engine->pdo();
    $read = static fn (string $sql): string => $db->query($sql)->fetch_row()[0];
} else {
    require '/copy/tests/native/driver/bootstrap.php';
    $driver = $backend === 'pdo' ? 'mysql_sqlite' : 'mysql';
    experimentalDriver($driver);
    $module = 'pdo_' . $driver;
    $db = new PDO($driver . ':host=localhost;dbname=lab', 'root', '');
    $pdo = $db->getAttribute(10001);
    $read = static fn (string $sql): string => $db->query($sql)->fetchColumn();
}
if ($visit === 1) {
    $db->query('CREATE TABLE visits (id BIGINT PRIMARY KEY, label VARCHAR(100) NOT NULL)');
    $db->query("INSERT INTO visits VALUES (1,'Peña?'),(2,'Alpha'),(3,'beta'),(4,'Δέλτα'),(5,'عربي')");
}
$db->query('START TRANSACTION');
$db->query("INSERT INTO visits VALUES (7, 'rolled back')");
check($pdo->query('SELECT label FROM visits WHERE id = 7')->fetchColumn() === 'rolled back', 'Different connections');
$db->query('ROLLBACK');
$db->query('INSERT INTO visits VALUES (' . (10 + $visit) . ", 'saved')");
check($pdo->query('SELECT COUNT(*) FROM visits')->fetchColumn() === 5 + $visit, 'Stale or repeated write');
check($pdo->query('SELECT LOWER(label) FROM visits ORDER BY label COLLATE mysql_fold LIMIT 1')->fetchColumn() === 'alpha', 'Session callbacks');
check($pdo->query('SELECT LOWER(label) FROM visits WHERE id = 4')->fetchColumn() === 'δέλτα', 'Session Unicode callback');

$sql = "SELECT label FROM visits WHERE id = 1 AND label = 'Peña?' /* ? */";
check($read($sql) === 'Peña?', 'Driver read');
$samples = [];
if ($rounds > 0) {
    for ($i = -3; $i < $rounds; ++$i) {
        $start = hrtime(true);
        for ($j = 0; $j < 100; ++$j) {
            $row = $read($sql);
        }
        $elapsed = hrtime(true) - $start;
        check($row === 'Peña?', 'Repeated read');
        if ($i >= 0) {
            $samples[] = $elapsed / 1e6;
        }
    }
}
$stats = $backend === 'mysqli' ? mysqli_sqlite_diagnostics($db)['routes'] : $db->getAttribute(10000);
check($stats['direct'] > 0 && ($visit > 1 || $stats['translated'] > 0), 'Missing driver execution');
$accelerator = $native ? mysql_sqlite_bridge_stats() : null;
if ($native) {
    check($accelerator['connections'] === 1 && $accelerator['scans'] > 0 && $accelerator['classifications'] > 0
        && $accelerator['comparisons'] > 0 && $accelerator['functions'] > 0 && $accelerator['unicode'] > 0, 'Inactive acceleration or unexpected connection');
}
echo json_encode([
    'visit' => $visit,
    'php' => PHP_VERSION,
    'integer_bytes' => PHP_INT_SIZE,
    'sqlite' => $pdo->query('SELECT sqlite_version()')->fetchColumn(),
    'module' => $module,
    'version' => phpversion($module),
    'mysql_extensions' => array_values(array_intersect(['mysqlnd', 'mysqli', 'pdo_mysql'], get_loaded_extensions())),
    'statements' => $stats,
    'accelerator' => $accelerator,
    'peak_php_bytes' => memory_get_peak_usage(),
    'read_100_ms' => $samples,
], JSON_THROW_ON_ERROR);
