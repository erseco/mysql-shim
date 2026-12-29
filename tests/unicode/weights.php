<?php

declare(strict_types=1);

/**
 * Writes keys/<family>.php from what a real server gives as WEIGHT_STRING() for every code point: the texts
 * that a collation takes for the same one get the same key. It does not use mbstring's case map, so a key does
 * not change with the version of PHP.
 *
 *     php tests/unicode/weights.php 'mysql:host=127.0.0.1;port=33984' root x [family…]
 *
 * It creates and drops the database bridge_unicode, and needs pdo_mysql. The tables in keys/ are the ones of
 * MySQL 8.4.13. With --compare it writes nothing and tells how many code points get another key than in keys/,
 * which is how MariaDB was compared.
 */

namespace MysqlSqliteBridge\Tests\Unicode;

require __DIR__ . '/lib.php';

$arguments = array_values(array_filter($argv, static fn (string $a): bool => $a !== '--compare'));
$compare = count($arguments) !== count($argv);
[, $dsn, $user, $password] = $arguments + [1 => '', 'root', ''];
$families = array_slice($arguments, 4) ?: array_keys(FAMILIES);

ini_set('memory_limit', '2G');
$server = new \PDO($dsn . ';charset=utf8mb4', $user, $password, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
$server->exec('DROP DATABASE IF EXISTS bridge_unicode');
$server->exec('CREATE DATABASE bridge_unicode CHARACTER SET utf8mb4 COLLATE utf8mb4_bin');
$server->exec('USE bridge_unicode');
$server->exec('CREATE TABLE points (n INT PRIMARY KEY, c VARCHAR(1) NOT NULL)');
// Every code point but the surrogates, which are not characters.
for ($from = 0; $from < 0x110000; $from += 0x2000) {
    $rows = [];
    for ($n = $from; $n < $from + 0x2000; ++$n) {
        if ($n < 0xD800 || $n > 0xDFFF) {
            $rows[] = sprintf("(%d, CONVERT(x'%08X' USING utf32))", $n, $n);
        }
    }
    if ($rows !== []) {
        $server->exec('INSERT INTO points VALUES ' . implode(',', $rows));
    }
}
$version = (string) $server->query('SELECT VERSION()')->fetchColumn();

foreach ($families as $family) {
    $collation = FAMILIES[$family]['collation'];
    // A letter after it, so that a space at the end is not taken for padding.
    $suffix = (string) $server->query("SELECT HEX(WEIGHT_STRING('x' COLLATE $collation))")->fetchColumn();
    $weights = [];
    foreach ($server->query("SELECT n, HEX(WEIGHT_STRING(CONCAT(c, 'x') COLLATE $collation)) FROM points ORDER BY n", \PDO::FETCH_NUM) as [$n, $hex]) {
        if (!str_ends_with($hex, $suffix)) {
            throw new \RuntimeException(sprintf('U+%04X and the letter after it have weights of their own in %s', $n, $collation));
        }
        $weights[(int) $n] = substr($hex, 0, -strlen($suffix));
    }

    // In how many characters each weight is, and which character is that weight and nothing else.
    $times = $alone = [];
    foreach ($weights as $n => $hex) {
        foreach (array_unique(units($hex)) as $unit) {
            $times[$unit] = ($times[$unit] ?? 0) + 1;
        }
        if (count(units($hex)) === 1) {
            $alone[$hex] ??= $n;
        }
    }
    // The text that stands for a weight: its first character, and the small letter when that is a capital.
    $tokens = 0;
    $canonical = static function (string $unit) use ($alone, &$tokens): string {
        if (!isset($alone[$unit])) {
            // No character is this weight alone.
            ++$tokens;

            return TOKEN . strtolower($unit);
        }
        $n = $alone[$unit];

        return mb_chr($n >= 0x41 && $n <= 0x5A ? $n + 0x20 : $n, 'UTF-8');
    };

    $classes = [];
    $astral = [];
    foreach ($weights as $n => $hex) {
        $units = units($hex);
        // A weight that no other character has: a text with it has this character, which stays as it is.
        $key = array_filter($units, static fn (string $unit): bool => $times[$unit] === 1) !== []
            ? mb_chr($n, 'UTF-8')
            : implode('', array_map($canonical, $units));
        if ($n >= 0x20 && $n <= 0x7E && $key !== strtolower(chr($n))) {
            throw new \RuntimeException(sprintf('U+%04X is not only its lower case in %s, as the ASCII path of lib.php takes it to be', $n, $collation));
        }
        if ($n >= 0x10000) {
            $astral[$key] = ($astral[$key] ?? 0) + 1;
        }
        if ($key !== mb_chr($n, 'UTF-8') && !($n >= 0x41 && $n <= 0x5A)) {
            $classes[$key][] = $n;
        }
    }
    if ($tokens > 0 && $weights[ord(TOKEN)] !== '') {
        throw new \RuntimeException('The character that starts a token has a weight in ' . $collation);
    }
    // utf8mb4_unicode_ci and utf8mb4_general_ci have one weight for all that is outside the first plane.
    $same = count($astral) === 1 && array_sum($astral) === 0x100000 ? (string) array_key_first($astral) : null;
    $table = ['collation' => $collation, 'server' => $version, 'pad' => FAMILIES[$family]['pad'], 'astral' => $same, 'classes' => []];
    foreach ($classes as $key => $points) {
        $points = $same === null ? $points : array_filter($points, static fn (int $n): bool => $n < 0x10000);
        if ($points !== []) {
            $table['classes'][(string) $key] = implode('', array_map(static fn (int $n): string => mb_chr($n, 'UTF-8'), $points));
        }
    }

    if ($compare) {
        $known = require __DIR__ . '/keys/' . $family . '.php';
        $before = sources($known);
        $now = sources($table);
        $differ = array_keys(array_diff_assoc($now, $before) + array_diff_assoc($before, $now));
        printf(
            "%s on %s: %d code points with another key than in keys/, astral %s; first ones: %s\n",
            $collation,
            $version,
            count($differ),
            json_encode([$known['astral'], $same]),
            implode(' ', array_map(static fn (int|string $c): string => sprintf('U+%04X', mb_ord((string) $c, 'UTF-8')), array_slice($differ, 0, 12))),
        );
        continue;
    }
    $classes = '';
    foreach ($table['classes'] as $key => $characters) {
        $classes .= '        ' . var_export($key, true) . ' => ' . var_export($characters, true) . ",\n";
    }
    $php = "<?php\n\ndeclare(strict_types=1);\n\n// Written by weights.php from $collation of MySQL $version. Do not edit.\nreturn [\n    'collation' => '$collation',\n    'server' => '$version',\n"
        . '    \'pad\' => ' . ($table['pad'] ? 'true' : 'false') . ",\n    'astral' => " . ($same === null ? 'null' : var_export($same, true)) . ",\n    'classes' => [\n$classes    ],\n];\n";
    file_put_contents(__DIR__ . '/keys/' . $family . '.php', $php);
    printf(
        "%s: %d code points in %d classes, %d bytes (%d gzip), %d tokens, astral %s\n",
        $collation,
        count(sources($table)),
        count($table['classes']),
        strlen($php),
        strlen((string) gzencode($php, 9)),
        count(array_filter(array_keys($table['classes']), static fn (int|string $key): bool => str_contains((string) $key, TOKEN))),
        json_encode($same),
    );
}
$server->exec('DROP DATABASE bridge_unicode');

/**
 * @param array{classes: array<int|string, string>} $table
 *
 * @return array<int|string, string> The key of each character that has another one than itself.
 */
function sources(array $table): array
{
    $sources = [];
    foreach ($table['classes'] as $key => $characters) {
        $sources += array_fill_keys(mb_str_split($characters, 1, 'UTF-8'), (string) $key);
    }

    return $sources;
}

/**
 * The weights of a character, each of 16 bits. A character that the tables of the collation do not have gets two
 * that go together and tell which one it is; they count as one, which only that character has.
 *
 * @return list<string> In hexadecimal.
 */
function units(string $hex): array
{
    $units = [];
    for ($i = 0; $i < strlen($hex); $i += strlen($unit)) {
        $unit = substr($hex, $i, 4);
        if (str_starts_with($unit, 'FB')) {
            $unit = substr($hex, $i, 8);
        }
        $units[] = $unit;
    }

    return $units;
}
