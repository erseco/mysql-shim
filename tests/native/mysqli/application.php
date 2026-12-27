<?php

declare(strict_types=1);

use FacturaScripts\Core\Base\DataBase\MysqlEngine;
use MysqlShim\Tests\Mysqli\Session;
use MysqlShim\Tests\Mysqlnd\Session as PluginSession;

function verify(bool $ok, string $test): void
{
    if (!$ok) {
        throw new RuntimeException("Driver probe failed: $test");
    }
}

[$script, $dist, $application, $root] = $argv;
require $dist . '/autoload.php';
$plugin = extension_loaded('mysqlnd_bridge');
verify($plugin || phpversion('mysqli') === '0.1.0-sqlite-dev', 'Isolated experimental build required');
require $plugin ? $argv[4] : __DIR__ . '/Session.php';
$session = $plugin ? PluginSession::class : Session::class;
$host = $plugin ? 'bridge.invalid' : 'localhost';
$database = match ($application) {
    'moodle' => 'mdl_site',
    'facturascripts' => 'facturascripts',
};
putenv("MYSQL_SQLITE_BRIDGE_DBNAME=$database");
$file = tempnam(sys_get_temp_dir(), 'driver-') ?: throw new RuntimeException('No temporary file');
putenv("MYSQL_SQLITE_BRIDGE_PATH=$file");
try {
    if ($application === 'moodle') {
        define('MOODLE_INTERNAL', true);
        define('CLI_SCRIPT', true);
        define('PHPUNIT_TEST', false);
        $CFG = (object) ['libdir' => "$root/lib", 'dirroot' => $root, 'debug' => 0, 'debugdeveloper' => false];
        require "$root/lib/classes/exception/moodle_exception.php";
        require "$root/lib/moodlelib.php";
        require "$root/lib/dml/mysqli_native_moodle_database.php";
        $driver = new mysqli_native_moodle_database(true);
        verify($driver->driver_installed() === true, 'extension_loaded');
        verify($driver->connect($host, '', '', $database, 'mdl_', [
            'dbcollation' => 'utf8mb4_unicode_ci', 'dbengine' => 'InnoDB',
        ]), 'Connect');
        verify(version_compare($driver->get_server_info()['version'], '8.4.0', '>='), 'Server info');
        verify($driver->execute('CREATE TABLE {demo} (id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY, title VARCHAR(100) NOT NULL)'), 'DDL');
        $title = "L'élève ¿qué?";
        $id = $driver->insert_record_raw('demo', ['title' => $title]);
        verify($id === 1, 'Raw insert ID');
        $records = $driver->get_records_sql('SELECT id, title FROM {demo} WHERE id = ?', [$id]);
        verify($records[$id]->title === $title, 'Bound read');
        $stream = $driver->get_recordset_sql('SELECT id, title FROM {demo} WHERE title = :title', ['title' => $title]);
        verify($stream->valid() && $stream->current()->title === $title, 'Recordset');
        $stream->close();
        $driver->execute('START TRANSACTION');
        verify($session::$last->get()->engine->inTransaction(), 'Active transaction');
        $driver->execute('UPDATE {demo} SET title = ? WHERE id = ?', ['temporary', $id]);
        $driver->execute('ROLLBACK');
        $persisted = 'SELECT title FROM mdl_demo';
        $expected = $title;
    } else {
        define('FS_FOLDER', $root);
        define('FS_LANG', 'es_ES');
        define('FS_DB_HOST', $host);
        define('FS_DB_NAME', $database);
        define('FS_DB_USER', '');
        define('FS_DB_PASS', '');
        define('FS_DB_PORT', 3306);
        define('FS_MYSQL_CHARSET', 'utf8mb4');
        require "$root/vendor/autoload.php";
        $driver = new MysqlEngine();
        $error = '';
        $link = $driver->connect($error);
        verify($link instanceof mysqli && $error === '', 'Connect');
        verify($driver->escapeString($link, "ñ'") === "ñ\\'", 'Escaping');
        verify($driver->exec($link, 'CREATE TABLE invoices (id INT NOT NULL PRIMARY KEY, net DECIMAL(12,2), tax DECIMAL(12,2))'), 'DDL');
        verify($driver->beginTransaction($link) && $session::$last->get()->engine->inTransaction(), 'Begin');
        verify($driver->exec($link, 'INSERT INTO invoices VALUES (1,19.99,4.20); INSERT INTO invoices VALUES (2,1.05,0.22);'), 'Batch write');
        verify($driver->commit($link), 'Commit');
        verify($driver->beginTransaction($link) && $driver->exec($link, 'DELETE FROM invoices') && $driver->rollback($link), 'Rollback');
        verify(in_array('invoices', $driver->listTables($link), true), 'SHOW TABLES');
        $persisted = 'SELECT ROUND(SUM(net+tax)*100, 0) AS cents FROM invoices';
        $expected = '2546';
        verify($driver->select($link, $persisted)[0]['cents'] === $expected, 'Invoice totals in cents');
    }
    $engine = $session::$last->get()->engine;
    $routes = $engine->stats();
    verify($routes['direct'] > 0 && $routes['translated'] > 0, 'Both SQL paths required');
    $driverFile = (new ReflectionClass($driver))->getFileName();
    $report = [
        'driver' => get_class($driver), 'driver_sha256' => hash_file('sha256', $driverFile),
        'php' => PHP_VERSION, 'module' => $plugin ? 'mysqlnd_bridge' : 'mysqli',
        'version' => phpversion($plugin ? 'mysqlnd_bridge' : 'mysqli'),
        'sqlite' => $engine->pdo()->getAttribute(PDO::ATTR_SERVER_VERSION), 'routes' => $routes,
    ];
    unset($engine);
    if ($application === 'moodle') {
        $driver->dispose();
    } else {
        verify($driver->close($link), 'Close');
    }
    unset($driver, $link, $stream);
    gc_collect_cycles();
    verify($session::$last->get() === null, 'Session closed');
    $reader = new PDO("sqlite:$file");
    verify((string) $reader->query($persisted)->fetchColumn() === $expected, 'Persisted state on reopen');
    echo json_encode($report, JSON_THROW_ON_ERROR), "\n";
} finally {
    unset($engine, $stream, $driver, $link, $reader);
    gc_collect_cycles();
    unlink($file);
}
