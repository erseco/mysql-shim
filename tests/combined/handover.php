<?php

declare(strict_types=1);

/**
 * A site that the release made and used, and that the tree under test opens: the first requests of a session run on one copy
 * of the library and the others on another one, on the same file, and the end is compared with the one of a single copy.
 *
 *     php tests/combined/handover.php <trace of ../workload/instrument.php> <database> <release copy> <copy under test>
 *
 * Each half is a process of its own. It compares the answers of the second half and the rows of every table.
 */
require __DIR__ . '/../workload/lib.php';

if (($argv[1] ?? '') === '--part') {
    [, , $copy, $file, $list, $database, $output] = $argv;
    require $copy . '/autoload.php';
    $answers = [];
    foreach (json_decode((string) file_get_contents($list), true, 512, JSON_THROW_ON_ERROR) as $request) {
        $engine = MysqlSqliteBridge\Engine::open($file, ['database' => $database]);
        foreach (array_map(base64_decode(...), $request) as $sql) {
            try {
                $result = $engine->query($sql);
                $answers[] = md5(serialize([$result->columns, $result->rows, $result->affectedRows, $result->insertId]));
            } catch (Throwable $error) {
                $answers[] = $error::class . ' ' . $error->getCode() . ' ' . ($error->errno ?? '') . ' ' . $error->getMessage();
            }
        }
        unset($engine);
    }
    $pdo = MysqlSqliteBridge\Engine::open($file, ['database' => $database])->pdo();
    $tables = [];
    foreach ($pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE '\\_wp\\_%' ESCAPE '\\' AND name NOT LIKE 'sqlite%'")->fetchAll(PDO::FETCH_COLUMN) as $table) {
        $rows = array_map(serialize(...), $pdo->query('SELECT * FROM "' . $table . '"')->fetchAll(PDO::FETCH_NUM));
        sort($rows);
        $tables[$table] = md5(implode("\n", $rows));
    }
    file_put_contents($output, json_encode([$answers, $tables, $pdo->query('PRAGMA integrity_check')->fetchColumn(), count($pdo->query('PRAGMA foreign_key_check')->fetchAll())], JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
    exit;
}

[, $trace, $database, $release, $tree] = $argv;
$requests = $texts = [];
$last = null;
foreach (read_trace($trace) as $entry) {
    if ($entry['request'] !== $last) {
        $last = $entry['request'];
        $requests[] = [];
    }
    $requests[count($requests) - 1][] = base64_encode($entry['sql']);
}
$folder = sys_get_temp_dir() . '/handover' . getmypid();
mkdir($folder);
$half = intdiv(count($requests), 2);
foreach ([array_slice($requests, 0, $half), array_slice($requests, $half)] as $i => $part) {
    file_put_contents("$folder/$i.json", json_encode($part));
}
$run = static function (string $copy, string $file, int $part, string $name) use ($folder, $database): array {
    passthru(implode(' ', array_map(escapeshellarg(...), [PHP_BINARY, '-d', 'memory_limit=1G', __FILE__, '--part', $copy, "$folder/$file", "$folder/$part.json", $database, "$folder/$name"])), $failed);
    $failed === 0 || throw new RuntimeException("$name failed");

    return json_decode((string) file_get_contents("$folder/$name"), true, 512, JSON_THROW_ON_ERROR);
};
$run($release, 'both.sqlite', 0, 'both-0');
$both = $run($tree, 'both.sqlite', 1, 'both-1');
$run($tree, 'one.sqlite', 0, 'one-0');
$one = $run($tree, 'one.sqlite', 1, 'one-1');
foreach (array_slice($requests, $half) as $request) {
    array_push($texts, ...array_map(base64_decode(...), $request));
}
$answers = array_diff_assoc($both[0], $one[0]);
printf(
    "%d requests on the release, %d on this tree. Of the %d answers of the second part, %d are others than with this tree alone. %d tables, %d with other rows. Integrity: %s, %d broken references.\n",
    $half,
    count($requests) - $half,
    count($one[0]),
    count($answers),
    count($one[1]),
    count(array_diff_assoc($both[1], $one[1])) + count(array_diff_key($one[1], $both[1])),
    $both[2],
    $both[3],
);
$shapes = [];
foreach (array_keys($answers) as $i) {
    $shape = substr((string) preg_replace(["~'(?:[^'\\\\]|\\\\.|'')*'~s", '~\b\d+\b~', '~\s+~'], ['?', '?', ' '], $texts[$i]), 0, 110);
    $shapes[$shape] = ($shapes[$shape] ?? 0) + 1;
}
arsort($shapes);
foreach (array_slice($shapes, 0, 12) as $shape => $times) {
    echo "  $times x $shape\n";
}
echo implode("\n", array_map(static fn (string $table): string => "  other rows: $table", array_keys(array_diff_assoc($both[1], $one[1])))), "\n";
array_map(unlink(...), glob("$folder/*") ?: []);
rmdir($folder);
