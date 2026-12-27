<?php

declare(strict_types=1);

/**
 * Draws docs/performance.svg from the results of bench.mjs:
 *
 *     php tests/workload/chart.php results.json > docs/performance.svg
 *
 * The file has {"title", "note", "names": [library, other], "rows": [{"name", "note", "ms": [library, other]}]}.
 */
$data = json_decode((string) file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR);
$escape = static fn (string $text): string => htmlspecialchars($text, ENT_XML1);
$time = static fn (float $ms): string => $ms < 1000 ? round($ms) . ' ms' : number_format($ms / 1000, 1) . ' s';
$faster = static fn (float $times): string => preg_replace('~\.0$~', '', number_format($times, $times < 9.95 ? 1 : 0));
$most = max(array_map(static fn (array $row): float => max($row['ms']), $data['rows']));
[$left, $right, $top, $step, $thick] = [186, 700, 92, 74, 20];
$height = $top + $step * count($data['rows']) + 34;
$bar = static function (string $class, float $ms, float $y) use ($left, $right, $most, $thick): string {
    $width = max(6.0, ($right - $left) * $ms / $most);

    // Square where it starts, and round where it ends.
    return sprintf('<path class="%s" d="M%d %.1fh%.1fa4 4 0 0 1 4 4v%da4 4 0 0 1-4 4h-%.1fz"/>', $class, $left, $y, $width - 4, $thick - 8, $width - 4);
};
$said = $marks = '';
foreach ($data['rows'] as $i => $row) {
    [$ours, $other] = $row['ms'];
    $y = $top + $i * $step;
    $said .= sprintf('%s: %s %s, %s %s. ', $row['name'], $data['names'][0], $time($ours), $data['names'][1], $time($other));
    $marks .= sprintf('<text class="p r" x="%d" y="%.1f" text-anchor="end">%s</text>', $left - 14, $y + 17, $escape($row['name']))
        . sprintf('<text class="q n" x="%d" y="%.1f" text-anchor="end">%s</text>', $left - 14, $y + 34, $escape($row['note']))
        . $bar('a', $ours, $y) . $bar('b', $other, $y + $thick + 2)
        . sprintf('<text class="p r" x="%.1f" y="%.1f">%s</text>', $left + max(6.0, ($right - $left) * $ours / $most) + 8, $y + 15, $time($ours))
        . sprintf('<text class="q" x="%.1f" y="%.1f">%s</text>', $left + ($right - $left) * $other / $most + 8, $y + $thick + 17, $time($other))
        . sprintf('<text class="p h" x="840" y="%.1f" text-anchor="end">%s×</text>', $y + 27, $faster($other / $ours)) . "\n";
}
echo '<svg xmlns="http://www.w3.org/2000/svg" width="860" height="' . $height . '" viewBox="0 0 860 ' . $height . '" role="img" aria-labelledby="t d"><title id="t">' . $escape($data['title']) . '</title><desc id="d">' . $escape(trim($said)) . '</desc>
<style>
.s{fill:#fff}.p{fill:#191919}.q{fill:#666}.c{stroke:#b9b9b9}.a{fill:#257de0}.b{fill:#8f8f8f}
text{font:13px system-ui,-apple-system,"Segoe UI",sans-serif}.r{font-weight:600}.h{font-size:20px;font-weight:700}.n{font-size:11.5px}.t{font-size:16px;font-weight:600}
@media (prefers-color-scheme:dark){.s{fill:#191919}.p{fill:#efefef}.q{fill:#9c9c9c}.c{stroke:#5a5a5a}.a{fill:#338ced}.b{fill:#6f6f6f}}
</style>
<rect class="s" width="860" height="' . $height . '" rx="8"/>
<text class="p t" x="20" y="30">' . $escape($data['title']) . '</text>
<rect class="a" x="20" y="49" width="12" height="12" rx="3"/><text class="p" x="39" y="60">' . $escape($data['names'][0]) . '</text>
<rect class="b" x="' . (56 + 7.4 * strlen($data['names'][0])) . '" y="49" width="12" height="12" rx="3"/><text class="p" x="' . (75 + 7.4 * strlen($data['names'][0])) . '" y="60">' . $escape($data['names'][1]) . '</text>
<text class="q n" x="840" y="60" text-anchor="end">Times faster</text>
<line class="c" x1="' . $left . '" x2="' . $left . '" y1="' . ($top - 8) . '" y2="' . ($height - 46) . '"/>
' . $marks . '<text class="q n" x="20" y="' . ($height - 16) . '">' . $escape($data['note']) . "</text>\n</svg>\n";
