<?php

declare(strict_types=1);

/**
 * What an application that installed the package with Composer can do.
 *
 * Usage: php check.php <project directory> <SQLite file to make> [doctrine]
 *
 * It only knows the project: run.sh copies it out of the repository.
 */

[, $project, $file] = $argv;
$doctrine = ($argv[3] ?? '') === 'doctrine';
$project = (string) realpath($project);
$already = get_included_files(); // This file, and what PHP-WASM puts before it.
require $project . '/vendor/autoload.php';

use MysqlShim\Engine;
use MysqlShim\QueryException;

$checks = 0;
$same = static function (mixed $expected, mixed $actual, string $what) use (&$checks): void {
    if ($expected !== $actual) {
        throw new RuntimeException("$what: expected " . var_export($expected, true) . ', not ' . var_export($actual, true));
    }
    ++$checks;
};
$rows = static fn (Engine $engine, string $sql): array => array_map(
    static fn (array $row): array => array_map(static fn (mixed $value): ?string => $value === null ? null : (string) $value, $row),
    $engine->query($sql)->rows,
);

// The example of the README, in memory.
$engine = Engine::open(':memory:');
$engine->query('CREATE TABLE example (id INT AUTO_INCREMENT PRIMARY KEY, title VARCHAR(255) NOT NULL)');
$engine->query("INSERT INTO example (title) VALUES ('Hello')");
$same([['1', 'Hello']], $rows($engine, 'SELECT * FROM example'), 'the example');

// A file, which another process reads later.
if (!is_file($file)) {
    $engine = Engine::open($file);
    $engine->query('CREATE TABLE parent (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(50) COLLATE utf8mb4_bin, UNIQUE KEY (name))');
    $engine->query('CREATE TABLE child (id INT AUTO_INCREMENT PRIMARY KEY, parent_id INT, day DATE, FOREIGN KEY (parent_id) REFERENCES parent (id) ON DELETE CASCADE)');
    // The unique key would refuse the second name without the patch for binary collations.
    $engine->query("INSERT INTO parent (name) VALUES ('ana'), ('ANA')");
    $engine->query("INSERT INTO child (parent_id, day) VALUES (1, '2024-01-31'), (2, '2024-03-01')");
}
$engine = Engine::open($file);

// One statement that goes straight to SQLite, and others that need the translator.
$before = $engine->stats();
$same([['ana']], $rows($engine, 'SELECT name FROM parent WHERE id = 1'), 'a direct statement');
$same($before['direct'] + 1, $engine->stats()['direct'], 'direct statements');
$before = $engine->stats();
$same([['parent']], $rows($engine, "SHOW TABLES LIKE 'parent'"), 'SHOW TABLES');
$same([['varchar']], $rows($engine, "SELECT DATA_TYPE FROM information_schema.columns WHERE table_name = 'parent' AND column_name = 'name'"), 'information_schema');
$same($before['translated'] + 2, $engine->stats()['translated'], 'translated statements');
$same([['1']], $rows($engine, "SELECT COUNT(*) FROM child c JOIN parent p ON p.id = c.parent_id WHERE p.name = 'ANA'"), 'a binary collation');

// Changes of a table, which keep the rows that reference it.
$engine->query('ALTER TABLE parent ADD COLUMN note TEXT, ADD KEY note_key (note(20))');
$same([['2']], $rows($engine, 'SELECT COUNT(*) FROM child'), 'the rows after ALTER TABLE');
$engine->query('ALTER TABLE parent DROP COLUMN note');

$engine->query('START TRANSACTION');
$engine->query("INSERT INTO parent (name) VALUES ('gone')");
$engine->query('ROLLBACK');
$same([['0']], $rows($engine, "SELECT COUNT(*) FROM parent WHERE name = 'gone'"), 'ROLLBACK');

foreach (['SELECT * FROM missing' => 1146, "INSERT INTO parent (name) VALUES ('ana')" => 1062, 'SELEC 1' => 1064] as $sql => $number) {
    try {
        $engine->query($sql);
        $same($number, 0, $sql);
    } catch (QueryException $e) {
        $same($number, $e->errno, $sql);
    }
}

$mysqli = new MysqlShim\Mysqli\Connection($engine, '8.4.0');
$same(['name' => 'ANA'], $mysqli->query('SELECT name FROM parent WHERE id = 2')->fetch_assoc(), 'the mysqli adapter');

$same($doctrine, class_exists(Doctrine\DBAL\DriverManager::class), 'whether Doctrine is installed');
if ($doctrine) {
    $connection = Doctrine\DBAL\DriverManager::getConnection(['driverClass' => MysqlShim\Doctrine\Dbal2\Driver::class, 'path' => $file, 'dbname' => 'app']);
    $same('ANA', $connection->fetchOne('SELECT name FROM parent WHERE id = ?', [2]), 'the Doctrine driver');
    $same(true, $connection->getSchemaManager()->tablesExist(['parent', 'child']), 'the schema manager of Doctrine');
}

// Nothing came from another place, such as the checkout that the package was made from.
foreach (array_diff(get_included_files(), $already) as $included) {
    if (!str_starts_with($included, $project . '/vendor/')) {
        throw new RuntimeException("$included was read, and it is not in the project.");
    }
}
$same(true, str_starts_with((string) constant('WP_MYSQL_ON_SQLITE_LOADER_PATH'), $project . '/vendor/'), 'where the translator is');
echo "OK, $checks checks, PHP ", PHP_VERSION, ', SQLite ', $engine->pdo()->query('SELECT sqlite_version()')->fetchColumn(), "\n";
