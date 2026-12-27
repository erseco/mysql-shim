<?php

declare(strict_types=1);

function expect_result(bool $ok, string $test): void
{
    if (!$ok) {
        throw new RuntimeException("Unexpected mysqli result: $test");
    }
}

$native = phpversion('mysqli') === '0.1.0-sqlite-dev';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
if ($native) {
    require $argv[1] . '/autoload.php';
    require __DIR__ . '/Session.php';
    putenv('MYSQL_SQLITE_BRIDGE_PATH=:memory:');
    putenv('MYSQL_SQLITE_BRIDGE_DBNAME=lab');
    $db = new mysqli('localhost', '', '', 'lab');
} else {
    $password = getenv('MYSQL_ROOT_PASSWORD', true);
    expect_result(($argv[1] ?? '') === 'server' && $password && getenv('LAB_SERVER', true) === 'disposable', 'Use servers.sh');
    for ($i = 0; ; ++$i) {
        try {
            $db = new mysqli('127.0.0.1', 'root', $password, 'lab', 3306);
            break;
        } catch (mysqli_sql_exception) {
            if ($i >= 90) {
                throw new RuntimeException('Disposable server did not become ready');
            }
            sleep(1);
        }
    }
}
$db->set_charset('utf8mb4');
$db->query('CREATE TABLE book (id INT AUTO_INCREMENT PRIMARY KEY, label VARCHAR(100) NOT NULL UNIQUE, price DECIMAL(12,2), data BLOB)');
$insert = $db->prepare('INSERT INTO book(label,price,data) VALUES (?,?,?)');
$label = 'José';
$price = '19.99';
$binary = null;
$insert->bind_param('ssb', $label, $price, $binary);
$insert->send_long_data(2, "\x00\xff");
$insert->execute();
expect_result($insert->insert_id === 1 && $insert->affected_rows === 1, 'Insert ID');
$label = 'Χαρά';
$price = '10.50';
$insert->execute();
expect_result($insert->insert_id === 2, 'Rebinding');
try {
    $insert->execute();
    throw new RuntimeException('Expected duplicate key error');
} catch (mysqli_sql_exception $e) {
    expect_result($e->getCode() === 1062 && $e->getSqlState() === '23000', 'Duplicate key');
}
$db->begin_transaction();
$db->query('UPDATE book SET price=0 WHERE id=2');
$db->query('SAVEPOINT editing');
$db->query('DELETE FROM book');
$db->query('ROLLBACK TO SAVEPOINT editing');
expect_result($db->query('SELECT COUNT(*) FROM book')->fetch_row() === ['2'], 'Savepoint');
$db->rollback();
$rows = $db->query('SELECT id,label,price,HEX(data) FROM book ORDER BY id')->fetch_all();
expect_result($rows[0] === ['1', 'José', '19.99', '00FF'] && $rows[1][1] === $label && (float) $rows[1][2] === 10.5, 'Text protocol and rollback');
$query = $db->prepare('SELECT id,label,price,HEX(data) FROM book WHERE id = ?');
$id = 1;
$query->bind_param('i', $id);
$query->execute();
$row = $query->get_result()->fetch_row();
expect_result($row[0] === 1 && $row[1] === 'José' && (float) $row[2] === 19.99 && $row[3] === '00FF', 'Prepared protocol');
$query->execute([2]);
expect_result($query->get_result()->fetch_row()[0] === 2, 'Execute with array');
$query->execute();
expect_result($query->get_result()->fetch_row()[0] === 2, 'Array binding ownership');
$db->autocommit(false);
$db->query('DELETE FROM book');
$db->rollback();
$db->autocommit(true);
expect_result($db->query('SELECT COUNT(*) FROM book')->fetch_row() === ['2'], 'Autocommit');
echo json_encode([
    'backend' => $native ? 'mysqli_sqlite' : 'official', 'php' => PHP_VERSION, 'server' => $db->server_info,
    'text' => $rows, 'prepared' => $row, 'prepared_types' => array_map('get_debug_type', $row),
], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), "\n";
