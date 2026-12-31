<?php

require '/bridge/autoload.php';

use MysqlSqliteBridge\Engine;
use MysqlSqliteBridge\QueryException;

class DemoStatement extends PDOStatement
{
    public static array $trace = [];

    protected function __construct()
    {
        self::$trace[] = $this->queryString;
    }
}

/**
 * The mean time of a call in milliseconds. The clock of a browser has steps of up to 0.1 ms, so one call says little.
 * A write is undone each time: one that adds rows to the table that it reads would never end.
 */
function mean(callable $call, ?Engine $undo): array
{
    [$times, $ms, $start] = [0, 0, hrtime(true)];
    do {
        $undo?->query('START TRANSACTION');
        try {
            $from = hrtime(true);
            $call();
            $ms += (hrtime(true) - $from) / 1e6;
        } finally {
            $undo?->query('ROLLBACK');
        }
    } while (++$times < 300 && (hrtime(true) - $start) / 1e6 < 150);

    return [$ms / $times, $times];
}

/** JSON has no infinite numbers, so they go as text. */
function finite(array $rows): array
{
    return array_map(fn (array $row): array => array_map(fn (mixed $value): mixed => is_float($value) && !is_finite($value) ? (string) $value : $value, $row), $rows);
}

function answer(array $columns, array $rows, int $affected): array
{
    return ['columns' => $columns, 'rows' => finite(array_slice($rows, 0, 100)), 'count' => count($rows), 'affected' => $affected];
}

/** The table for the page, or null when it is too long for it or is not like it any more. */
function rows(callable $query): ?array
{
    try {
        $rows = $query('SELECT id, title, city, days, borrowed FROM loan ORDER BY id LIMIT 201');

        return count($rows) > 200 ? null : finite($rows);
    } catch (Throwable) {
        return null;
    }
}

$input = json_decode(file_get_contents('/input.json'), true);
$sql = $input['sql'];
$text = fn (string $value): string => "'" . addcslashes($value, "\\'") . "'";
$output = ['rejected' => [], 'error' => null, 'result' => null, 'kind' => null, 'route' => null, 'statement' => null, 'table' => null,
    'first' => null, 'next' => null, 'bare' => null, 'plan' => []];

// The table of the page, once with the bridge and once as somebody would write it for SQLite.
$db = Engine::open(':memory:', ['database' => 'demo', 'variables' => ['max_allowed_packet' => 67108864]]);
$db->query('CREATE TABLE loan (id INT AUTO_INCREMENT PRIMARY KEY, title VARCHAR(80) NOT NULL, city VARCHAR(20) NOT NULL,'
    . ' days INT NOT NULL, borrowed DATE NOT NULL, KEY city (city))');
$plain = new PDO('sqlite::memory:');
$plain->exec('CREATE TABLE loan (id INTEGER PRIMARY KEY, title VARCHAR(80) NOT NULL, city VARCHAR(20) NOT NULL,'
    . ' days INT NOT NULL, borrowed DATE NOT NULL)');
// The same index as the bridge, or a query without ORDER BY would give its rows in another order.
$plain->exec('CREATE INDEX loan__city ON loan (city)');
$insert = $plain->prepare('INSERT INTO loan VALUES (?, ?, ?, ?, ?)');
foreach ($input['rows'] as $row) {
    $insert->execute($row);
    try {
        $db->query('INSERT INTO loan VALUES (' . (int) $row[0] . ', ' . implode(', ', array_map($text, array_slice($row, 1))) . ')');
    } catch (QueryException $e) {
        $output['rejected'][] = ['id' => $row[0], 'errno' => $e->errno, 'message' => $e->getMessage()];
    }
}
unset($insert);

$pdo = $db->pdo();
$pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [DemoStatement::class]);
$before = $db->stats();
try {
    $start = hrtime(true);
    $result = $db->query($sql);
    $output['first'] = (hrtime(true) - $start) / 1e6;
    $output['result'] = answer($result->columns, $result->rows, $result->affectedRows);
    $output['kind'] = match (true) {
        $result->columns !== [] => 'read',
        preg_match('~^\s*(?:INSERT|UPDATE|DELETE|REPLACE|WITH)\b~i', $sql) === 1 => 'write',
        default => 'other',
    };
} catch (Throwable $e) {
    $output['error'] = ['errno' => $e->errno ?? 0, 'message' => $e->getMessage()];
}
$after = $db->stats();
$pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]);
$output['trace'] = DemoStatement::$trace;

if ($output['error'] === null) {
    $output['route'] = match (true) {
        $after['translated'] > $before['translated'] => 'translated',
        $after['direct'] > $before['direct'] => 'direct',
        default => 'canned',
    };

    // The statement that does the work comes last. The others read the schema, or open and close a transaction.
    $own = array_map(trim(...), preg_grep('~^\s*(?:BEGIN|COMMIT|ROLLBACK|SAVEPOINT|RELEASE|PRAGMA)\b~i', DemoStatement::$trace, PREG_GREP_INVERT));
    if ($output['kind'] === 'other') {
        // To change how a table is made takes several, between the ones for the notes that the bridge keeps.
        $own = preg_grep('~_mysql_information_schema_|\bsqlite_~', preg_grep('~^(?:CREATE|ALTER|DROP|INSERT|UPDATE|DELETE)\b~i', $own), PREG_GREP_INVERT);
        $own = $own === [] ? [] : [implode(";\n", $own)];
    }
    $output['statement'] = $statement = $own === [] ? null : end($own);
    // Before the repeats.
    $output['table'] = rows(fn (string $select): array => $db->query($select)->rows);
    $undo = $output['kind'] === 'read' ? null : $db;
    // The page gives up after a minute, so what is slow is not repeated.
    $isQuick = $output['first'] < 500;
    if ($isQuick) {
        try {
            $output['next'] = mean(fn () => $db->query($sql), $undo);
        } catch (Throwable) {
            // A statement such as CREATE TABLE only works once.
        }
    }
    if ($statement !== null && $output['kind'] !== 'other' && !str_contains($statement, '?')) {
        try {
            $output['plan'] = array_column($pdo->query('EXPLAIN QUERY PLAN ' . $statement)->fetchAll(PDO::FETCH_ASSOC), 'detail');
            $output['bare'] = $isQuick ? mean(fn () => $pdo->query($statement)->fetchAll(PDO::FETCH_NUM), $undo) : null;
        } catch (Throwable) {
            // The page goes without them.
        }
    }
}

try {
    $query = $plain->query($sql);
    $columns = array_map(fn (int $i): string => $query->getColumnMeta($i)['name'], $query->columnCount() > 0 ? range(0, $query->columnCount() - 1) : []);
    $output['alone'] = answer($columns, $query->fetchAll(PDO::FETCH_NUM), $query->rowCount());
    $output['alone']['table'] = rows(fn (string $select): array => $plain->query($select)->fetchAll(PDO::FETCH_NUM));
} catch (Throwable $e) {
    $output['alone'] = ['error' => preg_replace('~^SQLSTATE\[\w+\]: [^:]+: \d+ ~', '', $e->getMessage())];
}

echo json_encode($output, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
