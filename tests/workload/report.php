<?php

declare(strict_types=1);

/**
 * Tells what the statements of some traces have in common:
 *
 *     php tests/workload/report.php moodle=<trace> omeka=<trace> … [--json=<file with every shape>]
 */
require __DIR__ . '/../bootstrap.php';
require __DIR__ . '/lib.php';

$shapes = $totals = $steps = [];
$json = null;
foreach (array_slice($argv, 1) as $argument) {
    [$name, $file] = explode('=', $argument, 2);
    if ($name === '--json') {
        $json = $file;
        continue;
    }
    $statements = [];
    $total = ['statements' => 0, 'ms' => 0.0, 'direct' => 0, 'translated' => 0, 'canned' => 0, 'refused' => 0, 'errors' => 0, 'longest' => 0, 'ms direct' => 0.0, 'ms translated' => 0.0, 'repeated in request' => 0, 'repeated and translated' => 0, 'requests' => 0];
    $inRequest = [];
    foreach (read_trace($file) as $entry) {
        $path = $entry['path'] ?? 'none';
        $shape = shape($entry['sql']);
        $statements[md5($entry['sql'])] = true;
        ++$total['statements'];
        $total['ms'] += $entry['ms'];
        if ($path !== 'none') {
            ++$total[$path];
        }
        if (isset($total['ms ' . $path])) {
            $total['ms ' . $path] += $entry['ms'];
        }
        $total['refused'] += (int) isset($entry['refused']);
        $total['errors'] += (int) isset($entry['error']);
        $total['longest'] = max($total['longest'], strlen($entry['sql']));
        if (isset($inRequest[$entry['request']][$shape])) {
            ++$total['repeated in request'];
            $total['repeated and translated'] += (int) ($path === 'translated');
        }
        $inRequest[$entry['request']][$shape] = true;
        $step = $entry['step'] ?? '-';
        $steps[$name][$step] ??= ['n' => 0, 'ms' => 0.0, 'translated' => 0];
        ++$steps[$name][$step]['n'];
        $steps[$name][$step]['ms'] += $entry['ms'];
        $steps[$name][$step]['translated'] += (int) ($path === 'translated');

        $seen = &$shapes[$shape];
        $seen ??= ['shape' => $shape, 'n' => [], 'ms' => 0.0, 'paths' => [], 'example' => $entry['sql'], 'from' => $entry['from'] ?? [], 'refused' => null, 'error' => null, 'steps' => []];
        $seen['n'][$name] = ($seen['n'][$name] ?? 0) + 1;
        $seen['ms'] += $entry['ms'];
        $seen['paths'][$path] = ($seen['paths'][$path] ?? 0) + 1;
        $seen['refused'] ??= $entry['refused'] ?? null;
        $seen['error'] ??= $entry['error'] ?? null;
        $seen['steps'][$step] = true;
        unset($seen);
    }
    $total['requests'] = count($inRequest);
    $total['unique statements'] = count($statements);
    $totals[$name] = $total;
}

foreach ($totals as $name => $total) {
    $total['unique shapes'] = count(array_filter($shapes, static fn (array $s): bool => isset($s['n'][$name])));
    echo "== $name\n";
    foreach ($total as $key => $value) {
        printf("   %-26s %12s%s\n", $key, is_float($value) ? number_format($value, 1, '.', '') : $value, is_int($value) && in_array($key, ['direct', 'translated', 'canned', 'refused', 'errors', 'repeated in request', 'repeated and translated'], true) ? sprintf('  %.1f %%', 100 * $value / max(1, $total['statements'])) : '');
    }
    foreach ($steps[$name] as $step => $s) {
        printf("   %-50s %7d statements %6d translated %9.1f ms\n", mb_substr($step, 0, 50), $s['n'], $s['translated'], $s['ms']);
    }
}
$print = static function (string $title, array $list, int $limit = 15): void {
    echo "\n== $title\n";
    foreach (array_slice($list, 0, $limit) as $s) {
        printf("%7d× %9.1f ms  %s\n     %s\n", array_sum($s['n']), $s['ms'], json_encode($s['paths']) . ' ' . implode(',', array_keys($s['n'])), mb_substr($s['shape'], 0, 300));
    }
};
$by = static function (callable $key, ?callable $only = null) use ($shapes): array {
    $list = $only === null ? $shapes : array_filter($shapes, $only);
    usort($list, static fn (array $a, array $b): int => $key($b) <=> $key($a));

    return $list;
};
$print('Most frequent', $by(static fn (array $s): int => array_sum($s['n'])));
$print('Most expensive', $by(static fn (array $s): float => $s['ms']));
$print('Most expensive that are translated', $by(static fn (array $s): float => $s['ms'], static fn (array $s): bool => isset($s['paths']['translated']) && !preg_match('~^(CREATE|ALTER|DROP) ~i', $s['shape'])), 25);
$print('Refused by SQLite in the direct attempt', $by(static fn (array $s): int => array_sum($s['n']), static fn (array $s): bool => $s['refused'] !== null));
$print('In more than one application', $by(static fn (array $s): int => count($s['n']) * 1_000_000 + array_sum($s['n']), static fn (array $s): bool => count($s['n']) > 1), 30);
if ($json !== null) {
    file_put_contents($json, json_encode($by(static fn (array $s): float => $s['ms']), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
}
