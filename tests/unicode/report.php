<?php

declare(strict_types=1);

/**
 * The tables of docs/experiments/unicode-comparison.md from what rounds.php wrote:
 *
 *     php tests/unicode/report.php native-8.3.jsonl native-8.4.jsonl wasm-8.3.jsonl > tables.md
 *
 * A time is the median of the rounds, with the lowest and the highest. The name of a file, without its
 * extension, is the name of its runtime; the last one is the one that the flags are for.
 */

namespace MysqlSqliteBridge\Tests\Unicode;

require __DIR__ . '/lib.php';

/** The shapes that an application runs all the time, which the protocol allows less for. */
const COMMON = ['bulk load', 'point lookup by code', 'point lookup by name', 'join on name', 'INSERT of one row'];

$files = array_slice($argv, 1);
if ($files === []) {
    fwrite(STDERR, "report.php <runtime.jsonl>...\n");
    exit(2);
}
$runs = [];
foreach ($files as $file) {
    foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $run = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
        $runs[basename($file, '.jsonl')][$run['rows']][$run['data']][$run['strategy']][] = $run;
    }
}

$median = static function (array $numbers): float {
    sort($numbers);

    return $numbers[intdiv(count($numbers), 2)];
};
$number = static fn (float $ms): string => $ms >= 100 ? number_format($ms, 0, '.', '') : ($ms >= 10 ? number_format($ms, 1) : ($ms >= 1 ? number_format($ms, 2) : ($ms >= 0.01 ? number_format($ms, 3) : number_format($ms, 4))));
$row = static fn (array $cells): string => '| ' . implode(' | ', $cells) . " |\n";
$head = static fn (array $cells): string => $row($cells) . $row(array_map(static fn (int $i): string => $i === 0 ? '---' : '---:', array_keys($cells)));

foreach ($runs as $runtime => $sizes) {
    $first = $sizes[array_key_first($sizes)]['ascii']['S0'];
    echo "## $runtime\n\nPHP {$first[0]['php']}, SQLite {$first[0]['sqlite']}, ", count($first), " rounds. Milliseconds for one execution: median (lowest–highest).\n\n";
    foreach ($sizes as $rows => $kinds) {
        foreach ($kinds as $data => $strategies) {
            echo '### ', number_format($rows), " rows, $data\n\n", $head(['Shape', ...array_keys($strategies)]);
            foreach (array_keys($strategies['S0'][0]['shapes']) as $shape) {
                $cells = [$shape];
                $answers = [];
                foreach ($strategies as $rounds) {
                    $times = array_map(static fn (array $run): float => $run['shapes'][$shape]['ms'], $rounds);
                    $cells[] = $number($median($times)) . ' (' . $number(min($times)) . '–' . $number(max($times)) . ')';
                    $answers[json_encode($rounds[0]['shapes'][$shape]['answer'])] = true;
                }
                if (count($answers) !== 1) {
                    throw new \RuntimeException("The strategies do not answer the same to $shape with $rows rows of $data");
                }
                echo $row($cells);
            }
            echo "\n";
        }
    }
}

// The last runtime: how many times slower than S0, and what the protocol flags.
$runtime = array_key_last($runs);
echo "## Times slower than S0 in $runtime\n\nThe median of a strategy over the median of S0. In bold what the protocol flags: with ASCII data, a common shape (" . implode(', ', COMMON)
    . ") more than 1.5 times slower or with any call of PHP, and any other shape more than 3 times slower.\n\n";
foreach ($runs[$runtime] as $rows => $kinds) {
    foreach ($kinds as $data => $strategies) {
        echo '### ', number_format($rows), " rows, $data\n\n", $head(['Shape', ...array_keys(array_slice($strategies, 1))]);
        foreach (array_keys($strategies['S0'][0]['shapes']) as $shape) {
            $base = $median(array_map(static fn (array $run): float => $run['shapes'][$shape]['ms'], $strategies['S0']));
            $cells = [$shape];
            foreach (array_slice($strategies, 1) as $rounds) {
                $ratio = $median(array_map(static fn (array $run): float => $run['shapes'][$shape]['ms'], $rounds)) / $base;
                $common = in_array($shape, COMMON, true);
                $flag = $data === 'ascii' && ($ratio > ($common ? 1.5 : 3) || ($common && $rounds[0]['shapes'][$shape]['calls'] > 0));
                $cells[] = ($flag ? '**' : '') . ($ratio < 0.01 ? '<0.01' : number_format($ratio, $ratio >= 10 ? 0 : 2)) . ($flag ? '**' : '');
            }
            echo $row($cells);
        }
        echo "\n";
    }
}

// The calls, the plans and the sizes do not change with the runtime or the round.
$any = $runs[array_key_first($runs)];
echo "## Calls of PHP in one execution\n\nA comparator of a collation or a function, counted inside it.\n\n";
foreach ($any as $rows => $kinds) {
    foreach ($kinds as $data => $strategies) {
        echo '### ', number_format($rows), " rows, $data\n\n", $head(['Shape', ...array_keys($strategies)]);
        foreach (array_keys($strategies['S0'][0]['shapes']) as $shape) {
            echo $row([$shape, ...array_map(static fn (array $rounds): string => number_format($rounds[0]['shapes'][$shape]['calls'], fmod($rounds[0]['shapes'][$shape]['calls'], 1.0) === 0.0 ? 0 : 2), array_values($strategies))]);
        }
        echo "\n";
    }
}
echo "## Size of the database in bytes\n\nAfter the load and the two indexes.\n\n", $head(['Rows and data', ...STRATEGIES]);
foreach ($any as $rows => $kinds) {
    foreach ($kinds as $data => $strategies) {
        echo $row([number_format($rows) . " $data", ...array_map(static fn (array $rounds): string => number_format($rounds[0]['bytes']), array_values($strategies))]);
    }
}
$last = $any[array_key_last($any)]['mixed'];
echo "\n## Plans\n\n`EXPLAIN QUERY PLAN` with ", number_format((int) array_key_last($any)), " rows. The strategies that share a plan are on one line.\n\n";
foreach (array_keys($last['S0'][0]['shapes']) as $shape) {
    $plans = [];
    foreach ($last as $strategy => $rounds) {
        if ($rounds[0]['shapes'][$shape]['plan'] !== '') {
            $plans[$rounds[0]['shapes'][$shape]['plan']][] = $strategy;
        }
    }
    if ($plans !== []) {
        echo "- $shape\n";
        foreach ($plans as $plan => $strategies) {
            echo '  - ', implode(', ', $strategies), ": `$plan`\n";
        }
    }
}
