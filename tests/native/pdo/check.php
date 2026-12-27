<?php

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

function fails(Closure $operation, ?string $state = null, ?int $number = null): void
{
    try {
        $operation();
    } catch (PDOException $error) {
        if ($state !== null) {
            expectSame($state, $error->getCode(), 'SQLSTATE');
        }
        if ($number !== null) {
            expectSame($number, $error->errorInfo[1], 'Native error number');
        }

        return;
    }
    throw new RuntimeException('Expected a PDOException.');
}

$driver = $argv[1] ?? 'mysql_sqlite';
experimentalDriver($driver);
$opcache = function_exists('opcache_get_status') && (opcache_get_status(false)['opcache_enabled'] ?? false);
if (isset($argv[2])) {
    expectSame((bool) (int) $argv[2], $opcache, 'Requested OPcache mode');
}
$dsn = "$driver:host=localhost;dbname=omeka;port=3306;charset=utf8mb4;";
putenv('MYSQL_SQLITE_BRIDGE_DBNAME=omeka');
putenv('MYSQL_SQLITE_BRIDGE_PATH');
fails(static fn () => new PDO($dsn));
putenv('MYSQL_SQLITE_BRIDGE_PATH=relative.sqlite');
fails(static fn () => new PDO($dsn));
putenv('MYSQL_SQLITE_BRIDGE_PATH=:memory:');
foreach ([
    'host=remote.invalid;dbname=omeka', 'host=localhost;dbname=other',
    'host=localhost;dbname=omeka;host=localhost', 'host=localhost;dbname=omeka;port=5555',
    'host=localhost;dbname=omeka;charset=latin1', 'host=localhost;dbname=omeka;unix_socket=/tmp/mysql.sock',
    'host=localhost', 'dbname=omeka', 'host=localhost;dbname=omeka;path=/tmp/another',
] as $fields) {
    fails(static fn () => new PDO("$driver:$fields"));
}
fails(static fn () => new PDO($dsn, 'test', 'rejected'));
fails(static fn () => new PDO($dsn, null, null, [PDO::ATTR_PERSISTENT => true]));
$initialized = new PDO($dsn, null, null, [1002 => 'CREATE TABLE warm (n INT)', PDO::ATTR_TIMEOUT => 2]);
$handle = $initialized->getAttribute(10001);
expectSame(2000, $handle->query('PRAGMA busy_timeout')->fetchColumn());
expectSame(true, $initialized->setAttribute(PDO::ATTR_TIMEOUT, 0));
expectSame(0, $handle->query('PRAGMA busy_timeout')->fetchColumn());
foreach ([-1, 2147484] as $seconds) {
    fails(static fn () => $initialized->setAttribute(PDO::ATTR_TIMEOUT, $seconds), 'IM001');
}
expectSame(0, $handle->query('PRAGMA busy_timeout')->fetchColumn());
unset($handle);
expectSame(0, $initialized->query('SELECT COUNT(*) FROM warm')->fetchColumn());
unset($initialized);
$db = new PDO($dsn, 'root', '');
expectSame($driver, $db->getAttribute(PDO::ATTR_DRIVER_NAME));
expectSame(true, $db->getAttribute(PDO::ATTR_EMULATE_PREPARES));
expectSame(true, $db->getAttribute(1000));
expectSame(true, str_contains($db->getAttribute(PDO::ATTR_CLIENT_VERSION), 'on SQLite'));
expectSame($db->query('SELECT VERSION()')->fetchColumn(), $db->getAttribute(PDO::ATTR_SERVER_VERSION));
expectSame('omeka', $db->query('SELECT DATABASE()')->fetchColumn());
if ($driver === 'mysql') {
    expectSame(1000, PDO::MYSQL_ATTR_USE_BUFFERED_QUERY);
    expectSame(1002, PDO::MYSQL_ATTR_INIT_COMMAND);
    if (PHP_VERSION_ID >= 80400) {
        expectSame(Pdo\Mysql::class, get_class(PDO::connect($dsn)));
        expectSame(1000, Pdo\Mysql::ATTR_USE_BUFFERED_QUERY);
    }
}
fails(static fn () => $db->setAttribute(1000, false), 'IM001');
fails(static fn () => $db->setAttribute(PDO::ATTR_EMULATE_PREPARES, false), 'IM001');
fails(static fn () => $db->prepare('SELECT 1', [PDO::ATTR_CURSOR => PDO::CURSOR_SCROLL]), 'IM001');
fails(static fn () => $db->prepare('SELECT 1', [1000 => false]), 'IM001');
fails(static fn () => $db->prepare('SELECT 1', [PDO::ATTR_EMULATE_PREPARES => false]), 'IM001');
fails(static fn () => $db->query('SELECT 1; SELECT 2'), 'IM001');

$db->exec('CREATE TABLE item (id INT AUTO_INCREMENT PRIMARY KEY, title VARCHAR(190) NOT NULL UNIQUE, data LONGBLOB)');
$insert = $db->prepare('INSERT INTO item(title, data) VALUES(:title, :bytes)');
expectSame(true, $insert->getAttribute(PDO::ATTR_EMULATE_PREPARES));
$value = "one'; DELETE FROM item; -- ?";
$bytes = "\0\xff'\\";
$insert->bindParam(':title', $value);
$insert->bindValue('bytes', $bytes, PDO::PARAM_LOB);
expectSame(true, $insert->execute());
expectSame('1', $db->lastInsertId());
expectSame(1, $insert->rowCount());
expectSame([$value, $bytes], $db->query('SELECT title, data FROM item')->fetch(PDO::FETCH_NUM));
expectSame('0', $db->lastInsertId(), 'PDO MySQL resets the ID on SELECT');
expectSame(1, $db->query('SELECT LAST_INSERT_ID()')->fetchColumn());
$value = 'two';
$insert->execute();
expectSame('2', $db->lastInsertId());
fails(static fn () => $insert->execute(), '23000', 1062);
expectSame('2', $db->lastInsertId(), 'A failed insert preserves the ID');
expectSame('23000', $insert->errorCode());
expectSame(1062, $insert->errorInfo()[1]);
$value = 'three';
$insert->execute();
expectSame(['00000', null, null], $insert->errorInfo());
expectSame(3, $db->query('SELECT COUNT(*) FROM item')->fetchColumn());
expectSame(1, $db->exec("UPDATE item SET title='second' WHERE id=2"));
expectSame(1, $db->exec("UPDATE item SET title='second' WHERE id=2"), 'Known matched-vs-changed difference');
expectSame(1, $db->exec("DELETE FROM item WHERE id=3; UPDATE item SET title='first' WHERE id=1"));
$st = $db->prepare('SELECT id, title FROM item WHERE id >= ? ORDER BY id');
expectSame(false, $st->getColumnMeta(0), 'Before execution');
$st->execute([1]);
expectSame(2, $st->columnCount());
expectSame(false, $st->getColumnMeta(2), 'Past the last column');
expectSame('title', $st->getColumnMeta(1)['name']);
expectSame(2, $st->rowCount());
expectSame(['id' => 1, 'title' => 'first'], $st->fetch(PDO::FETCH_ASSOC));
expectSame('second', $db->query('SELECT title FROM item WHERE id=2')->fetchColumn());
expectSame(['id' => 2, 'title' => 'second'], (array) $st->fetch(PDO::FETCH_OBJ));
expectSame(false, $st->fetch());
$st->execute([2]);
expectSame([2], $st->fetchAll(PDO::FETCH_COLUMN));
$st->closeCursor();
expectSame(false, $st->getColumnMeta(0), 'After closing the cursor');
$st->execute([3]);
expectSame(0, $st->rowCount());
expectSame(2, $st->columnCount());
expectSame([], $st->fetchAll());
$db->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, true);
expectSame(['1', '2'], $db->query('SELECT id FROM item ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
$db->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, false);

$st = $db->prepare("SELECT ? AS `a?`, '?' AS b, ? AS c, ? AS d /* ? */ # ?");
$st->bindValue(1, '42', PDO::PARAM_INT);
$st->bindValue(2, true, PDO::PARAM_BOOL);
$st->bindValue(3, 'ignored', PDO::PARAM_NULL);
$st->execute();
expectSame(['a?' => 42, 'b' => '?', 'c' => 1, 'd' => null], $st->fetch(PDO::FETCH_ASSOC));
$st = $db->prepare('SELECT :a, :a');
$st->execute(['a' => 'é']);
expectSame(['é', 'é'], $st->fetch(PDO::FETCH_NUM));
fails(static fn () => $db->prepare('SELECT :a, ?')->execute(['a' => 'x', 0 => 'y']), 'HY093');
fails(static fn () => $db->prepare('SELECT ?')->execute(), 'HY093');
fails(static fn () => $db->prepare('DELETE FROM item')->execute(['unused']), 'HY093');
expectSame(2, $db->query('SELECT COUNT(*) FROM item')->fetchColumn());
expectSame("x'00ff275c'", $db->quote($bytes, PDO::PARAM_LOB));
$text = "d'Artagnan \\ ¿?";
expectSame($text, $db->query('SELECT ' . $db->quote($text))->fetchColumn());

$db->beginTransaction();
$db->exec("INSERT INTO item(title) VALUES('rolled back')");
$rolledBackId = $db->lastInsertId();
expectSame(3, $db->getAttribute(10001)->query('SELECT COUNT(*) FROM item')->fetchColumn());
$db->exec('SAVEPOINT t');
$db->exec('DELETE FROM item');
$db->exec('ROLLBACK TO SAVEPOINT t');
expectSame(3, $db->query('SELECT COUNT(*) FROM item')->fetchColumn());
$db->rollBack();
expectSame(2, $db->query('SELECT COUNT(*) FROM item')->fetchColumn());
expectSame(2, $db->getAttribute(10001)->query('SELECT COUNT(*) FROM item')->fetchColumn());
$db->beginTransaction();
$db->exec("INSERT INTO item(title) VALUES('committed')");
expectSame($rolledBackId, $db->lastInsertId(), 'Known ID reuse after rollback');
$db->commit();
expectSame('0', $db->lastInsertId());
$db->exec('START TRANSACTION');
expectSame(true, $db->inTransaction());
$db->exec('ALTER TABLE item ADD note TEXT');
expectSame(false, $db->inTransaction());
$db->setAttribute(PDO::ATTR_AUTOCOMMIT, false);
$db->exec('DELETE FROM item');
expectSame(true, $db->inTransaction());
$db->rollBack();
$db->setAttribute(PDO::ATTR_AUTOCOMMIT, true);
expectSame(3, $db->query('SELECT COUNT(*) FROM item')->fetchColumn());
expectSame(false, $db->inTransaction());
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);
expectSame(false, $db->exec("INSERT INTO item(title) VALUES('committed')"));
expectSame('23000', $db->errorCode());
expectSame(1062, $db->errorInfo()[1]);
expectSame(false, $db->query('SELECT * FROM absent'));
expectSame(1146, $db->errorInfo()[1]);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_WARNING);
$warnings = [];
set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
    $warnings[] = [$level, str_contains($message, 'SQLSTATE[23000]')];

    return true;
});
try {
    expectSame(false, $db->exec("INSERT INTO item(title) VALUES('committed')"));
} finally {
    restore_error_handler();
}
expectSame([[E_WARNING, true]], $warnings);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
expectSame(3, $db->query('SELECT COUNT(*) FROM item')->fetchColumn());
expectSame(['00000', null, null], $db->errorInfo());
$stats = $db->getAttribute(10000);
expectSame(true, $stats['direct'] > 0 && $stats['translated'] > 0);
$handle = WeakReference::create($db->getAttribute(10001));
unset($st, $insert, $db);
gc_collect_cycles();
expectSame(null, $handle->get(), 'Statement and translator references released');

$path = tempnam(sys_get_temp_dir(), 'bridge-pdo');
putenv("MYSQL_SQLITE_BRIDGE_PATH=$path");
$file = new PDO($dsn);
$file->exec('CREATE TABLE saved (id INT PRIMARY KEY)');
$file->exec('INSERT INTO saved VALUES (1)');
$file->beginTransaction();
$file->exec('INSERT INTO saved VALUES (2)');
$handle = WeakReference::create($file->getAttribute(10001));
unset($file);
gc_collect_cycles();
expectSame(null, $handle->get(), 'SQLite connection released');
$reopened = new PDO($dsn);
expectSame([1], $reopened->query('SELECT id FROM saved')->fetchAll(PDO::FETCH_COLUMN));
$reopened->exec('INSERT INTO saved VALUES (3)');
fails(static fn () => $reopened->exec('INSERT INTO saved VALUES (4); INSERT INTO saved VALUES (4); INSERT INTO saved VALUES (5)'), '23000', 1062);
expectSame([1, 3, 4], $reopened->query('SELECT id FROM saved ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
unset($reopened);
gc_collect_cycles();
unlink($path);

putenv('MYSQL_SQLITE_BRIDGE_PATH=:memory:');
for ($i = 0; $i < 100; ++$i) {
    $connection = new PDO($dsn);
    $statement = $connection->query('SELECT 42');
    unset($connection);
    expectSame(42, $statement->fetchColumn());
    unset($statement);
    gc_collect_cycles();
}

echo json_encode(['status' => 'PASS', 'driver' => $driver, 'php' => PHP_VERSION, 'opcache' => $opcache, 'stats' => $stats], JSON_THROW_ON_ERROR), "\n";
