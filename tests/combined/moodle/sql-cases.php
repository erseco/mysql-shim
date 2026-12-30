<?php

declare(strict_types=1);
// The cases of sql-cases.md, natively, as JSON:
//
//   php sql-cases.php mysql                       on B8_MYSQL_HOST, _PORT, _USER, _PASS, in a database of its own, dropped after
//   php sql-cases.php lib <bridge-dir> [collations]   on the bridge, with "mysql_collations" when asked for
error_reporting(E_ALL & ~E_DEPRECATED);
$cases = fn ($connection) => eval(file_get_contents(__DIR__ . '/sql-cases.inc'));
if (($argv[1] ?? '') === 'mysql') {
    mysqli_report(MYSQLI_REPORT_OFF);
    $connection = new mysqli(getenv('B8_MYSQL_HOST'), getenv('B8_MYSQL_USER'), getenv('B8_MYSQL_PASS'), '', (int) getenv('B8_MYSQL_PORT'));
    $name = 'b8_moodle_cases_' . getmypid();
    $connection->query("CREATE DATABASE $name CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    try {
        $connection->select_db($name);
        // As Moodle's driver opens it.
        $connection->set_charset('utf8mb4');
        $connection->query("SET SESSION sql_mode = 'STRICT_ALL_TABLES'");
        $answers = $cases($connection);
    } finally {
        $connection->query("DROP DATABASE $name");
    }
} else {
    require $argv[2] . '/autoload.php';
    $engine = MysqlSqliteBridge\Engine::open(':memory:', ['translator' => $argv[2] . '/translator/load.php', 'database' => 'moodle', 'mysql_version' => 80400, 'sql_mode' => 'STRICT_ALL_TABLES', 'mysql_collations' => ($argv[3] ?? '') === 'collations',
        'variables' => ['collation_database' => 'utf8mb4_unicode_ci', 'character_set_database' => 'utf8mb4', 'default_storage_engine' => 'InnoDB']]);
    $answers = $cases(new MysqlSqliteBridge\Mysqli\Connection($engine, '8.4.0-sqlite'));
}
echo json_encode($answers, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), "\n";
