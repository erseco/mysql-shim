<?php

declare(strict_types=1);

$project = dirname(__DIR__, 3);
require $project . '/autoload.php';
require __DIR__ . '/Session.php';
$translator = $project . '/translator/load.php';
define('MYSQL_SHIM_TRANSLATOR', is_file($translator)
    ? $translator
    : $project . '/vendor/wordpress/sqlite-database-integration/wp-includes/database/load.php');

function expectSame(mixed $expected, mixed $actual, string $test = ''): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($test . ' expected ' . var_export($expected, true) . ' got ' . var_export($actual, true));
    }
}

function experimentalDriver(string $driver): void
{
    if (!in_array($driver, ['mysql', 'mysql_sqlite'], true)) {
        throw new InvalidArgumentException('Choose mysql_sqlite or mysql.');
    }
    expectSame('0.1.0-dev', phpversion('pdo_' . $driver), 'Unexpected PHP extension');
    expectSame(true, in_array($driver, PDO::getAvailableDrivers(), true));
}
