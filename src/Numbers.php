<?php

declare(strict_types=1);

namespace MysqlSqliteBridge;

/**
 * Writes the numbers of SQLite as text like MySQL.
 */
final class Numbers
{
    /** How many fractional digits division adds to the dividend's scale. */
    public const DIVISION = 4;

    /** Text columns have no display width. Functions use 12 characters for FLOAT, 24 for DOUBLE and 22 for expressions. */
    public static function floating(?float $number, ?int $width = null): ?string
    {
        if ($number === null) {
            return null;
        }
        if ($width === 12) {
            // SQLite stores both types in double precision. Round the single-precision value to six digits.
            $single = unpack('f', pack('f', $number))[1];
            if (is_finite($single)) {
                $number = (float) sprintf('%.6H', $single);
            }
        }
        if ($number === 0.0 || !is_finite($number)) {
            return $width === null ? self::text($number) : sprintf('%H', $number);
        }
        $absolute = abs($number);
        if ($absolute >= 1e-15 && ($absolute < 1e15 || ($width !== null && floor($absolute) !== $absolute))) {
            $fixed = self::text($number);
            if ($width === null || strlen($fixed) <= $width) {
                return $fixed;
            }
        }
        $sign = $number < 0 ? '-' : '';
        $parts = explode('E', sprintf('%.*H', -1, $absolute));
        $digits = str_replace('.', '', $parts[0]);
        $exponent = isset($parts[1]) ? (int) $parts[1] : strlen(explode('.', $parts[0])[0]) - strspn($digits, '0') - 1;
        $digits = trim($digits, '0');
        // Reserve a character each for the decimal point and the e.
        $room = $width === null ? PHP_INT_MAX : max(2, $width - strlen($sign) - 2 - strlen((string) $exponent));
        if (strlen($digits) > $room) {
            [$mantissa, $exponent] = explode('e', sprintf('%.*e', $room - 1, $absolute));
            $digits = rtrim($mantissa[0] . substr($mantissa, 2), '0');
        }

        return $sign . $digits[0] . (strlen($digits) > 1 ? '.' . substr($digits, 1) : '') . 'e' . (int) $exponent;
    }

    /** On assignment MySQL keeps whole groups of nine digits of a decimal quotient, before SELECT rounding. */
    public static function quotient(string $left, string $right, int $a, int $b): ?string
    {
        // Trailing fractional zeros affect the scale, but need not enlarge the divisor.
        $short = $b > 0 ? rtrim($right, '0') : $right;
        $divisor = (int) str_replace('.', '', ltrim($short, '-+'));
        // The remainder times ten must fit even on 32-bit PHP.
        if ($divisor === 0 || $divisor > intdiv(PHP_INT_MAX, 10)) {
            return null;
        }
        $groups = max(ceil($a / 9) + ceil($b / 9), ceil(($a + $b + self::DIVISION) / 9));
        $places = (int) $groups * 9;
        $zeros = $places + $b - $a - (strlen($right) - strlen($short));
        $digits = str_replace('.', '', ltrim($left, '-+')) . str_repeat('0', $zeros);
        $answer = '';
        $remainder = 0;
        for ($i = 0; $i < strlen($digits); ++$i) {
            $remainder = $remainder * 10 + (int) $digits[$i];
            $answer .= intdiv($remainder, $divisor);
            $remainder %= $divisor;
        }
        $answer = str_pad(ltrim($answer, '0'), $places + 1, '0', STR_PAD_LEFT);
        $negative = str_starts_with($left, '-') !== str_starts_with($right, '-');

        return ($negative && trim($answer, '0') !== '' ? '-' : '') . substr($answer, 0, -$places) . '.' . substr($answer, -$places);
    }

    /**
     * @param bool $exact Every digit it takes to read the same number again. Without them, 0.1 + 0.2 is
     *                    0.3, as it is for the decimals of MySQL, and not 0.30000000000000004.
     */
    public static function text(float $number, bool $exact = true): string
    {
        // %H uses a dot regardless of locale. Precision -1 keeps every significant digit even if PHP settings change.
        $exact = $exact || abs($number) >= 1e15;
        if ($exact && !is_finite($number)) {
            return var_export($number, true);
        }
        $text = sprintf('%.*H', $exact ? -1 : 15, $number);
        if (!str_contains($text, 'E')) {
            return $text === '-0' ? '0' : $text;
        }
        [$mantissa, $exponent] = explode('E', $text);
        $digits = str_replace(['-', '.'], '', $mantissa);
        $point = 1 + (int) $exponent;
        if ($point < -30 || $point > 80) {
            return $exact ? $text : sprintf('%.14e', $number);
        }
        if ($point <= 0) {
            [$digits, $point] = [str_repeat('0', 1 - $point) . $digits, 1];
        }
        $digits = str_pad($digits, $point, '0');
        $whole = ltrim(substr($digits, 0, $point), '0');
        $decimals = rtrim(substr($digits, $point), '0');

        return ($number < 0 ? '-' : '') . ($whole === '' ? '0' : $whole) . ($decimals === '' ? '' : '.' . $decimals);
    }

    /**
     * A number as a DECIMAL with that many digits after the point shows it: 0.1 with two of them is 0.10. More digits
     * than those are rounded away, half away from zero like MySQL.
     *
     * @return string|null Null when it would not be exact: it would show more than the fifteen digits that a REAL of
     *                     SQLite holds, and the number is not one that is written with fifteen or fewer, like 42 or 0.1,
     *                     so the last ones would be made up.
     */
    public static function decimal(int|float $number, int $scale): ?string
    {
        // A whole number of minor units within fifteen digits needs no rounding.
        if ($scale < 16) {
            $units = $number * (10.0 ** $scale);
            if (abs($units) < 1e15 && (int) $units == $units) {
                return sprintf('%.*F', $scale, $number);
            }
        }
        if (preg_match('~^(-?)(\d+)\.?(\d*)$~D', is_int($number) ? (string) $number : self::text($number, false), $match) !== 1) {
            return null;
        }
        [, $sign, $whole, $decimals] = $match;
        if (strlen($decimals) > $scale) {
            $digits = $whole . substr($decimals, 0, $scale);
            if ($decimals[$scale] >= '5') {
                // One more in the last place. Not as an integer, which has 32 bits in PHP-WASM.
                for ($i = strlen($digits) - 1; $i >= 0 && $digits[$i] === '9'; --$i) {
                    $digits[$i] = '0';
                }
                $digits = $i < 0 ? '1' . $digits : substr_replace($digits, (string) ((int) $digits[$i] + 1), $i, 1);
            }
            [$whole, $decimals] = [substr($digits, 0, strlen($digits) - $scale), substr($digits, strlen($digits) - $scale)];
        }
        // Leading zeros on either side of the point take no significant digits.
        $decimals = str_pad($decimals, $scale, '0');
        if (strlen(ltrim($whole . $decimals, '0')) > 15 && strlen(trim(strtr(self::text($number), ['-' => '', '.' => '']), '0')) > 15) {
            return null;
        }
        $digits = $scale === 0 ? $whole : $whole . '.' . $decimals;

        return $sign === '-' && trim($digits, '0.') !== '' ? '-' . $digits : $digits;
    }
}
