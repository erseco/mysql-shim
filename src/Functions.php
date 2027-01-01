<?php

declare(strict_types=1);

namespace MysqlSqliteBridge;

/**
 * SQL functions that MySQL has and SQLite lacks, or does differently, and
 * that are needed on both execution paths.
 */
final class Functions
{
    public const MICROSECONDS = [
        'MICROSECOND' => 1, 'SECOND' => 1000000, 'MINUTE' => 60000000,
        'HOUR' => 3600000000, 'DAY' => 86400000000, 'WEEK' => 604800000000,
    ];

    /** The PHP functions Calls may use: they get text, and never a NULL. */
    private const TEXT_FUNCTIONS = [
        'unhex' => 'unhex', 'from_base64' => 'fromBase64', 'to_base64' => 'toBase64',
        'md5' => 'md5', 'sha' => 'sha1', 'sha1' => 'sha1', 'sha2' => 'sha2', 'crc32' => 'crc32',
        'substring_index' => 'substringIndex', 'lpad' => 'lpad', 'rpad' => 'rpad', 'right' => 'right',
        'insert' => 'insert', 'repeat' => 'repeat', 'reverse' => 'reverse', 'locate' => 'locate', 'find_in_set' => 'findInSet',
        'truncate' => 'truncate', 'week' => 'week', 'extract_part' => 'extractPart',
        'to_days' => 'toDays', 'to_seconds' => 'toSeconds', 'from_days' => 'fromDays',
        'date_format' => 'dateFormat', 'str_to_date' => 'strToDate', 'trim' => 'trim', 'soundex' => 'soundex',
        'format' => 'format', 'json_unquote' => 'jsonUnquote', 'round' => 'round', 'signed' => 'signed',
        'substring' => 'substring', 'substring_bytes' => 'substringBytes', 'right_bytes' => 'rightBytes', 'timediff' => 'timeDiff', 'timestamp' => 'timestamp',
    ];

    private const MAX_TIME = 3020399000000; // 838:59:59 in microseconds.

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
        self::define($pdo, 'mysql_fold', static fn (mixed $value): mixed => Accents::fold($value), 1);
        self::define($pdo, 'mysql_fold', Collations::sortKey(...), 2);
        self::define($pdo, 'mysql_sort', Collations::sortKey(...), 1);
        self::define($pdo, 'mysql_pattern', Collations::patternKey(...), 2);
        self::define($pdo, 'mysql_char_length', static fn (?string $value): ?int => $value === null ? null : mb_strlen(self::characters($value), 'UTF-8'), 1);
        $order = static function (mixed $value, ?int $id = null): mixed {
            // NOCASE compares only up to the first zero. Escape both bytes without changing their order.
            return is_string($value) ? str_replace(["\1", "\0"], ["\1\2", "\1\1"], $id === null ? Accents::fold($value) : Collations::sortKey($value, $id)) : $value;
        };
        self::define($pdo, 'mysql_order', $order, 1);
        self::define($pdo, 'mysql_order', $order, 2);
        // LIKE pattern ESCAPE 'x', for a pattern that is not a literal: see the rewriter.
        self::define($pdo, 'like_escape', [self::class, 'likeEscape'], 2);
        // MATCH (columns) AGAINST (words): see Searches. The class loads at the first search, and the function must not keep its connection alive.
        $connection = \WeakReference::create($pdo);
        self::define($pdo, 'fulltext_match', static fn (mixed ...$arguments): float => FullText::match($connection->get(), ...$arguments), -1);
        // MySQL functions that SQLite lacks: see Calls.
        foreach (self::TEXT_FUNCTIONS as $name => $method) {
            self::define(
                $pdo,
                'mysql_' . $name,
                static fn (?string ...$arguments): ?string => in_array(null, $arguments, true) ? null : self::$method(...$arguments),
                -1,
            );
        }
        self::define($pdo, 'mysql_timestampdiff', self::timestampDiff(...), 3);
        self::define($pdo, 'mysql_to_microseconds', static fn (?string $value): ?string
            => $value !== null && ($date = self::dateParts($value)) !== null ? (string) self::calendarMicroseconds($date) : null, 1);
        // As a number: a text would not have all its digits.
        self::define($pdo, 'mysql_round_double', self::roundDouble(...), 2);
        self::define($pdo, 'mysql_exact', self::exact(...), 1);
        self::define($pdo, 'mysql_double_text', Numbers::floating(...), 1);
        self::define($pdo, 'mysql_double_text', Numbers::floating(...), 2);
        self::define($pdo, 'mysql_decimal_text', static fn (?float $number, int $scale): ?string => $number === null ? null : Numbers::decimal($number, min(30, max(0, $scale))) ?? Numbers::text($number), 2);
        self::define($pdo, 'mysql_store_time', self::storeTime(...), 4);
        self::define($pdo, 'mysql_store_datetime', self::storeDateTime(...), 8);
        self::define($pdo, 'mysql_cut_text', static fn (?string $value, int $bytes): ?string => $value === null ? null : mb_strcut($value, 0, $bytes, 'UTF-8'), 2);
        self::aggregate($pdo, 'mysql_sum_double', self::addDouble(...), static fn (?array $total): ?float => $total[0] ?? null);
        self::aggregate($pdo, 'mysql_avg_double', self::addDouble(...), static fn (?array $total): ?float => $total === null ? null : $total[0] / $total[1]);
        self::locks($pdo);
        self::define($pdo, 'mysql_uuid', self::uuid(...), 0, false);
        self::define($pdo, 'mysql_sysdate', static fn (int $length): string => substr(Dates::now(), 0, $length), 1, false);
        // SQLite's GROUP_CONCAT cannot take DISTINCT and a separator together.
        if ($pdo instanceof \Pdo\Sqlite) {
            $pdo->createAggregate('group_concat_distinct', [self::class, 'collectDistinct'], [self::class, 'joinDistinct']);
        } else {
            $pdo->sqliteCreateAggregate('group_concat_distinct', [self::class, 'collectDistinct'], [self::class, 'joinDistinct']);
        }
    }

    private static function locks(\PDO $pdo): void
    {
        // A named lock belongs to the connection, even across a rollback. A second GET_LOCK needs another release.
        $locks = [];
        $id = spl_object_id($pdo);
        self::define($pdo, 'connection_id', static fn (): int => $id, 0, false);
        self::define($pdo, 'release_all_locks', static function () use (&$locks): int {
            $count = array_sum($locks);
            $locks = [];

            return $count;
        }, 0, false);
        foreach (['get_lock', 'release_lock', 'is_free_lock', 'is_used_lock'] as $action) {
            self::define($pdo, 'mysql_' . $action, static function (?string $name) use (&$locks, $action, $id): ?int {
                if ($name === null || preg_match('~^[\x{0000}-\x{FFFF}]+$~uD', $name) !== 1) {
                    throw new QueryException('Incorrect user-level lock name', '42000', 3057);
                }
                if (mb_strlen($name, 'UTF-8') > 64) {
                    throw new QueryException('User-level lock name should not exceed 64 characters', '42000', 4163);
                }
                $key = self::lower($name);
                if ($action === 'get_lock') {
                    $locks[$key] = ($locks[$key] ?? 0) + 1;

                    return 1;
                }
                if ($action === 'is_free_lock') {
                    return (int) !isset($locks[$key]);
                }
                if (!isset($locks[$key])) {
                    return null;
                }
                if ($action === 'is_used_lock') {
                    return $id;
                }
                if (--$locks[$key] === 0) {
                    unset($locks[$key]);
                }

                return 1;
            }, $action === 'get_lock' ? 2 : 1, false);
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
     * Here a number that is written to such a column is stored as it is. It is that number again.
     *
     * @param string $list See Schema::list().
     */
    public static function position(mixed $value, string $list): ?string
    {
        if ($value === null) {
            return null;
        }
        [$numbers, $lower, $folded] = self::numbers($list);
        $position = 0;
        foreach (array_unique($list[0] === 'e' ? [(string) $value] : explode(',', (string) $value)) as $part) {
            $part = rtrim($part, ' ');
            $number = $numbers[$part] ?? $lower[self::lower($part)] ?? $folded[Accents::fold($part)] ?? null;
            if ($number === null) {
                return is_numeric($value) ? (string) (int) $value : '0';
            }
            $position |= $number;
        }

        return (string) $position;
    }

    /** The implicit default of a NOT NULL ENUM is its first member. */
    public static function enumDefault(string $type): string
    {
        return (string) array_key_first(self::numbers($type)[0]);
    }

    /** Bytes needed for the ordinal of an ENUM or the bits of a SET. */
    public static function listBytes(string $list): int
    {
        $count = count(self::numbers($list)[0]);
        if ($list[0] === 'e') {
            return $count <= 255 ? 1 : 2;
        }

        return $count > 32 ? 8 : intdiv($count + 7, 8);
    }

    /** Whether a number in such a column may be a value of the list or the place of another one, as the 1 of ENUM('0','1'). */
    public static function isAmbiguous(string $list): bool
    {
        [$numbers] = self::numbers($list);
        $last = $list[0] === 'e' ? count($numbers) : (count($numbers) < 63 ? (1 << count($numbers)) - 1 : PHP_INT_MAX);
        foreach ($numbers as $value => $number) {
            // A number that is written has no zeros before it.
            if (is_numeric($value) && $value >= 1 && $value <= $last && $value != $number && preg_match('~^0\d~', (string) $value) !== 1) {
                return true;
            }
        }

        return false;
    }

    /** @return array{array<int|string, int>, array<int|string, int>, array<int|string, int>} The number of each value, the same without minding the case, and without the accents either. */
    private static function numbers(string $list): array
    {
        /** @var array<string, array{array<int|string, int>, array<int|string, int>, array<int|string, int>}> $known */
        static $known = [];

        if (!isset($known[$list])) {
            preg_match_all("~'((?:[^']++|'')*+)'~", $list, $written);
            $numbers = $lower = $folded = [];
            foreach (str_replace("''", "'", $written[1]) as $i => $value) {
                // MySQL takes the spaces at the end away.
                $value = rtrim($value, ' ');
                $numbers[$value] = $list[0] === 'e' ? $i + 1 : 1 << $i;
                // Of two that only differ in that, the first one counts.
                $lower += [(string) self::lower($value) => $numbers[$value]];
                $folded += [Accents::fold($value) => $numbers[$value]];
            }
            $known[$list] = [$numbers, $lower, $folded];
        }

        return $known[$list];
    }

    public static function aggregate(\PDO $pdo, string $name, callable $step, callable $finalize): void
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
        return $value === null ? null : mb_convert_case(self::characters((string) $value, true), MB_CASE_LOWER_SIMPLE, 'UTF-8');
    }

    public static function upper(mixed $value): ?string
    {
        return $value === null ? null : mb_convert_case(self::characters((string) $value, true), MB_CASE_UPPER_SIMPLE, 'UTF-8');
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

    private static function fold(string $text): string
    {
        return mb_strtolower($text, 'UTF-8');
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

    private static function insert(string $value, string $position, string $length, string $replacement): string
    {
        // MySQL checks the position in bytes before counting characters.
        $start = (int) $position - 1;
        if ($start < 0 || $start >= strlen($value)) {
            return $value;
        }
        $length = (int) $length;
        $tail = $length < 0 || $length >= strlen($value) ? '' : mb_substr($value, $start + $length, null, 'UTF-8');

        return mb_substr($value, 0, $start, 'UTF-8') . $replacement . $tail;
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

        if ($pad === '') {
            return null;
        }
        $size = mb_strlen($pad, 'UTF-8');

        return str_repeat($pad, intdiv($missing, $size)) . mb_substr($pad, 0, $missing % $size, 'UTF-8');
    }

    private static function right(string $value, string $length): string
    {
        return (int) $length > 0 ? self::textPart($value, self::characters($value), -(int) $length, null) : '';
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

    private static function findInSet(string $value, string $set, string $collation = ''): string
    {
        // MySQL compares the byte lengths before comparing the items.
        if ($set === '' || strlen($value) > strlen($set)) {
            return '0';
        }
        $key = Collations::listKey($collation);
        if ($key !== null) {
            $wanted = $key($value);
            foreach (explode(',', $set) as $i => $item) {
                if ($key($item) === $wanted) {
                    return (string) ($i + 1);
                }
            }

            return '0';
        }
        if (!Collations::caseSensitive($collation)) {
            $value = self::fold($value);
            $set = self::fold($set);
        }
        $found = array_search($value, explode(',', $set), true);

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

    /** Compound units take consecutive fields as one number, with the sign of a TIME. */
    private static function extractPart(string $unit, string $text): ?string
    {
        $date = Dates::read($text, true);
        if ($unit === 'YEAR_MONTH') {
            return !is_array($date) || $date['date'] === '0000-00-00' ? null : substr($date['date'], 0, 4) . substr($date['date'], 5, 2);
        }
        $time = self::microseconds($date['time'] ?? $text)[0] ?? null;
        if ($time === null) {
            return null;
        }
        $seconds = intdiv(abs($time), 1000000);
        $hour = sprintf('%02d', intdiv($seconds, 3600));
        $dayHour = substr($date['date'] ?? '', -2) . $hour;
        $minute = sprintf('%02d', intdiv($seconds, 60) % 60);
        $second = sprintf('%02d', $seconds % 60);
        $fraction = sprintf('%06d', abs($time) % 1000000);
        $part = match ($unit) {
            'DAY_HOUR' => $dayHour,
            'DAY_MINUTE' => $dayHour . $minute,
            'DAY_SECOND' => $dayHour . $minute . $second,
            'HOUR_MINUTE' => $hour . $minute,
            'HOUR_SECOND' => $hour . $minute . $second,
            'MINUTE_SECOND' => $minute . $second,
            'DAY_MICROSECOND' => $dayHour . $minute . $second . $fraction,
            'HOUR_MICROSECOND' => $hour . $minute . $second . $fraction,
            'MINUTE_MICROSECOND' => $minute . $second . $fraction,
            'SECOND_MICROSECOND' => $second . $fraction,
            'MICROSECOND' => $fraction,
            default => null,
        };

        return $part !== null && $time < 0 ? '-' . $part : $part;
    }

    /** @return array{int, int, int, int, int, int, string}|null Calendar fields after rounding to microseconds. */
    private static function dateParts(string $text): ?array
    {
        $text = trim($text);
        $parts = Dates::parts($text);
        if ($parts === null && preg_match('~^(\d{2})(?:\d{4}(?:\d{6})?|-\d{1,2}-\d{1,2})$~D', $text, $short) === 1) {
            $parts = Dates::parts(($short[1] < 70 ? '20' : '19') . $text);
        }
        if (!is_array($parts)) {
            return null;
        }
        if (isset($parts[6][7])) {
            $fraction = self::roundedMicros(substr($parts[6], 1));
            if ($fraction === 1000000) {
                $next = Dates::parts(gmdate('YmdHis', intdiv(self::dateMicroseconds($parts), 1000000)));

                return is_array($next) ? $next : null;
            }
            $parts[6] = $fraction === 0 ? '' : sprintf('.%06d', $fraction);
        }

        return $parts;
    }

    private static function timestampDiff(?string $unit, ?string $from, ?string $to): ?string
    {
        if ($unit === null || $from === null || $to === null) {
            return null;
        }
        $a = self::dateParts($from);
        $b = self::dateParts($to);
        if ($a === null || $b === null) {
            return null;
        }
        if (isset(self::MICROSECONDS[$unit])) {
            return (string) intdiv(self::calendarMicroseconds($b) - self::calendarMicroseconds($a), self::MICROSECONDS[$unit]);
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

    /** MySQL day 1 is 0000-01-01, a Sunday, and year zero has 365 days. */
    private static function dayNumber(int $year, int $month, int $day): int
    {
        // Count leap days through the most recent February.
        $through = $month < 3 ? $year - 1 : $year;

        return 365 * $year + intdiv($through, 4) - intdiv($through, 100) + intdiv($through, 400)
            + [1 => 0, 31, 59, 90, 120, 151, 181, 212, 243, 273, 304, 334][$month] + $day;
    }

    private static function toDays(string $value): ?string
    {
        $date = self::dateParts($value);

        return $date === null ? null : (string) self::dayNumber($date[0], $date[1], $date[2]);
    }

    private static function toSeconds(string $value): ?string
    {
        $date = self::dateParts($value);

        return $date === null ? null : (string) self::calendarSeconds($date);
    }

    private static function calendarSeconds(array $date): int
    {
        return self::dayNumber($date[0], $date[1], $date[2]) * 86400 + $date[3] * 3600 + $date[4] * 60 + $date[5];
    }

    private static function calendarMicroseconds(array $date): int
    {
        $fraction = $date[6];

        return self::calendarSeconds($date) * 1000000 + ($fraction === '' ? 0 : self::roundedMicros(substr($fraction, 1)));
    }

    private static function fromDays(string $value): ?string
    {
        $day = (int) $value;
        // The server returns the zero date outside its calendar and NULL for an overflow into year 10000.
        if ($day < 366 || $day >= 3652500) {
            return '0000-00-00';
        }

        return $day > 3652424 ? null : gmdate('Y-m-d', ($day - 719528) * 86400);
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
        $cutoff = (($mode & 4) === 4) === $mondayFirst ? 1 : 4;

        $first = self::dayNumber($year, 1, 1);
        $dayOfYear = self::dayNumber($year, $month, $day) - $first;
        $weekday = ($first + ($mondayFirst ? 5 : 6)) % 7;

        if ($month === 1 && $day <= 7 - $weekday && $weekday >= $cutoff) {
            if (!$weekYear) {
                return [$year, 0];
            }
            // The days before week 1 belong to the last week of the year before.
            $length = $first - self::dayNumber(--$year, 1, 1);
            $first -= $length;
            $dayOfYear += $length;
            $weekday = ($weekday + 53 * 7 - $length) % 7;
        }
        $days = $dayOfYear + $weekday - ($weekday >= $cutoff ? 7 : 0);
        if ($weekYear && $days >= 52 * 7) {
            $length = self::dayNumber($year + 1, 1, 1) - $first;
            if (($weekday + $length) % 7 < $cutoff) {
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
        [$year, $month, $day, $hour, $minute, $second, $fraction] = $parts;
        $micro = str_pad(substr($fraction, 1), 6, '0');
        $number = self::dayNumber($year, $month, $day);
        $weekday = ($number + 6) % 7;
        $hour12 = ($hour + 11) % 12 + 1;
        $half = $hour < 12 ? 'AM' : 'PM';

        return (string) preg_replace_callback('~%(.)~su', static fn (array $m): string => match ($m[1]) {
            'a' => substr(self::DAYS[$weekday], 0, 3),
            'b' => substr(self::MONTHS[$month - 1], 0, 3),
            'c' => (string) $month,
            'D' => gmdate('jS', ($day - 1) * 86400),
            'd' => sprintf('%02d', $day),
            'e' => (string) $day,
            'f' => $micro,
            'H' => sprintf('%02d', $hour),
            'h', 'I' => sprintf('%02d', $hour12),
            'i' => sprintf('%02d', $minute),
            'j' => sprintf('%03d', $number - self::dayNumber($year, 1, 1) + 1),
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
            'x' => sprintf('%04d', self::weekOf($year, $month, $day, 3)[0] & 0xffffffff),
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

    private static function unhex(string $value): ?string
    {
        if ($value !== '' && !ctype_xdigit($value)) {
            return null;
        }

        return pack('H*', strlen($value) % 2 ? '0' . $value : $value);
    }

    private static function fromBase64(string $value): ?string
    {
        // MySQL also skips vertical tabs, form feeds and non-breaking spaces.
        $value = str_replace([' ', "\t", "\n", "\r", "\v", "\f", "\xA0"], '', $value);
        if (strlen($value) % 4 !== 0) {
            return null;
        }
        $decoded = base64_decode($value, true);

        return $decoded === false ? null : $decoded;
    }

    private static function toBase64(string $value): string
    {
        return wordwrap(base64_encode($value), 76, "\n", true);
    }

    private static function rightBytes(string $value, string $length): string
    {
        return (int) $length > 0 ? substr($value, -(int) $length) : '';
    }

    private static function substringBytes(string $text, string $position, ?string $length = null): string
    {
        return self::substring($text, $position, $length, true);
    }

    /** Position 0 is before the text, and one before the start of the text finds nothing. */
    public static function substring(string $text, string $position, ?string $length = null, bool $bytes = false): string
    {
        $start = round((float) $position);
        $characters = $bytes ? $text : self::characters($text);
        if ($start === 0.0 || abs($start) > strlen($text) || (!$bytes && $start < 0 && -$start > mb_strlen($characters, 'UTF-8'))) {
            return '';
        }
        $offset = (int) ($start > 0 ? $start - 1 : $start);
        $length = $length === null ? null : (int) max(0, min(strlen($text), round((float) $length)));

        return $bytes ? substr($text, $offset, $length) : self::textPart($text, $characters, $offset, $length);
    }

    /** MySQL counts each malformed byte as one character, but changes case only up to the first one. */
    private static function characters(string $text, bool $prefix = false): string
    {
        if (mb_check_encoding($text, 'UTF-8')) {
            return $text;
        }
        for ($i = 0, $n = strlen($text); $i < $n; ++$i) {
            $lead = ord($text[$i]);
            if ($lead < 0x80) {
                continue;
            }
            $size = $lead < 0xE0 ? 2 : ($lead < 0xF0 ? 3 : 4);
            if (mb_check_encoding(substr($text, $i, $size), 'UTF-8')) {
                $i += $size - 1;
            } elseif ($prefix) {
                return substr($text, 0, $i);
            } else {
                $text[$i] = "\0";
            }
        }

        return $text;
    }

    /** Find the byte offsets on valid UTF-8, then keep the original bytes instead of a substitution character. */
    private static function textPart(string $text, string $characters, int $offset, ?int $length): string
    {
        $part = mb_substr($characters, $offset, $length, 'UTF-8');

        return $text === $characters ? $part : substr($text, strlen(mb_substr($characters, 0, $offset, 'UTF-8')), strlen($part));
    }

    /** Null when one is a time and the other has a date too. */
    public static function timeDiff(string $a, string $b): ?string
    {
        [$from, $to] = [self::microseconds($b), self::microseconds($a)];
        if ($from === null || $to === null || $from[1] !== $to[1]) {
            return null;
        }

        return self::formatTime($to[0] - $from[0], max($from[2], $to[2]));
    }

    private static function formatTime(int $micros, int $precision): string
    {
        $time = min(self::MAX_TIME, abs($micros));
        $seconds = intdiv($time, 1000000);

        return ($micros < 0 ? '-' : '') . sprintf('%02d:%02d:%02d', intdiv($seconds, 3600), intdiv($seconds, 60) % 60, $seconds % 60)
            . self::fraction($time % 1000000, $precision);
    }

    /** A TIME column stores a duration. Digits alone count from the seconds on the right. */
    private static function storeTime(string|int|float|null $value, int $precision, int $strict, int $truncate): ?string
    {
        if ($value === null) {
            return null;
        }
        $text = trim((string) $value);
        if ($precision === 0 && preg_match('~^\d\d:[0-5]\d:[0-5]\d$~D', $text) === 1) {
            return $text;
        }
        if (preg_match('~^\d{14}(?:\.\d+)?$~D', $text) === 1 && is_array($date = Dates::read(substr($text, 0, 14)))) {
            $text = $date['time'] . substr($text, 14);
        } elseif (strlen($text) >= 12 && is_array($date = Dates::read($text))) {
            $text = $date['time'];
        } elseif (!$strict && !is_string($value) && abs($value) > 8385959) {
            // MySQL clips numeric overflow before checking the minute and second fields.
            return self::formatTime($value < 0 ? -self::MAX_TIME : self::MAX_TIME, $precision);
        } elseif (preg_match('~^-?\d+ +\d\d$~D', $text) === 1) {
            $text .= ':00';
        } elseif (!str_contains($text, ':') && preg_match('~^(-?)(\d+|(?=\.\d))(\.\d*)?~', $text, $number) === 1 && (!$strict || $number[0] === $text)) {
            $digits = str_pad($number[2], 6, '0', STR_PAD_LEFT);
            $text = $number[1] . substr($digits, 0, -4) . ':' . substr($digits, -4, 2) . ':' . substr($digits, -2) . ($number[3] ?? '');
        }
        $micros = $text === '' ? 0 : self::duration($text, (bool) $truncate, is_string($value) && !isset($date['time']));
        if ($strict && ($micros === null || abs($micros) > self::MAX_TIME)) {
            throw new QueryException("Incorrect time value: '$value'", '22007', 1292);
        }
        $precision = max(0, min(6, $precision));
        $rounded = self::atPrecision(abs($micros ?? 0), $precision, $truncate);

        return self::formatTime($micros < 0 ? -$rounded : $rounded, $precision);
    }

    private static function atPrecision(int $micros, int $precision, int $truncate): int
    {
        $unit = 10 ** (6 - $precision);

        return intdiv($micros + ($truncate ? 0 : intdiv($unit, 2)), $unit) * $unit;
    }

    /** A literal default is checked once, when the column is defined, even outside strict mode. */
    public static function temporalDefault(\WP_MySQL_On_SQLite $driver, string $type, string $column, string $value, int $precision, bool $text): string
    {
        $value = trim($value);
        $truncate = (int) $driver->is_sql_mode_active('TIME_TRUNCATE_FRACTIONAL');
        if ($type === 'year') {
            $year = ctype_digit($value) ? (int) $value : -1;

            return match (true) {
                $year === 0 => $text && $value !== '0000' ? '2000' : '0000',
                $year > 0 && $year < 70 => (string) (2000 + $year),
                $year >= 70 && $year < 100 => (string) (1900 + $year),
                $year >= 1901 && $year <= 2155 => (string) $year,
                default => throw \WP_SQLite_Information_Schema_Exception::invalid_default_value($column),
            };
        }
        if ($value === '' || ($text && $value === '0' && $type !== 'time')) {
            throw \WP_SQLite_Information_Schema_Exception::invalid_default_value($column);
        }
        try {
            if ($type === 'time') {
                return self::storeTime($value, $precision, 1, $truncate);
            }
            if (!$text && ($parts = Dates::fromNumber($value, true)) !== null) {
                $value = $parts['date'] . ' ' . $parts['time'];
            }
            $strict = $driver->is_sql_mode_active('STRICT_TRANS_TABLES') || $driver->is_sql_mode_active('STRICT_ALL_TABLES');
            $noPartial = $driver->is_sql_mode_active('NO_ZERO_IN_DATE');
            if ($text && !$strict && ($noPartial || $type === 'timestamp')) {
                $parts = Dates::parts($value, true);
                if (is_array($parts) && ($parts[1] === 0 || $parts[2] === 0)) {
                    $value = '0000-00-00';
                }
            }
            return self::storeDateTime(
                $value,
                $precision,
                1,
                $truncate,
                (int) ($strict && $driver->is_sql_mode_active('NO_ZERO_DATE')),
                (int) $noPartial,
                $type,
            );
        } catch (QueryException) {
            throw \WP_SQLite_Information_Schema_Exception::invalid_default_value($column);
        }
    }

    private static function storeDateTime(string|int|float|null $value, int $precision, int $strict, int $truncate, int $noZero, int $noPartial, string $type, int $quoted = 0): ?string
    {
        if ($value === null || ($quoted && $value === 'NULL')) {
            return null;
        }
        if ($precision !== 0) {
            $precision = max(0, min(6, $precision));
        }
        if (is_string($value) && (!$quoted || !is_numeric($value))) {
            if ($quoted) {
                $value = str_starts_with($value, "X'") ? hex2bin(substr($value, 2, -1)) : substr($value, 1, -1);
            }
            // Most INSERT ... SELECT statements copy a day or a whole second already in storage format.
            if (Dates::canonicalDate($value)) {
                if ($type === 'date') {
                    return substr($value, 0, 10);
                }
                $seconds = strlen($value) === 10 ? $value . ' 00:00:00' : $value;
                if ($type !== 'timestamp' || Dates::inTimestampRange($seconds)) {
                    return $precision ? $seconds . '.' . str_repeat('0', $precision) : $seconds;
                }
            }
            $text = trim($value);
        } else {
            // A number can omit its leading zeros: 101 is 2000-01-01, but the string '101' is invalid.
            $parts = Dates::fromNumber((string) $value, true);
            $text = $parts === null ? '' : $parts['date'] . ' ' . $parts['time'];
        }
        if (preg_match('~^(\d\d)(?:\d{4}(?:\d{6}(?:\.\d+)?)?|-\d{1,2}-\d{1,2})\z~', $text, $short) === 1) {
            $text = trim($text, '0-.') === '' ? '0000-00-00' : ($short[1] < 70 ? '20' : '19') . $text;
        }
        $timestamp = $type === 'timestamp';
        $date = Dates::read($text === '0' ? '0000-00-00' : $text, true);
        if (is_array($date)) {
            $day = $date['date'];
            $zero = $day === '0000-00-00';
            $partial = substr($day, 5, 2) === '00' || substr($day, 8) === '00';
            $seconds = $day . ' ' . substr($date['time'], 0, 8);
            $digits = substr($date['time'], 9);
            $micros = self::atPrecision(self::roundedMicros($truncate ? substr($digits, 0, 6) : $digits), $precision, $truncate);
            if ($micros === 1000000 && !$partial) {
                if ($strict && $seconds === '9999-12-31 23:59:59') {
                    throw new QueryException('Datetime function: datetime field overflow', '22008', 1441);
                }
                $seconds = gmdate('Y-m-d H:i:s', strtotime($seconds . ' UTC') + 1);
                $micros = 0;
            }
            if (!($zero ? $noZero : $noPartial && $partial) && $micros < 1000000 && strlen($seconds) === 19
                && (!$timestamp || Dates::inTimestampRange($seconds) || ($zero && $date['time'] === '00:00:00'))) {
                return $type === 'date' ? substr($seconds, 0, 10) : $seconds . self::fraction($micros, $precision);
            }
        }
        if ($strict) {
            $name = $type === 'date' ? 'date' : 'datetime';
            throw new QueryException("Incorrect $name value: '$value'", '22007', 1292);
        }

        return $type === 'date' ? '0000-00-00' : '0000-00-00 00:00:00' . self::fraction(0, $precision);
    }

    /** The date and time that a day has after some time, which can be longer than a day, or negative. */
    public static function timestamp(string $day, string $time): ?string
    {
        [$from, $gone] = [self::microseconds($day), self::microseconds($time)];
        if ($from === null || $gone === null || !$from[1] || $gone[1]) {
            return null;
        }
        $total = $from[0] + $gone[0];
        $fraction = $total % 1000000;
        if ($fraction < 0) {
            // Before 1970, count from the start of the second, too.
            $fraction += 1000000;
        }

        return gmdate('Y-m-d H:i:s', intdiv($total - $fraction, 1000000)) . self::fraction($fraction, max($from[2], $gone[2]));
    }

    private static function fraction(int $fraction, int $digits): string
    {
        return $digits === 0 ? '' : '.' . substr(sprintf('%06d', $fraction), 0, $digits);
    }

    /** @return array{int, bool, int}|null Microseconds, whether there is a date, and the precision written. */
    private static function microseconds(string $text): ?array
    {
        $digits = substr((string) strrchr($text, '.'), 1);
        $precision = min(6, strlen($digits));
        $duration = self::duration($text, false, true);
        if ($duration !== null) {
            return [max(-self::MAX_TIME, min(self::MAX_TIME, $duration)), false, $precision];
        }
        $date = Dates::parts($text);

        return is_array($date) ? [self::dateMicroseconds($date), true, $precision] : null;
    }

    private static function duration(string $text, bool $truncate, bool $timeLiteral): ?int
    {
        if (preg_match('~^(-)?(?:(\d+) +)?(\d+):([0-5]?\d)(?::([0-5]?\d))?(?:\.(\d+))?$~D', $text, $time) !== 1) {
            return null;
        }
        $hours = min(35, (int) $time[2]) * 24 + min(839, (int) $time[3]);
        $seconds = $hours * 3600 + (int) $time[4] * 60 + (int) ($time[5] ?? 0);
        $digits = $time[6] ?? '';
        if ($truncate) {
            $digits = substr($digits, 0, 6);
        } elseif ($timeLiteral && isset($digits[7])) {
            // MySQL 8.4 uses the final extra digit for TIME text and the seventh for datetimes and numbers.
            $digits = substr($digits, 0, 6) . $digits[-1];
        }

        return ($time[1] === '-' ? -1 : 1) * ($seconds * 1000000 + self::roundedMicros($digits));
    }

    private static function roundedMicros(string $digits): int
    {
        return intdiv((int) substr($digits . '0000000', 0, 7) + 5, 10);
    }

    /** @param array{int, int, int, int, int, int, string} $date */
    private static function dateMicroseconds(array $date): int
    {
        [$year, $month, $day, $hour, $minute, $second, $fraction] = $date;
        // gmmktime maps years 0 through 100 to the twentieth or twenty-first century.
        $seconds = $year > 100
            ? gmmktime($hour, $minute, $second, $month, $day, $year)
            : strtotime(sprintf('%04d-%02d-%02d %02d:%02d:%02d UTC', $year, $month, $day, $hour, $minute, $second));

        return $seconds * 1000000 + ($fraction === '' ? 0 : self::roundedMicros(substr($fraction, 1)));
    }
}
