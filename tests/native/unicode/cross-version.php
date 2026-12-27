<?php

declare(strict_types=1);

use MysqlShim\Engine;

require __DIR__ . '/corpus.php';
require $argv[1] . '/autoload.php';

// Run from PHP 8.4. The PHP 8.3 child only writes the fresh, private fixture.
$native = isset($argv[3]);
verify(extension_loaded('mysql_sqlite_bridge') === $native, 'Supply both modules or neither');
$command = [$argv[2], '-d', 'opcache.enable_cli=0'];
if ($native) {
    $command[] = '-d';
    $command[] = 'extension=' . $argv[3];
}
$prepare = <<<'PHP'
    require $argv[1] . '/autoload.php';
    $db = MysqlShim\Engine::open($argv[2])->pdo();
    $db->exec("CREATE TABLE words(id INTEGER PRIMARY KEY, label TEXT COLLATE mysql_fold);
        CREATE UNIQUE INDEX ix ON words(label);
        INSERT INTO words VALUES(1, '\u{1C89}'), (2, '\u{1C8A}')");
    echo json_encode(['php' => PHP_VERSION, 'sqlite' => $db->getAttribute(PDO::ATTR_SERVER_VERSION),
        'native' => function_exists('mysql_sqlite_bridge_stats') && mysql_sqlite_bridge_stats()['native_unicode'] > 0,
        'integrity' => $db->query('PRAGMA integrity_check')->fetchColumn()], JSON_THROW_ON_ERROR);
    PHP;
$file = tempnam(sys_get_temp_dir(), 'fold') ?: throw new RuntimeException('Cannot create database');
try {
    $process = proc_open([...$command, '-r', $prepare, $argv[1], $file], [1 => ['pipe', 'w']], $pipes);
    verify(is_resource($process), 'Cannot start writer');
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    verify(proc_close($process) === 0, 'Writer needs a PHP case map that distinguishes U+1C89 and U+1C8A');
    $writer = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
    verify($writer['integrity'] === 'ok' && $writer['native'] === $native, 'Invalid writer');

    $db = Engine::open($file)->pdo();
    $reader = ['php' => PHP_VERSION, 'sqlite' => $db->getAttribute(PDO::ATTR_SERVER_VERSION),
        'integrity' => $db->query('PRAGMA integrity_check')->fetchColumn()];
    foreach (['indexed' => 'INDEXED BY ix', 'scan' => 'NOT INDEXED'] as $name => $plan) {
        $reader[$name] = $db->query("SELECT id FROM words $plan WHERE label = '\u{1C89}' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
    }
    verify(!$native || mysql_sqlite_bridge_stats()['native_unicode'] > 0, 'Missing native comparisons');
    verify($reader['integrity'] !== 'ok' && $reader['scan'] === [1, 2] && $reader['indexed'] !== $reader['scan'], 'Expected changed weights');
    try {
        $db->exec('REINDEX ix');
        throw new RuntimeException('Unexpectedly accepted a duplicate key');
    } catch (PDOException $error) {
        $reader['reindex'] = $error->getCode();
        verify($reader['reindex'] === '23000', 'Unexpected REINDEX error');
    }
    verify($db->query('SELECT label FROM words NOT INDEXED ORDER BY id')->fetchAll(PDO::FETCH_COLUMN) === ["\u{1C89}", "\u{1C8A}"], 'Lost data');
    echo json_encode(compact('writer', 'reader'), JSON_THROW_ON_ERROR), "\n";
} finally {
    unset($db);
    unlink($file);
}
