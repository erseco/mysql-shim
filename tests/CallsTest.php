<?php

declare(strict_types=1);

namespace MysqlSqliteBridge\Tests;

use MysqlSqliteBridge\Calls;
use MysqlSqliteBridge\Functions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CallsTest extends TestCase
{
    /** @return iterable<string, array{string, list<string|null>, string}> */
    public static function callProvider(): iterable
    {
        yield 'concat keeps its arguments apart' => ['CONCAT', ['a', '1 + 1'], '((a) || (1 + 1))'];
        yield 'greatest of numbers' => ['GREATEST', ['a', '2'], 'MAX(a, 2)'];
        yield 'greatest with a string' => ['GREATEST', ['a', "'2'"], "MAX(CAST(a AS TEXT), CAST('2' AS TEXT))"];
        yield 'least gives the first of two equal values' => ['LEAST', ['a', '2'], 'MIN(2, a)'];
        yield 'least of texts' => ['LEAST', ['f(a)', "'x'"], "MIN(CAST('x' AS TEXT) COLLATE NOCASE, CAST(f(a) AS TEXT))"];
        yield 'least with a collation' => ['LEAST', ['a COLLATE `BINARY`', "'x'", 'b'], "MIN(CAST(b AS TEXT) COLLATE `BINARY`, CAST('x' AS TEXT), CAST(a AS TEXT))"];
        yield 'greatest with a collation' => ['GREATEST', ['f(a) COLLATE `BINARY`', 'f(b)'], 'MAX(f(a) COLLATE `BINARY`, f(b))'];
        yield 'field with a collation' => ['FIELD', ['f(a) COLLATE `BINARY`', 'b'], 'CASE f(a) COLLATE `BINARY` WHEN b THEN 1 ELSE 0 END'];
        yield 'strcmp with a collation' => ['STRCMP', ['a COLLATE `BINARY`', 'b'], '((CAST(a COLLATE `BINARY` AS TEXT) > CAST(b AS TEXT)) - (CAST(a COLLATE `BINARY` AS TEXT) < CAST(b AS TEXT)))'];
        yield 'field looks numbers up as strings too' => ['FIELD', ['a', "'2'", '3.5', "'x'", 'b'], "CASE a WHEN '2' THEN 1 WHEN 2 THEN 1 WHEN 3.5 THEN 2 WHEN '3.5' THEN 2 WHEN 'x' THEN 3 WHEN b THEN 4 ELSE 0 END"];
        yield 'elt' => ['ELT', ['a', "'x'", 'b'], "CASE CAST(a AS INTEGER) WHEN 1 THEN 'x' WHEN 2 THEN b END"];
        yield 'coordinates as doubles and the result as bytes' => ['POINT', ['a', 'b'], 'CAST(POINT(CAST(a AS REAL), CAST(b AS REAL)) AS BLOB)'];
        yield 'part of a date' => ['DAYOFYEAR', ['a'], "CAST(STRFTIME('%j', a) AS INTEGER)"];
        yield 'unix time now' => ['UNIX_TIMESTAMP', [], "CAST(STRFTIME('%s', 'now') AS INTEGER)"];
        yield 'unix time in a format' => ['FROM_UNIXTIME', ['a', "'%Y-%m'"], "STRFTIME('%Y-%m', DATETIME(a + 0, 'unixepoch'))"];
        yield 'the day, as a word' => ['CURRENT_DATE', [], 'CURRENT_DATE'];
        yield 'the day, as a call' => ['CURRENT_DATE', ['( )'], 'CURRENT_DATE'];
        yield 'the day in UTC' => ['UTC_DATE', [], 'CURRENT_DATE'];
        yield 'the time, as a word' => ['CURRENT_TIME', [], 'CURRENT_TIME'];
        yield 'the time, as a call' => ['CURTIME', ['( )'], 'CURRENT_TIME'];
        yield 'the time in UTC' => ['UTC_TIME', [], 'CURRENT_TIME'];
        yield 'the day and the time in UTC' => ['UTC_TIMESTAMP', [], 'CURRENT_TIMESTAMP'];
        yield 'the day and the time when the function runs' => ['SYSDATE', ['( )'], 'CURRENT_TIMESTAMP'];
        yield 'date format that SQLite has' => ['DATE_FORMAT', ['a', "'%Y-%m-%d %H:%i:%s %%'"], "STRFTIME('%Y-%m-%d %H:%M:%S %%', a)"];
        yield 'date format that SQLite lacks' => ['DATE_FORMAT', ['a', "'%d %b'"], "mysql_date_format(CAST(a AS TEXT), CAST('%d %b' AS TEXT))"];
        yield 'date format with a quote' => ['DATE_FORMAT', ['a', "'%Y''%m'"], "mysql_date_format(CAST(a AS TEXT), CAST('%Y''%m' AS TEXT))"];
        yield 'date format that is not a literal' => ['DATE_FORMAT', ['a', 'b'], 'mysql_date_format(CAST(a AS TEXT), CAST(b AS TEXT))'];
        yield 'fixed unit of a difference' => ['TIMESTAMPDIFF', ['`SQL_TSI_day`', 'a', 'b'], '((-CAST(mysql_to_microseconds(CAST(a AS TEXT)) AS INTEGER) + CAST(mysql_to_microseconds(CAST(b AS TEXT)) AS INTEGER)) / 86400000000)'];
        yield 'calendar unit of a difference' => ['TIMESTAMPDIFF', ['MONTH', 'a', 'b'], "CAST(mysql_timestampdiff(CAST('MONTH' AS TEXT), CAST(a AS TEXT), CAST(b AS TEXT)) AS INTEGER)"];
        yield 'days after a date' => ['ADDDATE', ['a', '1 + 1'], "CASE WHEN LENGTH(a) = 10 THEN DATE(a, (CASE TYPEOF(1 + 1) WHEN 'text' THEN CAST(1 + 1 AS INTEGER) ELSE CAST(ROUND(1 + 1) AS INTEGER) END) || ' DAY') ELSE DATETIME(a, (CASE TYPEOF(1 + 1) WHEN 'text' THEN CAST(1 + 1 AS INTEGER) ELSE CAST(ROUND(1 + 1) AS INTEGER) END) || ' DAY') END"];
        yield 'days before a date' => ['SUBDATE', ['a', '-1'], "CASE WHEN LENGTH(a) = 10 THEN DATE(a, -(CASE TYPEOF(-1) WHEN 'text' THEN CAST(-1 AS INTEGER) ELSE CAST(ROUND(-1) AS INTEGER) END) || ' DAY') ELSE DATETIME(a, -(CASE TYPEOF(-1) WHEN 'text' THEN CAST(-1 AS INTEGER) ELSE CAST(ROUND(-1) AS INTEGER) END) || ' DAY') END"];
        yield 'last insert id' => ['LAST_INSERT_ID', [], 'CAST(mysql_last_insert_id() AS INTEGER)'];
        yield 'a last insert id that is given' => ['LAST_INSERT_ID', ['a'], 'CAST(mysql_give_insert_id(a) AS INTEGER)'];
        yield 'any value' => ['ANY_VALUE', ['a + 1'], '(a + 1)'];
        yield 'length in bytes' => ['LENGTH', ['a'], 'OCTET_LENGTH(a)'];
        yield 'octet length' => ['OCTET_LENGTH', ['a'], 'OCTET_LENGTH(a)'];
        yield 'length in bits' => ['BIT_LENGTH', ['a'], '(OCTET_LENGTH(a) * 8)'];
        yield 'length in characters' => ['CHARACTER_LENGTH', ['a'], 'LENGTH(a)'];
        yield 'a geometry is bytes' => ['ST_GEOMFROMTEXT', ['a', 'b'], 'CAST(ST_GEOMFROMTEXT(a, quote(b)) AS BLOB)'];
        yield 'the short spelling of a collection' => ['ST_GEOMCOLLFROMTXT', ['a'], 'CAST(ST_GEOMCOLLFROMTXT(a) AS BLOB)'];
        yield 'WKB' => ['ST_ASWKB', ['a'], 'CAST(ST_ASWKB(a) AS BLOB)'];
        yield 'binary geometry' => ['ST_ASBINARY', ['a'], 'CAST(ST_ASBINARY(a) AS BLOB)'];
        yield 'convex hull' => ['ST_CONVEXHULL', ['a'], 'CAST(ST_CONVEXHULL(a) AS BLOB)'];
        yield 'centroid' => ['ST_CENTROID', ['a'], 'CAST(ST_CENTROID(a) AS BLOB)'];
        yield 'collect' => ['ST_COLLECT', ['a'], 'CAST(ST_COLLECT(a) AS BLOB)'];
        yield 'distinct geometries' => ['MYSQL_COLLECT_DISTINCT', ['a'], 'CAST(ST_COLLECT(DISTINCT a) AS BLOB)'];
        yield 'options of GeoJSON' => ['ST_ASGEOJSON', ['a', 'b', 'c'], 'ST_ASGEOJSON(a, quote(b), quote(c))'];
        yield 'the ring of a polygon is bytes' => ['ST_EXTERIORRING', ['a'], 'CAST(ST_EXTERIORRING(a) AS BLOB)'];
        yield 'a buffer, whose radius is not an integer for PHP' => ['ST_BUFFER', ['a', 'b + 1'], 'CAST(ST_BUFFER(a, CAST(b + 1 AS REAL)) AS BLOB)'];
        yield 'another reference system, whose number is not an integer for PHP' => ['ST_SRID', ['a', 'b'], 'CAST(ST_SRID(a, quote(b)) AS BLOB)'];
        yield 'the reference system is a number' => ['ST_SRID', ['a'], 'CAST(ST_SRID(a) AS INTEGER)'];
    }

    public function testLengthsBeforeSqlite343(): void
    {
        self::assertSame('OCTET_LENGTH(a)', Calls::sql('LENGTH', ['a'], '3.43.0'));
        self::assertSame('LENGTH(CAST(a AS BLOB))', Calls::sql('LENGTH', ['a'], '3.42.0'));
        self::assertSame('LENGTH(CAST(a AS BLOB))', Calls::sql('OCTET_LENGTH', ['a'], '3.37.2'));
        self::assertSame('(LENGTH(CAST(a AS BLOB)) * 8)', Calls::sql('BIT_LENGTH', ['a'], '3.42.0'));
        self::assertNull(Calls::sql('BIT_LENGTH', []));
        self::assertNull(Calls::sql('LENGTH', ['a', 'b']));
        self::assertNull(Calls::sql('CHARACTER_LENGTH', ['a', 'b']));
    }

    /** @param list<string|null> $arguments */
    #[DataProvider('callProvider')]
    public function testTranslates(string $name, array $arguments, string $expected): void
    {
        self::assertSame($expected, Calls::sql($name, $arguments));
    }

    public function testTrimWithKeywords(): void
    {
        self::assertSame("mysql_trim(CAST('LEADING' AS TEXT), CAST('x' AS TEXT), CAST(a AS TEXT))", Calls::trim('leading', "'x'", 'a'));
        self::assertSame("mysql_trim(CAST('BOTH' AS TEXT), CAST(' ' AS TEXT), CAST(a AS TEXT))", Calls::trim('BOTH', null, 'a'));
    }

    /** @return iterable<string, array{string, list<string|null>}> */
    public static function otherProvider(): iterable
    {
        yield 'a function the translator knows' => ['CONCAT_WS', ['a', 'b']];
        yield 'an argument that could not be translated' => ['MD5', [null]];
        yield 'a function outside the spatial namespace' => ['FROMTEXT', ['a', 'b']];
        yield 'a longer name than a constructor' => ['ST_GEOMFROMTEXTS', ['a', 'b']];
        yield 'no ODBC alias for microseconds' => ['TIMESTAMPDIFF', ['SQL_TSI_MICROSECOND', 'a', 'b']];
        yield 'a unit that does not exist' => ['TIMESTAMPDIFF', ['MILLISECOND', 'a', 'b']];
        foreach (['MD5' => 0, 'SHA2' => 1, 'LPAD' => 2, 'WEEK' => 3, 'EXTRACT_PART' => 1, 'LOCATE' => 1, 'GREATEST' => 1, 'LEAST' => 1, 'FIELD' => 1, 'ELT' => 1, 'STRCMP' => 1,
            'TRUNCATE' => 1, 'FROM_UNIXTIME' => 3, 'UNIX_TIMESTAMP' => 2, 'DATEDIFF' => 1, 'TIMESTAMPDIFF' => 2, 'LAST_DAY' => 0, 'DATE_FORMAT' => 1,
            'WEEKOFYEAR' => 0, 'TO_DAYS' => 2, 'TO_SECONDS' => 0, 'FROM_DAYS' => 2, 'QUARTER' => 0, 'DAYOFWEEK' => 0, 'WEEKDAY' => 0, 'INSTR' => 1, 'ISNULL' => 0, 'LCASE' => 0, 'UCASE' => 0, 'LENGTH' => 0,
            'SPACE' => 0, 'UUID' => 1, 'ANY_VALUE' => 2, 'SOUNDEX' => 2, 'FORMAT' => 3, 'JSON_UNQUOTE' => 2, 'LAST_INSERT_ID' => 2, 'YEAR' => 0, 'SUBSTRING_INDEX' => 4, 'CRC32' => 2, 'ADDDATE' => 1, 'SUBDATE' => 3,
            'POINT' => 1, 'ST_SRID' => 3, 'ST_BUFFER' => 3, 'ST_INTERSECTS' => 2, 'ST_NUMPOINTS' => 1, 'ST_ASTEXT' => 1] as $name => $count) {
            yield $name . ' with ' . $count . ' arguments' => [$name, array_fill(0, $count, 'a')];
        }
    }

    /** @param list<string|null> $arguments */
    #[DataProvider('otherProvider')]
    public function testLeavesTheRestToTheTranslator(string $name, array $arguments): void
    {
        self::assertNull(Calls::sql($name, $arguments));
    }

    public function testOrdinaryInsertListsStayWithTheTranslator(): void
    {
        $db = new \WP_MySQL_On_SQLite('mysql-on-sqlite:path=:memory:;dbname=moodle', null, null, ['sqlite_pdo' => mysql_shim_test_pdo()]);
        $parser = $db->create_parser('INSERT INTO t VALUES (1, 2), (3, 4)');
        $parser->next_query();
        $list = $parser->get_query_ast()->get_first_descendant_node('valueList');
        $unused = static function (): never {
            self::fail('A plain VALUES list should not be expanded.');
        };
        self::assertNull(Calls::insertValues($list, 2, false, $unused, $unused));
    }

    /** Every function a call is translated to must exist. */
    public function testEveryPhpFunctionIsRegistered(): void
    {
        $pdo = mysql_shim_test_pdo();
        Functions::register($pdo);

        foreach (['INSERT' => 4, 'MD5' => 1, 'SHA' => 1, 'SHA1' => 1, 'SHA2' => 2, 'UNHEX' => 1, 'FROM_BASE64' => 1, 'TO_BASE64' => 1, 'SUBSTRING_INDEX' => 3, 'LPAD' => 3, 'RPAD' => 3, 'RIGHT' => 2, 'REPEAT' => 2, 'REVERSE' => 1,
            'STR_TO_DATE' => 2, 'CRC32' => 1, 'FIND_IN_SET' => 2, 'LOCATE' => 3, 'WEEK' => 2, 'EXTRACT_PART' => 2, 'TRUNCATE' => 2, 'SPACE' => 1, 'WEEKOFYEAR' => 1, 'TO_DAYS' => 1, 'TO_SECONDS' => 1, 'FROM_DAYS' => 1] as $name => $count) {
            $sql = 'SELECT ' . Calls::sql($name, array_fill(0, $count, 'NULL'));
            self::assertSame([null], $pdo->query($sql)->fetch(\PDO::FETCH_NUM), $sql);
        }
    }
}
