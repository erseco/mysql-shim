<?php

declare(strict_types=1);

/**
 * Runs the statements of a trace on a real server and on the library, and tells where the answers differ:
 *
 *     php tests/workload/replay.php <trace> <host:port> <user> <password> <database> [options]
 *
 * The trace has to start with an empty database. The database of that name is dropped on the server.
 *   --passthrough=0   send everything through the translator
 *   --dist=<copy>     use an installed copy of the library instead of this checkout
 *   --ignore=<regex>  leave out the statements that match
 *   --json=<file>     write every difference
 *   --version=<n>     the version that the library says it has, such as 80400
 */
mysqli_report(MYSQLI_REPORT_OFF);
[, $trace, $address, $user, $password, $database] = array_pad(array_values(array_filter($argv, static fn (string $a): bool => !str_starts_with($a, '--'))), 6, '');
$options = [];
foreach ($argv as $argument) {
    if (preg_match('~^--(\w+)=(.*)$~s', $argument, $match) === 1) {
        $options[$match[1]] = $match[2];
    }
}
if (isset($options['dist'])) {
    require $options['dist'] . '/autoload.php';
    require_once $options['dist'] . '/translator/load.php';
    $translator = $options['dist'] . '/translator/load.php';
} else {
    require __DIR__ . '/../bootstrap.php';
    $translator = MYSQL_SHIM_TRANSLATOR;
}
require __DIR__ . '/lib.php';

[$host, $port] = explode(':', $address . ':3306');
$server = new mysqli($host, $user, $password, '', (int) $port);
$server->set_charset('utf8mb4');
$server->query("DROP DATABASE IF EXISTS `$database`");
$server->query("CREATE DATABASE `$database` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$server->select_db($database);
// The connection of the library speaks UTC and has no time zones.
$server->query("SET SESSION time_zone = '+00:00'");
$engine = MysqlSqliteBridge\Engine::open(':memory:', ['translator' => $translator, 'database' => $database, 'mysql_version' => (int) ($options['version'] ?? 80400), 'passthrough' => ($options['passthrough'] ?? '1') === '1']);
$library = new MysqlSqliteBridge\Mysqli\Connection($engine, 'replay');

/** What is not expected to be equal: what the server says of itself, the clock and chance. */
$own = '~\b(?:SHOW\s+(?:VARIABLES|STATUS|ENGINES|WARNINGS|PROCESSLIST|GLOBAL|SESSION|COLLATION|CHARACTER|TABLE\s+STATUS|GRANTS)|@@|VERSION\s*\(|CONNECTION_ID|GET_LOCK|RELEASE_LOCK|IS_FREE_LOCK|RAND\s*\(|NOW\s*\(|CURRENT_TIMESTAMP(?!\s*(?:ON|,|\)))|UNIX_TIMESTAMP\s*\(\s*\)|CURDATE|CURTIME|SYSDATE|UUID\s*\()~i';

$run = static function (object $db, string $sql): array {
    $result = $db->query($sql);
    if ($result === false) {
        return ['error' => $db->errno, 'state' => $db->sqlstate, 'message' => $db->error];
    }
    if ($result === true) {
        return ['affected' => $db->affected_rows, 'id' => $db->insert_id];
    }
    if ($result instanceof mysqli_result) {
        $columns = array_map(static fn (object $field): string => $field->name, $result->fetch_fields());
    } else {
        $columns = (fn (): array => $this->columns)->call($result);
    }

    return ['columns' => $columns, 'rows' => $result->fetch_all(MYSQLI_NUM)];
};
$sorted = static function (array $rows): array {
    usort($rows, static fn (array $a, array $b): int => strcmp(json_encode($a, JSON_INVALID_UTF8_SUBSTITUTE), json_encode($b, JSON_INVALID_UTF8_SUBSTITUTE)));

    return $rows;
};
$number = static fn (mixed $v): mixed => is_string($v) && is_numeric($v) ? (string) round((float) $v, 9) : $v;
$compare = static function (array $a, array $b, string $sql) use ($sorted, $number): ?string {
    if (isset($a['error']) || isset($b['error'])) {
        return match (true) {
            !isset($b['error']) => 'only the server fails',
            !isset($a['error']) => 'only the library fails',
            $a['error'] !== $b['error'] => 'error number',
            $a['state'] !== $b['state'] => 'error state',
            default => null,
        };
    }
    if (isset($a['columns']) !== isset($b['columns'])) {
        return 'kind of answer';
    }
    if (isset($a['affected'])) {
        return $a['id'] !== $b['id'] ? 'insert id' : ($a['affected'] !== $b['affected'] ? 'affected rows' : null);
    }
    if (preg_match('~\bORDER\s+BY\b~i', $sql) !== 1) {
        [$a['rows'], $b['rows']] = [$sorted($a['rows']), $sorted($b['rows'])];
    }
    if ($a['rows'] !== $b['rows']) {
        [$x, $y] = array_map(static fn (array $rows): array => array_map(static fn (array $row): array => array_map($number, $row), $rows), [$a['rows'], $b['rows']]);
        if ($sorted($x) !== $sorted($y)) {
            return count($x) !== count($y) ? 'number of rows' : 'values';
        }

        return $x !== $y ? 'order of the rows' : 'how a number is written';
    }

    return $a['columns'] === $b['columns'] ? null : (array_map('strtolower', $a['columns']) === array_map('strtolower', $b['columns']) ? 'case of a column name' : 'column names');
};

$found = $count = [];
$n = $ignored = 0;
foreach (read_trace($trace) as $entry) {
    $sql = $entry['sql'];
    if (isset($options['ignore']) && preg_match('~' . $options['ignore'] . '~i', $sql) === 1) {
        ++$ignored;
        continue;
    }
    ++$n;
    [$a, $b] = [$run($server, $sql), $run($library, $sql)];
    if (preg_match($own, $sql) === 1 && !isset($a['error']) && !isset($b['error'])) {
        continue;
    }
    $kind = $compare($a, $b, $sql);
    if ($kind !== null) {
        $count[$kind] = ($count[$kind] ?? 0) + 1;
        $key = $kind . '|' . shape($sql);
        $found[$key] ??= ['kind' => $kind, 'n' => 0, 'line' => $n, 'step' => $entry['step'] ?? '', 'sql' => $sql, 'server' => $a, 'library' => $b];
        ++$found[$key]['n'];
    }
}

// What is stored in the end, whatever each statement answered.
$tables = array_column($run($server, 'SHOW TABLES')['rows'], 0);
$mine = array_column($run($library, 'SHOW TABLES')['rows'], 0);
foreach (array_diff($tables, $mine) as $table) {
    echo "Only the server has the table $table\n";
}
foreach (array_diff($mine, $tables) as $table) {
    echo "Only the library has the table $table\n";
}
$differ = 0;
foreach (array_intersect($tables, $mine) as $table) {
    $sql = "SELECT * FROM `$table`";
    $kind = $compare($a = $run($server, $sql), $b = $run($library, $sql), $sql);
    if ($kind !== null && $kind !== 'how a number is written') {
        ++$differ;
        [$x, $y] = [array_map('json_encode', $a['rows'] ?? []), array_map('json_encode', $b['rows'] ?? [])];
        echo "Table $table: $kind\n   only on the server:  ", mb_substr(implode("\n                        ", array_slice(array_diff($x, $y), 0, 3)), 0, 700), "\n   only in the library: ", mb_substr(implode("\n                        ", array_slice(array_diff($y, $x), 0, 3)), 0, 700), "\n";
    }
}
printf("%d statements, %d left out, %d tables, %d of them differ. Server %s. %s\n", $n, $ignored, count($tables), $differ, $server->server_info, json_encode($engine->stats()));
arsort($count);
print_r($count);
usort($found, static fn (array $a, array $b): int => [$a['kind'], -$a['n']] <=> [$b['kind'], -$b['n']]);
$short = static fn (array $answer): string => mb_substr((string) json_encode($answer, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), 0, 400);
foreach ($found as $f) {
    printf("\n[%s] %d×, first at %d (%s)\n  %s\n  server:  %s\n  library: %s\n", $f['kind'], $f['n'], $f['line'], $f['step'], mb_substr($f['sql'], 0, 600), $short($f['server']), $short($f['library']));
}
if (isset($options['json'])) {
    file_put_contents($options['json'], json_encode($found, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
}
