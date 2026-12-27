<?php

declare(strict_types=1);

use MysqlShim\Tests\Mysqli\Session;

function check(bool $ok, string $test): void
{
    if (!$ok) {
        throw new RuntimeException("Failed: $test");
    }
}

function fails(Closure $operation, int $number, string $state): void
{
    try {
        $operation();
    } catch (mysqli_sql_exception $error) {
        check($error->getCode() === $number && $error->getSqlState() === $state, "Expected $number/$state, got {$error->getCode()}/{$error->getSqlState()}");

        return;
    }
    throw new RuntimeException("Expected $number/$state");
}

function invalid(Closure $operation, string $class): void
{
    try {
        $operation();
    } catch (Error $error) {
        if ($error instanceof $class) {
            return;
        }
        throw $error;
    }
    throw new RuntimeException("Expected $class");
}

check(extension_loaded('mysqli') && phpversion('mysqli') === '0.1.0-sqlite-dev', 'Isolated experimental build required');
foreach (['mysqli', 'mysqli_result', 'mysqli_stmt', 'mysqli_sql_exception'] as $name) {
    check(class_exists($name) && (new ReflectionClass($name))->getExtensionName() === 'mysqli', "Missing class $name");
}
check(function_exists('mysqli_connect') && (new ReflectionFunction('mysqli_connect'))->isInternal(), 'Missing native API');
require $argv[1] . '/autoload.php';
invalid(static fn () => new mysqli('localhost', '', '', 'lab'), Error::class);
require __DIR__ . '/Session.php';

putenv('MYSQL_SQLITE_BRIDGE_PATH');
putenv('MYSQL_SQLITE_BRIDGE_DBNAME=lab');
fails(static fn () => new mysqli('localhost', '', '', 'lab'), 2002, 'HY000');
$installation = sys_get_temp_dir() . '/native-mysqli-' . bin2hex(random_bytes(12)) . '.sqlite';
putenv("MYSQL_SQLITE_BRIDGE_PATH=$installation");
fails(static fn () => new mysqli('localhost', '', '', ''), 2002, 'HY000');
define('MYSQL_SQLITE_BRIDGE_INSTALL', true);
$bootstrap = new mysqli('localhost', '', '', '');
try {
    fails(static fn () => $bootstrap->query('CREATE DATABASE IF NOT EXISTS other;'), 1046, '3D000');
    check(!file_exists($installation), 'No file created on a rejected database name');
    check($bootstrap->query('CREATE DATABASE IF NOT EXISTS lab;') && file_exists($installation), 'Create database');
    check($bootstrap->query('SHOW TABLES FROM lab;')->num_rows === 0, 'Installer sees an empty database');
    fails(static fn () => $bootstrap->query('CREATE TABLE other(id INT)'), 1046, '3D000');
} finally {
    $bootstrap->close();
    if (file_exists($installation)) {
        unlink($installation);
    }
}
putenv('MYSQL_SQLITE_BRIDGE_PATH=relative.sqlite');
fails(static fn () => new mysqli('localhost', '', '', 'lab'), 2002, 'HY000');
$file = tempnam(sys_get_temp_dir(), 'mysqli-bridge-') ?: throw new RuntimeException('No temporary file');
try {
    putenv("MYSQL_SQLITE_BRIDGE_PATH=$file");
    foreach ([['remote.invalid', '', '', 'lab'], ['localhost', '', '', 'other'], ['localhost', '', '', 'lab', 4406],
        ['localhost', '', '', 'lab', 3306, '/tmp/socket'], ['p:localhost', '', '', 'lab'], ['localhost', '', 'unsupported', 'lab']] as $fields) {
        fails(static fn () => mysqli_connect(...$fields), 2002, 'HY000');
    }
    mysqli_report(MYSQLI_REPORT_OFF);
    check(mysqli_connect('remote.invalid', '', '', 'lab') === false && mysqli_connect_errno() === 2002 && mysqli_connect_error() !== null, 'Failed connection state');
    $db = mysqli_init();
    check(!$db->options(MYSQLI_OPT_CONNECT_TIMEOUT, 1), 'Unsupported client options');
    check(!mysqli_real_connect($db, 'localhost', '', '', 'lab', 3306, null, MYSQLI_CLIENT_SSL), 'SSL rejected');
    check($db->connect_errno === 2002 && $db->connect_error !== null, 'Failed initialization');
    check(mysqli_real_connect($db, 'localhost', '', '', 'lab'), 'Connect after failed initialization');
    check(mysqli_connect_errno() === 0 && mysqli_connect_error() === null && $db->connect_errno === 0 && $db->connect_error === null, 'Cleared connection status');
    $first = Session::$last;
    invalid(static function () use ($db): void {
        $db->errno = 1;
    }, Error::class);
    invalid(static function () use ($db): void {
        unset($db->errno);
    }, Error::class);
    invalid(static function () use ($db): void {
        $ref = &$db->errno;
    }, Error::class);
    check(mysqli_errno($db) === 0, 'Read-only status');
    check(mysqli_set_charset($db, 'utf8mb4') && $db->character_set_name() === 'utf8mb4', 'UTF-8');
    check(!$db->set_charset('latin1') && mysqli_errno($db) === 2019, 'Unsupported character set');
    $raw = "A\0B\\C\nD\r'\"\x1a";
    check(mysqli_real_escape_string($db, $raw) === "A\\0B\\\\C\\nD\\r\\'\\\"\\Z", 'Escaping with NUL');

    check(mysqli_query($db, 'CREATE TABLE book (id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, label VARCHAR(100) NOT NULL UNIQUE, amount DOUBLE, data BLOB)') === true, 'DDL');
    $insert = mysqli_prepare($db, 'INSERT INTO book(label, amount, data) VALUES (?, ?, ?)');
    check(mysqli_stmt_param_count($insert) === 3, 'Placeholder count');
    check(!mysqli_stmt_execute($insert) && mysqli_stmt_errno($insert) === 2031, 'Missing parameters');
    $label = "café's";
    $price = 1.25;
    $binary = null;
    invalid(static fn () => $insert->bind_param('si', $label, $price), ArgumentCountError::class);
    invalid(static fn () => $insert->bind_param('sxb', $label, $price, $binary), ValueError::class);
    check(mysqli_stmt_bind_param($insert, 'sdb', $label, $price, $binary), 'Bind by reference');
    $insert->send_long_data(2, "\0\xff");
    mysqli_stmt_send_long_data($insert, 2, 'end');
    check(mysqli_stmt_execute($insert), 'First prepared write');
    check(mysqli_affected_rows($db) === 1 && mysqli_insert_id($db) === 1 && $insert->insert_id === 1, 'Write status');
    $label = 'niño';
    $price = -2.5;
    check($insert->execute() && $insert->insert_id === 2, 'Rebound values');
    check(!$insert->execute() && $db->affected_rows === -1 && $db->insert_id === 0, 'Duplicate under REPORT_OFF');
    check(mysqli_errno($db) === 1062 && mysqli_error($db) !== '' && mysqli_sqlstate($db) === '23000', 'Error state');
    mysqli_report(MYSQLI_REPORT_ERROR);
    $warnings = 0;
    set_error_handler(static function (int $level, string $message) use ($db, $insert, &$warnings): bool {
        check($level === E_WARNING && str_contains($message, '23000/1062'), 'Duplicate warning');
        ++$warnings;
        invalid(static fn () => $insert->close(), Error::class);
        invalid(static fn () => $db->close(), Error::class);

        return true;
    });
    try {
        check(!$insert->execute() && $warnings === 1, 'No re-entry during error reporting');
    } finally {
        restore_error_handler();
    }
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    fails(static fn () => $insert->execute(), 1062, '23000');
    check($insert->sqlstate === '23000' && $insert->errno === 1062, 'Statement error');
    mysqli_stmt_close($insert);
    invalid(static fn () => $insert->execute(), Error::class);
    fails(static fn () => $db->query('INSERT INTO book(label) VALUES (\'unexpected\'); DELETE FROM book'), 1064, '42000');
    fails(static fn () => $db->query('SELECT * FROM missing_table'), 1146, '42S02');
    fails(static fn () => $db->prepare('SELECT :named'), 1064, '42000');
    check($db->query('SELECT COUNT(*) FROM book')->fetch_row() === ['2'], 'No repeated or partial writes');
    check($db->errno === 0 && $db->error === '' && $db->sqlstate === '00000', 'Cleared errors');

    $select = $db->prepare("SELECT id, label, amount, data, '?' AS marker FROM book WHERE id = ? /* ? */");
    check($select->param_count === 1, 'Quoted question mark and comment');
    $id = 1;
    $select->bind_param('i', $id);
    check($select->execute(), 'Prepared read');
    $r = mysqli_stmt_get_result($select);
    check(mysqli_num_rows($r) === 1 && mysqli_num_fields($r) === 5 && mysqli_fetch_row($r) === [1, "café's", 1.25, "\0\xffend", '?'], 'Prepared binary and numeric types');
    check($select->get_result() === false, 'Single result ownership');
    $id = 2;
    check($select->execute(), 'Repeat with a new ID');
    $select->bind_result($number, $text, $amount, $data, $marker);
    check($select->fetch() && [$number, $text, $amount, $data, $marker] === [2, 'niño', -2.5, null, '?'] && $select->fetch() === null, 'Bound outputs and exhausted cursor');
    invalid(static fn () => $select->execute(['id' => 1]), ValueError::class);
    check($select->execute([1]) && $select->get_result()->fetch_assoc()['id'] === 1, 'Execute with positional values');
    check($select->execute() && $select->get_result()->fetch_assoc()['id'] === 1, 'Array execution replaces prior bindings');
    $select->close();

    check(mysqli_real_query($db, 'SELECT id, label, amount FROM book ORDER BY id'), 'Deferred result');
    fails(static fn () => $db->query('SELECT 9'), 2014, 'HY000');
    $r = mysqli_store_result($db);
    check($r->num_rows === 2 && $r->field_count === 3 && $db->store_result() === false, 'Stored result');
    check(mysqli_fetch_array($r, MYSQLI_ASSOC) === ['id' => '1', 'label' => "café's", 'amount' => '1.25'], 'Text protocol values');
    $both = mysqli_fetch_array($r);
    check($both[0] === '2' && $both['label'] === 'niño' && !$r->data_seek(2), 'BOTH shape');
    check(mysqli_data_seek($r, 1) && $r->fetch_object()->amount === '-2.5', 'Seek and object shape');
    mysqli_free_result($r);
    invalid(static fn () => $r->fetch_row(), Error::class);
    $active = $db->query('SELECT id FROM book ORDER BY id', MYSQLI_USE_RESULT);
    check($active->num_rows === 0, 'Unknown size until EOF');
    invalid(static fn () => $active->data_seek(1), Error::class);
    fails(static fn () => $db->query('SELECT 9'), 2014, 'HY000');
    check($active->fetch_all() === [['1'], ['2']] && $active->num_rows === 2, 'Released at EOF');
    $active = $db->query('SELECT id FROM book', MYSQLI_USE_RESULT);
    unset($active);
    check($db->query('SELECT 9')->fetch_row() === ['9'], 'Released on destruction');

    check(mysqli_multi_query($db, "SELECT 'x;?'; SELECT 2;"), 'Multiple statements');
    check($db->store_result()->fetch_row() === ['x;?'] && mysqli_more_results($db), 'First result');
    check($db->next_result() && $db->store_result()->fetch_row() === ['2'] && !$db->more_results(), 'Second result');
    check($db->multi_query("UPDATE book SET amount=1.25 WHERE id=1; INSERT INTO book(label) VALUES ('niño'); DELETE FROM book"), 'Failing batch');
    fails(static fn () => $db->next_result(), 1062, '23000');
    check(!$db->more_results() && $db->query('SELECT COUNT(*) FROM book')->fetch_row() === ['2'], 'Stopped failed batch');

    check(mysqli_begin_transaction($db), 'Begin transaction');
    $db->query("UPDATE book SET label='changed' WHERE id=1");
    check($first->get()->engine->pdo()->query('SELECT label FROM book WHERE id=1')->fetchColumn() === 'changed', 'Connection identity');
    $reader = new PDO("sqlite:$file");
    check($reader->query('SELECT label FROM book WHERE id=1')->fetchColumn() === "café's", 'Uncommitted change invisible on another connection');
    unset($reader);
    check(mysqli_rollback($db), 'Rollback');
    check(mysqli_autocommit($db, false), 'Autocommit off');
    $db->query("INSERT INTO book(label) VALUES ('temporary')");
    check($db->rollback() && $db->autocommit(true), 'Rollback implicit transaction');
    check($db->begin_transaction() && $db->query("INSERT INTO book(label) VALUES ('committed')") && mysqli_commit($db), 'Commit');
    $buffered = $db->query('SELECT label FROM book ORDER BY id');
    $diag = mysqli_sqlite_diagnostics($db);
    check($diag['routes']['direct'] > 0 && $diag['routes']['translated'] > 0, 'Both SQL paths');
    $db->begin_transaction();
    $db->query('DELETE FROM book');
    check(mysqli_close($db) && $first->get() === null, 'Close releases session');
    check($buffered->fetch_all() === [["café's"], ['niño'], ['committed']], 'Read buffered data after disconnect');
    invalid(static fn () => $db->query('SELECT 1'), Error::class);
    for ($i = 0; $i < 25; ++$i) {
        $db = mysqli_connect('127.0.0.1', '', '', 'lab');
        check($db->query('SELECT COUNT(*) FROM book')->fetch_row() === ['3'], 'Persistence and rollback on close');
        $cycle = $db->prepare('SELECT ?');
        $cycle->bind_param('s', $cycle);
        unset($cycle, $db);
        gc_collect_cycles();
        check(Session::$last->get() === null, 'Binding cycle collected');
    }
    echo json_encode($diag, JSON_THROW_ON_ERROR), "\n";
} finally {
    unset($first, $insert, $r, $select, $active, $cycle, $db, $reader, $buffered);
    gc_collect_cycles();
    unlink($file);
}
