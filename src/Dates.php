<?php

declare(strict_types=1);

namespace MysqlShim;

/**
 * Reads the dates of a statement like MySQL, and writes them as they are stored.
 *
 * A date is text for SQLite: '2024-01-05', '2024-1-5' and 20240105 are three different
 * values, and a day that does not exist becomes the first ones of the next month.
 */
final class Dates
{
    /**
     * @return array{date: string, time: string}|false|null Null for a text that is not written as a date,
     *                                                      and false for a date or a time that does not exist.
     */
    public static function read(string $text): array|false|null
    {
        if (preg_match('~^(\d{4})(\d\d)(\d\d)(?:(\d\d)(\d\d)(\d\d))?$~D', $text, $match) !== 1
            && preg_match('~^(\d{4})-(\d{1,2})-(\d{1,2})(?:[ T](\d{1,2}):(\d{1,2})(?::(\d{1,2})(\.\d+)?)?)?$~D', $text, $match) !== 1) {
            return null;
        }
        [, $year, $month, $day] = $match;
        [$hour, $minute, $second] = [$match[4] ?? '0', $match[5] ?? '0', $match[6] ?? '0'];
        if ($hour > 23 || $minute > 59 || $second > 59) {
            return false;
        }
        if ((int) $month === 0 || (int) $day === 0) {
            // Whether a date may have zeros depends on the SQL mode: the translator knows.
            return null;
        }
        if (!checkdate((int) $month, (int) $day, max(1, (int) $year))) {
            return false;
        }

        return [
            'date' => sprintf('%04d-%02d-%02d', $year, $month, $day),
            'time' => sprintf('%02d:%02d:%02d', $hour, $minute, $second) . rtrim($match[7] ?? '', '.0'),
        ];
    }

    /**
     * A date to store in a column.
     *
     * @return string|false|null As read(): null leaves the text as it is.
     */
    public static function toStore(string $type, string $text): string|false|null
    {
        $date = self::read($text);
        if (!is_array($date)) {
            return $date;
        }

        return match ($type) {
            'date' => $date['date'],
            'datetime', 'timestamp' => $date['date'] . ' ' . substr($date['time'], 0, 8),
            default => null,
        };
    }

    /**
     * A date to compare as text with a column: a DATE has no time, and any other time than
     * midnight comes after it.
     */
    public static function toCompare(string $type, string $text): ?string
    {
        $date = self::read($text);

        return is_array($date) ? self::compared($type, $date) : null;
    }

    /** @param array{date: string, time: string} $date */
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
     * To compare it, a month may have 31 days: 20240230 comes after 20240229.
     *
     * @param bool $zeros Whether the month and the day may be zero, which depends on the SQL mode.
     *
     * @return array{date: string, time: string}|null
     */
    public static function fromNumber(string $number, bool $zeros): ?array
    {
        if ($number === '0') {
            return ['date' => '0000-00-00', 'time' => '00:00:00'];
        }
        $digits = ltrim($number, '0');
        $length = strlen($digits);
        if (!ctype_digit($digits) || $length < 3 || $digits === '100') {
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

        return ['date' => "$year-$month-$day", 'time' => "$hour:$minute:$second"];
    }

    /** The DATE_FORMAT() that writes a column as the number MySQL reads in it. */
    public static function asNumber(string $type): ?string
    {
        return ['date' => '%Y%m%d', 'datetime' => '%Y%m%d%H%i%s', 'timestamp' => '%Y%m%d%H%i%s', 'time' => '%H%i%s'][$type] ?? null;
    }
}
