<?php

declare(strict_types=1);

use MysqlSqliteBridge\Collations;

require __DIR__ . '/../autoload.php';

// Run with php8.4 tests/collation-index.php php8.3. The only database is a disposable fixture.
$binary = $argv[1] ?? throw new InvalidArgumentException('Supply the PHP 8.3 executable');
$prepare = <<<'PHP'
    require $argv[1];
    $db = new PDO('sqlite:' . $argv[2]);
    MysqlSqliteBridge\Collations::register($db);
    // Reverse the IDs so that the reader must break a tie in the opposite order.
    $db->exec("CREATE TABLE words(id INTEGER PRIMARY KEY, label TEXT COLLATE mysql_fold);
        CREATE UNIQUE INDEX ix ON words(label);
        INSERT INTO words VALUES(2, '\u{1C89}'), (1, '\u{1C8A}')");
    if ($db->query('PRAGMA integrity_check')->fetchColumn() !== 'ok') {
        throw new RuntimeException('Invalid writer index');
    }
    echo json_encode(['php' => PHP_VERSION, 'sqlite' => $db->getAttribute(PDO::ATTR_SERVER_VERSION)], JSON_THROW_ON_ERROR);
    PHP;

$file = tempnam(sys_get_temp_dir(), 'fold') ?: throw new RuntimeException('Cannot create a test database');
try {
    $process = proc_open([$binary, '-r', $prepare, __DIR__ . '/../autoload.php', $file], [1 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Cannot start the writer');
    }
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    if (proc_close($process) !== 0) {
        throw new RuntimeException('The writer must distinguish U+1C89 and U+1C8A');
    }
    $writer = json_decode($output, true, flags: JSON_THROW_ON_ERROR);

    $db = method_exists(PDO::class, 'connect') ? PDO::connect('sqlite:' . $file) : new PDO('sqlite:' . $file);
    $db->exec('PRAGMA query_only = ON');
    Collations::register($db);
    $reader = ['php' => PHP_VERSION, 'sqlite' => $db->getAttribute(PDO::ATTR_SERVER_VERSION)];
    $reader['integrity'] = $db->query('PRAGMA integrity_check')->fetchAll(PDO::FETCH_COLUMN);
    foreach (['indexed' => 'INDEXED BY ix', 'scan' => 'NOT INDEXED'] as $name => $plan) {
        $reader[$name]['lookup'] = $db->query("SELECT id FROM words $plan WHERE label = '\u{1C89}' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
        $reader[$name]['order'] = $db->query("SELECT id FROM words $plan ORDER BY label, id")->fetchAll(PDO::FETCH_COLUMN);
    }
    $reader['collisions'] = $db->query('SELECT min(id), max(id) FROM words NOT INDEXED GROUP BY label HAVING count(*) > 1')->fetchAll(PDO::FETCH_NUM);
    echo json_encode(compact('writer', 'reader'), JSON_THROW_ON_ERROR), "\n";

    if (PHP_VERSION_ID < 80400) {
        if ($reader['integrity'] !== ['ok'] || $reader['collisions'] !== [] || $reader['indexed'] !== $reader['scan']
            || $reader['scan'] !== ['lookup' => [2], 'order' => [2, 1]]) {
            throw new RuntimeException('Unexpected change with the original case map');
        }
    } elseif ($reader['integrity'] === ['ok'] || $reader['collisions'] !== [[1, 2]]
        || $reader['scan'] !== ['lookup' => [1, 2], 'order' => [1, 2]]
        || count($reader['indexed']['lookup']) !== 1 || $reader['indexed']['order'] !== [2, 1]) {
        throw new RuntimeException('Expected an incompatible case map and stale index');
    }
} finally {
    unset($db);
    unlink($file);
}
