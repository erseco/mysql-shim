<?php

declare(strict_types=1);

namespace MysqlSqliteBridge\Tests;

use MysqlSqliteBridge\Numbers;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NumbersTest extends TestCase
{
    public function testFloatingPointTextSwitchesAtTheMysqlExponentBoundaries(): void
    {
        foreach ([
            [null, null], [0.0, '0'], [-0.0, '0'], [1e-15, '0.000000000000001'], [1e-16, '1e-16'], [-1.23e-20, '-1.23e-20'],
            [999999999999999.0, '999999999999999'], [1e15, '1e15'], [1.234567890123456e15, '1.234567890123456e15'],
            [-1.5e16, '-1.5e16'], [1e99, '1e99'], [INF, 'INF'],
        ] as [$number, $text]) {
            self::assertSame($text, Numbers::floating($number));
        }
    }

    public function testTheWidthOfFloatingPointTextComesFromTheOperand(): void
    {
        foreach ([
            [0.0, 24, '0'], [-0.0, 22, '-0'], [1e15, 24, '1e15'], [1234567890123456.2, 22, '1234567890123456.2'],
            [3.14159265358979e-8, 24, '0.0000000314159265358979'], [3.14159265358979e-8, 22, '3.14159265358979e-8'],
            [-3.0451024625513944e-15, 22, '-3.045102462551394e-15'], [-3.0451024625513944e-15, 24, '-3.0451024625513944e-15'],
            [-0.00012345678901234567, 22, '-1.2345678901234567e-4'], [3.14159265358979e-8, 12, '3.14159e-8'],
            [1e-40, 12, '9.99995e-41'], [1e-7, 12, '0.0000001'], [1e-15, 12, '1e-15'],
            [-0.14463325429531304e-25, 22, '-1.44633254295313e-26'], [1e-300, 22, '1e-300'],
        ] as [$number, $width, $text]) {
            self::assertSame($text, Numbers::floating($number, $width));
        }
    }

    public function testQuotientsTruncateAtAGroupOfNineDigits(): void
    {
        self::assertSame('0.000000000', Numbers::quotient('-0', '7', 0, 0));
        self::assertSame('0.500000000000000000', Numbers::quotient('1.000000', '2', 6, 0));
        self::assertSame('3.333333333', Numbers::quotient('-10', '-3', 0, 0));
        self::assertSame('-6.666666666', Numbers::quotient('20.00', '-3', 2, 0));
        self::assertSame('0.400000000', Numbers::quotient('1', '2.50', 0, 2));
        self::assertSame('0.333333333666666666', Numbers::quotient('1.000000001', '3', 9, 0));
        self::assertSame('0.333333333', Numbers::quotient('1.00000', '3', 5, 0));
        self::assertSame('0.333333333', Numbers::quotient('1', '3.00000', 0, 5));
        self::assertSame('0.500000000000000000', Numbers::quotient('1.000000000', '2.0', 9, 1));
        self::assertSame('0.500000000000000000', Numbers::quotient('1.0', '2.000000000', 1, 9));
        self::assertSame('0.500000000000000000000000000', Numbers::quotient('1.0000000000', '2.0', 10, 1));
        self::assertSame('0.500000000000000000000000000', Numbers::quotient('1.0', '2.0000000000', 1, 10));
        self::assertSame('1.000000000', Numbers::quotient('10', '10', 0, 0));
        $last = intdiv(PHP_INT_MAX, 10);
        self::assertSame('1.000000000', Numbers::quotient((string) $last, (string) $last, 0, 0));
        self::assertNull(Numbers::quotient('1', (string) ($last + 1), 0, 0));
        self::assertSame('15000000000000000000.000000000', Numbers::quotient('30000000000000000000', '2', 0, 0));
        self::assertNull(Numbers::quotient('1', '0', 0, 0));
        self::assertNull(Numbers::quotient('1', (string) PHP_INT_MAX, 0, 0));
    }

    /** @return iterable<string, array{int|float, int, string|null, string|null}> The number, the scale, and what it is with and without rounding. */
    public static function decimalProvider(): iterable
    {
        yield 'zeros are added' => [0.1, 2, '0.10'];
        yield 'a whole number' => [100.0, 2, '100.00'];
        yield 'negative' => [-15.0, 2, '-15.00'];
        yield 'all its digits' => [1234.567891, 6, '1234.567891'];
        yield 'an integer' => [7, 3, '7.000'];
        yield 'a negative integer' => [-3, 1, '-3.0'];
        yield 'zero' => [0, 2, '0.00'];
        yield 'no digits after the point' => [5, 0, '5'];
        yield 'a float without digits after the point' => [5.0, 0, '5'];
        yield 'the digits of a sum' => [0.1 + 0.2, 1, '0.3'];
        yield 'half goes up' => [1.005, 2, '1.01'];
        yield 'half goes up in binary too' => [2.675, 2, '2.68'];
        yield 'half goes away from zero' => [-1.25, 1, '-1.3'];
        yield 'less than half' => [1.994, 2, '1.99'];
        yield 'just less than half' => [1.2349, 2, '1.23'];
        yield 'a nine is carried' => [1.995, 2, '2.00'];
        yield 'every digit is carried' => [9.995, 2, '10.00'];
        yield 'carried into the whole part' => [99.5, 0, '100'];
        yield 'carried from nothing' => [0.999, 2, '1.00'];
        yield 'to a whole number' => [2.5, 0, '3'];
        yield 'to a negative whole number' => [-2.5, 0, '-3'];
        yield 'to zero' => [0.4, 0, '0'];
        yield 'a zero has no sign' => [-0.004, 2, '0.00'];
        yield 'a negative zero' => [-0.0, 2, '0.00'];
        yield 'the smallest that is not zero' => [-0.005, 2, '-0.01'];
        yield 'the noise of a sum' => [0.1 + 0.2 - 0.3, 2, '0.00'];
        yield 'fifteen digits' => [1234567890123.5, 2, '1234567890123.50'];
        // More than fifteen digits are shown when the number is written with fifteen or fewer: the rest are zeros.
        yield 'sixteen digits' => [12345678901234.5, 2, '12345678901234.50'];
        yield 'fifteen digits after the point' => [0.5, 15, '0.500000000000000'];
        yield 'sixteen digits after the point' => [0.5, 16, '0.5000000000000000'];
        yield 'fifteen significant digits after one zero' => [0.061263907036879506, 16, '0.0612639070368795'];
        yield 'fifteen significant digits after three zeros' => [-0.00012345678901234567, 18, '-0.000123456789012346'];
        yield 'sixteen significant digits after one zero' => [0.061263907036879506, 17, null];
        yield 'rounding a product with leading zeros' => [0.1 * 0.1 * 0.1, 17, '0.00100000000000000'];
        yield 'beyond the precision of the product' => [0.1 * 0.1 * 0.1, 18, null];
        yield 'a large float that would show extra digits' => [-60000000000000100.0, 2, '-60000000000000100.00'];
        yield 'fifteen digits in minor units' => [-9999999999999.99, 2, '-9999999999999.99'];
        yield 'precision of the scaled integer at its limit' => [999999999999999.0, 0, '999999999999999'];
        yield 'sixteen digits with the whole one' => [1.5, 15, '1.500000000000000'];
        yield 'a whole number in a wide column' => [42.0, 16, '42.0000000000000000'];
        yield 'an integer in a wide column' => [42, 16, '42.0000000000000000'];
        yield 'a negative number in a wide column' => [-0.5, 16, '-0.5000000000000000'];
        yield 'a tenth in a wide column' => [0.1, 16, '0.1000000000000000'];
        yield 'eleven digits in a wide column' => [1234567890.5, 16, '1234567890.5000000000000000'];
        yield 'fifteen digits in a wide column' => [0.123456789012345, 16, '0.1234567890123450'];
        yield 'fifteen digits and a sign in a wide column' => [-0.123456789012345, 16, '-0.1234567890123450'];
        yield 'sixteen digits in a wide column' => [0.1234567890123456, 16, null];
        yield 'fifteen digits are shown of sixteen' => [1234567890123.456, 2, '1234567890123.46'];
        yield 'fifteen digits after the point are shown of sixteen' => [0.1234567890123456, 15, '0.123456789012346'];
        yield 'an integer that a REAL does not hold' => [9007199254740993, 2, null];
        yield 'the noise of a sum in a wide column' => [0.1 + 0.2, 16, null];
        yield 'the largest integer of a REAL in a wide column' => [9007199254740992.0, 16, null];
        yield 'sixteen digits that end in zero' => [1234567890123450, 0, '1234567890123450'];
        yield 'a round number of sixteen digits' => [1e15, 2, '1000000000000000.00'];
        yield 'a round negative integer of sixteen digits' => [-1000000000000000, 1, '-1000000000000000.0'];
        yield 'fifteen digits after rounding' => [999999999999999.5, 0, null];
        yield 'an integer of sixteen digits' => [1234567890123456, 0, null];
        yield 'an integer of fifteen digits' => [-123456789012345, 0, '-123456789012345'];
        yield 'an exponent' => [1e300, 2, null];
    }

    #[DataProvider('decimalProvider')]
    public function testWritesADecimalWithTheDigitsOfItsScale(int|float $number, int $scale, ?string $text): void
    {
        self::assertSame($text, Numbers::decimal($number, $scale));
    }

    /** @return iterable<string, array{float, string, string}> */
    public static function numberProvider(): iterable
    {
        yield 'sum' => [0.1 + 0.2, '0.30000000000000004', '0.3'];
        yield 'seventeen digits' => [1234567890.1234567, '1234567890.1234567', '1234567890.12346'];
        yield 'third' => [1 / 3, '0.3333333333333333', '0.333333333333333'];
        yield 'whole' => [100.0, '100', '100'];
        yield 'zero' => [0.0, '0', '0'];
        yield 'negative zero' => [-0.0, '0', '0'];
        yield 'negative' => [-2.5, '-2.5', '-2.5'];
        yield 'less than one' => [0.05, '0.05', '0.05'];
        yield 'small' => [0.00001, '0.00001', '0.00001'];
        yield 'small and negative' => [-2.5e-7, '-0.00000025', '-0.00000025'];
        yield 'smallest that is written whole' => [1.5e-30, '0.0000000000000000000000000000015', '0.0000000000000000000000000000015'];
        yield 'too small to expand' => [1e-32, '1.0E-32', '1.00000000000000e-32'];
        yield 'large' => [1e20, '100000000000000000000', '100000000000000000000'];
        // Rounding a whole number would change it.
        yield 'whole number of sixteen digits' => [1234567890123456.0, '1234567890123456', '1234567890123456'];
        yield 'huge' => [1e300, '1.0E+300', '1.0E+300'];
        yield 'infinite' => [INF, 'INF', 'INF'];
        yield 'negative infinity' => [-INF, '-INF', '-INF'];
        yield 'not a number' => [NAN, 'NAN', 'NaN'];
    }

    #[DataProvider('numberProvider')]
    public function testText(float $number, string $exact, string $rounded): void
    {
        $precision = [ini_get('precision'), ini_get('serialize_precision')];
        try {
            // Moodle sets the first one.
            ini_set('precision', '14');
            ini_set('serialize_precision', '6');
            self::assertSame($exact, Numbers::text($number));
            self::assertSame($rounded, Numbers::text($number, false));
        } finally {
            ini_set('precision', $precision[0]);
            ini_set('serialize_precision', $precision[1]);
        }
    }
}
