<?php

declare(strict_types=1);

namespace MysqlShim;

/**
 * Gives SQLite the collations of MySQL, so that "COLLATE utf8mb4_bin" is valid on both execution paths: the common ones
 * at once, and any other when SQLite asks for it, for a statement or for the definition of a table.
 *
 * ponytail: a collation of a language that is not in LETTERS sorts like utf8mb4_0900_ai_ci. Add its letters there.
 */
final class Collations
{
    private const COMMON = [
        'utf8mb4_bin', 'utf8mb3_bin', 'utf8_bin', 'latin1_bin', 'ascii_bin',
        'utf8mb4_unicode_ci', 'utf8mb4_general_ci', 'utf8mb4_0900_ai_ci', 'utf8mb4_unicode_520_ci',
        'utf8mb3_unicode_ci', 'utf8mb3_general_ci', 'utf8_unicode_ci', 'utf8_general_ci',
        'latin1_swedish_ci', 'latin1_general_ci', 'ascii_general_ci',
    ];

    /** MySQL has utf8mb4_ja_0900_as_cs_ks for Japanese. The ones of MariaDB that end in _ai_cs stay unknown. */
    private const NAME = '(?:utf8(?:mb[34])?|latin[1257]|ascii|cp125[0167]|ucs2|utf16|utf32)_(?!\w*_ai_cs$)(?:\w+_)?(?:bin|ci|cs(?:_ks)?)';

    /** After every other letter that follows the one before it. */
    private const LAST = "\u{10FFFF}";

    /** The letters of a language that are not another one with an accent, by the name of its collations. */
    private const LETTERS = [
        '~_(?:spanish2|es_trad)_~' => ['ñ' => 'n' . self::LAST, 'ch' => 'c' . self::LAST, 'll' => 'l' . self::LAST],
        '~_(?:spanish|es)_~' => ['ñ' => 'n' . self::LAST],
        '~_(?:swedish|sv)_~' => ['å' => 'z' . self::LAST . '1', 'ä' => 'z' . self::LAST . '2', 'æ' => 'z' . self::LAST . '2', 'ö' => 'z' . self::LAST . '3', 'ø' => 'z' . self::LAST . '3', 'ü' => 'y'],
        '~_(?:danish|da)_~' => ['ä' => 'z' . self::LAST . '1', 'æ' => 'z' . self::LAST . '1', 'ö' => 'z' . self::LAST . '2', 'ø' => 'z' . self::LAST . '2', 'å' => 'z' . self::LAST . '3', 'ü' => 'y'],
    ];

    public static function register(\PDO $pdo): void
    {
        foreach (self::COMMON as $name) {
            self::define($pdo, $name, self::comparison($name));
        }
        // The one that this library writes.
        self::define($pdo, 'mysql_fold', static fn (string $a, string $b): int => strcmp((string) Accents::fold($a), (string) Accents::fold($b)));
    }

    /**
     * Whether an error of SQLite is that it does not know a collation of MySQL. Now it does.
     *
     * @param array<string, true> $known The ones that the connection has learned.
     */
    public static function learn(\PDO $pdo, string $error, array &$known): bool
    {
        // An error may also have a text of the user inside.
        if (preg_match('~no such collation sequence: (' . self::NAME . ')$~Di', $error, $missing) !== 1 || isset($known[strtolower($missing[1])])) {
            return false;
        }
        $known[$name = strtolower($missing[1])] = true;
        self::define($pdo, $name, self::comparison($name));

        return true;
    }

    /**
     * The ones in the definitions of the tables, for a statement that cannot start again.
     *
     * @param array<string, true> $known
     */
    public static function learnAll(\PDO $pdo, array &$known): void
    {
        $tables = $pdo->query("SELECT sql FROM sqlite_master WHERE type = 'table' UNION ALL SELECT sql FROM sqlite_temp_master WHERE type = 'table'")->fetchAll(\PDO::FETCH_COLUMN);
        preg_match_all('~\bCOLLATE\s+[`"\']?(\w+)~i', implode("\n", $tables), $names);
        foreach (array_unique($names[1]) as $name) {
            self::learn($pdo, 'no such collation sequence: ' . $name, $known);
        }
    }

    /** @return callable(string, string): int */
    private static function comparison(string $name): callable
    {
        if (str_ends_with($name, '_bin')) {
            return strcmp(...);
        }
        $letters = self::letters($name);
        $case = preg_match('~_cs(?:_ks)?$~D', $name) === 1;
        $accents = $case || self::mindsAccents($name);

        // The letters first. Then the accents, and last the case, with the small letters before the capitals.
        return static fn (string $a, string $b): int => strcmp(self::key($a, $letters), self::key($b, $letters))
            ?: ($accents ? strcmp(mb_strtolower($a, 'UTF-8'), mb_strtolower($b, 'UTF-8')) : 0)
            ?: ($case ? strcmp($b, $a) : 0);
    }

    /** Whether a collation that does not mind the case tells "a" from "á". This one of latin1 does not say it. */
    public static function mindsAccents(string $name): bool
    {
        return preg_match('~_as_ci$|^latin1_general_ci$~Di', $name) === 1;
    }

    /** Whether "a", "á" and the letters of the language are sorted as Accents::fold() does. */
    public static function isFolded(string $name): bool
    {
        return str_ends_with(strtolower($name), '_ci') && !self::mindsAccents($name) && self::letters(strtolower($name)) === [];
    }

    /** @return array<string, string> */
    private static function letters(string $name): array
    {
        foreach (self::LETTERS as $pattern => $letters) {
            if (preg_match($pattern, $name) === 1) {
                return $letters;
            }
        }

        return [];
    }

    /** @param array<string, string> $letters */
    private static function key(string $text, array $letters): string
    {
        return (string) Accents::fold($letters === [] ? $text : strtr(mb_strtolower($text, 'UTF-8'), $letters));
    }

    public static function compareIgnoringCase(string $a, string $b): int
    {
        return strcmp(mb_strtolower($a, 'UTF-8'), mb_strtolower($b, 'UTF-8'));
    }

    /** PHP 8.4 moved the method to a class of its own, and 8.5 deprecates the old one. */
    private static function define(\PDO $pdo, string $name, callable $compare): void
    {
        if ($pdo instanceof \Pdo\Sqlite) {
            $pdo->createCollation($name, $compare);
        } else {
            $pdo->sqliteCreateCollation($name, $compare);
        }
    }
}
