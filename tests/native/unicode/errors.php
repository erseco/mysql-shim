<?php

declare(strict_types=1);

// The hybrid control installs PHP callbacks that always throw.
require __DIR__ . '/../accelerator/errors.php';

foreach ([-1, 0, 4, 5, 8, PHP_INT_MAX] as $flags) {
    try {
        mysql_sqlite_bridge_open('sqlite::memory:', $flags);
        throw new RuntimeException('Invalid flag combination accepted');
    } catch (ValueError) {
    }
}

$native = mysql_sqlite_bridge_open('sqlite::memory:', 6);
$native->exec("CREATE TABLE t(v TEXT COLLATE mysql_fold UNIQUE); INSERT INTO t VALUES ('e')");
$before = mysql_sqlite_bridge_stats();
$native->exec("INSERT OR REPLACE INTO t VALUES ('É')");
$after = mysql_sqlite_bridge_stats();
if ($after['native_unicode'] <= $before['native_unicode'] || $after['unicode'] !== $before['unicode']
    || $native->query('SELECT v, total_changes() FROM t')->fetchAll(PDO::FETCH_NUM) !== [['É', 2]]) {
    throw new RuntimeException('Replacement must compare in C and run exactly once');
}
