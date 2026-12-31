<?php

declare(strict_types=1);

namespace MysqlSqliteBridge\Tests;

use MysqlSqliteBridge\Dates;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DatesTest extends TestCase
{
    public function testCanonicalDaysAndWholeSeconds(): void
    {
        foreach (['2024-02-29', '2000-02-29', '2024-02-29 23:59:59', '2024-12-31 00:00:00'] as $valid) {
            self::assertTrue(Dates::canonicalDate($valid), $valid);
        }
        foreach ([
            '2024-2-29', '2023-02-29', '1900-02-29', '2024-06-31', '2024-13-01', '2024-00-01', '2024-01-00',
            'x2024-02-29 12:00:00', '2024-02-29 24:00:00', '2024-02-29 12:00:00.1', "2024-02-29\n",
        ] as $bad) {
            self::assertFalse(Dates::canonicalDate($bad), $bad);
        }
        self::assertTrue(Dates::canonicalDate('2024-12-31 00:00:00'));
    }

    /** @return iterable<string, array{string, array{string, string}|false|null}> */
    public static function dateProvider(): iterable
    {
        yield 'date' => ['2024-01-05', ['2024-01-05', '00:00:00']];
        yield 'without zeros' => ['2024-1-5', ['2024-01-05', '00:00:00']];
        yield 'without zeros, with a time' => ['2024-1-5 1:2:3', ['2024-01-05', '01:02:03']];
        yield 'without seconds' => ['2024-01-05 10:20', ['2024-01-05', '10:20:00']];
        yield 'of ISO 8601' => ['2024-01-05T10:20:30', ['2024-01-05', '10:20:30']];
        yield 'fractions' => ['2024-01-05 10:20:30.250', ['2024-01-05', '10:20:30.25']];
        yield 'no fractions' => ['2024-01-05 10:20:30.000', ['2024-01-05', '10:20:30']];
        yield 'digits' => ['20240105', ['2024-01-05', '00:00:00']];
        yield 'digits with a time' => ['20240105235959', ['2024-01-05', '23:59:59']];
        yield 'leap day' => ['2024-02-29', ['2024-02-29', '00:00:00']];
        yield 'last moment' => ['2024-12-31 23:59:59', ['2024-12-31', '23:59:59']];
        yield 'first year' => ['0000-01-01', ['0000-01-01', '00:00:00']];

        yield 'day that does not exist' => ['2024-02-30', false];
        yield 'leap day of another year' => ['2023-02-29', false];
        yield 'month that does not exist' => ['2024-13-01', false];
        yield 'digits that do not exist' => ['20240230', false];
        yield 'hour that does not exist' => ['2024-01-01 24:00:00', false];
        yield 'minute that does not exist' => ['2024-01-01 23:60:00', false];
        yield 'second that does not exist' => ['2024-01-01 23:59:60', false];

        // The SQL mode decides.
        yield 'zero' => ['0000-00-00', null];
        yield 'zero day' => ['2024-01-00', null];
        yield 'zero month' => ['2024-00-01', null];
        yield 'nothing' => ['', null];
        yield 'text' => ['nonsense', null];
        yield 'text after' => ['2024-01-05 x', null];
        yield 'text before' => ['x2024-01-05', null];
        yield 'line after' => ["2024-01-05\n", null];
        yield 'number' => ['2024010', null];
        yield 'time zone' => ['2024-01-05T10:20:30Z', null];
    }

    /** @param array{string, string}|false|null $expected */
    #[DataProvider('dateProvider')]
    public function testRead(string $text, array|false|null $expected): void
    {
        self::assertSame(is_array($expected) ? array_combine(['date', 'time'], $expected) : $expected, Dates::read($text));
    }

    public function testReadWithZeros(): void
    {
        foreach (['0000-00-00' => '0000-00-00', '2024-1-0' => '2024-01-00', '2024-00-31' => '2024-00-31', '20240000' => '2024-00-00', '2024-12-00' => '2024-12-00', '2024-1-5' => '2024-01-05'] as $text => $date) {
            self::assertSame(['date' => $date, 'time' => '00:00:00'], Dates::read((string) $text, true));
            self::assertSame($date . ' 00:00:00', Dates::toStore('datetime', (string) $text, true));
        }
        foreach (['2024-13-00', '2024-00-32', '2024-02-30', '20240100240000'] as $text) {
            self::assertFalse(Dates::read((string) $text, true));
        }
        self::assertNull(Dates::toStore('date', '2024-01-00'));
    }

    /** @return iterable<string, array{string, bool, array{string, string}|null}> */
    public static function numberProvider(): iterable
    {
        yield 'eight digits' => ['20240105', false, ['2024-01-05', '00:00:00']];
        yield 'fourteen digits' => ['20240105102030', false, ['2024-01-05', '10:20:30']];
        yield 'six digits' => ['240105', false, ['2024-01-05', '00:00:00']];
        yield 'twelve digits' => ['240105102030', false, ['2024-01-05', '10:20:30']];
        yield 'the last year of this century' => ['691231', false, ['2069-12-31', '00:00:00']];
        yield 'the first year of the last one' => ['700101', false, ['1970-01-01', '00:00:00']];
        yield 'the first number that is a date' => ['101', false, ['2000-01-01', '00:00:00']];
        yield 'the same with a time' => ['101000000', false, ['2000-01-01', '00:00:00']];
        yield 'zeros before' => ['000240105', false, ['2024-01-05', '00:00:00']];
        yield 'a day that the month does not have' => ['20240230', false, ['2024-02-30', '00:00:00']];
        yield 'zero' => ['0', false, ['0000-00-00', '00:00:00']];
        yield 'zero day' => ['20240100', false, null];
        yield 'zero day, allowed' => ['20240100', true, ['2024-01-00', '00:00:00']];
        yield 'zero month, allowed' => ['20240001', true, ['2024-00-01', '00:00:00']];
        yield 'a hundred' => ['100', true, null];
        yield 'too small' => ['99', true, null];
        yield 'seven digits' => ['1000101', false, null];
        yield 'fifteen digits' => ['202401051020301', false, null];
        yield 'month' => ['20241301', true, null];
        yield 'day' => ['20240132', true, null];
        yield 'hour' => ['20240105240000', false, null];
        yield 'minute' => ['20240105106000', false, null];
        yield 'second' => ['20240105101060', false, null];
        yield 'negative' => ['-240105', false, null];
        yield 'decimals' => ['240105.5', false, ['2024-01-05', '00:00:00']];
        yield 'a part of a second' => ['20240105102030.250', false, ['2024-01-05', '10:20:30.25']];
        yield 'no part of a second' => ['240105102030.0', false, ['2024-01-05', '10:20:30']];
        yield 'less than one' => ['0.5', true, null];
        yield 'zero with decimals' => ['0.0', false, ['0000-00-00', '00:00:00']];
        yield 'only decimals' => ['.5', false, null];
        yield 'exponent' => ['2.0240105e7', false, ['2024-01-05', '00:00:00']];
        yield 'exponent with a sign' => ['20240105E+0', false, ['2024-01-05', '00:00:00']];
        yield 'too big' => ['1e400', false, null];
        yield 'hexadecimal' => ['0x13E', false, null];
        yield 'more' => ['+20240105', false, ['2024-01-05', '00:00:00']];
        yield 'in parentheses' => ['( 20240105 )', false, ['2024-01-05', '00:00:00']];
    }

    /** @param array{string, string}|null $expected */
    #[DataProvider('numberProvider')]
    public function testFromNumber(string $number, bool $zeros, ?array $expected): void
    {
        self::assertSame($expected === null ? null : array_combine(['date', 'time'], $expected), Dates::fromNumber($number, $zeros));
    }

    public function testWhatAColumnStores(): void
    {
        self::assertSame('2024-01-05', Dates::toStore('date', '2024-1-5 10:20:30'));
        self::assertSame('2024-01-05 00:00:00', Dates::toStore('datetime', '2024-1-5'));
        self::assertSame('2024-01-05 10:20:30', Dates::toStore('timestamp', '20240105102030'));
        self::assertSame('2024-01-05 10:20:30', Dates::toStore('datetime', '2024-01-05 10:20:30.75'));
        self::assertNull(Dates::toStore('varchar', '2024-1-5'));
        self::assertFalse(Dates::toStore('date', '2024-02-30'));
        self::assertNull(Dates::toStore('date', 'nonsense'));
    }

    public function testATextThatLooksLikeATimeIsADateWithTheYearFirst(): void
    {
        foreach (['10:11:12' => '2010-11-12', '69:1:2' => '2069-01-02', '70:01:01' => '1970-01-01', '1:2:3' => '0001-02-03', '123:01:01' => '0123-01-01', '2024:01:05' => '2024-01-05', '0:0:0' => '0000-00-00'] as $text => $date) {
            self::assertSame($date, Dates::toStore('date', $text), $text);
            self::assertSame($date . ' 00:00:00', Dates::toStore('datetime', $text), $text);
        }
        foreach (['10:20:30', '10:20', '0:0', '10:11:12.5', '10:00:12', '12345:01:01'] as $text) {
            self::assertFalse(Dates::toStore('date', $text), $text);
        }
        foreach (['10:', ':10:11', '10:11:12:13', '10:11:12x', "10:11:12\n", 'x10:11:12', '-10:11:12'] as $text) {
            self::assertNull(Dates::toStore('date', $text), $text);
        }
    }

    public function testWhatAColumnIsComparedWith(): void
    {
        self::assertSame('2024-01-05', Dates::compared('date', ['date' => '2024-01-05', 'time' => '00:00:00']));
        // Later than the day itself.
        self::assertSame('2024-01-05 10:20:30', Dates::compared('date', ['date' => '2024-01-05', 'time' => '10:20:30']));
        self::assertSame('2024-01-05 00:00:00', Dates::compared('datetime', ['date' => '2024-01-05', 'time' => '00:00:00']));
        self::assertSame('2024-01-05 00:00:00.5', Dates::compared('timestamp', ['date' => '2024-01-05', 'time' => '00:00:00.5']));
        self::assertNull(Dates::compared('time', ['date' => '2024-01-05', 'time' => '00:00:00']));
    }
}
