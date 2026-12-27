<?php

declare(strict_types=1);

use MysqlShim\Engine;
use MysqlShim\Tests\Mysqlnd\Session;

// Pass Omeka's Composer autoloader for the same DBAL 2 classes as the application.
require $argv[2];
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
$mysqli->real_connect('bridge.invalid', '', '', 'lab');
$mysqliEngine = Session::$last->get()->engine;
$direct = Engine::open(':memory:', ['database' => 'lab', 'mysql_version' => 80400]);
if (realpath($argv[1] . '/src/Engine.php') !== (new ReflectionClass($direct))->getFileName()) {
    throw new RuntimeException('An autoloader selected a different copy');
}
$portable = new MysqlShim\Mysqli\Connection($direct, '8.4.0');
$shim = new MysqlShim\Doctrine\Dbal2\Connection($direct);
$stock = new Doctrine\DBAL\Driver\PDO\Connection('mysql:host=bridge.invalid;dbname=lab', '', '');
$stockEngine = Session::$last->get()->engine;
foreach ([$direct, $pdo, $mysqli, $stock] as $driver) {
    $driver->query('CREATE TABLE sample (k INT PRIMARY KEY, n INT NOT NULL)');
    $driver->query('INSERT INTO sample VALUES ' . implode(',', array_map(static fn ($n) => "($n, $n)", range(1, 1000))));
}
$sql = 'SELECT n FROM sample WHERE k=';
$p = $pdo->prepare($sql . '?');
// Keep this prepared handle but use the text path for new PDO::query calls.
$pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, true);
$m = $mysqli->prepare($sql . '?');
$key = 0;
$m->bind_param('i', $key);
$methods = [
    'engine' => static fn ($k) => $direct->query($sql . $k)->rows[0][0],
    'phpMysqli' => static fn ($k) => $portable->query($sql . $k)->fetch_row()[0],
    'phpDoctrine' => static fn ($k) => $shim->query($sql . $k)->fetchColumn(),
    'stockDoctrine' => static fn ($k) => $stock->query($sql . $k)->fetchColumn(),
    'pdoText' => static fn ($k) => $pdo->query($sql . $k)->fetchColumn(),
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
        $text = $name === 'mysqli' || $name === 'phpMysqli';
        $before = $cpu();
        $start = hrtime(true);
        for ($i = 1; $i <= 100; ++$i) {
            $k = 1 + ($round * 100 + $i * 43) % 1000;
            if ($run($k) !== ($text ? (string) $k : $k)) {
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
$routes = array_map(static fn ($e) => $e->stats(), [$direct, $pdoEngine, $mysqliEngine, $stockEngine]);
if (array_map('array_sum', $routes) !== [9302, 6202, 6202, 3102]) {
    throw new RuntimeException('Unexpected execution counts');
}
echo json_encode([
    'php' => PHP_VERSION, 'sqlite' => $direct->pdo()->getAttribute(PDO::ATTR_SERVER_VERSION),
    'engineSha256' => hash_file('sha256', $argv[1] . '/src/Engine.php'),
    'dbal' => Composer\InstalledVersions::getPrettyVersion('doctrine/dbal'),
    'opcache' => opcache_get_status(false) !== false, 'accelerator' => extension_loaded('mysql_sqlite_bridge') ? mysql_sqlite_bridge_stats() : null,
    'module' => phpversion('mysqlnd_bridge'), 'cpu' => php_uname('m'), 'peakBytes' => memory_get_peak_usage(),
    'routes' => $routes, 'operations' => 100, 'wallNsCpuUs' => array_values($rows),
], JSON_THROW_ON_ERROR), "\n";
