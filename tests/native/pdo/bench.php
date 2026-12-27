<?php

declare(strict_types=1);

use MysqlShim\Doctrine\Dbal2\Connection;
use MysqlShim\Engine;

require __DIR__ . '/bootstrap.php';

$backend = $argv[1];
if ($backend === 'wordpress') {
    require $argv[2] . '/load.php';
} elseif ($backend === 'portable') {
    require $project . '/vendor/autoload.php';
} elseif ($backend === 'server') {
    $port = getenv('BRIDGE_TEST_PORT', true);
    $password = getenv('MYSQL_ROOT_PASSWORD', true);
    if (!$port || !ctype_digit($port) || !$password || phpversion('pdo_mysql') === '0.1.0-dev') {
        throw new RuntimeException('Run the real server comparison through servers.sh.');
    }
} elseif ($backend !== 'sqlite') {
    experimentalDriver($backend);
}
putenv('MYSQL_SQLITE_BRIDGE_DBNAME=bench');
putenv('MYSQL_SQLITE_BRIDGE_PATH=:memory:');
$connection = static fn () => match ($backend) {
    'mysql', 'mysql_sqlite' => new PDO("$backend:host=localhost;dbname=bench"),
    'portable' => new Connection(Engine::open(':memory:', ['database' => 'bench', 'translator' => MYSQL_SHIM_TRANSLATOR])),
    'sqlite' => new PDO('sqlite::memory:'),
    'wordpress' => new WP_MySQL_On_SQLite('mysql-on-sqlite:path=:memory:;dbname=bench'),
    'server' => new PDO("mysql:host=127.0.0.1;port=$port;dbname=bench;charset=utf8mb4", 'root', $password),
};
$connect = [];
for ($i = 0; $i < 11; ++$i) {
    unset($db);
    gc_collect_cycles();
    $start = hrtime(true);
    $db = $connection();
    $connect[] = (hrtime(true) - $start) / 1e3;
}
$handle = match ($backend) {
    'mysql', 'mysql_sqlite' => $db->getAttribute(10001),
    'portable' => $db->engine()->pdo(),
    'wordpress' => $db->get_sqlite_pdo(),
    default => $db,
};
$version = $handle->getAttribute(PDO::ATTR_SERVER_VERSION);
$create = $backend === 'server' ? 'CREATE TEMPORARY TABLE' : 'CREATE TABLE';
$db->exec("$create bench_rows (id INT NOT NULL PRIMARY KEY, label VARCHAR(50) NOT NULL)");
for ($first = 1; $first <= 1000; $first += 100) {
    $values = array_map(static fn (int $id): string => "($id, 'row $id')", range($first, $first + 99));
    $db->exec('INSERT INTO bench_rows VALUES ' . implode(',', $values));
}
$select = 'SELECT id, label FROM bench_rows WHERE id = ';
$work = [
    'point' => static fn (int $id): array => $db->query($select . $id)->fetchAll(PDO::FETCH_NUM),
    'page' => static fn (int $id): array => $db->query('SELECT id, label FROM bench_rows ORDER BY id LIMIT 100')->fetchAll(PDO::FETCH_NUM),
];
if ($backend !== 'wordpress') {
    // WordPress 3.2.1 raises IM001 from prepare().
    $prepared = $db->prepare($select . '?');
    $work['prepared'] = static function (int $id) use ($prepared): array {
        $prepared->execute([$id]);

        return $prepared->fetchAll(PDO::FETCH_NUM);
    };
}
$timings = [];
$start = getrusage();
foreach ($work as $name => $query) {
    $n = $name === 'page' ? 20 : 100;
    for ($round = 0; $round < 31; ++$round) {
        $before = hrtime(true);
        for ($i = 0; $i < $n; ++$i) {
            $id = ($i * 37 + $round * 17) % 1000 + 1;
            $result = $query($id);
        }
        $elapsed = (hrtime(true) - $before) / 1e3 / $n;
        expectSame($name === 'page' ? 100 : 1, count($result));
        $last = $name === 'page' ? 100 : $id;
        expectSame([$last, "row $last"], end($result));
        if ($round > 0) {
            $timings[$name][] = round($elapsed, 3);
        }
    }
}
$end = getrusage();
if ($backend === 'server') {
    // Independent controls for the MySQL-specific assertions in check.php.
    $db->exec('CREATE TEMPORARY TABLE observed (id INT AUTO_INCREMENT PRIMARY KEY, label VARCHAR(50) UNIQUE)');
    $db->exec("INSERT INTO observed(label) VALUES ('one')");
    expectSame('1', $db->lastInsertId());
    expectSame(1, $db->query('SELECT LAST_INSERT_ID()')->fetchColumn());
    expectSame('0', $db->lastInsertId());
    expectSame(0, $db->exec("UPDATE observed SET label = 'one' WHERE id = 1"));
    $db->beginTransaction();
    $db->exec("INSERT INTO observed(label) VALUES ('two')");
    $db->commit();
    expectSame('0', $db->lastInsertId());
    $db->beginTransaction();
    $db->exec("INSERT INTO observed(label) VALUES ('three')");
    $db->rollBack();
    $db->exec("INSERT INTO observed(label) VALUES ('four')");
    expectSame('4', $db->lastInsertId());
    try {
        $db->exec("INSERT INTO observed(label) VALUES ('four')");
        throw new RuntimeException('Expected unique constraint failure.');
    } catch (PDOException $error) {
        expectSame(['23000', 1062], array_slice($error->errorInfo, 0, 2));
    }
    expectSame('4', $db->lastInsertId());
}
$cpu = static fn (array $r): float => 1000 * ($r['ru_utime.tv_sec'] + $r['ru_stime.tv_sec'])
    + ($r['ru_utime.tv_usec'] + $r['ru_stime.tv_usec']) / 1000;
echo json_encode([
    'backend' => $backend, 'php' => PHP_VERSION, 'database' => $version, 'arch' => php_uname('m'),
    'opcache' => ini_get('opcache.enable_cli'), 'peak_php_bytes' => memory_get_peak_usage(),
    'extension' => phpversion('pdo_' . ($backend === 'server' ? 'mysql' : $backend)) ?: null, 'rows' => 1000,
    'cpu_ms' => round($cpu($end) - $cpu($start), 3), 'first_connection_us' => array_shift($connect),
    'warm_connection_us' => $connect, 'us_per_statement' => $timings,
], JSON_THROW_ON_ERROR), "\n";
