<?php

declare(strict_types=1);

use MysqlShim\Engine;
use MysqlShim\Mysqli\Connection;
use MysqlShim\Tests\Mysqli\Session;

if (phpversion('mysqli') !== '0.1.0-sqlite-dev') {
    throw new RuntimeException('Use the isolated test extension');
}
require $argv[1] . '/autoload.php';
require __DIR__ . '/Session.php';
putenv('MYSQL_SQLITE_BRIDGE_PATH=:memory:');
mysqli_report(MYSQLI_REPORT_OFF);

function capture_result(Connection|mysqli $db, string $sql): array
{
    $result = $db->query($sql);
    $status = [$db->errno, $db->sqlstate, $db->insert_id, $db->affected_rows, $db->field_count];
    if (is_bool($result)) {
        return [$status, $result];
    }

    return [$status, $result->num_rows, $result->field_count, $result->fetch_all(MYSQLI_BOTH)];
}

function groups(string $directory): Generator
{
    $cases = require "$directory/cases.php";
    yield ['moodle', array_merge($cases['setup'], $cases['queries'], ...$cases['writes'])];
    foreach (require "$directory/scripts.php" as $script) {
        yield ['shim_scripts', $script];
    }
    foreach (require "$directory/dates.php" as $script) {
        $queries = $script['setup'];
        foreach ($script['statements'] as $entry) {
            if (is_array($entry)) {
                array_push($queries, 'START TRANSACTION', $entry[0], $entry[1], 'ROLLBACK');
            } else {
                $queries[] = $entry;
            }
        }
        yield ['shim_dates', $queries];
    }
}

$counts = ['groups' => 0, 'statements' => 0, 'errors' => 0];
foreach (groups(dirname(__DIR__, 2) . '/reference') as [$database, $statements]) {
    ++$counts['groups'];
    putenv("MYSQL_SQLITE_BRIDGE_DBNAME=$database");
    $db = new mysqli('localhost', '', '', $database);
    $control = new Connection(Engine::open(':memory:', ['database' => $database, 'mysql_version' => 80400]), '8.4.0-sqlite');
    foreach ($statements as $i => $sql) {
        ++$counts['statements'];
        $expected = capture_result($control, $sql);
        $actual = capture_result($db, $sql);
        if ($actual !== $expected || $control->engine()->inTransaction() !== Session::$last->get()->engine->inTransaction()) {
            throw new RuntimeException("Mismatch in group {$counts['groups']}, statement $i");
        }
        if ($db->errno !== 0) {
            ++$counts['errors'];
        }
    }
    if ($control->engine()->stats() !== mysqli_sqlite_diagnostics($db)['routes']) {
        throw new RuntimeException("Different execution paths in group {$counts['groups']}");
    }
    $db->close();
    unset($control);
    gc_collect_cycles();
}
echo json_encode(['status' => 'PASS', 'module' => phpversion('mysqli'), 'php' => PHP_VERSION] + $counts, JSON_THROW_ON_ERROR), "\n";
