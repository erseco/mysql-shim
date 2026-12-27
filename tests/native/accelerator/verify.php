<?php

declare(strict_types=1);

use MysqlShim\Collations;
use MysqlShim\Engine;
use MysqlShim\Functions;
use MysqlShim\QueryException;

require $argv[1] . '/autoload.php';

function check(bool $ok, string $what): void
{
    if (!$ok) {
        throw new RuntimeException($what);
    }
}

function portable(string $path): PDO
{
    $pdo = method_exists(PDO::class, 'connect') ? PDO::connect("sqlite:$path") : new PDO("sqlite:$path");
    Functions::register($pdo);
    Collations::register($pdo);

    return $pdo;
}

// An application with expression indexes must leave the scalar registrations to PHP.
function indexed(string $path): PDO
{
    $pdo = mysql_sqlite_bridge_open("sqlite:$path", 2);
    Functions::register($pdo);

    return $pdo;
}

function untouched(): void
{
    $other = new PDO('sqlite::memory:');
    check($other->query("SELECT lower('É')")->fetchColumn() === 'É', 'Unrelated PDO changed');
    try {
        $other->query("SELECT mysql_fold('A')");
        throw new RuntimeException('Unexpected callback on an ordinary PDO');
    } catch (PDOException $error) {
        check(str_contains($error->getMessage(), 'no such function'), 'Unexpected SQLite failure');
    }
}

check(extension_loaded('mysql_sqlite_bridge'), 'Native module missing');
check(mysql_sqlite_bridge_stats()['connections'] === 0, 'Request inherited a connection');
untouched();
foreach (['mysql:host=localhost', "sqlite::memory:\0", 'sqlite:' . __FILE__ . '/db.sqlite'] as $dsn) {
    try {
        mysql_sqlite_bridge_open($dsn, 3);
        throw new RuntimeException('Invalid DSN accepted');
    } catch (ValueError|PDOException) {
        untouched();
    }
}

$engine = Engine::open(':memory:');
$pdo = $engine->pdo();
$reference = portable(':memory:');
$labels = ['', 'A', 'a', 'A ', 'A  ', 'ámbar', 'AÑO', 'N', 'ñ', 'NZ', 'ç', 'Ç', 'ò', 'ø', 'Straße', 'STRASSE',
    'Ελλάδα', 'ΟΣ', 'σ', 'ς', 'العَرَبِيَّة', 'العربية', 'á', 'a', 'i̇', 'İ', 'ñu', 'Ω', 'Æ', '🚀', "A\0B", "a\0b"];
foreach (['mysql_fold', 'lower', 'upper', 'mysql_soundex'] as $name) {
    foreach (['NULL', '0', '-1', '1.0', '1.125', '1.25e-8', '2147483648', '9223372036854775807', "X'41420043'"] as $value) {
        $sql = "SELECT typeof($name($value)), $name($value)";
        check($pdo->query($sql)->fetch(PDO::FETCH_NUM) === $reference->query($sql)->fetch(PDO::FETCH_NUM), "Type mismatch for $sql");
    }
    $a = $pdo->prepare("SELECT $name(?)");
    $b = $reference->prepare("SELECT $name(?)");
    foreach (array_merge($labels, [str_repeat('Abc', 8192)], $name === 'mysql_soundex' ? [] : ["\xff\xfe"]) as $i => $label) {
        $a->execute([$label]);
        $b->execute([$label]);
        check($a->fetchColumn() === $b->fetchColumn(), "Different $name result at label $i");
    }
}

foreach (['mysql_fold', 'utf8mb4_bin', 'utf8mb3_bin', 'utf8_bin', 'ascii_bin', 'latin1_bin', 'utf8mb4_unicode_ci'] as $name) {
    $sql = "SELECT ?1 = ?2 COLLATE $name, ?1 < ?2 COLLATE $name";
    $a = $pdo->prepare($sql);
    $b = $reference->prepare($sql);
    foreach ($labels as $i => $label) {
        foreach ($labels as $j => $other) {
            $a->execute([$label, $other]);
            $b->execute([$label, $other]);
            check($a->fetch(PDO::FETCH_NUM) === $b->fetch(PDO::FETCH_NUM), "Different $name comparison at $i / $j");
        }
    }
}

$engine->query('CREATE TABLE t(id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, label VARCHAR(100) UNIQUE)');
$insert = $engine->query("INSERT INTO t(label) VALUES ('Ámbar')");
check($insert->insertId === 1 && $insert->affectedRows === 1, 'Insert ID or count changed');
$engine->query('START TRANSACTION');
$engine->query("UPDATE t SET label = 'rollback' WHERE id = 1");
check($pdo->query('SELECT label FROM t')->fetchColumn() === 'rollback', 'The transaction is on another connection');
$engine->query('ROLLBACK');
$pdo->exec('CREATE TEMPORARY TABLE local_copy AS SELECT * FROM t');
check($engine->query('SELECT LOWER(label) FROM local_copy')->rows === [['ámbar']], 'Lost connection-local state');
try {
    $engine->query("INSERT INTO t(label) VALUES ('Ámbar')");
    throw new RuntimeException('Duplicate accepted');
} catch (QueryException $error) {
    check($error->errno === 1062, 'Wrong duplicate key error');
}
check($pdo->query('SELECT COUNT(*) FROM t')->fetchColumn() === 1, 'A failed write changed the table');
check($engine->stats()['direct'] > 0 && $engine->stats()['translated'] > 0, 'Both SQL paths must run');
untouched();

// The same arguments can return different bytes even within a single connection.
$precision = ini_get('precision');
try {
    ini_set('precision', '5');
    check($pdo->query('SELECT lower(1.234567890123)')->fetchColumn() === '1.2346', 'Numeric conversion');
    ini_set('precision', '12');
    check($pdo->query('SELECT lower(1.234567890123)')->fetchColumn() === '1.23456789012', 'Precision changed');
} finally {
    ini_set('precision', $precision);
}
// The extension cannot promise deterministic results across changes in PHP configuration.
try {
    $pdo->exec('CREATE INDEX expression_index ON t(lower(label))');
    throw new RuntimeException('Unexpected deterministic flag on a PHP-dependent function');
} catch (PDOException $error) {
    check(str_contains($error->getMessage(), 'non-deterministic'), 'Unexpected expression index error');
}

foreach (['connections', 'functions', 'comparisons', 'unicode', 'scans', 'classifications', 'plain'] as $counter) {
    check(mysql_sqlite_bridge_stats()[$counter] > 0, "Missing native executions: $counter");
}

// Open the same on-disk indexes in each direction and compare a table scan to the index.
foreach ([true, false] as $nativeFirst) {
    $file = tempnam(sys_get_temp_dir(), 'bridge') ?: throw new RuntimeException('No temp file');
    try {
        $db = $nativeFirst ? mysql_sqlite_bridge_open("sqlite:$file", 3) : portable($file);
        $db->exec('CREATE TABLE words(label TEXT)');
        $insert = $db->prepare('INSERT INTO words VALUES (?)');
        foreach ($labels as $text) {
            $insert->execute([$text]);
        }
        foreach (['mysql_fold', 'utf8mb4_bin'] as $name) {
            $db->exec("CREATE INDEX ix_$name ON words(label COLLATE $name)");
        }
        unset($insert, $db);
        $db = $nativeFirst ? portable($file) : mysql_sqlite_bridge_open("sqlite:$file", 3);
        check($db->query('PRAGMA integrity_check')->fetchColumn() === 'ok', 'Index integrity after reopening');
        foreach (['mysql_fold', 'utf8mb4_bin'] as $name) {
            $order = "ORDER BY label COLLATE $name, rowid";
            check($db->query("SELECT rowid FROM words INDEXED BY ix_$name $order")->fetchAll(PDO::FETCH_COLUMN)
                === $db->query("SELECT rowid FROM words NOT INDEXED $order")->fetchAll(PDO::FETCH_COLUMN), 'Index order changed');
        }
    } finally {
        unset($insert, $db);
        unlink($file);
    }
}

foreach ([true, false] as $nativeFirst) {
    $file = tempnam(sys_get_temp_dir(), 'fx') ?: throw new RuntimeException('No temp file');
    try {
        $db = $nativeFirst ? indexed($file) : portable($file);
        $db->exec("CREATE TABLE words(label TEXT); INSERT INTO words VALUES ('Été'), ('Alpha'), ('ñ'), ('Ω')");
        $functions = ['lower', 'upper', 'mysql_fold', 'mysql_soundex'];
        foreach ($functions as $function) {
            $db->exec("CREATE INDEX fx_$function ON words($function(label))");
        }
        unset($db);
        $db = $nativeFirst ? portable($file) : indexed($file);
        check($db->query('PRAGMA integrity_check')->fetchColumn() === 'ok', 'Expression index integrity');
        foreach ($functions as $function) {
            $order = "ORDER BY $function(label), rowid";
            check($db->query("SELECT rowid FROM words INDEXED BY fx_$function $order")->fetchAll(PDO::FETCH_COLUMN)
                === $db->query("SELECT rowid FROM words NOT INDEXED $order")->fetchAll(PDO::FETCH_COLUMN), 'Expression index order changed');
        }
    } finally {
        unset($db);
        unlink($file);
    }
}

for ($i = 0; $i < 100; ++$i) {
    $db = mysql_sqlite_bridge_open('sqlite::memory:', 1 + $i % 3);
    if ($i % 3 !== 1) {
        check($db->query("SELECT mysql_fold('Ñ')")->fetchColumn() === 'n', 'Repeated connection');
    }
    unset($db);
}
untouched();
$stats = mysql_sqlite_bridge_stats();
check($stats['connections'] === 105, 'Unexpected number of bridge connections');
echo json_encode(['php' => PHP_VERSION, 'integer_bytes' => PHP_INT_SIZE, 'sqlite' => $pdo->getAttribute(PDO::ATTR_SERVER_VERSION),
    'stats' => $stats, 'engine' => $engine->stats()], JSON_THROW_ON_ERROR), "\n";

// Release the translator's object graph before PHP's shutdown sweep for leak checkers.
unset($engine, $pdo, $reference, $a, $b, $error);
gc_collect_cycles();
