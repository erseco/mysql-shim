<?php

declare(strict_types=1);

use MysqlShim\Engine;
use MysqlShim\QueryException;

require __DIR__ . '/bootstrap.php';

$driver = $argv[1] ?? 'mysql_sqlite';
experimentalDriver($driver);
putenv('MYSQL_SQLITE_BRIDGE_PATH=:memory:');
$counts = ['statements' => 0, 'errors' => 0];

function compareGroup(string $database, array $queries): void
{
    global $driver, $counts;

    putenv("MYSQL_SQLITE_BRIDGE_DBNAME=$database");
    $db = new PDO("$driver:host=localhost;dbname=$database");
    $reference = Engine::open(':memory:', ['database' => $database, 'translator' => MYSQL_SHIM_TRANSLATOR]);
    foreach ($queries as $sql) {
        ++$counts['statements'];
        try {
            $result = $reference->query($sql);
            $expected = [$result->columns, $result->rows, $result->hasRows ? count($result->rows) : $result->affectedRows];
        } catch (QueryException $error) {
            ++$counts['errors'];
            $expected = [$error->sqlState, $error->errno];
        }
        try {
            $stmt = $db->query($sql);
            $names = [];
            for ($i = 0; $i < $stmt->columnCount(); ++$i) {
                $names[] = $stmt->getColumnMeta($i)['name'];
            }
            $actual = [$names, $stmt->fetchAll(PDO::FETCH_NUM), $stmt->rowCount()];
        } catch (PDOException $error) {
            $actual = array_slice($error->errorInfo, 0, 2);
        }
        expectSame($expected, $actual, $sql);
        if (count($expected) === 3) {
            expectSame((string) $result->insertId, $db->lastInsertId(), $sql);
        }
        expectSame($reference->inTransaction(), $db->inTransaction(), $sql);
    }
    expectSame($reference->stats(), $db->getAttribute(10000), 'Same number of direct and translated statements');
}

$dir = dirname(__DIR__, 2) . '/reference';
$cases = require $dir . '/cases.php';
compareGroup('moodle', array_merge($cases['setup'], $cases['queries'], ...$cases['writes']));
foreach (require $dir . '/scripts.php' as $script) {
    compareGroup('shim_scripts', $script);
}
foreach (require $dir . '/dates.php' as $group) {
    $queries = $group['setup'];
    foreach ($group['statements'] as $entry) {
        if (is_array($entry)) {
            array_push($queries, 'START TRANSACTION', $entry[0], $entry[1], 'ROLLBACK');
        } else {
            $queries[] = $entry;
        }
    }
    compareGroup('shim_dates', $queries);
}

echo json_encode(['status' => 'PASS', 'driver' => $driver, 'php' => PHP_VERSION] + $counts, JSON_THROW_ON_ERROR), "\n";
