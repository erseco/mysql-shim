<?php

declare(strict_types=1);

use MysqlShim\Collations;
use MysqlShim\SqlScanner;

require __DIR__ . '/../../workload/lib.php';
require ($argv[1] ?? __DIR__ . '/../../..') . '/autoload.php';

function searches(string $skeleton): bool
{
    return preg_match('~^\s*SELECT\b.*\b(?:LIKE|MATCH|REGEXP|RLIKE)\b~is', $skeleton) === 1;
}

// Only recognized public collation names and aggregate counts can leave the trace directory.
if (realpath($argv[0]) === __FILE__) {
    $allowed = (new ReflectionClass(Collations::class))->getConstant('NAME');
    foreach (array_slice($argv, 2) as $trace) {
        $counts = ['statements' => 0, 'searches' => 0, 'names' => []];
        foreach (read_trace($trace) as $entry) {
            $scan = SqlScanner::scan($entry['sql']);
            ++$counts['statements'];
            if (searches($scan->skeleton)) {
                ++$counts['searches'];
            }
            preg_match_all('~\bCOLLATE\s*=?\s*[\x60]?(\w+|\?)~i', $scan->skeleton, $matches, PREG_OFFSET_CAPTURE);
            foreach ($matches[1] as [$name, $start]) {
                if ($name === '?') {
                    $name = $scan->literals[substr_count(substr($scan->skeleton, 0, $start), '?')] ?? '';
                }
                $name = preg_match("~^$allowed$~Di", $name) === 1 ? strtolower($name) : 'other';
                $counts['names'][$name] = ($counts['names'][$name] ?? 0) + 1;
            }
        }
        echo json_encode(['sha256' => hash_file('sha256', $trace)] + $counts, JSON_THROW_ON_ERROR), "\n";
    }
}
