<?php

declare(strict_types=1);

/**
 * Runs statements that are in no scenario yet on both servers and on the engine, and prints each one with its
 * answers when they are not the same. One statement in each line of the input, in one session:
 *
 *     php tests/differential/probe.php < statements.sql
 *     php tests/differential/probe.php 'NO_ENGINE_SUBSTITUTION' < statements.sql
 *     php tests/differential/probe.php 'STRICT_TRANS_TABLES' found_rows < statements.sql
 *
 * The servers are the ones of README.md, or DIFFERENTIAL_MYSQL and DIFFERENTIAL_MARIADB as "dsn user password".
 * It works in a database of its own, which it drops.
 */

namespace MysqlSqliteBridge\Tests\Differential;

if (!class_exists(\MysqlSqliteBridge\Engine::class)) {
    require __DIR__ . '/../../autoload.php';
}
require_once __DIR__ . '/harness.php';

$steps = array_values(array_filter(array_map('trim', file('php://stdin') ?: []), static fn (string $line): bool => $line !== '' && ($line === RECONNECT || !str_starts_with($line, '--'))));
$scenario = ['mode' => $argv[1] ?? SQL_MODE, 'found_rows' => ($argv[2] ?? '') === 'found_rows', 'steps' => $steps];
$database = 'bridge_probe_' . getmypid();

$answers = [];
foreach (['mysql-8.4' => ['DIFFERENTIAL_MYSQL', 'mysql:host=127.0.0.1;port=33984 root x'], 'mariadb-11.8' => ['DIFFERENTIAL_MARIADB', 'mysql:host=127.0.0.1;port=33118 root x']] as $server => [$variable, $default]) {
    [$dsn, $user, $password] = explode(' ', getenv($variable) ?: $default) + [1 => 'root', ''];
    $options = [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_STRINGIFY_FETCHES => true, \PDO::ATTR_EMULATE_PREPARES => true];
    $admin = new \PDO($dsn . ';charset=utf8mb4', $user, $password, $options);
    $admin->exec('CREATE DATABASE ' . $database . ' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    try {
        $answers[SERVERS[$server]] = fromServer($scenario, static fn (bool $foundRows): \PDO => new \PDO($dsn . ';dbname=' . $database . ';charset=utf8mb4', $user, $password, $options + [1005 => $foundRows]));
    } finally {
        $admin->exec('DROP DATABASE ' . $database);
    }
}
$answers += ['direct' => fromEngine($scenario, true), 'translated' => fromEngine($scenario, false)];

$different = 0;
foreach ($steps as $i => $sql) {
    $seen = array_map(static fn (array $all): string => json_encode($all[$i], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), $answers);
    $same = differences($answers['MySQL 8.4'][$i], $answers['direct'][$i]) === [] && differences($answers['MariaDB 11.8'][$i], $answers['direct'][$i]) === []
        && differences($answers['MySQL 8.4'][$i], $answers['translated'][$i]) === [] && differences($answers['MariaDB 11.8'][$i], $answers['translated'][$i]) === [];
    $different += (int) !$same;
    echo $same ? '= ' : '≠ ', $sql, "\n";
    foreach ($same ? ['' => $seen['direct']] : $seen as $where => $answer) {
        echo '      ', str_pad($where, $same ? 0 : 13), $answer, "\n";
    }
}
echo $different, ' of ', count($steps), " statements are not answered as on both servers.\n";
