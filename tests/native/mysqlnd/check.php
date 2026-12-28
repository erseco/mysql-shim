<?php

declare(strict_types=1);

use MysqlShim\Tests\Mysqlnd\Session;

require $argv[1] . '/autoload.php';
require __DIR__ . '/Session.php';

function check(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

function fails(callable $run, int $errno, string $state): void
{
    try {
        $run();
    } catch (mysqli_sql_exception|PDOException $error) {
        $number = $error instanceof PDOException ? ($error->errorInfo[1] ?? null) : $error->getCode();
        $code = $error instanceof PDOException ? ($error->errorInfo[0] ?? $error->getCode()) : $error->getSqlState();
        check((int) $number === $errno && $code === $state, "Expected $errno/$state, got $number/$code");

        return;
    }
    throw new RuntimeException("Expected $errno");
}

check(phpversion('mysqlnd_bridge') === '0.1.0-dev' && extension_loaded('mysqli') && extension_loaded('pdo_mysql')
    && str_starts_with(mysqli_get_client_info(), 'mysqlnd'), 'Both stock mysqlnd frontends are required');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
if (isset($argv[2])) {
    check((opcache_get_status(false) !== false) === (bool) $argv[2], 'Wrong OPcache mode');
}
$path = tempnam(sys_get_temp_dir(), 'mysqlnd-test-');
try {
    putenv("MYSQL_SQLITE_BRIDGE_PATH=$path");
    putenv('MYSQL_SQLITE_BRIDGE_DBNAME=lab');
    fails(static fn () => new mysqli('localhost', '', '', 'lab'), 2002, 'HY000');
    fails(static fn () => new mysqli('bridge.invalid', '', '', 'other'), 2002, 'HY000');
    fails(static fn () => new PDO('mysql:host=remote.invalid;dbname=lab'), 2002, 'HY000');
    fails(static fn () => new PDO('mysql:host=bridge.invalid;dbname=other'), 2002, 'HY000');
    fails(static fn () => new PDO('mysql:host=bridge.invalid;dbname=lab', null, null, [PDO::ATTR_PERSISTENT => true]), 2002, 'HY000');
    fails(static fn () => new mysqli('bridge.invalid', 'foreign', '', 'lab'), 2002, 'HY000');
    fails(static fn () => new mysqli('bridge.invalid', '', ''), 2002, 'HY000');
    define('MYSQL_SQLITE_BRIDGE_INSTALL', true);
    $i = new mysqli('bridge.invalid', '', '');
    fails(static fn () => $i->query('SELECT 1'), 1046, '3D000');
    fails(static fn () => $i->query('CREATE DATABASE IF NOT EXISTS other;'), 1046, '3D000');
    check($i->query('CREATE DATABASE IF NOT EXISTS lab;') && $i->query('SHOW TABLES FROM lab;')->num_rows === 0, 'Installer');
    fails(static fn () => $i->query('DELETE FROM batch'), 1046, '3D000');
    $i->close();
    $m = mysqli_init();
    check($m->real_connect('bridge.invalid', '', '', 'lab'), 'Preallocated mysqli connection');
    $first = Session::$last;
    check($m->set_charset('utf8mb4') && $m->character_set_name() === 'utf8mb4', 'Charset');
    fails(static fn () => $m->set_charset('latin1'), 2019, 'HY000');
    $m->query('CREATE TABLE book (id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, label VARCHAR(100) NOT NULL UNIQUE)');
    $insert = $m->prepare('INSERT INTO book (label) VALUES (?)');
    $label = "café's";
    $insert->bind_param('s', $label);
    $insert->execute();
    check($insert->affected_rows === 1 && $m->insert_id === 1 && $insert->insert_id === 1, 'Inserted id');
    $label = "niño\0α";
    $insert->execute();
    fails(static fn () => $insert->execute(), 1062, '23000');
    check($insert->affected_rows === -1 && $insert->insert_id === 0, 'No stale upsert information after failure');
    check($m->insert_id === 2, 'Execution failure must preserve the connection ID');
    fails(static fn () => $m->query('DELETE FROM book WHERE ? IS NULL'), 1064, '42000');
    check($m->insert_id === 2, 'Text protocol must reject unbound parameters before execution');
    check($m->query("SELECT '?' AS `?` /* ? */")->fetch_row() === ['?'] && $m->insert_id === 0, 'Quoted markers');
    $bad = new stdClass();
    $insert->bind_param('s', $bad);
    fails(static fn () => $insert->execute(), 1235, 'HY000');
    $blob = null;
    $insert->bind_param('b', $blob);
    fails(static fn () => $insert->execute(), 1235, 'HY000');
    check($m->query('SELECT COUNT(*) FROM book')->fetch_row() === ['2'], 'Unsupported binds cannot write');
    $insert->close();
    $s = $m->prepare("SELECT id, label, '?' AS marker FROM book WHERE id = ?");
    $id = 2;
    $s->bind_param('i', $id);
    $s->execute();
    $result = $s->get_result();
    check($result->num_rows === 1 && $result->fetch_assoc() === ['id' => 2, 'label' => $label, 'marker' => '?'], 'Prepared values');
    $id = 1;
    $s->execute();
    $s->bind_result($n, $name, $marker);
    check($s->fetch() && $n === 1 && $name === "café's" && $marker === '?' && $s->fetch() === null, 'Bound output');
    $s->close();
    $s = $m->prepare('SELECT ?');
    fails(static fn () => $s->execute(), 2031, 'HY000');
    $s->close();
    $m->query('CREATE TABLE batch (k INT PRIMARY KEY)');
    check($m->multi_query("INSERT INTO batch VALUES (1); SELECT ';', k FROM batch; INSERT INTO batch VALUES (1); DELETE FROM batch;"), 'Batch');
    check($m->more_results() && $m->next_result() && $m->store_result()->fetch_row() === [';', '1'], 'Next result');
    fails(static fn () => $m->next_result(), 1062, '23000');
    check(!$m->more_results() && $m->query('SELECT k FROM batch')->fetch_row() === ['1'], 'Stop batch at first error');
    fails(static fn () => $m->query('DELETE FROM batch; SELECT 1'), 1064, '42000');
    check($m->query('SELECT k FROM batch')->fetch_row() === ['1'], 'Ordinary queries reject batches before execution');
    fails(static fn () => $m->query('SELECT k FROM batch', MYSQLI_USE_RESULT), 1235, 'HY000');
    $meta = $m->prepare('SELECT k FROM batch');
    $meta->execute();
    check($meta->result_metadata()->field_count === 1 && $meta->store_result(), 'Buffered statement metadata');
    $meta->bind_result($fetched);
    check($meta->num_rows === 1 && $meta->fetch() && $fetched === 1, 'Buffered result binding');
    $meta->close();
    $m->query('CREATE TABLE measures (price DOUBLE)');
    $m->query('INSERT INTO measures VALUES (12.3456789)');
    $precision = ini_set('precision', '5');
    check($m->query('SELECT price, 0.1+0.2 FROM measures')->fetch_row() === ['12.3456789', '0.3'], 'Text protocol precision');
    ini_set('precision', $precision);
    $m->begin_transaction();
    $m->query("UPDATE book SET label='changed' WHERE id=1");
    check($first->get()->engine->pdo()->query('SELECT label FROM book WHERE id=1')->fetchColumn() === 'changed', 'Connection identity');
    $p = new PDO('mysql:host=bridge.invalid;dbname=lab');
    check($p->query('SELECT label FROM book WHERE id=1')->fetchColumn() === "café's", 'Uncommitted write was visible');
    $m->rollback();
    $m->autocommit(false);
    $m->query("INSERT INTO book (label) VALUES ('temporary')");
    $m->rollback();
    $m->autocommit(true);
    $buffered = $m->query('SELECT id, label FROM book ORDER BY id');
    Session::$last->get()->engine->pdo()->exec('PRAGMA busy_timeout=100');
    $m->begin_transaction();
    $m->query("UPDATE book SET label='provisional' WHERE id=1");
    $m->close();
    check($first->get() === null, 'Session retained after close');
    check($buffered->fetch_all(MYSQLI_NUM) === [['1', "café's"], ['2', $label]], 'Result after disconnect');
    check($buffered->data_seek(0) && $buffered->fetch_row() === ['1', "café's"], 'Buffered seek');
    check($p->beginTransaction() && $p->inTransaction(), 'Transaction status');
    check($p->exec('DELETE FROM book') === 2, 'Closing a writer must release its lock before garbage collection');
    check($p->rollBack() && !$p->inTransaction(), 'Rollback status');
    foreach ([true, false] as $emulated) {
        $p->setAttribute(PDO::ATTR_EMULATE_PREPARES, $emulated);
        $q = $p->prepare('SELECT label FROM book WHERE id=:id');
        foreach ([2 => $label, 1 => "café's"] as $id => $expected) {
            $q->execute(['id' => $id]);
            check($q->fetchColumn() === $expected && $q->fetch() === false, 'PDO statement');
            $q->closeCursor();
        }
        unset($q);
    }
    fails(static fn () => $p->exec("INSERT INTO book (label) VALUES ('unique'); DELETE FROM book"), 1064, '42000');
    fails(static fn () => $p->query('SELECT * FROM missing_table'), 1146, '42S02');
    $buffering = PHP_VERSION_ID >= 80400 ? Pdo\Mysql::ATTR_USE_BUFFERED_QUERY : PDO::MYSQL_ATTR_USE_BUFFERED_QUERY;
    $p->setAttribute($buffering, false);
    // pdo_mysql forwards the unbuffered request through mysql_use_result only on its text path.
    check($p->query('SELECT k FROM batch')->fetchColumn() === 1, 'Prepared protocol still buffers');
    $p->setAttribute(PDO::ATTR_EMULATE_PREPARES, true);
    fails(static fn () => $p->query('SELECT k FROM batch'), 1235, 'HY000');
    $p->setAttribute($buffering, true);
    putenv('MYSQL_SQLITE_BRIDGE_PATH=:memory:');
    putenv('MYSQL_SQLITE_BRIDGE_DBNAME=second');
    $other = new mysqli('bridge.invalid', '', '', 'second');
    $other->query('CREATE TABLE book (id INT PRIMARY KEY)');
    check($other->query('SELECT COUNT(*) FROM book')->fetch_row() === ['0'], 'Independent database');
    check($p->query('SELECT COUNT(*) FROM book')->fetchColumn() === 2, 'An open session keeps its original path');
    $other->close();
    putenv("MYSQL_SQLITE_BRIDGE_PATH=$path");
    putenv('MYSQL_SQLITE_BRIDGE_DBNAME=lab');
    $p->beginTransaction();
    check($p->exec("INSERT INTO book (label) VALUES ('new')") === 1 && (int) $p->lastInsertId() > 2, 'PDO insert');
    $insertId = $p->lastInsertId();
    fails(static fn () => $p->exec("INSERT INTO book (label) VALUES ('new')"), 1062, '23000');
    check($p->lastInsertId() === $insertId, 'Direct failure must preserve the connection ID');
    check($p->query("SELECT label FROM book WHERE label='new'")->fetchColumn() === 'new'
        && $p->lastInsertId() === '0', 'Result clears the API ID');
    $p->commit();
    unset($p);
    for ($i = 0; $i < 100; ++$i) {
        $p = new PDO('mysql:host=bridge.invalid;dbname=lab', null, null, [PDO::ATTR_EMULATE_PREPARES => false]);
        $q = $p->prepare('SELECT COUNT(*) FROM book WHERE id > ?');
        $q->execute([0]);
        check($q->fetchColumn() === 3, 'Unexpected persisted state');
        unset($p, $q);
        check(Session::$last->get() === null, 'Leaked session');
        gc_collect_cycles();
    }
    echo 'PASS PHP ', PHP_VERSION, ' ', mysqli_get_client_info(), ' 100 reopens', "\n";
} finally {
    unset($q, $p, $s, $insert, $m);
    gc_collect_cycles();
    unlink($path);
}
