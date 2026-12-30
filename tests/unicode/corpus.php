<?php

declare(strict_types=1);

/**
 * Whether the keys put the texts of corpus() in the classes that a server puts them in:
 *
 *     php tests/unicode/corpus.php 'mysql:host=127.0.0.1;port=3306' root secret
 *
 * A column of each family gets the texts, and the server tells which ones it takes for the same one. A text is
 * counted when the key gives it other company than the server does.
 */

namespace MysqlSqliteBridge\Tests\Unicode;

require __DIR__ . '/../../autoload.php';
require __DIR__ . '/lib.php';

[, $dsn, $user, $password] = $argv + [1 => '', 2 => 'root', 3 => ''];
$server = new \PDO($dsn . ';charset=utf8mb4', $user, $password, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
$server->exec('DROP DATABASE IF EXISTS bridge_unicode_corpus');
$server->exec('CREATE DATABASE bridge_unicode_corpus CHARACTER SET utf8mb4');
$server->exec('USE bridge_unicode_corpus');

$texts = corpus();
$report = ['server' => $server->query('SELECT VERSION()')->fetchColumn(), 'php' => PHP_VERSION, 'texts' => count($texts), 'families' => []];
foreach (FAMILIES as $family => ['collation' => $collation]) {
    $server->exec("CREATE TABLE `$family` (id INT PRIMARY KEY, s VARCHAR(8) CHARACTER SET utf8mb4 COLLATE $collation NOT NULL, KEY (s))");
    $insert = $server->prepare("INSERT INTO `$family` VALUES (?, ?)");
    $server->beginTransaction();
    foreach ($texts as $id => $text) {
        $insert->execute([$id, $text]);
    }
    $server->commit();
    // The first text of the class of each one, as the server sees them.
    $classes = $server->query("SELECT id, MIN(id) OVER (PARTITION BY s) FROM `$family`")->fetchAll(\PDO::FETCH_KEY_PAIR);
    $report['families'][$family] = ['classes' => count(array_unique($classes))];
    foreach (['table', 'mb'] as $source) {
        $key = key_of($family, $source);
        $first = $unlike = [];
        foreach ($texts as $id => $text) {
            $first[$key($text)] ??= $id;
        }
        foreach ($texts as $id => $text) {
            if ($first[$key($text)] !== (int) $classes[$id]) {
                $unlike[] = $text;
            }
        }
        $report['families'][$family][$source] = ['classes' => count($first), 'unlike' => count($unlike), 'first' => array_map(bin2hex(...), array_slice($unlike, 0, 5))];
    }
}
$server->exec('DROP DATABASE bridge_unicode_corpus');
echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";
