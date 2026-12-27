<?php

declare(strict_types=1);

// This file is copied into a clean, disposable Moodle checkout by the native test.
unset($CFG);
global $CFG;
$CFG = new stdClass();
$CFG->dbtype = 'mysqli';
$CFG->dblibrary = getenv('LAB_BACKEND') === 'portable' ? 'sqlite' : 'native';
$CFG->dbhost = getenv('LAB_BACKEND') === 'mysqlnd' ? 'bridge.invalid' : 'localhost';
$CFG->dbname = 'mdl_site';
$CFG->dbuser = '';
$CFG->dbpass = '';
$CFG->prefix = 'mdl_';
$CFG->wwwroot = 'http://127.0.0.1:8080';
$CFG->dataroot = dirname(__DIR__) . '/data';
$CFG->admin = 'admin';
$CFG->directorypermissions = 0700;
$CFG->lang = 'en';
$CFG->debug = E_ALL;
$CFG->debugdisplay = 1;
$CFG->noemailever = true;
$CFG->dboptions = [
    'dbcollation' => 'utf8mb4_unicode_ci', 'dbengine' => 'InnoDB', 'dbtransactions' => true,
];
$pragmas = ['journal_mode=WAL', 'synchronous=NORMAL'];
$database = $CFG->dataroot . '/test.sqlite';
if ($CFG->dblibrary === 'sqlite') {
    if (extension_loaded('mysqli')) {
        throw new RuntimeException('Use the isolated portable build');
    }
    $CFG->dboptions += ['file' => $database, 'pragmas' => $pragmas];
} else {
    $mysqlnd = extension_loaded('mysqlnd_bridge');
    if ($mysqlnd !== (getenv('LAB_BACKEND') === 'mysqlnd') || (!$mysqlnd && phpversion('mysqli') !== '0.1.0-sqlite-dev')) {
        throw new RuntimeException('Use the isolated native build');
    }
    putenv('MYSQL_SQLITE_BRIDGE_DBNAME=mdl_site');
    putenv("MYSQL_SQLITE_BRIDGE_PATH=$database");
    define('MYSQL_SQLITE_BRIDGE_OPTIONS', [
        'pragmas' => $pragmas,
        'sql_mode' => 'STRICT_ALL_TABLES',
        'variables' => [
            'version' => '8.4.0', 'default_storage_engine' => 'InnoDB', 'collation_database' => 'utf8mb4_unicode_ci',
            'character_set_database' => 'utf8mb4', 'innodb_file_per_table' => 'ON', 'innodb_large_prefix' => 'ON',
            'max_allowed_packet' => 67108864,
        ],
    ]);
    require getenv('LAB_DIST') . '/autoload.php';
    require getenv('LAB_SESSION');
}
require_once __DIR__ . '/lib/setup.php';
