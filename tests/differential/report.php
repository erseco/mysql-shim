<?php

declare(strict_types=1);

/**
 * Writes BASELINE.md, which tells a reader what baseline.json tells the test.
 */

namespace MysqlSqliteBridge\Tests\Differential;

/**
 * @param array<string, array<int, array<string, array<string, array{is: mixed, unlike: list<string>}>>>> $baseline
 * @param array<string, array{server: string, scenarios: array<string, list<array<string, mixed>>>}>   $recorded
 * @param array<string, array<int, array<string, array<string, array{is: mixed, unlike: list<string>}>>>> $collations What collations.json tells.
 */
function report(array $baseline, array $recorded, array $collations): string
{
    $scenarios = scenarios();
    $gaps = require __DIR__ . '/gaps.php';
    $servers = array_keys(SERVERS);
    $statements = array_sum(array_map(static fn (array $scenario): int => count($scenario['steps']), $scenarios));
    $different = array_sum(array_map('count', $baseline));

    $text = "# How the engine differs from the servers in the scenarios of the Playgrounds\n\n"
        . "`php tests/differential/baseline.php --write` wrote this from `cases/`, `answers/` and the engine. Do not edit it:\n"
        . "`README.md` tells how it is made and what each part of an answer is.\n\n"
        . 'The answers are those of ' . implode(' and ', array_map(static fn (string $server): string => SERVERS[$server] . ' (' . $recorded[$server]['server'] . ')', $servers))
        . '. Of ' . $statements . ' statements in ' . count($scenarios) . ' scenarios, the engine answers ' . $different . ' in another way than at least one of the two, in '
        . count($baseline) . " scenarios. It answers every other one as both do, with and without its direct path.\n\n";

    $text .= "## By reason\n\n| Reason | Scenarios | Told in `docs/known-differences.md` |\n| --- | ---: | --- |\n";
    foreach ($gaps as $gap => $about) {
        $with = count(array_filter($scenarios, static fn (array $scenario, string $name): bool => isset($baseline[$name]) && in_array($gap, $scenario['gaps'], true), ARRAY_FILTER_USE_BOTH));
        $text .= '| <a id="' . $gap . '"></a>' . $about['title'] . ' | ' . $with . ' | ' . ($about['documented'] === null ? 'No' : 'Under "' . $about['documented'] . '"') . " |\n";
    }

    $text .= "\n## Where MySQL and MariaDB do not agree\n\nThe engine can be like one of them at most. Each has its own file in `answers/`.\n\n"
        . '| Scenario | Statement | Part | ' . implode(' | ', SERVERS) . " |\n| --- | --- | --- | --- | --- |\n";
    foreach ($scenarios as $name => $scenario) {
        foreach ($scenario['steps'] as $i => $step) {
            [$first, $second] = [$recorded[$servers[0]]['scenarios'][$name][$i], $recorded[$servers[1]]['scenarios'][$name][$i]];
            foreach (differences($first, $second) as $part) {
                $text .= '| ' . $name . ' | ' . $i . ' ' . code(is_array($step) ? $step[0] : $step, 70) . ' | ' . $part . ' | ' . shown($part, $first) . ' | ' . shown($part, $second) . " |\n";
            }
        }
    }

    $text .= "\n## By scenario\n";
    foreach ($baseline as $name => $steps) {
        $scenario = $scenarios[$name];
        $text .= "\n### " . $name . "\n\n" . $scenario['origin'] . ".\n\nReasons: "
            . implode(', ', array_map(static fn (string $gap): string => '[' . $gap . '](#' . $gap . ')', $scenario['gaps'])) . ".\n\n"
            . '| Statement | Part | ' . implode(' | ', SERVERS) . " | Engine |\n| --- | --- | --- | --- | --- |\n";
        foreach ($steps as $i => $parts) {
            $step = $scenario['steps'][$i];
            foreach ($parts as $part => $paths) {
                $text .= '| ' . $i . ' ' . code(is_array($step) ? $step[0] . ' ← ' . json_encode($step[1], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : $step, 110) . ' | ' . $part;
                foreach ($servers as $server) {
                    $text .= ' | ' . shown($part, $recorded[$server]['scenarios'][$name][$i]);
                }
                $text .= ' | ' . engine($part, $paths) . " |\n";
            }
        }
    }

    $counts = ['like' => 0, 'other' => 0, 'new' => 0];
    $rows = $changed = '';
    foreach ($scenarios as $name => $scenario) {
        [$without, $with] = [$baseline[$name] ?? [], $collations[$name] ?? []];
        $like = count(array_diff_key($without, $with));
        $counts['like'] += $like;
        if ($without + $with !== []) {
            $rows .= '| ' . $name . ' | ' . count($without) . ' | ' . $like . ' | ' . count($with) . " |\n";
        }
        foreach ($with as $i => $parts) {
            if ($parts === ($without[$i] ?? null)) {
                continue;
            }
            ++$counts[isset($without[$i]) ? 'other' : 'new'];
            $step = $scenario['steps'][$i];
            foreach (array_keys($parts + ($without[$i] ?? [])) as $part) {
                $changed .= '| ' . $name . ' | ' . $i . ' ' . code(is_array($step) ? $step[0] : $step, 70) . ' | ' . $part;
                foreach ($servers as $server) {
                    $changed .= ' | ' . shown($part, $recorded[$server]['scenarios'][$name][$i]);
                }
                $changed .= ' | ' . engine($part, $without[$i][$part] ?? null) . ' | ' . engine($part, $parts[$part] ?? null) . " |\n";
            }
        }
    }

    return $text . "\n## With the collations of MySQL\n\n"
        . "`collations.json` tells the same as `baseline.json` for an engine that was opened with the option `mysql_collations`, which gives a text column\n"
        . 'the collation that it has in MySQL. Of the ' . $different . ' statements, it then answers ' . $counts['like'] . ' like both servers, and ' . $counts['other']
        . ' in another way that is not theirs either. It answers ' . $counts['new'] . " in another way than them that it answered like them without the option.\n\n"
        . "| Scenario | Statements that differ | Of them, like the servers with the option | That differ with the option |\n| --- | ---: | ---: | ---: |\n" . $rows
        . "\nThe statements that the option answers in another way, and still not like the servers:\n\n"
        . '| Scenario | Statement | Part | ' . implode(' | ', SERVERS) . " | Engine | Engine with the option |\n| --- | --- | --- | --- | --- | --- | --- |\n" . $changed;
}

/**
 * What the engine gives for a part of an answer, on each of its paths when they are not the same.
 *
 * @param array<string, array{is: mixed, unlike: list<string>}>|null $paths Null when it is what both servers give.
 */
function engine(string $part, ?array $paths): string
{
    $servers = array_keys(SERVERS);

    return $paths === null ? 'As the servers' : implode('<br>', array_map(
        static fn (string $path, array $seen): string => ($path === 'both' ? '' : $path . ': ') . shown($part, $part === 'answer' ? $seen['is'] : [$part => $seen['is']])
            . (count($seen['unlike']) === 1 ? ' (as ' . SERVERS[current(array_diff($servers, $seen['unlike']))] . ')' : ''),
        array_keys($paths),
        $paths,
    ));
}

/** A part of an answer, short enough for a cell. */
function shown(string $part, array $answer): string
{
    if ($part !== 'answer') {
        return code(array_key_exists($part, $answer) ? json_encode($answer[$part], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '—', 150);
    }
    if (isset($answer['error'])) {
        return 'error ' . $answer['error'] . ' (' . $answer['state'] . ')';
    }
    if (isset($answer['rows'])) {
        return code(json_encode($answer['rows'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 150);
    }

    return $answer['affected'] . ' affected, id ' . $answer['id'];
}

function code(string $text, int $length): string
{
    $text = (string) preg_replace('~\s+~', ' ', $text);
    $text = mb_strlen($text) > $length ? mb_substr($text, 0, $length) . '…' : $text;

    return '<code>' . strtr(htmlspecialchars($text, ENT_NOQUOTES), ['|' => '&#124;', '`' => '&#96;', '*' => '&#42;', '_' => '&#95;', '[' => '&#91;', '~' => '&#126;']) . '</code>';
}
