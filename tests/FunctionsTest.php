<?php

declare(strict_types=1);

namespace MysqlShim\Tests;

use MysqlShim\Functions;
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
        yield 'timestampdiff of what is not a date' => ["mysql_timestampdiff('DAY', 'x', '2024-01-01')", null];
        yield 'timestampdiff to what is not a date' => ["mysql_timestampdiff('DAY', '2024-01-01', '2024-02-31')", null];
        yield 'timestampdiff backwards in months' => ["mysql_timestampdiff('MONTH', '2024-03-15', '2024-01-16')", '-1'];
        yield 'timestampdiff counts the time' => ["mysql_timestampdiff('MONTH', '2024-01-15 10:00:00', '2024-02-15 09:59:59')", '0'];
        yield 'timestampdiff of a full month' => ["mysql_timestampdiff('MONTH', '2024-01-15 10:00:00', '2024-02-15 10:00:00')", '1'];
        yield 'timestampdiff in years' => ["mysql_timestampdiff('YEAR', '2000-01-01', '2024-01-01')", '24'];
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

    public function testFulltextMatch(): void
    {
        $match = static fn (string $query, string $mode, string ...$columns): float => Functions::fulltextMatch($query, $mode, ...$columns);

        // Natural language: any whole word, counted, whatever the case.
        self::assertSame(1.0, $match('whales', 'NATURAL', 'First item about Whales'));
        self::assertSame(1.0, $match('WHALE', 'NATURAL', 'whales', 'and a whale'));
        self::assertSame(0.0, $match('whale*', 'NATURAL', 'whales'));
        self::assertSame(0.0, $match('hales', 'NATURAL', 'whales'));
        self::assertSame(1.0, $match('ñandú', 'NATURAL', 'Second item about ÑANDÚ birds'));
        self::assertSame(2.0, $match('birds  whales', 'NATURAL', 'whales, birds'));
        self::assertSame(1.0, $match('+birds -whales', 'NATURAL', 'whales'));
        self::assertSame(0.0, $match('', 'NATURAL', 'whales'));
        self::assertSame(0.0, $match('+ - ""', 'BOOLEAN', 'whales'));
        self::assertSame(1.0, $match("o'neil", 'NATURAL', "Mr O'Neil"));
        self::assertSame(1.0, $match('l’hora', 'NATURAL', "l'hora l'any"));
        self::assertSame(1.0, $match('snake_case', 'NATURAL', 'snake_case snake'));
        // What is not in the index of InnoDB: words with less than three letters or more than 84, and stop words.
        self::assertSame(0.0, $match('a.b xy', 'NATURAL', 'x b xy'));
        self::assertSame(1.0, $match('año', 'NATURAL', 'ano'));
        self::assertSame(1.0, $match(str_repeat('ñ', 84), 'NATURAL', str_repeat('n', 84)));
        self::assertSame(0.0, $match(str_repeat('n', 85), 'NATURAL', str_repeat('n', 85)));
        self::assertSame(1.0, $match('casa de la villa', 'NATURAL', 'casa de la plaza, desde lagos'));
        foreach (['about', 'are', 'com', 'for', 'from', 'how', 'that', 'the', 'this', 'was', 'what', 'when', 'where', 'who', 'will', 'with', 'und', 'www'] as $stop) {
            self::assertSame(0.0, $match($stop . ' ' . strtoupper($stop), 'NATURAL', $stop), $stop);
            self::assertSame(1.0, $match($stop . 'x', 'NATURAL', $stop . 'x'), $stop);
        }
        // The accents do not count on either side, nor do marks of their own.
        self::assertSame(1.0, $match('cancion', 'NATURAL', 'Canción'));
        self::assertSame(1.0, $match('CANCIÓN', 'NATURAL', 'cancion'));
        self::assertSame(1.0, $match("cancio\u{301}n", 'NATURAL', 'Canción'));
        self::assertSame(1.0, $match('canción', 'NATURAL', "Cancio\u{301}n"));
        self::assertSame(1.0, $match('العربية', 'NATURAL', 'العَرَبِيَّة'));
        // Boolean mode.
        self::assertSame(2.0, $match('+whales birds', 'BOOLEAN', 'whales and birds'));
        self::assertSame(1.0, $match('+whales birds', 'BOOLEAN', 'whales only'));
        self::assertSame(0.0, $match('+whales birds', 'BOOLEAN', 'birds only'));
        self::assertSame(0.0, $match('whales -birds', 'BOOLEAN', 'whales and birds'));
        self::assertSame(1.0, $match('whales -birds', 'BOOLEAN', 'whales'));
        self::assertSame(0.0, $match('-birds', 'BOOLEAN', 'whales'));
        self::assertSame(1.0, $match('wha*', 'BOOLEAN', 'whales'));
        self::assertSame(1.0, $match('"about whales"', 'BOOLEAN', 'item about whales'));
        self::assertSame(0.0, $match('+"whales about"', 'BOOLEAN', 'item about whales'));
        self::assertSame(1.0, $match('"" whales', 'BOOLEAN', 'whales'));
        self::assertSame(1.0, $match('-birds whales', 'BOOLEAN', 'whales'));
        self::assertSame(1.0, $match('wh*', 'BOOLEAN', 'a whale'));
        self::assertSame(0.0, $match('hale*', 'BOOLEAN', 'whales'));
        self::assertSame(1.0, $match('+birds* -whal', 'BOOLEAN', 'birdsong whales'));
        self::assertSame(3.0, $match('+casa plaza', 'BOOLEAN', 'casa plaza casa'));
        // A required word that is not in the index finds nothing, and an excluded one changes nothing.
        self::assertSame(0.0, $match('+the whale', 'BOOLEAN', 'the whale'));
        // With an accent it is another word, that "the" finds too.
        self::assertSame(1.0, $match('thé', 'NATURAL', 'the THÉ'));
        self::assertSame(1.0, $match('the', 'NATURAL', 'the thé'));
        self::assertSame(2.0, $match('+thé +vert', 'BOOLEAN', 'thé vert'));
        self::assertSame(0.0, $match('-thé vert', 'BOOLEAN', 'thé vert'));
        self::assertSame(1.0, $match('-thé vert', 'BOOLEAN', 'vert the'));
        self::assertSame(1.0, $match('the*', 'BOOLEAN', 'the thé'));
        self::assertSame(1.0, $match('th*', 'BOOLEAN', 'the thé'));
        self::assertSame(1.0, $match('"thé vert"', 'BOOLEAN', 'thé vert'));
        self::assertSame(0.0, $match('"thé vert"', 'BOOLEAN', 'vert the'));
        self::assertSame(1.0, $match('"the vert"', 'BOOLEAN', 'vert the'));
        self::assertSame(1.0, $match('-the whale', 'BOOLEAN', 'the whale'));
        self::assertSame(1.0, $match('+"" whale', 'BOOLEAN', 'whale'));
        // A phrase: whole words, whatever is between them, in one column.
        self::assertSame(1.0, $match('"casa. grande"', 'BOOLEAN', 'casa, GRANDE'));
        self::assertSame(0.0, $match('"casa grande"', 'BOOLEAN', 'casagrande'));
        self::assertSame(0.0, $match('"casa grande"', 'BOOLEAN', 'casa muy grande'));
        self::assertSame(0.0, $match('"casa grand"', 'BOOLEAN', 'casa grande'));
        self::assertSame(0.0, $match('"asa grande"', 'BOOLEAN', 'casa grande'));
        self::assertSame(0.0, $match('"casa grande"', 'BOOLEAN', 'casa', 'grande'));
        self::assertSame(1.0, $match('"casa grande"', 'NATURAL', 'casa grande'));
        // Only its first words may be missing in the index.
        self::assertSame(0.0, $match('"a.b"', 'BOOLEAN', 'see a.b here'));
        self::assertSame(1.0, $match('"en xx siglo xv"', 'BOOLEAN', 'del siglo XV'));
        self::assertSame(0.0, $match('"siglo xx"', 'BOOLEAN', 'del siglo XV'));
        self::assertSame(0.0, $match('"casa en la villa"', 'BOOLEAN', 'casa de la villa'));
        // The same words in the other mode, one query after the other.
        self::assertSame(2.0, $match('+casa -villa', 'NATURAL', 'casa, villa'));
        self::assertSame(0.0, $match('+casa -villa', 'BOOLEAN', 'casa, villa'));
        // NULL columns are empty; it is reachable from SQL.
        self::assertSame(1.0, Functions::fulltextMatch('abc', 'NATURAL', null, 'abc'));
        // MySQL and MariaDB do not agree when every part before the star is too short.
        self::assertSame(1.0, Functions::fulltextMatch("o'br*", 'BOOLEAN', "O'Brien"));
        self::assertSame(0.0, Functions::fulltextMatch("o'br*", 'BOOLEAN', 'brown'));
        // An application that cuts the text by bytes.
        self::assertSame(1.0, Functions::fulltextMatch("casa canci\xC3", 'NATURAL', 'casa cancion'));
        self::assertSame(1.0, Functions::fulltextMatch('casa', 'NATURAL', "casa canci\xC3"));
        self::assertSame(0.0, Functions::fulltextMatch('abc', 'NATURAL', null));
        self::assertSame(2.0, self::value("fulltext_match('item', 'NATURAL', 'An item', NULL, 'item two')"));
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

    public function testNumbersAreRoundedAndStringsAreCut(): void
    {
        foreach ([
            '55.5' => '56', '54.4' => '54', '-1.5' => '-2', '7' => '7', '9223372036854775807' => '9223372036854775807',
            "'55.9'" => '55', "' -12abc'" => '-12', "'3.9e5'" => '3', "'abc'" => '0', "''" => '0', 'NULL' => null,
        ] as $value => $expected) {
            self::assertSame($expected, self::value('mysql_signed(quote(' . $value . '))'), (string) $value);
        }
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
    }

    public function testTimeDiff(): void
    {
        foreach ([
            ['10:00:00', '08:30:00', '01:30:00'], ['08:30:00', '10:00:00', '-01:30:00'], ['100:00:01', '0:00', '100:00:01'], ['-1:00:00', '1:00:05', '-02:00:05'],
            ['2024-01-10 00:00:00', '2024-01-01 00:00:00', '216:00:00'], ['2024-01-01 00:00:00', '2024-01-10 00:00:01', '-216:00:01'],
            ['2024-01-01', '2023-12-31 23:59:59', '00:00:01'], ['10:00:00', '10:00:00', '00:00:00'], ['10:00:00.75', '09:00:00', '01:00:00'],
            // The longest there is.
            ['2024-12-31', '2020-01-01', '838:59:59'], ['2020-01-01', '2024-12-31', '-838:59:59'],
            // A time and a date, or neither.
            ['10:00:00', '2024-01-01 00:00:00', null], ['nonsense', '10:00:00', null], ['10:00:00', 'nonsense', null], ['2024-02-30', '2024-02-01', null],
        ] as [$a, $b, $expected]) {
            self::assertSame($expected, self::value("mysql_timediff('$a', '$b')"), "$a, $b");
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

    /** @return iterable<array{string|null, int|null, 2?: string}> A value of the list, and its number. */
    public static function positionProvider(): iterable
    {
        yield from [['b', '1'], ['A', '2'], ['10', '3'], ['2', '2'], ['7', '7'], ['q', '0'], ['', '0'], [null, null]];
        yield from [['x', '1', "iset('x','y','z')"], ['Z,x', '5', "iset('x','y','z')"], ['x,x,y', '3', "iset('x','y','z')"], ['', '0', "iset('x','y','z')"], ['6', '6', "iset('x','y','z')"], ['x,q', '0', "iset('x','y','z')"], [null, null, "iset('x')"]];
        yield from [['a', '1', "bset('a','A')"], ['A', '2', "bset('a','A')"], ['a,A', '3', "bset('a','A')"], ['B', '0', "benum('b')"], ['b', '1', "benum('b')"], ['', '2', "ienum('x','')"], ['c', '1', "ienum('C')"], ['1.6', '1'], ['2x', '2']];
    }

    #[DataProvider('positionProvider')]
    public function testThePositionOfAValue(?string $value, ?string $position, string $list = "ienum('b','a','10')"): void
    {
        self::assertSame($position, Functions::position($value, $list));
    }

    /** @return iterable<array{string|null, string|null, 2?: string}> A number, and the value that it is. */
    public static function memberProvider(): iterable
    {
        yield from [['1', 'b'], ['3', '10'], ['2.6', 'a'], ['0', ''], ['4', ''], ['-1', ''], [null, null]];
        yield from [['5', 'x,z', "iset('x','y','z')"], ['0', '', "iset('x','y','z')"], ['8', '', "iset('x','y','z')"], ['10', 'y', "iset('x','y','z')"], [null, null, "iset('x')"]];
    }

    #[DataProvider('memberProvider')]
    public function testTheValueOfAPosition(?string $number, ?string $value, string $list = "ienum('b','a','10')"): void
    {
        self::assertSame($value, Functions::member($number, $list));
    }

    /** @return iterable<array{string, string, 2?: string}> A text that is written, and what is stored. */
    public static function listedProvider(): iterable
    {
        yield from [['B', 'b'], ['a', 'a'], ['2', 'a'], ['3', '10'], ['10', '10'], ['4', '4'], ['0', '0'], ['q', 'q'], ['', ''], ['2x', '2x'], ['x2', 'x2']];
        yield from [['z,X', 'x,z', "iset('x','y','z')"], ['x,x', 'x', "iset('x','y','z')"], ['7', 'x,y,z', "iset('x','y','z')"], ['8', '8', "iset('x','y','z')"], ['x,q', 'x,q', "iset('x','y','z')"], ['', '', "iset('x','y','z')"]];
        yield from [['c', 'C', "ienum('C')"], ['b,A', 'a,B', "iset('a','B')"], ['A', 'A', "benum('a')"], ['a', 'a', "benum('a')"], ['A,a', 'a,A', "bset('a','A')"]];
        yield ['5', 'm0,m2', "iset('" . implode("','", array_map(static fn (int $i): string => 'm' . $i, range(0, 63))) . "')"];
    }

    #[DataProvider('listedProvider')]
    public function testATextThatIsWritten(string $text, string $stored, string $list = "ienum('b','a','10')"): void
    {
        self::assertSame($stored, Functions::listed($text, $list));
    }
}
