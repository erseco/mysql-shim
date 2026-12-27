<?php

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

if (getenv('BRIDGE_TEST_MYSQLND', true)) {
    if (!extension_loaded('mysqlnd_bridge')) {
        throw new RuntimeException('mysqlnd_bridge is required for this backend.');
    }
    require getenv('MYSQLND_SESSION', true);
}

define('MYSQL_SQLITE_BRIDGE_OPTIONS', [
    'mysql_version' => 80400,
    'pragmas' => ['journal_mode = WAL', 'synchronous = NORMAL'],
]);
