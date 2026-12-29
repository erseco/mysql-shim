<?php

declare(strict_types=1);

/**
 * Records in answers/ what a real server answers to the scenarios of cases/. Each server has its own file,
 * so that the ones where MySQL and MariaDB do not agree stay in sight.
 *
 *     php tests/differential/record.php mysql-8.4 'mysql:host=127.0.0.1;port=33984' root x
 *     php tests/differential/record.php mariadb-11.8 'mysql:host=127.0.0.1;port=33118' root x
 *
 * README.md has the images to start them from. It creates and drops the database of DATABASE.
 */

namespace MysqlSqliteBridge\Tests\Differential;

require __DIR__ . '/harness.php';

[, $server, $dsn, $user, $password] = $argv + [1 => '', '', 'root', ''];
if (!isset(SERVERS[$server])) {
    fwrite(STDERR, 'The first argument is one of: ' . implode(', ', array_keys(SERVERS)) . "\n");
    exit(2);
}

$options = [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_STRINGIFY_FETCHES => true, \PDO::ATTR_EMULATE_PREPARES => true];
$admin = new \PDO($dsn . ';charset=utf8mb4', $user, $password, $options);
// One recorder at a time on a server: two would drop the database of each other.
if ((int) $admin->query("SELECT GET_LOCK('" . DATABASE . "', 600)")->fetchColumn() !== 1) {
    fwrite(STDERR, "Another recorder holds the server.\n");
    exit(1);
}
// 1005 is PDO::MYSQL_ATTR_FOUND_ROWS, which PHP 8.5 calls Pdo\Mysql::ATTR_FOUND_ROWS.
$connect = static fn (bool $foundRows): \PDO => new \PDO($dsn . ';dbname=' . DATABASE . ';charset=utf8mb4', $user, $password, $options + [1005 => $foundRows]);

$answers = [];
foreach (scenarios() as $name => $scenario) {
    $admin->exec('DROP DATABASE IF EXISTS ' . DATABASE);
    $admin->exec('CREATE DATABASE ' . DATABASE . ' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $answers[$name] = fromServer($scenario, $connect);
}
$admin->exec('DROP DATABASE IF EXISTS ' . DATABASE);

file_put_contents(__DIR__ . '/answers/' . $server . '.json', json(['server' => $admin->query('SELECT VERSION()')->fetchColumn(), 'scenarios' => $answers], 3) . "\n");
echo count($answers), ' scenarios and ', array_sum(array_map('count', $answers)), ' statements recorded from ', SERVERS[$server], ".\n";
