<?php

declare(strict_types=1);

use MysqlShim\Collations;
use MysqlShim\Functions;

require __DIR__ . '/../../../autoload.php';

function compareServer(PDO $db, array $pairs, bool $sqlite): array
{
    $ci = $sqlite ? 'mysql_fold' : 'utf8mb4_unicode_ci';
    $soundex = $sqlite ? 'mysql_soundex' : 'SOUNDEX';
    $values = [];
    foreach ($pairs as [$left, $right]) {
        $a = $db->quote($left);
        $b = $db->quote($right);
        $values[] = $db->query("SELECT $a = $b COLLATE $ci AS ci, $a = $b COLLATE utf8mb4_bin AS bin,
            LOWER($a) AS lower_case, UPPER($a) AS upper_case, $soundex($a) AS phonetic")->fetch(PDO::FETCH_ASSOC);
    }

    return $values;
}

$pairs = [
    ['A', 'a'], ['á', 'a'], ['a ', 'a'], ['ñ', 'n'], ['ß', 'ss'], ['Straße', 'STRASSE'],
    ['Σ', 'ς'], ['ά', 'α'], ['كتاب', 'كِتاب'], ["e\u{301}", 'é'], ['Æ', 'AE'], ['i̇', 'i'], ['Ω', 'ω'],
];
$php = method_exists(PDO::class, 'connect') ? PDO::connect('sqlite::memory:') : new PDO('sqlite::memory:');
Functions::register($php);
Collations::register($php);
$native = mysql_sqlite_bridge_open('sqlite::memory:', 3);
$expected = compareServer($php, $pairs, true);
if ($expected !== compareServer($native, $pairs, true)) {
    throw new RuntimeException('Accelerated results differ from the PHP callbacks');
}
$reports = ['pairs' => $pairs, 'portable_and_native' => $expected];
foreach (['MYSQL_PORT', 'MARIADB_PORT'] as $name) {
    $port = (int) getenv($name);
    if ($port <= 0 || $port > 65535) {
        throw new RuntimeException('Run with the disposable reference servers');
    }
    $db = new PDO("mysql:host=127.0.0.1;port=$port;dbname=shim", 'root', getenv('MYSQL_ROOT_PASSWORD'));
    $db->exec('SET NAMES utf8mb4');
    $differences = [];
    foreach (compareServer($db, $pairs, false) as $index => $row) {
        $diff = array_diff_assoc($row, $expected[$index]);
        if ($diff) {
            $differences[$index] = $diff;
        }
    }
    $reports[$db->query('SELECT VERSION()')->fetchColumn()] = $differences;
}
echo json_encode($reports, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), "\n";
