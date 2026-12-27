<?php

declare(strict_types=1);

use MysqlShim\Engine;
use MysqlShim\QueryException;
use MysqlShim\SqlScanner;

require '/copy/autoload.php';

function check(bool $ok, string $test): void
{
    if (!$ok) {
        throw new RuntimeException($test);
    }
}

check(extension_loaded('mysql_sqlite_bridge') === $native, 'Unexpected backend');
if ($native) {
    $initial = mysql_sqlite_bridge_stats();
    foreach (['scans', 'classifications', 'plain', 'connections', 'functions', 'comparisons', 'unicode'] as $name) {
        check($initial[$name] === 0, 'Request leaked ' . $name);
    }
}
check(PHP_INT_SIZE === 8 && is_float(PHP_INT_MAX + 1) && is_float(PHP_INT_MIN - 1), 'Unexpected PHP integer ABI');
check(SqlScanner::scan('SELECT 1--1')->sqlite === 'SELECT 1- -1', 'Double minus arithmetic');
check(SqlScanner::scan("SELECT 2--\x7fcomment\n")->sqlite === "SELECT 2 \n", 'Control-byte comment');
$file = '/tmp/visits.db';
check(is_file($file) === ($visit > 1), 'Missing or shared database');
$opening = hrtime(true);
$engine = Engine::open($file);
$opened = hrtime(true);
$pdo = $engine->pdo();
if ($visit === 1) {
    $engine->query('CREATE TABLE visits (id BIGINT PRIMARY KEY, label VARCHAR(100) NOT NULL)');
    $engine->query("INSERT INTO visits VALUES (1,'Peña?'),(2,'Alpha'),(3,'beta'),(4,'Δέλτα'),(5,'عربي')");
    check($engine->stats()['translated'] > 0, 'Translator was never reached');
}
$ready = hrtime(true);

$engine->query('START TRANSACTION');
$engine->query("INSERT INTO visits VALUES (7, 'rolled back')");
check($pdo->query('SELECT label FROM visits WHERE id = 7')->fetchColumn() === 'rolled back', 'Different connections');
$engine->query('ROLLBACK');
check($pdo->query('SELECT COUNT(*) FROM visits WHERE id = 7')->fetchColumn() === 0, 'Rollback');
try {
    $engine->query("INSERT INTO visits VALUES (1, 'duplicate')");
    throw new RuntimeException('Duplicate key accepted');
} catch (QueryException $error) {
    check($error->errno === 1062 && $error->sqlState === '23000', 'Duplicate key mapping');
}
$engine->query('INSERT INTO visits VALUES (' . (10 + $visit) . ", 'saved')");
check($pdo->query('SELECT COUNT(*) FROM visits')->fetchColumn() === 5 + $visit, 'Stale or repeated write');
check($pdo->query('SELECT 9223372036854775807')->fetchColumn() === PHP_INT_MAX, 'SQLite integer truncation');
check($pdo->query('SELECT -9223372036854775808')->fetchColumn() === PHP_INT_MIN, 'SQLite negative integer truncation');
check($engine->query("SELECT label FROM visits WHERE id = 1 /* '?' */")->rows === [['Peña?']], 'Read after exception');
check($engine->query('SELECT LOWER(label) FROM visits WHERE id = 2')->rows === [['alpha']], 'Function');
check($engine->query('SELECT LOWER(label) FROM visits WHERE id = 4')->rows === [['δέλτα']], 'Unicode function');
check($pdo->query('SELECT id FROM visits ORDER BY label COLLATE mysql_fold, id LIMIT 2')->fetchAll(PDO::FETCH_NUM) === [[2], [3]], 'Collation');
check($engine->stats()['direct'] > 0, 'No direct SQL');

$samples = [];
if ($rounds > 0) {
    // All candidates sort the same deterministic multilingual data and consume the same rows.
    $pdo->exec('CREATE TEMP TABLE words AS WITH RECURSIVE n(i) AS (VALUES(1) UNION ALL SELECT i+1 FROM n WHERE i<1000)
        SELECT i, v.label || (i*37 % 1000) AS label FROM n JOIN visits v ON v.id = i%5+1');
    $sql = "SELECT label FROM visits WHERE id = 1 AND label = 'Peña?' /* ? */";
    $sort = 'SELECT i FROM words ORDER BY label COLLATE mysql_fold, i LIMIT 10';
    $lower = 'SELECT SUM(LENGTH(LOWER(label))) FROM words';
    for ($i = -3; $i < $rounds; ++$i) {
        $start = hrtime(true);
        for ($j = 0; $j < 5000; ++$j) {
            $scan = SqlScanner::scan($sql);
        }
        $scanned = hrtime(true);
        for ($j = 0; $j < 100; ++$j) {
            $row = $engine->query($sql);
        }
        $read = hrtime(true);
        for ($j = 0; $j < 5; ++$j) {
            $ordered = $pdo->query($sort)->fetchAll(PDO::FETCH_COLUMN);
        }
        $sorted = hrtime(true);
        for ($j = 0; $j < 5; ++$j) {
            $length = $pdo->query($lower)->fetchColumn();
        }
        $lowered = hrtime(true);
        check($scan->literals === ['Peña?'] && $row->rows === [['Peña?']], 'Scan or read');
        check($ordered === [246, 111, 976, 841, 676, 706, 571, 436, 301, 166], 'Multilingual sort');
        check($length === 7490, 'Multilingual LOWER');
        if ($i >= 0) {
            $samples[] = [($scanned - $start) / 1e6, ($read - $scanned) / 1e6, ($sorted - $read) / 1e6, ($lowered - $sorted) / 1e6];
        }
    }
}

$stats = $native ? mysql_sqlite_bridge_stats() : null;
if ($native) {
    check($stats['extension'] === 'mysql_sqlite_bridge' && $stats['version'] === phpversion('mysql_sqlite_bridge')
        && $stats['php_version'] === PHP_VERSION && $stats['sqlite_callbacks'] === ($backend !== 'scanner'), 'Wrong extension build');
    $counters = match ($backend) {
        'loaded' => [],
        'scan' => ['scans'],
        'classify', 'expressions' => ['classifications'],
        'scanner' => ['scans', 'classifications'],
        'functions' => ['connections', 'functions'],
        'collations' => ['connections', 'comparisons'],
        default => ['scans', 'classifications', 'connections', 'functions', 'comparisons'],
    };
    foreach (['scans', 'classifications', 'connections', 'functions', 'comparisons'] as $counter) {
        check(($stats[$counter] > 0) === in_array($counter, $counters, true), 'Unexpected activity for ' . $counter);
    }
    if (in_array('functions', $counters, true)) {
        check($stats['unicode'] > 0, 'No Unicode callback');
    }
}
echo json_encode([
    'visit' => $visit,
    'php' => PHP_VERSION,
    'integer_bytes' => PHP_INT_SIZE,
    'sqlite' => $pdo->query('SELECT sqlite_version()')->fetchColumn(),
    'sqlite_options' => $pdo->query('PRAGMA compile_options')->fetchAll(PDO::FETCH_COLUMN),
    'journal_mode' => $pdo->query('PRAGMA journal_mode')->fetchColumn(),
    'synchronous' => $pdo->query('PRAGMA synchronous')->fetchColumn(),
    'mysql_extensions' => array_values(array_intersect(['mysqlnd', 'mysqli', 'pdo_mysql'], get_loaded_extensions())),
    'peak_php_bytes' => memory_get_peak_usage(),
    'statements' => $engine->stats() + ['open_ms' => ($opened - $opening) / 1e6, 'setup_ms' => ($ready - $opened) / 1e6],
    'accelerator' => $stats,
    'samples_ms' => $samples,
], JSON_THROW_ON_ERROR);
