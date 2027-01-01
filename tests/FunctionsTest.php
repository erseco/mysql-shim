<?php

declare(strict_types=1);

namespace MysqlSqliteBridge\Tests;

use MysqlSqliteBridge\Functions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FunctionsTest extends TestCase
{
    private static function value(string $expression): mixed
    {
        $pdo = mysql_shim_test_pdo();
        Functions::register($pdo);

        return $pdo->query('SELECT ' . $expression)->fetchColumn();
    }

    public function testQuotedDatesPreserveTheTypeAndAllDigitsOnOlderPdo(): void
    {
        foreach ([
            'NULL' => null, '101' => '2000-01-01', "'101'" => '0000-00-00', '10100' => '2001-01-00',
            '20240229153000' => '2024-02-29', "X'323032342d30322d3239'" => '2024-02-29',
        ] as $value => $expected) {
            self::assertSame($expected, self::value("mysql_store_datetime(QUOTE($value), 0, 0, 0, 0, 0, 'date', 1)"));
        }
        self::assertSame('2024-02-29 00:00:00.000000', self::value("mysql_store_datetime('2024-02-29', 10, 0, 0, 0, 0, 'datetime', 0)"));
        self::assertSame('2024-02-29 00:00:00', self::value("mysql_store_datetime('2024-02-29', -1, 0, 0, 0, 0, 'datetime', 0)"));
    }

    public function testFoldingAndFormattingKeepTheirSingleArgument(): void
    {
        self::assertSame('eva', self::value("mysql_fold('Éva')"));
        self::assertSame('eva ', self::value("mysql_sort('É' || char(0) || 'VA ')"));
        self::assertSame('1.5', self::value('mysql_double_text(1.5)'));
        self::assertNull(self::value('mysql_double_text(NULL)'));
        self::assertSame('3.14159e-8', self::value('mysql_double_text(3.14159265358979e-8, 12)'));
        self::assertNull(self::value('mysql_double_text(NULL, 24)'));
    }

    public function testLowerAndUpperFoldEveryScript(): void
    {
        self::assertSame('öne ñandú', self::value("LOWER('ÖNE Ñandú')"));
        self::assertSame('ÖNE ÑANDÚ', self::value("UPPER('öne ñandú')"));
        self::assertNull(self::value('LOWER(NULL)'));
        self::assertNull(self::value('UPPER(NULL)'));
        self::assertSame('12', self::value('LOWER(12)'));
        self::assertSame('1.5', self::value('UPPER(1.5)'));
    }

    public function testBitwiseXor(): void
    {
        self::assertSame('9', self::value("bitxor('10', '3')"));
        self::assertSame('5', self::value("bitxor('6', 3)"));
        self::assertSame('0', self::value('bitxor(7, 7)'));
        self::assertSame('4611686018427387905', self::value("bitxor('4611686018427387904', '1')"));
        self::assertNull(self::value('bitxor(NULL, 3)'));
        self::assertNull(self::value('bitxor(3, NULL)'));
    }

    public function testMysqlComparison(): void
    {
        $compare = static fn (string $left, string $right): mixed => self::value(
            "mysql_compare(quote($left), $right)",
        );

        // A number against a string that holds a number: by value.
        self::assertSame(0, $compare('3', "'3'"));
        self::assertSame(1, $compare('10', "'9'"));
        self::assertSame(-1, $compare('2', "'10'"));
        self::assertSame(0, $compare('1.5', "'1.50'"));
        self::assertSame(-1, $compare('1.25', "'1.5'"));
        self::assertSame(0, $compare('12', "'12abc'"));
        self::assertSame(0, $compare('0', "'abc'"));
        self::assertSame(1, $compare('9007199254740993', "'9007199254740992'"));
        self::assertSame(-1, $compare('9007199254740992', "'9007199254740993'"));
        self::assertSame(0, $compare('3000000000', "' 3000000000 '"));
        self::assertSame(-1, $compare('-5', "'-4'"));
        self::assertSame(0, $compare('7', '7'));
        self::assertSame(0, $compare('1e30', "'1e30'"));
        // Two strings: as strings.
        self::assertSame(0, $compare("'12'", "'12'"));
        self::assertSame(-1, $compare("'012'", "'12'"));
        self::assertSame(1, $compare("'9'", "'10'"));
        self::assertSame(1, $compare("'b'", "'a'"));
        self::assertSame(1, $compare("x'62'", "'a'"));
        self::assertSame(0, $compare("'it''s'", "'it''s'"));
        self::assertSame(-1, $compare("x''", "'a'"));
        // NULL is unknown.
        self::assertNull($compare('NULL', "'1'"));
        self::assertNull($compare('1', 'NULL'));
    }

    public function testMysqlComparisonWithARange(): void
    {
        $between = static fn (string $left, string $low, string $high): mixed => self::value(
            "mysql_compare(quote($left), $low, $high)",
        );

        self::assertSame(-1, $between('4', "'5'", "'10'"));
        self::assertSame(0, $between('5', "'5'", "'10'"));
        self::assertSame(0, $between('7', "'5'", "'10'"));
        self::assertSame(0, $between('10', "'5'", "'10'"));
        self::assertSame(1, $between('11', "'5'", "'10'"));
        // As strings, "7" is after "10".
        self::assertSame(1, $between("'7'", "'10'", "'5'"));
        self::assertSame(0, $between("'3'", "'10'", "'5'"));
        // Nothing is inside a range that ends before it starts.
        self::assertSame(1, $between('7', "'5'", "'3'"));
        self::assertSame(1, $between('5', "'5'", "'3'"));
        self::assertSame(-1, $between('4', "'5'", "'3'"));
        self::assertNull($between('NULL', "'1'", "'2'"));
    }

    /** @return iterable<string, array{string, string|null}> */
    public static function textFunctionProvider(): iterable
    {
        yield 'null in any argument' => ["mysql_lpad('a', NULL, '0')", null];
        yield 'odd number of hex digits' => ["mysql_unhex('0F1')", "\x00\xF1"];
        yield 'invalid hex digit' => ["mysql_unhex('0g')", null];
        yield 'base64 whitespace' => ["mysql_from_base64(CAST(x'59090a0b0c0d20a0513d3d' AS TEXT))", 'a'];
        yield 'incomplete base64' => ["mysql_from_base64('YQ')", null];
        yield 'invalid base64' => ["mysql_from_base64('YQ##')", null];
        yield 'base64 zero byte' => ["mysql_to_base64(x'00')", 'AA=='];
        yield 'sha2 default length' => ["mysql_sha2('a', '0')", hash('sha256', 'a')];
        yield 'sha2 224' => ["mysql_sha2('a', '224')", hash('sha224', 'a')];
        yield 'sha2 384' => ["mysql_sha2('a', '384')", hash('sha384', 'a')];
        yield 'sha2 of another length' => ["mysql_sha2('a', '100')", null];
        yield 'substring_index past the end' => ["mysql_substring_index('a.b', '.', '5')", 'a.b'];
        yield 'substring_index past the start' => ["mysql_substring_index('a.b', '.', '-5')", 'a.b'];
        yield 'substring_index with a long delimiter' => ["mysql_substring_index('a--b--c', '--', '-1')", 'c'];
        yield 'lpad to nothing' => ["mysql_lpad('a', '0', '0')", ''];
        yield 'lpad to a negative length' => ["mysql_lpad('a', '-1', '0')", null];
        yield 'lpad to the same length' => ["mysql_lpad('ab', '2', '')", 'ab'];
        yield 'lpad with nothing' => ["mysql_lpad('ab', '3', '')", null];
        yield 'lpad with part of the padding' => ["mysql_lpad('ñ', '4', 'xy')", 'xyxñ'];
        yield 'rpad to a negative length' => ["mysql_rpad('a', '-1', '0')", null];
        yield 'rpad cuts' => ["mysql_rpad('año', '2', '0')", 'añ'];
        yield 'rpad with part of the padding' => ["mysql_rpad('ñ', '4', 'xy')", 'ñxyx'];
        yield 'right of a negative length' => ["mysql_right('abc', '-1')", ''];
        yield 'reverse of accents' => ["mysql_reverse('año')", 'oña'];
        yield 'locate ignores case' => ["mysql_locate('Ñ', 'año ñu')", '2'];
        yield 'locate from a position' => ["mysql_locate('ñ', 'año ñu', '3')", '5'];
        yield 'locate at the position' => ["mysql_locate('o', 'año', '3')", '3'];
        yield 'locate from before the start' => ["mysql_locate('a', 'abc', '0')", '0'];
        yield 'locate from past the end' => ["mysql_locate('a', 'abc', '5')", '0'];
        yield 'locate nothing just past the end' => ["mysql_locate('', 'abc', '4')", '4'];
        yield 'locate what is not there' => ["mysql_locate('x', 'abc')", '0'];
        yield 'find_in_set ignores case' => ["mysql_find_in_set('B', 'a,b')", '2'];
        yield 'find_in_set in an empty list' => ["mysql_find_in_set('', '')", '0'];
        yield 'find_in_set of an empty item' => ["mysql_find_in_set('', 'a,,b')", '2'];
        yield 'find_in_set is not numeric' => ["mysql_find_in_set('1', '01,1')", '2'];
        yield 'truncate keeps large numbers' => ["mysql_truncate('12345678901234567.899', '1')", '12345678901234567.80'];
        yield 'truncate an exponent' => ["mysql_truncate('1.5e3', '0')", '1500.0'];
        yield 'truncate a small number' => ["mysql_truncate('.57', '1')", '0.50'];
        yield 'truncate more digits than there are' => ["mysql_truncate('99', '-3')", '0'];
        yield 'truncate to tens' => ["mysql_truncate('-199', '-1')", '-190'];
        yield 'truncate text' => ["mysql_truncate('abc', '1')", '0.0'];
        yield 'unknown date part' => ["mysql_extract_part('UNKNOWN', '-01:00:00')", null];
        yield 'the sign and all six digits' => ["mysql_extract_part('MICROSECOND', '-00:00:00.000001')", '-000001'];
        yield 'zero time' => ["mysql_extract_part('DAY_SECOND', '00:00:00')", '000000'];
        yield 'a date with no day' => ["mysql_extract_part('YEAR_MONTH', '2024-10-00')", '202410'];
        yield 'timestampdiff trims both dates' => ["mysql_timestampdiff('MICROSECOND', ' 2024-01-01 ', ' 2024-01-01 00:00:00.100009 ')", '100009'];
        yield 'timestampdiff without a unit' => ["mysql_timestampdiff(NULL, '2024-01-01', '2024-01-02')", null];
        yield 'timestampdiff without a start' => ["mysql_timestampdiff('YEAR', NULL, '2024-01-02')", null];
        yield 'timestampdiff without an end' => ["mysql_timestampdiff('YEAR', '2024-01-01', NULL)", null];
        yield 'timestampdiff before year 101' => ["mysql_timestampdiff('MICROSECOND', '0100-01-01 01:02:03.33', '0101-01-01 01:02:03.33')", '31536000000000'];
        yield 'timestampdiff counts no leap day in year zero' => ["mysql_timestampdiff('DAY', '0000-02-28', '0000-03-01')", '1'];
        yield 'timestampdiff counts backwards to year zero' => ["mysql_timestampdiff('DAY', '0000-03-01', '0000-02-28')", '-1'];
        yield 'timestampdiff counts a full leap day' => ["mysql_timestampdiff('DAY', '2024-02-28', '2024-03-01')", '2'];
        yield 'timestampdiff rounds before comparing months' => ["mysql_timestampdiff('MONTH', '2024-01-01 00:00:00.0000004', '2024-02-01')", '1'];
        yield 'timestampdiff compares fractions both ways' => ["mysql_timestampdiff('MONTH', '2024-02-01 00:00:00.0000004', '2024-01-01 00:00:00.0000005')", '0'];
        yield 'timestampdiff rejects a bad time' => ["mysql_timestampdiff('SECOND', '2024-01-01', '2024-01-01 25:00:00')", null];
        yield 'timestampdiff rejects a time alone' => ["mysql_timestampdiff('MICROSECOND', '01:02:03', '2024-01-01')", null];
        yield 'date_format trims spaces' => ["mysql_date_format(' 2024-01-05 10:20:30.1234567 ', '%f')", '123457'];
        yield 'week trims spaces' => ["mysql_week(' 2024-01-07 ')", '1'];
        yield 'timestampdiff counts a rounded month' => ["mysql_timestampdiff('MONTH', '2024-02-01', '2024-02-29 23:59:59.9999999')", '1'];
        yield 'a seventh digit can start the next month' => ["mysql_date_format('2024-02-29 23:59:59.9999999', '%Y-%m-%d %H:%i:%s.%f')", '2024-03-01 00:00:00.000000'];
        yield 'rounds up to Sunday' => ["mysql_week('2024-01-06 23:59:59.9999999')", '1'];
        yield 'six digits stay the same' => ["mysql_date_format('2024-02-29 23:59:59.999999', '%f')", '999999'];
        yield 'the last date cannot roll over' => ["mysql_timestampdiff('MICROSECOND', '2024-02-01', '9999-12-31 23:59:59.9999999')", null];
        yield 'timestampdiff of what is not a date' => ["mysql_timestampdiff('DAY', 'x', '2024-01-01')", null];
        yield 'timestampdiff to what is not a date' => ["mysql_timestampdiff('DAY', '2024-01-01', '2024-02-31')", null];
        yield 'timestampdiff backwards in months' => ["mysql_timestampdiff('MONTH', '2024-03-15', '2024-01-16')", '-1'];
        yield 'timestampdiff counts the time' => ["mysql_timestampdiff('MONTH', '2024-01-15 10:00:00', '2024-02-15 09:59:59')", '0'];
        yield 'timestampdiff of a full month' => ["mysql_timestampdiff('MONTH', '2024-01-15 10:00:00', '2024-02-15 10:00:00')", '1'];
        yield 'timestampdiff in years' => ["mysql_timestampdiff('YEAR', '2000-01-01', '2024-01-01')", '24'];
        yield 'before the first year' => ['mysql_from_days(365)', '0000-00-00'];
        yield 'the day after 9999' => ['mysql_from_days(3652425)', null];
        yield 'before the overflow cutoff' => ['mysql_from_days(3652499)', null];
        yield 'past the overflow cutoff' => ['mysql_from_days(3652500)', '0000-00-00'];
        yield 'no leap day in year zero' => ["mysql_to_days('0000-03-01')", '60'];
        yield 'no leap day in year 100' => ["mysql_to_days('0100-03-01')", '36584'];
        yield 'leap day in year 2000' => ["mysql_to_days('2000-12-31')", '730850'];
        yield 'two-digit year before the cutoff' => ["mysql_to_days('690101')", '755688'];
        yield 'two-digit year at the cutoff' => ["mysql_to_days('700101')", '719528'];
        yield 'short year with an impossible date' => ["mysql_to_seconds('230229')", null];
        yield 'a date before the epoch' => ["mysql_to_seconds(' 1970-01-01  ')", '62167219200'];
        yield 'week of what is not a date' => ["mysql_week('x')", null];
        yield 'str_to_date with a two-digit year' => ["mysql_str_to_date('70-01-02', '%y-%m-%d')", '1970-01-02'];
        yield 'str_to_date with a two-digit year of this century' => ["mysql_str_to_date('69-01-02', '%y-%m-%d')", '2069-01-02'];
        yield 'str_to_date with noon' => ["mysql_str_to_date('2024-01-02 12:05 PM', '%Y-%m-%d %h:%i %p')", '2024-01-02 12:05:00'];
        yield 'str_to_date with midnight' => ["mysql_str_to_date('2024-01-02 12:05 am', '%Y-%m-%d %h:%i %p')", '2024-01-02 00:05:00'];
        yield 'str_to_date with only a time' => ["mysql_str_to_date('10:20:30', '%T')", '10:20:30'];
        yield 'str_to_date with microseconds' => ["mysql_str_to_date('10:20:30.5', '%H:%i:%s.%f')", '10:20:30.500000'];
        yield 'str_to_date with the name of a month' => ["mysql_str_to_date('december 24 2026', '%M %d %Y')", '2026-12-24'];
        yield 'str_to_date with a specifier it cannot read' => ["mysql_str_to_date('1', '%q')", null];
        yield 'str_to_date with the same specifier twice' => ["mysql_str_to_date('1 1', '%d %d')", null];
        yield 'str_to_date without a date' => ["mysql_str_to_date('%', '%%')", null];
        yield 'str_to_date with a month that does not exist' => ["mysql_str_to_date('2024-13-01', '%Y-%m-%d')", null];
        yield 'str_to_date with month zero' => ["mysql_str_to_date('2024-00-01', '%Y-%m-%d')", null];
        yield 'str_to_date with a day that does not exist' => ["mysql_str_to_date('2024-01-32', '%Y-%m-%d')", null];
        yield 'str_to_date with day zero' => ["mysql_str_to_date('2024-01-00', '%Y-%m-%d')", null];
        yield 'str_to_date with a minute that does not exist' => ["mysql_str_to_date('10:60', '%H:%i')", null];
        yield 'str_to_date with a second that does not exist' => ["mysql_str_to_date('10:10:60', '%T')", null];
        yield 'str_to_date with an hour that does not exist' => ["mysql_str_to_date('24:10', '%H:%i')", null];
        yield 'lpad with accents' => ["mysql_lpad('a', '4', 'ñü')", 'ñüña'];
        yield 'locate at the end of a text with accents' => ["mysql_locate('ñ', 'ñandúñ', '6')", '6'];
        yield 'locate past the end of a text with accents' => ["mysql_locate('', 'ñandúñ', '8')", '0'];
        yield 'truncate text before a number' => ["mysql_truncate('x12.5', '0')", '0.0'];
        yield 'timestampdiff of text before a date' => ["mysql_timestampdiff('DAY', 'x2024-01-01', '2024-01-02')", null];
        yield 'timestampdiff of a date without a month' => ["mysql_timestampdiff('DAY', '2024-00-01', '2024-01-02')", null];
        yield 'str_to_date with the last minute' => ["mysql_str_to_date('23:59:59', '%T')", '23:59:59'];
        yield 'str_to_date with only an hour' => ["mysql_str_to_date('7', '%H')", '07:00:00'];
        yield 'str_to_date with a sign that means something in a pattern' => ["mysql_str_to_date('2024.01(05)', '%Y.%m(%d)')", '2024-01-05'];
        yield 'str_to_date that is not a pattern' => ["mysql_str_to_date('2024x01x05', '%Y.%m.%d')", null];
        yield 'str_to_date without a day' => ["mysql_str_to_date('2024-01', '%Y-%m')", null];
        yield 'date_format of what is not a date' => ["mysql_date_format('x', '%Y')", null];
        yield 'date_format of a date with microseconds' => ["mysql_date_format('2024-01-05 10:20:30.25', '%f')", '250000'];
        yield 'date_format with text' => ["mysql_date_format('2024-01-05', 'día %e de %M')", 'día 5 de January'];
    }

    #[DataProvider('textFunctionProvider')]
    public function testMysqlFunctions(string $call, ?string $expected): void
    {
        self::assertSame($expected, self::value($call));
    }

    public function testUuid(): void
    {
        $uuid = self::value('mysql_uuid()');

        self::assertMatchesRegularExpression('~^[0-9a-f]{8}-[0-9a-f]{4}-1[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$~D', $uuid);
        self::assertNotSame($uuid, self::value('mysql_uuid()'));

        $pdo = mysql_shim_test_pdo();
        Functions::register($pdo);
        $variants = [];
        for ($i = 0; $i < 200; ++$i) {
            $variants[$pdo->query('SELECT mysql_uuid()')->fetchColumn()[19]] = true;
        }
        ksort($variants, SORT_STRING);
        self::assertSame('89ab', implode('', array_keys($variants)));
    }

    public function testLikeEscape(): void
    {
        self::assertSame('a\\_b\\%c', self::value("like_escape('a|_b|%c', '|')"));
        self::assertSame('100\\|', self::value("like_escape('100||', '|')"));
        self::assertSame('c:\\\\dir\\%', self::value("like_escape('c:\\dir!%', '!')"));
        self::assertSame('%x_', self::value("like_escape('%x_', '|')"));
        self::assertSame('x|', self::value("like_escape('x|', '|')"));
        self::assertSame('', self::value("like_escape('', '|')"));
        self::assertSame('5\\%', self::value("like_escape(5 || '0%', 0)"));
        self::assertNull(self::value("like_escape(NULL, '|')"));
        self::assertNull(self::value("like_escape('a', NULL)"));
    }

    public function testDistinctGroupConcat(): void
    {
        $pdo = mysql_shim_test_pdo();
        Functions::register($pdo);
        $pdo->exec('CREATE TABLE t (g INTEGER, v)');
        $pdo->exec("INSERT INTO t VALUES (1, 'b'), (1, 'a'), (1, 'b'), (1, NULL), (1, 'C'), (2, 10), (2, 9), (2, 10), (3, NULL)");
        $one = static fn (string $sql): mixed => $pdo->query($sql)->fetchColumn();

        self::assertSame('b|a|C', $one("SELECT group_concat_distinct(v, '|') FROM t WHERE g = 1"));
        self::assertSame('b,a,C', $one('SELECT group_concat_distinct(v) FROM t WHERE g = 1'));
        self::assertSame('a, b, C', $one("SELECT group_concat_distinct(v, ', ', 'ASC') FROM t WHERE g = 1"));
        self::assertSame('C, b, a', $one("SELECT group_concat_distinct(v, ', ', 'desc') FROM t WHERE g = 1"));
        self::assertSame('9-10', $one("SELECT group_concat_distinct(v, '-', 'ASC') FROM t WHERE g = 2"));
        self::assertSame('10-9', $one("SELECT group_concat_distinct(v, '-', 'DESC') FROM t WHERE g = 2"));
        self::assertNull($one("SELECT group_concat_distinct(v, '-') FROM t WHERE g = 3"));
        self::assertNull($one("SELECT group_concat_distinct(v, '-') FROM t WHERE g = 4"));
        self::assertSame(
            [[1, 'a/b/C'], [2, '9/10'], [3, null]],
            $pdo->query("SELECT g, group_concat_distinct(v, '/', 'ASC') FROM t GROUP BY g ORDER BY g")->fetchAll(\PDO::FETCH_NUM),
        );
    }

    public function testSysdateCannotBeUsedInAnIndex(): void
    {
        $pdo = mysql_shim_test_pdo();
        Functions::register($pdo);
        $pdo->exec('CREATE TABLE t (a TEXT)');
        $this->expectException(\PDOException::class);
        $pdo->exec('CREATE INDEX by_time ON t (mysql_sysdate(26))');
    }

    public function testFunctionsCanBeUsedInIndexes(): void
    {
        $pdo = mysql_shim_test_pdo();
        Functions::register($pdo);
        $pdo->exec('CREATE TABLE t (a TEXT, b INTEGER)');

        // SQLite only accepts deterministic functions in an index.
        $pdo->exec('CREATE INDEX t_a ON t (LOWER(a))');
        $pdo->exec('CREATE INDEX t_u ON t (UPPER(a))');
        $pdo->exec("INSERT INTO t VALUES ('ÁB', 2)");

        self::assertSame('ÁB', $pdo->query("SELECT a FROM t WHERE LOWER(a) = 'áb'")->fetchColumn());
    }

    public function testRound(): void
    {
        foreach ([
            ["'2.675', 2", '2.68'], ["'1.005', 2", '1.01'], ["'-2.5'", '-3'], ["'2.4'", '2'], ["'1234', -2", '1200'], ["'1250', '-2'", '1300'],
            // Longer than what a float keeps.
            ["'9007199254740993', 2", '9007199254740993'], ["' 7 '", '7'], ["'-7'", '-7'], ["'abc'", '0'], ["'1.5', NULL", null], ['NULL, 1', null],
            ["'0.1234567890123456789', 40", '0.12345678901234568'],
        ] as [$arguments, $expected]) {
            self::assertSame($expected, self::value('mysql_round(' . $arguments . ')'), $arguments);
        }
        // What MySQL and MariaDB give for a DOUBLE.
        foreach (['1.005, 2' => '1', '2.675, 2' => '2.68', '0.125, 2' => '0.12', '0.375, 2' => '0.38', '2.5, 0' => '2', '3.5, 0' => '4', '-2.5, 0' => '-2', '-3.5, 0' => '-4',
            '1250.0, -2' => '1200', '123456789.0, -5' => '123500000', '1.26, 1' => '1.3', 'NULL, 2' => null, '1.5, NULL' => null] as $arguments => $expected) {
            self::assertSame($expected, self::value('mysql_round_double(' . $arguments . ')'), $arguments);
        }
        self::assertSame(1e300, (float) self::value('mysql_round_double(1e300, 30)'));
        self::assertSame([0.3, 41152263.05, 0.333333333333333, null], array_map(self::value(...), ['mysql_exact(0.1 + 0.2)', 'mysql_exact(123456789.15 / 3)', 'mysql_exact(1.0 / 3)', 'mysql_exact(NULL)']));
    }

    public function testDecimalText(): void
    {
        self::assertSame('1.' . str_repeat('0', 30), self::value('mysql_decimal_text(1, 31)'));
        self::assertSame('-2', self::value('mysql_decimal_text(-1.50, -1)'));
        self::assertSame('0.30000000000000004', self::value('mysql_decimal_text(0.1 + 0.2, 17)'));
        self::assertNull(self::value('mysql_decimal_text(NULL, 2)'));
    }

    public function testNumbersAreRoundedAndStringsAreCut(): void
    {
        foreach ([
            '55.5' => '56', '54.4' => '54', '-1.5' => '-2', '7' => '7', '9223372036854775807' => '9223372036854775807',
            "'55.9'" => '55', "' -12abc'" => '-12', "'3.9e5'" => '3', "'abc'" => '0', "''" => '0', 'NULL' => null,
        ] as $value => $expected) {
            self::assertSame($expected, self::value('mysql_signed(quote(' . $value . '))'), (string) $value);
        }
    }

    public function testMalformedCharactersKeepTheirBytesWhenSliced(): void
    {
        $text = "é\xFFa\0\x80👍は";
        self::assertSame('É', Functions::upper($text));
        self::assertSame("a\0é👍は", Functions::lower("A\0É👍は\xC0B"));
        self::assertSame("\x80👍", Functions::substring($text, '-3', '2'));
        self::assertSame('', Functions::substring($text, '-8'));
        self::assertSame("\xC3A", Functions::substring("\xC3Aé\xFF", '1', '2'));
        self::assertSame("\x80", Functions::substring("\x80é", '1', '1'));
        self::assertSame('अ', Functions::upper("अ\xFFb"));
        self::assertSame('é', Functions::substring("\xE0\x80\x80é", '4', '1'));
        self::assertSame(7, self::value("mysql_char_length(x'FFEDB08000C3A961')"));
        self::assertSame('80C3A9', self::value("hex(mysql_right(x'F0808080C3A9', 2))"));
        self::assertSame('F4908040', self::value("hex(mysql_right(x'F4908040', 8))"));
    }

    public function testSubstring(): void
    {
        foreach ([
            "'ñandú', '1'" => 'ñandú', "'ñandú', '2'" => 'andú', "'ñandú', '2', '3'" => 'and', "'ñandú', '-2'" => 'dú', "'ñandú', '-5', '1'" => 'ñ',
            "'ñandú', '5'" => 'ú', "'ñandú', '5', '9'" => 'ú',
            // Outside of the text.
            "'ñandú', '0'" => '', "'ñandú', '6'" => '', "'ñandú', '-6'" => '', "'ñandú', '1', '0'" => '', "'ñandú', '1', '-1'" => '',
            // Rounded.
            "'ñandú', '1.5'" => 'andú', "'ñandú', '1', '1.5'" => 'ña', "'ñandú', '1.4', '1.4'" => 'ñ',
        ] as $arguments => $expected) {
            self::assertSame($expected, self::value('mysql_substring(' . $arguments . ')'), $arguments);
        }
        self::assertNull(self::value("mysql_substring('a', NULL)"));
        self::assertNull(self::value("mysql_substring('a', '1', NULL)"));
        self::assertSame('C3', self::value("hex(mysql_substring_bytes('é', -2, 1))"));
        self::assertSame('', self::value("mysql_right_bytes('é', 0)"));
        self::assertSame('A9', self::value("hex(mysql_right_bytes('é', 1))"));
        self::assertNull(self::value("mysql_right_bytes('é', NULL)"));
    }

    public function testTimeDiff(): void
    {
        foreach ([
            ['10:00:00', '08:30:00', '01:30:00'], ['08:30:00', '10:00:00', '-01:30:00'], ['100:00:01', '0:00', '100:00:01'], ['-1:00:00', '1:00:05', '-02:00:05'],
            ['2024-01-10 00:00:00', '2024-01-01 00:00:00', '216:00:00'], ['2024-01-01 00:00:00', '2024-01-10 00:00:01', '-216:00:01'],
            ['2024-01-01', '2023-12-31 23:59:59', '00:00:01'], ['10:00:00', '10:00:00', '00:00:00'], ['10:00:00.75', '09:00:00', '01:00:00.75'],
            ['01:00:00.1', '00:59:59.001', '00:00:01.099'], ['-00:00:00.1', '00:00:00.02', '-00:00:00.12'],
            ['00:00:00', '00:00:00.000001', '-00:00:00.000001'], ['00:00:00.000000', '00:00:00', '00:00:00.000000'],
            ["01:02:03\n", '00:00:00', null], ['1969-12-31 23:59:59.9999995', '1970-01-01 00:00:00', '00:00:00.000000'],
            ['00:00:00.9999995', '00:00:00', '00:00:01.000000'], ['01:02:03.12345678', '01:02:03', '00:00:00.123457'],
            ['00:00:00.12345647', '00:00:00', '00:00:00.123457'], ['00:00:00.12345674', '00:00:00', '00:00:00.123456'],
            ['-800:00:00', '-900:00:00', '38:59:59'], ['900:00:00', '800:00:00', '38:59:59'],
            ['00:00:00.9999994', '00:00:00.0000005', '00:00:00.999998'], ['00:60:00', '00:00:00', null], ['00:00:60', '00:00:00', null],
            ['2024-01-01 01:00:00.110', '2024-01-01 01:00:00.22', '-00:00:00.110'], ['900:00:00', '800:00:00', '38:59:59'],
            ['838:59:59.1', '-00:00:01.22', '838:59:59.00'], ['-838:59:58.999999', '00:00:00', '-838:59:58.999999'],
            // The longest there is.
            ['2024-12-31', '2020-01-01', '838:59:59'], ['2020-01-01', '2024-12-31', '-838:59:59'],
            // A time and a date, or neither.
            ['10:00:00', '2024-01-01 00:00:00', null], ['nonsense', '10:00:00', null], ['10:00:00', 'nonsense', null], ['2024-02-30', '2024-02-01', null],
        ] as [$a, $b, $expected]) {
            self::assertSame($expected, self::value("mysql_timediff('$a', '$b')"), "$a, $b");
        }
    }

    public function testTheDateThatATimeMovesADayTo(): void
    {
        foreach ([
            ['2024-01-05', '10:20:30', '2024-01-05 10:20:30'], ['2024-02-28 23:00:00', '26:00:00', '2024-03-01 01:00:00'], ['2024-01-01', '-0:00:01', '2023-12-31 23:59:59'],
            ['2024-01-05', '0:00', '2024-01-05 00:00:00'],
            ['1970-01-01', '-00:00:00.000001', '1969-12-31 23:59:59.999999'],
            ['1970-01-01', '-00:00:00.001', '1969-12-31 23:59:59.999'], ['1960-01-01 01:01:01.100', '00:00:00.20', '1960-01-01 01:01:01.300'],
            ['2024-01-01 00:00:00.35', '-00:00:00.4', '2023-12-31 23:59:59.95'], ['2024-01-01', '900:00:00', '2024-02-04 22:59:59'],
            ['2024-01-01 01:01:01.001', '-00:00:00.000001', '2024-01-01 01:01:01.000999'],
            // Two dates, two times, or neither.
            ['2024-01-05', '2024-01-05', null], ['10:00:00', '10:00:00', null], ['nonsense', '10:00:00', null], ['2024-01-05', 'nonsense', null], ['2024-02-30', '10:00:00', null],
        ] as [$day, $time, $expected]) {
            self::assertSame($expected, self::value("mysql_timestamp('$day', '$time')"), "$day, $time");
        }
    }

    /** The server has no summer time in a DATETIME, whatever the time zone of the application is. */
    public function testTimeDiffDoesNotDependOnTheTimeZone(): void
    {
        $zone = date_default_timezone_get();
        date_default_timezone_set('Europe/Madrid');
        try {
            self::assertSame('24:00:00', self::value("mysql_timediff('2024-04-01 00:00:00', '2024-03-31 00:00:00')"));
        } finally {
            date_default_timezone_set($zone);
        }
    }

    /** @return iterable<array{string|null, string|null, 2?: string}> A value of the list, or a number that was written, and its number. */
    public static function positionProvider(): iterable
    {
        yield from [['b', '1'], ['A', '2'], ['a ', '2'], ['10', '3'], ['2', '2'], ['7', '7'], ['2.6', '2'], ['q', '0'], ['2nd', '0'], ['', '0'], [null, null]];
        yield from [['x', '1', "set('x','y','z')"], ['Z,x', '5', "set('x','y','z')"], ['x,x,y', '3', "set('x','y','z')"], ['', '0', "set('x','y','z')"], ['6', '6', "set('x','y','z')"], ['x,q', '0', "set('x','y','z')"]];
        // As it is written, before the case and the accents.
        yield from [['a', '1', "set('a','A')"], ['A', '2', "set('a','A')"], ['a,A', '3', "set('a','A')"], ['Á', '2', "enum('a','á')"], ['á', '2', "enum('a','á')"], ["it's", '2', "enum('','it''s')"], ['', '1', "enum('','it''s')"], ['AÑO', '2', "enum('ano','año')"], ['AÑO', '2', "enum('ano','año','x')"], ['ÁÑO', '1', "enum('ano','año')"], ['a', '1', "enum('a ','b')"], ['x,y', '3', "set('x ','y')"]];
        yield ['m40', '549755813888', "set('" . implode("','", array_map(static fn (int $i): string => 'm' . $i, range(1, 40))) . "')"];
    }

    #[DataProvider('positionProvider')]
    public function testThePositionOfAValue(?string $value, ?string $position, string $list = "enum('b','a','10')"): void
    {
        self::assertSame($position, Functions::position($value, $list));
    }

    public function testBytesUsedByListColumns(): void
    {
        $members = static fn (int $n): string => implode(',', array_map(static fn (int $i): string => "'v$i'", range(1, $n)));
        self::assertSame(1, Functions::listBytes('enum(' . $members(255) . ')'));
        self::assertSame(2, Functions::listBytes('enum(' . $members(256) . ')'));
        self::assertSame(2, Functions::listBytes("set('a','A','b','c','d','e','f','g','h')"));
        foreach ([8 => 1, 16 => 2, 24 => 3, 32 => 4, 33 => 8, 64 => 8] as $n => $bytes) {
            self::assertSame($bytes, Functions::listBytes('set(' . $members($n) . ')'));
        }
    }

    /** @return iterable<array{string, bool}> Whether a number that is written may be another value. */
    public static function ambiguousProvider(): iterable
    {
        yield from [["enum('0','1')", true], ["enum('2','x')", true], ["set('2','1')", true], ["set('a','b','7')", true], ["set('a','3')", true], ["set('a','b','c','d','e','f','g','101')", true], ["enum('1.0','1.5','2.0')", true]];
        yield ["set('" . implode("','", range(1, 64)) . "')", true];
        yield from [["enum('b','a')", false], ["enum('1','2','3')", false], ["enum('b','a','10')", false], ["enum('0','x')", false], ["set('1','2')", false], ["set('a','4')", false], ["set('a','b','8')", false], ["enum('x','01')", false], ["enum('01','02','03','10')", false], ["enum('1.0','2.0')", false]];
    }

    #[DataProvider('ambiguousProvider')]
    public function testAListWithNumbers(string $list, bool $isAmbiguous): void
    {
        self::assertSame($isAmbiguous, Functions::isAmbiguous($list));
    }
}
