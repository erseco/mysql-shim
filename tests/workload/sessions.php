<?php

declare(strict_types=1);

/**
 * Times all that an application sent, with a new PHP request for each one of the application, on one or more versions:
 *
 *     php tests/workload/sessions.php <trace of instrument.php> <database> <rounds> <name>=<lib or alone>:<copy> …
 *
 * The trace has to start with an empty database, and "database" is the name that its statements know: with another one,
 * the questions about its tables find nothing. The versions take turns. With WASM=8.3 it runs in that version of PHP-WASM,
 * by bench.mjs.
 */
require __DIR__ . '/lib.php';

[, $trace, $database, $rounds] = $argv;
$folder = sys_get_temp_dir() . '/sessions' . getmypid();
mkdir($folder);
// One file for each request.
$requests = [];
$last = null;
$statements = 0;
foreach (read_trace($trace) as $entry) {
    if ($entry['request'] !== $last) {
        $last = $entry['request'];
        $requests[] = [];
    }
    $requests[count($requests) - 1][] = base64_encode($entry['sql']);
    ++$statements;
}
foreach ($requests as $i => $request) {
    file_put_contents(sprintf('%s/%05d.json', $folder, $i), json_encode($request));
}
unset($requests);
$lists = glob($folder . '/*.json') ?: [];

$run = static function (string ...$command): array {
    $output = (string) shell_exec(implode(' ', array_map(escapeshellarg(...), $command)));

    return json_decode($output, true) ?? throw new RuntimeException(implode(' ', $command) . ": $output");
};
$native = static function (string $mode, string $copy) use ($run, $folder, $lists, $database): array {
    $done = array_map(static fn (string $list): array => $run(PHP_BINARY, '-d', 'memory_limit=1G', __DIR__ . '/request.php', $mode, $copy, $folder . '/data', $database, $list), $lists);
    array_map(unlink(...), glob($folder . '/data*') ?: []);

    return $done;
};
$versions = array_slice($argv, 4);
$times = [];
for ($round = 0; $round < (int) $rounds; ++$round) {
    foreach ($round % 2 === 0 ? $versions : array_reverse($versions) as $version) {
        [$name, $mode, $copy] = preg_split('~[=:]~', $version, 3);
        $done = getenv('WASM') === false ? $native($mode, $copy) : $run('node', __DIR__ . '/bench.mjs', getenv('WASM'), $mode, $copy, $folder, $database);
        $times[$name][] = ['s' => array_sum(array_column($done, 'ms')) / 1e3, 'requests' => array_column($done, 'ms'), 'errors' => array_sum(array_column($done, 'errors')), 'peak' => max(array_column($done, 'peak'))];
        fprintf(STDERR, "%s %.2f s\n", $name, $times[$name][$round]['s']);
    }
}
array_map(unlink(...), $lists);
rmdir($folder);

$median = static function (array $values): float {
    sort($values);

    return (float) $values[count($values) >> 1];
};
printf("%d statements in %d requests, %d rounds, PHP %s\n%-12s %9s %17s %8s %16s %8s %8s\n", $statements, count($lists), $rounds, getenv('WASM') ?: PHP_VERSION, '', 'seconds', 'lowest-highest', 'times', 'median request', 'refused', 'peak MB');
foreach ($times as $name => $runs) {
    $seconds = array_column($runs, 's');
    $first ??= $median($seconds);
    printf("%-12s %9.2f %17s %8.2f %13.1f ms %8d %8.1f\n", $name, $median($seconds), sprintf('%.2f-%.2f', min($seconds), max($seconds)), $median($seconds) / $first, $median(array_map($median, array_column($runs, 'requests'))), $runs[0]['errors'], max(array_column($runs, 'peak')));
}
