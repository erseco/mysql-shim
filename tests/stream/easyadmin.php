<?php

declare(strict_types=1);

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\MySqlPlatform;
use MysqlShim\Doctrine\Dbal2\Driver;

// php tests/stream/easyadmin.php <installed copy> <Omeka directory> <EasyAdmin DatabaseBackup.php> <rows>
[$script, $dist, $omeka, $backupClass, $rowCount] = $argv + [null, null, null, null, null];
if (!is_file((string) $dist . '/autoload.php') || !is_file((string) $omeka . '/vendor/autoload.php')
    || !is_file((string) $backupClass) || filter_var($rowCount, FILTER_VALIDATE_INT) === false || (int) $rowCount < 1) {
    fwrite(STDERR, "Usage: php $script <installed copy> <Omeka directory> <EasyAdmin DatabaseBackup.php> <rows>\n");
    exit(2);
}
require $dist . '/autoload.php';
require $omeka . '/vendor/autoload.php';
require $backupClass;

$connection = DriverManager::getConnection([
    'driverClass' => Driver::class,
    'path' => ':memory:',
    'dbname' => 'omeka',
    'platform' => new MySqlPlatform(),
    'driverOptions' => ['translator' => $dist . '/translator/load.php'],
]);
$connection->executeStatement('CREATE TABLE stream_test (id INT NOT NULL PRIMARY KEY, label LONGTEXT NULL)');
$pdo = $connection->getWrappedConnection()->engine()->pdo();
$insert = $pdo->prepare('INSERT INTO stream_test VALUES (?, ?)');
$pdo->beginTransaction();
for ($i = 1; $i <= (int) $rowCount; ++$i) {
    $insert->execute([$i, str_repeat('x', 1024)]);
}
$pdo->commit();
unset($insert);
$connection->executeQuery('SHOW COLUMNS FROM stream_test')->fetchAllAssociative();

$backup = (new ReflectionClass(EasyAdmin\Job\DatabaseBackup::class))->newInstanceWithoutConstructor();
(new ReflectionProperty($backup, 'connection'))->setValue($backup, $connection);
$logger = new Laminas\Log\Logger();
$logger->addWriter(new Laminas\Log\Writer\Stream('php://temp'));
(new ReflectionProperty($backup, 'logger'))->setValue($backup, $logger);
$method = new ReflectionMethod($backup, 'exportTableData');
$digest = hash_init('sha256');
$written = $records = 0;
$write = static function (string $chunk) use (&$written, &$records, $digest): void {
    hash_update($digest, $chunk);
    $written += strlen($chunk);
    $records += preg_match_all('~^\(\d+,~m', $chunk);
};
if (function_exists('memory_reset_peak_usage')) {
    memory_reset_peak_usage();
}
$start = memory_get_usage();
$before = hrtime(true);
$method->invoke($backup, 'stream_test', $write);
$elapsed = (hrtime(true) - $before) / 1e6;
$peak = function_exists('memory_reset_peak_usage') ? memory_get_peak_usage() - $start : null;
if ($records !== (int) $rowCount || $connection->fetchOne('SELECT COUNT(*) FROM stream_test') !== (int) $rowCount) {
    throw new RuntimeException("EasyAdmin wrote $records rows, expected $rowCount");
}
echo json_encode([
    'rows' => $records,
    'bytesWritten' => $written,
    'digest' => hash_final($digest),
    'elapsedMs' => round($elapsed, 3),
    'extraPeakPhpBytes' => $peak,
    'php' => PHP_VERSION,
    'sqlite' => $pdo->getAttribute(PDO::ATTR_SERVER_VERSION),
], JSON_THROW_ON_ERROR), "\n";
