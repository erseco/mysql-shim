<?php

declare(strict_types=1);
// Every statement of a file (one in each line, "--" lines are comments), in one session.
//
//   php lines.php mysql <host> <port> <user> <password> < minimized.sql   in b8_omeka_lines, created and dropped here
//   php lines.php bridge <directory of the library> [collations] < minimized.sql
//
// Prints JSON: the statement and its rows, affected rows or error. Values are
// text, and a value that is not UTF-8 is its bytes in hexadecimal.
[$kind, $a, $b, $c, $d] = array_slice($argv, 1) + array_fill(0, 5, '');
$lines = array_values(array_filter(array_map('trim', file('php://stdin')), static fn ($line) => $line !== '' && !str_starts_with($line, '--')));
$text = static fn ($value) => $value === null ? null : (mb_check_encoding((string) $value, 'UTF-8') && !preg_match('/[\x00-\x08]/', (string) $value) ? (string) $value : '0x' . bin2hex($value));
if ($kind === 'mysql') {
    $server = new PDO("mysql:host=$a;port=" . (int) $b . ';charset=utf8mb4', $c, $d, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_STRINGIFY_FETCHES => true]);
    $server->exec('CREATE DATABASE b8_omeka_lines CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $server->exec('USE b8_omeka_lines');
    $run = static function (string $sql) use ($server): array {
        $statement = $server->query($sql);
        return $statement->columnCount() ? ['rows' => $statement->fetchAll(PDO::FETCH_NUM)] : ['affected' => $statement->rowCount()];
    };
} else {
    require "$a/autoload.php";
    $engine = MysqlSqliteBridge\Engine::open(':memory:', ['database' => 'b8_omeka_lines'] + ($b === 'collations' ? ['mysql_collations' => true] : []));
    $run = static function (string $sql) use ($engine): array {
        $result = $engine->query($sql);
        return $result->hasRows ? ['rows' => array_map('array_values', $result->rows)] : ['affected' => $result->affectedRows];
    };
}
$answers = [];
try {
    foreach ($lines as $sql) {
        try {
            $answer = $run($sql);
            if (isset($answer['rows'])) {
                $answer['rows'] = array_map(static fn ($row) => array_map($text, $row), $answer['rows']);
            }
        } catch (Throwable $e) {
            $info = $e instanceof PDOException ? $e->errorInfo : null;
            $answer = ['error' => ['code' => $info[1] ?? $e->errno ?? $e->getCode(), 'message' => $info[2] ?? $e->getMessage()]];
        }
        $answers[] = ['sql' => $sql] + $answer;
    }
} finally {
    if ($kind === 'mysql') {
        $server->exec('DROP DATABASE b8_omeka_lines');
    }
}
echo json_encode(['engine' => $kind === 'mysql' ? $server->getAttribute(PDO::ATTR_SERVER_VERSION) : 'bridge', 'answers' => $answers], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
