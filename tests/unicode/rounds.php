<?php

declare(strict_types=1);

/**
 * Runs bench.php for every strategy, size and kind of data, each in a process of its own, and the strategies
 * take turns inside a round:
 *
 *     php tests/unicode/rounds.php 5 native-8.4.jsonl php tests/unicode/bench.php
 *     php tests/unicode/rounds.php 3 wasm-8.3.jsonl node tests/unicode/wasm.mjs 8.3 bench.php
 *
 * It adds a line to the file for each run. report.php reads the files. Run one at a time, on a quiet machine.
 */

namespace MysqlSqliteBridge\Tests\Unicode;

require __DIR__ . '/lib.php';

$rounds = (int) ($argv[1] ?? 0);
$file = $argv[2] ?? '';
$command = array_slice($argv, 3);
if ($rounds < 1 || $file === '' || $command === []) {
    fwrite(STDERR, "rounds.php <rounds> <file.jsonl> <command of bench.php>\n");
    exit(2);
}
for ($round = 1; $round <= $rounds; ++$round) {
    foreach ([1000, 100000] as $rows) {
        foreach (['ascii', 'mixed'] as $data) {
            foreach (STRATEGIES as $strategy) {
                $start = microtime(true);
                $process = proc_open([...$command, $strategy, (string) $rows, $data], [1 => ['pipe', 'w'], 2 => STDERR], $pipes);
                $line = trim((string) stream_get_contents($pipes[1]));
                $exit = proc_close($process);
                $run = json_decode($line, true);
                if ($exit !== 0 || !is_array($run)) {
                    fwrite(STDERR, "$strategy $rows $data failed in round $round: $line\n");
                    exit(1);
                }
                file_put_contents($file, json_encode(['round' => $round, 'seconds' => round(microtime(true) - $start, 1)] + $run, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND);
            }
        }
    }
}
