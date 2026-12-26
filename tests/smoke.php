<?php

declare(strict_types=1);

/**
 * Checks an installed copy, without Composer: php tests/smoke.php <directory made by bin/build-dist.sh>
 */

require $argv[1] . '/autoload.php';

$connection = new MysqlShim\Mysqli\Connection(MysqlShim\Engine::open(':memory:'), '8.4.0');
foreach ([
    'CREATE TABLE t (id INT AUTO_INCREMENT PRIMARY KEY, d DATE)',
    "INSERT INTO t (d) VALUES ('2024-01-31')",
    'UPDATE t SET d = DATE_ADD(d, INTERVAL 1 DAY)',
] as $sql) {
    if ($connection->query($sql) === false) {
        fwrite(STDERR, "$sql: {$connection->error}\n");
        exit(1);
    }
}
$row = $connection->query('SELECT id, d FROM t')->fetch_assoc();
if ($row === null || (string) $row['id'] !== '1' || $row['d'] !== '2024-02-01') {
    fwrite(STDERR, 'Unexpected row: ' . json_encode($row) . "\n");
    exit(1);
}
echo "OK\n";
