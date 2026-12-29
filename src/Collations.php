<?php

declare(strict_types=1);

namespace MysqlSqliteBridge;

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

    private const LANGUAGE = '(?:croatian|czech|danish|esperanto|estonian|german2|hungarian|icelandic|latvian|lithuanian|persian|polish'
        . '|roman|romanian|sinhala|slovak|slovenian|spanish2?|swedish|turkish|vietnamese)';

    /**
     * The names that MySQL 8.4 or MariaDB 11.8 have for these character sets. Any other one is an error, as there.
     * The ones of MariaDB that end in _ai_cs, and the ones for Thai, stay unknown.
     */
    private const NAME = '(?:(?:utf8(?:mb[34])?|ucs2|utf16(?:le)?|utf32)_(?:(?:nopad_)?bin|general1400_as_ci'
        . '|(?:general|general_mysql500|tolower|unicode|unicode_520|myanmar|croatian_mysql561|' . self::LANGUAGE . ')_(?:nopad_)?ci'
        . '|uca1400_(?:' . self::LANGUAGE . '_)?(?:nopad_)?(?:a[is]_ci|as_cs))'
        . '|utf8mb4_(?:0900_(?:bin|as_ci|as_cs)|(?:ja|zh)_0900_as_cs|ja_0900_as_cs_ks|(?:(?:bg|bs|cs|da|de_pb|eo|es|es_trad|et|gl|hr|hu|is|la|lt|lv|mn_cyrl'
        . '|nb|nn|pl|ro|ru|sk|sl|sr_latn|sv|tr|vi)_)?0900_(?:ai_ci|as_cs))'
        . '|(?:latin[1257]|ascii|cp125[0167])_(?:nopad_)?bin|(?:latin[127]|ascii|cp125[0167])_general_(?:nopad_)?ci|(?:latin[17]|cp1251)_general_cs'
        . '|latin1_(?:danish|german1|german2|spanish|swedish)_(?:nopad_)?ci|(?:latin2|cp1250)_(?:croatian_(?:nopad_)?ci|czech_cs)|latin2_hungarian_(?:nopad_)?ci'
        . '|latin5_turkish_(?:nopad_)?ci|latin7_estonian_cs|cp1250_polish_(?:nopad_)?ci|cp1251_(?:bulgarian|ukrainian)_(?:nopad_)?ci|cp1257_lithuanian_(?:nopad_)?ci)';

    /** How many texts each collation remembers, and how long they may be. */
    private const REMEMBERED = 10000;
    private const LONGEST = 200;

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
        $tables = $pdo->query("SELECT sql FROM sqlite_master WHERE type = 'table' UNION ALL SELECT sql FROM sqlite_temp_master WHERE type = 'table'");
        while (($sql = $tables->fetchColumn()) !== false) {
            if (preg_match('~\bCOLLATE\b\s*[`"\']?' . self::NAME . '\b~i', $sql) === 1) {
                self::learnNames($pdo, SqlScanner::scan($sql), $known);
            }
        }
    }

    /** @param array<string, true> $known */
    public static function learnNames(\PDO $pdo, ScannedSql $scan, array &$known): void
    {
        if (stripos($scan->skeleton, 'COLLATE') === false) {
            return;
        }
        // Quoted names are literals in the scan. Ignore question marks inside identifiers.
        preg_match_all('~`[^`]*`(*SKIP)(*F)|\?|\bCOLLATE\b\s*(`\w+`|\w+|\?)~i', $scan->skeleton, $matches, PREG_SET_ORDER);
        $literal = 0;
        foreach ($matches as $match) {
            if ($match[0] === '?') {
                ++$literal;
                continue;
            }
            $name = strtolower($match[1] === '?' ? ($scan->literals[$literal++] ?? '') : trim($match[1], '`'));
            if (isset($known[$name]) || preg_match('~^' . self::NAME . '$~D', $name) !== 1) {
                continue;
            }
            // Preserve a comparator already supplied by the caller. PRAGMA collation_list
            // also lists names from reopened tables that have no comparator yet.
            try {
                $pdo->prepare("SELECT 'A' = 'a' COLLATE $name");
                $known[$name] = true;
            } catch (\PDOException $error) {
                self::learn($pdo, $error->getMessage(), $known);
            }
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

        // To sort 10,000 rows, each text is compared more than ten times.
        $keys = [];
        $key = static function (string $text) use ($letters, &$keys): string {
            if (isset($keys[$text])) {
                return $keys[$text];
            }
            $key = self::key($text, $letters);
            if (strlen($text) <= self::LONGEST) {
                if (count($keys) >= self::REMEMBERED) {
                    $keys = [];
                }
                $keys[$text] = $key;
            }

            return $key;
        };

        // The letters first. Then the accents, and last the case, with the small letters before the capitals.
        return static fn (string $a, string $b): int => $a === $b ? 0 : (strcmp($key($a), $key($b))
            ?: ($accents ? strcmp(mb_strtolower($a, 'UTF-8'), mb_strtolower($b, 'UTF-8')) : 0)
            ?: ($case ? strcmp($b, $a) : 0));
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
