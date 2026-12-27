<?php

declare(strict_types=1);

// Summarize raw JSON Lines. SQL values are means per batch. Omeka values are individual operations.
$samples = [];
$workflow = [];
while (($line = fgets(STDIN)) !== false) {
    $record = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
    $backend = $record['backend'] === 'server' ? $record['database'] : $record['backend'];
    $phase = $record['phase'] ?? 'sql';
    $source = &$samples[$backend][$phase];
    foreach ($record as $name => $value) {
        if (is_float($value) || is_int($value)) {
            $source[$name][] = $value;
        }
    }
    foreach (['requests_ms', 'us_per_statement'] as $group) {
        foreach ($record[$group] ?? [] as $name => $values) {
            foreach ($values as $value) {
                $source["$group $name"][] = $value;
            }
        }
    }
    if ($phase === 'http') {
        $http = array_sum(array_map('array_sum', $record['requests_ms']));
        $source['all_requests_ms'][] = $http;
        if (isset($workflow[$backend])) {
            $source['workflow_ms'][] = $workflow[$backend] + $http;
            unset($workflow[$backend]);
        }
    } elseif (isset($record['total_ms'])) {
        $workflow[$backend] = ($workflow[$backend] ?? 0) + $record['total_ms'];
    }
    foreach ($record['warm_connection_us'] ?? [] as $value) {
        $source['warm_connection_us'][] = $value;
    }
    unset($source);
}

$median = static function (array $sorted): float {
    $n = count($sorted);

    return ($sorted[intdiv($n - 1, 2)] + $sorted[intdiv($n, 2)]) / 2;
};
echo "backend\tphase\tmetric\tn\tmedian\tp95\tMAD\tstatements/s\n";
foreach ($samples as $backend => $phases) {
    foreach ($phases as $phase => $metrics) {
        foreach ($metrics as $metric => $values) {
            sort($values, SORT_NUMERIC);
            $n = count($values);
            $middle = $median($values);
            $deviations = array_map(static fn ($value) => abs($value - $middle), $values);
            sort($deviations, SORT_NUMERIC);
            $throughput = str_starts_with($metric, 'us_per_statement ') ? round(1e6 / $middle) : '-';
            printf(
                "%s\t%s\t%s\t%d\t%.3f\t%.3f\t%.3f\t%s\n",
                $backend,
                $phase,
                $metric,
                $n,
                $middle,
                $values[(int) ceil(0.95 * $n) - 1],
                $median($deviations),
                $throughput,
            );
        }
    }
}
