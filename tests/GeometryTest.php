<?php

declare(strict_types=1);

namespace MysqlSqliteBridge\Tests;

use MysqlSqliteBridge\Engine;
use MysqlSqliteBridge\QueryException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** What the servers answer is in the script "geometries" of reference/scripts.php. */
final class GeometryTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function wrongTexts(): iterable
    {
        foreach (['nothing', 'POINT', 'POINT()', 'POINT(1)', 'POINT(1 2', 'POINT(1 2) x', 'POINT(1 2,3 4)', 'POINT(1 a)', 'LINESTRING(1 2)', 'LINESTRING(1 2 3 4)',
            'POLYGON((0 0,1 1,0 0))', 'POLYGON((0 0,1 1,2 2,3 3))', 'POLYGON(0 0,1 1,2 2,0 0)', 'MULTIPOINT((1 2)', 'MULTIPOINT((1 2,3 4))', 'MULTILINESTRING((1 2))', 'MULTIPOLYGON((0 0,1 1,2 2,0 0))', 'GEOMETRYCOLLECTION(1 2)', ''] as $text) {
            yield $text => [$text];
        }
    }

    #[DataProvider('wrongTexts')]
    public function testATextThatIsNotAGeometry(string $text): void
    {
        $this->assertRefused("SELECT ST_GeomFromText('$text')", 3037, '22023');
    }

    public function testAGeometryOfAnotherKind(): void
    {
        $this->assertRefused("SELECT ST_PointFromText('LINESTRING(0 0,1 1)')", 3037, '22023');
        $this->assertRefused("SELECT ST_X(ST_GeomFromText('LINESTRING(0 0,1 1)'))", 3037, '22023');
    }

    public function testWhatMeasuresOrComparesIsNotThere(): void
    {
        $point = "ST_GeomFromText('POINT(1 2)')";
        $this->assertRefused("SELECT ST_Intersects($point, $point)", 1305, '42000');
        $this->assertRefused("SELECT ST_Distance($point, $point)", 1305, '42000');
    }

    public function testTheNameThatMysqlGivesToACollection(): void
    {
        $engine = Engine::open(':memory:', ['translator' => MYSQL_SHIM_TRANSLATOR]);

        self::assertSame([['GEOMCOLLECTION']], $engine->query("SELECT ST_GeometryType(ST_GeomFromText('GEOMETRYCOLLECTION(POINT(1 2))'))")->rows);
    }

    /** MariaDB does not read the first one, and writes both without the inner parentheses. */
    public function testPointsWithParenthesesOfTheirOwn(): void
    {
        $engine = Engine::open(':memory:', ['translator' => MYSQL_SHIM_TRANSLATOR]);
        $rows = $engine->query("SELECT ST_AsText(ST_GeomFromText('MULTIPOINT((0 0),(1 1))')), ST_AsText(ST_GeomFromText(' multipoint ( 0 0, 1 1 ) '))")->rows;

        self::assertSame([['MULTIPOINT((0 0),(1 1))', 'MULTIPOINT((0 0),(1 1))']], $rows);
    }

    public function testTheReferenceSystem(): void
    {
        $engine = Engine::open(':memory:', ['translator' => MYSQL_SHIM_TRANSLATOR]);
        $engine->query('CREATE TABLE m (g GEOMETRY)');
        $engine->query("INSERT INTO m VALUES (ST_GeomFromText('POINT(1 2)', 3857)), (ST_GeomFromText('POINT(1 2)', NULL))");

        self::assertSame(
            [['3857', 'POINT(1 2)', 1.0, 2.0, '0101000000000000000000F03F0000000000000040'], [null, null, null, null, null]],
            $engine->query('SELECT ST_SRID(g), ST_AsWKT(g), ST_X(g), ST_Y(g), HEX(ST_AsWKB(g)) FROM m')->rows,
        );
    }

    /** MySQL has the longitude first in the bytes. MariaDB does not change the order. */
    public function testTheLatitudeIsFirstInTheText(): void
    {
        $engine = Engine::open(':memory:', ['translator' => MYSQL_SHIM_TRANSLATOR]);
        $engine->query('CREATE TABLE m (g GEOMETRY)');
        $engine->query("INSERT INTO m VALUES (ST_GeomFromText('LINESTRING(28 -16,1 2)', 4326)), (ST_GeomFromText('POINT(28 -16)', 4326))");

        self::assertSame(
            [
                ['E6100000010200000002000000' . '00000000000030C00000000000003C40' . '0000000000000040000000000000F03F', 'LINESTRING(28 -16,1 2)', '4326'],
                ['E61000000101000000' . '00000000000030C00000000000003C40', 'POINT(28 -16)', '4326'],
            ],
            $engine->query('SELECT HEX(g), ST_AsText(g), ST_SRID(g) FROM m')->rows,
        );
        self::assertSame([[28.0]], $engine->query("SELECT ST_X(g) FROM m WHERE ST_GeometryType(g) = 'POINT'")->rows);
    }

    /** An option of MySQL, which MariaDB does not have. */
    public function testTheLongitudeFirst(): void
    {
        $engine = Engine::open(':memory:', ['translator' => MYSQL_SHIM_TRANSLATOR]);
        $long = "ST_GeomFromText('POINT(-16 28)', 4326, 'axis-order=long-lat')";

        self::assertSame([['POINT(28 -16)', 1]], $engine->query("SELECT ST_AsText($long), ST_PointFromText('POINT(28 -16)', 4326) = $long")->rows);
    }

    /** What a dump of MySQL has, and what is not a geometry. */
    public function testTheBytesOfAnotherServer(): void
    {
        $point = '00000000' . '0101000000' . '000000000000F03F0000000000000040';
        $engine = Engine::open(':memory:', ['translator' => MYSQL_SHIM_TRANSLATOR]);

        self::assertSame([['POINT(1 2)']], $engine->query("SELECT ST_AsText(x'$point')")->rows);
        // As an application gives them back.
        $bytes = \MysqlSqliteBridge\SqlScanner::quote((string) hex2bin($point));
        $wkb = \MysqlSqliteBridge\SqlScanner::quote(substr((string) hex2bin($point), 4));
        self::assertSame([[1, 1, 0]], $engine->query("SELECT ST_GeomFromText('POINT(1 2)') = $bytes, ST_AsBinary(ST_GeomFromText('POINT(1 2)')) = $wkb, ST_GeomFromText('POINT(1 3)') = $bytes")->rows);
        foreach (['', '00', '00000000', substr($point, 0, -2), $point . '00', str_replace('0101000000', '0001000000', $point), str_replace('0101000000', '0109000000', $point),
            str_replace('0101000000', '0100000000', $point), '00000000' . '0102000000' . 'FFFFFFFF', '00000000' . '0104000000' . '01000000' . '01', bin2hex('POINT(1 2)')] as $bytes) {
            $this->assertRefused("SELECT ST_AsText(x'$bytes')", 3037, '22023');
        }
    }

    public function testAWrongGeometryAfterTheFirstRow(): void
    {
        $engine = Engine::open(':memory:', ['translator' => MYSQL_SHIM_TRANSLATOR]);
        $engine->query('CREATE TABLE m (id INT, g GEOMETRY)');
        $engine->query("INSERT INTO m VALUES (1, ST_GeomFromText('POINT(1 2)')), (2, ST_GeomFromText('LINESTRING(0 0,1 1)'))");
        try {
            $engine->query('SELECT ST_X(g) FROM m');
            self::fail('The second row has no X.');
        } catch (QueryException $e) {
            self::assertSame(3037, $e->errno);
        }
    }

    /** Without a reference system, or with the number 0, it is the same geometry. */
    public function testNoReferenceSystem(): void
    {
        $engine = Engine::open(':memory:', ['translator' => MYSQL_SHIM_TRANSLATOR]);
        $point = "ST_GeomFromText('POINT(1 2)')";

        self::assertSame(
            [['0', 1, 1, 1]],
            $engine->query("SELECT ST_SRID(ST_PointFromText('POINT(1 2)')), $point = ST_PointFromText('POINT(1 2)'), $point = ST_GeomFromText('POINT(1 2)', 0), $point = ST_GeomFromText('POINT(1 2)', '0')")->rows,
        );
    }

    private function assertRefused(string $sql, int $errno, string $sqlState): void
    {
        try {
            Engine::open(':memory:', ['translator' => MYSQL_SHIM_TRANSLATOR])->query($sql);
            self::fail($sql);
        } catch (QueryException $e) {
            self::assertSame([$errno, $sqlState], [$e->errno, $e->sqlState], $sql);
        }
    }
}
