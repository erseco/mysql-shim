<?php

declare(strict_types=1);

use MysqlShim\Engine;
use MysqlShim\Tests\Mysqlnd\Session;

require $argv[1] . '/autoload.php';
require __DIR__ . '/Session.php';
if (phpversion('mysqlnd_bridge') !== '0.1.0-dev' || !extension_loaded('mysqli') || !extension_loaded('pdo_mysql')) {
    throw new RuntimeException('Run with both official frontends and the test plugin');
}
putenv('MYSQL_SQLITE_BRIDGE_PATH=:memory:');
putenv('MYSQL_SQLITE_BRIDGE_DBNAME=lab');
$pdo = new PDO('mysql:host=bridge.invalid;dbname=lab', null, null, [PDO::ATTR_EMULATE_PREPARES => false]);
$pdoEngine = Session::$last->get()->engine;
$mysqli = mysqli_init();
$mysqli->options(MYSQLI_OPT_INT_AND_FLOAT_NATIVE, true);
$mysqli->real_connect('bridge.invalid', '', '', 'lab');
$mysqliEngine = Session::$last->get()->engine;
$direct = Engine::open(':memory:', ['database' => 'lab', 'mysql_version' => 80400]);
foreach ([$direct, $pdo, $mysqli] as $driver) {
    $driver->query('CREATE TABLE sample (k INT PRIMARY KEY, n INT NOT NULL)');
    $driver->query('INSERT INTO sample VALUES ' . implode(',', array_map(static fn ($n) => "($n, $n)", range(1, 1000))));
}
$sql = 'SELECT n FROM sample WHERE k=';
$p = $pdo->prepare($sql . '?');
$m = $mysqli->prepare($sql . '?');
$key = 0;
$m->bind_param('i', $key);
$methods = [
    'engine' => static fn ($k) => $direct->query($sql . $k)->rows[0][0],
    'pdo' => static fn ($k) => $pdo->query($sql . $k)->fetchColumn(),
    'mysqli' => static fn ($k) => $mysqli->query($sql . $k)->fetch_row()[0],
    'pdoBound' => static function ($k) use ($p) {
        $p->bindValue(1, $k, PDO::PARAM_INT);
        $p->execute();
        $value = $p->fetchColumn();
        $p->closeCursor();

        return $value;
    },
    'mysqliBound' => static function ($k) use ($m, &$key) {
        $key = $k;
        $m->execute();

        return $m->get_result()->fetch_row()[0];
    },
];
$cpu = static function (): int {
    $r = getrusage();

    return ($r['ru_utime.tv_sec'] + $r['ru_stime.tv_sec']) * 1000000 + $r['ru_utime.tv_usec'] + $r['ru_stime.tv_usec'];
};
$rows = [];
for ($round = 0; $round <= 30; ++$round) {
    foreach ($round % 2 ? $methods : array_reverse($methods, true) as $name => $run) {
        $before = $cpu();
        $start = hrtime(true);
        for ($i = 1; $i <= 100; ++$i) {
            $k = 1 + ($round * 100 + $i * 43) % 1000;
            if ($run($k) !== $k) {
                throw new RuntimeException("Unexpected result from $name");
            }
        }
        $ns = hrtime(true) - $start;
        $us = $cpu() - $before;
        if ($round) {
            $rows[$round][$name] = [$ns, $us];
        }
    }
}
$routes = array_map(static fn ($e) => $e->stats(), [$direct, $pdoEngine, $mysqliEngine]);
if (array_map('array_sum', $routes) !== [3102, 6202, 6202]) {
    throw new RuntimeException('Unexpected execution counts');
}
echo json_encode([
    'php' => PHP_VERSION, 'sqlite' => $direct->pdo()->getAttribute(PDO::ATTR_SERVER_VERSION),
    'module' => phpversion('mysqlnd_bridge'), 'cpu' => php_uname('m'), 'peakBytes' => memory_get_peak_usage(),
    'routes' => $routes, 'operations' => 100, 'wallNsCpuUs' => array_values($rows),
], JSON_THROW_ON_ERROR), "\n";
