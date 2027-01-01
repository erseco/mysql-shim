<?php

declare(strict_types=1);

namespace MysqlSqliteBridge;

/**
 * Gives SQLite the collations of MySQL, so that "COLLATE utf8mb4_bin" is valid on both execution paths: the common ones
 * at once, and any other when SQLite asks for it, for a statement or for the definition of a table.
 *
 * A text column can also have a collation with a name of this library, "mysql_unicode_ci", which compares the keys
 * that a table of collations/ gives to two texts. The tables come from WEIGHT_STRING() of MySQL 8.4, so the answer is
 * the one of MySQL and the same in every PHP. See docs/adr/0006-give-text-columns-their-collation-on-request.md.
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

    /** What the comparators of collations/ call that a PHP may not have. */
    private const NEEDED = ['mb_str_split', 'mb_ord', 'mb_chr'];

    /** The collations of MySQL that have a table of keys in collations/, and the family that each one is there. */
    private const FAMILIES = [
        'utf8mb4_unicode_ci' => 'unicode_ci', 'utf8mb4_unicode_520_ci' => 'unicode_520_ci', 'utf8mb4_general_ci' => 'general_ci',
        'utf8mb4_spanish_ci' => 'spanish_ci', 'utf8mb4_0900_ai_ci' => '0900_ai_ci',
    ];

    /** MySQL collation numbers can travel in a cached statement without adding string literals. */
    private const ORDER = [45 => 'utf8mb4_general_ci', 224 => 'utf8mb4_unicode_ci', 231 => 'utf8mb4_spanish_ci', 246 => 'utf8mb4_unicode_520_ci', 255 => 'utf8mb4_0900_ai_ci'];

    /** @var array<int, \Closure(string): string> */
    private static array $orderKeys = [];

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

    /** @var \WeakMap<\PDO, true>|null The connections that asked for the collations of MySQL in the tables they create. */
    private static ?\WeakMap $asked = null;

    /** While a table is written again: what its text columns get, whatever the connection asked. */
    private static ?bool $forced = null;

    /** @var \WeakMap<\PDO, true>|null The connections that have the comparators of collations/: see give(). */
    private static ?\WeakMap $given = null;

    /** Whether this PHP has what they call. */
    private static ?bool $usable = null;

    /**
     * @var array<string, array{base: string|null, classes: string, pad: bool, astral: string|null, hangul: bool}> The
     *                                                                         file of each family, read once.
     */
    private static array $files = [];

    /** @var array<string, array{array<string, string>, bool, string|null, bool}> The table of each family, made once. */
    private static array $tables = [];

    /**
     * @var array<string, array{array<string, string>, bool, bool}> What the name of a collation says, read once: every
     *                                                             connection registers the same names.
     */
    private static array $named = [];

    /**
     * The session variables set by SET NAMES. The bridge only exchanges UTF-8 bytes.
     *
     * @return array<string, string>
     */
    public static function connection(string $charset, ?string $collation, int $version): array
    {
        $charset = match (strtolower($charset)) {
            'default', 'utf8mb4' => 'utf8mb4',
            'utf8', 'utf8mb3' => $version >= 80000 ? 'utf8mb3' : 'utf8',
            default => null,
        };
        if ($charset === null) {
            return [];
        }
        $collation = strtolower($collation ?? ($charset === 'utf8mb4' && $version >= 80000 ? 'utf8mb4_0900_ai_ci' : $charset . '_general_ci'));
        if ($collation === 'default') {
            throw new QueryException('Syntax error near COLLATE DEFAULT', '42000', 1064);
        }
        if (preg_match('~^' . self::NAME . '$~D', $collation) !== 1) {
            throw new QueryException("Unknown collation: '$collation'", 'HY000', 1273);
        }
        if ($charset === 'utf8mb3' && str_starts_with($collation, 'utf8_')) {
            $collation = 'utf8mb3_' . substr($collation, 5);
        }
        if (!str_starts_with($collation, $charset . '_')) {
            throw new QueryException("COLLATION '$collation' is not valid for CHARACTER SET '$charset'", '42000', 1253);
        }

        return ['character_set_client' => $charset, 'character_set_connection' => $charset, 'character_set_results' => $charset, 'collation_connection' => $collation];
    }

    /**
     * @param bool $mysql Whether the tables that this connection creates get the collations of MySQL: see mysql().
     *                    A collation that a statement names is then the one of MySQL too: see comparison().
     *
     * @throws QueryException When the connection asks for the collations of MySQL and they cannot compare.
     */
    public static function register(\PDO $pdo, bool $mysql = false): void
    {
        if ($mysql) {
            if (!self::give($pdo)) {
                throw new QueryException('The collations of MySQL need the mbstring extension of PHP', 'HY000', 2019);
            }
            // Now, when it harms nothing to fail. A comparator asks nothing of the disk afterwards.
            array_map(self::file(...), self::FAMILIES);
            self::$asked ??= new \WeakMap();
            self::$asked[$pdo] = true;
        }
        foreach (self::COMMON as $name) {
            self::define($pdo, $name, self::comparison($name, $mysql));
        }
        // GROUP BY can build one key per row instead of comparing pairs in PHP during a sort.
        Functions::define($pdo, 'mysql_group_key', static function (mixed $value, int $id): mixed {
            static $keys = [];
            if (!is_string($value) || !isset(self::ORDER[$id])) {
                return $value;
            }
            $key = $keys[$id] ??= self::remembered(self::keyOf(self::FAMILIES[self::ORDER[$id]]));

            return $key($value);
        }, 2);
        // Range comparisons and MIN/MAX must return the original text, not its sorting key.
        foreach (array_keys(self::ORDER) as $id) {
            $key = self::remembered(static fn (string $text): string => self::sortKey($text, $id));
            self::define($pdo, 'mysql_order_' . $id, static function (string $a, string $b) use ($id, $key): int {
                if (\preg_match('~[^\x20-\x7e]~', $a . $b) !== 1) {
                    return $id === 255 ? strcasecmp($a, $b) : strcasecmp(rtrim($a, ' '), rtrim($b, ' '));
                }

                return strcmp($key($a), $key($b));
            });
        }
        // The one that this library writes.
        self::define($pdo, 'mysql_fold', static fn (string $a, string $b): int => strcmp((string) Accents::fold($a), (string) Accents::fold($b)));
    }

    /**
     * Gives a connection the comparators of the "mysql_" collations of the columns, once. Any file may have such a
     * column, and few have one. So a connection without the option gets them when SQLite asks for one, which it does
     * before it runs the statement: see learn(). What it runs without them compares with none.
     *
     * @return bool False for a PHP that cannot run them. SQLite then says that it does not know the collation.
     */
    public static function give(\PDO $pdo): bool
    {
        if (self::usable() && !self::areGiven($pdo)) {
            self::$given ??= new \WeakMap();
            self::$given[$pdo] = true;
            foreach (self::FAMILIES as $family) {
                self::define($pdo, 'mysql_' . $family, self::exact($family));
            }
        }

        return self::usable();
    }

    private static function usable(): bool
    {
        return self::$usable ??= array_filter(self::NEEDED, function_exists(...)) === self::NEEDED;
    }

    /** Whether a statement of this connection may compare with one of them. */
    public static function areGiven(\PDO $pdo): bool
    {
        return isset(self::$given[$pdo]);
    }

    /**
     * What the translator writes after the type of a text column, for its collation in MySQL, which the translator
     * gives in lower case.
     *
     * Release 0.3.0 writes NOCASE, or BINARY for a "_bin" collation. With the collations of MySQL, a collation that
     * has a table of keys is "mysql_" and its family, and a "_bin" one that pads is RTRIM of SQLite.
     *
     * @param bool $mysql What mysql() says of the table.
     */
    public static function column(bool $mysql, string $collation): string
    {
        return match (true) {
            $mysql && isset(self::FAMILIES[$collation]) => ' COLLATE mysql_' . self::FAMILIES[$collation],
            $mysql && self::pads($collation) => ' COLLATE RTRIM',
            str_ends_with($collation, '_bin') => ' COLLATE BINARY',
            default => ' COLLATE NOCASE',
        };
    }

    /**
     * Whether the text columns of a table that is about to be written get the collations of MySQL. A table that
     * exists stays as it is when it is altered, so that only Engine::migrateCollations() changes how its texts
     * compare. A new one is what the connection asked for, and needs no look at the file.
     *
     * A table is known by its columns, and only by the ones that the two kinds write in another way: a text with a
     * collation that has a table of keys, or with a "_bin" one that pads. A date, JSON, or a text of any other
     * collation is NOCASE or BINARY in both, and tells nothing. A table without a column that tells is what the
     * connection asked for, as a new one.
     *
     * @param string|null                                  $table    The table that is written again, or null for a new one.
     * @param (\Closure(): array<string, string|null>)|null $declared The collation that MySQL has for each column, by its
     *                                                               name, as they were when the table was last written.
     *                                                               It is only asked when the answer depends on it.
     */
    public static function mysql(\PDO $pdo, bool $temporary, ?string $table = null, ?\Closure $declared = null): bool
    {
        if (self::$forced !== null) {
            return self::$forced;
        }
        $asked = isset(self::$asked[$pdo]);
        $written = $table === null ? [] : self::columns($pdo, $table, $temporary);
        if (array_diff($written, ['NOCASE', 'BINARY']) !== []) {
            return true;
        }
        // Without the option the answer is the same for a table of the release and for one that tells nothing.
        foreach ($asked && $written !== [] && $declared !== null ? $declared() : [] as $column => $collation) {
            if (isset($written[$column]) && self::column(true, (string) $collation) !== self::column(false, (string) $collation)) {
                return false;
            }
        }

        return $asked;
    }

    /** At equal coercibility a binary collation wins within its charset, and Unicode wins over latin1. */
    public static function preferred(string $a, string $b): ?string
    {
        $left = strstr($a, '_', true);
        $right = strstr($b, '_', true);
        if ($left === $right) {
            $binary = str_ends_with($a, '_bin');

            return $binary === str_ends_with($b, '_bin') ? null : ($binary ? $a : $b);
        }
        if ($left === 'utf8mb4' && in_array($right, ['latin1', 'ascii'], true)) {
            return $a;
        }

        return $right === 'utf8mb4' && in_array($left, ['latin1', 'ascii'], true) ? $b : null;
    }

    /** A COLLATE in an expression does not change the order of a stored index or an existing CHECK. */
    public static function expression(string $name): ?string
    {
        $name = strtolower($name);
        if (isset(self::FAMILIES[$name]) && self::usable()) {
            return 'mysql_' . self::FAMILIES[$name];
        }

        return self::pads($name) && preg_match('~^' . self::NAME . '$~D', $name) === 1 ? 'RTRIM' : null;
    }

    /** Whether a "_bin" collation takes "a " for "a". The ones of MySQL do, but utf8mb4_0900_bin; MariaDB says "nopad". */
    private static function pads(string $collation): bool
    {
        return preg_match('~^(?!.*_(?:0900|nopad)_)\w+_bin$~D', $collation) === 1;
    }

    /**
     * Whether a table has a column that only the collations of MySQL write. For a table that is written again with
     * the columns that it has, this is all there is to keep: any other column is the same text in both kinds.
     */
    public static function isMysql(\PDO $pdo, string $table, bool $temporary = false): bool
    {
        return array_diff(self::columns($pdo, $table, $temporary), ['NOCASE', 'BINARY']) !== [];
    }

    /**
     * The collation that each text column of a table has in SQLite, by the name of the column as the translator wrote
     * it, which is the one of information_schema. It is in the definition that SQLite keeps.
     *
     * @return array<string, string>
     */
    public static function columns(\PDO $pdo, string $table, bool $temporary = false): array
    {
        $definition = $pdo->query('SELECT sql FROM ' . ($temporary ? 'sqlite_temp_master' : 'sqlite_master') . " WHERE type = 'table' AND name = " . $pdo->quote($table) . ' COLLATE NOCASE')->fetchColumn();
        preg_match_all('~^\s*([`"])((?:(?!\1).|\1\1)+)\1\s+TEXT\s+COLLATE\s+(\w+)~m', (string) $definition, $columns, PREG_SET_ORDER);
        $collations = [];
        // A name has the quote that is around it twice.
        foreach ($columns as [, $quote, $name, $collation]) {
            $collations[str_replace($quote . $quote, $quote, $name)] = $collation;
        }

        return $collations;
    }

    /**
     * Runs $work with the text columns of every table it creates written one way, whatever the connection asked and
     * whatever the table was: see mysql(). Null changes nothing.
     *
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    public static function writing(?bool $mysql, callable $work): mixed
    {
        [$before, self::$forced] = [self::$forced, $mysql ?? self::$forced];
        try {
            return $work();
        } finally {
            self::$forced = $before;
        }
    }

    public static function orderId(?string $name): ?int
    {
        $id = array_search(strtolower($name ?? ''), self::ORDER, true);

        return $id !== false && self::usable() ? $id : null;
    }

    /** Equality keys have arbitrary representatives. Put distinct Latin letters just after their base letter. */
    public static function sortKey(mixed $value, int $id = 255): mixed
    {
        if (!\is_string($value)) {
            return $value;
        }
        // The Unicode families ignore several control characters, including NUL.
        if (\preg_match('~[^\x20-\x7e]~', $value) !== 1) {
            return $id === 255 ? \strtolower($value) : \strtolower(\rtrim($value, ' ')) . ' ';
        }
        if (!isset(self::ORDER[$id])) {
            return $value;
        }
        $key = self::$orderKeys[$id] ??= self::keyOf(self::FAMILIES[self::ORDER[$id]]);
        $text = $key($value);

        if ($id !== 255) {
            // The final space stands for all padding. A control and the spaces before it must sort below it.
            $text = preg_replace_callback('~(?<! ) *+[\x00-\x1f]~', static fn (array $m): string
                => str_repeat("\x1f ", strlen($m[0]) - 1) . "\x1f" . $m[0][-1], $text) . ' ';
        }

        return $id === 45 || preg_match('~[\x80-\xff]~', $text) !== 1 ? $text : strtr($text, [
            'Æ' => 'a' . self::LAST, 'Đ' => 'd' . self::LAST, 'Ð' => 'd' . self::LAST . self::LAST,
            'Ƒ' => 'f' . self::LAST, 'Ħ' => 'h' . self::LAST, 'ı' => 'i' . self::LAST, 'Ł' => 'l' . self::LAST,
            'Ñ' => 'n' . self::LAST, 'Ŋ' => 'n' . self::LAST . self::LAST, 'Ø' => 'o' . self::LAST, 'Ŧ' => 't' . self::LAST,
        ]);
    }

    /** LIKE compares one character at a time, even when a collation takes a ligature for two letters. */
    public static function patternKey(mixed $value, int $id): mixed
    {
        if (!is_string($value) || !isset(self::ORDER[$id])) {
            return $value;
        }
        $text = \strtolower($value);
        if (\preg_match('~[\x80-\xff]~', $text) !== 1) {
            return $text;
        }
        static $replace = [];
        if (!isset($replace[$id])) {
            [$keys] = self::table(self::FAMILIES[self::ORDER[$id]]);
            $replace[$id] = static function (array $match) use ($keys): string {
                static $letters = [];
                $character = $match[0];
                if (!isset($keys[$character])) {
                    return $character;
                }
                // Cache only letters in the table. Wildcards and expansions would change what "_" matches.
                $key = $keys[$character];
                return $letters[$character] ??= \mb_strlen($key, 'UTF-8') === 1 && !\str_contains('%_\\', $key)
                    ? $key : \mb_strtolower($character, 'UTF-8');
            };
        }
        if ($id === 45) {
            // Only general_ci groups supplementary characters for LIKE.
            $text = (string) \preg_replace('~[\xF0-\xF4][\x80-\xBF]{3}~', "\u{fffd}", $text);
        }

        return \preg_replace_callback('~[\xC2-\xF4][\x80-\xBF]{1,3}~', $replace[$id], $text);
    }

    /** FIND_IN_SET counts trailing spaces even with a PAD SPACE collation. */
    public static function listKey(string $name): ?\Closure
    {
        $family = self::FAMILIES[strtolower($name)] ?? null;

        return $family !== null && self::usable() ? self::keyOf($family, false) : null;
    }

    /**
     * The key of a text for a family of collations/: two texts are one for the collation when their keys are the same
     * bytes. A key is made one character at a time.
     *
     * @return \Closure(string): string
     */
    public static function keyOf(string $family, bool $usePadding = true): \Closure
    {
        [$keys, $pad, $astral, $hangul] = self::table($family);
        $pad = $pad && $usePadding;
        // One call for each character that is not printable ASCII: strtr() with the whole table reads all of it every time.
        $replace = static function (array $match) use ($keys, $astral, $hangul): string {
            $character = $match[0];
            if ($astral !== null && strlen($character) === 4) {
                return $astral;
            }
            if ($hangul && strlen($character) === 3 && $character >= "\u{AC00}" && $character <= "\u{D7A3}") {
                // The key of a syllable is its letters.
                $syllable = mb_ord($character, 'UTF-8') - 0xAC00;

                return mb_chr(0x1100 + intdiv($syllable, 588), 'UTF-8') . mb_chr(0x1161 + intdiv($syllable % 588, 28), 'UTF-8')
                    . ($syllable % 28 === 0 ? '' : mb_chr(0x11A7 + $syllable % 28, 'UTF-8'));
            }

            return $keys[$character] ?? $character;
        };

        return static function (string $text) use ($pad, $replace): string {
            if (preg_match('#[^\x20-\x7e]#', $text) === 1) {
                $text = (string) preg_replace_callback('#[\xC2-\xF4][\x80-\xBF]{1,3}|[\x00-\x1F\x7F]#', $replace, $text);
            }
            // Not strtolower(), which read the locale until PHP 8.2.
            $text = strtr($text, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz');

            return $pad ? rtrim($text, ' ') : $text;
        };
    }

    /**
     * A table of collations/: the key of each character that is not its own key, whether the spaces at the end of a
     * text count for nothing, the key of every character outside the first plane if they share one, and whether the
     * key of a syllable of Hangul is its letters. A table may only have what differs from another one, its base.
     *
     * @return array{array<string, string>, bool, string|null, bool}
     */
    private static function table(string $family): array
    {
        if (!isset(self::$tables[$family])) {
            $table = self::file($family);
            $keys = $table['base'] === null ? [] : self::table($table['base'])[0];
            foreach (json_decode($table['classes'], true) ?? throw self::unreadable($family) as $key => $characters) {
                foreach (mb_str_split($characters, 1, 'UTF-8') as $character) {
                    $keys[$character] = (string) $key;
                }
            }
            self::$tables[$family] = [$keys, $table['pad'], $table['astral'], $table['hangul']];
        }

        return self::$tables[$family];
    }

    /**
     * What collations/ has for a family, and for the one it starts from. It is read once: nothing is asked of the
     * disk again, so a file that goes away under a process that has read it changes nothing.
     *
     * @return array{base: string|null, classes: string, pad: bool, astral: string|null, hangul: bool}
     *
     * @throws QueryException
     */
    private static function file(string $family): array
    {
        if (!isset(self::$files[$family])) {
            try {
                // A file that is not there is a warning, which an application may turn into an exception of its own.
                $table = @include self::path($family);
            } catch (\Throwable $error) {
                $table = $error;
            }
            if (!is_array($table) || !is_string($table['classes'] ?? null)) {
                throw self::unreadable($family, $table instanceof \Throwable ? $table : null);
            }
            if ($table['base'] !== null) {
                self::file($table['base']);
            }
            self::$files[$family] = $table;
        }

        return self::$files[$family];
    }

    private static function path(string $family): string
    {
        return __DIR__ . '/collations/' . $family . '.php';
    }

    /** With the number that the client of MySQL has for a character set that it cannot read. */
    private static function unreadable(string $family, ?\Throwable $previous = null): QueryException
    {
        return new QueryException("Can't initialize the collation mysql_" . $family . ' (path: ' . self::path($family) . ')', 'HY000', 2019, $previous);
    }

    /**
     * The comparison of a "mysql_" collation. It makes the table at the first two texts.
     *
     * PHP may not come back from it: the table cannot be read, there is an exit() in the handler of a signal, or a limit
     * of PHP is reached. SQLite then takes every two texts that are left for the same one, and ends the statement. So a
     * write that may compare with it has to be undone unless it comes back: see Engine::guarded().
     *
     * @return \Closure(string, string): int
     */
    private static function exact(string $family): \Closure
    {
        $key = null;

        return static function (string $a, string $b) use ($family, &$key): int {
            if ($a === $b) {
                return 0;
            }
            $key ??= self::remembered(self::keyOf($family));

            return strcmp($key($a), $key($b));
        };
    }

    /**
     * To sort 10,000 rows, each text is compared more than ten times, so its key is made once.
     *
     * @param \Closure(string): string $make
     *
     * @return \Closure(string): string
     */
    private static function remembered(\Closure $make): \Closure
    {
        $keys = [];

        return static function (string $text) use ($make, &$keys): string {
            if (isset($keys[$text])) {
                return $keys[$text];
            }
            $key = $make($text);
            if (strlen($text) <= self::LONGEST) {
                if (count($keys) >= self::REMEMBERED) {
                    $keys = [];
                }
                $keys[$text] = $key;
            }

            return $key;
        };
    }

    /**
     * Whether an error of SQLite is that it does not know a collation of MySQL. Now it does.
     *
     * @param array<string, true> $known The ones that the connection has learned.
     */
    public static function learn(\PDO $pdo, string $error, array &$known): bool
    {
        // An error may also have a text of the user inside.
        if (preg_match('~no such collation sequence: (' . self::NAME . '|mysql_\w+_ci)$~Di', $error, $missing) !== 1 || isset($known[strtolower($missing[1])])) {
            return false;
        }
        $known[$name = strtolower($missing[1])] = true;
        if (str_starts_with($name, 'mysql_')) {
            return self::give($pdo);
        }
        self::define($pdo, $name, self::comparison($name, isset(self::$asked[$pdo])));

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
            if (str_contains($sql, ' COLLATE mysql_')) {
                self::give($pdo);
            }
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
            if (str_starts_with($name, 'mysql_') && in_array(substr($name, 6), self::FAMILIES, true)) {
                self::give($pdo);
                continue;
            }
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

    /**
     * What a collation of MySQL is when a statement names it. A column never has one of these names, so no index
     * depends on them, and a connection that asked for the collations of MySQL can have them as MySQL does: the keys
     * of collations/, and a "_bin" one without the spaces at the end.
     *
     * @param bool $mysql Whether the connection asked for the collations of MySQL.
     *
     * @return callable(string, string): int
     */
    private static function comparison(string $name, bool $mysql = false): callable
    {
        if ($mysql && isset(self::FAMILIES[$name])) {
            return self::exact(self::FAMILIES[$name]);
        }
        if (str_ends_with($name, '_bin')) {
            return $mysql && self::pads($name) ? static fn (string $a, string $b): int => strcmp(rtrim($a, ' '), rtrim($b, ' ')) : strcmp(...);
        }
        [$letters, $case, $accents] = self::$named[$name] ??= self::named($name);
        $key = self::remembered(static fn (string $text): string => self::key($text, $letters));

        // The letters first. Then the accents, and last the case, with the small letters before the capitals.
        return static fn (string $a, string $b): int => $a === $b ? 0 : (strcmp($key($a), $key($b))
            ?: ($accents ? strcmp(mb_strtolower($a, 'UTF-8'), mb_strtolower($b, 'UTF-8')) : 0)
            ?: ($case ? strcmp($b, $a) : 0));
    }

    /** @return array{array<string, string>, bool, bool} The letters of its language, and whether it minds the case and the accents. */
    private static function named(string $name): array
    {
        $case = self::caseSensitive($name);

        return [self::letters($name), $case, $case || self::mindsAccents($name)];
    }

    /** Whether a pattern must compare the case of the letters as well as their accents. */
    public static function caseSensitive(string $name): bool
    {
        return preg_match('~(?:_bin|_cs(?:_ks)?|^binary)\z~i', $name) === 1;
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
