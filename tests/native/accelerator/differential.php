<?php

declare(strict_types=1);

use MysqlShim\PassthroughPolicy;
use MysqlShim\Rewriter;
use MysqlShim\SqlScanner;

require __DIR__ . '/../../../autoload.php';
require __DIR__ . '/../../workload/lib.php';

$risky = (new ReflectionClass(PassthroughPolicy::class))->getConstant('RISKY');
$expressions = (new ReflectionClass(Rewriter::class))->getConstant('EXPRESSIONS');

function verifyScan(string $sql): void
{
    global $risky, $expressions;
    $scan = SqlScanner::scan($sql);
    if (array_values((array) $scan) !== mysql_sqlite_bridge_scan($sql)) {
        throw new RuntimeException('Scan mismatch at statement ' . mysql_sqlite_bridge_stats()['scans']);
    }
    foreach ([false, true] as $rewrite) {
        if (mysql_sqlite_bridge_classify($scan->skeleton, $rewrite)) {
            foreach ($rewrite ? $expressions : $risky as $pattern) {
                if (preg_match($pattern, $scan->skeleton) !== 0) {
                    throw new RuntimeException("Unsafe classification for $pattern at statement " . mysql_sqlite_bridge_stats()['scans']);
                }
            }
        }
    }
}

foreach (['cases', 'dates', 'scripts'] as $name) {
    $cases = require __DIR__ . "/../../reference/$name.php";
    array_walk_recursive($cases, 'verifyScan');
}

foreach (['?', '"?"', "'\\\\?'", "'two''quotes'", "'\\0'", "'a\0b'", '`a``b`', '`a``b', "'no", "'no\\", '/*', '/*! */', '--', '--1', '--- 1', '/*+ */', '#', 'ñ', 'ς', 'ع', 'é', '1e10', '1.e3', 'n?', 'x?', 'DATE ?', 'NULL', 'x_ci', 'x_cs_ks', 'OID', 'ROWID', 'MOD', 'SQL_NO_CACHE', 'ORDER BY id', 'LIMIT -1', '_wp_sqlite_x', 'use index', 'FOR UPDATE', 'INTO DUMPFILE', '==', '<=>'] as $part) {
    foreach (['', '  ', 'a = ', 'WHERE ', '(x, ', 'a + b ', '1'] as $prefix) {
        verifyScan("SELECT $prefix$part");
        verifyScan("SELECT $prefix$part = 3");
        verifyScan("SELECT $prefix$part IN (1, 2); SELECT 3");
    }
}

foreach (['?', 'END', 'NULL', 'TRUE', 'FALSE', 'name_ci', 'name_cs_ks', 'name_bin', '123', '1.', 'a*b', 'x'] as $left) {
    foreach (['', ' ', ' NOT ', "\t"] as $separator) {
        foreach (['in', 'between', '=', '!=', 'like', 'regexp', '?', 'IN t', 'between x and y'] as $right) {
            verifyScan("SELECT $left$separator$right");
        }
    }
}

for ($byte = 0; $byte <= 255; ++$byte) {
    verifyScan('SELECT 1--' . chr($byte) . "ignored\n, 2");
}

mt_srand(540);
$bytes = "'\"'\\` -/*#+!%_?;.az=\n\r\t\0\x7f\xff";
for ($i = 0; $i < 10000; ++$i) {
    $sql = 'SELECT ';
    for ($j = mt_rand(0, 100); $j > 0; --$j) {
        $sql .= $bytes[mt_rand(0, strlen($bytes) - 1)];
    }
    verifyScan($sql);
}

foreach (array_slice($argv, 1) as $path) {
    foreach (read_trace($path) as $row) {
        verifyScan($row['sql']);
    }
}
echo json_encode(mysql_sqlite_bridge_stats(), JSON_THROW_ON_ERROR), "\n";
