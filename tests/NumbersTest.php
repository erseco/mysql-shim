<?php

declare(strict_types=1);

namespace MysqlSqliteBridge\Tests;

use MysqlSqliteBridge\Numbers;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NumbersTest extends TestCase
{
    /** @return iterable<string, array{int|float, int, string|null, string|null}> The number, the scale, and what it is with and without rounding. */
    public static function decimalProvider(): iterable
    {
        yield 'zeros are added' => [0.1, 2, '0.10', '0.10'];
        yield 'a whole number' => [100.0, 2, '100.00', '100.00'];
        yield 'negative' => [-15.0, 2, '-15.00', '-15.00'];
        yield 'all its digits' => [1234.567891, 6, '1234.567891', '1234.567891'];
        yield 'an integer' => [7, 3, '7.000', '7.000'];
        yield 'a negative integer' => [-3, 1, '-3.0', '-3.0'];
        yield 'zero' => [0, 2, '0.00', '0.00'];
        yield 'no digits after the point' => [5, 0, '5', '5'];
        yield 'a float without digits after the point' => [5.0, 0, '5', '5'];
        yield 'the digits of a sum' => [0.1 + 0.2, 1, '0.3', '0.3'];
        yield 'half goes up' => [1.005, 2, '1.01', null];
        yield 'half goes up in binary too' => [2.675, 2, '2.68', null];
        yield 'half goes away from zero' => [-1.25, 1, '-1.3', null];
        yield 'less than half' => [1.994, 2, '1.99', null];
        yield 'just less than half' => [1.2349, 2, '1.23', null];
        yield 'a nine is carried' => [1.995, 2, '2.00', null];
        yield 'every digit is carried' => [9.995, 2, '10.00', null];
        yield 'carried into the whole part' => [99.5, 0, '100', null];
        yield 'carried from nothing' => [0.999, 2, '1.00', null];
        yield 'to a whole number' => [2.5, 0, '3', null];
        yield 'to a negative whole number' => [-2.5, 0, '-3', null];
        yield 'to zero' => [0.4, 0, '0', null];
        yield 'a zero has no sign' => [-0.004, 2, '0.00', null];
        yield 'a negative zero' => [-0.0, 2, '0.00', '0.00'];
        yield 'the smallest that is not zero' => [-0.005, 2, '-0.01', null];
        yield 'the noise of a sum' => [0.1 + 0.2 - 0.3, 2, '0.00', null];
        yield 'fifteen digits' => [1234567890123.5, 2, '1234567890123.50', '1234567890123.50'];
        yield 'sixteen digits' => [12345678901234.5, 2, null, null];
        yield 'fifteen digits after the point' => [0.5, 15, '0.500000000000000', '0.500000000000000'];
        yield 'sixteen digits after the point' => [0.5, 16, null, null];
        yield 'sixteen digits with the whole one' => [1.5, 15, null, null];
        yield 'fifteen digits after rounding' => [999999999999999.5, 0, null, null];
        yield 'an integer of sixteen digits' => [1234567890123456, 0, null, null];
        yield 'an integer of fifteen digits' => [-123456789012345, 0, '-123456789012345', '-123456789012345'];
        yield 'an exponent' => [1e300, 2, null, null];
    }

    #[DataProvider('decimalProvider')]
    public function testWritesADecimalWithTheDigitsOfItsScale(int|float $number, int $scale, ?string $rounded, ?string $whole): void
    {
        self::assertSame($rounded, Numbers::decimal($number, $scale));
        self::assertSame($whole, Numbers::decimal($number, $scale, false));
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
        yield 'large' => [1e20, '100000000000000000000', '100000000000000000000'];
        // Rounding a whole number would change it.
        yield 'whole number of sixteen digits' => [1234567890123456.0, '1234567890123456', '1234567890123456'];
        yield 'huge' => [1e300, '1.0E+300', '1.0E+300'];
        yield 'infinite' => [INF, 'INF', 'INF'];
    }

    #[DataProvider('numberProvider')]
    public function testText(float $number, string $exact, string $rounded): void
    {
        $precision = [ini_get('precision'), ini_get('serialize_precision')];
        try {
            // Moodle sets the first one.
            ini_set('precision', '14');
            self::assertSame($exact, Numbers::text($number));
            self::assertSame($rounded, Numbers::text($number, false));
        } finally {
            ini_set('precision', $precision[0]);
            ini_set('serialize_precision', $precision[1]);
        }
    }
}
