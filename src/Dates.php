<?php

declare(strict_types=1);

namespace MysqlSqliteBridge;

/**
 * Reads the dates of a statement like MySQL, and writes them as they are stored.
 *
 * A date is text for SQLite: '2024-01-05', '2024-1-5' and 20240105 are three different
 * values, and a day that does not exist becomes the first ones of the next month.
 */
final class Dates
{
    public static function now(): string
    {
        return (new \DateTimeImmutable('now UTC'))->format('Y-m-d H:i:s.u');
    }

    /** The precision has to agree in the type, DEFAULT and ON UPDATE. */
    public static function columnClock(\WP_Parser_Node $attribute, string $column, string $type, int $precision, bool $update): string
    {
        $digits = (int) $attribute->get_first_descendant_token(\WP_MySQL_Lexer::INT_NUMBER)?->get_value();
        if ($digits !== $precision || !in_array($type, ['datetime', 'timestamp'], true)) {
            if ($update) {
                throw new QueryException("Invalid ON UPDATE clause for '$column' column", 'HY000', 1294);
            }
            throw \WP_SQLite_Information_Schema_Exception::invalid_default_value($column);
        }

        return $precision ? "CURRENT_TIMESTAMP($precision)" : 'CURRENT_TIMESTAMP';
    }

    /** @param array<string, mixed> $column Includes older definitions that omitted the precision in the default. */
    public static function automatic(array $column): bool
    {
        $precision = $column['DATETIME_PRECISION'];

        return $precision > 0 && in_array($column['COLUMN_DEFAULT'], ['CURRENT_TIMESTAMP', "CURRENT_TIMESTAMP($precision)"], true);
    }

    /**
     * @param bool $zeros Whether the month and the day may be zero, which depends on the SQL mode.
     *
     * @return array{date: string, time: string}|false|null Null for a text that is not written as a date, or has
     *                                                      zeros that the mode does not allow, and false for a
     *                                                      date or a time that does not exist.
     */
    public static function read(string $text, bool $zeros = false): array|false|null
    {
        $parts = self::parts($text, $zeros);
        if (!is_array($parts)) {
            return $parts;
        }
        [$year, $month, $day, $hour, $minute, $second, $fraction] = $parts;

        return [
            'date' => sprintf('%04d-%02d-%02d', $year, $month, $day),
            'time' => sprintf('%02d:%02d:%02d', $hour, $minute, $second) . $fraction,
        ];
    }

    /** @return array{int, int, int, int, int, int, string}|false|null Validated fields and the optional fraction, including its point. */
    public static function parts(string $text, bool $zeros = false): array|false|null
    {
        $pattern = ($text[4] ?? '') === '-'
            ? '~^(\d{4})-(\d{1,2})-(\d{1,2})(?:[ T](\d{1,2}):(\d{1,2})(?::(\d{1,2})(\.\d+)?)?)?$~D'
            : '~^(\d{4})(\d\d)(\d\d)(?:(\d\d)(\d\d)(\d\d)(\.\d+)?)?$~D';
        if (preg_match($pattern, $text, $match) !== 1) {
            return null;
        }
        $year = (int) $match[1];
        $month = (int) $match[2];
        $day = (int) $match[3];
        $hour = (int) ($match[4] ?? 0);
        $minute = (int) ($match[5] ?? 0);
        $second = (int) ($match[6] ?? 0);
        if ($hour > 23 || $minute > 59 || $second > 59) {
            return false;
        }
        if ($month === 0 || $day === 0) {
            if (!$zeros) {
                return null;
            }
            if ($month > 12 || $day > 31) {
                return false;
            }
        } elseif (!checkdate($month, $day, $year ?: 1)) {
            return false;
        }

        return [$year, $month, $day, $hour, $minute, $second, isset($match[7]) ? rtrim($match[7], '.0') : ''];
    }

    /**
     * A date to store in a column.
     *
     * @return string|false|null As read(): null leaves the text as it is.
     */
    public static function toStore(string $type, string $text, bool $zeros = false, bool $keepFraction = false): string|false|null
    {
        $date = self::read($text, $zeros);
        if ($date === null && preg_match('~^(\d+):(\d+)(?::(\d+(?:\.\d*)?))?$~D', $text, $match) === 1) {
            // It looks like a time, and it is a date with the year first: most of them do not exist. SQLite would give a day of 2000.
            [, $year, $month, $day] = $match + [3 => ''];
            $date = $day !== '' && (int) ($year . $month . $day) === 0
                ? ['date' => '0000-00-00', 'time' => '00:00:00']
                : self::read((strlen($year) === 2 ? ($year < 70 ? '20' : '19') . $year : str_pad($year, 4, '0', STR_PAD_LEFT)) . "-$month-$day") ?? false;
        }
        if (!is_array($date)) {
            return $date;
        }

        return match ($type) {
            // Round a fractional second before dropping the time, in case the day changes.
            'date' => $keepFraction && str_contains($date['time'], '.') ? $date['date'] . ' ' . $date['time'] : $date['date'],
            'datetime', 'timestamp' => $date['date'] . ' ' . ($keepFraction ? $date['time'] : substr($date['time'], 0, 8)),
            default => null,
        };
    }

    /** An unpadded date or time, a zero date and a fractional second all need conversion. */
    public static function canonicalDate(string $value): bool
    {
        static $last;
        if ($value === $last) {
            return true;
        }
        if (!preg_match('~^[1-9]\d{3}-(?:0[1-9]|1[0-2])-(?:0[1-9]|[12]\d|3[01])(?: (?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d)?$~D', $value)) {
            return false;
        }
        // Only the last three days can depend on the month or the leap year.
        $day = (int) substr($value, 8, 2);
        if ($day > 28 && !checkdate((int) substr($value, 5, 2), $day, (int) $value)) {
            return false;
        }
        $last = $value;

        return true;
    }

    /** A TIMESTAMP is a positive signed 32-bit count of UTC seconds. */
    public static function inTimestampRange(string $seconds): bool
    {
        return $seconds >= '1970-01-01 00:00:01' && $seconds <= '2038-01-19 03:14:07';
    }

    /**
     * A date to compare as text with a column: a DATE has no time, and any other time than
     * midnight comes after it.
     *
     * @param array{date: string, time: string} $date
     */
    public static function compared(string $type, array $date): ?string
    {
        return match ($type) {
            'date' => $date['date'] . ($date['time'] === '00:00:00' ? '' : ' ' . $date['time']),
            'datetime', 'timestamp' => $date['date'] . ' ' . $date['time'],
            default => null,
        };
    }

    /**
     * The date that a number is for MySQL: 20240105 and 240105, maybe with a time in six more digits.
     * To compare it, a month may have 31 days: 20240230 comes after 20240229. Decimals are a part of a second, or nothing
     * without a time.
     *
     * @param string $number As it is written: +20240105, (20240105.0) or 2.0240105e7.
     * @param bool   $zeros  Whether the month and the day may be zero, which depends on the SQL mode.
     *
     * @return array{date: string, time: string}|null
     */
    public static function fromNumber(string $number, bool $zeros): ?array
    {
        $number = trim($number, "+() \t\r\n");
        if (preg_match('~^(?:\d+\.?\d*|\.\d+)e[+-]?\d+$~Di', $number) === 1) {
            $number = sprintf('%.6F', (float) $number);
        }
        if (preg_match('~^(\d+)(?:\.(\d*))?$~D', $number, $match) !== 1) {
            return null;
        }
        $digits = ltrim($match[1], '0');
        $fraction = rtrim($match[2] ?? '', '0');
        if ($digits === '') {
            return $fraction === '' ? ['date' => '0000-00-00', 'time' => '00:00:00'] : null;
        }
        $length = strlen($digits);
        if ($length < 3 || $digits === '100') {
            return null;
        }
        if ($length <= 6 || ($length >= 9 && $length <= 12)) {
            // Two digits for the year, from 1970 to 2069.
            $digits = str_pad($digits, $length <= 6 ? 6 : 12, '0', STR_PAD_LEFT);
            $digits = ((int) substr($digits, 0, 2) < 70 ? '20' : '19') . $digits;
        }
        if (preg_match('~^(\d{4})(\d\d)(\d\d)(?:(\d\d)(\d\d)(\d\d))?$~D', $digits, $match) !== 1) {
            return null;
        }
        [, $year, $month, $day] = $match;
        [$hour, $minute, $second] = [$match[4] ?? '00', $match[5] ?? '00', $match[6] ?? '00'];
        if ($month > 12 || $day > 31 || $hour > 23 || $minute > 59 || $second > 59 || (!$zeros && ((int) $month === 0 || (int) $day === 0))) {
            return null;
        }

        return ['date' => "$year-$month-$day", 'time' => "$hour:$minute:$second" . (isset($match[4]) && $fraction !== '' ? '.' . $fraction : '')];
    }
}
