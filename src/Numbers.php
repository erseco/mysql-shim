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
        // Neither depends on the "precision" setting of PHP, which applications change.
        $exact = $exact || abs($number) >= 1e15;
        $text = $exact ? var_export($number, true) : sprintf('%.14e', $number);
        if (preg_match('~^(-?)(\d+)\.?(\d*)(?:e([+-]?\d+))?$~Di', $text, $match) !== 1) {
            return $text;
        }
        [, $sign, $whole, $decimals] = $match;
        $digits = $whole . $decimals;
        $point = strlen($whole) + (int) ($match[4] ?? 0);
        if ($point < -30 || $point > 80) {
            return $text;
        }
        if ($point <= 0) {
            [$digits, $point] = [str_repeat('0', 1 - $point) . $digits, 1];
        }
        $digits = str_pad($digits, $point, '0');
        $whole = ltrim(substr($digits, 0, $point), '0');
        $decimals = rtrim(substr($digits, $point), '0');
        $number = ($whole === '' ? '0' : $whole) . ($decimals === '' ? '' : '.' . $decimals);

        return ($number === '0' ? '' : $sign) . $number;
    }

    /**
     * A number as a DECIMAL with that many digits after the point shows it: 0.1 with two of them is 0.10.
     *
     * @param bool $isRounded Whether more digits than those are rounded away, half away from zero like MySQL.
     *
     * @return string|null Null when it would not be exact: the number has more digits than it may lose, or more than
     *                     the fifteen that a REAL of SQLite holds, so the last ones would be made up.
     */
    public static function decimal(int|float $number, int $scale, bool $isRounded = true): ?string
    {
        if (preg_match('~^(-?)(\d+)\.?(\d*)$~D', is_int($number) ? (string) $number : self::text($number, false), $match) !== 1) {
            return null;
        }
        [, $sign, $whole, $decimals] = $match;
        if (strlen($decimals) > $scale) {
            if (!$isRounded) {
                return null;
            }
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
        if (strlen(ltrim($whole, '0')) + $scale > 15) {
            return null;
        }
        $digits = rtrim($whole . '.' . str_pad($decimals, $scale, '0'), '.');

        return (trim($digits, '0.') === '' ? '' : $sign) . $digits;
    }
}
