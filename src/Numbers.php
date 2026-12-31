<?php

declare(strict_types=1);

namespace MysqlSqliteBridge;

/**
 * Writes the numbers of SQLite as text like MySQL.
 */
final class Numbers
{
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
        // The shortest text that reads back as the same number tells how it was written.
        if (strlen(ltrim($whole, '0')) + $scale > 15 && strlen(trim(strtr(self::text($number), ['-' => '', '.' => '']), '0')) > 15) {
            return null;
        }
        $digits = $scale === 0 ? $whole : $whole . '.' . str_pad($decimals, $scale, '0');

        return $sign === '-' && trim($digits, '0.') !== '' ? '-' . $digits : $digits;
    }
}
