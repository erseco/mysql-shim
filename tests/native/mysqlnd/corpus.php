<?php

declare(strict_types=1);

use MysqlShim\Engine;
use MysqlShim\QueryException;
use MysqlShim\Tests\Mysqlnd\Session;

require $argv[1] . '/autoload.php';
require __DIR__ . '/Session.php';

if (phpversion('mysqlnd_bridge') !== '0.1.0-dev') {
    throw new RuntimeException('Run with the test plugin');
}
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
putenv('MYSQL_SQLITE_BRIDGE_PATH=:memory:');

function groups(string $dir): Generator
{
    $cases = require $dir . '/cases.php';
    yield 'moodle' => array_merge($cases['setup'], $cases['queries'], ...$cases['writes']);
    foreach (require $dir . '/scripts.php' as $script) {
        yield 'shim_scripts' => $script;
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
        yield 'shim_dates' => $queries;
    }
}

$count = $errors = 0;
foreach (groups(dirname(__DIR__, 2) . '/reference') as $database => $queries) {
    putenv("MYSQL_SQLITE_BRIDGE_DBNAME=$database");
    $reference = Engine::open(':memory:', ['database' => $database, 'mysql_version' => 80400]);
    $db = new PDO("mysql:host=bridge.invalid;dbname=$database");
    $pdo = Session::$last;
    $m = mysqli_init();
    $m->options(MYSQLI_OPT_INT_AND_FLOAT_NATIVE, true);
    $m->real_connect('bridge.invalid', '', '', $database);
    $mysqli = Session::$last;
    foreach ($queries as $sql) {
        ++$count;
        try {
            $r = $reference->query($sql);
            $expected = [$r->columns, $r->rows, $r->hasRows ? count($r->rows) : $r->affectedRows, $r->insertId];
        } catch (QueryException $e) {
            ++$errors;
            $expected = [$e->sqlState, $e->errno];
        }
        try {
            $s = $db->query($sql);
            $names = [];
            for ($i = 0; $i < $s->columnCount(); ++$i) {
                $names[] = $s->getColumnMeta($i)['name'];
            }
            $actual = [$names, $s->fetchAll(PDO::FETCH_NUM), $s->rowCount(), (int) $db->lastInsertId()];
        } catch (PDOException $e) {
            $actual = array_slice($e->errorInfo, 0, 2);
        }
        if ($actual !== $expected || $reference->inTransaction() !== $db->inTransaction()) {
            throw new RuntimeException("PDO mismatch at $count on $database: $sql");
        }
        try {
            $result = $m->query($sql);
            $actual = [
                $result instanceof mysqli_result ? array_column($result->fetch_fields(), 'name') : [],
                $result instanceof mysqli_result ? $result->fetch_all(MYSQLI_NUM) : [],
                $m->affected_rows, $m->insert_id,
            ];
        } catch (mysqli_sql_exception $e) {
            $actual = [$e->getSqlState(), $e->getCode()];
        }
        if ($actual !== $expected || $reference->inTransaction() !== $mysqli->get()->engine->inTransaction()) {
            throw new RuntimeException("mysqli mismatch at $count on $database: $sql");
        }
    }
    if ($reference->stats() !== $pdo->get()->engine->stats() || $reference->stats() !== $mysqli->get()->engine->stats()) {
        throw new RuntimeException('Mismatched execution counts');
    }
    unset($reference, $s, $db, $m, $result);
    gc_collect_cycles();
}
echo json_encode(['status' => 'PASS', 'php' => PHP_VERSION, 'perFrontend' => $count, 'errors' => $errors], JSON_THROW_ON_ERROR), "\n";
