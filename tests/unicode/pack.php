<?php

declare(strict_types=1);

/**
 * Writes the tables that the library ships, src/collations/, from the ones of keys/ that weights.php made:
 *
 *     php tests/unicode/pack.php
 *
 * A table of keys/ has every character that is not its own key. A shipped one is smaller, and gives the same key
 * to every text, which tests/CollationsTest.php checks with the digest of digest.php:
 *
 * - It only has what differs from its base, another family that is read first.
 * - It has no syllable of Hangul where the key of all of them is their letters, which is arithmetic.
 * - Its classes are one string of JSON, a key and the characters that have it.
 */

namespace MysqlSqliteBridge\Tests\Unicode;

require_once __DIR__ . '/lib.php';

/** What each family is written from. The order matters: a base comes before the ones that need it. */
const BASES = ['unicode_ci' => null, 'spanish_ci' => 'unicode_ci', 'unicode_520_ci' => 'unicode_ci', '0900_ai_ci' => 'unicode_520_ci', 'general_ci' => null];

/** The letters of a syllable of Hangul, U+AC00 to U+D7A3. */
function letters(int $syllable): string
{
    $index = $syllable - 0xAC00;

    return mb_chr(0x1100 + intdiv($index, 588), 'UTF-8') . mb_chr(0x1161 + intdiv($index % 588, 28), 'UTF-8')
        . ($index % 28 === 0 ? '' : mb_chr(0x11A7 + $index % 28, 'UTF-8'));
}

/** @return array<string, string> The key of each character that is not its own key. */
function keys_of(array $table): array
{
    $keys = [];
    foreach ($table['classes'] as $key => $characters) {
        foreach (mb_str_split($characters, 1, 'UTF-8') as $character) {
            $keys[$character] = (string) $key;
        }
    }

    return $keys;
}

$bytes = 0;
foreach (BASES as $family => $base) {
    $table = require __DIR__ . '/keys/' . $family . '.php';
    $keys = keys_of($table);
    $hangul = true;
    for ($syllable = 0xAC00; $syllable <= 0xD7A3 && $hangul; ++$syllable) {
        $hangul = ($keys[mb_chr($syllable, 'UTF-8')] ?? null) === letters($syllable);
    }
    $before = $base === null ? [] : keys_of(require __DIR__ . '/keys/' . $base . '.php');
    $classes = [];
    foreach ($keys + $before as $character => $_) {
        $character = (string) $character;
        $key = $keys[$character] ?? $character;
        $isSyllable = $hangul && $character >= "\u{AC00}" && $character <= "\u{D7A3}" && strlen($character) === 3;
        if ($key !== ($before[$character] ?? $character) && !$isSyllable && ($table['astral'] === null || strlen($character) < 4)) {
            $classes[$key] = ($classes[$key] ?? '') . $character;
        }
    }
    ksort($classes, SORT_STRING);
    $source = "<?php\n\ndeclare(strict_types=1);\n\n"
        . '// The keys of ' . $table['collation'] . ' in MySQL ' . $table['server'] . ". Written by tests/unicode/pack.php: do not edit.\n\n"
        . 'return [' . implode(', ', array_map(
            static fn (string $name, mixed $value): string => var_export($name, true) . ' => ' . ($value === null ? 'null' : var_export($value, true)),
            ['pad', 'astral', 'hangul', 'base', 'classes'],
            [$table['pad'], $table['astral'], $hangul, $base, json_encode($classes, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)],
        )) . "];\n";
    file_put_contents(__DIR__ . '/../../src/collations/' . $family . '.php', $source);
    $bytes += strlen($source);
    echo str_pad($family, 16), str_pad((string) strlen($source), 8, ' ', STR_PAD_LEFT), ' bytes, ', count($classes), ' classes',
    $base === null ? '' : ' over ' . $base, $hangul ? ', Hangul by arithmetic' : '', "\n";
}
echo str_pad('all', 16), str_pad((string) $bytes, 8, ' ', STR_PAD_LEFT), " bytes\n";
