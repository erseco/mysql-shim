<?php

declare(strict_types=1);

namespace MysqlShim;

/**
 * SQL functions that MySQL has and SQLite lacks, or does differently, and
 * that are needed on both execution paths.
 */
final class Functions
{
    /** What the words of a full-text index are made of. */
    private const WORD = '[\p{L}\p{M}\p{N}_]';

    /** The marks that the collations ignore: accents, and the points of Hebrew and Arabic. In Hindi or Thai they are vowels. */
    private const IGNORED_MARKS = '~[\x{300}-\x{36F}\x{591}-\x{5C7}\x{610}-\x{61A}\x{64B}-\x{65F}\x{670}\x{6D6}-\x{6DC}\x{6DF}-\x{6E8}\x{6EA}-\x{6ED}]+~u';

    /** INNODB_FT_DEFAULT_STOPWORD, without the ones that are too short for the index anyway. "thé" is not one of them. */
    private const STOP_WORDS = 'about|are|com|for|from|how|that|the|this|was|what|when|where|who|will|with|und|www';
    private const STOP_WORD = '~(?<!' . self::WORD . ')(?:' . self::STOP_WORDS . ')(?!' . self::WORD . ')~u';
    private const STOP_MARK = "\x01";

    /** @var array<string, list<array{string, list<string>}>> The terms of the last full-text queries: they are the same for every row. */
    private static array $searches = [];

    /** The PHP functions Calls may use: they get text, and never a NULL. */
    private const TEXT_FUNCTIONS = [
        'md5' => 'md5', 'sha' => 'sha1', 'sha1' => 'sha1', 'sha2' => 'sha2', 'crc32' => 'crc32',
        'substring_index' => 'substringIndex', 'lpad' => 'lpad', 'rpad' => 'rpad', 'right' => 'right',
        'repeat' => 'repeat', 'reverse' => 'reverse', 'locate' => 'locate', 'find_in_set' => 'findInSet',
        'truncate' => 'truncate', 'week' => 'week', 'timestampdiff' => 'timestampDiff',
        'date_format' => 'dateFormat', 'str_to_date' => 'strToDate', 'trim' => 'trim', 'soundex' => 'soundex',
        'format' => 'format', 'json_unquote' => 'jsonUnquote', 'round' => 'round', 'signed' => 'signed',
        'substring' => 'substring', 'timediff' => 'timeDiff',
    ];

    private const MONTHS = [
        'January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December',
    ];

    private const DAYS = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

    public static function register(\PDO $pdo): void
    {
        // SQLite folds only ASCII; MySQL folds every script.
        self::define($pdo, 'lower', [self::class, 'lower'], 1);
        self::define($pdo, 'upper', [self::class, 'upper'], 1);
        // SQLite has no XOR operator: the rewriter turns "a ^ b" into this call.
        self::define($pdo, 'bitxor', [self::class, 'bitxor'], 2);
        // How MySQL compares a value with a string that holds a number: see Expressions.
        self::define($pdo, 'mysql_compare', [self::class, 'compare'], 2);
        self::define($pdo, 'mysql_compare', [self::class, 'compare'], 3);
        // A text to search and to sort without its accents: see Accents.
        self::define($pdo, 'mysql_position', [self::class, 'position'], 2);
        self::define($pdo, 'mysql_member', [self::class, 'member'], 2);
        self::define($pdo, 'mysql_fold', [Accents::class, 'fold'], 1);
        // LIKE pattern ESCAPE 'x', for a pattern that is not a literal: see the rewriter.
        self::define($pdo, 'like_escape', [self::class, 'likeEscape'], 2);
        // MATCH (columns) AGAINST (words): see the rewriter.
        self::define($pdo, 'fulltext_match', [self::class, 'fulltextMatch'], -1);
        // MySQL functions that SQLite lacks: see Calls.
        foreach (self::TEXT_FUNCTIONS as $name => $method) {
            self::define(
                $pdo,
                'mysql_' . $name,
                static fn (?string ...$arguments): ?string => in_array(null, $arguments, true) ? null : self::$method(...$arguments),
                -1,
            );
        }
        // As a number: a text would not have all its digits.
        self::define($pdo, 'mysql_round_double', self::roundDouble(...), 2);
        self::define($pdo, 'mysql_exact', self::exact(...), 1);
        self::aggregate($pdo, 'mysql_sum_double', self::addDouble(...), static fn (?array $total): ?float => $total[0] ?? null);
        self::aggregate($pdo, 'mysql_avg_double', self::addDouble(...), static fn (?array $total): ?float => $total === null ? null : $total[0] / $total[1]);
        self::define($pdo, 'mysql_uuid', self::uuid(...), 0, false);
        // SQLite's GROUP_CONCAT cannot take DISTINCT and a separator together.
        if ($pdo instanceof \Pdo\Sqlite) {
            $pdo->createAggregate('group_concat_distinct', [self::class, 'collectDistinct'], [self::class, 'joinDistinct']);
        } else {
            $pdo->sqliteCreateAggregate('group_concat_distinct', [self::class, 'collectDistinct'], [self::class, 'joinDistinct']);
        }
    }

    /** PHP 8.4 moved these methods to a class of their own, and 8.5 deprecates the old ones. */
    public static function define(\PDO $pdo, string $name, callable $function, int $arguments, bool $deterministic = true): void
    {
        if ($pdo instanceof \Pdo\Sqlite) {
            $pdo->createFunction($name, $function, $arguments, $deterministic ? \Pdo\Sqlite::DETERMINISTIC : 0);
        } else {
            $pdo->sqliteCreateFunction($name, $function, $arguments, $deterministic ? \PDO::SQLITE_DETERMINISTIC : 0);
        }
    }

    /**
     * The number that a value of an ENUM or a SET is for MySQL: its place in the list, from 1, or a bit for each value.
     *
     * @param string $list See Schema::members().
     */
    public static function position(mixed $value, string $list): ?string
    {
        if ($value === null) {
            return null;
        }
        $places = self::places((string) $value, $list);
        if ($places === null) {
            // It may be a number that was written before they became values.
            return (string) (int) $value;
        }

        return (string) (self::isEnum($list) ? $places[0] + 1 : array_sum(array_map(static fn (int $place): int => 1 << $place, $places)));
    }

    /**
     * What a number stands for when it is written to an ENUM or a SET: the opposite of position().
     *
     * A number that is not in the list is an empty text. MySQL only takes it like that when it is not strict.
     */
    public static function member(mixed $number, string $list): ?string
    {
        if ($number === null) {
            return null;
        }
        $number = (int) $number;
        $members = self::members($list)[0];

        return self::isEnum($list) ? $members[$number - 1] ?? '' : implode(',', array_filter($members, static fn (int $place): bool => ($number >> $place & 1) === 1, ARRAY_FILTER_USE_KEY));
    }

    /** What a text is when it is written to one: as the list has it, or what its number stands for. */
    public static function listed(string $text, string $list): string
    {
        $members = self::members($list)[0];
        $places = self::places($text, $list);
        if ($places !== null) {
            return implode(',', array_intersect_key($members, array_flip($places)));
        }
        $number = ctype_digit($text) ? (int) $text : 0;

        return $number > 0 && (self::isEnum($list) ? isset($members[$number - 1]) : $number >> min(count($members), 63) === 0) ? (string) self::member($number, $list) : $text;
    }

    private static function isEnum(string $list): bool
    {
        return $list[1] === 'e';
    }

    /** @return non-empty-list<int>|null The places in the list of what a column holds. Null when some of it is not in the list. */
    private static function places(string $text, string $list): ?array
    {
        [, $exact, $folded] = self::members($list);
        $places = [];
        foreach (self::isEnum($list) ? [$text] : explode(',', $text) as $part) {
            $place = $exact[$part] ?? $folded[Accents::fold(rtrim($part, ' '))] ?? null;
            if ($place === null) {
                return null;
            }
            $places[$place] = $place;
        }

        return array_values($places);
    }

    /** @return array{list<string>, array<int|string, int>, array<int|string, int>} The values, the place of each, and without minding the case and the accents. */
    private static function members(string $list): array
    {
        /** @var array<string, array{list<string>, array<int|string, int>, array<int|string, int>}> $known */
        static $known = [];

        if (!isset($known[$list])) {
            preg_match_all("~'((?:[^']++|'')*+)'~", $list, $written);
            $members = str_replace("''", "'", $written[1]);
            // Of two that only differ in that, the first one counts.
            $known[$list] = [$members, array_flip($members), $list[0] === 'b' ? [] : array_flip(array_reverse(array_map(Accents::fold(...), $members), true))];
        }

        return $known[$list];
    }

    private static function aggregate(\PDO $pdo, string $name, callable $step, callable $finalize): void
    {
        if ($pdo instanceof \Pdo\Sqlite) {
            $pdo->createAggregate($name, $step, $finalize, 1);
        } else {
            $pdo->sqliteCreateAggregate($name, $step, $finalize, 1);
        }
    }

    /**
     * One more number for SUM() or AVG() of a DOUBLE. The servers add them one after another, and SQLite makes up for
     * what each addition loses: the last digit is not the same, and it may be the one that rounds a cent.
     *
     * @param array{float, int}|null $total The sum, and how many there are.
     *
     * @return array{float, int}|null
     */
    public static function addDouble(?array $total, int $row, mixed $value): ?array
    {
        return $value === null ? $total : [($total[0] ?? 0.0) + (float) $value, ($total[1] ?? 0) + 1];
    }

    public static function lower(mixed $value): ?string
    {
        return $value === null ? null : mb_convert_case((string) $value, MB_CASE_LOWER_SIMPLE, 'UTF-8');
    }

    public static function upper(mixed $value): ?string
    {
        return $value === null ? null : mb_convert_case((string) $value, MB_CASE_UPPER_SIMPLE, 'UTF-8');
    }

    /**
     * Aggregate step of group_concat_distinct(value, separator [, order]).
     *
     * @param array{values: array<string, string>, separator: string, order: string}|null $context
     *
     * @return array{values: array<string, string>, separator: string, order: string}
     */
    public static function collectDistinct(?array $context, int $row, mixed $value, mixed $separator = ',', mixed $order = ''): array
    {
        $context ??= ['values' => [], 'separator' => (string) $separator, 'order' => strtoupper((string) $order)];
        if ($value !== null) {
            // Like the columns, it takes "A" and "a" as the same value, and keeps the first one.
            $context['values'][strtolower((string) $value)] ??= (string) $value;
        }

        return $context;
    }

    /**
     * Aggregate result of group_concat_distinct(): NULL for no values, like GROUP_CONCAT.
     *
     * @param array{values: array<string, string>, separator: string, order: string}|null $context
     */
    public static function joinDistinct(?array $context, int $rows): ?string
    {
        if ($context === null || $context['values'] === []) {
            return null;
        }
        $values = array_values($context['values']);
        if ($context['order'] !== '') {
            usort($values, static fn (string $a, string $b): int => is_numeric($a) && is_numeric($b)
                ? $a <=> $b
                : Collations::compareIgnoringCase($a, $b));
            if ($context['order'] === 'DESC') {
                $values = array_reverse($values);
            }
        }

        return implode($context['separator'], $values);
    }

    /**
     * Three-way comparison with MySQL's rule: two strings compare as strings, and
     * anything else compares as numbers, reading a number from the start of a string.
     *
     * SQLite instead ranks every number below every string when neither side is a column.
     *
     * The left value arrives as SQLite's quote() writes it. That says its type in one
     * argument, and keeps the integers that PDO would cut to 32 bits before PHP 8.4.
     *
     * @param string      $quoted The left value, as a SQL literal.
     * @param string|null $other  The string it is compared with, or the start of a range.
     * @param string|null $high   The end of the range: the result is 0 anywhere inside it.
     */
    public static function compare(string $quoted, ?string $other, ?string $high = null): ?int
    {
        if ($quoted === 'NULL' || $other === null) {
            return null;
        }
        $isText = $quoted[0] === "'" || $quoted[0] === 'X';
        $value = match ($quoted[0]) {
            "'" => str_replace("''", "'", substr($quoted, 1, -1)),
            'X' => (string) hex2bin(substr($quoted, 2, -1)),
            default => self::number($quoted),
        };
        $against = static fn (string $limit): int => $isText ? strcmp($value, $limit) <=> 0 : $value <=> self::number($limit);

        $result = $against($other);

        return $high !== null && $result >= 0 ? max($against($high), 0) : $result;
    }

    private static function number(string $value): int|float
    {
        if (preg_match('~^\s*-?\d{1,18}\s*$~D', $value) === 1) {
            return (int) $value;
        }

        return (float) $value;
    }

    /**
     * A LIKE pattern written for another escape character, as the same pattern written for
     * the backslash, which is the only escape character the translator knows.
     */
    public static function likeEscape(mixed $pattern, mixed $escape): ?string
    {
        if ($pattern === null || $escape === null) {
            return null;
        }
        [$pattern, $escape] = [(string) $pattern, (string) $escape];
        $out = '';
        for ($i = 0, $length = strlen($pattern); $i < $length; ++$i) {
            $char = $pattern[$i];
            if ($char === $escape && $i + 1 < $length) {
                $out .= '\\' . $pattern[++$i];
            } elseif ($char === '\\') {
                $out .= '\\\\';
            } else {
                $out .= $char;
            }
        }

        return $out;
    }

    /**
     * A stand-in for the full-text search of InnoDB: how many times the words of the query appear in the columns, whatever
     * their case and accents.
     *
     * In boolean mode a word marked "+" must appear, one marked "-" must not, and "word*" is the start of any word. The
     * words of a quoted phrase must appear one after another, in one column. There is no relevance weighting: the result
     * only says whether a row matches and roughly how well.
     */
    public static function fulltextMatch(mixed $query, mixed $mode, mixed ...$columns): float
    {
        $columns = implode("\0", $columns);
        $terms = self::searchTerms((string) $query, $mode === 'BOOLEAN');
        // Without its accent, "thé" is a stop word: the real ones get a mark before that.
        $hasLikeStopWord = array_filter($terms, static fn (array $term): bool => str_contains(implode($term[1]), self::STOP_MARK)) !== [];
        $text = self::foldWords($hasLikeStopWord ? preg_replace(self::STOP_WORD, self::STOP_MARK . '$0', mb_strtolower($columns, 'UTF-8')) : $columns);
        $score = 0.0;
        // InnoDB takes the parts of a joined word together and in their turn: "-don't tell" finds what has "tell".
        $matches = $began = $failed = false;
        foreach ($terms as [$sign, $patterns]) {
            $found = array_map(static fn (string $pattern): int => (int) preg_match_all($pattern, $text), $patterns);
            $isFound = $sign === '+' ? !in_array(0, $found, true) : array_sum($found) > 0;
            if (count($found) === 1 && $sign !== '' && $isFound === ($sign === '-')) {
                return 0.0;
            }
            if ($sign === '-') {
                $failed = $failed || ($isFound && $began);
                continue;
            }
            $began = true;
            $failed = $sign === '+' ? $failed || !$isFound : $failed && !$isFound;
            $matches = $matches || $isFound;
            $score += array_sum($found);
        }

        return $matches && !$failed ? $score : 0.0;
    }

    /**
     * @return list<array{string, list<string>}> The sign of each word or phrase of a full-text query, and the pattern that
     *                                           finds each part of it.
     */
    private static function searchTerms(string $query, bool $boolean): array
    {
        $key = ($boolean ? '+' : ' ') . $query;
        if (isset(self::$searches[$key])) {
            return self::$searches[$key];
        }
        // Up to a space or an operator it is one word for the signs, although the index has the parts of "don't".
        preg_match_all('~([+\-]?)(?:"([^"]*)"|([^\s"()<>\~@%*+\-]+)(\*?))~u', mb_scrub($query, 'UTF-8'), $terms, PREG_SET_ORDER);
        $list = [];
        foreach ($terms as $term) {
            preg_match_all('~' . self::WORD . '+~u', $term[2] . ($term[3] ?? ''), $match);
            $words = $match[0];
            if ($words === []) {
                // Nothing that could be in a text, as the "&" of "+rock +& +roll".
                continue;
            }
            $start = $boolean && ($term[4] ?? '') === '*';
            $parts = $term[2] === '' && count($words) > 1 ? array_filter($words, static fn (string $word): bool => self::isIndexed($word, false)) : [];
            $list[] = [$boolean ? $term[1] : '', $parts === []
                ? [self::searchPattern($words, $start, $term[2] !== '')]
                : array_map(static fn (string $word): string => self::searchPattern([$word], $start, false), array_values($parts))];
        }
        // A statement has few of them, and a long process may see many.
        self::$searches = [$key => $list] + array_slice(self::$searches, 0, 9, true);

        return $list;
    }

    /**
     * @param list<string> $words
     */
    private static function searchPattern(array $words, bool $start, bool $isPhrase): string
    {
        // InnoDB leaves out the first words of a phrase until there is one in the index. The ones after it count.
        // A word alone is always looked for: "the" finds "thé".
        while (!$start && $words !== [] && !self::isIndexed($words[0], $isPhrase)) {
            array_shift($words);
        }
        if ($words === []) {
            return '~(*FAIL)~';
        }
        // In a phrase, a stop word after the first word counts.
        $isStopWord = static fn (string $word): bool => $isPhrase && preg_match(self::STOP_WORD, mb_strtolower($word, 'UTF-8')) === 1;
        $isLikeStopWord = static fn (string $word): bool => preg_grep('~^' . $word . ($start ? '' : '$') . '~D', explode('|', self::STOP_WORDS)) !== [];
        $words = array_map(static fn (string $word): string => (!$isStopWord($word) && $isLikeStopWord(self::foldWords($word)) ? '(?<!' . self::STOP_MARK . ')' : '') . self::foldWords($word), $words);

        // The start of a word only finds the ones that are in the index.
        return '~(?<!' . self::WORD . ')' . ($start && count($words) === 1 ? '(?=' . self::WORD . '{3})' : '')
            . implode('[^\p{L}\p{M}\p{N}_\0]+', $words) . ($start ? '' : '(?!' . self::WORD . ')') . '~u';
    }

    /** Whether InnoDB puts a word in a full-text index, with its default settings. The stop words count only in a phrase. */
    private static function isIndexed(string $word, bool $inPhrase): bool
    {
        $length = mb_strlen($word, 'UTF-8');

        return $length >= 3 && $length <= 84 && (!$inPhrase || preg_match(self::STOP_WORD, mb_strtolower($word, 'UTF-8')) !== 1);
    }

    private static function fold(string $text): string
    {
        return mb_strtolower($text, 'UTF-8');
    }

    /** Marks of their own, as the vowels of Arabic, count here as an accent does. LIKE does tell them apart. */
    private static function foldWords(string $text): string
    {
        /** @var string $folded */
        $folded = Accents::fold($text);
        /** @var string $plain Most texts have only ASCII by now, and this runs for each row. */
        $plain = preg_match('~[\x80-\xff]~', $folded) === 1 ? preg_replace(self::IGNORED_MARKS, '', $folded) : $folded;

        return $plain;
    }

    /**
     * Bitwise XOR. Takes and returns text for the same 32-bit reason.
     */
    public static function bitxor(mixed $a, mixed $b): ?string
    {
        if ($a === null || $b === null) {
            return null;
        }

        return (string) ((int) $a ^ (int) $b);
    }

    private static function md5(string $value): string
    {
        return md5($value);
    }

    private static function sha1(string $value): string
    {
        return sha1($value);
    }

    private static function sha2(string $value, string $bits): ?string
    {
        return match ((int) $bits) {
            0, 256 => hash('sha256', $value),
            224 => hash('sha224', $value),
            384 => hash('sha384', $value),
            512 => hash('sha512', $value),
            default => null,
        };
    }

    private static function crc32(string $value): string
    {
        return sprintf('%u', crc32($value));
    }

    private static function substringIndex(string $value, string $delimiter, string $count): string
    {
        $count = (int) $count;
        if ($delimiter === '' || $count === 0) {
            return '';
        }
        $parts = explode($delimiter, $value);

        return implode($delimiter, $count > 0 ? array_slice($parts, 0, $count) : array_slice($parts, $count));
    }

    private static function lpad(string $value, string $length, string $pad): ?string
    {
        $missing = self::padding($value, (int) $length, $pad);

        return $missing === null ? null : mb_substr($missing . $value, 0, (int) $length, 'UTF-8');
    }

    private static function rpad(string $value, string $length, string $pad): ?string
    {
        $missing = self::padding($value, (int) $length, $pad);

        return $missing === null ? null : mb_substr($value . $missing, 0, (int) $length, 'UTF-8');
    }

    /** What is missing to reach a length. NULL when there is no way to reach it. */
    private static function padding(string $value, int $length, string $pad): ?string
    {
        if ($length < 0) {
            return null;
        }
        $missing = $length - mb_strlen($value, 'UTF-8');
        if ($missing <= 0) {
            return '';
        }

        return $pad === '' ? null : mb_substr(str_repeat($pad, $missing), 0, $missing, 'UTF-8');
    }

    private static function right(string $value, string $length): string
    {
        return (int) $length > 0 ? mb_substr($value, -(int) $length, null, 'UTF-8') : '';
    }

    private static function repeat(string $value, string $times): string
    {
        return str_repeat($value, max(0, (int) $times));
    }

    private static function reverse(string $value): string
    {
        return implode('', array_reverse(mb_str_split($value, 1, 'UTF-8')));
    }

    private static function locate(string $needle, string $value, string $from = '1'): string
    {
        $offset = (int) $from - 1;
        if ($offset < 0 || $offset > mb_strlen($value, 'UTF-8')) {
            return '0';
        }
        $found = mb_stripos($value, $needle, $offset, 'UTF-8');

        return $found === false ? '0' : (string) ($found + 1);
    }

    private static function findInSet(string $value, string $set): string
    {
        $found = $set === '' ? false : array_search(self::fold($value), explode(',', self::fold($set)), true);

        return $found === false ? '0' : (string) ($found + 1);
    }

    /** Cuts digits off a number without going through a float, which would lose some. */
    private static function truncate(string $value, string $decimals): string
    {
        if (preg_match('~^\s*(-?)(\d*)(?:\.(\d*))?~', is_numeric($value) && stripos($value, 'e') !== false ? sprintf('%.10F', $value) : $value, $m) !== 1) {
            return '0';
        }
        [$sign, $integer, $fraction, $decimals] = [$m[1], $m[2], $m[3] ?? '', (int) $decimals];
        if ($decimals < 0) {
            $kept = substr($integer, 0, $decimals);

            return $kept === '' ? '0' : $sign . $kept . str_repeat('0', -$decimals);
        }

        return $sign . ($integer === '' ? '0' : $integer) . '.' . substr($fraction, 0, $decimals) . '0';
    }

    private static function uuid(): string
    {
        $hex = bin2hex(random_bytes(16));

        return sprintf(
            '%s-%s-1%s-%x%s-%s',
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 13, 3),
            8 | (hexdec($hex[16]) & 3),
            substr($hex, 17, 3),
            substr($hex, 20, 12),
        );
    }

    /**
     * The parts of a date or a datetime.
     *
     * @return array{0: int, 1: int, 2: int, 3: int, 4: int, 5: int, 6: string}|null Null when it is not a date.
     */
    private static function dateParts(string $value): ?array
    {
        if (preg_match('~^\s*(\d{4})-(\d{1,2})-(\d{1,2})(?:[ T](\d{1,2}):(\d{1,2})(?::(\d{1,2})(?:\.(\d{1,6}))?)?)?~', $value, $m) !== 1
            || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }

        return [
            (int) $m[1], (int) $m[2], (int) $m[3], (int) ($m[4] ?? 0), (int) ($m[5] ?? 0), (int) ($m[6] ?? 0),
            str_pad($m[7] ?? '', 6, '0'),
        ];
    }

    private static function timestampDiff(string $unit, string $from, string $to): ?string
    {
        $a = self::dateParts($from);
        $b = self::dateParts($to);
        if ($a === null || $b === null) {
            return null;
        }
        $seconds = ['SECOND' => 1, 'MINUTE' => 60, 'HOUR' => 3600, 'DAY' => 86400, 'WEEK' => 604800];
        if (isset($seconds[$unit])) {
            $difference = gmmktime($b[3], $b[4], $b[5], $b[1], $b[2], $b[0]) - gmmktime($a[3], $a[4], $a[5], $a[1], $a[2], $a[0]);

            return (string) intdiv($difference, $seconds[$unit]);
        }

        // Whole months: the last one does not count until its day and time are reached.
        $sign = $a > $b ? -1 : 1;
        [$early, $late] = $sign === 1 ? [$a, $b] : [$b, $a];
        $months = ($late[0] - $early[0]) * 12 + $late[1] - $early[1];
        if (array_slice($late, 2) < array_slice($early, 2)) {
            --$months;
        }

        return (string) ($sign * intdiv($months, ['MONTH' => 1, 'QUARTER' => 3, 'YEAR' => 12][$unit]));
    }

    private static function week(string $date, string $mode = '0'): ?string
    {
        $parts = self::dateParts($date);

        return $parts === null ? null : (string) self::weekOf($parts[0], $parts[1], $parts[2], (int) $mode)[1];
    }

    /**
     * MySQL's week number, for each of its eight modes.
     *
     * @return array{0: int, 1: int} The year the week belongs to, and the week.
     */
    private static function weekOf(int $year, int $month, int $day, int $mode): array
    {
        $mondayFirst = ($mode & 1) === 1;
        $weekYear = ($mode & 2) === 2;
        // Whether week 1 is the one with the first Sunday or Monday, or the one with four days in the year.
        $firstWeekday = (($mode & 4) === 4) === $mondayFirst;

        $dayOfYear = (int) gmdate('z', gmmktime(0, 0, 0, $month, $day, $year));
        $weekday = (int) gmdate($mondayFirst ? 'N' : 'w', gmmktime(0, 0, 0, 1, 1, $year)) - ($mondayFirst ? 1 : 0);
        $startsLate = static fn (int $weekday): bool => $firstWeekday ? $weekday !== 0 : $weekday >= 4;

        if ($month === 1 && $day <= 7 - $weekday && $startsLate($weekday)) {
            if (!$weekYear) {
                return [$year, 0];
            }
            // The days before week 1 belong to the last week of the year before.
            $length = (int) gmdate('z', gmmktime(0, 0, 0, 12, 31, --$year)) + 1;
            $dayOfYear += $length;
            $weekday = ($weekday + 53 * 7 - $length) % 7;
        }
        $days = $dayOfYear + $weekday - ($startsLate($weekday) ? 7 : 0);
        if ($weekYear && $days >= 52 * 7) {
            $length = (int) gmdate('z', gmmktime(0, 0, 0, 12, 31, $year)) + 1;
            if (!$startsLate(($weekday + $length) % 7)) {
                return [$year + 1, 1];
            }
        }

        return [$year, intdiv($days, 7) + 1];
    }

    private static function dateFormat(string $date, string $format): ?string
    {
        $parts = self::dateParts($date);
        if ($parts === null) {
            return null;
        }
        [$year, $month, $day, $hour, $minute, $second, $micro] = $parts;
        $time = gmmktime(0, 0, 0, $month, $day, $year);
        $weekday = (int) gmdate('w', $time);
        $hour12 = ($hour + 11) % 12 + 1;
        $half = $hour < 12 ? 'AM' : 'PM';

        return (string) preg_replace_callback('~%(.)~su', static fn (array $m): string => match ($m[1]) {
            'a' => substr(self::DAYS[$weekday], 0, 3),
            'b' => substr(self::MONTHS[$month - 1], 0, 3),
            'c' => (string) $month,
            'D' => gmdate('jS', $time),
            'd' => sprintf('%02d', $day),
            'e' => (string) $day,
            'f' => $micro,
            'H' => sprintf('%02d', $hour),
            'h', 'I' => sprintf('%02d', $hour12),
            'i' => sprintf('%02d', $minute),
            'j' => sprintf('%03d', (int) gmdate('z', $time) + 1),
            'k' => (string) $hour,
            'l' => (string) $hour12,
            'M' => self::MONTHS[$month - 1],
            'm' => sprintf('%02d', $month),
            'p' => $half,
            'r' => sprintf('%02d:%02d:%02d %s', $hour12, $minute, $second, $half),
            'S', 's' => sprintf('%02d', $second),
            'T' => sprintf('%02d:%02d:%02d', $hour, $minute, $second),
            'U' => sprintf('%02d', self::weekOf($year, $month, $day, 0)[1]),
            'u' => sprintf('%02d', self::weekOf($year, $month, $day, 1)[1]),
            'V' => sprintf('%02d', self::weekOf($year, $month, $day, 2)[1]),
            'v' => sprintf('%02d', self::weekOf($year, $month, $day, 3)[1]),
            'W' => self::DAYS[$weekday],
            'w' => (string) $weekday,
            'X' => sprintf('%04d', self::weekOf($year, $month, $day, 2)[0]),
            'x' => sprintf('%04d', self::weekOf($year, $month, $day, 3)[0]),
            'Y' => sprintf('%04d', $year),
            'y' => sprintf('%02d', $year % 100),
            default => $m[1],
        }, $format);
    }

    /** Reads a date written in a DATE_FORMAT() format. NULL when it does not match, or does not exist. */
    private static function strToDate(string $value, string $format): ?string
    {
        $format = strtr($format, ['%T' => '%H:%i:%s', '%r' => '%h:%i:%s %p']);
        $names = static fn (array $list, int $length): string => implode('|', array_map(static fn (string $name): string => substr($name, 0, $length), $list));
        $patterns = [
            'Y' => '(?<Y>\d{4})', 'y' => '(?<y>\d{2})', 'm' => '(?<m>\d{1,2})', 'c' => '(?<m>\d{1,2})',
            'M' => '(?<M>' . $names(self::MONTHS, 9) . ')', 'b' => '(?<M>' . $names(self::MONTHS, 3) . ')',
            'd' => '(?<d>\d{1,2})', 'e' => '(?<d>\d{1,2})', 'D' => '(?<d>\d{1,2})(?:st|nd|rd|th)',
            'H' => '(?<H>\d{1,2})', 'k' => '(?<H>\d{1,2})', 'h' => '(?<h>\d{1,2})', 'I' => '(?<h>\d{1,2})', 'l' => '(?<h>\d{1,2})',
            'i' => '(?<i>\d{1,2})', 's' => '(?<s>\d{1,2})', 'S' => '(?<s>\d{1,2})', 'f' => '(?<f>\d{1,6})', 'p' => '(?<p>[AP]M)',
            'W' => '(?:' . $names(self::DAYS, 9) . ')', 'a' => '(?:' . $names(self::DAYS, 3) . ')', '%' => '%',
        ];
        $pattern = '';
        foreach (preg_split('~(%.|\s+)~su', $format, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [] as $piece) {
            if ($piece[0] === '%' && strlen($piece) > 1) {
                // AM or PM is for an hour of twelve that comes before.
                if (!isset($patterns[$piece[1]]) || ($piece[1] === 'p' && !str_contains($pattern, '(?<h>'))) {
                    return null;
                }
                $pattern .= $patterns[$piece[1]];
            } else {
                $pattern .= trim($piece) === '' ? '\s*' : preg_quote($piece, '~');
            }
        }
        // A repeated specifier is as wrong as one that does not match.
        if (@preg_match('~^\s*' . $pattern . '~iu', $value, $m) !== 1) {
            return null;
        }

        $hour = (int) ($m['H'] ?? 0);
        if (isset($m['h'])) {
            if ($m['h'] < 1 || $m['h'] > 12) {
                return null;
            }
            $hour = (int) $m['h'] % 12 + (strtoupper($m['p'] ?? '') === 'PM' ? 12 : 0);
        }
        $time = sprintf('%02d:%02d:%02d', $hour, $m['i'] ?? 0, $m['s'] ?? 0) . (isset($m['f']) ? '.' . str_pad($m['f'], 6, '0') : '');
        if ($hour > 23 || ($m['i'] ?? 0) > 59 || ($m['s'] ?? 0) > 59) {
            return null;
        }
        $hasTime = array_intersect_key($m, ['H' => 1, 'h' => 1, 'i' => 1, 's' => 1, 'f' => 1]) !== [];
        if (array_intersect_key($m, ['Y' => 1, 'y' => 1, 'm' => 1, 'M' => 1, 'd' => 1]) === []) {
            return $hasTime ? $time : null;
        }
        $year = (int) ($m['Y'] ?? (isset($m['y']) ? (int) $m['y'] + ($m['y'] < 70 ? 2000 : 1900) : 0));
        $month = (int) ($m['m'] ?? 0);
        foreach (isset($m['M']) ? self::MONTHS : [] as $i => $name) {
            if (strncasecmp($name, $m['M'], 3) === 0) {
                $month = $i + 1;
            }
        }
        $day = (int) ($m['d'] ?? 0);
        // MySQL checks each part, and not that the month has that many days.
        if ($month < 1 || $month > 12 || $day < 1 || $day > 31) {
            return null;
        }

        return sprintf('%04d-%02d-%02d', $year, $month, $day) . ($hasTime ? ' ' . $time : '');
    }

    /**
     * TRIM(side remove FROM text): takes away the whole string, as many times as it is there.
     */
    public static function trim(string $side, string $remove, string $text): string
    {
        $length = strlen($remove);
        if ($length === 0) {
            return $text;
        }
        while ($side !== 'TRAILING' && str_starts_with($text, $remove)) {
            $text = substr($text, $length);
        }
        while ($side !== 'LEADING' && str_ends_with($text, $remove)) {
            $text = substr($text, 0, -$length);
        }

        return $text;
    }

    /**
     * MySQL's variant of the algorithm: as many digits as the word needs, at least three. The
     * letters that are not English count as letters, but have no digit.
     */
    public static function soundex(string $text): string
    {
        preg_match_all('~[A-Za-z]|[^\x00-\x{BF}]~u', $text, $letters);
        $code = '';
        $last = '';
        foreach ($letters[0] as $letter) {
            $digit = strlen($letter) === 1 ? '01230120022455012623010202'[ord(strtoupper($letter)) - 65] : '0';
            if ($code === '') {
                $code = strtoupper($letter);
                $last = $digit;
            } elseif ($digit !== '0' && $digit !== $last) {
                $code .= $digit;
                $last = $digit;
            }
        }

        return $code === '' ? '' : $code . str_repeat('0', max(0, 4 - mb_strlen($code, 'UTF-8')));
    }

    public static function format(string $number, string $decimals): string
    {
        return number_format((float) $number, min(30, max(0, (int) $decimals)));
    }

    /**
     * The text in a JSON string, or the same JSON when it is anything else.
     */
    public static function jsonUnquote(string $json): string
    {
        $text = strlen($json) > 1 && $json[0] === '"' ? json_decode($json) : null;

        return is_string($text) ? $text : $json;
    }

    /**
     * ROUND() with the decimals as they are written: 2.675 is a tie, although the number that a
     * computer keeps for it is a little less. The digits may be negative.
     */
    public static function round(string $number, string $digits = '0'): string
    {
        $digits = max(-30, min(30, (int) $digits));
        if ($digits >= 0 && preg_match('~^\s*([+-]?\d+)\s*$~D', $number, $integer) === 1) {
            // Longer than what a float keeps.
            return $integer[1];
        }

        return Numbers::text(round((float) $number, $digits));
    }

    /**
     * ROUND() of a DOUBLE, as the server does it: in binary, where 1.005 * 100 is less than 100.5, and with a tie
     * to the even number. As a text, because SQLite writes a number like 3.0 in another one.
     */
    public static function roundDouble(?float $number, ?int $digits): ?string
    {
        if ($number === null || $digits === null) {
            return null;
        }
        // 0.00001 is not exact, and 100000 is.
        $power = 10.0 ** min(30, abs($digits));
        $scaled = $digits < 0 ? $number / $power : $number * $power;
        $whole = floor($scaled);
        $rest = $scaled - $whole;
        if ($rest > 0.5 || ($rest === 0.5 && fmod($whole, 2.0) !== 0.0)) {
            ++$whole;
        }

        return Numbers::text(is_finite($scaled) ? ($digits < 0 ? $whole * $power : $whole / $power) : $number);
    }

    /** A number with the 15 digits that a float always keeps, and without the noise after them. */
    public static function exact(?float $number): ?float
    {
        return $number === null ? null : (float) sprintf('%.15H', $number);
    }

    /**
     * What CAST(x AS SIGNED) reads: a number is rounded, and a string is cut.
     *
     * @param string $quoted The value, as SQLite's quote() writes it.
     */
    public static function signed(string $quoted): ?string
    {
        if ($quoted === 'NULL') {
            return null;
        }
        if ($quoted[0] === 'X') {
            // Bytes.
            $quoted = "'" . hex2bin(substr($quoted, 2, -1));
        }
        if ($quoted[0] === "'") {
            return preg_match('~^\'\s*([+-]?\d+)~', $quoted, $integer) === 1 ? $integer[1] : '0';
        }

        return self::round($quoted);
    }

    /** Position 0 is before the text, and one before the start of the text finds nothing. */
    public static function substring(string $text, string $position, ?string $length = null): string
    {
        $start = (int) round((float) $position);
        $length = $length === null ? null : (int) round((float) $length);
        $size = mb_strlen($text, 'UTF-8');
        if ($start === 0 || $start > $size || $start < -$size || ($length !== null && $length < 1)) {
            return '';
        }

        return mb_substr($text, $start > 0 ? $start - 1 : $start, $length, 'UTF-8');
    }

    /** Null when one is a time and the other has a date too. */
    public static function timeDiff(string $a, string $b): ?string
    {
        [$from, $to] = [self::seconds($b), self::seconds($a)];
        if ($from === null || $to === null || $from[1] !== $to[1]) {
            return null;
        }
        // The longest TIME there is.
        $seconds = max(-3020399, min(3020399, $to[0] - $from[0]));

        return ($seconds < 0 ? '-' : '') . sprintf('%02d:%02d:%02d', intdiv(abs($seconds), 3600), intdiv(abs($seconds), 60) % 60, abs($seconds) % 60);
    }

    /** @return array{int, bool}|null The seconds in a time or a date, and whether it has a date. */
    private static function seconds(string $text): ?array
    {
        if (preg_match('~^(-)?(\d+):(\d\d?)(?::(\d\d?))?(?:\.\d+)?$~D', $text, $time) === 1) {
            return [($time[1] === '-' ? -1 : 1) * ((int) $time[2] * 3600 + (int) $time[3] * 60 + (int) ($time[4] ?? 0)), false];
        }
        $date = Dates::read($text);

        return is_array($date) ? [(int) strtotime($date['date'] . ' ' . substr($date['time'], 0, 8) . ' UTC'), true] : null;
    }
}
