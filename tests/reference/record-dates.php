<?php

declare(strict_types=1);

/**
 * Records in dates.json what MariaDB and MySQL answer to the statements of dates.php. It keeps null
 * for a statement that is an error, or that each server answers in its own way.
 *
 *     php tests/reference/record-dates.php 'mysql:host=127.0.0.1;port=33999' 'mysql:host=127.0.0.1;port=33998' root x
 *
 * It uses a database called shim_dates.
 */
[, $mariadb, $mysql, $user, $password] = $argv + [1 => '', '', 'root', ''];
$answer = require __DIR__ . '/answers.php';

$recorded = [];
foreach ([$mariadb, $mysql] as $dsn) {
    $pdo = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec("SET time_zone = '+00:00'");
    $pdo->exec('SET NAMES utf8mb4 COLLATE utf8mb4_general_ci');
    foreach (require __DIR__ . '/dates.php' as $name => $group) {
        $pdo->exec('DROP DATABASE IF EXISTS shim_dates');
        $pdo->exec('CREATE DATABASE shim_dates');
        $pdo->exec('USE shim_dates');
        $recorded[$name][] = $answer(static function (string $sql) use ($pdo): array {
            $statement = $pdo->query($sql);

            return $statement->columnCount() === 0 ? [] : $statement->fetchAll(PDO::FETCH_NUM);
        }, $group);
    }
    $pdo->exec('DROP DATABASE shim_dates');
}

$groups = [];
foreach ($recorded as $name => [$first, $second]) {
    $answers = array_map(static fn (string $a, string $b): ?string => $a === $b && $a !== 'error' ? $a : null, $first, $second);
    $groups[] = json_encode($name) . ': ' . json_encode($answers, JSON_THROW_ON_ERROR);
    echo $name, ': ', count(array_filter($answers, is_string(...))), ' of ', count($answers), "\n";
}
file_put_contents(__DIR__ . '/dates.json', "{\n" . implode(",\n", $groups) . "\n}\n");
