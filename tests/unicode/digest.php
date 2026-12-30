<?php

declare(strict_types=1);

/**
 * A digest of the keys of every code point and of the texts of corpus(), to compare one PHP with another:
 *
 *     php tests/unicode/digest.php
 *     node tests/unicode/wasm.mjs 8.5 digest.php
 *
 * Two PHP that print the same digest give every text the same key, so an index that one wrote is right for the
 * other. "mb" is the key of the release, which asks mbstring for the lower case. It also tells what a process
 * pays once for the table of a family: the milliseconds to read it and the bytes that it keeps.
 */

namespace MysqlSqliteBridge\Tests\Unicode;

require_once __DIR__ . '/../../autoload.php';
require_once __DIR__ . '/lib.php';

$report = ['php' => PHP_VERSION, 'bits' => PHP_INT_SIZE * 8, 'tables' => [], 'digests' => []];
$corpus = corpus();
foreach (array_keys(FAMILIES) as $family) {
    $bytes = memory_get_usage();
    $start = hrtime(true);
    key_of($family);
    $report['tables'][$family] = ['ms' => round((hrtime(true) - $start) / 1e6, 2), 'bytes' => memory_get_usage() - $bytes];
    foreach (['table', 'mb'] as $source) {
        $key = key_of($family, $source);
        $digest = hash_init('sha256');
        for ($n = 0; $n <= 0x10FFFF; ++$n) {
            if ($n < 0xD800 || $n > 0xDFFF) {
                hash_update($digest, $key(mb_chr($n, 'UTF-8')) . "\0");
            }
        }
        foreach ($corpus as $text) {
            hash_update($digest, $key($text) . "\0");
        }
        $report['digests'][$family][$source] = substr(hash_final($digest), 0, 16);
    }
}
echo json_encode($report, JSON_THROW_ON_ERROR), "\n";
