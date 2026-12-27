<?php

declare(strict_types=1);

namespace MysqlShim;

/**
 * Gives SQLite the collations of MySQL when it asks for one, so that "COLLATE utf8mb4_spanish_ci" is valid on both
 * execution paths. Its name may be in the statement, or in the definition of a table.
 *
 * ponytail: apart from Spanish, a collation of a language sorts like utf8mb4_0900_ai_ci. Danish or Swedish have letters
 * after the z: add them to key() when somebody needs them.
 */
final class Collations
{
    private const NAME = '(?:utf8(?:mb[34])?|latin[1257]|ascii|cp125[0167]|ucs2|utf16|utf32)_\w+';

    /** The ones that this library writes. */
    public static function register(\PDO $pdo): void
    {
        self::define($pdo, 'mysql_fold', static fn (string $a, string $b): int => strcmp((string) Accents::fold($a), (string) Accents::fold($b)));
    }

    /** Whether an error of SQLite is that it does not know a collation of MySQL. Now it does. */
    public static function learn(\PDO $pdo, string $error): bool
    {
        if (preg_match('~no such collation sequence: (' . self::NAME . ')~i', $error, $missing) !== 1) {
            return false;
        }
        self::define($pdo, $missing[1], self::comparison(strtolower($missing[1])));

        return true;
    }

    /** @return callable(string, string): int */
    private static function comparison(string $name): callable
    {
        if (str_ends_with($name, '_bin')) {
            return strcmp(...);
        }
        $spanish = preg_match('~_(?:spanish2|es_trad)_~', $name) === 1 ? 2 : (preg_match('~_(?:spanish|es)_~', $name) === 1 ? 1 : 0);
        [$accents, $case] = [preg_match('~_as_c[is]$~', $name) === 1, str_ends_with($name, '_cs')];

        // The letters first. Then the accents, and last the case, with the small letters before the capitals.
        return static fn (string $a, string $b): int => strcmp(self::key($a, $spanish), self::key($b, $spanish))
            ?: ($accents ? strcmp(mb_strtolower($a, 'UTF-8'), mb_strtolower($b, 'UTF-8')) : 0)
            ?: ($case ? strcmp($b, $a) : 0);
    }

    /** @param int $spanish 1 if the ñ is a letter between the n and the o, and 2 if the ch and the ll also are. */
    private static function key(string $text, int $spanish): string
    {
        if ($spanish === 0) {
            return (string) Accents::fold($text);
        }
        $key = implode("n\xff", array_map(static fn (string $part): string => (string) Accents::fold($part), explode('ñ', mb_strtolower($text, 'UTF-8'))));

        return $spanish === 2 ? strtr($key, ['ch' => "c\xff", 'll' => "l\xff"]) : $key;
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
