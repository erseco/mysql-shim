<?php

declare(strict_types=1);

namespace MysqlSqliteBridge\Tests;

use MysqlSqliteBridge\Engine;
use MysqlSqliteBridge\QueryException;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class WorkloadTest extends TestCase
{
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testTheTraceRecordsEachStatementOnceAndLeavesTheCursorToTheCaller(): void
    {
        $copy = sys_get_temp_dir() . '/bridge-trace-' . bin2hex(random_bytes(6));
        mkdir($copy . '/src', 0o700, true);
        $trace = $copy . '/session.jsonl';
        try {
            copy(dirname(__DIR__) . '/src/Engine.php', $copy . '/src/Engine.php');
            exec(implode(' ', array_map(escapeshellarg(...), [PHP_BINARY, __DIR__ . '/workload/instrument.php', $copy, $trace])) . ' 2>&1', $out, $status);
            self::assertSame(0, $status, implode("\n", $out));
            require $copy . '/src/Engine.php';
            require $copy . '/src/Trace.php';
            $db = Engine::open(':memory:', ['translator' => MYSQL_SHIM_TRANSLATOR]);
            $sql = ['CREATE TABLE t AS SELECT 1 AS i', 'SELECT ROW_COUNT()', 'SELECT i FROM t', 'SELECT * FROM missing'];
            $db->query($sql[0]);
            self::assertSame([[1]], $db->query($sql[1])->rows);
            self::assertSame([1], $db->cursor($sql[2])->fetch());
            try {
                $db->query($sql[3]);
                self::fail('The missing table was read.');
            } catch (QueryException $error) {
                self::assertSame(1146, $error->errno);
            }
            $entries = array_map(static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), file($trace));
            self::assertSame($sql, array_column($entries, 'sql'));
            self::assertSame(1, $entries[1]['rows']);
            self::assertTrue($entries[2]['cursor']);
            self::assertSame(1146, $entries[3]['error'][0]);
        } finally {
            array_map(unlink(...), glob($copy . '/src/*.php') ?: []);
            if (is_file($trace)) {
                unlink($trace);
            }
            rmdir($copy . '/src');
            rmdir($copy);
        }
    }
}
