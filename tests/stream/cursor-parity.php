<?php

declare(strict_types=1);

use MysqlSqliteBridge\Engine;
use MysqlSqliteBridge\QueryException;

// Run with php tests/stream/cursor-parity.php <installed copy>. These fixtures have small results.
require ($argv[1] ?? throw new InvalidArgumentException('Supply an installed copy')) . '/autoload.php';
if (extension_loaded('mysql_sqlite_bridge') || extension_loaded('mysqlnd_bridge')) {
    throw new RuntimeException('Run the portable test without native candidates');
}
$cases = require __DIR__ . '/../reference/cases.php';
$scripts = require __DIR__ . '/../reference/scripts.php';
$scripts['queries and writes'] = [...$cases['setup'], ...$cases['queries'], ...array_merge(...$cases['writes'])];

// The two engines run the same sequence once each on separate disposable databases.
$answer = static function (Engine $db, string $sql, bool $stream): array {
    try {
        if ($stream) {
            $cursor = $db->cursor($sql);
            try {
                return [$cursor->columns, $cursor->computed, iterator_to_array($cursor, false)];
            } finally {
                $cursor->close();
            }
        }
        $result = $db->query($sql);

        return $result->hasRows ? [$result->columns, $result->computed, $result->rows] : [$result->affectedRows, $result->insertId];
    } catch (QueryException $error) {
        return ['errno' => $error->errno, 'state' => $error->sqlState, 'message' => $error->getMessage()];
    }
};

$report = [];
foreach (['auto' => true, 'translated' => false] as $route => $direct) {
    $counts = ['statements' => 0, 'direct' => 0, 'translated' => 0, 'errors' => 0, 'ids' => 0, 'metadata' => 0];
    foreach ($scripts as $label => $group) {
        $options = ['database' => $label === 'queries and writes' ? 'shim' : 'shim_scripts', 'passthrough' => $direct];
        $buffer = Engine::open(':memory:', $options);
        $stream = Engine::open(':memory:', $options);
        foreach ($group as $i => $sql) {
            ++$counts['statements'];
            $select = preg_match('/^\s*SELECT\b/i', $sql) === 1;
            $expected = $answer($buffer, $sql, false);
            $before = $stream->stats();
            $actual = $answer($stream, $sql, $select);
            if ($select && !isset($expected['errno']) && ($actual['errno'] ?? null) === 1235) {
                if (in_array($sql, ['SELECT LAST_INSERT_ID()', 'SELECT LAST_INSERT_ID() AS id'], true)) {
                    ++$counts['ids'];
                    continue;
                }
                if (str_contains($sql, ' FROM information_schema.COLUMNS ')) {
                    ++$counts['metadata'];
                    continue;
                }
            }
            if ($actual !== $expected) {
                throw new RuntimeException("Different result in $route, $label [$i] for $sql");
            }
            if ($select && isset($actual['errno'])) {
                ++$counts['errors'];
            } elseif ($select) {
                $after = $stream->stats();
                $path = $before['direct'] === $after['direct'] ? 'translated' : 'direct';
                if ($after['direct'] + $after['translated'] !== $before['direct'] + $before['translated'] + 1 || (!$direct && $path === 'direct')) {
                    throw new RuntimeException("Unexpected dispatch for $sql");
                }
                ++$counts[$path];
            }
        }
    }
    if ($counts['ids'] !== 12 || $counts['metadata'] !== 5 || !$counts['translated'] || ($direct && !$counts['direct'])) {
        throw new RuntimeException("Unexpected coverage for $route");
    }
    $report[$route] = $counts;
}
echo json_encode($report, JSON_THROW_ON_ERROR), "\n";
