<?php

declare(strict_types=1);

/**
 * What each commit of the series adds: the scenarios of tests/differential of this checkout, with the answers that are
 * recorded in it, on the library of every commit that is named, in that order. It needs no server.
 *
 *     php tests/combined/levels.php <commit or branch> …      a table
 *
 * A statement differs when the engine does not answer it as both servers, with or without its direct path. The ones that
 * the two servers answer in two ways always count, so the last number is never 0.
 */
$root = dirname(__DIR__, 2);
$folder = sys_get_temp_dir() . '/levels' . getmypid();
$running = [];
foreach (array_slice($argv, 1) as $i => $commit) {
    $copy = "$folder/$i";
    mkdir($copy, 0777, true);
    exec(sprintf('git -C %s archive %s autoload.php src translator | tar -x -C %s', escapeshellarg($root), escapeshellarg($commit), escapeshellarg($copy)), result_code: $failed);
    $failed === 0 || exit("Cannot read $commit\n");
    $output = "$copy.json";
    // A process for each one: two copies of the library do not fit in the same.
    $running[$commit] = [proc_open([PHP_BINARY, '-d', "auto_prepend_file=$copy/autoload.php", "$root/tests/differential/baseline.php", '--json'], [1 => ['file', $output, 'w'], 2 => STDERR], $pipes), $output];
}

$levels = $areas = [];
foreach ($running as $commit => [$process, $output]) {
    proc_close($process) === 0 || exit("The scenarios did not run on $commit\n");
    foreach (json_decode((string) file_get_contents($output), true, 512, JSON_THROW_ON_ERROR) as $scenario => $statements) {
        // The name of a scenario starts with its file.
        $area = strtok($scenario, ':');
        $areas[$area] = true;
        $levels[$commit][$area] = ($levels[$commit][$area] ?? 0) + count($statements);
    }
}
exec('rm -rf ' . escapeshellarg($folder));

$total = 0;
foreach (json_decode((string) file_get_contents("$root/tests/differential/answers/mysql-8.4.json"), true, 512, JSON_THROW_ON_ERROR)['scenarios'] as $answers) {
    $total += count($answers);
}
ksort($areas);
echo "Statements that differ, of $total.\n\n| Commit | ", implode(' | ', array_keys($areas)), " | All | Change |\n|---|", str_repeat('---:|', count($areas) + 2), "\n";
$before = null;
foreach ($levels as $commit => $found) {
    $all = array_sum($found);
    echo "| $commit | ", implode(' | ', array_map(static fn (string $area): int => $found[$area] ?? 0, array_keys($areas))), " | $all | ", $before === null ? '' : sprintf('%+d', $all - $before), " |\n";
    $before = $all;
}
