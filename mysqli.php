<?php

declare(strict_types=1);

/**
 * The global mysqli class, for a PHP that does not have the mysqli extension.
 *
 * Load it before the application, for example with auto_prepend_file. Then
 * `new mysqli($file, $user, $password, $database)` opens a SQLite file: there is no
 * server, so the host is the path of the file, and the user and the password are ignored.
 */

if (extension_loaded('mysqli')) {
    throw new LogicException('Turn off the mysqli extension: its class is the one that the application would use.');
}

require_once __DIR__ . '/autoload.php';

define('MYSQLI_STORE_RESULT', 0);
define('MYSQLI_USE_RESULT', 1);
define('MYSQLI_ASSOC', 1);
define('MYSQLI_NUM', 2);
define('MYSQLI_BOTH', 3);

class_alias(MysqlSqliteBridge\Mysqli\Mysqli::class, 'mysqli');
