<?php

declare(strict_types=1);

use MysqlShim\Accents;
use MysqlShim\Collations;
use MysqlShim\Engine;
use MysqlShim\Functions;

require __DIR__ . '/corpus.php';
require $argv[1] . '/autoload.php';

function portable(string $path): PDO
{
    $pdo = method_exists(PDO::class, 'connect') ? PDO::connect("sqlite:$path") : new PDO("sqlite:$path");
    Functions::register($pdo);
    Collations::register($pdo);
    $known = [];
    foreach (NAMES as $name) {
        Collations::learn($pdo, "no such collation sequence: $name", $known);
    }

    return $pdo;
}

function installed(string $path): PDO
{
    $engine = Engine::open($path);
    foreach (NAMES as $name) {
        $engine->query("SELECT 'A' = 'a' COLLATE $name");
    }

    return $engine->pdo();
}

function reopen(bool $nativeFirst): void
{
    $file = tempnam(sys_get_temp_dir(), 'fold') ?: throw new RuntimeException('Cannot create database');
    $open = $nativeFirst ? 'installed' : 'portable';
    try {
        $db = $open($file);
        $db->exec('CREATE TABLE saved (label TEXT)');
        $names = [...NAMES, 'mysql_fold'];
        foreach ($names as $name) {
            $db->exec("CREATE INDEX ix_$name ON saved(label COLLATE $name)");
        }
        foreach (['mysql_fold', 'lower', 'upper', 'mysql_soundex'] as $name) {
            $db->exec("CREATE INDEX fx_$name ON saved($name(label))");
        }
        $insert = $db->prepare('INSERT INTO saved VALUES (?)');
        foreach (LABELS as $text) {
            $insert->execute([$text]);
        }
        unset($insert, $db);
        foreach ([$nativeFirst ? 'portable' : 'installed', $open] as $factory) {
            $db = $factory($file);
            verify($db->query('PRAGMA integrity_check')->fetchColumn() === 'ok', 'Integrity after reopen');
            $db->exec("INSERT INTO saved VALUES ('Ñandú'), ('Llano'), ('cHico')");
            foreach ($names as $name) {
                $order = "ORDER BY label COLLATE $name, rowid";
                verify($db->query("SELECT rowid FROM saved INDEXED BY ix_$name $order")->fetchAll(PDO::FETCH_COLUMN)
                    === $db->query("SELECT rowid FROM saved NOT INDEXED $order")->fetchAll(PDO::FETCH_COLUMN), "Reopen $name");
            }
            verify($db->query('PRAGMA integrity_check')->fetchColumn() === 'ok', 'Integrity after a new write');
            unset($db);
        }
    } finally {
        unset($insert, $db);
        unlink($file);
    }
}

function changeWeights(): void
{
    $db = portable(':memory:');
    $db->exec("CREATE TABLE t(v TEXT COLLATE mysql_fold); INSERT INTO t VALUES ('A'), ('Z'), ('Á'); CREATE INDEX ix ON t(v)");
    if ($db instanceof Pdo\Sqlite) {
        $db->createCollation('mysql_fold', strcmp(...));
    } else {
        $db->sqliteCreateCollation('mysql_fold', strcmp(...));
    }
    verify($db->query('PRAGMA integrity_check')->fetchColumn() !== 'ok', 'Old index still appears usable');
    $db->exec('REINDEX mysql_fold');
    verify($db->query('PRAGMA integrity_check')->fetchColumn() === 'ok', 'REINDEX did not restore order');
    $db->exec('CREATE UNIQUE INDEX ux ON t(v)');
    Collations::register($db);
    try {
        $db->exec('REINDEX mysql_fold');
        throw new RuntimeException('Changed equality should reject duplicates');
    } catch (PDOException $error) {
        verify($error->getCode() === '23000', 'Unexpected REINDEX error');
    }
    verify($db->query('SELECT v FROM t NOT INDEXED ORDER BY rowid')->fetchAll(PDO::FETCH_COLUMN) === ['A', 'Z', 'Á'], 'Lost data');
}

function learnAfterReopen(): void
{
    $file = tempnam(sys_get_temp_dir(), 'fold') ?: throw new RuntimeException('Cannot create database');
    try {
        $engine = Engine::open($file);
        $engine->query('CREATE TABLE t(v VARCHAR(32))');
        $engine->query("SELECT 'A' = 'B' COLLATE utf8mb4_danish_ci");
        $engine->pdo()->exec('CREATE TABLE raw(v TEXT COLLATE utf8mb4_danish_ci, w TEXT COLLATE utf8mb4_spanish_ci); CREATE INDEX ix ON raw(v)');
        unset($engine);
        gc_collect_cycles();

        $engine = Engine::open($file);
        $engine->query('CHECK TABLE t');
        $before = mysql_sqlite_bridge_stats()['native_unicode'];
        verify($engine->pdo()->query("SELECT 'ñ' = 'n' COLLATE utf8mb4_spanish_ci")->fetchColumn() === 0, 'Lost Spanish rules');
        verify(mysql_sqlite_bridge_stats()['native_unicode'] > $before, 'Replaced native comparator');
        verify($engine->pdo()->query("SELECT 'å' > 'z' COLLATE utf8mb4_danish_ci")->fetchColumn() === 1, 'Missing PHP comparator');
    } finally {
        unset($engine);
        gc_collect_cycles();
        unlink($file);
    }
}

function checkFold(PDO $db): int
{
    $fold = $db->prepare('SELECT mysql_fold(?1), ?1 = ?2 COLLATE mysql_fold');
    $check = static function (string $text) use ($fold): void {
        $expected = Accents::fold($text);
        $fold->execute([$text, $expected]);
        // Folding twice can remove a dot newly exposed by the first pass.
        $equal = (int) ($expected === Accents::fold($expected));
        verify($fold->fetch(PDO::FETCH_NUM) === [$expected, $equal], 'Fold mismatch ' . bin2hex(substr($text, 0, 12)));
    };
    foreach ([...LABELS, "\xff\xfe", "\xc0\x80", "\xe0\x80\x80", "\xed\xa0\x80", "\xf4\x90\x80\x80",
        "\xe1\x80", "\xf1\x80\x80Z", "C\x80I\u{307}", "A\0Ñ", str_repeat('ȺÉ', 65536)] as $text) {
        $check($text);
    }
    // Include all two-byte prefixes, with a delimiter to stop a malformed sequence at its boundary.
    $bytes = '';
    for ($i = 0; $i <= 65535; ++$i) {
        $bytes .= pack('n', $i) . '|';
    }
    $check($bytes);
    $chunk = '';
    $count = 0;
    for ($cp = 0; $cp <= 0x10ffff; ++$cp) {
        if ($cp >= 0xd800 && $cp <= 0xdfff) {
            continue;
        }
        ++$count;
        $chunk .= mb_chr($cp, 'UTF-8');
        if (($cp & 4095) === 4095) {
            $check($chunk);
            $chunk = '';
        }
    }

    return $count;
}

$mode = $argv[2] ?? '';
verify(in_array($mode, ['php', 'hybrid', 'native', 'native-functions'], true), 'Supply an installed copy and mode');
verify(extension_loaded('mysql_sqlite_bridge') === ($mode !== 'php'), 'Wrong extension configuration');
$native = str_starts_with($mode, 'native');
$php = portable(':memory:');
$db = installed(':memory:');
$results = [];
$stats = static fn (): array => function_exists('mysql_sqlite_bridge_stats') ? mysql_sqlite_bridge_stats() : [];
foreach ([...NAMES, 'mysql_fold'] as $name) {
    $expected = exercise($php, $name);
    $before = $stats();
    $actual = exercise($db, $name);
    verify($expected === $actual, "Different SQL answers for $name");
    if ($native) {
        $metric = $name === 'utf8mb4_bin' ? 'comparisons' : 'native_unicode';
        verify($stats()[$metric] > $before[$metric] && $stats()['unicode'] === $before['unicode'], "Wrong backend for $name");
    }
    $results[$name] = hash('sha256', serialize($actual));
}
$scalars = 0;
$extra = [];
foreach (NAMES as $name) {
    $expected = $name === 'utf8mb4_bin' ? [8, 10] : [6, 7, 8, 9, 10];
    $like = rewrittenLike($name);
    verify($like['%cion'] === $expected && $like['ss'] === [26], "Different LIKE answers for $name");
    $results[$name . '/like'] = hash('sha256', serialize($like));
    if (str_contains($name, '0900')) {
        $extra[$name] = signs($db, $name);
        verify($extra[$name] === signs($php, $name), "Changed supplementary weights in $name");
    }
}
if ($native) {
    foreach (['utf8mb3_unicode_ci', 'utf8mb3_general_ci', 'utf8_general_ci', 'ascii_general_ci'] as $name) {
        $before = $stats()['native_unicode'];
        verify($db->query("SELECT 'A' = 'a' COLLATE $name")->fetchColumn() === 1 && $stats()['native_unicode'] > $before, "Inactive $name");
    }
}
if ($mode === 'native-functions') {
    $scalars = checkFold($db);
    verify($stats()['native_folds'] > 0 && $stats()['unicode'] === 0, 'Unexpected PHP fold callback');
    try {
        $db->exec('CREATE TABLE t(v TEXT); CREATE INDEX fx ON t(mysql_fold(v))');
        throw new RuntimeException('Unexpected deterministic flag');
    } catch (PDOException $error) {
        verify(str_contains($error->getMessage(), 'non-deterministic'), 'Unexpected expression index error');
    }
}
if ($mode === 'native') {
    reopen(false);
    reopen(true);
    learnAfterReopen();
    changeWeights();
    verify($stats()['functions'] === 0 && $stats()['unicode'] === 0, 'Scalar callbacks should remain in PHP');
    mb_substitute_character('none');
    try {
        Engine::open(':memory:');
        throw new RuntimeException('Unsupported settings accepted');
    } catch (RuntimeException $error) {
        verify(str_contains($error->getMessage(), 'Native weights require'), 'Incorrect mbstring guard');
    } finally {
        mb_substitute_character(63);
    }
}
if ($mode === 'hybrid') {
    verify($stats()['unicode'] > 0 && ($stats()['native_unicode'] ?? 0) === 0, 'Missing hybrid callbacks');
}
echo json_encode(['mode' => $mode, 'php' => PHP_VERSION, 'sqlite' => $db->getAttribute(PDO::ATTR_SERVER_VERSION),
    'labels' => count(LABELS), 'scalars' => $scalars, 'stats' => $stats(), 'extra' => $extra, 'digests' => $results], JSON_THROW_ON_ERROR), "\n";
