<?php

declare(strict_types=1);

/**
 * What each strategy has to do with a database that release 0.3.0 wrote, and what it costs:
 *
 *     php tests/unicode/existing.php [rows]
 *
 * It makes a database with the engine of this branch: a table with a UNIQUE key on a utf8mb4_unicode_ci column
 * and 100,000 rows, where three pairs are one text for MySQL and two for the release. Then, for S1 to S4, each
 * on a copy: what the strategy sees before anything is rebuilt, the query that finds the pairs, the rebuild with
 * the pairs in place, and the rebuild after one row of each pair is gone. One line of JSON for each.
 */

namespace MysqlSqliteBridge\Tests\Unicode;

use MysqlSqliteBridge\Engine;

require_once __DIR__ . '/../../autoload.php';
require_once __DIR__ . '/lib.php';

const PAIRS = [['jose', 'José'], ['a', 'a '], ['strasse', 'Straße']];
const INDEX = 'products__reference_uix';
const OPTIONS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

$rows = (int) ($argv[1] ?? 100000);
$file = (string) tempnam(sys_get_temp_dir(), 'unicode');
unlink($file);

$engine = Engine::open($file);
$engine->query('CREATE TABLE products (id INT AUTO_INCREMENT PRIMARY KEY, reference VARCHAR(60) NOT NULL, price DECIMAL(10,2) NOT NULL DEFAULT 0, UNIQUE KEY reference_uix (reference)) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
$references = array_merge(array_map(static fn (int $i): string => text('code', $i, 'mixed'), range(1, $rows - 6)), ...PAIRS);
$engine->query('START TRANSACTION');
foreach (array_chunk($references, 500) as $some) {
    $engine->query('INSERT INTO products (reference) VALUES ' . implode(', ', array_map(static fn (string $reference): string => "('$reference')", $some)));
}
$engine->query('COMMIT');
$engine = null;
gc_collect_cycles();
$db = open($file);
echo json_encode([
    'rows' => (int) $db->query('SELECT COUNT(*) FROM products')->fetchColumn(),
    'bytes' => filesize($file),
    'php' => PHP_VERSION,
    'sqlite' => $db->query('SELECT sqlite_version()')->fetchColumn(),
    'schema' => preg_replace('~\s+~', ' ', implode('; ', $db->query("SELECT sql FROM sqlite_master WHERE tbl_name = 'products' AND sql IS NOT NULL")->fetchAll(\PDO::FETCH_COLUMN))),
], OPTIONS), "\n";
$db = null;

// What a lookup is asked for: the texts of the pairs, and some of the other rows.
$sample = array_merge(array_map(static fn (int $i): string => text('code', $i, 'mixed'), range(1, $rows - 6, intdiv($rows, 40))), ...PAIRS);

foreach (['S1', 'S2', 'S3', 'S4'] as $id) {
    $strategy = new Strategy($id);
    $copy = $file . '.' . $id;
    copy($file, $copy);
    $db = open($copy);
    $strategy->prepare($db);
    if (!$strategy->keyed()) {
        deterministic($db, 'mysql_key_unicode_ci', static function (?string $text): ?string {
            ++Calls::$count;

            return $text === null ? null : key_of('unicode_ci')($text);
        });
    }
    $reference = $strategy->operand('reference', 'unicode_ci');
    $report = ['strategy' => $id];

    $report['how the file is known to be old'] = match ($id) {
        'S1' => 'nothing in the file tells: it needs a mark of its own',
        'S2' => $db->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'products' AND sql LIKE '%COLLATE NOCASE%'")->fetchColumn() . ' table with COLLATE NOCASE in its definition',
        default => $db->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'index' AND tbl_name = 'products' AND sql NOT LIKE '%mysql_key_%'")->fetchColumn() . ' index on the text column without the key in its definition',
    };
    $report['before any rebuild'] = state($db, $strategy, $reference, $sample);

    $pairs = static function (string $by) use ($db): array {
        $calls = Calls::$count;
        $start = hrtime(true);
        // The bytes of the two texts: under S1 the smallest and the greatest of a pair are the same text.
        $found = $db->query("SELECT MAX(reference COLLATE BINARY), MIN(reference COLLATE BINARY), MAX(id) FROM products NOT INDEXED GROUP BY $by HAVING COUNT(*) > 1 ORDER BY MIN(id)")->fetchAll(\PDO::FETCH_NUM);

        return ['ms' => round((hrtime(true) - $start) / 1e6, 1), 'calls' => Calls::$count - $calls, 'pairs' => count($found), 'the three' => array_map(static fn (array $pair): array => [min($pair[0], $pair[1]), max($pair[0], $pair[1])], $found) === array_map(static fn (array $pair): array => [min($pair), max($pair)], PAIRS), 'ids' => array_column($found, 2)];
    };
    $found = $pairs('mysql_key_unicode_ci(reference)');
    $report['the pairs, with the key in a function'] = array_diff_key($found, ['ids' => 1]);
    if ($id === 'S1' || $id === 'S2') {
        $report['the pairs, with the collation'] = array_diff_key($pairs($id === 'S1' ? 'reference' : 'reference COLLATE mysql_unicode_ci'), ['ids' => 1]);
    } elseif ($id === 'S4') {
        $report['the pairs, with the expression of the index'] = array_diff_key($pairs($reference), ['ids' => 1]);
    }

    $rebuild = static function () use ($db, $strategy, $reference, $sample): array {
        $calls = Calls::$count;
        $before = $db->query('SELECT COUNT(*) FROM products')->fetchColumn() . ' rows, ' . md5(implode('', $db->query('SELECT sql FROM sqlite_master ORDER BY name')->fetchAll(\PDO::FETCH_COLUMN)));
        $start = hrtime(true);
        try {
            $strategy->migrate($db, 'products', 'reference', 'unicode_ci', INDEX);
            $error = null;
        } catch (\PDOException $e) {
            $error = $e->getMessage();
        }
        $after = $db->query('SELECT COUNT(*) FROM products')->fetchColumn() . ' rows, ' . md5(implode('', $db->query('SELECT sql FROM sqlite_master ORDER BY name')->fetchAll(\PDO::FETCH_COLUMN)));

        return ['ms' => round((hrtime(true) - $start) / 1e6, 1), 'calls' => Calls::$count - $calls, 'error' => $error, 'rows and schema as before' => $before === $after] + state($db, $strategy, $reference, $sample);
    };
    $report['rebuild with the pairs'] = $rebuild();
    $db->exec('DELETE FROM products WHERE id IN (' . implode(', ', $found['ids']) . ')');
    $report['rebuild without them'] = $rebuild();
    $report['bytes'] = (int) $db->query('PRAGMA page_count')->fetchColumn() * (int) $db->query('PRAGMA page_size')->fetchColumn();

    $db = null;
    unlink($copy);
    echo json_encode($report, OPTIONS), "\n";
}
unlink($file);

/**
 * What the connection of a strategy sees in the table: whether the index and the table agree, and whether a
 * lookup finds the same rows with the plan that SQLite chooses and without any index.
 *
 * @param list<string> $sample
 *
 * @return array<string, mixed>
 */
function state(\PDO $db, Strategy $strategy, string $reference, array $sample): array
{
    $integrity = $db->query('PRAGMA integrity_check')->fetchAll(\PDO::FETCH_COLUMN);
    $unlike = 0;
    foreach ($sample as $text) {
        $where = "WHERE $reference = " . $strategy->literal($text, 'unicode_ci') . ' ORDER BY id';
        $unlike += (int) ($db->query("SELECT id FROM products $where")->fetchAll() !== $db->query("SELECT id FROM products NOT INDEXED $where")->fetchAll());
    }

    return [
        'rows' => (int) $db->query('SELECT COUNT(*) FROM products')->fetchColumn(),
        'integrity' => $integrity === ['ok'] ? 'ok' : count($integrity) . ' problems, the first: ' . $integrity[0],
        'plan of a lookup' => implode(' / ', array_column($db->query("EXPLAIN QUERY PLAN SELECT id FROM products WHERE $reference = " . $strategy->literal('jose', 'unicode_ci'))->fetchAll(\PDO::FETCH_ASSOC), 'detail')),
        'lookups that the plan answers in another way than a scan' => $unlike . ' of ' . count($sample),
    ];
}
