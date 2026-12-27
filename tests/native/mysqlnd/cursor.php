<?php

declare(strict_types=1);

use MysqlShim\Tests\Mysqlnd\Session;

require $argv[1] . '/autoload.php';
require __DIR__ . '/Session.php';

function check(bool $ok, string $test): void
{
    if (!$ok) {
        throw new RuntimeException($test);
    }
}

function fails(callable $run, int $errno): void
{
    try {
        $run();
    } catch (mysqli_sql_exception|PDOException $error) {
        check(($error instanceof PDOException ? $error->errorInfo[1] : $error->getCode()) === $errno, 'Unexpected error ' . $error->getMessage());

        return;
    }
    throw new RuntimeException("Expected $errno");
}

check(phpversion('mysqlnd_bridge') === '0.1.0-dev' && property_exists(MysqlShim\Engine::class, 'deferRows'), 'Use the cursor build and patched lab package');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
putenv('MYSQL_SQLITE_BRIDGE_PATH=:memory:');
putenv('MYSQL_SQLITE_BRIDGE_DBNAME=lab');
$option = PHP_VERSION_ID >= 80400 ? Pdo\Mysql::ATTR_USE_BUFFERED_QUERY : PDO::MYSQL_ATTR_USE_BUFFERED_QUERY;
$sql = 'SELECT * FROM `items`';
$probe = 'SELECT * FROM `watched`';
foreach (['pdo', 'mysqli'] as $name) {
    $db = $name === 'pdo' ? new PDO('mysql:host=bridge.invalid;dbname=lab', null, null, [PDO::ATTR_EMULATE_PREPARES => true]) : new mysqli('bridge.invalid', '', '', 'lab');
    Session::$pulls = 0;
    $handle = Session::$last->get()->engine->pdo();
    $db->query('CREATE TABLE items (id INT PRIMARY KEY, label VARCHAR(100), price DOUBLE)');
    $db->query("INSERT INTO items VALUES (1,'niño',1.25),(2,NULL,0.5),(3,'last',-5.0)");
    $visits = 0;
    $watch = static function (int $id) use (&$visits): int {
        ++$visits;

        return $id;
    };
    if (method_exists($handle, 'createFunction')) {
        $handle->createFunction('observe_row', $watch, 1);
    } else {
        $handle->sqliteCreateFunction('observe_row', $watch, 1);
    }
    $handle->exec('CREATE VIEW watched AS SELECT observe_row(id) AS observed FROM items');
    // SQLite raises an integer overflow on the second row, after one successful fetch.
    $handle->exec('CREATE VIEW broken AS SELECT abs(CASE WHEN id=2 THEN -9223372036854775808 ELSE id END) AS n FROM items');
    $bad = 'SELECT * FROM `broken`';
    if ($db instanceof PDO) {
        $db->setAttribute($option, false);
        $stmt = $db->query($probe);
        check($visits <= 1 && $stmt->rowCount() === 0, 'PDO prefetched the result');
        check($stmt->fetchColumn() === 1 && $visits === 1, 'First PDO row');
        fails(static fn () => $db->query('DELETE FROM items'), 2014);
        $stmt->closeCursor();
        check($visits === 1, 'Closing a cursor read more rows');
        $stmt = $db->query($sql);
        $rows = [];
        while (($row = $stmt->fetch(PDO::FETCH_NUM)) !== false) {
            $rows[] = $row;
        }
        check($rows === [[1, 'niño', 1.25], [2, null, 0.5], [3, 'last', -5.0]], 'Export types');
        $stmt->closeCursor();
        fails(static fn () => $db->query('SELECT id FROM items'), 1235);
        $stmt = $db->query($sql);
        check($stmt->fetchColumn() === 1, 'First active row');
        fails(static fn () => $db->query('SELECT 9'), 2014);
        check($stmt->fetchColumn() === 2 && $stmt->fetchColumn() === 3 && $stmt->fetchColumn() === false, 'Resume after rejected concurrent query');
        $stmt->closeCursor();
        $stmt = $db->query($bad);
        check($stmt->fetchColumn() === 1, 'PDO first row before error');
        fails(static fn () => $stmt->fetchColumn(), 1105);
        $stmt->closeCursor();
        $db->setAttribute($option, true);
        fails(static fn () => $db->query($bad), 1105);
        check($db->query($sql)->fetchAll(PDO::FETCH_NUM) === $rows, 'Restoring buffered PDO');
        $db->setAttribute($option, false);
        $stmt = $db->query($probe);
        unset($stmt);
        $db->setAttribute($option, true);
        check($db->query('SELECT COUNT(*) FROM items')->fetchColumn() === 3, 'PDO destructor and blocked write');
    } else {
        $db->real_query($probe);
        $result = $db->use_result();
        check($result->type === MYSQLI_USE_RESULT && $visits <= 1, 'mysqli prefetched the result');
        check($result->fetch_row() === ['1'] && $visits === 1, 'First mysqli row');
        fails(static fn () => $db->query('DELETE FROM items'), 2014);
        $result->free();
        check($visits === 1, 'Freeing a cursor read more rows');
        $result = $db->query($sql, MYSQLI_USE_RESULT);
        check($result->fetch_row() === ['1', 'niño', '1.25'] && $result->lengths === [1, 5, 4], 'Text protocol and byte lengths');
        check($result->fetch_row() === ['2', null, '0.5'], 'Null field');
        check($result->fetch_row() === ['3', 'last', '-5'] && $result->fetch_row() === null, 'End of cursor');
        check($result->num_rows === 3, 'Row count at EOF');
        $failed = $db->query($bad, MYSQLI_USE_RESULT);
        check($failed->fetch_row() === ['1'], 'mysqli first row before error');
        fails(static fn () => $failed->fetch_row(), 1105);
        $failed->free();
        fails(static fn () => $db->query($bad), 1105);
        $buffer = $db->query($sql);
        check($buffer->num_rows === 3 && $buffer->data_seek(1) && $buffer->fetch_row()[0] === '2', 'Buffered seek');
        $buffer->free();
        $result = $db->query($probe, MYSQLI_USE_RESULT);
        $db->close();
        $result->free();
    }
    check(Session::$pulls >= 5, 'The driver did not stream the rows');
    unset($db, $handle, $stmt, $watch, $buffer, $result);
    gc_collect_cycles();
    check(Session::$last->get() === null, 'Leaked connection');
}
echo 'PASS PHP ', PHP_VERSION, " PDO and mysqli table cursors\n";
