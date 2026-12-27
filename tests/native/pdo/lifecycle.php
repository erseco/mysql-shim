<?php

declare(strict_types=1);

use MysqlShim\Engine;

require __DIR__ . '/bootstrap.php';

putenv('MYSQL_SQLITE_BRIDGE_DBNAME=omeka');
putenv('MYSQL_SQLITE_BRIDGE_PATH=:memory:');
$backend = $argv[1];
if ($backend !== 'portable') {
    experimentalDriver($backend);
}
$db = $backend === 'portable'
    ? Engine::open(':memory:', ['database' => 'omeka', 'translator' => MYSQL_SHIM_TRANSLATOR])
    : new PDO("$backend:host=localhost;dbname=omeka");
foreach ([
    'CREATE TABLE t (i INT)', 'INSERT INTO t VALUES (1)', 'START TRANSACTION',
    'INSERT INTO t VALUES (2)', 'ROLLBACK', 'SELECT * FROM t',
] as $sql) {
    $db->query($sql);
}

// The second Valgrind control deliberately keeps the connection alive at shutdown.
if (($argv[2] ?? '') === 'release') {
    unset($db);
    gc_collect_cycles();
}
