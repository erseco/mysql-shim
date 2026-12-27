<?php

declare(strict_types=1);

use MysqlShim\Tests\Mysqlnd\Session;

require $argv[1] . '/autoload.php';
require __DIR__ . '/Session.php';

if (phpversion('mysqlnd_bridge') !== '0.1.0-dev') {
    throw new RuntimeException('Run with the cursor prototype');
}
putenv('MYSQL_SQLITE_BRIDGE_PATH=:memory:');
putenv('MYSQL_SQLITE_BRIDGE_DBNAME=lab');
$option = PHP_VERSION_ID >= 80400 ? Pdo\Mysql::ATTR_USE_BUFFERED_QUERY : PDO::MYSQL_ATTR_USE_BUFFERED_QUERY;
$client = new PDO('mysql:host=bridge.invalid;dbname=lab', null, null, [PDO::ATTR_EMULATE_PREPARES => true]);
$client->exec('CREATE TABLE payload (id INT PRIMARY KEY, label TEXT)');
$sqlite = Session::$last->get()->engine->pdo();
$sqlite->exec('WITH RECURSIVE n(i) AS (VALUES (1) UNION ALL SELECT i+1 FROM n WHERE i<20000)
    INSERT INTO payload SELECT i,hex(zeroblob(512)) FROM n');
$hashes = [];
foreach ([true, false] as $buffered) {
    $client->setAttribute($option, $buffered);
    $mode = $buffered ? 'store' : 'stream';
    $rows = Session::$pulls = 0;
    $hash = hash_init('sha256');
    // PHP 8.1 can compare every row but cannot isolate a peak inside this request.
    $canReset = function_exists('memory_reset_peak_usage');
    if ($canReset) {
        memory_reset_peak_usage();
    }
    $before = memory_get_usage();
    $statement = $client->query('SELECT * FROM `payload`');
    while (($row = $statement->fetch(PDO::FETCH_NUM)) !== false) {
        hash_update($hash, serialize($row));
        ++$rows;
    }
    $statement->closeCursor();
    unset($statement);
    $peak = $canReset ? memory_get_peak_usage() - $before : null;
    if ($rows !== 20000 || Session::$pulls !== ($buffered ? 0 : $rows + 1)) {
        throw new RuntimeException('Unexpected result count or cursor path');
    }
    $measurements[$mode] = ['rows' => $rows, 'pulls' => Session::$pulls, 'extraPeakPhpBytes' => $peak];
    $hashes[] = hash_final($hash);
}
if ($hashes[0] !== $hashes[1]) {
    throw new RuntimeException('Buffered and streamed rows differ');
}
echo json_encode(['php' => PHP_VERSION, 'sqlite' => $sqlite->getAttribute(PDO::ATTR_SERVER_VERSION), 'samples' => $measurements], JSON_THROW_ON_ERROR), "\n";
