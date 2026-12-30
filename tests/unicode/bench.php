<?php

declare(strict_types=1);

/**
 * What one strategy costs on one table, in this PHP:
 *
 *     php tests/unicode/bench.php S2 100000 mixed
 *     node tests/unicode/wasm.mjs 8.3 bench.php S2 100000 mixed
 *
 * It prints one line of JSON: for each shape the median time of one execution in milliseconds, how many times
 * SQLite called PHP in one execution, what it answered and its plan; and the size of the database.
 * rounds.php runs it for every strategy. See docs/experiments/unicode-comparison.md.
 */

namespace MysqlSqliteBridge\Tests\Unicode;

use MysqlSqliteBridge\Accents;

require_once __DIR__ . '/../../autoload.php';
require_once __DIR__ . '/lib.php';

[, $id, $rows, $data] = $argv + [1 => '', 2 => '1000', 3 => 'ascii'];
$rows = (int) $rows;
if (!in_array($id, STRATEGIES, true) || $rows < 100 || !in_array($data, ['ascii', 'mixed'], true)) {
    fwrite(STDERR, 'bench.php ' . implode('|', STRATEGIES) . " <rows> ascii|mixed\n");
    exit(2);
}
const FAMILY = 'unicode_ci';
$strategy = new Strategy($id);
$names = intdiv($rows, 4);

$file = sys_get_temp_dir() . '/unicode-bench-' . getmypid() . '.sqlite';
@unlink($file);
$db = open($file);
$db->exec('PRAGMA journal_mode = MEMORY');
$db->exec('PRAGMA synchronous = NORMAL');
$strategy->prepare($db);
// What the release sorts a text with.
deterministic($db, 'mysql_fold', static function (?string $text): ?string {
    ++Calls::$count;

    return Accents::fold($text);
});

$db->exec('CREATE TABLE items (id INTEGER PRIMARY KEY, ' . $strategy->column('name', FAMILY, ' NOT NULL') . ', ' . $strategy->column('code', FAMILY, ' NOT NULL')
    . ', ' . $strategy->column('tag', FAMILY, ' NOT NULL') . ', n INTEGER NOT NULL)');
$db->exec('CREATE TABLE refs (id INTEGER PRIMARY KEY, ' . $strategy->column('name', FAMILY, ' NOT NULL') . ')');
$indexes = ['items_name' => $strategy->index('items_name', 'items', 'name', FAMILY), 'items_code' => $strategy->index('items_code', 'items', 'code', FAMILY, true)];
array_map($db->exec(...), $indexes);

$report = ['strategy' => $id, 'rows' => $rows, 'data' => $data, 'php' => PHP_VERSION, 'bits' => PHP_INT_SIZE * 8, 'sqlite' => $db->query('SELECT sqlite_version()')->fetchColumn(), 'shapes' => []];

/** The four rows of a name are not written in the same case. */
$row = static function (int $i) use ($names, $data): array {
    $name = text('name', $i % $names, $data);

    return [$i, intdiv($i, $names) === 2 ? strtr($name, 'abcdefghijklmnopqrstuvwxyz', 'ABCDEFGHIJKLMNOPQRSTUVWXYZ') : $name, text('code', $i, $data), text('tag', ($i * 7) % 100, $data), $i];
};
$time = static function (string $shape, int $times, \Closure $run, string $plan = '') use (&$report): void {
    $calls = Calls::$count;
    $spent = [];
    $answer = null;
    for ($i = 0; $i < $times; ++$i) {
        $start = hrtime(true);
        $answer = $run($i);
        $spent[] = (hrtime(true) - $start) / 1e6;
    }
    sort($spent);
    $report['shapes'][$shape] = ['ms' => round($spent[intdiv($times, 2)], 6), 'calls' => round((Calls::$count - $calls) / $times, 2), 'answer' => $answer, 'plan' => $plan];
};

$time('bulk load', 1, static function () use ($db, $row, $rows, $names, $data): int {
    $db->beginTransaction();
    $insert = $db->prepare('INSERT INTO items (id, name, code, tag, n) VALUES (?, ?, ?, ?, ?)');
    for ($i = 1; $i <= $rows; ++$i) {
        $insert->execute($row($i));
    }
    $insert = $db->prepare('INSERT INTO refs (id, name) VALUES (?, ?)');
    for ($i = 1; $i <= intdiv($rows, 10); ++$i) {
        $insert->execute([$i, text('name', ($i * 3) % $names, $data)]);
    }
    $db->commit();

    return $rows;
});
foreach (['build of the index on name' => 'items_name', 'build of the unique index on code' => 'items_code'] as $shape => $index) {
    $db->exec("DROP INDEX $index");
    $time($shape, 1, static fn (): int => (int) $db->exec($indexes[$index]));
}
$report['bytes'] = (int) $db->query('PRAGMA page_count')->fetchColumn() * (int) $db->query('PRAGMA page_size')->fetchColumn();

// A comparison of keys needs the key of what the statement brings, which the engine would make in PHP.
$key = $strategy->keyed() ? key_of(FAMILY) : static fn (string $text): string => $text;
$query = static function (string $shape, int $times, string $sql, \Closure $values) use ($db, $key, $time): void {
    $bind = static fn (int $i): array => array_map(static fn (int|string $value): int|string => is_string($value) ? $key($value) : $value, $values($i));
    $plan = $db->prepare('EXPLAIN QUERY PLAN ' . $sql);
    $plan->execute($bind(0));
    $statement = $db->prepare($sql);
    $time($shape, $times, static function (int $i) use ($statement, $bind): int|string {
        $statement->execute($bind($i));
        $found = $statement->fetchAll(\PDO::FETCH_COLUMN);

        return count($found) === 1 ? $found[0] : count($found);
    }, implode(' / ', array_column($plan->fetchAll(\PDO::FETCH_ASSOC), 'detail')));
};
$o = static fn (string $column): string => $strategy->operand($column, FAMILY);
$none = static fn (): array => [];
$one = static fn (int $i): array => [text('name', ($i * 7919) % $names, $data)];
$few = $rows >= 100000 ? 20 : 200;
$half = static fn (): array => [intdiv($rows, 2), intdiv($rows, 2)];
// Without DISTINCT and UNION, which compare what they give and not its key.
$tags = $id === 'S3g' ? 'tag, tag__k' : 'tag';

$query('point lookup by code', 1000, "SELECT id FROM items WHERE {$o('code')} = ?", static fn (int $i): array => [text('code', 1 + ($i * 7919) % $rows, $data)]);
$query('point lookup by name', 1000, "SELECT id FROM items WHERE {$o('name')} = ?", $one);
$query('IN of ten names', 1000, "SELECT id FROM items WHERE {$o('name')} IN (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)", static fn (int $i): array => array_map(static fn (int $n): string => text('name', ($i * 7919 + $n * 131) % $names, $data), range(0, 9)));
$query('name <> ?', $few, "SELECT COUNT(*) FROM items WHERE {$o('name')} <> ?", $one);
$query('tag = ?', $few, "SELECT COUNT(*) FROM items WHERE {$o('tag')} = ?", static fn (int $i): array => [text('tag', $i % 100, $data)]);
$query('range of name', $few, "SELECT COUNT(*) FROM items WHERE {$o('name')} >= ? AND {$o('name')} < ?", static fn (int $i): array => [sprintf('%06d', $i), sprintf('%06d', $i + max(1, intdiv($names, 100)))]);
$query('join on name', $few, "SELECT COUNT(*) FROM refs r JOIN items i ON {$o('i.name')} = {$o('r.name')}", $none);
$query('GROUP BY name', $few, "SELECT COUNT(*) FROM (SELECT COUNT(*) FROM items GROUP BY {$o('name')})", $none);
$query('GROUP BY tag', $few, "SELECT COUNT(*) FROM (SELECT COUNT(*) FROM items GROUP BY {$o('tag')})", $none);
$query('COUNT(DISTINCT name)', $few, "SELECT COUNT(DISTINCT {$o('name')}) FROM items", $none);
$query('DISTINCT tag', $few, $strategy->keyed() ? "SELECT COUNT(*) FROM (SELECT tag FROM items GROUP BY {$o('tag')})" : 'SELECT COUNT(*) FROM (SELECT DISTINCT tag FROM items)', $none);
$query('UNION of tag', $few, $strategy->keyed()
    ? "SELECT COUNT(*) FROM (SELECT tag FROM (SELECT $tags FROM items WHERE n <= ? UNION ALL SELECT $tags FROM items WHERE n > ?) GROUP BY {$o('tag')})"
    : 'SELECT COUNT(*) FROM (SELECT tag FROM items WHERE n <= ? UNION SELECT tag FROM items WHERE n > ?)', $half);
$query('ORDER BY name LIMIT 50', $few, 'SELECT id FROM items ORDER BY ' . ($id === 'S0' ? 'mysql_fold(name)' : $o('name')) . ' LIMIT 50', $none);

$db->beginTransaction();
$insert = $db->prepare('INSERT INTO items (id, name, code, tag, n) VALUES (?, ?, ?, ?, ?)');
$time('INSERT of one row', 1000, static fn (int $i): bool => $insert->execute($row($rows + 1 + $i)));
$db->commit();

$report['integrity'] = $db->query('PRAGMA integrity_check')->fetchColumn();
$insert = $db = null;
unlink($file);
echo json_encode($report, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";
