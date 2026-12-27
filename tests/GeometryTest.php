<?php

declare(strict_types=1);

namespace MysqlShim\Tests;

use MysqlShim\Engine;
use MysqlShim\QueryException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** What the servers answer is in the script "geometries" of reference/scripts.php. */
final class GeometryTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function wrongTexts(): iterable
    {
        foreach (['nothing', 'POINT', 'POINT()', 'POINT(1)', 'POINT(1 2', 'POINT(1 2) x', 'POINT(1 2,3 4)', 'POINT(1 a)', 'LINESTRING(1 2)', 'LINESTRING(1 2 3 4)',
            'POLYGON((0 0,1 1,0 0))', 'POLYGON((0 0,1 1,2 2,3 3))', 'POLYGON(0 0,1 1,2 2,0 0)', 'MULTIPOINT((1 2)', 'MULTIPOLYGON((0 0,1 1,2 2,0 0))', 'GEOMETRYCOLLECTION(1 2)', ''] as $text) {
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
