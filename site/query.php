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

/** The mean time of a call in milliseconds. The clock of a browser has steps of up to 0.1 ms, so one call says little. */
function mean(callable $call): array
{
    $times = 0;
    $start = hrtime(true);
    do {
        $call();
        $ms = (hrtime(true) - $start) / 1e6;
    } while (++$times < 300 && $ms < 150);

    return [$ms / $times, $times];
}

function answer(array $columns, array $rows, int $affected): array
{
    return ['columns' => $columns, 'rows' => array_slice($rows, 0, 100), 'count' => count($rows), 'affected' => $affected];
}

$input = json_decode(file_get_contents('/input.json'), true);
$sql = $input['sql'];
$text = fn (string $value): string => "'" . addcslashes($value, "\\'") . "'";
$output = ['rejected' => [], 'error' => null, 'result' => null, 'table' => null, 'first' => null, 'next' => null, 'bare' => null, 'plan' => []];

// The table of the page, once with the bridge and once as somebody would write it for SQLite.
$db = Engine::open(':memory:', ['database' => 'demo', 'variables' => ['max_allowed_packet' => 67108864]]);
$db->query('CREATE TABLE loan (id INT AUTO_INCREMENT PRIMARY KEY, title VARCHAR(80) NOT NULL, city VARCHAR(20) NOT NULL,'
    . ' days INT NOT NULL, borrowed DATE NOT NULL, KEY city (city))');
$plain = new PDO('sqlite::memory:');
$plain->exec('CREATE TABLE loan (id INTEGER PRIMARY KEY, title VARCHAR(80) NOT NULL, city VARCHAR(20) NOT NULL,'
    . ' days INT NOT NULL, borrowed DATE NOT NULL)');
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
} catch (Throwable $e) {
    $output['error'] = ['errno' => $e->errno ?? 0, 'message' => $e->getMessage()];
}
$after = $db->stats();
$pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]);
$output['trace'] = DemoStatement::$trace;
$output['route'] = match (true) {
    $after['translated'] > $before['translated'] => 'translated',
    $after['direct'] > $before['direct'] => 'direct',
    $after['canned'] > $before['canned'] => 'canned',
    default => null,
};

// The statement that does the work. The others read the schema, or open and close a transaction.
$own = preg_grep('~^\s*(?:BEGIN|COMMIT|ROLLBACK|SAVEPOINT|RELEASE|PRAGMA)\b~i', DemoStatement::$trace, PREG_GREP_INVERT);
$output['statement'] = $statement = $own === [] ? null : trim(end($own));

if ($output['error'] === null) {
    try {
        // Before the repeats, which would change the rows again.
        $output['table'] = $db->query('SELECT id, title, city, days, borrowed FROM loan ORDER BY id')->rows;
    } catch (Throwable) {
        // The statement dropped the table, or took one of these columns away.
    }
    try {
        $output['next'] = mean(fn () => $db->query($sql));
    } catch (Throwable) {
        // A statement such as CREATE TABLE only works once.
    }
    if ($statement !== null && !str_contains($statement, '?')) {
        try {
            $output['plan'] = array_column($pdo->query('EXPLAIN QUERY PLAN ' . $statement)->fetchAll(PDO::FETCH_ASSOC), 'detail');
            $output['bare'] = mean(fn () => $pdo->query($statement)->fetchAll(PDO::FETCH_NUM));
        } catch (Throwable) {
            // The same.
        }
    }
}

try {
    $query = $plain->query($sql);
    $columns = array_map(fn (int $i): string => $query->getColumnMeta($i)['name'], $query->columnCount() > 0 ? range(0, $query->columnCount() - 1) : []);
    $output['alone'] = answer($columns, $query->fetchAll(PDO::FETCH_NUM), $query->rowCount());
} catch (Throwable $e) {
    $output['alone'] = ['error' => preg_replace('~^SQLSTATE\[\w+\]: [^:]+: \d+ ~', '', $e->getMessage())];
}

echo json_encode($output, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
