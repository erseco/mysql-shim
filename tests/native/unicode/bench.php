<?php

declare(strict_types=1);

use MysqlShim\Accents;
use MysqlShim\Collations;
use MysqlShim\Engine;

require __DIR__ . '/corpus.php';

function installComparator(PDO $db, callable $compare): void
{
    if ($db instanceof Pdo\Sqlite) {
        $db->createCollation('mysql_fold', $compare);
    } else {
        $db->sqliteCreateCollation('mysql_fold', $compare);
    }
}

[, $copy, $mode, $rows, $rounds] = $argv;
$rows = (int) $rows;
$rounds = (int) $rounds;
$ascii = ($argv[5] ?? '') === 'ascii';
$labels = $ascii ? array_values(array_filter(LABELS, static fn (string $x): bool => preg_match('~^[\x20-\x7e]*$~D', $x) === 1)) : LABELS;
$collation = match ($mode) {
    'php', 'hybrid', 'native', 'cached' => 'mysql_fold',
    'icu' => 'lab_icu',
    'utf8proc' => 'lab_utf8proc',
    'stored' => 'BINARY',
};
$native = !in_array($mode, ['php', 'stored', 'cached'], true);
verify(extension_loaded('mysql_sqlite_bridge') === $native, 'Unexpected extension');
verify(!function_exists('opcache_get_status') || !opcache_get_status(false), 'Unexpected OPcache');
$stats = static fn (): array => $native ? mysql_sqlite_bridge_stats() : [];

$start = hrtime(true);
require $copy . '/autoload.php';
$engine = Engine::open(':memory:', ['pragmas' => ['temp_store=MEMORY']]);
$db = $engine->pdo();
if ($mode === 'cached') {
    // Reuse the portable named collations' bounded key cache for the uncached mysql_fold comparator.
    $bounded = (new ReflectionMethod(Collations::class, 'comparison'))->invoke(null, 'mysql_fold');
    installComparator($db, $bounded);
}
$opened = hrtime(true);
$generated = $mode === 'stored' ? ', folded TEXT GENERATED ALWAYS AS (mysql_fold(label)) STORED' : '';
$db->exec("CREATE TABLE words(id INTEGER PRIMARY KEY, label TEXT NOT NULL $generated)");
$insert = $db->prepare('INSERT INTO words(id, label) VALUES (?, ?)');
$db->beginTransaction();
for ($i = 1; $i <= $rows; ++$i) {
    $suffix = ($i * 7919) % $rows;
    $label = $suffix === 0 ? ($ascii ? 'cancion' : 'canción') : $labels[$suffix % count($labels)];
    $insert->execute([$i, "$label $suffix"]);
}
$db->commit();
$filled = hrtime(true);
$key = ($mode === 'stored' ? 'folded' : 'label') . " COLLATE $collation";
$db->exec("CREATE INDEX by_label ON words($key)");
$indexed = hrtime(true);
$queries = [
    'sort' => "SELECT id FROM words NOT INDEXED ORDER BY $key, id",
    'scan' => "SELECT id FROM words NOT INDEXED WHERE $key = 'cancion 0' ORDER BY id",
    'indexed' => "SELECT id FROM words INDEXED BY by_label WHERE $key = 'cancion 0' ORDER BY id",
];
if ($mode === 'stored') {
    $queries['fold_like'] = "SELECT id FROM words NOT INDEXED WHERE folded LIKE '%cion%' ORDER BY id";
} elseif ($collation === 'mysql_fold') {
    $queries['fold_like'] = "SELECT id FROM words NOT INDEXED WHERE mysql_fold(label) LIKE '%cion%' ORDER BY id";
}
verify(str_contains($db->query('EXPLAIN QUERY PLAN ' . $queries['indexed'])->fetchColumn(3), 'SEARCH'), 'Missing index');
$samples = ['open' => [($opened - $start) / 1e6], 'populate' => [($filled - $opened) / 1e6], 'index' => [($indexed - $filled) / 1e6]];
$digests = [];
foreach ($queries as $name => $sql) {
    $stmt = $db->prepare($sql);
    $loops = $name === 'indexed' ? 100 : 1;
    for ($i = -1; $i < $rounds; ++$i) {
        $started = hrtime(true);
        for ($j = 0; $j < $loops; ++$j) {
            $stmt->execute();
            $result = $stmt->fetchAll(PDO::FETCH_COLUMN);
        }
        $ms = (hrtime(true) - $started) / (1e6 * $loops);
        if ($i >= 0) {
            $samples[$name][] = $ms;
        }
        $hash = hash('sha256', serialize($result));
        $digests[$name] ??= $hash;
        verify($hash === $digests[$name], "Unstable $mode results for $name");
        if ($name === 'indexed' || $name === 'scan') {
            verify($result === [$rows], "Lookup failed in $mode");
        }
        unset($result);
    }
    unset($stmt);
}

$peak = memory_get_peak_usage();
$rss = PHP_SAPI === 'cli' && function_exists('getrusage') ? getrusage()['ru_maxrss'] : null;
$bytes = $db->query('PRAGMA page_size')->fetchColumn() * $db->query('PRAGMA page_count')->fetchColumn();
verify(!($stats()['library_errors'] ?? 0), 'Library error');

// Count callbacks separately. The portable and cached comparators produce the same order and call count.
$phpCalls = 0;
if ($mode === 'php' || $mode === 'cached') {
    $compare = $bounded ?? static fn (string $a, string $b): int => strcmp(Accents::fold($a), Accents::fold($b));
    installComparator($db, static function (string $a, string $b) use (&$phpCalls, $compare): int {
        ++$phpCalls;

        return $compare($a, $b);
    });
}
$profile = [];
foreach ($queries as $name => $sql) {
    $before = $stats();
    $phpCalls = 0;
    $result = $db->query($sql)->fetchAll(PDO::FETCH_COLUMN);
    $after = $stats();
    verify(hash('sha256', serialize($result)) === $digests[$name], "Profile changed $name");
    $profile[$name] = [
        'c_comparisons' => $native ? $after['comparisons'] - $before['comparisons'] : 0,
        'php_callbacks' => $native ? $after['unicode'] - $before['unicode'] : ($name === 'fold_like' && $mode !== 'stored' ? $rows : $phpCalls),
    ];
}
if ($native) {
    verify($stats()['connections'] === 1 && $profile['sort']['c_comparisons'] > 0 && !($stats()['library_errors'] ?? 0), 'Missing native comparisons');
    verify(($profile['sort']['php_callbacks'] > 0) === ($mode === 'hybrid' && !$ascii), 'Unexpected PHP comparisons');
    if ($mode === 'native') {
        verify($stats()['native_unicode'] > 0 && ($stats()['native_folds'] > 0) === !$ascii && $stats()['unicode'] === 0, 'Missing native weights');
    }
}
if ($mode === 'stored') {
    $db->exec("UPDATE words SET label = 'Árbol' WHERE id = $rows");
    verify($db->query("SELECT folded FROM words WHERE id = $rows")->fetchColumn() === 'arbol', 'Stale key');
}
echo json_encode(['php' => PHP_VERSION, 'sqlite' => $db->getAttribute(PDO::ATTR_SERVER_VERSION),
    'journal' => $db->query('PRAGMA journal_mode')->fetchColumn(), 'sync' => $db->query('PRAGMA synchronous')->fetchColumn(),
    'peak_php_bytes' => $peak, 'peak_rss_bytes' => $rss === null ? null : $rss * (PHP_OS === 'Darwin' ? 1 : 1024),
    'database_bytes' => $bytes, 'stored_folds' => $mode === 'stored' ? $rows : 0]
    + compact('mode', 'rows', 'ascii', 'samples', 'profile', 'digests'), JSON_THROW_ON_ERROR), "\n";
