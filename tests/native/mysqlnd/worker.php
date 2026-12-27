<?php

declare(strict_types=1);

use MysqlShim\Tests\Mysqlnd\Session;

require __DIR__ . '/dist/autoload.php';
require __DIR__ . '/Session.php';

if (phpversion('mysqlnd_bridge') !== '0.1.0-dev' || !extension_loaded('mysqli') || !extension_loaded('pdo_mysql')
    || Session::$last !== null || Session::$pulls !== 0 || getenv('MYSQL_SQLITE_BRIDGE_PATH', true) !== false) {
    throw new RuntimeException('Unexpected request state');
}
putenv('MYSQL_SQLITE_BRIDGE_PATH=' . __DIR__ . '/state.sqlite');
putenv('MYSQL_SQLITE_BRIDGE_DBNAME=worker');
$m = new mysqli('bridge.invalid', '', '', 'worker');
$m->query('CREATE TABLE IF NOT EXISTS events (id INT PRIMARY KEY)');
$m->query('INSERT INTO events SELECT COUNT(*) + 1 FROM events');
$p = new PDO('mysql:host=bridge.invalid;dbname=worker');
$seen = $p->query('SELECT COUNT(*) FROM events')->fetchColumn();
if (property_exists(MysqlShim\Engine::class, 'deferRows')) {
    $option = PHP_VERSION_ID >= 80400 ? Pdo\Mysql::ATTR_USE_BUFFERED_QUERY : PDO::MYSQL_ATTR_USE_BUFFERED_QUERY;
    $p->setAttribute($option, false);
    $active = $p->query('SELECT * FROM `events`');
    if ($active->fetchColumn() === false || Session::$pulls !== 1) {
        throw new RuntimeException('Unexpected export cursor');
    }
    // Leave the read cursor open alongside the uncommitted write on the other connection.
}
$m->begin_transaction();
$m->query('INSERT INTO events VALUES (999)');
$buffer = $m->query('SELECT COUNT(*) FROM events');
echo json_encode([getmypid(), $seen, $buffer->fetch_row()[0]], JSON_THROW_ON_ERROR);
// Deliberately leave both connections and the uncommitted write to request shutdown.
