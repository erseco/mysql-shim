<?php

declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\MySqlPlatform;
use MysqlSqliteBridge\Doctrine\Dbal2\Driver;
use MysqlSqliteBridge\SqlScanner;

// php tests/stream/easyadmin.php <installed copy> <Omeka directory> <EasyAdmin DatabaseBackup.php> <rows|restore> [cursor|buffered]
[, $dist, $omeka, $backupClass, $rowCount, $mode] = $argv + [null, null, null, null, null, 'cursor'];
if (!is_file($dist . '/autoload.php') || !is_file($omeka . '/vendor/autoload.php') || !is_file((string) $backupClass)
    || !in_array($mode, ['cursor', 'buffered'], true)
    || ($rowCount !== 'restore' && (filter_var($rowCount, FILTER_VALIDATE_INT) === false || (int) $rowCount < 1))) {
    throw new InvalidArgumentException('Expected an installed copy, Omeka root, DatabaseBackup.php, rows or restore, and cursor or buffered');
}
require $dist . '/autoload.php';
require $omeka . '/vendor/autoload.php';
require $backupClass;
if (extension_loaded('mysql_sqlite_bridge') || extension_loaded('mysqlnd_bridge')) {
    throw new RuntimeException('Run the portable probe without experimental extensions');
}

$open = static fn (string $path): Connection => DriverManager::getConnection([
    'driverClass' => Driver::class,
    'path' => $path,
    'dbname' => 'omeka',
    'platform' => new MySqlPlatform(),
    'driverOptions' => ['translator' => $dist . '/translator/load.php'],
]);
$connection = $open(':memory:');
$driver = $connection->getWrappedConnection();
$pdo = $driver->engine()->pdo();
$backup = new class ($connection) extends EasyAdmin\Job\DatabaseBackup {
    public function __construct(Connection $connection)
    {
        $this->connection = $connection;
        $this->dbConfig = ['dbname' => 'omeka'];
        $this->logger = new Laminas\Log\Logger();
        $this->logger->addWriter(new Laminas\Log\Writer\Stream('php://temp'));
    }

    // Standalone fixture with no Omeka job queue. The original exporter handles every table.
    public function shouldStop(): bool
    {
        return false;
    }

    public function writeTable(callable $write): void
    {
        $this->exportTableData('stream_test', $write);
    }

    public function dump(string $file): bool
    {
        return $this->backupWithPhp($file, true, true, true, false, false, false, []);
    }
};

if ($rowCount === 'restore') {
    // A small generated schema only. Never accept or execute a user-supplied dump.
    $connection->executeStatement('CREATE TABLE stream_test (id INT PRIMARY KEY)');
    $pdo->exec('WITH RECURSIVE n(i) AS (VALUES (1) UNION ALL SELECT i+1 FROM n WHERE i < 501) INSERT INTO stream_test SELECT i FROM n');
    $interrupted = new RuntimeException('Stop after the first EasyAdmin batch');
    try {
        $backup->writeTable(static function (string $chunk) use ($interrupted): void {
            if (str_starts_with($chunk, '(')) {
                throw $interrupted;
            }
        });
        throw new RuntimeException('Expected an interrupted writer');
    } catch (RuntimeException $error) {
        if ($error !== $interrupted || $driver->getAttribute(1000) !== ($mode === 'cursor' ? true : null)) {
            throw $error;
        }
    }
    $connection->executeStatement('DROP TABLE stream_test');
    $connection->executeStatement('CREATE TABLE item (id INT PRIMARY KEY, title LONGTEXT)');
    $connection->executeStatement('CREATE TABLE media (id INT PRIMARY KEY, item_id INT NOT NULL, data BLOB, FOREIGN KEY (item_id) REFERENCES item (id))');
    $connection->insert('item', ['id' => 1, 'title' => "Árbol, año '2026' \\ Ελληνικά العربية"]);
    $connection->insert('item', ['id' => 2, 'title' => str_repeat('é', 32768)]);
    $connection->executeStatement("INSERT INTO media VALUES (1, 1, X'0041275C42'), (2, 2, NULL)");
    if ($connection->fetchOne('SELECT hex(data) FROM media WHERE id = 1') !== '0041275C42') {
        throw new RuntimeException('Binary fixture did not survive insertion');
    }
    $snapshot = static function (Connection $db): array {
        $tables = [];
        foreach (['item', 'media'] as $name) {
            $result = $db->executeQuery("SELECT * FROM $name ORDER BY id");
            $hash = hash_init('sha256');
            $rows = 0;
            while (($row = $result->fetchNumeric()) !== false) {
                ++$rows;
                hash_update($hash, serialize($row));
            }
            $tables[$name] = ['rows' => $rows, 'digest' => hash_final($hash)];
        }
        return $tables;
    };
    $before = $snapshot($connection);
    $archive = tempnam(sys_get_temp_dir(), 'archive-');
    $path = tempnam(sys_get_temp_dir(), 'restore-');
    try {
        if (!$backup->dump($archive)) {
            throw new RuntimeException('EasyAdmin failed to create the fixture archive');
        }
        $target = $open($path);
        foreach (SqlScanner::split(gzdecode(file_get_contents($archive))) as $statement) {
            $target->executeStatement($statement);
        }
        $target->close();
        $reopened = $open($path);
        $sqlite = $reopened->getWrappedConnection()->engine()->pdo();
        if ($before !== $snapshot($reopened) || !$sqlite->query('PRAGMA foreign_key_list(media)')->fetch()
            || $sqlite->query('PRAGMA foreign_key_check')->fetch() !== false) {
            throw new RuntimeException('Restored fixture or foreign keys differ');
        }
        echo json_encode(['gzipBytes' => filesize($archive), 'tables' => $before], JSON_THROW_ON_ERROR), "\n";
    } finally {
        if (is_file($archive)) {
            unlink($archive);
        }
        unlink($path);
    }
    return;
}

$connection->executeStatement('CREATE TABLE stream_test (id INT NOT NULL PRIMARY KEY, label LONGTEXT NULL)');
$insert = $pdo->prepare('WITH RECURSIVE n(i) AS (VALUES (1) UNION ALL SELECT i+1 FROM n WHERE i < CAST(? AS INTEGER)) INSERT INTO stream_test SELECT i, ? FROM n');
$payload = str_repeat('x', 1024);
$insert->execute([(int) $rowCount, $payload]);
unset($insert);
$connection->executeQuery('SHOW COLUMNS FROM stream_test')->fetchAllAssociative();
$digest = hash_init('sha256');
$written = $records = $largest = 0;
$write = static function (string $chunk) use (&$written, &$records, &$largest, $digest, $driver, $mode): void {
    $written += strlen($chunk);
    $largest = max($largest, strlen($chunk));
    if (str_starts_with($chunk, 'INSERT INTO ')) {
        if ($chunk !== "INSERT INTO `stream_test` (`id`, `label`) VALUES\n" || $driver->getAttribute(1000) !== ($mode === 'cursor' ? false : null)) {
            throw new RuntimeException('Unexpected table, columns or buffering mode');
        }
    } elseif (str_starts_with($chunk, '(')) {
        $records += preg_match_all('~^\(\d+,~m', $chunk);
        hash_update($digest, $chunk);
    }
};
$verify = getenv('VERIFY') === '1';
if (function_exists('post_message_to_js')) {
    post_message_to_js('ready');
}
if (!$verify && function_exists('memory_reset_peak_usage')) {
    memory_reset_peak_usage();
}
$start = memory_get_usage();
$before = $verify ? 0 : hrtime(true);
$backup->writeTable($write);
$elapsed = $verify ? null : (hrtime(true) - $before) / 1e6;
$peak = !$verify && function_exists('memory_reset_peak_usage') ? memory_get_peak_usage() - $start : null;
if (function_exists('post_message_to_js')) {
    post_message_to_js('finished');
}
$actual = hash_final($digest);
$expected = hash_init('sha256');
for ($i = 1; $i <= (int) $rowCount; ++$i) {
    hash_update($expected, "($i,'$payload')" . ($i % 500 === 0 || $i === (int) $rowCount ? ";\n" : ",\n"));
}
if ($records !== (int) $rowCount || $connection->fetchOne('SELECT COUNT(*) FROM stream_test') !== (int) $rowCount
    || $actual !== hash_final($expected) || $driver->getAttribute(1000) !== ($mode === 'cursor' ? true : null)) {
    throw new RuntimeException('Wrong EasyAdmin export or buffering state after export');
}
echo json_encode([
    'mode' => $mode, 'rows' => $records, 'bytesWritten' => $written, 'largestChunkBytes' => $largest,
    'valuesDigest' => $actual, 'elapsedMs' => $verify ? null : round($elapsed, 3), 'extraPeakPhpBytes' => $peak,
    'php' => PHP_VERSION, 'sqlite' => $pdo->getAttribute(PDO::ATTR_SERVER_VERSION),
], JSON_THROW_ON_ERROR), "\n";
