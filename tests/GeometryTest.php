<?php

declare(strict_types=1);

namespace MysqlSqliteBridge\Tests;

use Doctrine\DBAL\FetchMode;
use Doctrine\DBAL\ParameterType;
use MysqlSqliteBridge\Doctrine\Dbal2\Driver;
use MysqlSqliteBridge\Engine;
use MysqlSqliteBridge\Geometry;
use MysqlSqliteBridge\Mysqli\Connection;
use MysqlSqliteBridge\QueryException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What the servers answer is in the script "geometries" of reference/scripts.php and, for what builds or compares
 * geometries, in the scenarios of differential/cases/spatial.php.
 */
final class GeometryTest extends TestCase
{
    #[DataProvider('bothPaths')]
    public function testCollect(bool $passthrough): void
    {
        $db = self::with('no features', $passthrough);
        $db->query('CREATE TABLE places (id INT PRIMARY KEY, area GEOMETRY)');
        $db->query("INSERT INTO places VALUES (1,Point(1,1)),(2,Point(2,2)),(3,Point(1,1)),(4,NULL),
            (5,ST_GeomFromText('LINESTRING(0 0,1 0)')),(6,ST_GeomFromText('POLYGON((0 0,1 0,1 1,0 0))')),
            (7,ST_GeomFromText('MULTIPOINT(4 5,6 7)')),(8,ST_GeomFromText('GEOMETRYCOLLECTION EMPTY')),
            (9,ST_GeomFromText('POINT(21 40)',4326)),(10,ST_GeomFromText('POINT(43 -7)',4326))");
        self::assertSame([
            [4, null], [5, 'MULTILINESTRING((0 0,1 0))'], [6, 'MULTIPOLYGON(((0 0,1 0,1 1,0 0)))'],
            [7, 'GEOMETRYCOLLECTION(MULTIPOINT((4 5),(6 7)))'], [8, 'GEOMETRYCOLLECTION(GEOMETRYCOLLECTION EMPTY)'],
            [9, 'MULTIPOINT((21 40))'],
        ], $db->query('SELECT id, ST_AsText(ST_Collect(area)) FROM places WHERE id BETWEEN 4 AND 9 GROUP BY id ORDER BY id')->rows);
        self::assertSame([['MULTIPOINT((1 1),(2 2),(1 1))', 'blob']], $db->query('SELECT ST_AsText(ST_Collect(area)) AS g, TYPEOF(ST_Collect(area)) FROM places WHERE id <= 4 HAVING g IS NOT NULL')->rows);
        self::assertSame([['MULTIPOINT((1 1),(2 2))']], $db->query('SELECT ST_AsText(ST_Collect(DISTINCT area)) AS g FROM places WHERE id <= 4 HAVING g IS NOT NULL')->rows);
        self::assertSame([['GEOMETRYCOLLECTION(POINT(1 1),LINESTRING(0 0,1 0))']], $db->query('SELECT ST_AsText(ST_Collect(area)) FROM places WHERE id IN (1,5)')->rows);
        self::assertSame([['MULTIPOINT((21 40),(43 -7))', 4326]], $db->query('SELECT ST_AsText(ST_Collect(area)), ST_SRID(ST_Collect(area)) FROM places WHERE id >= 9')->rows);
        self::assertSame([[null]], $db->query('SELECT ST_Collect(area) FROM places WHERE id < 0')->rows);
        $this->assertRefused('SELECT ST_Collect(g) FROM (SELECT Point(1,1) AS g UNION ALL SELECT ST_SRID(Point(1,1),3857) UNION ALL SELECT Point(2,2)) AS points', 4034, '22S05', $passthrough);
        $this->assertRefused("SELECT ST_Collect(x'0000000001020000000100000000000000000000000000000000000000')", 3037, '22023', $passthrough);
    }

    #[DataProvider('bothPaths')]
    public function testCentroids(bool $passthrough): void
    {
        $db = self::with('no features', $passthrough);
        foreach ([
            'POINT(1 2)' => 'POINT(1 2)',
            'MULTIPOINT(1 1,1 1,3 4)' => 'POINT(1.6666666666666667 2)',
            'LINESTRING(0 0,6 0,6 2)' => 'POINT(3.75 0.25)',
            'LINESTRING(0 0,7 8,6 7)' => 'POINT(3.852251253469538 4.410959795714461)',
            'LINESTRING(-1 5,2 2,3 -3,-5 -1)' => 'POINT(0.3765468660832746 -0.23838529101173914)',
            'MULTILINESTRING((1 1,2 2),(3 3,3 6))' => 'POINT(2.519434138474439 3.538868276948878)',
            'MULTILINESTRING((1 1,1 1),(2 2,2 2))' => 'POINT(1 1)',
            'POLYGON((0 0,1 0.1,3 2.2,4 5,0 8,0 0))' => 'POINT(1.4879467996674978 3.865419783873649)',
            'POLYGON((0 0,4 0,4 4,0 4,0 0),(0.5 0.5,0.5 1.5,1.5 1.5,1.5 0.5,0.5 0.5))' => 'POINT(2.066666666666667 2.066666666666667)',
            'POLYGON((1000000000 1000000000,1000000004 1000000000,1000000004 1000000004,1000000000 1000000004,1000000000 1000000000))' => 'POINT(1000000002 1000000002)',
            'POLYGON((-21.9426 64.1466,-16.4 28.4,-16.2 28.4,-3.7 40.42,-21.9426 64.1466))' => 'POINT(-14.005401400502054 44.2674303805222)',
            'MULTIPOLYGON(((1 1,2 1,1 2,1 1)),((4 4,4 6,6 6,6 4,4 4)))' => 'POINT(4.592592592592593 4.592592592592593)',
            'GEOMETRYCOLLECTION(POINT(1 2), LINESTRING(3 5,3 2,3 0))' => 'POINT(3 2.5)',
            'GEOMETRYCOLLECTION(POINT(1 2), LINESTRING(0 1,6 1),POLYGON((0 0,1 0,1 1,0 1,0 0)))' => 'POINT(0.5 0.5)',
        ] as $input => $output) {
            $center = "ST_Centroid(ST_GeomFromText('$input',3857))";
            self::assertSame([[$output, 3857, 'blob']], $db->query("SELECT ST_AsText($center), ST_SRID($center), TYPEOF($center)")->rows, $input);
        }
        self::assertSame([[null, null]], $db->query("SELECT ST_Centroid(NULL), ST_Centroid(ST_GeomFromText('GEOMETRYCOLLECTION EMPTY'))")->rows);
        $this->assertRefused("SELECT ST_Centroid(ST_GeomFromText('POLYGON((0 0,1 1,2 2,0 0))'))", 3037, '22023', $passthrough);
        $this->assertRefused("SELECT ST_Centroid(ST_GeomFromText('MULTIPOINT(1e308 1,1e308 2)'))", 3037, '22023', $passthrough);
        $this->assertRefused("SELECT ST_Centroid(ST_GeomFromText('POINT(1 2)',4326))", 3618, '22S00', $passthrough);
    }

    #[DataProvider('bothPaths')]
    public function testConvexHulls(bool $passthrough): void
    {
        $db = self::with('no features', $passthrough);
        foreach ([
            'POINT(1 2)' => 'POINT(1 2)',
            'MULTIPOINT(1 1,1 1)' => 'POINT(1 1)',
            'MULTIPOINT(2 2,1 1,3 3)' => 'LINESTRING(1 1,3 3)',
            'LINESTRING(3 5,3 2,3 0)' => 'LINESTRING(3 0,3 5)',
            'LINESTRING(1 3,5 -1,0 4)' => 'LINESTRING(0 4,5 -1)',
            'MULTIPOINT(1 2,0 1,2 0,3 5,0 3,1 2,0 2)' => 'POLYGON((0 1,2 0,3 5,0 3,0 1))',
            'POLYGON((4 4,4 0,0 0,0 4,4 4),(1 1,2 1,2 2,1 1))' => 'POLYGON((0 0,4 0,4 4,0 4,0 0))',
            'POLYGON((0 0,1 0,0 1,0 0))' => 'POLYGON((0 0,1 0,0 1,0 0))',
            'MULTILINESTRING((1 1,2 2),(3 3,3 6))' => 'POLYGON((1 1,3 3,3 6,1 1))',
            'GEOMETRYCOLLECTION(MULTIPOINT(-1 0,-1 -2),LINESTRING(1 2,1 3),POINT(1 4),GEOMETRYCOLLECTION EMPTY)' => 'POLYGON((-1 -2,1 2,1 4,-1 0,-1 -2))',
        ] as $input => $output) {
            $hull = "ST_ConvexHull(ST_GeomFromText('$input',3857))";
            self::assertSame([[$output, 3857, 'blob']], $db->query("SELECT ST_AsText($hull), ST_SRID($hull), TYPEOF($hull)")->rows, $input);
        }
        self::assertSame([[null, null]], $db->query("SELECT ST_ConvexHull(NULL), ST_ConvexHull(ST_GeomFromText('GEOMETRYCOLLECTION EMPTY'))")->rows);
        $this->assertRefused("SELECT ST_ConvexHull(ST_GeomFromText('POLYGON((0 0,1 1,2 2,0 0))'))", 3037, '22023', $passthrough);
        try {
            $db->query("SELECT ST_ConvexHull(ST_GeomFromText('POINT(1 2)',4326))");
            self::fail('A geographic convex hull is unavailable in MySQL.');
        } catch (QueryException $e) {
            self::assertSame([3618, '22S00'], [$e->errno, $e->sqlState]);
            self::assertSame('st_convexhull(POINT) has not been implemented for geographic spatial reference systems.', $e->getMessage());
        }
    }

    public function testCoordinatePrecisionIsIndependentOfPhpSettings(): void
    {
        $db = self::with('no features', true);
        $precision = ini_set('serialize_precision', '6');
        try {
            $point = "ST_GeomFromText('POINT(1.2345678901234567 -16.25184567)')";
            self::assertSame(
                [['POINT(1.2345678901234567 -16.25184567)', '{"type": "Point", "coordinates": [1.2345678901234567, -16.25184567]}']],
                $db->query("SELECT ST_AsText($point), ST_AsGeoJSON($point)")->rows,
            );
        } finally {
            ini_set('serialize_precision', $precision);
        }
    }

    #[DataProvider('bothPaths')]
    public function testGeoJson(bool $passthrough): void
    {
        $db = self::with('no features', $passthrough);
        $place = "ST_GeomFromText('POINT(28.46 -16.25)',4326)";
        $collection = "ST_GeomFromText('GEOMETRYCOLLECTION(POINT(1 1), MULTIPOINT(0 1,2 2), LINESTRING(0 0,1.255 1), GEOMETRYCOLLECTION EMPTY)',3857)";
        foreach ([
            'Point(1,2)' => '{"type": "Point", "coordinates": [1.0, 2.0]}',
            'Point(1e-16, 1e-15)' => '{"type": "Point", "coordinates": [1e-16, 0.000000000000001]}',
            'Point(1.255, -1.255), 2' => '{"type": "Point", "coordinates": [1.25, -1.25]}',
            'Point(0.005, -0.005), 2' => '{"type": "Point", "coordinates": [0.0, -0.0]}',
            'Point(1.5, -2.5), 0' => '{"type": "Point", "coordinates": [2.0, -2.0]}',
            'Point(0.125, 0.075), 2, 7' => '{"bbox": [0.12, 0.08, 0.12, 0.08], "type": "Point", "coordinates": [0.12, 0.08]}',
            $place => '{"type": "Point", "coordinates": [-16.25, 28.46]}',
            "$place, 2, 1" => '{"bbox": [-16.25, 28.46, -16.25, 28.46], "type": "Point", "coordinates": [-16.25, 28.46]}',
            "$place, 2147483647, 2" => '{"crs": {"type": "name", "properties": {"name": "EPSG:4326"}}, "type": "Point", "coordinates": [-16.25, 28.46]}',
            "$place, '0', '3'" => '{"crs": {"type": "name", "properties": {"name": "EPSG:4326"}}, "bbox": [-16.0, 28.0, -16.0, 28.0], "type": "Point", "coordinates": [-16.0, 28.0]}',
            "ST_GeomFromText('POLYGON((0 0,1 0,0 1,0 0))')" => '{"type": "Polygon", "coordinates": [[[0.0, 0.0], [1.0, 0.0], [0.0, 1.0], [0.0, 0.0]]]}',
            "ST_GeomFromText('MULTIPOLYGON(((1 1,3 3,5 5,1 1)))')" => '{"type": "MultiPolygon", "coordinates": [[[[1.0, 1.0], [3.0, 3.0], [5.0, 5.0], [1.0, 1.0]]]]}',
            "ST_GeomFromText('MULTILINESTRING((1 1,3 3),(2 2,1 0))'),1,1" => '{"bbox": [1.0, 0.0, 3.0, 3.0], "type": "MultiLineString", "coordinates": [[[1.0, 1.0], [3.0, 3.0]], [[2.0, 2.0], [1.0, 0.0]]]}',
            "$collection, 2, 7" => '{"crs": {"type": "name", "properties": {"name": "urn:ogc:def:crs:EPSG::3857"}}, "bbox": [0.0, 0.0, 2.0, 2.0], "type": "GeometryCollection", "geometries": ['
                . '{"bbox": [1.0, 1.0, 1.0, 1.0], "type": "Point", "coordinates": [1.0, 1.0]}, '
                . '{"bbox": [0.0, 1.0, 2.0, 2.0], "type": "MultiPoint", "coordinates": [[0.0, 1.0], [2.0, 2.0]]}, '
                . '{"bbox": [0.0, 0.0, 1.25, 1.0], "type": "LineString", "coordinates": [[0.0, 0.0], [1.25, 1.0]]}, '
                . '{"type": "GeometryCollection", "geometries": []}]}',
            'NULL' => null, "$place, NULL" => null, "$place, 2, NULL" => null,
        ] as $arguments => $expected) {
            self::assertSame([[$expected]], $db->query("SELECT ST_AsGeoJSON($arguments)")->rows, $arguments);
        }
        foreach (['-1' => 1411, '2147483648' => 1411, '1, 8' => 1411, '1, -1' => 1411, '1.5' => 3064, '2, 1.5' => 3064] as $arguments => $error) {
            $this->assertRefused("SELECT ST_AsGeoJSON($place, $arguments)", $error, 'HY000', $passthrough);
        }
        $this->assertRefused('SELECT ST_AsGeoJSON(x\'01\')', 3037, '22023', $passthrough);
    }

    #[DataProvider('bothPaths')]
    public function testPointsAndPlanarMeasures(bool $passthrough): void
    {
        $db = self::with('no features', $passthrough);
        self::assertSame([['000000000101000000000000000000F03F0000000000000040']], $db->query('SELECT HEX(Point(1,2))')->rows);
        self::assertSame([['POINT(4000000000 -2.5)', 'POINT(0 1.2)', null, null]], $db->query(
            "SELECT ST_AsText(POINT(4000000000, -2.5)), ST_AsText(Point('x','1.2')), POINT(NULL,1), POINT(1,NULL)",
        )->rows);
        foreach ([
            "ST_Length(ST_GeomFromText('LINESTRING(0 0,3 4,3 10)'))" => 11.0,
            "ST_Length(ST_GeomFromText('MULTILINESTRING((0 0,3 4),(0 0,0 2))',3857))" => 7.0,
            "ST_Length(ST_GeomFromText('LINESTRING(0 0,0 0)'))" => 0.0,
            "ST_Length(ST_GeomFromText('LINESTRING(0 0,1 0)')) = '1'" => 1,
            'ST_Length(Point(1,2))' => null,
            'ST_Length(NULL)' => null,
            'ST_Area(NULL)' => null,
            "ST_Area(ST_GeomFromText('POLYGON((0 0,0 4,4 4,4 0,0 0),(1 1,1 2,2 2,2 1,1 1))'))" => 15.0,
            "ST_Area(ST_GeomFromText('MULTIPOLYGON(((0 0,1 0,1 1,0 0)),((2 2,3 2,3 3,2 2)))',3857))" => 1.0,
            "ST_Area(x'000000000103000000010000000400000000000000000000000000000000000000000000000000104000000000000000000000000000001040000000000000104000000000000000000000000000001040')" => 16.0,
        ] as $call => $expected) {
            self::assertSame([[$expected]], $db->query("SELECT $call")->rows, $call);
        }
        foreach (['POINT(1 2)', 'LINESTRING(0 0,1 2)', 'GEOMETRYCOLLECTION EMPTY'] as $wkt) {
            try {
                $db->query("SELECT ST_Area(ST_GeomFromText('$wkt'))");
                self::fail($wkt);
            } catch (QueryException $e) {
                self::assertSame([3516, '22S01'], [$e->errno, $e->sqlState]);
                self::assertStringContainsString($wkt === 'GEOMETRYCOLLECTION EMPTY' ? 'GEOMCOLLECTION' : strstr($wkt, '(', true), $e->getMessage());
            }
        }
        $this->assertRefused("SELECT ST_Length(x'00000000010200000001000000000000000000F03F000000000000F03F')", 3037, '22023', $passthrough);
        $this->assertRefused("SELECT ST_Area(x'000000000103000000010000000300000000000000000000000000000000000000000000000000F03F000000000000F03F00000000000000000000000000000000')", 3037, '22023', $passthrough);
    }

    #[DataProvider('bothPaths')]
    public function testPointDistances(bool $passthrough): void
    {
        $db = self::with('no features', $passthrough);
        $origin = 'POINT(0,0)';
        $multi = "ST_GeomFromText('MULTIPOINT(10 0,3 4,4 4)')";
        $other = "ST_GeomFromText('MULTIPOINT(50 50,5 4)')";
        $empty = "ST_GeomFromText('GEOMETRYCOLLECTION EMPTY')";
        self::assertSame([[5.0, 1.0, 0.0, 1]], $db->query(
            "SELECT ST_Distance($origin, $multi), ST_Distance(ST_SRID($multi,3857),ST_SRID($other,3857)), ST_Distance($multi,$multi), ST_Distance($origin,$multi) = '5'",
        )->rows);
        self::assertSame([[null, null, null, null, null, null]], $db->query(
            "SELECT ST_Distance(NULL,$origin), ST_Distance($origin,NULL), ST_Distance($empty,$origin), ST_Distance($origin,$empty), ST_Distance_Sphere($origin,NULL,0), ST_Distance_Sphere($origin,$origin,NULL)",
        )->rows);
        $place = "ST_GeomFromText('POINT(28.5 -16.25)',4326)";
        $nearby = "ST_GeomFromText('POINT(28.4636 -16.2518)',4326)";
        self::assertSame([[1, 0]], $db->query(
            "SELECT ST_Distance_Sphere($place,$nearby) <= '20000', ST_Distance_Sphere($place,$nearby) <= '4000'",
        )->rows);
        foreach ([
            "$place,$nearby" => 4051.322464742249,
            "$origin, $multi" => 555810.7203217451,
            "$multi, $other" => 110923.81079006432,
            "$origin, POINT(3,4), 1" => 0.08724092633726477,
            "$origin, POINT(90,0), 3000000000" => 4712388980.384689,
            "$origin, POINT(1,0)" => 111194.68229846345,
            "$origin, POINT(180,0)" => 20015042.813723423,
            "$origin, POINT(0,90)" => 10007521.40686171,
            "$origin, POINT(0,-90)" => 10007521.40686171,
            'POINT(179,30), POINT(-179,30)' => 192592.39456902727,
            "ST_SRID($origin,4326),ST_SRID(POINT(-180,0),4326)" => 20015114.352233686,
            "ST_SRID($origin,4326),ST_SRID(POINT(1,0),4326),1" => M_PI / 180,
        ] as $args => $expected) {
            self::assertEqualsWithDelta($expected, $db->query("SELECT ST_Distance_Sphere($args)")->rows[0][0], $expected * 1e-12, $args);
        }
        $line = "ST_GeomFromText('LINESTRING(0 0,1 1)')";
        foreach ([
            "$origin, $line" => [3704, '22S00'],
            "$line, $origin" => [3704, '22S00'],
            "ST_SRID($origin,4326),ST_SRID($line,4326)" => [3618, '22S00'],
            "ST_SRID($origin,3857),ST_SRID($origin,3857)" => [3705, '22S00'],
            "$origin,ST_SRID($origin,3857)" => [3033, 'HY000'],
            "$origin,$origin,0" => [3706, '22003'],
            "$origin,$origin,-1" => [3706, '22003'],
            "$origin,POINT(-180,0)" => [3616, '22S02'],
            "ST_GeomFromText('MULTIPOINT(0 0,181 0)'),$origin" => [3616, '22S02'],
            "$origin,POINT(0,-91)" => [3617, '22S03'],
            "$origin,POINT(0,91)" => [3617, '22S03'],
            "$origin,POINT(180,0),1e308" => [3049, 'HY000'],
            "ST_GeomFromText('POINT(0 181)',4326),$place" => [3616, '22S02'],
            "$place,ST_GeomFromText('POINT(91 0)',4326)" => [3617, '22S03'],
            // Invalid coordinates already in the stored bytes still fail in ST_Distance_Sphere itself.
            "x'e610000001010000000000000000a066400000000000000000',$place" => [3731, '22S02'],
            "$place,x'e6100000010100000000000000000000000000000000c05640'" => [3732, '22S03'],
            "$origin,x'00'" => [3037, '22023'],
        ] as $args => [$errno, $state]) {
            $this->assertRefused("SELECT ST_Distance_Sphere($args)", $errno, $state, $passthrough);
        }
        $this->assertRefused('SELECT ST_Distance(POINT(-1e300,0),POINT(1e300,0))', 3037, '22023', $passthrough);
    }

    #[DataProvider('bothPaths')]
    public function testPlanarContainment(bool $passthrough): void
    {
        $db = self::with('no features', $passthrough);
        $box = 'POLYGON((0 0,4 0,4 4,0 4,0 0))';
        $hole = 'POLYGON((0 0,4 0,4 4,0 4,0 0),(1 1,1 3,3 3,3 1,1 1))';
        $dent = 'POLYGON((2 2,4 4,4 0,0 0,0 4,2 2))';
        $line = 'LINESTRING(0 0,4 4)';
        foreach ([
            [$box, 'POINT(1 1)', 1], [$box, 'POINT(1 0)', 0], [$box, 'POINT(-1 0)', 0],
            [$box, 'MULTIPOINT(0 0,1 1)', 1], [$box, 'MULTIPOINT(0 0,4 4)', 0], [$box, 'MULTIPOINT(1 1,5 5)', 0],
            [$box, $line, 1], [$box, 'LINESTRING(0 0,0 4,4 4)', 0], [$box, 'LINESTRING(1 1,3 3,5 5)', 0],
            [$box, 'MULTILINESTRING((0 0,0 4),(0 0,4 4))', 1], [$box, 'MULTILINESTRING((0 0,0 4),(4 0,4 4))', 0],
            [$box, $box, 1], [$box, 'POLYGON((0 0,4 0,4 4,0 0))', 1], [$box, 'POLYGON((1 1,2 1,2 5,1 1))', 0],
            [$box, 'GEOMETRYCOLLECTION EMPTY', null], [$box, 'GEOMETRYCOLLECTION(POINT(1 1),POINT(0 0))', 1],
            [$hole, 'POINT(2 2)', 0], [$hole, 'POINT(1 2)', 0], [$hole, 'POINT(0.5 2)', 1],
            [$dent, 'POINT(2 3)', 0], [$dent, 'POINT(2 1)', 1],
            [$line, 'POINT(1 1)', 1], [$line, 'POINT(0 0)', 0], [$line, 'POINT(4 4)', 0], [$line, 'POINT(2 0)', 0],
            [$line, 'MULTIPOINT(0 0,1 1)', 1], ['LINESTRING(0 0,4 4,0 0)', 'POINT(0 0)', 1],
            ['POINT(1 1)', 'POINT(1 1)', 1], ['POINT(1 1)', 'POINT(1 0)', 0], ['POINT(1 1)', $line, 0],
            [$line, $box, 0], ['POINT(1 1)', 'MULTIPOINT(1 1,1 1)', 1],
        ] as [$a, $b, $expected]) {
            $outer = "ST_GeomFromText('$a',3857)";
            $inner = "ST_GeomFromText('$b',3857)";
            self::assertSame([[$expected, $expected]], $db->query("SELECT ST_Contains($outer,$inner), ST_Within($inner,$outer)")->rows, "$a contains $b");
        }
        foreach ([$hole, $dent, $line, 'POLYGON((0 0,4 0,4 4,4 4,0 4,0 0))'] as $outer) {
            $this->assertRefused("SELECT ST_Contains(ST_GeomFromText('$outer'),ST_GeomFromText('$line'))", 1235, '42000', $passthrough);
        }
        $triangle = "ST_GeomFromText('POLYGON((0 0,4 0,4 4,0 0))')";
        foreach (['POINT(1 3)' => [1, 0], 'POINT(2 2)' => [0, 0], 'POINT(5 0)' => [1, 1], 'GEOMETRYCOLLECTION EMPTY' => [null, null]] as $text => $expected) {
            $g = "ST_GeomFromText('$text')";
            self::assertSame([$expected], $db->query("SELECT ST_Disjoint($triangle,$g), MBRDisjoint($g,$triangle)")->rows);
        }
        self::assertSame([[1, 1, 1, 1, null, null]], $db->query(
            "SELECT ST_Contains($triangle,Point(3,1))='1', ST_Within(Point(3,1),$triangle)='1', ST_Disjoint(Point(5,5),$triangle)='1', MBRDisjoint(Point(5,5),$triangle)='1', ST_Within(NULL,$triangle), ST_Disjoint(NULL,$triangle)",
        )->rows);
    }

    #[DataProvider('bothPaths')]
    public function testBoundingRectangles(bool $passthrough): void
    {
        $db = self::with('no features', $passthrough);
        self::assertSame([[null, null, null]], $db->query('SELECT MBRIntersects(NULL,NULL), MBRContains(NULL,NULL), MBRWithin(NULL,NULL)')->rows);
        $box = "ST_GeomFromText('POLYGON((0 0,4 0,4 4,0 0))')";
        foreach ([
            'POINT(1 3)' => [1, 1], // Outside the triangle but inside its rectangle.
            'POINT(0 1)' => [1, 0], 'POINT(4 1)' => [1, 0], 'POINT(2 0)' => [1, 0], 'POINT(2 4)' => [1, 0],
            'POINT(-1 2)' => [0, 0], 'POINT(5 2)' => [0, 0], 'POINT(2 -1)' => [0, 0], 'POINT(2 5)' => [0, 0],
            'LINESTRING(0 1,4 1)' => [1, 1], 'LINESTRING(0 1,0 3)' => [1, 0], 'LINESTRING(-1 1,5 1)' => [1, 0],
            'MULTIPOINT((0 0),(4 4))' => [1, 1], 'GEOMETRYCOLLECTION EMPTY' => [null, null],
        ] as $text => [$meets, $inside]) {
            $g = "ST_GeomFromText('$text')";
            self::assertSame([[$meets, $meets, $inside, $inside]], $db->query(
                "SELECT MBRIntersects($box, $g), MBRIntersects($g, $box), MBRContains($box, $g), MBRWithin($g, $box)",
            )->rows, $text);
        }
        foreach ([
            'POINT(1 2)' => 'POINT(1 2)',
            'LINESTRING(2 3,2 -1)' => 'LINESTRING(2 -1,2 3)',
            'LINESTRING(5 2,-2 2)' => 'LINESTRING(-2 2,5 2)',
            'LINESTRING(1 2,1 2)' => 'POINT(1 2)',
            'GEOMETRYCOLLECTION(POINT(-1 6),LINESTRING(7 3,2 -3),POINT(0 9))' => 'POLYGON((-1 -3,7 -3,7 9,-1 9,-1 -3))',
            'GEOMETRYCOLLECTION EMPTY' => 'GEOMETRYCOLLECTION EMPTY',
        ] as $input => $output) {
            $g = "ST_Envelope(ST_GeomFromText('$input',3857))";
            self::assertSame([[$output, 3857]], $db->query("SELECT ST_AsText($g), ST_SRID($g)")->rows);
        }
        self::assertSame([[1, 1, 0, 1, null]], $db->query(
            'SELECT MBRContains(POINT(1,1),POINT(1,1)), MBRContains(POINT(1,1),POINT(1.0000000000000002,1)),'
            . " MBRIntersects(POINT(1,1),POINT(1.0000000000000002,1)), MBRContains(ST_GeomFromText('LINESTRING(1 1,1 9)'),POINT(1,3)), ST_Envelope(NULL)",
        )->rows);
        $point = "ST_GeomFromText('POINT(1 2)',3857)";
        self::assertSame([[1, 3857]], $db->query("SELECT ST_Intersects($point,ST_GeomFromText('LINESTRING(0 0,2 4)',3857)), ST_SRID(ST_Buffer($point,1))")->rows);
        $this->assertRefused("SELECT MBRIntersects(Point(1,2),$point)", 3033, 'HY000', $passthrough);
        $this->assertRefused("SELECT ST_Envelope(ST_GeomFromText('POINT(1 2)',4326))", 3618, '22S00', $passthrough);
    }

    public function testOnlyOverlappingSectionsNeedSegmentComparisons(): void
    {
        $candidates = new \ReflectionMethod(Geometry::class, 'candidates');
        $line = array_map(static fn (int $i): array => [$i * 1.0, $i * 2.0], range(0, 34));
        foreach ([[16.0, 32.0], [16.000000000000004, 32.0]] as $point) {
            self::assertSame([[1, 17, 1, 2], [17, 33, 1, 2]], iterator_to_array($candidates->invoke(null, $line, [$point, $point])));
        }
        self::assertSame([[1, 17, 1, 2]], iterator_to_array($candidates->invoke(null, $line, [[0.0, 0.0], [1.0, 1.0]])));
        self::assertSame([[1, 17, 1, 17]], iterator_to_array($candidates->invoke(null, array_slice($line, 0, 17), array_slice($line, 0, 17))));
        foreach ([[33.0, 67.0], [34.0, 68.0]] as $point) {
            self::assertSame([[1, 2, 33, 35]], iterator_to_array($candidates->invoke(null, [$point, $point], $line)));
        }
        foreach ([[-1, 1], [35, 68], [1, -1], [34, 69]] as $point) {
            self::assertSame([], iterator_to_array($candidates->invoke(null, $line, [$point, $point])));
        }
    }

    public function testCrossingOnTheLastSegmentOfALongLine(): void
    {
        $points = implode(',', array_map(static fn (int $x): string => "$x 0", range(0, 33)));
        foreach ([true, false] as $passthrough) {
            $engine = Engine::open(':memory:', ['passthrough' => $passthrough]);
            self::assertSame([[1]], $engine->query("SELECT ST_Intersects(ST_GeomFromText('LINESTRING($points)'), ST_GeomFromText('LINESTRING(32.5 -1,32.5 1)'))")->rows);
        }
    }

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
        $this->assertRefused("SELECT ST_PointFromText('LINESTRING(0 0,1 1)')", 3516, '22S01');
        $this->assertRefused("SELECT ST_X(ST_GeomFromText('LINESTRING(0 0,1 1)'))", 3516, '22S01');
        $this->assertRefused("SELECT ST_Y(ST_GeomFromText('GEOMETRYCOLLECTION EMPTY'))", 3516, '22S01');
    }

    #[DataProvider('bothPaths')]
    public function testTypedTextConstructors(bool $passthrough): void
    {
        $db = self::with('no features', $passthrough);
        $collections = ['ST_GeomCollFromText', 'ST_GeomCollFromTxt', 'ST_GeometryCollectionFromText'];
        foreach ([
            'LINESTRING(0 0,1 2)' => ['ST_LineFromText', 'ST_LineStringFromText'],
            'POLYGON((0 0,1 0,1 1,0 0))' => ['ST_PolyFromText', 'ST_PolygonFromText'],
            'MULTIPOINT(1 2,3 4)' => ['ST_MPointFromText', 'ST_MultiPointFromText', ...$collections],
            'MULTILINESTRING((1 2,3 4))' => ['ST_MLineFromText', 'ST_MultiLineStringFromText', ...$collections],
            'MULTIPOLYGON(((0 0,1 0,1 1,0 0)))' => ['ST_MPolyFromText', 'ST_MultiPolygonFromText', ...$collections],
            'GEOMETRYCOLLECTION EMPTY' => $collections,
        ] as $wkt => $names) {
            foreach ($names as $name) {
                $call = "$name('$wkt',4326)";
                self::assertSame([[1, 'blob']], $db->query("SELECT $call = ST_GeomFromText('$wkt',4326), TYPEOF($call)")->rows, $name);
            }
        }
        $this->assertRefused("SELECT ST_GeomCollFromTxt('POINT(0 0)')", 3516, '22S01', $passthrough);
        $this->assertRefused("SELECT ST_MPointFromText('MULTILINESTRING((1 2,3 4))')", 3516, '22S01', $passthrough);
        $this->assertRefused("SELECT ST_GeomCollFromTxt('MULTIPOINT(92 0)',4326)", 3617, '22S03', $passthrough);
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
            [[3857, 'POINT(1 2)', 1.0, 2.0, '0101000000000000000000F03F0000000000000040'], [null, null, null, null, null]],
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
                ['E6100000010200000002000000' . '00000000000030C00000000000003C40' . '0000000000000040000000000000F03F', 'LINESTRING(28 -16,1 2)', 4326],
                ['E61000000101000000' . '00000000000030C00000000000003C40', 'POINT(28 -16)', 4326],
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

    #[DataProvider('bothPaths')]
    public function testAxisOrder(bool $passthrough): void
    {
        $db = self::with('no features', $passthrough);
        $point = "ST_GeomFromText('POINT(30 12)',4326)";
        $xy = "' AXIS-ORDER = LONG-LAT '";
        self::assertSame([['POINT(12 30)', 'POINT(30 12)', 'POINT(30 12)', 'POINT(30 12)', 'POINT(12 30)']], $db->query(
            "SELECT ST_AsText($point,$xy), ST_AsWKT($point,'axis-order=lat-long'), ST_AsText($point,'axis-order=srid-defined'),
                ST_AsText(ST_GeomFromText('POINT(30 12)',0),$xy), ST_AsText(ST_GeomFromText('POINT(30 12)',4326,$xy))",
        )->rows);
        self::assertSame([[1, 1, 'blob', null, null, null]], $db->query(
            "SELECT ST_AsWKB($point,$xy) = ST_AsBinary(Point(12,30)), ST_AsBinary($point,'  ') = ST_AsWKB(Point(30,12)),
                TYPEOF(ST_AsBinary($point,$xy)), ST_AsWKT(NULL,'bad'), ST_AsText($point,NULL), ST_GeomFromText('bad',0,NULL)",
        )->rows);
        foreach ([
            'foo=long-lat' => 3558, 'axis-order=bad' => 3559, 'foo=1,axis-order=bad' => 3559,
            'long-lat' => 3560, 'a=b=c' => 3560, 'a=,b=c' => 3560, 'axis-order=lat-long,foo' => 3560,
            ',x=y' => 3561, '=lat-long' => 3561, 'x=y, =bad' => 3561, 'axis-order=' => 3562, 'x=y,' => 3562,
            'x= =y' => 3563, 'x=y,,z=w' => 3563, 'axis-order=bad,AXIS-ORDER=lat-long' => 3564,
        ] as $option => $error) {
            $this->assertRefused("SELECT ST_GeomFromText('bad',0,'$option')", $error, '22023', $passthrough);
            $this->assertRefused("SELECT ST_AsWKB($point,'$option')", $error, '22023', $passthrough);
        }
        $this->assertRefused("SELECT ST_AsText(Point(0,0),'axis-order=bad')", 3559, '22023', $passthrough);
        $this->assertRefused("SELECT ST_AsText(x'01',NULL)", 3037, '22023', $passthrough);
    }

    #[DataProvider('bothPaths')]
    public function testGeometryArguments(bool $passthrough): void
    {
        $db = self::with('no features', $passthrough);
        self::assertSame([[4326, 4326, 3857, 0, null, null]], $db->query(
            "SELECT ST_SRID(ST_PointFromText('POINT(30 12)',4325.5)), ST_SRID(ST_GeomFromText('POINT(30 12)','4326.9')),
                ST_SRID(ST_GeomCollFromTxt('GEOMETRYCOLLECTION EMPTY',' 3857 metres')), ST_SRID(ST_GeomFromText('POINT(1 1)',-0.4)),
                ST_GeomFromText('POINT(0 1)',NULL), ST_PointFromText(NULL,-1)",
        )->rows);
        foreach (['-0.5', '4294967296', "'4294967296'"] as $srid) {
            $this->assertRefused("SELECT ST_PointFromText('POINT(1 1)',$srid)", 1690, '22003', $passthrough);
        }
        self::assertSame([[4326, 'POLYGON']], $db->query("SELECT ST_SRID(ST_SRID(Point(1,1),4325+GET_LOCK('sr',0))), ST_GeometryType(ST_Buffer(Point(0,0),GET_LOCK('radius',0)))")->rows);
        self::assertSame([[2]], $db->query('SELECT RELEASE_ALL_LOCKS()')->rows);
    }

    #[DataProvider('bothPaths')]
    public function testGeographicText(bool $passthrough): void
    {
        $db = self::with('no features', $passthrough);
        foreach ([
            "ST_GeomFromText('POINT(200 100)',4326)" => [3617, '22S03'],
            "ST_GeometryFromText('POINT(100 200)','4326')" => [3616, '22S02'],
            "ST_GeomFromText('GEOMETRYCOLLECTION(POINT(1 1),POINT(-91 0))',4326)" => [3617, '22S03'],
            "ST_PointFromText('POINT(-181 40)',4326,'axis-order=long-lat')" => [3616, '22S02'],
            "ST_LineStringFromText('LINESTRING(0 0,1 -181)',4326)" => [3616, '22S02'],
            "ST_PolygonFromText('POLYGON((20 0,1 0,1 181,20 0))',4326)" => [3616, '22S02'],
            "ST_LineStringFromText('POINT(92 45)',4326)" => [3516, '22S01'],
            "ST_PolygonFromText('POINT(1 2)')" => [3516, '22S01'],
        ] as $call => [$error, $state]) {
            $this->assertRefused("SELECT $call", $error, $state, $passthrough);
        }
        self::assertSame([['POINT(90.00000000000001 180.00000000000003)', 'POINT(-90 -180)', 'POINT(200 100)']], $db->query(
            "SELECT ST_AsText(ST_PointFromText('POINT(90.00000000000001 180.00000000000003)',4326)),
                ST_AsText(ST_GeomFromText('POINT(-180 -90)',4326,'axis-order=long-lat')),
                ST_AsText(ST_PointFromText('POINT(200 100)',3857))",
        )->rows);
    }

    #[DataProvider('bothPaths')]
    public function testGeographicPoints(bool $passthrough): void
    {
        $db = self::with('no features', $passthrough);
        $a = "ST_GeomFromText('POINT(1 2)',4326)";
        $b = "ST_GeomFromText('POINT(1.00000000000001 2.00000000000001)',4326)";
        $empty = "ST_GeomFromText('GEOMETRYCOLLECTION EMPTY',4326)";
        self::assertSame([[1, 1, 1, 0, 0, 1, 1, 1]], $db->query("SELECT
            ST_Intersects($a,$b), ST_Contains($a,$b), ST_Within($a,$b), ST_Disjoint($a,$b),
            MBRIntersects($a,$b), MBRContains($a,$b), MBRWithin($a,$b), MBRDisjoint($a,$b)")->rows);
        self::assertSame([[0, 0, 1, 0, null, null]], $db->query("SELECT
            ST_Intersects($a,ST_GeomFromText('POINT(1.00000000000005 2)',4326)),
            MBRContains($a,ST_GeomFromText('POINT(1 3)',4326)),
            MBRIntersects($a,ST_GeomFromText('POINT(2 1)',4326,'axis-order=long-lat')),
            ST_Contains(ST_GeomFromText('POINT(90 70)',4326),ST_GeomFromText('POINT(90 80)',4326)),
            MBRWithin($a,$empty), ST_Intersects($empty,$a)")->rows);
    }

    #[DataProvider('bothPaths')]
    public function testGeographicBounds(bool $passthrough): void
    {
        $db = self::with('no features', $passthrough);
        $box = "ST_GeomFromText('POLYGON((28 -17,28 -16,29 -16,29 -17,28 -17))',4326)";
        foreach ([
            ['28.5 -16.5', 1, 1], ['29.0009298673 -16.5', 1, 1], ['29.0009298675 -16.5', 0, 0],
            ['28 -16.5', 0, 1], ['27.9999 -16.5', 0, 0], ['28.5 -17', 0, 1], ['29 -16', 0, 1],
            ['28.5 -17.001', 0, 0], ['28.5 -15.999', 0, 0],
        ] as [$coordinates, $inside, $meet]) {
            $point = "ST_GeomFromText('POINT($coordinates)',4326)";
            self::assertSame([[$inside, $inside, $meet, 1 - $meet]], $db->query("SELECT
                MBRContains($box,$point), MBRWithin($point,$box),
                MBRIntersects($point,$box), MBRDisjoint($box,$point)")->rows, $coordinates);
        }
        // This southern edge spans 90 degrees. Both orientations have the same extreme latitude.
        foreach (['-65 -45,-65 45,-64 45,-64 -45,-65 -45', '-65 45,-64 45,-64 -45,-65 -45,-65 45'] as $ring) {
            $south = "ST_GeomFromText('POLYGON(($ring))',4326)";
            self::assertSame([[1, 0, 0, 1]], $db->query("SELECT
                MBRContains($south,ST_GeomFromText('POINT(-71.7565505144 0)',4326)),
                MBRContains($south,ST_GeomFromText('POINT(-71.7565505146 0)',4326)),
                MBRContains($south,ST_GeomFromText('POINT(-63.9 0)',4326)),
                MBRDisjoint($box,$south)")->rows);
        }
        foreach ([
            'LINESTRING(0 0,1 0,1 1,0 1,0 0)', 'POLYGON((0 0,1 0,1 1,0 0))',
            'POLYGON((0 0,2 0,2 2,0 2,0 0),(0.5 0.5,1 0.5,1 1,0.5 1,0.5 0.5))',
            'MULTIPOLYGON(((0 0,1 0,1 1,0 1,0 0)),((2 2,3 2,3 3,2 3,2 2)))',
            'POLYGON((0 0,1 0,1 1,0 2,0 0))', 'POLYGON((0 0,1 0,1 1,-1 1,0 0))',
            'POLYGON((0 0,1 0,2 1,0 1,0 0))', 'POLYGON((0 0,1 -1,1 1,0 1,0 0))',
            'POLYGON((0 0,1 0,1 0,0 0,0 0))', 'POLYGON((0 0,0 0,0 1,0 1,0 0))',
            'POLYGON((0 170,1 170,1 -170,0 -170,0 170))', 'POLYGON((0 0,1 0,1 180,0 180,0 0))',
            'POLYGON((89 0,90 0,90 1,89 1,89 0))', 'POLYGON((-90 0,-89 0,-89 1,-90 1,-90 0))',
        ] as $other) {
            $this->assertRefused("SELECT MBRWithin(ST_GeomFromText('$other',4326),$box)", 1235, '42000', $passthrough);
        }
    }

    #[DataProvider('bothPaths')]
    public function testGeographicPolygons(bool $passthrough): void
    {
        $db = self::with('no features', $passthrough);
        $box = '28 -17,28 -16,29 -16,29 -17,28 -17';
        $south = '-65 -45,-65 45,-64 45,-64 -45,-65 -45';
        $hole = $box . '),(28.4 -16.6,28.6 -16.6,28.6 -16.4,28.4 -16.4,28.4 -16.6';
        foreach ([
            [$box, '28 -16.5', -1], [$box, '28.0002 -16.5', -1], [$box, '28.001 -16.5', 1],
            [$box, '29 -16.5', 1], [$box, '29.0009298678 -16.5', 1], [$box, '29.0009298680 -16.5', -1],
            [$box, '28.5 -17', 0], [$box, '29 -16', 0], [$box, '28.5 -15', -1],
            [$south, '-71.7565288296 0', 1], [$south, '-71.7565288298 0', -1],
            [$hole, '28.5 -16.5', -1], [$hole, '28.5 -16.4', 0], [$hole, '28.5 -16.7', 1],
            [$hole, '27.9 -16.8', -1], [$hole, '28.5 -17', 0], [$hole, '28.3 -16.6', 1],
            ['0 0,1 0,1 1,0 1,0 0', '0 0.5', 0],
            ['0 0,1 0,1 1,0 0', '0.5 0.5', -1],
        ] as [$ring, $point, $expected]) {
            $a = "ST_GeomFromText('POLYGON(($ring))',4326)";
            $b = "ST_GeomFromText('POINT($point)',4326)";
            $inside = (int) ($expected === 1);
            $meet = (int) ($expected >= 0);
            self::assertSame([[$inside, 0, $inside, 0, $meet, $meet, 1 - $meet, 1 - $meet]], $db->query("SELECT
                ST_Contains($a,$b), ST_Contains($b,$a), ST_Within($b,$a), ST_Within($a,$b),
                ST_Intersects($a,$b), ST_Intersects($b,$a), ST_Disjoint($a,$b), ST_Disjoint($b,$a)")->rows, $point);
        }

        foreach (['0 -90,1 -90,1 90,0 -90', '0 0,90 1,0 1,0 0', '0 0,-90 1,0 1,0 0'] as $ring) {
            $this->assertRefused("SELECT ST_Within(ST_GeomFromText('POINT(0 1)',4326),ST_GeomFromText('POLYGON(($ring))',4326))", 1235, '42000', $passthrough);
        }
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
            self::assertSame(3516, $e->errno);
        }
    }

    /** Without a reference system, or with the number 0, it is the same geometry. */
    public function testNoReferenceSystem(): void
    {
        $engine = Engine::open(':memory:', ['translator' => MYSQL_SHIM_TRANSLATOR]);
        $point = "ST_GeomFromText('POINT(1 2)')";

        self::assertSame(
            [[0, 1, 1, 1]],
            $engine->query("SELECT ST_SRID(ST_PointFromText('POINT(1 2)')), $point = ST_PointFromText('POINT(1 2)'), $point = ST_GeomFromText('POINT(1 2)', 0), $point = ST_GeomFromText('POINT(1 2)', '0')")->rows,
        );
    }

    /** @return iterable<string, array{bool}> */
    public static function bothPaths(): iterable
    {
        yield 'direct' => [true];
        yield 'translated' => [false];
    }

    /**
     * Pairs of geometries, with what MySQL 8.4 answers for them in both orders. MariaDB 11.8 compares the numbers as
     * they are, and MySQL takes two that differ in their last bit for the same one: where they do not agree, a
     * comment has the answer of MariaDB, and the engine gives the one of MySQL.
     *
     * @return iterable<string, array{string, string, ?int, bool}>
     */
    public static function pairs(): iterable
    {
        $square = 'POLYGON((0 0,4 0,4 4,0 4,0 0))';
        $holed = 'POLYGON((0 0,10 0,10 10,0 10,0 0),(4 4,6 4,6 6,4 6,4 4))';
        $holedOtherWay = 'POLYGON((0 0,0 10,10 10,10 0,0 0),(4 4,4 6,6 6,6 4,4 4))';
        $twoHoles = 'POLYGON((0 0,10 0,10 10,0 10,0 0),(1 1,3 1,3 3,1 3,1 1),(6 6,8 6,8 8,6 8,6 6))';
        $tent = 'POLYGON((0 0,2 2,4 0,0 0))';
        $slab = 'POLYGON((1 1,1 2,4 2,4 1,1 1))';
        $slabOtherWay = 'POLYGON((1 1,4 1,4 2,1 2,1 1))';
        $pit = 'POLYGON((-10 -10,20 -10,20 20,-10 20,-10 -10),(1 1,4 1,4 2,1 2,1 1))';
        $pitOtherWay = 'POLYGON((-10 -10,20 -10,20 20,-10 20,-10 -10),(1 1,1 2,4 2,4 1,1 1))';
        $pairs = [
            'a point and itself' => ['POINT(1 2)', 'POINT(1 2)', 1],
            'two points' => ['POINT(1 2)', 'POINT(2 1)', 0],
            'two points with the same x' => ['POINT(1 2)', 'POINT(1 3)', 0],
            'two points with the same y' => ['POINT(1 2)', 'POINT(3 2)', 0],
            'the last bit of x' => ['POINT(1 1)', 'POINT(1.0000000000000002 1)', 1], // MariaDB: 0
            'two bits of x' => ['POINT(1 1)', 'POINT(1.0000000000000004 1)', 0],
            'the last bit of y' => ['POINT(1 1)', 'POINT(1 1.0000000000000002)', 1], // MariaDB: 0
            'two bits of y' => ['POINT(1 1)', 'POINT(1 1.0000000000000004)', 0],
            'the last bit of a larger number' => ['POINT(100 100)', 'POINT(100.00000000000001 100)', 1], // MariaDB: 0
            'two bits of a larger number' => ['POINT(100 100)', 'POINT(100.00000000000003 100)', 0],
            'the last bit of a negative number' => ['POINT(-100 -100)', 'POINT(-100.00000000000001 -100)', 1], // MariaDB: 0
            'two bits of a negative number' => ['POINT(-100 -100)', 'POINT(-100.00000000000003 -100)', 0],
            'the last bit of 1, next to 0' => ['POINT(0 0)', 'POINT(2.220446049250313e-16 0)', 1], // MariaDB: 0
            'more than the last bit of 1, next to 0' => ['POINT(0 0)', 'POINT(2.2204460492503136e-16 0)', 0],
            'the last bit of 1, under 0' => ['POINT(0 0)', 'POINT(0 -2.220446049250313e-16)', 1], // MariaDB: 0
            'more than the last bit of 1, under 0' => ['POINT(0 0)', 'POINT(0 -2.2204460492503136e-16)', 0],
            'a point in the middle of a line' => ['POINT(1 1)', 'LINESTRING(0 0,2 2)', 1],
            'a point at the start of a line' => ['POINT(0 0)', 'LINESTRING(0 0,2 2)', 1],
            'a point at the end of a line' => ['POINT(2 2)', 'LINESTRING(0 0,2 2)', 1],
            'a point after the end of a line' => ['POINT(3 3)', 'LINESTRING(0 0,2 2)', 0],
            'a point before the start of a line' => ['POINT(-1 -1)', 'LINESTRING(0 0,2 2)', 0],
            'a point over a line' => ['POINT(1 2)', 'LINESTRING(0 0,2 2)', 0],
            'a point under a line' => ['POINT(1 0)', 'LINESTRING(0 0,2 2)', 0],
            'a point over a line that goes back' => ['POINT(1 2)', 'LINESTRING(2 2,0 0)', 0],
            'a point in the middle of a line that goes back' => ['POINT(1 1)', 'LINESTRING(2 2,0 0)', 1],
            'a point at the corner of a line' => ['POINT(2 2)', 'LINESTRING(0 0,2 2,4 0)', 1],
            'a point over the corner of a line' => ['POINT(2 3)', 'LINESTRING(0 0,2 2,4 0)', 0],
            'a point under the corner of a line' => ['POINT(2 1)', 'LINESTRING(0 0,2 2,4 0)', 0],
            'a point on the second part of a line' => ['POINT(3 1)', 'LINESTRING(0 0,2 2,4 0)', 1],
            'a point on a line that goes up' => ['POINT(1 1)', 'LINESTRING(1 0,1 2)', 1],
            'a point at the top of a line that goes up' => ['POINT(1 2)', 'LINESTRING(1 0,1 2)', 1],
            'a point at the bottom of a line that goes up' => ['POINT(1 0)', 'LINESTRING(1 0,1 2)', 1],
            'a point over a line that goes up' => ['POINT(1 3)', 'LINESTRING(1 0,1 2)', 0],
            'a point under a line that goes up' => ['POINT(1 -1)', 'LINESTRING(1 0,1 2)', 0],
            'a point on a line that goes down' => ['POINT(1 1)', 'LINESTRING(1 2,1 0)', 1],
            'a point over a line that goes down' => ['POINT(1 3)', 'LINESTRING(1 2,1 0)', 0],
            'a point beside a line that goes up' => ['POINT(2 1)', 'LINESTRING(1 0,1 2)', 0],
            'a point inside a line that closes' => ['POINT(2 2)', 'LINESTRING(0 0,4 0,4 4,0 4,0 0)', 0],
            'a point on a line that closes' => ['POINT(4 2)', 'LINESTRING(0 0,4 0,4 4,0 4,0 0)', 1],
            'the last bit of 1 over a line' => ['POINT(0.5 2.220446049250313e-16)', 'LINESTRING(0 0,1 0)', 1], // MariaDB: 0
            'more than the last bit of 1 over a line' => ['POINT(0.5 2.2204460492503136e-16)', 'LINESTRING(0 0,1 0)', 0],
            'the last bit of 1 under a line' => ['POINT(0.5 -2.220446049250313e-16)', 'LINESTRING(0 0,1 0)', 1], // MariaDB: 0
            'more than the last bit of 1 under a line' => ['POINT(0.5 -2.2204460492503136e-16)', 'LINESTRING(0 0,1 0)', 0],
            'the last bit of 1 over a long line' => ['POINT(50 2.220446049250313e-16)', 'LINESTRING(0 0,100 0)', 1],
            'more than the last bit of 1 over a long line' => ['POINT(50 2.2204460492503136e-16)', 'LINESTRING(0 0,100 0)', 0], // MariaDB: 1
            'the last bit after the end of a line' => ['POINT(1.0000000000000002 0)', 'LINESTRING(0 0,1 0)', 1], // MariaDB: 0
            'two bits after the end of a line' => ['POINT(1.0000000000000004 0)', 'LINESTRING(0 0,1 0)', 0],
            'the last bit of 1 before the start of a line' => ['POINT(-2.220446049250313e-16 0)', 'LINESTRING(0 0,1 0)', 1], // MariaDB: 0
            'more than the last bit of 1 before the start of a line' => ['POINT(-2.2204460492503136e-16 0)', 'LINESTRING(0 0,1 0)', 0],
            'the rounding starts from the first point in order' => ['POINT(1.0000000000000002 2.2204460492503131e-16)', 'LINESTRING(0 1.0000000000000002,2.9999999999999991 3,0.99999999999999989 0)', 1], // MariaDB: 0
            'a point above the end of a line, within its last bit' => ['POINT(1.0000000000000002 5)', 'LINESTRING(0 0,1 1)', 0],
            'a point in a polygon' => ['POINT(2 2)', $holed, 1],
            'a point in a hole' => ['POINT(5 5)', $holed, 0],
            'a point on the edge of a hole' => ['POINT(4 5)', $holed, 1],
            'a point on the corner of a hole' => ['POINT(4 4)', $holed, 1],
            'a point on an edge' => ['POINT(0 5)', $holed, 1],
            'a point on the first corner' => ['POINT(0 0)', $holed, 1],
            'a point on another corner' => ['POINT(10 10)', $holed, 1],
            'a point to the right of a polygon' => ['POINT(11 5)', $holed, 0],
            'a point to the left of a polygon' => ['POINT(-1 5)', $holed, 0],
            'a point over a polygon' => ['POINT(5 11)', $holed, 0],
            'a point under a polygon' => ['POINT(5 -1)', $holed, 0],
            'a point on the line of an edge, after it' => ['POINT(12 0)', $holed, 0],
            'a point over a corner' => ['POINT(10 11)', $holed, 0],
            'a point between the hole and the edge' => ['POINT(5 8)', $holed, 1],
            'a point in a polygon that goes the other way' => ['POINT(2 2)', $holedOtherWay, 1],
            'a point in a hole that goes the other way' => ['POINT(5 5)', $holedOtherWay, 0],
            'a point on the edge of a hole that goes the other way' => ['POINT(6 5)', $holedOtherWay, 1],
            'a point out of a polygon that goes the other way' => ['POINT(11 5)', $holedOtherWay, 0],
            'a point in the second hole' => ['POINT(7 7)', $twoHoles, 0],
            'a point in the first hole' => ['POINT(2 2)', $twoHoles, 0],
            'a point between two holes' => ['POINT(5 5)', $twoHoles, 1],
            'a point on the edge of the second hole' => ['POINT(8 7)', $twoHoles, 1],
            'a point under the top of a triangle' => ['POINT(2 1)', $tent, 1],
            'a point over the top of a triangle' => ['POINT(2 3)', $tent, 0],
            'a point under a triangle' => ['POINT(2 -1)', $tent, 0],
            'a point at the top of a triangle' => ['POINT(2 2)', $tent, 1],
            'a point on the base of a triangle' => ['POINT(2 0)', $tent, 1],
            'a point beside the slope of a triangle' => ['POINT(1 1.5)', $tent, 0],
            'a point on the slope of a triangle' => ['POINT(1 1)', $tent, 1],
            'a point at the height of a corner, outside' => ['POINT(5 0)', $tent, 0],
            'a point straight over a corner, outside' => ['POINT(4 1)', $tent, 0],
            'a point straight over a corner, within the last bit' => ['POINT(4.000000000000001 1)', $tent, 0],
            'a point straight under an edge that goes up' => ['POINT(4 -1)', $square, 0],
            'a point straight over an edge that goes up' => ['POINT(4 5)', $square, 0],
            'two lines that cross' => ['LINESTRING(0 0,2 2)', 'LINESTRING(0 2,2 0)', 1],
            'two lines side by side' => ['LINESTRING(0 0,2 0)', 'LINESTRING(0 1,2 1)', 0],
            'two lines that would cross further on' => ['LINESTRING(0 0,1 1)', 'LINESTRING(3 0,2 1)', 0],
            'a line that would cross another one further on' => ['LINESTRING(0 0,4 0)', 'LINESTRING(2 3,2 1)', 0],
            'the end of a line on the middle of another one' => ['LINESTRING(0 0,2 0)', 'LINESTRING(1 5,1 0)', 1],
            'the start of a line on the middle of another one' => ['LINESTRING(0 0,2 0)', 'LINESTRING(1 0,1 5)', 1],
            'the end of a line on the start of another one' => ['LINESTRING(0 0,1 1)', 'LINESTRING(1 1,2 0)', 1],
            'two lines that end in the same point' => ['LINESTRING(0 0,1 1)', 'LINESTRING(2 0,1 1)', 1],
            'two lines that start in the same point' => ['LINESTRING(1 1,0 0)', 'LINESTRING(1 1,2 0)', 1],
            'two lines over each other' => ['LINESTRING(0 0,2 0)', 'LINESTRING(1 0,3 0)', 1],
            'two lines over each other, one going back' => ['LINESTRING(0 0,2 0)', 'LINESTRING(3 0,1 0)', 1],
            'a line and the same one' => ['LINESTRING(0 0,2 0)', 'LINESTRING(0 0,2 0)', 1],
            'a line and the same one going back' => ['LINESTRING(0 0,2 0)', 'LINESTRING(2 0,0 0)', 1],
            'a line that goes on where another one ends' => ['LINESTRING(0 0,1 0)', 'LINESTRING(1 0,2 0)', 1],
            'a line that comes back to where another one ends' => ['LINESTRING(0 0,1 0)', 'LINESTRING(2 0,1 0)', 1],
            'two lines that leave the same point in one line' => ['LINESTRING(1 0,0 0)', 'LINESTRING(1 0,2 0)', 1],
            'two lines in one line, apart' => ['LINESTRING(0 0,1 0)', 'LINESTRING(2 0,3 0)', 0],
            'two lines in one line, apart, one going back' => ['LINESTRING(1 0,0 0)', 'LINESTRING(2 0,3 0)', 0],
            'a line inside another one' => ['LINESTRING(0 0,10 0)', 'LINESTRING(3 0,4 0)', 1],
            'a line inside another one from its start' => ['LINESTRING(0 0,10 0)', 'LINESTRING(0 0,4 0)', 1],
            'a line inside another one to its end' => ['LINESTRING(0 0,10 0)', 'LINESTRING(10 0,4 0)', 1],
            'two lines that go up over each other' => ['LINESTRING(0 0,0 2)', 'LINESTRING(0 1,0 3)', 1],
            'two lines that go up, apart' => ['LINESTRING(0 0,0 1)', 'LINESTRING(0 2,0 3)', 0],
            'two lines that go up, end to end' => ['LINESTRING(0 0,0 1)', 'LINESTRING(0 1,0 3)', 1],
            'two slanted lines in one line, apart' => ['LINESTRING(0 0,1 1)', 'LINESTRING(2 2,3 3)', 0],
            'two slanted lines over each other' => ['LINESTRING(0 0,2 2)', 'LINESTRING(1 1,3 3)', 1],
            'two steep lines in one line, apart' => ['LINESTRING(0 0,1 3)', 'LINESTRING(2 6,3 9)', 0],
            'two steep lines over each other' => ['LINESTRING(0 0,1 3)', 'LINESTRING(0.5 1.5,3 9)', 1],
            'two flat lines in one line, apart' => ['LINESTRING(0 0,3 1)', 'LINESTRING(6 2,9 3)', 0],
            'two flat lines over each other' => ['LINESTRING(0 0,3 1)', 'LINESTRING(1.5 0.5,9 3)', 1],
            'the corner of a line on the start of another one' => ['LINESTRING(0 0,1 1,2 0)', 'LINESTRING(1 1,1 5)', 1],
            'the corner of a line on the end of another one' => ['LINESTRING(0 0,1 1,2 0)', 'LINESTRING(1 5,1 1)', 1],
            'the corners of two lines' => ['LINESTRING(0 0,1 1,2 0)', 'LINESTRING(0 2,1 1,2 2)', 1],
            'the corner of a line on the middle of another one' => ['LINESTRING(0 0,1 1,2 0)', 'LINESTRING(0 1,2 1)', 1],
            'a line that follows another one from its corner' => ['LINESTRING(0 0,1 1,2 0)', 'LINESTRING(5 5,1 1,0 0)', 1],
            'the second part of a line crosses' => ['LINESTRING(9 9,8 8,0 0)', 'LINESTRING(0 2,2 0)', 1],
            'the second parts of two lines cross' => ['LINESTRING(9 9,8 8,0 0)', 'LINESTRING(9 0,0 2,2 0)', 1],
            'the end of a line a bit from the start of another one' => ['LINESTRING(3.9999999999999996 3,1.0000000000000004 2)', 'LINESTRING(1 2,4 2)', 1],
            'the end of a line a bit from the end of another one' => ['LINESTRING(3.9999999999999996 3,1.0000000000000004 2)', 'LINESTRING(4 2,1 2)', 1],
            'the end of a line a bit from the corner of another one' => ['LINESTRING(3.9999999999999996 3,1.0000000000000004 2)', 'LINESTRING(1 1,1 2,4 2)', 0], // MariaDB: 1
            'the end of a line a bit from the corner of another one that comes back' => ['LINESTRING(3.9999999999999996 3,1.0000000000000004 2)', 'LINESTRING(4 2,1 2,1 1)', 1],
            'the start of a line a bit from the corner of another one' => ['LINESTRING(1.0000000000000004 2,3.9999999999999996 3)', 'LINESTRING(1 1,1 2,4 2)', 0], // MariaDB: 1
            'the start of a line a bit from the corner of another one that comes back' => ['LINESTRING(1.0000000000000004 2,3.9999999999999996 3)', 'LINESTRING(4 2,1 2,1 1)', 1],
            'the corner of a line a bit from the corner of another one' => ['LINESTRING(3.9999999999999996 3,1.0000000000000004 2,3.9999999999999996 4)', 'LINESTRING(1 1,1 2,4 2)', 0], // MariaDB: 1
            'a line a bit beside the corner of another one' => ['LINESTRING(1 2,1.0000000000000002 4)', 'LINESTRING(0 3,1 4.0000000000000018,2 0)', 0],
            'a line a bit beside the start of another one' => ['LINESTRING(1 2,1.0000000000000002 4)', 'LINESTRING(1 4.0000000000000018,2 0)', 1], // MariaDB: 0
            'a line a bit beside the end of another one' => ['LINESTRING(1 2,1.0000000000000002 4)', 'LINESTRING(0 3,1 4.0000000000000018)', 0],
            'a line that is a point, on a line' => ['LINESTRING(1 1,1 1)', 'LINESTRING(0 0,2 2)', 1],
            'a line that is a point, beside a line' => ['LINESTRING(1 1,1 1)', 'LINESTRING(0 1,2 3)', 0],
            'a line that is a point, after a line' => ['LINESTRING(3 3,3 3)', 'LINESTRING(0 0,2 2)', 0],
            'a line that is a point, on a line that goes up' => ['LINESTRING(1 1,1 1)', 'LINESTRING(1 0,1 2)', 1],
            'a line that is a point, over a line that goes up' => ['LINESTRING(1 3,1 3)', 'LINESTRING(1 0,1 2)', 0],
            'a line that is a point, under a line that goes down' => ['LINESTRING(1 -1,1 -1)', 'LINESTRING(1 2,1 0)', 0],
            'a line that is a point, on a line that goes down' => ['LINESTRING(1 1,1 1)', 'LINESTRING(1 2,1 0)', 1],
            'a line that is a point, on a line that goes back' => ['LINESTRING(1 1,1 1)', 'LINESTRING(2 1,0 1)', 1],
            'a line that is a point, before a line that goes back' => ['LINESTRING(3 1,3 1)', 'LINESTRING(2 1,0 1)', 0],
            'a line that is a point, after a line that goes back' => ['LINESTRING(-1 1,-1 1)', 'LINESTRING(2 1,0 1)', 0],
            'a line that is a point, at the end of a line' => ['LINESTRING(2 1,2 1)', 'LINESTRING(0 1,2 1)', 1],
            'a line that is a point, at the start of a line' => ['LINESTRING(0 1,0 1)', 'LINESTRING(0 1,2 1)', 1],
            'two lines that are the same point' => ['LINESTRING(1 1,1 1)', 'LINESTRING(1 1,1 1)', 1],
            'two lines that are two points' => ['LINESTRING(1 1,1 1)', 'LINESTRING(2 2,2 2)', 0],
            'a point on a line that is a point' => ['POINT(1 1)', 'LINESTRING(1 1,1 1)', 1],
            'a line across an edge' => ['LINESTRING(-1 2,2 2)', $square, 1],
            'a line across a polygon' => ['LINESTRING(-1 2,5 2)', $square, 1],
            'a line in a polygon' => ['LINESTRING(1 1,3 3)', $square, 1],
            'a line out of a polygon' => ['LINESTRING(5 5,6 6)', $square, 0],
            'a line beside a polygon' => ['LINESTRING(5 0,5 4)', $square, 0],
            'a line past the corner of a polygon' => ['LINESTRING(-1 4,3 8)', $square, 0],
            'a line that starts on a corner' => ['LINESTRING(4 4,6 6)', $square, 1],
            'a line that ends on a corner' => ['LINESTRING(6 6,4 4)', $square, 1],
            'a line that passes by a corner' => ['LINESTRING(3 5,5 3)', $square, 1],
            'a line that turns on a corner' => ['LINESTRING(3 5,4 4,6 5)', $square, 1],
            'a line along an edge' => ['LINESTRING(1 0,3 0)', $square, 1],
            'a line along an edge and further' => ['LINESTRING(-1 0,5 0)', $square, 1],
            'a line after an edge, in its line' => ['LINESTRING(5 0,7 0)', $square, 0],
            'a line that goes on from an edge' => ['LINESTRING(4 0,6 0)', $square, 1],
            'a line that starts on an edge and leaves' => ['LINESTRING(4 2,6 2)', $square, 1],
            'a line that ends on an edge' => ['LINESTRING(6 2,4 2)', $square, 1],
            'a line whose corner is on an edge' => ['LINESTRING(6 1,4 2,6 3)', $square, 1],
            'a line whose second part enters' => ['LINESTRING(20 20,21 21,2 2)', $square, 1],
            'a line in a hole' => ['LINESTRING(4.5 4.5,5.5 5.5)', $holed, 0],
            'a line from a hole into the polygon' => ['LINESTRING(5 5,7 7)', $holed, 1],
            'a line from a hole to its edge' => ['LINESTRING(5 5,6 5)', $holed, 1],
            'a line through a polygon and its hole' => ['LINESTRING(-1 5,11 5)', $holed, 1],
            'a line between the hole and the edge' => ['LINESTRING(1 1,3 1)', $holed, 1],
            'a line in a hole that goes the other way' => ['LINESTRING(4.5 4.5,5.5 5.5)', $holedOtherWay, 0],
            'a line between the hole and the edge, the other way' => ['LINESTRING(1 1,3 1)', $holedOtherWay, 1],
            'the end of a line a bit from a corner' => ['LINESTRING(3.9999999999999996 3,1.0000000000000004 2)', $slab, 0], // MariaDB: 1
            'the end of a line a bit from a corner of a ring that goes the other way' => ['LINESTRING(3.9999999999999996 3,1.0000000000000004 2)', $slabOtherWay, 0], // MariaDB: 1
            'the point at the end of that line' => ['POINT(1.0000000000000004 2)', $slab, 1],
            'the start of a line a bit from a corner' => ['LINESTRING(1.0000000000000004 2,3.9999999999999996 3)', $slab, 1],
            'the start of a line a bit from a corner of a ring that goes the other way' => ['LINESTRING(1.0000000000000004 2,3.9999999999999996 3)', $slabOtherWay, 1],
            'the corner of a line a bit from a corner' => ['LINESTRING(3.9999999999999996 3,1.0000000000000004 2,3.9999999999999996 4)', $slab, 0], // MariaDB: 1
            'the end of a line in a hole, a bit from its corner' => ['LINESTRING(1.25 1.4999999999999993,1 1.9999999999999993)', $pit, 0], // MariaDB: 1
            'the end of a line in a hole that goes the other way, a bit from its corner' => ['LINESTRING(1.25 1.4999999999999993,1 1.9999999999999993)', $pitOtherWay, 0], // MariaDB: 1
            'the point at the end of the line in the hole' => ['POINT(1 1.9999999999999993)', $pit, 1],
            'two polygons over each other' => [$square, 'POLYGON((2 2,6 2,6 6,2 6,2 2))', 1],
            'two polygons apart' => [$square, 'POLYGON((5 5,6 5,6 6,5 6,5 5))', 0],
            'two polygons apart, one under the other' => [$square, 'POLYGON((0 5,4 5,4 6,0 6,0 5))', 0],
            'a polygon in another one' => [$square, 'POLYGON((1 1,2 1,2 2,1 2,1 1))', 1],
            'a polygon in the hole of another one' => [$holed, 'POLYGON((4.5 4.5,5.5 4.5,5.5 5.5,4.5 5.5,4.5 4.5))', 0],
            'a polygon around the hole of another one' => [$holed, 'POLYGON((3 3,7 3,7 7,3 7,3 3))', 1],
            'a polygon that fills the hole of another one' => [$holed, 'POLYGON((4 4,6 4,6 6,4 6,4 4))', 1],
            'two polygons that touch in a corner' => [$square, 'POLYGON((4 4,5 4,5 5,4 5,4 4))', 1],
            'two polygons that touch in their first corners' => [$square, 'POLYGON((0 0,-1 0,-1 -1,0 -1,0 0))', 1],
            'two polygons with an edge in common' => [$square, 'POLYGON((4 0,8 0,8 4,4 4,4 0))', 1],
            'a corner of a polygon on the edge of another one' => [$square, 'POLYGON((4 2,6 1,6 3,4 2))', 1],
            'a triangle across a square' => [$square, 'POLYGON((-1 -1,5 2,-1 5,-1 -1))', 1],
            'the same polygon the other way' => [$square, 'POLYGON((0 0,0 4,4 4,4 0,0 0))', 1],
            'one of many points' => ['MULTIPOINT((0 0),(5 5))', 'POINT(5 5)', 1], // MariaDB: null
            'none of many points' => ['MULTIPOINT((0 0),(5 5))', 'POINT(1 1)', 0], // MariaDB: null
            'one of many points on a line' => ['MULTIPOINT((0 0),(5 5))', 'LINESTRING(4 6,6 4)', 1], // MariaDB: null
            'none of many points on a line' => ['MULTIPOINT((0 0),(5 5))', 'LINESTRING(4 7,7 4)', 0], // MariaDB: null
            'one of many points in a polygon' => ['MULTIPOINT((9 9),(2 2))', $square, 1], // MariaDB: null
            'none of many points in a polygon' => ['MULTIPOINT((9 9),(5 5))', $square, 0], // MariaDB: null
            'the second of many lines' => ['MULTILINESTRING((0 0,1 1),(5 5,6 6))', 'LINESTRING(5 6,6 5)', 1],
            'none of many lines' => ['MULTILINESTRING((0 0,1 1),(5 5,6 6))', 'LINESTRING(2 3,3 2)', 0],
            'the second of many polygons' => ['MULTIPOLYGON(((0 0,1 0,1 1,0 1,0 0)),((5 5,6 5,6 6,5 6,5 5)))', 'POINT(5.5 5.5)', 1],
            'none of many polygons' => ['MULTIPOLYGON(((0 0,1 0,1 1,0 1,0 0)),((5 5,6 5,6 6,5 6,5 5)))', 'POINT(3 3)', 0],
            'the hole of one of many polygons' => ['MULTIPOLYGON(((20 20,21 20,21 21,20 21,20 20)),((0 0,10 0,10 10,0 10,0 0),(4 4,6 4,6 6,4 6,4 4)))', 'LINESTRING(4.5 4.5,5.5 5.5)', 0],
            'many polygons and many lines' => ['MULTIPOLYGON(((0 0,1 0,1 1,0 1,0 0)),((5 5,6 5,6 6,5 6,5 5)))', 'MULTILINESTRING((2 2,3 3),(5.2 5.2,5.4 5.4))', 1],
            'a point of a collection' => ['GEOMETRYCOLLECTION(POINT(9 9),LINESTRING(0 0,1 1))', 'POINT(9 9)', 1],
            'a line of a collection' => ['GEOMETRYCOLLECTION(POINT(9 9),LINESTRING(0 0,1 1))', 'POINT(0.5 0.5)', 1],
            'nothing of a collection' => ['GEOMETRYCOLLECTION(POINT(9 9),LINESTRING(0 0,1 1))', 'POINT(2 2)', 0],
            'a collection in a collection' => ['GEOMETRYCOLLECTION(GEOMETRYCOLLECTION(POINT(1 1)),POINT(3 3))', 'GEOMETRYCOLLECTION(LINESTRING(0 2,2 0))', 1], // MariaDB: null
            'two collections with nothing in common' => ['GEOMETRYCOLLECTION(GEOMETRYCOLLECTION(POINT(1 1)),POINT(3 3))', 'GEOMETRYCOLLECTION(LINESTRING(0 3,2 1))', 0], // MariaDB: null
            'a collection with nothing in it' => ['GEOMETRYCOLLECTION EMPTY', 'POINT(1 1)', null],
            'two collections with nothing in them' => ['GEOMETRYCOLLECTION EMPTY', 'GEOMETRYCOLLECTION()', null],
            'a collection with only an empty one in it' => ['GEOMETRYCOLLECTION(GEOMETRYCOLLECTION EMPTY)', 'POINT(1 1)', null],
            'a collection with an empty one and a point' => ['GEOMETRYCOLLECTION(GEOMETRYCOLLECTION EMPTY,POINT(1 1))', 'POINT(1 1)', 1], // MariaDB: null
            'two tiny lines at a right angle from one point' => ['LINESTRING(0 0,1e-9 0)', 'LINESTRING(0 0,0 1e-9)', 1],
            'two tiny lines that cross at a right angle' => ['LINESTRING(1e-9 0,2e-9 0)', 'LINESTRING(1.5e-9 -1e-9,1.5e-9 1e-9)', 1],
            'two tiny lines at a right angle, apart' => ['LINESTRING(0 0,1e-9 0)', 'LINESTRING(5e-10 5e-10,5e-10 2e-9)', 0],
            'two short lines at a right angle from one point, away from zero' => ['LINESTRING(1 1,1.000000001 1)', 'LINESTRING(1 1,1 1.000000001)', 1],
            'two short lines that cross at a right angle, away from zero' => ['LINESTRING(1 1,1.000000001 1)', 'LINESTRING(1.0000000005 0.999999999,1.0000000005 1.000000001)', 1],
            'a line that ends on the corner of another, in line with one of its parts' => ['LINESTRING(2 1,3 1,3 3,2 0)', 'LINESTRING(3 4,3 3)', 1],
            'the corner of a line on a part of another' => ['LINESTRING(3 4,1 3,3 1)', 'LINESTRING(4 0,2 2,3 0)', 1],
            'a line of one place at the end of a line with a corner' => ['LINESTRING(4 2,1 2,3 1)', 'LINESTRING(3 1,3 1)', 1],
            'two lines with parts on one line, apart' => ['LINESTRING(3 3,2 3,4 4)', 'LINESTRING(0 3,1 3,3 1)', 0],
            'a line that starts at the corner of another and goes on straight' => ['LINESTRING(4 1,4 2,2 2,0 3)', 'LINESTRING(2 2,1 2)', 1],
            'a line of one place at the start of another' => ['LINESTRING(3 1,1 2)', 'LINESTRING(3 1,3 1)', 1],
            'a line of one place at the end of another' => ['LINESTRING(0 3,1 1)', 'LINESTRING(1 1,1 1)', 1],
            'a line whose first point is there twice, and which ends in the middle of another' => ['LINESTRING(4 0,4 0,1 2)', 'LINESTRING(1 1,1 3)', 1],
            'the corner of a line two last bits from the corner of a triangle' => ['LINESTRING(0 1,0.99999999999999978 1.9999999999999996,1 3)', 'POLYGON((1.0000000000000002 2,1 0,3 2,1.0000000000000002 2))', 0],
            'a line as long as two last bits, beside the end of another' => ['LINESTRING(1 3,1.0000000000000002 2.9999999999999996)', 'LINESTRING(3 2,1.0000000000000002 3)', 0],
            'two upright lines that stop a last bit from each other' => ['LINESTRING(3 2,3 2.0000000000000004,3 4)', 'LINESTRING(3 1,3 1.9999999999999998,0 2)', 0],
            'a line that starts a last bit from the corner of another' => ['LINESTRING(1.0000000000000002 1,2 0)', 'LINESTRING(4 4,1 3,0.99999999999999989 1,3 0)', 1],
            'a line that starts a last bit from the end of another' => ['LINESTRING(2 3,0 0)', 'LINESTRING(4 4,2.0000000000000004 3)', 1], // MariaDB: 0
            'the corner of a line a last bit over the corner of another' => ['LINESTRING(4 2,3 1,4 3)', 'LINESTRING(0 2,2 1,3 1.0000000000000004,2 4)', 1], // MariaDB: 0
            'a line that ends a last bit from the corner of a triangle' => ['POLYGON((1.0000000000000002 2,1 1,3 2,1.0000000000000002 2))', 'LINESTRING(1 4,0.99999999999999989 2)', 1], // MariaDB: 0
            'two lines that stop last bits from the corner of a triangle' => ['MULTILINESTRING((0 2,0.99999999999999978 3.0000000000000013),(1.0000000000000002 3,1 4))', 'POLYGON((0.99999999999999978 3,2 0,3 1,0.99999999999999978 3))', 0],
            'a line as long as two last bits at the end of another' => ['LINESTRING(3 3,2 2)', 'LINESTRING(2 1.9999999999999996,2 2)', 1],
            'the corner of a line a last bit from the corner of a triangle' => ['POLYGON((2 2,1 2,1 4,2 2))', 'LINESTRING(2 1,3 0,2.0000000000000004 2,3 2)', 1], // MariaDB: 0
            'a line that starts last bits under the corner of another' => ['LINESTRING(4 3,0 4,1 1.0000000000000002,0 0)', 'LINESTRING(1 0.99999999999999978,2 2)', 1], // MariaDB: 0
            'two triangles with corners last bits apart' => ['POLYGON((2.9999999999999991 2,1 2,3 0,2.9999999999999991 2))', 'POLYGON((3 2.0000000000000004,2 2,2 4,3 2.0000000000000004))', 1],
            'a line as long as two last bits, next to a corner of a polygon that has no area' => ['LINESTRING(1 1.0000000000000004,1 1)', 'POLYGON((1.5 1,2 1,1 1,1.5 1))', 0], // MariaDB: 1
            'a line as long as a last bit, and a line of one place' => ['LINESTRING(1.0000000000000002 4,1 4)', 'LINESTRING(1 4,1 4)', 1],
            'the corner of a line two last bits under the corner where a triangle starts' => ['POLYGON((1 1,2 4,2 3,1 1))', 'LINESTRING(2 1,1 0.99999999999999956,0 3)', 0],
            'a line in a small hole that ends two last bits from its corner' => ['POLYGON((-9 -9,14 -9,14 14,-9 14,-9 -9),(1 2,2 1,1 1,1 2))', 'LINESTRING(1.375 1.5,1.0000000000000004 2)', 1],
            'a line in a small hole that ends two last bits over its corner' => ['POLYGON((-9 -9,14 -9,14 14,-9 14,-9 -9),(3.5 1.5,3 1.5,3 1,3.5 1,3.5 1.5))', 'LINESTRING(3.375 1.125,3.5 1.0000000000000004)', 0], // MariaDB: 1
            'the corner of a line in a small hole, last bits from its corner' => ['POLYGON((-9 14,14 14,14 -9,-9 -9,-9 14),(1.5000000000000007 0,1 0.5,1 0,1.5000000000000007 0))', 'LINESTRING(1.125 0.125,1.5 4.4408920985006262e-16,1.375 0.125)', 1],
            'a line in a hole that ends last bits from the corner next to zero' => ['POLYGON((-9 -9,14 -9,14 14,-9 14,-9 -9),(1.5 3,1.5 4.5,0 4.5,0 3,1.5 3))', 'LINESTRING(0.875 3.75,2.2204460492503131e-16 3.0000000000000009)', 1],
            'a line as long as a last bit, two last bits from the corner of a triangle' => ['POLYGON((4 0,1 3.0000000000000009,2 1,4 0))', 'LINESTRING(1.0000000000000002 3,1 3)', 1], // MariaDB: 0
            'a line that ends last bits under the corner of a triangle' => ['LINESTRING(1 2,2 1.9999999999999996)', 'POLYGON((3 0,1.9999999999999998 2.0000000000000004,4 0,3 0))', 0],
            'in a billionth: a line and two lines that do not reach it' => ['LINESTRING(2.0000000000000001e-9 0,0 1.0000000000000001e-9)', 'MULTILINESTRING((3.0000000000000004e-9 1.9999996e-9,2.0000000000000001e-9 3.0000000000000004e-9),(2.0000000000000001e-9 2.0000000000000001e-9,2.0000000000000001e-9 4.0000000000000002e-9,3.0000003000000005e-9 0,4.0000007999999997e-9 4.0000000000000002e-9))', 0],
            'in a billionth: a line that turns back, across another' => ['MULTILINESTRING((3.9999992e-9 1.0000000000000001e-9,4.0000000000000002e-9 1.0000000000000001e-9,2.0000002000000002e-9 1.0000000000000001e-9))', 'LINESTRING(1.9999998000000001e-9 4.0000000000000002e-9,2.0000000000000001e-9 3.0000000000000004e-9,3.0000000000000004e-9 0,0 0)', 1],
            'in a billionth: two lines with corners, apart' => ['LINESTRING(0 2.0000002000000002e-9,0 1.0000000000000001e-9,2.0000000000000001e-9 1.0000000000000001e-9,2.0000000000000001e-9 4.0000000000000002e-9)', 'LINESTRING(1.0000000000000001e-9 4.0000000000000002e-9,4.0000000000000002e-9 4.0000000000000002e-9,4.0000004000000004e-9 1.0000000000000001e-9,4.0000000000000002e-9 0)', 0], // MariaDB: 1
            'in a billionth: a triangle and a line in a collection, apart' => ['POLYGON((4.0000000000000002e-9 2.0000000000000001e-9,3.0000000000000004e-9 4.0000000000000002e-9,4.0000000000000002e-9 4.0000000000000002e-9,4.0000000000000002e-9 2.0000000000000001e-9))', 'GEOMETRYCOLLECTION(MULTILINESTRING((2.0000000000000001e-9 2.0000000000000001e-9,0 2.0000000000000001e-9,2.0000000000000001e-9 0,3.0000000000000004e-9 2.0000000000000001e-9)))', 0],
            'in a billionth: a point beside a line whose first point is there twice' => ['POINT(3.0000000000000004e-9 4.0000000000000002e-9)', 'LINESTRING(4.0000000000000002e-9 0,4.0000000000000002e-9 0,1.0000000000000001e-9 2.0000000000000001e-9)', 1], // MariaDB: 0
            'in a billionth: an upright line, and a line with a side across it' => ['MULTILINESTRING((2.0000000000000001e-9 1.0000000000000001e-9,2.0000000000000001e-9 0))', 'MULTILINESTRING((3.0000000000000004e-9 1.0000000000000001e-9,3.9999988000000007e-9 0,3.0000006000000002e-9 0,1.0000000000000001e-9 4.0000000000000002e-9))', 1], // MariaDB: 0
            'in a billionth: two lines with corners that cross' => ['MULTILINESTRING((0 3.0000000000000004e-9,1.0000000000000001e-9 0,0 2.0000000000000001e-9,4.0000000000000002e-9 2.9999997000000007e-9))', 'LINESTRING(4.0000000000000002e-9 1.0000000000000001e-9,4.0000000000000002e-9 0,2.0000000000000001e-9 2.0000000000000001e-9,2.0000000000000001e-9 3.0000009000000003e-9)', 1],
        ];
        foreach ($pairs as $name => $pair) {
            yield $name . ', direct' => [...$pair, true];
            yield $name . ', translated' => [...$pair, false];
        }
    }

    #[DataProvider('pairs')]
    public function testWhetherTwoGeometriesMeet(string $one, string $other, ?int $expected, bool $passthrough): void
    {
        self::$engines[(int) $passthrough] ??= Engine::open(':memory:', ['translator' => MYSQL_SHIM_TRANSLATOR, 'passthrough' => $passthrough]);
        [$one, $other] = ["ST_GeomFromText('$one')", "ST_GeomFromText('$other')"];

        self::assertSame([[$expected, $expected]], self::$engines[(int) $passthrough]->query("SELECT ST_Intersects($one, $other), ST_Intersects($other, $one)")->rows);
    }

    /**
     * Expressions with what MySQL 8.4 answers for each one. A comment has the answer of MariaDB 11.8 where it is
     * another one: its buffer has 126 corners, it compares the numbers as they are, it writes small numbers in
     * full, and its ST_SRID() takes one argument.
     *
     * @return iterable<string, array{array<string, int|string|null>, bool}>
     */
    public static function values(): iterable
    {
        $values = [
            'bytes with fewer points than a text may have' => [[
                "ST_AsText(x'000000000103000000010000000300000000000000000000000000000000000000000000000000F03F000000000000F03F00000000000000000000000000000000')" => 'POLYGON((0 0,1 1,0 0))',
                "ST_AsText(x'000000000103000000010000000400000000000000000000000000000000000000000000000000104000000000000000000000000000001040000000000000104000000000000000000000000000001040')" => 'POLYGON((0 0,4 0,4 4,0 4))',
                "ST_Intersects(x'000000000103000000010000000400000000000000000000000000000000000000000000000000104000000000000000000000000000001040000000000000104000000000000000000000000000001040', ST_GeomFromText('POINT(1 1)'))" => 1,
                "ST_AsText(x'00000000010700000001000000010200000001000000000000000000F03F000000000000F03F')" => 'GEOMETRYCOLLECTION(LINESTRING(1 1))',
                "ST_AsText(x'000000000104000000010000000101000000000000000000F03F0000000000000040')" => 'MULTIPOINT((1 2))', // MariaDB: 'MULTIPOINT(1 2)'
                "ST_AsText(x'00000000010700000000000000')" => 'GEOMETRYCOLLECTION EMPTY',
                "ST_Intersects(x'000000000103000000010000000400000000000000000000000000000000000000000000000000104000000000000000000000000000001040000000000000104000000000000000000000000000001040', ST_GeomFromText('LINESTRING(-1 2,1 2)'))" => 1, // MariaDB: 0
            ]],
            'the buffer of a point is a polygon of 32 sides' => [[
                "ST_GeometryType(ST_Buffer(ST_GeomFromText('POINT(0 0)'), 1))" => 'POLYGON',
                "ST_NumPoints(ST_ExteriorRing(ST_Buffer(ST_GeomFromText('POINT(0 0)'), 1)))" => 33, // MariaDB: 127
                "ST_SRID(ST_Buffer(ST_GeomFromText('POINT(0 0)'), 1))" => 0,
                "ST_GeometryType(ST_ExteriorRing(ST_Buffer(ST_GeomFromText('POINT(0 0)'), 1)))" => 'LINESTRING',
                "LENGTH(ST_Buffer(ST_GeomFromText('POINT(0 0)'), 1))" => 545, // MariaDB: 2049
            ]],
            'the bytes of a buffer' => [[
                "MD5(HEX(ST_Buffer(ST_GeomFromText('POINT(2.3499 48.853)'), '0.044915764205976')))" => 'fbf38fb051a0cc184c8b440b9eb61c6a', // MariaDB: '38d8d04d62948fc95d206b8924b6414c'
                "MD5(HEX(ST_Buffer(ST_GeomFromText('POINT(-70.6693 -33.4489)'), 0.00001)))" => '1af2659883b2a5a428b90c9527ccc3e4', // MariaDB: 'da739f7b01a24c21aa23b441596e694d'
                "MD5(HEX(ST_AsWKB(ST_Buffer(ST_GeomFromText('POINT(0.1 0.2)'), 0.3))))" => 'e806077888b67b16ff263f121e05908c', // MariaDB: '1d4ce3da0fe1ac58c6b011574c7422bc'
                "LEFT(ST_AsText(ST_Buffer(ST_GeomFromText('POINT(10 20)'), 0.5)), 60)" => 'POLYGON((10.5 20,10.490392640201616 20.09754516100806,10.461', // MariaDB: 'POLYGON((10 19.5,9.975466162836291 19.500602271897414,9.9509'
                "RIGHT(ST_AsText(ST_Buffer(ST_GeomFromText('POINT(10 20)'), 0.5)), 60)" => '658283817454,10.490392640201616 19.902454838991936,10.5 20))', // MariaDB: '024076366639,10.024533837163709 19.500602271897414,10 19.5))'
            ]],
            'the radius as a text, with something after the number, or with no number' => [[
                "ST_Buffer(ST_GeomFromText('POINT(1 2)'), '0.5') = ST_Buffer(ST_GeomFromText('POINT(1 2)'), 0.5)" => 1,
                "ST_Buffer(ST_GeomFromText('POINT(1 2)'), ' 0.5abc') = ST_Buffer(ST_GeomFromText('POINT(1 2)'), 0.5)" => 1,
                "ST_Buffer(ST_GeomFromText('POINT(1 2)'), 5e-1) = ST_Buffer(ST_GeomFromText('POINT(1 2)'), 0.5)" => 1,
                "ST_Buffer(ST_GeomFromText('POINT(1 2)'), '0.5') = ST_Buffer(ST_GeomFromText('POINT(1 2)'), 0.6)" => 0,
                "ST_AsText(ST_Buffer(ST_GeomFromText('POINT(1 2)'), 'abc'))" => 'POINT(1 2)',
                "ST_AsText(ST_Buffer(ST_GeomFromText('POINT(1 2)'), ''))" => 'POINT(1 2)',
                "ST_NumPoints(ST_ExteriorRing(ST_Buffer(ST_GeomFromText('POINT(1 2)'), '1e2')))" => 33, // MariaDB: 127
                "LEFT(ST_AsText(ST_Buffer(ST_GeomFromText('POINT(0 0)'), 3000000000)), 60)" => 'POLYGON((3000000000 0,2942355841.2096934 585270966.0483731,2', // MariaDB: 'POLYGON((0 -3000000000,-147203022.98225406 -2996386368.61551'
            ]],
            'no radius gives the geometry back' => [[
                "ST_AsText(ST_Buffer(ST_GeomFromText('POINT(1 2)'), 0))" => 'POINT(1 2)',
                "ST_AsText(ST_Buffer(ST_GeomFromText('LINESTRING(0 0,1 1)'), 0))" => 'LINESTRING(0 0,1 1)',
                "ST_AsText(ST_Buffer(ST_GeomFromText('POINT(1 2)', 4326), 0))" => 'POINT(1 2)',
                "ST_SRID(ST_Buffer(ST_GeomFromText('POINT(1 2)', 4326), 0))" => 4326,
                "ST_AsText(ST_Buffer(ST_GeomFromText('POINT(1 2)'), 1e-11))" => 'POINT(1 2)', // MariaDB: another one
                "ST_AsText(ST_Buffer(ST_GeomFromText('POINT(1 2)'), -1e-11))" => 'POINT(1 2)', // MariaDB: 'GEOMETRYCOLLECTION EMPTY'
                "ST_AsText(ST_Buffer(ST_GeomFromText('LINESTRING(0 0,1 1)'), -1e-11))" => 'LINESTRING(0 0,1 1)', // MariaDB: 'GEOMETRYCOLLECTION EMPTY'
                "HEX(ST_Buffer(x'00', 0))" => '00', // MariaDB: null
                "HEX(ST_Buffer(x'00', 1e-11))" => '00', // MariaDB: null
            ]],
            'the smallest and the largest radius that give a polygon' => [[
                "ST_GeometryType(ST_Buffer(ST_GeomFromText('POINT(1 2)'), 8.435e-9))" => 'POLYGON',
                "ST_GeometryType(ST_Buffer(ST_GeomFromText('POINT(0 0)'), '8.434168216620583e-9'))" => 'POLYGON',
                "ST_GeometryType(ST_Buffer(ST_GeomFromText('POINT(100 200)'), 0.000001))" => 'POLYGON',
            ]],
            'nothing has no buffer' => [[
                'ST_Buffer(NULL, 1)' => null,
                "ST_Buffer(ST_GeomFromText('POINT(1 2)'), NULL)" => null,
                'ST_Buffer(NULL, NULL)' => null,
                'ST_Buffer(NULL, -1)' => null,
                'ST_Buffer(NULL, 0)' => null,
            ]],
            'a point between two corners, inside and outside the polygon' => [[
                "ST_Intersects(ST_Buffer(ST_GeomFromText('POINT(0 0)'), 1), ST_GeomFromText('POINT(0.9903 0.0976)'))" => 1,
                "ST_Intersects(ST_Buffer(ST_GeomFromText('POINT(0 0)'), 1), ST_GeomFromText('POINT(0.9905 0.0976)'))" => 0, // MariaDB: 1
                "ST_Intersects(ST_Buffer(ST_GeomFromText('POINT(0 0)'), 1), ST_GeomFromText('POINT(0.9912 0.0976)'))" => 0, // MariaDB: 1
                "ST_Intersects(ST_Buffer(ST_GeomFromText('POINT(0 0)'), 1), ST_GeomFromText('POINT(0.98 0.19)'))" => 1,
                "ST_Intersects(ST_Buffer(ST_GeomFromText('POINT(0 0)'), 1), ST_GeomFromText('POINT(1.001 0)'))" => 0,
                "ST_Intersects(ST_Buffer(ST_GeomFromText('POINT(0 0)'), 1), ST_GeomFromText('POINT(1 0)'))" => 1,
                "ST_Intersects(ST_Buffer(ST_GeomFromText('POINT(0 0)'), 1), ST_GeomFromText('POINT(0 -1)'))" => 1,
                "ST_Intersects(ST_Buffer(ST_GeomFromText('POINT(0 0)'), 1), ST_GeomFromText('POINT(0 0)'))" => 1,
            ]],
            'the corners of a buffer are in it, and a bit further they are not' => [[
                "ST_Intersects(ST_Buffer(ST_GeomFromText('POINT(0 0)'), 1), ST_GeomFromText('POINT(0.7071067811865499 0.7071067811865451)'))" => 1, // MariaDB: 0
                "ST_Intersects(ST_Buffer(ST_GeomFromText('POINT(0 0)'), 1), ST_GeomFromText('POINT(0.7071067811865502 0.7071067811865451)'))" => 1, // MariaDB: 0
                "ST_Intersects(ST_Buffer(ST_GeomFromText('POINT(0 0)'), 1), ST_GeomFromText('POINT(0.7071067811865505 0.7071067811865451)'))" => 1, // MariaDB: 0
                "ST_Intersects(ST_Buffer(ST_GeomFromText('POINT(0 0)'), 1), ST_GeomFromText('POINT(-0.9807852804032305 -0.19509032201612772)'))" => 1, // MariaDB: 0
                "ST_Intersects(ST_Buffer(ST_GeomFromText('POINT(0 0)'), 1), ST_GeomFromText('POINT(-0.9807852804032308 -0.19509032201612772)'))" => 1, // MariaDB: 0
                "ST_Intersects(ST_Buffer(ST_GeomFromText('POINT(0 0)'), 1), ST_GeomFromText('POINT(-0.9807852804032311 -0.19509032201612772)'))" => 1, // MariaDB: 0
                "ST_Intersects(ST_Buffer(ST_GeomFromText('POINT(0 0)'), 1), ST_GeomFromText('POINT(6.123233995736766e-17 -1)'))" => 1, // MariaDB: 0
                "ST_Intersects(ST_Buffer(ST_GeomFromText('POINT(0 0)'), 1), ST_GeomFromText('POINT(6.123233995736766e-17 -1.0000000000000004)'))" => 0,
            ]],
            'a line and a polygon at the edge of a buffer' => [[
                "ST_Intersects(ST_Buffer(ST_GeomFromText('POINT(0 0)'), 1), ST_GeomFromText('LINESTRING(2 0,0.99 0.05)'))" => 1,
                "ST_Intersects(ST_Buffer(ST_GeomFromText('POINT(0 0)'), 1), ST_GeomFromText('LINESTRING(2 0,0.9912 0.0976)'))" => 0, // MariaDB: 1
                "ST_Intersects(ST_Buffer(ST_GeomFromText('POINT(0 0)'), 1), ST_GeomFromText('LINESTRING(0.9912 0.0976,0.9912 -0.0976)'))" => 1,
                "ST_Intersects(ST_Buffer(ST_GeomFromText('POINT(0 0)'), 1), ST_GeomFromText('LINESTRING(-0.1 0,0.1 0)'))" => 1,
                "ST_Intersects(ST_Buffer(ST_GeomFromText('POINT(0 0)'), 1), ST_GeomFromText('POLYGON((0.9912 0.0976,2 0,2 1,0.9912 0.0976))'))" => 0, // MariaDB: 1
                "ST_Intersects(ST_Buffer(ST_GeomFromText('POINT(0 0)'), 1), ST_GeomFromText('POLYGON((0.9903 0.0976,2 0,2 1,0.9903 0.0976))'))" => 1,
                "ST_Intersects(ST_Buffer(ST_GeomFromText('POINT(0 0)'), 1), ST_GeomFromText('LINESTRING(2 0,0.9903 0.0976)'))" => 1,
                "ST_Intersects(ST_Buffer(ST_GeomFromText('POINT(0 0)'), 1), ST_GeomFromText('POLYGON((-5 -5,5 -5,5 5,-5 5,-5 -5))'))" => 1,
                "ST_Intersects(ST_Buffer(ST_GeomFromText('POINT(0 0)'), 1), ST_GeomFromText('POLYGON((-5 -5,5 -5,5 5,-5 5,-5 -5),(-2 -2,2 -2,2 2,-2 2,-2 -2))'))" => 0,
            ]],
            'a line that starts a bit from a corner of a buffer' => [[
                "ST_Intersects(ST_Buffer(ST_GeomFromText('POINT(17 28.6)'), 0.044915764205976), ST_GeomFromText('LINESTRING(17.02495386158617 28.562653906949379,17.049907723172339 28.525307813898756)'))" => 0,
                "ST_Intersects(ST_Buffer(ST_GeomFromText('POINT(17 28.6)'), 0.044915764205976), ST_GeomFromText('POINT(17.02495386158617 28.562653906949379)'))" => 0,
                "ST_Intersects(ST_Buffer(ST_GeomFromText('POINT(17 28.6)'), 0.044915764205976), ST_GeomFromText('LINESTRING(18 30,17.02495386158617 28.562653906949379,17.049907723172339 28.525307813898756)'))" => 1,
            ]],
            'two buffers' => [[
                "ST_Intersects(ST_Buffer(ST_GeomFromText('POINT(0 0)'), 1), ST_Buffer(ST_GeomFromText('POINT(1.9 0)'), 1))" => 1,
                "ST_Intersects(ST_Buffer(ST_GeomFromText('POINT(0 0)'), 1), ST_Buffer(ST_GeomFromText('POINT(2 0)'), 1))" => 1,
                "ST_Intersects(ST_Buffer(ST_GeomFromText('POINT(0 0)'), 1), ST_Buffer(ST_GeomFromText('POINT(2.1 0)'), 1))" => 0,
                "ST_Intersects(ST_Buffer(ST_GeomFromText('POINT(0 0)'), 1), ST_Buffer(ST_GeomFromText('POINT(1.4 1.4)'), 1))" => 1,
                "ST_Intersects(ST_Buffer(ST_GeomFromText('POINT(0 0)'), 1), ST_Buffer(ST_GeomFromText('POINT(1.5 1.5)'), 1))" => 0,
                "ST_Intersects(ST_Buffer(ST_GeomFromText('POINT(0 0)'), 5), ST_Buffer(ST_GeomFromText('POINT(1 1)'), 1))" => 1,
            ]],
            'nothing meets nothing' => [[
                "ST_Intersects(NULL, ST_GeomFromText('POINT(1 2)'))" => null,
                "ST_Intersects(ST_GeomFromText('POINT(1 2)'), NULL)" => null,
                'ST_Intersects(NULL, NULL)' => null,
                "ST_Intersects(NULL, x'00')" => null,
                "ST_Intersects(x'00', NULL)" => null,
            ]],
            'an empty collection as bytes' => [[
                "ST_Intersects(x'00000000010700000000000000', ST_GeomFromText('POINT(1 2)'))" => null,
                "ST_Intersects(ST_GeomFromText('POINT(1 2)'), x'00000000010700000000000000')" => null,
                "ST_AsText(x'00000000010700000000000000')" => 'GEOMETRYCOLLECTION EMPTY',
                "HEX(ST_GeomFromText('GEOMETRYCOLLECTION EMPTY'))" => '00000000010700000000000000',
            ]],
            'the reference system is a number' => [[
                "ST_SRID(ST_GeomFromText('POINT(1 2)'))" => 0,
                "ST_SRID(ST_GeomFromText('POINT(1 2)', 4326))" => 4326,
                "ST_SRID(ST_GeomFromText('POINT(1 2)', 3857)) + 1" => 3858,
                'ST_SRID(NULL)' => null,
                "ST_SRID(ST_GeomFromText('POINT(1 2)', 4326)) = 4326" => 1,
            ]],
            'another reference system for the same bytes' => [[
                "HEX(ST_SRID(ST_GeomFromText('POINT(1 2)'), 4326))" => 'E61000000101000000000000000000F03F0000000000000040', // MariaDB: error 1582 42000
                "HEX(ST_SRID(ST_GeomFromText('POINT(1 2)'), 0))" => '000000000101000000000000000000F03F0000000000000040', // MariaDB: error 1582 42000
                "ST_SRID(ST_SRID(ST_GeomFromText('POINT(1 2)'), 3857))" => 3857, // MariaDB: error 1582 42000
                "ST_AsText(ST_SRID(ST_GeomFromText('POINT(1 2)'), 4326))" => 'POINT(2 1)', // MariaDB: error 1582 42000
                "ST_AsText(ST_SRID(ST_GeomFromText('POINT(1 2)', 4326), 0))" => 'POINT(2 1)', // MariaDB: error 1582 42000
                "ST_SRID(ST_GeomFromText('POINT(1 2)'), 4326) = ST_GeomFromText('POINT(2 1)', 4326)" => 1, // MariaDB: error 1582 42000
                "ST_SRID(ST_SRID(ST_GeomFromText('POINT(1 2)', 4326), 0))" => 0, // MariaDB: error 1582 42000
                "ST_SRID(ST_SRID(ST_GeomFromText('LINESTRING(1 2,3 4)'), 3857))" => 3857, // MariaDB: error 1582 42000
            ]],
            'the number of a reference system is rounded, and a text is read up to where it is a number' => [[
                "ST_SRID(ST_SRID(ST_GeomFromText('POINT(1 2)'), 4326.4))" => 4326, // MariaDB: error 1582 42000
                "ST_SRID(ST_SRID(ST_GeomFromText('POINT(1 2)'), 3856.5))" => 3857, // MariaDB: error 1582 42000
                "ST_SRID(ST_SRID(ST_GeomFromText('POINT(1 2)'), -0.4))" => 0, // MariaDB: error 1582 42000
                "ST_SRID(ST_SRID(ST_GeomFromText('POINT(1 2)'), '4326'))" => 4326, // MariaDB: error 1582 42000
                "ST_SRID(ST_SRID(ST_GeomFromText('POINT(1 2)'), '3857.9'))" => 3857, // MariaDB: error 1582 42000
                "ST_SRID(ST_SRID(ST_GeomFromText('POINT(1 2)'), '4326abc'))" => 4326, // MariaDB: error 1582 42000
                "ST_SRID(ST_SRID(ST_GeomFromText('POINT(1 2)'), 'abc'))" => 0, // MariaDB: error 1582 42000
                "ST_SRID(ST_SRID(ST_GeomFromText('POINT(1 2)'), ' 4326'))" => 4326, // MariaDB: error 1582 42000
                "ST_SRID(ST_SRID(ST_GeomFromText('POINT(1 2)'), '+4326'))" => 4326, // MariaDB: error 1582 42000
                "ST_SRID(ST_SRID(ST_GeomFromText('POINT(1 2)'), '4326.9'))" => 4326, // MariaDB: error 1582 42000
                "ST_SRID(ST_SRID(ST_GeomFromText('POINT(1 2)'), '-0.9'))" => 0, // MariaDB: error 1582 42000
                "ST_SRID(ST_SRID(ST_GeomFromText('POINT(1 2)'), 4.326e3))" => 4326, // MariaDB: error 1582 42000
                'ST_SRID(ST_SRID(ST_GeomFromText(\'POINT(1 2)\'), \'abc\\n5\'))' => 0, // MariaDB: error 1582 42000
            ]],
            'no reference system for nothing' => [[
                'ST_SRID(NULL, 4326)' => null, // MariaDB: error 1582 42000
                "ST_SRID(ST_GeomFromText('POINT(1 2)'), NULL)" => null, // MariaDB: error 1582 42000
                'ST_SRID(NULL, NULL)' => null, // MariaDB: error 1582 42000
                'ST_SRID(NULL, 0)' => null, // MariaDB: error 1582 42000
                'ST_SRID(NULL, 4294967295)' => null, // MariaDB: error 1582 42000
                'ST_SRID(NULL, 2147483648)' => null, // MariaDB: error 1582 42000
                "ST_SRID(x'00', NULL)" => null, // MariaDB: error 1582 42000
            ]],
            'the points of a line' => [[
                "ST_NumPoints(ST_GeomFromText('LINESTRING(0 0,1 1,2 2)'))" => 3,
                "ST_NumPoints(ST_GeomFromText('POINT(1 1)'))" => null,
                "ST_NumPoints(ST_GeomFromText('POLYGON((0 0,1 0,1 1,0 0))'))" => null,
                "ST_NumPoints(ST_GeomFromText('MULTILINESTRING((0 0,1 1))'))" => null,
                'ST_NumPoints(NULL)' => null,
                "ST_NumPoints(ST_GeomFromText('LINESTRING(0 0,1 1)', 4326))" => 2,
            ]],
            'the line around a polygon' => [[
                "ST_AsText(ST_ExteriorRing(ST_GeomFromText('POLYGON((0 0,10 0,10 10,0 10,0 0),(4 4,6 4,6 6,4 6,4 4))')))" => 'LINESTRING(0 0,10 0,10 10,0 10,0 0)',
                "ST_ExteriorRing(ST_GeomFromText('LINESTRING(0 0,1 1)'))" => null,
                "ST_ExteriorRing(ST_GeomFromText('POINT(1 1)'))" => null,
                'ST_ExteriorRing(NULL)' => null,
                "ST_ExteriorRing(ST_GeomFromText('MULTIPOLYGON(((0 0,1 0,1 1,0 0)))'))" => null,
                "ST_SRID(ST_ExteriorRing(ST_GeomFromText('POLYGON((0 0,1 0,1 1,0 0))', 4326)))" => 4326,
                "ST_AsText(ST_ExteriorRing(ST_GeomFromText('POLYGON((0 0,1 0,1 2,0 0))', 4326)))" => 'LINESTRING(0 0,1 0,1 2,0 0)',
                "HEX(ST_ExteriorRing(ST_GeomFromText('POLYGON((0 0,1 0,1 1,0 0))', 3857)))" => '110F000001020000000400000000000000000000000000000000000000000000000000F03F0000000000000000000000000000F03F000000000000F03F00000000000000000000000000000000',
            ]],
            'a collection with nothing in it' => [[
                "ST_AsText(ST_GeomFromText('GEOMETRYCOLLECTION EMPTY'))" => 'GEOMETRYCOLLECTION EMPTY',
                "ST_AsText(ST_GeomFromText('GEOMETRYCOLLECTION()'))" => 'GEOMETRYCOLLECTION EMPTY',
                "ST_AsText(ST_GeomFromText(' geometrycollection  empty '))" => 'GEOMETRYCOLLECTION EMPTY',
                "ST_AsText(ST_GeomFromText('GEOMETRYCOLLECTION( )'))" => 'GEOMETRYCOLLECTION EMPTY',
                "ST_AsText(ST_GeomFromText('GEOMETRYCOLLECTION(GEOMETRYCOLLECTION EMPTY,POINT(1 2))'))" => 'GEOMETRYCOLLECTION(GEOMETRYCOLLECTION EMPTY,POINT(1 2))', // MariaDB: null
                "ST_AsText(ST_GeomFromText('GEOMETRYCOLLECTION(GEOMETRYCOLLECTION(),GEOMETRYCOLLECTION(POINT(1 2)))'))" => 'GEOMETRYCOLLECTION(GEOMETRYCOLLECTION EMPTY,GEOMETRYCOLLECTION(POINT(1 2)))', // MariaDB: null
                "HEX(ST_AsWKB(ST_GeomFromText('GEOMETRYCOLLECTION EMPTY')))" => '010700000000000000',
                "ST_GeometryType(ST_GeomFromText('GEOMETRYCOLLECTION EMPTY'))" => 'GEOMCOLLECTION', // MariaDB: 'GEOMETRYCOLLECTION'
                "ST_SRID(ST_GeomFromText('GEOMETRYCOLLECTION EMPTY', 4326))" => 4326,
            ]],
            'small numbers in a text' => [[
                "ST_AsText(ST_GeomFromText('POINT(1.23456e-15 1.2345678e-15)'))" => 'POINT(0.00000000000000123456 0.0000000000000012345678)',
                "ST_AsText(ST_GeomFromText('POINT(1.23456789e-15 1.234567891e-15)'))" => 'POINT(0.00000000000000123456789 1.234567891e-15)', // MariaDB: 'POINT(0.00000000000000123456789 0.000000000000001234567891)'
                "ST_AsText(ST_GeomFromText('POINT(-1.23456789e-15 -1.2345678e-15)'))" => 'POINT(-1.23456789e-15 -0.0000000000000012345678)', // MariaDB: 'POINT(-0.00000000000000123456789 -0.0000000000000012345678)'
                "ST_AsText(ST_GeomFromText('POINT(0.12345678901234567 -0.12345678901234567)'))" => 'POINT(0.12345678901234566 -0.12345678901234566)',
                "ST_AsText(ST_GeomFromText('POINT(0.000012345678901234567 -0.0000012345678901234567)'))" => 'POINT(0.000012345678901234568 -0.0000012345678901234567)',
                "ST_AsText(ST_GeomFromText('POINT(1.2345678901234567e-8 1.2345678901234567e-7)'))" => 'POINT(1.2345678901234567e-8 0.00000012345678901234566)', // MariaDB: 'POINT(0.000000012345678901234567 0.00000012345678901234566)'
                "ST_AsText(ST_GeomFromText('POINT(1e-15 1e-16)'))" => 'POINT(0.000000000000001 1e-16)',
                "ST_AsText(ST_GeomFromText('POINT(0.001 -0.5)'))" => 'POINT(0.001 -0.5)',
                "ST_AsText(ST_GeomFromText('POINT(5e-324 1e-100)'))" => 'POINT(5e-324 1e-100)',
                "ST_AsText(ST_GeomFromText('POINT(1e-14 -1e-14)'))" => 'POINT(0.00000000000001 -0.00000000000001)',
                "ST_AsText(ST_GeomFromText('POINT(1.5e-14 1.5e-15)'))" => 'POINT(0.000000000000015 0.0000000000000015)',
                "ST_AsText(ST_GeomFromText('POINT(-1e-15 -1e-16)'))" => 'POINT(-0.000000000000001 -1e-16)',
                "ST_AsText(ST_GeomFromText('POINT(0.1 0.01)'))" => 'POINT(0.1 0.01)',
            ]],
            'large numbers in a text' => [[
                "ST_AsText(ST_GeomFromText('POINT(1234567890123456.7 -123456789012345.67)'))" => 'POINT(1234567890123456.8 -123456789012345.67)',
                "ST_AsText(ST_GeomFromText('POINT(1e14 -1e15)'))" => 'POINT(100000000000000 -1e15)',
                "ST_AsText(ST_GeomFromText('POINT(1.5e100 -1.5e-300)'))" => 'POINT(1.5e100 -1.5e-300)',
                "ST_AsText(ST_GeomFromText('POINT(0 -0)'))" => 'POINT(0 -0)', // MariaDB: 'POINT(0 0)'
                "ST_AsText(ST_GeomFromText('POINT(100 0.1)'))" => 'POINT(100 0.1)',
                "ST_AsText(ST_GeomFromText('POINT(999999999999999 1000000000000001)'))" => 'POINT(999999999999999 1.000000000000001e15)',
                "ST_AsText(ST_GeomFromText('POINT(-2.5 1e15)'))" => 'POINT(-2.5 1e15)',
                "ST_AsText(ST_GeomFromText('POINT(1.000000000000001e15 12345678901234567890)'))" => 'POINT(1.000000000000001e15 1.2345678901234567e19)',
                "ST_AsText(ST_GeomFromText('POINT(12345678901234567 -1234567890123456.7)'))" => 'POINT(1.2345678901234568e16 -1234567890123456.8)',
                "ST_AsText(ST_GeomFromText('POINT(1e20 123456789012345678)'))" => 'POINT(1e20 1.2345678901234568e17)',
                "ST_AsText(ST_GeomFromText('POINT(10 1200)'))" => 'POINT(10 1200)',
                "ST_AsText(ST_GeomFromText('POINT(1e16 -1e16)'))" => 'POINT(1e16 -1e16)',
                "ST_AsText(ST_GeomFromText('POINT(123456789012345.6 1234567890123456)'))" => 'POINT(123456789012345.6 1.234567890123456e15)',
                "ST_AsText(ST_GeomFromText('POINT(9007199254740993 -9007199254740993)'))" => 'POINT(9.007199254740992e15 -9.007199254740992e15)',
                "ST_AsText(ST_GeomFromText('POINT(1e21 1e22)'))" => 'POINT(1e21 1e22)',
            ]],
            'numbers of 25 characters in a text' => [[
                "ST_AsText(ST_GeomFromText('POINT(1.2345678901234566e-7 1.23456789012345e-9)'))" => 'POINT(0.00000012345678901234566 0.00000000123456789012345)',
                "ST_AsText(ST_GeomFromText('POINT(1.2345678901234566e-9 1.234567890123456e-9)'))" => 'POINT(1.2345678901234566e-9 1.234567890123456e-9)', // MariaDB: another one
                "ST_AsText(ST_GeomFromText('POINT(-1.234567890123456e-7 -1.2345678901234566e-7)'))" => 'POINT(-0.0000001234567890123456 -1.2345678901234566e-7)', // MariaDB: 'POINT(-0.0000001234567890123456 -0.00000012345678901234566)'
                "ST_AsText(ST_GeomFromText('POINT(123456789.12345678 -123456789.12345678)'))" => 'POINT(123456789.12345678 -123456789.12345678)',
                "ST_AsText(ST_GeomFromText('POINT(0.00000012345678901234 -0.0000001234567890123)'))" => 'POINT(0.00000012345678901234 -0.0000001234567890123)',
                "ST_AsText(ST_GeomFromText('POINT(1.23456789012345e-8 -1.23456789012345e-8)'))" => 'POINT(0.0000000123456789012345 -0.0000000123456789012345)',
                "ST_AsText(ST_GeomFromText('POINT(1.2345678901234e-8 -1.2345678901234e-8)'))" => 'POINT(0.000000012345678901234 -0.000000012345678901234)',
            ]],
            'a ring that bytes leave open has its last side' => [[
                "ST_Intersects(x'000000000103000000010000000400000000000000000000000000000000000000000000000000104000000000000000000000000000001040000000000000104000000000000000000000000000001040', ST_GeomFromText('LINESTRING(-1 2,1 2)'))" => 1, // MariaDB: 0
                "ST_Intersects(ST_GeomFromText('LINESTRING(-1 2,1 2)'), x'000000000103000000010000000400000000000000000000000000000000000000000000000000104000000000000000000000000000001040000000000000104000000000000000000000000000001040')" => 1, // MariaDB: 0
                "ST_Intersects(x'000000000103000000010000000400000000000000000000000000000000000000000000000000104000000000000000000000000000001040000000000000104000000000000000000000000000001040', ST_GeomFromText('LINESTRING(-1 2,0 2)'))" => 1, // MariaDB: 0
                "ST_Intersects(ST_GeomFromText('LINESTRING(-1 2,0 2)'), x'000000000103000000010000000400000000000000000000000000000000000000000000000000104000000000000000000000000000001040000000000000104000000000000000000000000000001040')" => 1, // MariaDB: 0
                "ST_Intersects(x'000000000103000000010000000400000000000000000000000000000000000000000000000000104000000000000000000000000000001040000000000000104000000000000000000000000000001040', ST_GeomFromText('POLYGON((-1 1,0.5 1,0.5 3,-1 3,-1 1))'))" => 1, // MariaDB: 0
                "ST_Intersects(ST_GeomFromText('POLYGON((-1 1,0.5 1,0.5 3,-1 3,-1 1))'), x'000000000103000000010000000400000000000000000000000000000000000000000000000000104000000000000000000000000000001040000000000000104000000000000000000000000000001040')" => 1, // MariaDB: 0
                "ST_Intersects(x'000000000103000000010000000400000000000000000000000000000000000000000000000000104000000000000000000000000000001040000000000000104000000000000000000000000000001040', ST_GeomFromText('LINESTRING(-1 2,-0.5 2)'))" => 0,
                "ST_Intersects(ST_GeomFromText('LINESTRING(-1 2,-0.5 2)'), x'000000000103000000010000000400000000000000000000000000000000000000000000000000104000000000000000000000000000001040000000000000104000000000000000000000000000001040')" => 0,
                "ST_Intersects(x'000000000103000000010000000400000000000000000000000000000000000000000000000000104000000000000000000000000000001040000000000000104000000000000000000000000000001040', ST_GeomFromText('POINT(0 2)'))" => 1, // MariaDB: 0
                "ST_Intersects(ST_GeomFromText('POINT(0 2)'), x'000000000103000000010000000400000000000000000000000000000000000000000000000000104000000000000000000000000000001040000000000000104000000000000000000000000000001040')" => 1, // MariaDB: 0
                "ST_Intersects(x'000000000103000000010000000400000000000000000000000000000000000000000000000000104000000000000000000000000000001040000000000000104000000000000000000000000000001040', ST_GeomFromText('LINESTRING(1 2,-1 2)'))" => 1, // MariaDB: 0
                "ST_Intersects(ST_GeomFromText('LINESTRING(1 2,-1 2)'), x'000000000103000000010000000400000000000000000000000000000000000000000000000000104000000000000000000000000000001040000000000000104000000000000000000000000000001040')" => 1, // MariaDB: 0
            ]],
            'a ring that bytes leave open, when its last side is a slope' => [[
                "ST_Intersects(x'000000000103000000010000000400000000000000000000000000000000000000000000000000104000000000000000000000000000001040000000000000104000000000000000400000000000001040', ST_GeomFromText('POINT(0.5 3)'))" => 0,
                "ST_Intersects(ST_GeomFromText('POINT(0.5 3)'), x'000000000103000000010000000400000000000000000000000000000000000000000000000000104000000000000000000000000000001040000000000000104000000000000000400000000000001040')" => 0,
                "ST_Intersects(x'000000000103000000010000000400000000000000000000000000000000000000000000000000104000000000000000000000000000001040000000000000104000000000000000400000000000001040', ST_GeomFromText('POINT(1 2)'))" => 1, // MariaDB: 0
                "ST_Intersects(ST_GeomFromText('POINT(1 2)'), x'000000000103000000010000000400000000000000000000000000000000000000000000000000104000000000000000000000000000001040000000000000104000000000000000400000000000001040')" => 1, // MariaDB: 0
                "ST_Intersects(x'000000000103000000010000000400000000000000000000000000000000000000000000000000104000000000000000000000000000001040000000000000104000000000000000400000000000001040', ST_GeomFromText('POINT(1 1)'))" => 1,
                "ST_Intersects(ST_GeomFromText('POINT(1 1)'), x'000000000103000000010000000400000000000000000000000000000000000000000000000000104000000000000000000000000000001040000000000000104000000000000000400000000000001040')" => 1,
                "ST_Intersects(x'000000000103000000010000000400000000000000000000000000000000000000000000000000104000000000000000000000000000001040000000000000104000000000000000400000000000001040', ST_GeomFromText('LINESTRING(0 2,0.9 2)'))" => 0,
                "ST_Intersects(ST_GeomFromText('LINESTRING(0 2,0.9 2)'), x'000000000103000000010000000400000000000000000000000000000000000000000000000000104000000000000000000000000000001040000000000000104000000000000000400000000000001040')" => 0,
                "ST_Intersects(x'000000000103000000010000000400000000000000000000000000000000000000000000000000104000000000000000000000000000001040000000000000104000000000000000400000000000001040', ST_GeomFromText('LINESTRING(0 2,2 2)'))" => 1,
                "ST_Intersects(ST_GeomFromText('LINESTRING(0 2,2 2)'), x'000000000103000000010000000400000000000000000000000000000000000000000000000000104000000000000000000000000000001040000000000000104000000000000000400000000000001040')" => 1,
                "ST_Intersects(x'000000000103000000010000000400000000000000000000000000000000000000000000000000104000000000000000000000000000001040000000000000104000000000000000400000000000001040', ST_GeomFromText('POLYGON((0 3,0.5 3,0.5 4,0 4,0 3))'))" => 0,
                "ST_Intersects(ST_GeomFromText('POLYGON((0 3,0.5 3,0.5 4,0 4,0 3))'), x'000000000103000000010000000400000000000000000000000000000000000000000000000000104000000000000000000000000000001040000000000000104000000000000000400000000000001040')" => 0,
                "ST_Intersects(x'000000000103000000010000000400000000000000000000000000000000000000000000000000104000000000000000000000000000001040000000000000104000000000000000400000000000001040', ST_GeomFromText('POLYGON((0 2,1.5 2,1.5 3,0 3,0 2))'))" => 1, // MariaDB: 0
                "ST_Intersects(ST_GeomFromText('POLYGON((0 2,1.5 2,1.5 3,0 3,0 2))'), x'000000000103000000010000000400000000000000000000000000000000000000000000000000104000000000000000000000000000001040000000000000104000000000000000400000000000001040')" => 1, // MariaDB: 0
            ]],
            'a ring that bytes leave open, from its end, among many and in a collection' => [[
                "ST_Intersects(x'000000000103000000010000000400000000000000000000400000000000001040000000000000104000000000000010400000000000001040000000000000000000000000000000000000000000000000', ST_GeomFromText('POINT(0.5 3)'))" => 0,
                "ST_Intersects(ST_GeomFromText('POINT(0.5 3)'), x'000000000103000000010000000400000000000000000000400000000000001040000000000000104000000000000010400000000000001040000000000000000000000000000000000000000000000000')" => 0,
                "ST_Intersects(x'000000000103000000010000000400000000000000000000400000000000001040000000000000104000000000000010400000000000001040000000000000000000000000000000000000000000000000', ST_GeomFromText('LINESTRING(0 2,2 2)'))" => 1, // MariaDB: 0
                "ST_Intersects(ST_GeomFromText('LINESTRING(0 2,2 2)'), x'000000000103000000010000000400000000000000000000400000000000001040000000000000104000000000000010400000000000001040000000000000000000000000000000000000000000000000')" => 1, // MariaDB: 0
                "ST_Intersects(x'000000000106000000010000000103000000010000000400000000000000000000000000000000000000000000000000104000000000000000000000000000001040000000000000104000000000000000400000000000001040', ST_GeomFromText('POINT(0.5 3)'))" => 0,
                "ST_Intersects(ST_GeomFromText('POINT(0.5 3)'), x'000000000106000000010000000103000000010000000400000000000000000000000000000000000000000000000000104000000000000000000000000000001040000000000000104000000000000000400000000000001040')" => 0,
                "ST_Intersects(x'000000000106000000010000000103000000010000000400000000000000000000000000000000000000000000000000104000000000000000000000000000001040000000000000104000000000000000400000000000001040', ST_GeomFromText('LINESTRING(0 2,2 2)'))" => 1,
                "ST_Intersects(ST_GeomFromText('LINESTRING(0 2,2 2)'), x'000000000106000000010000000103000000010000000400000000000000000000000000000000000000000000000000104000000000000000000000000000001040000000000000104000000000000000400000000000001040')" => 1,
                "ST_Intersects(x'000000000107000000010000000103000000010000000400000000000000000000000000000000000000000000000000104000000000000000000000000000001040000000000000104000000000000000400000000000001040', ST_GeomFromText('POINT(0.5 3)'))" => 0,
                "ST_Intersects(ST_GeomFromText('POINT(0.5 3)'), x'000000000107000000010000000103000000010000000400000000000000000000000000000000000000000000000000104000000000000000000000000000001040000000000000104000000000000000400000000000001040')" => 0,
                "ST_Intersects(x'000000000107000000010000000103000000010000000400000000000000000000000000000000000000000000000000104000000000000000000000000000001040000000000000104000000000000000400000000000001040', ST_GeomFromText('LINESTRING(0 2,2 2)'))" => 1,
                "ST_Intersects(ST_GeomFromText('LINESTRING(0 2,2 2)'), x'000000000107000000010000000103000000010000000400000000000000000000000000000000000000000000000000104000000000000000000000000000001040000000000000104000000000000000400000000000001040')" => 1,
            ]],
            'a hole that bytes leave open has its last side' => [[
                "ST_Intersects(x'000000000103000000020000000500000000000000000000000000000000000000000000000000244000000000000000000000000000002440000000000000244000000000000000000000000000002440000000000000000000000000000000000400000000000000000010400000000000001040000000000000184000000000000010400000000000001840000000000000184000000000000010400000000000001840', ST_GeomFromText('POINT(5 5)'))" => 0, // MariaDB: 1
                "ST_Intersects(ST_GeomFromText('POINT(5 5)'), x'000000000103000000020000000500000000000000000000000000000000000000000000000000244000000000000000000000000000002440000000000000244000000000000000000000000000002440000000000000000000000000000000000400000000000000000010400000000000001040000000000000184000000000000010400000000000001840000000000000184000000000000010400000000000001840')" => 0, // MariaDB: 1
                "ST_Intersects(x'000000000103000000020000000500000000000000000000000000000000000000000000000000244000000000000000000000000000002440000000000000244000000000000000000000000000002440000000000000000000000000000000000400000000000000000010400000000000001040000000000000184000000000000010400000000000001840000000000000184000000000000010400000000000001840', ST_GeomFromText('POINT(4 5)'))" => 1,
                "ST_Intersects(ST_GeomFromText('POINT(4 5)'), x'000000000103000000020000000500000000000000000000000000000000000000000000000000244000000000000000000000000000002440000000000000244000000000000000000000000000002440000000000000000000000000000000000400000000000000000010400000000000001040000000000000184000000000000010400000000000001840000000000000184000000000000010400000000000001840')" => 1,
                "ST_Intersects(x'000000000103000000020000000500000000000000000000000000000000000000000000000000244000000000000000000000000000002440000000000000244000000000000000000000000000002440000000000000000000000000000000000400000000000000000010400000000000001040000000000000184000000000000010400000000000001840000000000000184000000000000010400000000000001840', ST_GeomFromText('LINESTRING(4.5 5,5.5 5)'))" => 0, // MariaDB: 1
                "ST_Intersects(ST_GeomFromText('LINESTRING(4.5 5,5.5 5)'), x'000000000103000000020000000500000000000000000000000000000000000000000000000000244000000000000000000000000000002440000000000000244000000000000000000000000000002440000000000000000000000000000000000400000000000000000010400000000000001040000000000000184000000000000010400000000000001840000000000000184000000000000010400000000000001840')" => 0, // MariaDB: 1
                "ST_Intersects(x'000000000103000000020000000500000000000000000000000000000000000000000000000000244000000000000000000000000000002440000000000000244000000000000000000000000000002440000000000000000000000000000000000400000000000000000010400000000000001040000000000000184000000000000010400000000000001840000000000000184000000000000010400000000000001840', ST_GeomFromText('LINESTRING(3.5 5,4.5 5)'))" => 1,
                "ST_Intersects(ST_GeomFromText('LINESTRING(3.5 5,4.5 5)'), x'000000000103000000020000000500000000000000000000000000000000000000000000000000244000000000000000000000000000002440000000000000244000000000000000000000000000002440000000000000000000000000000000000400000000000000000010400000000000001040000000000000184000000000000010400000000000001840000000000000184000000000000010400000000000001840')" => 1,
                "ST_Intersects(x'000000000103000000020000000500000000000000000000000000000000000000000000000000244000000000000000000000000000002440000000000000244000000000000000000000000000002440000000000000000000000000000000000400000000000000000010400000000000001040000000000000184000000000000010400000000000001840000000000000184000000000000010400000000000001840', ST_GeomFromText('POLYGON((4.5 4.5,5.5 4.5,5.5 5.5,4.5 5.5,4.5 4.5))'))" => 0, // MariaDB: 1
                "ST_Intersects(ST_GeomFromText('POLYGON((4.5 4.5,5.5 4.5,5.5 5.5,4.5 5.5,4.5 4.5))'), x'000000000103000000020000000500000000000000000000000000000000000000000000000000244000000000000000000000000000002440000000000000244000000000000000000000000000002440000000000000000000000000000000000400000000000000000010400000000000001040000000000000184000000000000010400000000000001840000000000000184000000000000010400000000000001840')" => 0, // MariaDB: 1
            ]],
            'four points on one line, in a ring that bytes leave open' => [[
                "ST_Intersects(x'000000000103000000010000000400000000000000000000000000000000000000000000000000F03F00000000000000000000000000000040000000000000000000000000000010400000000000000000', ST_GeomFromText('POINT(1 1)'))" => 0,
                "ST_Intersects(ST_GeomFromText('POINT(1 1)'), x'000000000103000000010000000400000000000000000000000000000000000000000000000000F03F00000000000000000000000000000040000000000000000000000000000010400000000000000000')" => 0,
                "ST_Intersects(x'000000000103000000010000000400000000000000000000000000000000000000000000000000F03F00000000000000000000000000000040000000000000000000000000000010400000000000000000', ST_GeomFromText('POINT(1 0)'))" => 1,
                "ST_Intersects(ST_GeomFromText('POINT(1 0)'), x'000000000103000000010000000400000000000000000000000000000000000000000000000000F03F00000000000000000000000000000040000000000000000000000000000010400000000000000000')" => 1,
                "ST_Intersects(x'000000000103000000010000000400000000000000000000000000000000000000000000000000F03F00000000000000000000000000000040000000000000000000000000000010400000000000000000', ST_GeomFromText('LINESTRING(3 2,5 2)'))" => 0,
                "ST_Intersects(ST_GeomFromText('LINESTRING(3 2,5 2)'), x'000000000103000000010000000400000000000000000000000000000000000000000000000000F03F00000000000000000000000000000040000000000000000000000000000010400000000000000000')" => 0,
            ]],
            'what is read of a ring that bytes leave open' => [[
                "ST_AsText(x'000000000103000000010000000400000000000000000000000000000000000000000000000000104000000000000000000000000000001040000000000000104000000000000000000000000000001040')" => 'POLYGON((0 0,4 0,4 4,0 4))',
                "ST_NumPoints(ST_ExteriorRing(x'000000000103000000010000000400000000000000000000000000000000000000000000000000104000000000000000000000000000001040000000000000104000000000000000000000000000001040'))" => 4,
                "HEX(ST_AsBinary(x'000000000103000000010000000400000000000000000000000000000000000000000000000000104000000000000000000000000000001040000000000000104000000000000000000000000000001040'))" => '0103000000010000000400000000000000000000000000000000000000000000000000104000000000000000000000000000001040000000000000104000000000000000000000000000001040',
                "LENGTH(ST_SRID(x'000000000103000000010000000400000000000000000000000000000000000000000000000000104000000000000000000000000000001040000000000000104000000000000000000000000000001040', 0))" => 81, // MariaDB: error 1582 42000
                "ST_AsText(x'000000000103000000020000000500000000000000000000000000000000000000000000000000244000000000000000000000000000002440000000000000244000000000000000000000000000002440000000000000000000000000000000000400000000000000000010400000000000001040000000000000184000000000000010400000000000001840000000000000184000000000000010400000000000001840')" => 'POLYGON((0 0,10 0,10 10,0 10,0 0),(4 4,6 4,6 6,4 6))',
            ]],
            'the longitudes and latitudes that 4326 takes' => [[
                "HEX(ST_SRID(ST_GeomFromText('POINT(180 90)'), 4326))" => 'E6100000010100000000000000008066400000000000805640', // MariaDB: error 1582 42000
                "HEX(ST_SRID(ST_GeomFromText('POINT(-180 -90)'), 4326))" => 'E6100000010100000000000000008066C000000000008056C0', // MariaDB: error 1582 42000
                "HEX(ST_SRID(ST_GeomFromText('POINT(180.00000000000017 0)'), 4326))" => 'E6100000010100000006000000008066400000000000000000', // MariaDB: error 1582 42000
                "HEX(ST_SRID(ST_GeomFromText('POINT(-180.00000000000014 0)'), 4326))" => 'E6100000010100000005000000008066C00000000000000000', // MariaDB: error 1582 42000
                "HEX(ST_SRID(ST_GeomFromText('POINT(0 90.000000000000085)'), 4326))" => 'E6100000010100000000000000000000000600000000805640', // MariaDB: error 1582 42000
                "HEX(ST_SRID(ST_GeomFromText('POINT(0 -90.000000000000085)'), 4326))" => 'E61000000101000000000000000000000006000000008056C0', // MariaDB: error 1582 42000
                "HEX(ST_SRID(ST_GeomFromText('POINT(0.5 -0)'), 4326))" => 'E61000000101000000000000000000E03F0000000000000080', // MariaDB: error 1582 42000
                "HEX(ST_SRID(ST_GeomFromText('LINESTRING(0 0,180 90)'), 4326))" => 'E61000000102000000020000000000000000000000000000000000000000000000008066400000000000805640', // MariaDB: error 1582 42000
                "HEX(ST_SRID(ST_GeomFromText('POLYGON((0 0,180 0,0 90,0 0),(1 1,2 1,1 2,1 1))'), 4326))" => 'E6100000010300000002000000040000000000000000000000000000000000000000000000008066400000000000000000000000000000000000000000008056400000000000000000000000000000000004000000000000000000F03F000000000000F03F0000000000000040000000000000F03F000000000000F03F0000000000000040000000000000F03F000000000000F03F', // MariaDB: error 1582 42000
                "HEX(ST_SRID(ST_GeomFromText('MULTIPOINT(0 0,-180 0)'), 4326))" => 'E6100000010400000002000000010100000000000000000000000000000000000000010100000000000000008066C00000000000000000', // MariaDB: error 1582 42000
                "HEX(ST_SRID(ST_GeomFromText('MULTILINESTRING((0 0,1 1),(0 0,180 -90))'), 4326))" => 'E610000001050000000200000001020000000200000000000000000000000000000000000000000000000000F03F000000000000F03F01020000000200000000000000000000000000000000000000000000000080664000000000008056C0', // MariaDB: error 1582 42000
                "HEX(ST_SRID(ST_GeomFromText('MULTIPOLYGON(((0 0,10 0,0 10,0 0)),((0 0,-180 0,0 -90,0 0)))'), 4326))" => 'E61000000106000000020000000103000000010000000400000000000000000000000000000000000000000000000000244000000000000000000000000000000000000000000000244000000000000000000000000000000000010300000001000000040000000000000000000000000000000000000000000000008066C00000000000000000000000000000000000000000008056C000000000000000000000000000000000', // MariaDB: error 1582 42000
                "HEX(ST_SRID(ST_GeomFromText('GEOMETRYCOLLECTION(POINT(180 90),GEOMETRYCOLLECTION(LINESTRING(0 0,-180 -90)))'), 4326))" => 'E61000000107000000020000000101000000000000000080664000000000008056400107000000010000000102000000020000000000000000000000000000000000000000000000008066C000000000008056C0', // MariaDB: error 1582 42000
                "HEX(ST_SRID(ST_GeomFromText('GEOMETRYCOLLECTION EMPTY'), 4326))" => 'E6100000010700000000000000', // MariaDB: error 1582 42000
            ]],
            'a number that is no longitude nor latitude, in a system of the plane' => [[
                "HEX(ST_SRID(ST_GeomFromText('POINT(100 200)'), 0))" => '00000000010100000000000000000059400000000000006940', // MariaDB: error 1582 42000
                "HEX(ST_SRID(ST_GeomFromText('POINT(200 100)'), 3857))" => '110F0000010100000000000000000069400000000000005940', // MariaDB: error 1582 42000
                "HEX(ST_SRID(ST_GeomFromText('LINESTRING(0 0,1000 1000)'), 32630))" => '767F0000010200000002000000000000000000000000000000000000000000000000408F400000000000408F40', // MariaDB: error 1582 42000
                "HEX(ST_SRID(ST_GeomFromText('POINT(2 1)', 4326), 4326))" => 'E61000000101000000000000000000F03F0000000000000040', // MariaDB: error 1582 42000
                "HEX(ST_SRID(ST_GeomFromText('POINT(90 180)', 4326), 0))" => '00000000010100000000000000008066400000000000805640', // MariaDB: error 1582 42000
            ]],
            'many geometries with members of their kind, and a collection of any' => [[
                "ST_AsText(x'000000000104000000020000000101000000000000000000F03F000000000000F03F0101000000000000000000F03F000000000000F03F')" => 'MULTIPOINT((1 1),(1 1))', // MariaDB: 'MULTIPOINT(1 1,1 1)'
                "ST_AsText(x'000000000105000000010000000102000000020000000000000000000000000000000000000000000000000000400000000000000040')" => 'MULTILINESTRING((0 0,2 2))',
                "ST_AsText(x'000000000106000000010000000103000000010000000400000000000000000000000000000000000000000000000000104000000000000000000000000000001040000000000000104000000000000000000000000000000000')" => 'MULTIPOLYGON(((0 0,4 0,4 4,0 0)))',
                "ST_AsText(x'000000000107000000040000000101000000000000000000F03F000000000000F03F010200000002000000000000000000000000000000000000000000000000000040000000000000004001030000000100000004000000000000000000000000000000000000000000000000001040000000000000000000000000000010400000000000001040000000000000000000000000000000000104000000010000000101000000000000000000F03F000000000000F03F')" => 'GEOMETRYCOLLECTION(POINT(1 1),LINESTRING(0 0,2 2),POLYGON((0 0,4 0,4 4,0 0)),MULTIPOINT((1 1)))', // MariaDB: another one
                "ST_Intersects(x'0000000001070000000200000001050000000100000001020000000200000000000000000000000000000000000000000000000000004000000000000000400107000000010000000106000000010000000103000000010000000400000000000000000000000000000000000000000000000000104000000000000000000000000000001040000000000000104000000000000000000000000000000000', ST_GeomFromText('POINT(3 1)'))" => 1,
            ]],
        ];
        foreach ($values as $name => [$expected]) {
            yield $name . ', direct' => [$expected, true];
            yield $name . ', translated' => [$expected, false];
        }
    }

    /** @param array<string, int|string|null> $expected */
    #[DataProvider('values')]
    public function testWhatMysqlAnswers(array $expected, bool $passthrough): void
    {
        $engine = Engine::open(':memory:', ['translator' => MYSQL_SHIM_TRANSLATOR, 'passthrough' => $passthrough]);

        self::assertSame($expected, array_combine(array_keys($expected), $engine->query('SELECT ' . implode(', ', array_keys($expected)))->rows[0]));
    }

    #[DataProvider('bothPaths')]
    public function testPlanarBuffers(bool $passthrough): void
    {
        $db = self::with('no features', $passthrough);
        foreach ([
            ['LINESTRING(0 0,3 4)', 0, 36, [0 => [-1.6, 1.2], 8 => [-1.2, -1.6], 16 => [1.6, -1.2],
                17 => [4.6, 2.8], 18 => [4.6, 2.8], 26 => [4.2, 5.6], 34 => [1.4, 5.2]]],
            ['LINESTRING(0 4,0 1)', 3857, 36, [0 => [2, 4], 4 => [sqrt(2), 4 + sqrt(2)], 26 => [0, -1]]],
            ['LINESTRING(1 1,1 1)', 0, 33, [0 => [3, 1]]],
            ['POLYGON((0 0,4 0,4 5,0 5,0 0))', 3857, 37, [0 => [-2, 0], 4 => [-sqrt(2), -sqrt(2)], 8 => [0, -2],
                9 => [4, -2], 17 => [6, 0], 18 => [6, 5], 26 => [4, 7], 27 => [0, 7], 35 => [-2, 5]]],
            ['POLYGON((4 5,4 0,0 0,0 5,4 5))', 0, 37, [0 => [6, 5], 8 => [4, 7], 9 => [0, 7]]],
        ] as [$shape, $srid, $count, $expected]) {
            $buffer = "ST_Buffer(ST_GeomFromText('$shape',$srid),2)";
            [[$actual, $json]] = $db->query("SELECT ST_SRID($buffer), ST_AsGeoJSON($buffer)")->rows;
            self::assertSame($srid, $actual);
            $ring = json_decode($json, true, 512, JSON_THROW_ON_ERROR)['coordinates'][0];
            self::assertCount($count, $ring);
            self::assertSame($ring[0], end($ring));
            foreach ($expected as $corner => [$x, $y]) {
                self::assertEqualsWithDelta($x, $ring[$corner][0], 1e-12);
                self::assertEqualsWithDelta($y, $ring[$corner][1], 1e-12);
            }
        }

        $rectangle = "ST_GeomFromText('POLYGON((0 0,0 5,4 5,4 0,0 0))',3857)";
        self::assertSame(
            [['POLYGON((3 1,3 4,1 4,1 1,3 1))', 'GEOMETRYCOLLECTION EMPTY', 3857]],
            $db->query("SELECT ST_AsText(ST_Buffer($rectangle,-1)), ST_AsText(ST_Buffer($rectangle,-2)), ST_SRID(ST_Buffer($rectangle,-3))")->rows,
        );
        $unit = "ST_GeomFromText('POLYGON((0 0,1 0,1 1,0 1,0 0))')";
        self::assertSame([[0.0625]], $db->query("SELECT ST_Area(ST_Buffer($unit,-0.375))")->rows);
        $line = "ST_GeomFromText('LINESTRING(0 0,3 0)')";
        $corners = $db->query("SELECT ST_AsGeoJSON(ST_Buffer($line,1))")->rows[0][0];
        $arc = json_decode($corners, true, 512, JSON_THROW_ON_ERROR)['coordinates'][0];
        self::assertSame([-1.0, 0.0], $arc[8]);
        self::assertSame([0.0, -1.0], $arc[16]);
        self::assertSame($arc[17], $arc[18]);
        self::assertEqualsWithDelta(-0.98078528040323, $arc[7][0], 1e-12);
        self::assertEqualsWithDelta(-0.19509032201613, $arc[9][1], 1e-12);
        self::assertEqualsWithDelta(-0.19509032201613, $arc[15][0], 1e-12);
        self::assertSame([[1, 0]], $db->query("SELECT ST_Contains(ST_Buffer($line,1),Point(3.5,0)), ST_Intersects(ST_Buffer($line,1),Point(3.9,0.9))")->rows);
        $this->assertRefused("SELECT ST_Buffer($line,-1)", 1210, 'HY000', $passthrough);
        $this->assertRefused("SELECT ST_Buffer(ST_GeomFromText('POLYGON((0 0,8 0,8 8,0 8,0 0),(2 2,2 4,4 4,2 2))'),1)", 1235, '42000', $passthrough);
        $this->assertRefused("SELECT ST_Buffer(ST_GeomFromText('POLYGON((0 0,8 0,8 8,0 8,0 0))',4326),1)", 1235, '42000', $passthrough);
    }

    #[DataProvider('bothPaths')]
    public function testGeographicBuffers(bool $passthrough): void
    {
        $db = self::with('no features', $passthrough);
        foreach ([
            ['28.467178 -16.2507843', 20000, 4, -16.106553219274225, 28.33949474653688],
            ['1 2', 1, 4, 2.000006353009393, 0.9999936051616463],
            ['78 9', 100, 4, 9.003045208282128, 77.99936663159342],
            ['-33 56', 100000, 4, 56.762142063801484, -33.63522747849916],
            ['0 179.99', 3000, 8, -179.98305054147676, 0.0],
            ['0 -179.99', 3000, 24, 179.98305054147676, 0.0],
            ['30 90', 1000000, 4, 96.90799761872256, 23.438308898469963],
        ] as [$coordinates, $radius, $corner, $longitude, $latitude]) {
            $buffer = "ST_Buffer(ST_GeomFromText('POINT($coordinates)',4326),$radius)";
            [[$type, $srid, $count, $json]] = $db->query("SELECT ST_GeometryType($buffer), ST_SRID($buffer),
                ST_NumPoints(ST_ExteriorRing($buffer)), ST_AsGeoJSON($buffer)")->rows;
            self::assertSame(['POLYGON', 4326, 33], [$type, $srid, $count]);
            $ring = json_decode($json, true, 512, JSON_THROW_ON_ERROR)['coordinates'][0];
            self::assertCount(33, $ring);
            self::assertSame($ring[0], $ring[32]);
            self::assertEqualsWithDelta($longitude, $ring[$corner][0], 1e-10);
            self::assertEqualsWithDelta($latitude, $ring[$corner][1], 1e-10);
        }

        $centre = "ST_GeomFromText('POINT(28.467178 -16.2507843)',4326)";
        $buffer = "ST_Buffer($centre,20000)";
        self::assertSame([[1, 0, 'POINT']], $db->query("SELECT
            ST_Intersects($buffer,ST_GeomFromText('POINT(28.4636 -16.2518)',4326)),
            ST_Contains($buffer,ST_GeomFromText('POINT(28.7 -16.2518)',4326)),
            ST_GeometryType(ST_Buffer($centre,0))")->rows);
        $this->assertRefused("SELECT ST_Intersects($buffer,Point(1,2))", 3033, 'HY000', $passthrough);
        $this->assertRefused("SELECT ST_Buffer($centre,-1)", 1210, 'HY000', $passthrough);
        $this->assertRefused("SELECT ST_Buffer(x'E6100000010100000000000000001069400000000000002440',10)", 3731, '22S02', $passthrough);
    }

    /** MySQL goes around the point against the clock, from the right. The first half carries the rounding of Boost. */
    #[DataProvider('bothPaths')]
    public function testTheCornersOfABuffer(bool $passthrough): void
    {
        $corners = [
            '1 0', '0.9807852804032312 0.19509032201612436', '0.9238795325112882 0.3826834323650863', '0.8314696123025472 0.5555702330195993',
            '0.7071067811865499 0.7071067811865451', '0.5555702330196048 0.8314696123025435', '0.38268343236509245 0.9238795325112856', '0.1950903220161309 0.9807852804032299',
            '2.4808382392282726e-15 1', '-0.19509032201612606 0.9807852804032309', '-0.3826834323650879 0.9238795325112875', '-0.5555702330196007 0.8314696123025462',
            '-0.7071067811865464 0.7071067811865487', '-0.8314696123025445 0.5555702330196034', '-0.9238795325112863 0.3826834323650909', '-0.9807852804032302 0.19509032201612922',
            '-1 7.657137397853899e-16', '-0.9807852804032305 -0.19509032201612772', '-0.9238795325112868 -0.38268343236508945', '-0.8314696123025453 -0.5555702330196022',
            '-0.7071067811865475 -0.7071067811865476', '-0.555570233019602 -0.8314696123025455', '-0.3826834323650897 -0.9238795325112867', '-0.1950903220161282 -0.9807852804032304',
            '6.123233995736766e-17 -1', '0.19509032201612833 -0.9807852804032304', '0.38268343236508984 -0.9238795325112867', '0.5555702330196023 -0.8314696123025452',
            '0.7071067811865476 -0.7071067811865475', '0.8314696123025452 -0.5555702330196022', '0.9238795325112867 -0.3826834323650898', '0.9807852804032304 -0.19509032201612825',
            '1 0',
        ];
        $engine = Engine::open(':memory:', ['translator' => MYSQL_SHIM_TRANSLATOR, 'passthrough' => $passthrough]);

        self::assertSame([['POLYGON((' . implode(',', $corners) . '))']], $engine->query("SELECT ST_AsText(ST_Buffer(ST_GeomFromText('POINT(0 0)'), 1))")->rows);
    }

    /**
     * Statements on the tables of TABLES, with the rows that MySQL 8.4 gives. The ones of Mapping 2.4.2 are the
     * search of MappingFeatureAdapter::buildGeographicLocationQuery(), with the radius in degrees as a text, and the
     * check of Module::copyCoordinates(), which looks for a point within 0.00001 degrees.
     *
     * @return iterable<string, array{string, string, list<list<int|string|null>>, bool}>
     */
    public static function statements(): iterable
    {
        $statements = [
            'Mapping finds the features 2 km around a place' => ['features', "SELECT m0_.id AS id_0 FROM mapping_feature m0_ WHERE ST_Intersects(ST_Buffer(ST_GeomFromText('POINT(2.3499 48.853)'), '0.017966305682391'), m0_.geography) = 1 ORDER BY m0_.id ASC", [[1], [2], [5], [6], [8]]],
            'Mapping finds the features 5 km around a place' => ['features', "SELECT m0_.id AS id_0 FROM mapping_feature m0_ WHERE ST_Intersects(ST_Buffer(ST_GeomFromText('POINT(2.3499 48.853)'), '0.044915764205976'), m0_.geography) = 1 ORDER BY m0_.id ASC", [[1], [2], [5], [6], [8]]],
            'Mapping finds the features 20 km around a place' => ['features', "SELECT m0_.id AS id_0 FROM mapping_feature m0_ WHERE ST_Intersects(ST_Buffer(ST_GeomFromText('POINT(2.3499 48.853)'), '0.1796630568239'), m0_.geography) = 1 ORDER BY m0_.id ASC", [[1], [2], [5], [6], [7], [8]]],
            'Mapping finds nothing around a place with nothing' => ['features', "SELECT m0_.id AS id_0 FROM mapping_feature m0_ WHERE ST_Intersects(ST_Buffer(ST_GeomFromText('POINT(10 10)'), '0.044915764205976'), m0_.geography) = 1 ORDER BY m0_.id ASC", []],
            'Mapping finds a place with negative coordinates' => ['features', "SELECT m0_.id AS id_0 FROM mapping_feature m0_ WHERE ST_Intersects(ST_Buffer(ST_GeomFromText('POINT(-70.67 -33.45)'), '0.01'), m0_.geography) = 1 ORDER BY m0_.id ASC", [[9]]],
            'Mapping finds the features around a place, written in another way' => ['features', "select\n\tm0_.id\nfrom mapping_feature m0_ where 1 = st_intersects( m0_.geography , ST_BUFFER( st_geomfromtext( 'POINT(2.3499 48.853)' ) , 0.044915764205976 ) ) order by 1", [[1], [2], [5], [6], [8]]],
            'Mapping counts the features around a place' => ['features', "SELECT COUNT(*), COUNT(DISTINCT ST_Intersects(ST_Buffer(ST_GeomFromText('POINT(2.3499 48.853)'), 0.02), geography)), MAX(ST_Intersects(ST_Buffer(ST_GeomFromText('POINT(2.3499 48.853)'), '0.044915764205976'), geography)) FROM mapping_feature", [[9, 2, 1]]],
            'Mapping has the coordinates of a place already' => ['features', "SELECT m0_.id AS id_0 FROM mapping_feature m0_ WHERE m0_.item_id = 1 AND ST_GeometryType(m0_.geography) = 'POINT' AND ST_Intersects(ST_Buffer(ST_GeomFromText('POINT(2.3499 48.853)'), 0.00001), m0_.geography) = 1 LIMIT 1", [[1]]],
            'Mapping has them a metre away' => ['features', "SELECT m0_.id AS id_0 FROM mapping_feature m0_ WHERE m0_.item_id = 1 AND ST_GeometryType(m0_.geography) = 'POINT' AND ST_Intersects(ST_Buffer(ST_GeomFromText('POINT(2.349905 48.853)'), 0.00001), m0_.geography) = 1 LIMIT 1", [[1]]],
            'Mapping does not have them two metres away' => ['features', "SELECT m0_.id AS id_0 FROM mapping_feature m0_ WHERE m0_.item_id = 1 AND ST_GeometryType(m0_.geography) = 'POINT' AND ST_Intersects(ST_Buffer(ST_GeomFromText('POINT(2.34992 48.853)'), 0.00001), m0_.geography) = 1 LIMIT 1", []],
            'Mapping does not have them in another item' => ['features', "SELECT m0_.id AS id_0 FROM mapping_feature m0_ WHERE m0_.item_id = 2 AND ST_GeometryType(m0_.geography) = 'POINT' AND ST_Intersects(ST_Buffer(ST_GeomFromText('POINT(2.3499 48.853)'), 0.00001), m0_.geography) = 1 LIMIT 1", []],
            'Mapping does not take a polygon for coordinates' => ['features', "SELECT m0_.id AS id_0 FROM mapping_feature m0_ WHERE m0_.item_id = 6 AND ST_GeometryType(m0_.geography) = 'POINT' AND ST_Intersects(ST_Buffer(ST_GeomFromText('POINT(2.36 48.86)'), 0.00001), m0_.geography) = 1 LIMIT 1", []],
            'Mapping has the coordinates of a place in the south' => ['features', "SELECT m0_.id AS id_0 FROM mapping_feature m0_ WHERE m0_.item_id = 8 AND ST_GeometryType(m0_.geography) = 'POINT' AND ST_Intersects(ST_Buffer(ST_GeomFromText('POINT(-70.6693 -33.4489)'), 0.00001), m0_.geography) = 1 LIMIT 1", [[9]]],
            'the features of a table with none' => ['no features', "SELECT m0_.id AS id_0 FROM mapping_feature m0_ WHERE ST_Intersects(ST_Buffer(ST_GeomFromText('POINT(2.3499 48.853)'), 1), m0_.geography) = 1 ORDER BY m0_.id ASC", []],
            'a buffer in a column' => ['shapes', 'SELECT id, ST_GeometryType(g), ST_SRID(g), ST_NumPoints(g), ST_GeometryType(ST_ExteriorRing(g)) FROM shapes ORDER BY id', [[1, 'POINT', 0, null, null], [2, null, null, null, null], [3, 'POLYGON', 0, null, 'LINESTRING'], [4, 'POINT', 4326, null, null], [5, 'LINESTRING', 0, 33, null], [6, 'POINT', 3857, null, null], [7, 'GEOMCOLLECTION', 0, null, null]]],
            'the rows that meet a polygon, and a row with nothing' => ['shapes', "SELECT id, ST_Intersects(g, ST_GeomFromText('POLYGON((0 0,1 0,1 1,0 1,0 0))')) FROM shapes WHERE id IN (1, 2, 3, 5, 7) ORDER BY id", [[1, 1], [2, null], [3, 0], [5, 1], [7, null]]],
            'the rows that meet each other' => ['shapes', 'SELECT a.id, b.id FROM shapes a JOIN shapes b ON ST_Intersects(a.g, b.g) = 1 AND a.id <= b.id WHERE a.id IN (1, 3, 5) AND b.id IN (1, 3, 5) ORDER BY 1, 2', [[1, 1], [3, 3], [5, 5]]],
            'a buffer that is read back is the same' => ['shapes', "SELECT g = ST_Buffer(ST_GeomFromText('POINT(10 10)'), 2), ST_GeomFromText(ST_AsText(g)) = g, ST_AsText(ST_GeomFromText(ST_AsText(g))) = ST_AsText(g), LENGTH(g), ST_Intersects(g, ST_GeomFromText(ST_AsText(g))) FROM shapes WHERE id = 3", [[1, 1, 1, 545, 1]]],
            'the line around a buffer' => ['shapes', "SELECT ST_NumPoints(g), ST_GeometryType(g), ST_Intersects(g, ST_GeomFromText('POINT(0 0)')), ST_Intersects(g, ST_GeomFromText('POINT(1 0)')), LEFT(ST_AsText(g), 55), RIGHT(ST_AsText(g), 50) FROM shapes WHERE id = 5", [[33, 'LINESTRING', 0, 1, 'LINESTRING(1 0,0.9807852804032312 0.19509032201612436,0', '50898,0.9807852804032304 -0.19509032201612825,1 0)']]],
        ];
        foreach ($statements as $name => $statement) {
            yield $name . ', direct' => [...$statement, true];
            yield $name . ', translated' => [...$statement, false];
        }
    }

    /** @param list<list<int|string|null>> $expected */
    #[DataProvider('statements')]
    public function testTheRowsOfAStatement(string $tables, string $sql, array $expected, bool $passthrough): void
    {
        self::assertSame($expected, self::with($tables, $passthrough)->query($sql)->rows);
    }

    /**
     * The search of Mapping through the driver of Doctrine. Its ORM binds the radius as the float that it computed,
     * with the type of a text: the rows are the ones that MySQL 8.4 gives through pdo_mysql, which sends 14 digits
     * of that float where this driver keeps its 17.
     */
    #[DataProvider('bothPaths')]
    public function testMappingAsksThroughDoctrine(bool $passthrough): void
    {
        $connection = (new Driver())->connect(['path' => ':memory:', 'dbname' => 'omeka'], null, null, ['translator' => MYSQL_SHIM_TRANSLATOR, 'passthrough' => $passthrough]);
        foreach (self::TABLES['features'] as $sql) {
            $connection->exec($sql);
        }
        $near = $connection->prepare('SELECT m0_.id AS id_0 FROM mapping_feature m0_ WHERE ST_Intersects(ST_Buffer(ST_GeomFromText(?), ?), m0_.geography) = 1 GROUP BY m0_.id ORDER BY m0_.id ASC LIMIT 100');
        $near->execute(['POINT(2.3499 48.853)', '0.1796630568239']);
        self::assertSame([1, 2, 5, 6, 7, 8], $near->fetchAll(FetchMode::COLUMN));
        $near->execute(['POINT(10 10)', '0.044915764205976']);
        self::assertSame([], $near->fetchAll(FetchMode::COLUMN));
        // 20 km, 2 km and 3 miles in degrees, as the module computes them.
        foreach ([[0.17966305541376168, [1, 2, 5, 6, 7, 8]], [0.017966305541376168, [1, 2, 5, 6, 8]], [0.043370949198522926, [1, 2, 5, 6, 8]]] as [$radius, $ids]) {
            $near->bindValue(1, 'POINT(2.3499 48.853)', ParameterType::STRING);
            $near->bindValue(2, $radius, ParameterType::STRING);
            $near->execute();
            self::assertSame($ids, $near->fetchAll(FetchMode::COLUMN));
        }

        // What copyCoordinates() does for an item: it looks, it inserts what it did not find, and the next time it finds it.
        $copied = $connection->prepare("SELECT m0_.id AS id_0 FROM mapping_feature m0_ WHERE m0_.item_id = ? AND ST_GeometryType(m0_.geography) = 'POINT'"
            . ' AND ST_Intersects(ST_Buffer(ST_GeomFromText(?), 0.00001), m0_.geography) = 1 LIMIT 1');
        $copied->execute([2, 'POINT(-16.25 28.46)']);
        self::assertSame([], $copied->fetchAll(FetchMode::COLUMN));
        $connection->prepare('INSERT INTO mapping_feature (item_id, media_id, `label`, geography) VALUES (?, NULL, ?, ST_GeomFromText(?))')->execute([2, 'La Laguna', 'POINT(-16.25 28.46)']);
        $copied->execute([2, 'POINT(-16.25 28.46)']);
        self::assertSame([10], $copied->fetchAll(FetchMode::COLUMN));
    }

    /** An application that writes its values into the statement, as the ones of mysqli do. */
    #[DataProvider('bothPaths')]
    public function testMappingAsksThroughMysqli(bool $passthrough): void
    {
        $connection = new Connection(self::with('features', $passthrough), '8.4.0-test');
        $place = $connection->real_escape_string('POINT(2.3499 48.853)');
        $result = $connection->query("SELECT id FROM mapping_feature WHERE ST_Intersects(ST_Buffer(ST_GeomFromText('$place'), '0.1796630568239'), geography) = 1 ORDER BY id");

        self::assertInstanceOf(\MysqlSqliteBridge\Mysqli\Result::class, $result);
        self::assertSame([['1'], ['2'], ['5'], ['6'], ['7'], ['8']], $result->fetch_all());
    }

    #[DataProvider('bothPaths')]
    public function testTheLastPointOfAStoredGeometryNeedsBothCoordinates(bool $passthrough): void
    {
        $engine = self::with('no features', $passthrough);
        foreach ([
            'POINT(-3 5)', 'LINESTRING(-3 5,0 1)', 'POLYGON((-3 5,0 1,1 0,-3 5))',
            'GEOMETRYCOLLECTION(POINT(-3 5),MULTIPOINT((1 2),(3 4)))',
        ] as $text) {
            $bytes = $engine->query("SELECT HEX(ST_GeomFromText('$text'))")->rows[0][0];
            self::assertSame([[$text]], $engine->query("SELECT ST_AsText(x'$bytes')")->rows);
            foreach ([1, 8, 15, 16] as $missing) {
                $short = substr($bytes, 0, -2 * $missing);
                $this->assertRefused("SELECT ST_AsText(x'$short')", 3037, '22023', $passthrough);
            }
        }
    }

    /**
     * A coordinate that is not a finite number, which only bytes bring: MySQL 8.4 has no text for it and does not
     * compute with it. The answers are its own, asked once. No server is asked again: MariaDB 11.8.10 ends with
     * signal 11 at the buffer of such a line.
     */
    #[DataProvider('bothPaths')]
    public function testACoordinateThatIsNotAFiniteNumber(bool $passthrough): void
    {
        $bytes = static fn (int $kind, string $rest): string => "x'" . bin2hex(pack('V', 0) . "\1" . pack('V', $kind) . $rest) . "'";
        [$far, $none] = [$bytes(1, pack('e2', INF, 0.0)), $bytes(1, pack('e2', 0.0, NAN))];
        $line = $bytes(2, pack('V', 2) . pack('e4', 0.0, 1.0, INF, 2.0));
        $polygon = $bytes(3, pack('V', 1) . pack('V', 4) . pack('e8', 0.0, 0.0, 2.0, 0.0, -INF, 2.0, 0.0, 0.0));
        $collection = $bytes(7, pack('V', 1) . "\1" . pack('V', 1) . pack('e2', NAN, 1.0));
        $engine = self::with('no features', $passthrough);

        self::assertSame(
            [[null, null, null, null, null]],
            $engine->query("SELECT ST_AsText($far), ST_AsWKT($none), ST_AsText($line), ST_AsText($collection), ST_AsText(ST_ExteriorRing($polygon))")->rows,
        );
        // Not as MySQL, which writes a 0 for the corner of a ring at minus infinity: POLYGON((0 0,2 0,0 2,0 0)).
        self::assertSame([[null]], $engine->query("SELECT ST_AsText($polygon)")->rows);
        // What does not look at the numbers answers, and so does a buffer with no radius.
        self::assertSame(
            [[strtoupper(substr($far, 10, -1)), 'POINT', 2, strtoupper(substr($far, 2, -1))]],
            $engine->query("SELECT HEX(ST_AsBinary($far)), ST_GeometryType($none), ST_NumPoints($line), HEX(ST_Buffer($far, 0))")->rows,
        );
        // The largest numbers of a double are numbers.
        self::assertSame(
            [['POINT(1.7976931348623157e308 -1.7976931348623157e308)']],
            $engine->query("SELECT ST_AsText(ST_GeomFromText('POINT(1.7976931348623157e308 -1.7976931348623157e308)'))")->rows,
        );
        $refused = [
            "ST_X($far)", "ST_Y($none)", "ST_SRID($far, 4326)", "ST_Area($polygon)", "ST_Length($line)", "ST_AsGeoJSON($far)", "ST_Collect($far)",
            "ST_Distance($far, POINT(0,0))", "ST_Distance_Sphere(POINT(0,0), $none)",
            "ST_Buffer($far, 1)", "ST_Buffer($none, 1)", "ST_Buffer($line, 1)", "ST_Buffer($far, -1)",
            "ST_Intersects($far, ST_GeomFromText('POINT(0 0)'))", "ST_Intersects(ST_GeomFromText('POINT(5 5)'), $line)",
            "ST_Intersects(ST_GeomFromText('POINT(5 5)'), $polygon)", "ST_Intersects(ST_GeomFromText('POINT(5 5)'), $collection)",
            "ST_Intersects($far, ST_GeomFromText('POINT(0 0)', 4326))",
            "ST_GeomFromText('POINT(1e999 0)')", "ST_GeomFromText('LINESTRING(0 0,1 -1e999)')",
        ];
        foreach ($refused as $expression) {
            $this->assertRefused('SELECT ' . $expression, 3037, '22023', $passthrough);
        }
    }

    /**
     * Buffers so large that a server computes beyond the doubles with them. No server is asked for these again:
     * MariaDB 11.8.10 ends at the buffer of a line with an infinite coordinate. Where a comment says MySQL, it is
     * what MySQL 8.4 answered when it was asked, once; the rest follows the same rule and was never asked.
     */
    #[DataProvider('bothPaths')]
    public function testNumbersTooLargeToAskAServer(bool $passthrough): void
    {
        $engine = self::with('no features', $passthrough);
        $buffer = static fn (string $point, string $radius): string => "ST_Buffer(ST_GeomFromText('POINT($point)'), $radius)";

        // MySQL: a polygon, when its corners are finite and its area, which may be infinite, is a number. MariaDB gave the point back for the second and the third.
        self::assertSame(
            [['POLYGON', 'POLYGON', 'POLYGON', 'POLYGON']],
            $engine->query('SELECT ST_GeometryType(' . $buffer('1 2', '1e300') . '), ST_GeometryType(' . $buffer('1 2', '1e308') . '), ST_GeometryType(' . $buffer('0 -1e308', '1e307') . '), ST_GeometryType(' . $buffer('1e154 1e154', '1e154') . ')')->rows,
        );
        // MySQL: the largest number of a double is a number.
        self::assertSame(
            [['POINT(1.7976931348623157e308 1e100)', 'POINT(1.5e300 -1.5e-300)']],
            $engine->query("SELECT ST_AsText(ST_GeomFromText('POINT(1.7976931348623157e308 1e100)')), ST_AsText(ST_GeomFromText('POINT(1.5e300 -1.5e-300)'))")->rows,
        );
        $refused = [
            // MySQL: 3035 when a corner or the area is no number.
            $buffer('1e308 2', '1e308'), $buffer('2 1e308', '1e308'), $buffer('-1e308 2', '1e308'), $buffer('2 -1e308', '1e308'),
            $buffer('-1e308 -1e308', '1e307'), $buffer('1e308 0', '1e307'), $buffer('0 1e200', '1e150'),
            // Never asked: corners beyond the doubles, with an area that is infinite and not "no number". There is no polygon to give.
            $buffer('1e300 1e300', '1.7976931348623157e308'), $buffer('1e300 1e308', '8e307'),
        ];
        foreach ($refused as $expression) {
            $this->assertRefused('SELECT ' . $expression, 3035, 'HY000', $passthrough);
        }
    }

    /**
     * A third argument of a buffer is not taken, with the number of an argument too many, which is what MariaDB 11.8
     * says. MySQL 8.4 builds the polygon of the strategy, here one of 8 corners, and says 1210 for what is none.
     */
    #[DataProvider('bothPaths')]
    public function testABufferTakesNoThirdArgument(bool $passthrough): void
    {
        $this->assertRefused("SELECT ST_Buffer(ST_GeomFromText('POINT(1 2)'), 1, 2)", 1582, '42000', $passthrough);
        $this->assertRefused("SELECT ST_NumPoints(ST_ExteriorRing(ST_Buffer(ST_GeomFromText('POINT(1 2)'), 1, ST_Buffer_Strategy('point_circle', 8))))", 1582, '42000', $passthrough);
    }

    /** A file that was closed, with a row as an earlier version or a dump of MySQL left it: the same bytes. */
    #[DataProvider('bothPaths')]
    public function testAFileIsSearchedWhenItIsOpenedAgain(bool $passthrough): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'geometry');
        try {
            $engine = Engine::open($file, ['translator' => MYSQL_SHIM_TRANSLATOR, 'passthrough' => $passthrough]);
            $engine->query(self::FEATURES);
            $engine->query("INSERT INTO mapping_feature (item_id, geography) VALUES (1, ST_GeomFromText('POINT(-16.2518 28.4636)')),"
                . " (2, ST_GeomFromText('POLYGON((-16.4 28.4,-16.2 28.4,-16.2 28.6,-16.4 28.6,-16.4 28.4))')), (3, ST_GeomFromText('POINT(-3.7 40.42)'))");
            unset($engine);

            $pdo = new \PDO('sqlite:' . $file);
            self::assertSame('000000000101000000' . bin2hex(pack('e2', -16.2518, 28.4636)), bin2hex($pdo->query('SELECT geography FROM mapping_feature WHERE id = 1')->fetchColumn()));
            $pdo->exec("INSERT INTO mapping_feature (item_id, geography) VALUES (4, x'000000000101000000" . bin2hex(pack('e2', -16.3159, 28.4874)) . "')");
            unset($pdo);

            $engine = Engine::open($file, ['translator' => MYSQL_SHIM_TRANSLATOR, 'passthrough' => !$passthrough]);
            self::assertSame(
                [[1], [2], [4]],
                $engine->query("SELECT id FROM mapping_feature WHERE ST_Intersects(ST_Buffer(ST_GeomFromText('POINT(-16.2507843 28.4671780)'), '0.17966305541376168'), geography) = 1 ORDER BY id")->rows,
            );
            self::assertSame([['POINT(-16.3159 28.4874)', 0]], $engine->query('SELECT ST_AsText(geography), ST_SRID(geography) FROM mapping_feature WHERE id = 4')->rows);
        } finally {
            unset($engine, $pdo);
            array_map(unlink(...), glob($file . '*') ?: []);
        }
    }

    /**
     * What MySQL 8.4 refuses, with its number and its state. A comment has what MariaDB 11.8 does where it is
     * something else: the number of another error, or the answer that it gives.
     *
     * @return iterable<string, array{string, int, string, bool}>
     */
    public static function refusals(): iterable
    {
        $refusals = [
            'a buffer with a negative radius' => ["SELECT ST_Buffer(ST_GeomFromText('POINT(1 2)'), -1)", 1210, 'HY000'], // MariaDB: GEOMETRYCOLLECTION EMPTY
            'a buffer with a negative radius as a text' => ["SELECT ST_Buffer(ST_GeomFromText('POINT(1 2)'), '-0.5')", 1210, 'HY000'], // MariaDB: GEOMETRYCOLLECTION EMPTY
            'a buffer with a radius just under nothing' => ["SELECT ST_Buffer(ST_GeomFromText('POINT(1 2)'), -1.1e-11)", 1210, 'HY000'], // MariaDB: GEOMETRYCOLLECTION EMPTY
            'a buffer too small to have an area' => ["SELECT ST_Buffer(ST_GeomFromText('POINT(1 2)'), 8.434e-9)", 3035, 'HY000'], // MariaDB: POLYGON((1 1.999999991566,0.999999999586
            'a buffer just over the radius that counts as none' => ["SELECT ST_Buffer(ST_GeomFromText('POINT(1 2)'), 1.1e-11)", 3035, 'HY000'], // MariaDB: POLYGON((1 1.999999999989,0.999999999999
            'a buffer whose area is just what counts as none' => ["SELECT ST_Buffer(ST_GeomFromText('POINT(0 0)'), '8.434168216620582e-9')", 3035, 'HY000'], // MariaDB: POLYGON((0 -0.000000008434168216620582,-
            'a buffer whose area is just what counts as none, around a place' => ["SELECT ST_Buffer(ST_GeomFromText('POINT(-16.25 28.5)'), '8.43417041757426e-9')", 3035, 'HY000'], // MariaDB: POLYGON((-16.25 28.49999999156583,-16.25
            'a buffer whose corners are all the same' => ["SELECT ST_Buffer(ST_GeomFromText('POINT(100000000000 100000000000)'), 0.00001)", 3035, 'HY000'], // MariaDB: MULTILINESTRING((100000000000 9999999999
            'a buffer of what is no geometry' => ["SELECT ST_Buffer(x'00', 1)", 3037, '22023'], // MariaDB: [[null]]
            'a buffer with one argument' => ["SELECT ST_Buffer(ST_GeomFromText('POINT(1 2)'))", 1582, '42000'],
            'two reference systems' => ["SELECT ST_Intersects(ST_GeomFromText('POINT(1 2)'), ST_GeomFromText('POINT(1 2)', 4326))", 3033, 'HY000'], // MariaDB: [[1]]
            'two reference systems the other way' => ["SELECT ST_Intersects(ST_GeomFromText('POINT(1 2)', 4326), ST_GeomFromText('POINT(1 2)'))", 3033, 'HY000'], // MariaDB: [[1]]
            'two reference systems and nothing in one' => ["SELECT ST_Intersects(ST_GeomFromText('GEOMETRYCOLLECTION EMPTY'), ST_GeomFromText('POINT(1 1)', 4326))", 3033, 'HY000'], // MariaDB: [[null]]
            'what is no geometry on one side' => ["SELECT ST_Intersects(ST_GeomFromText('POINT(1 2)'), x'00')", 3037, '22023'], // MariaDB: [[null]]
            'what is no geometry on the other side' => ["SELECT ST_Intersects(x'00', ST_GeomFromText('POINT(1 2)'))", 3037, '22023'], // MariaDB: [[null]]
            'what is no geometry in another reference system' => ["SELECT ST_Intersects(ST_GeomFromText('POINT(1 1)', 4326), x'00')", 3037, '22023'], // MariaDB: [[null]]
            'one geometry' => ["SELECT ST_Intersects(ST_GeomFromText('POINT(1 2)'))", 1582, '42000'],
            'a reference system under zero' => ["SELECT ST_SRID(ST_GeomFromText('POINT(1 2)'), -1)", 1690, '22003'], // MariaDB: 1582
            'a reference system under zero when it is rounded' => ["SELECT ST_SRID(ST_GeomFromText('POINT(1 2)'), -0.5)", 1690, '22003'], // MariaDB: 1582
            'a reference system that does not fit' => ["SELECT ST_SRID(ST_GeomFromText('POINT(1 2)'), 4294967296)", 1690, '22003'], // MariaDB: 1582
            'a reference system that does not fit when it is rounded' => ["SELECT ST_SRID(ST_GeomFromText('POINT(1 2)'), 4294967295.5)", 1690, '22003'], // MariaDB: 1582
            'a reference system under zero as a text' => ["SELECT ST_SRID(ST_GeomFromText('POINT(1 2)'), '-1')", 1690, '22003'], // MariaDB: 1582
            'a reference system that does not fit as a text' => ["SELECT ST_SRID(ST_GeomFromText('POINT(1 2)'), '4294967296')", 1690, '22003'], // MariaDB: 1582
            'a reference system far too large as a text' => ["SELECT ST_SRID(ST_GeomFromText('POINT(1 2)'), '99999999999999999999')", 1690, '22003'], // MariaDB: 1582
            'a reference system far too large' => ["SELECT ST_SRID(ST_GeomFromText('POINT(1 2)'), 99999999999999999999)", 1690, '22003'], // MariaDB: 1582
            'a reference system with an exponent that does not fit' => ["SELECT ST_SRID(ST_GeomFromText('POINT(1 2)'), 1e30)", 1690, '22003'], // MariaDB: 1582
            'a reference system that does not fit as a text for nothing' => ["SELECT ST_SRID(NULL, '4294967296')", 1690, '22003'], // MariaDB: 1582
            'a reference system under zero for nothing' => ['SELECT ST_SRID(NULL, -1)', 1690, '22003'], // MariaDB: 1582
            'a reference system that does not fit for nothing' => ['SELECT ST_SRID(NULL, 4294967296)', 1690, '22003'], // MariaDB: 1582
            'a reference system under zero for what is no geometry' => ["SELECT ST_SRID(x'00', -1)", 1690, '22003'], // MariaDB: 1582
            'a reference system for what is no geometry' => ["SELECT ST_SRID(x'00', 4326)", 3037, '22023'], // MariaDB: 1582
            'the points of what is no geometry' => ["SELECT ST_NumPoints(x'00')", 3037, '22023'], // MariaDB: [[null]]
            'the line around what is no geometry' => ["SELECT ST_ExteriorRing(x'00')", 3037, '22023'], // MariaDB: [[null]]
            'a collection with no space before EMPTY' => ["SELECT ST_GeomFromText('GEOMETRYCOLLECTIONEMPTY')", 3037, '22023'], // MariaDB: [[null]]
            'a collection with something after EMPTY' => ["SELECT ST_GeomFromText('GEOMETRYCOLLECTION EMPTY x')", 3037, '22023'], // MariaDB: GEOMETRYCOLLECTION EMPTY
            'a collection with EMPTY in it' => ["SELECT ST_GeomFromText('GEOMETRYCOLLECTION(EMPTY)')", 3037, '22023'], // MariaDB: [[null]]
            'a collection with nothing in it, twice' => ["SELECT ST_GeomFromText('GEOMETRYCOLLECTION EMPTY()')", 3037, '22023'], // MariaDB: GEOMETRYCOLLECTION EMPTY
            'a collection that is not closed' => ["SELECT ST_GeomFromText('GEOMETRYCOLLECTION(')", 3037, '22023'], // MariaDB: [[null]]
            'a point with nothing in it' => ["SELECT ST_GeomFromText('POINT EMPTY')", 3037, '22023'], // MariaDB: [[null]]
            'a polygon with nothing in it' => ["SELECT ST_GeomFromText('POLYGON EMPTY')", 3037, '22023'], // MariaDB: [[null]]
            'a line with no points' => ["SELECT ST_AsText(x'00000000010200000000000000')", 3037, '22023'], // MariaDB: [[null]]
            'a line with no points next to a point' => ["SELECT ST_Intersects(x'00000000010200000000000000', ST_GeomFromText('POINT(1 1)'))", 3037, '22023'], // MariaDB: [[null]]
            'a line with no points next to a polygon' => ["SELECT ST_Intersects(x'00000000010200000000000000', ST_GeomFromText('POLYGON((0 0,4 0,4 4,0 4,0 0))'))", 3037, '22023'], // MariaDB: [[null]]
            'a line of one point next to a point' => ["SELECT ST_Intersects(x'00000000010200000001000000000000000000F03F000000000000F03F', ST_GeomFromText('POINT(1 1)'))", 3037, '22023'], // MariaDB: [[1]]
            'a line of one point in a collection' => ["SELECT ST_Intersects(ST_GeomFromText('POINT(1 1)'), x'00000000010700000001000000010200000001000000000000000000F03F000000000000F03F')", 3037, '22023'], // MariaDB: [[1]]
            'a polygon with no rings' => ["SELECT ST_AsText(x'00000000010300000000000000')", 3037, '22023'], // MariaDB: e
            'a polygon with no rings next to a point' => ["SELECT ST_Intersects(x'00000000010300000000000000', ST_GeomFromText('POINT(1 1)'))", 3037, '22023'], // MariaDB: [[null]]
            'a ring with no points' => ["SELECT ST_Intersects(x'0000000001030000000100000000000000', ST_GeomFromText('POINT(1 1)'))", 3037, '22023'], // MariaDB: [[null]]
            'a second ring with no points' => ["SELECT ST_AsText(x'00000000010300000002000000040000000000000000000000000000000000000000000000000010400000000000000000000000000000104000000000000010400000000000000000000000000000000000000000')", 3037, '22023'], // MariaDB: e
            'a ring of three points' => ["SELECT ST_Intersects(x'000000000103000000010000000300000000000000000000000000000000000000000000000000F03F000000000000F03F00000000000000000000000000000000', ST_GeomFromText('POINT(1 1)'))", 3037, '22023'], // MariaDB: [[1]]
            'a hole of three points' => ["SELECT ST_Intersects(ST_GeomFromText('POINT(1 1)'), x'00000000010300000002000000040000000000000000000000000000000000000000000000000010400000000000000000000000000000104000000000000010400000000000000000000000000000000003000000000000000000F03F000000000000F03F00000000000000400000000000000040000000000000F03F000000000000F03F')", 3037, '22023'], // MariaDB: [[1]]
            'no points in many' => ["SELECT ST_AsText(x'00000000010400000000000000')", 3037, '22023'], // MariaDB: e
            'no lines in many' => ["SELECT ST_Intersects(x'00000000010500000000000000', ST_GeomFromText('POINT(1 1)'))", 3037, '22023'], // MariaDB: [[null]]
            'no polygons in many' => ["SELECT ST_Intersects(x'00000000010600000000000000', ST_GeomFromText('POINT(1 1)'))", 3037, '22023'], // MariaDB: [[null]]
            'a polygon with no rings among many' => ["SELECT ST_AsText(x'00000000010600000001000000010300000000000000')", 3037, '22023'], // MariaDB: e
            'a row with what is no geometry' => ["SELECT ST_Intersects(g, ST_GeomFromText('POINT(1 1)')) FROM (SELECT ST_GeomFromText('POINT(1 1)') AS g UNION ALL SELECT x'00') AS both_rows", 3037, '22023'], // MariaDB: [[1], [null]]
            'a latitude over 90 for 4326' => ["SELECT ST_SRID(ST_GeomFromText('POINT(100 200)'), 4326)", 3732, '22S03'], // MariaDB: 1582
            'a longitude over 180 for 4326' => ["SELECT ST_SRID(ST_GeomFromText('POINT(200 10)'), 4326)", 3731, '22S02'], // MariaDB: 1582
            'a longitude and a latitude out of range for 4326' => ["SELECT ST_SRID(ST_GeomFromText('POINT(200 100)'), 4326)", 3731, '22S02'], // MariaDB: 1582
            'the first longitude after 180 that 4326 does not take' => ["SELECT ST_SRID(ST_GeomFromText('POINT(180.0000000000002 0)'), 4326)", 3731, '22S02'], // MariaDB: 1582
            'the first longitude before -180 that 4326 does not take' => ["SELECT ST_SRID(ST_GeomFromText('POINT(-180.00000000000017 0)'), 4326)", 3731, '22S02'], // MariaDB: 1582
            'the first latitude after 90 that 4326 does not take' => ["SELECT ST_SRID(ST_GeomFromText('POINT(0 90.000000000000099)'), 4326)", 3732, '22S03'], // MariaDB: 1582
            'the first latitude before -90 that 4326 does not take' => ["SELECT ST_SRID(ST_GeomFromText('POINT(0 -90.000000000000099)'), 4326)", 3732, '22S03'], // MariaDB: 1582
            'a longitude under -180 for 4326' => ["SELECT ST_SRID(ST_GeomFromText('POINT(-181 0)'), 4326)", 3731, '22S02'], // MariaDB: 1582
            'a latitude under -90 for 4326' => ["SELECT ST_SRID(ST_GeomFromText('POINT(-180 -91)'), 4326)", 3732, '22S03'], // MariaDB: 1582
            'a line whose first point has a latitude out of range, and its second one a longitude' => ["SELECT ST_SRID(ST_GeomFromText('LINESTRING(0 100,200 0)'), 4326)", 3732, '22S03'], // MariaDB: 1582
            'a line whose first point has a longitude out of range, and its second one a latitude' => ["SELECT ST_SRID(ST_GeomFromText('LINESTRING(200 0,0 100)'), 4326)", 3731, '22S02'], // MariaDB: 1582
            'a line that ends out of the longitudes of 4326' => ["SELECT ST_SRID(ST_GeomFromText('LINESTRING(0 0,200 0)'), 4326)", 3731, '22S02'], // MariaDB: 1582
            'a polygon with a corner out of the latitudes of 4326' => ["SELECT ST_SRID(ST_GeomFromText('POLYGON((0 0,10 0,0 100,0 0))'), 4326)", 3732, '22S03'], // MariaDB: 1582
            'a hole with a corner out of the latitudes of 4326' => ["SELECT ST_SRID(ST_GeomFromText('POLYGON((0 0,10 0,0 10,0 0),(1 1,2 1,1 100,1 1))'), 4326)", 3732, '22S03'], // MariaDB: 1582
            'one of many points out of the latitudes of 4326' => ["SELECT ST_SRID(ST_GeomFromText('MULTIPOINT(0 0,0 100)'), 4326)", 3732, '22S03'], // MariaDB: 1582
            'one of many lines out of the longitudes of 4326' => ["SELECT ST_SRID(ST_GeomFromText('MULTILINESTRING((0 0,1 1),(0 0,200 0))'), 4326)", 3731, '22S02'], // MariaDB: 1582
            'one of many polygons out of the latitudes of 4326' => ["SELECT ST_SRID(ST_GeomFromText('MULTIPOLYGON(((0 0,10 0,0 10,0 0)),((0 0,10 0,0 100,0 0)))'), 4326)", 3732, '22S03'], // MariaDB: 1582
            'a point of a collection out of the latitudes of 4326' => ["SELECT ST_SRID(ST_GeomFromText('GEOMETRYCOLLECTION(POINT(0 0),POINT(0 100))'), 4326)", 3732, '22S03'], // MariaDB: 1582
            'a line in a collection in a collection, out of the longitudes of 4326' => ["SELECT ST_SRID(ST_GeomFromText('GEOMETRYCOLLECTION(POINT(0 0),GEOMETRYCOLLECTION(LINESTRING(0 0,200 0)))'), 4326)", 3731, '22S02'], // MariaDB: 1582
            'a latitude out of range for 4326 as a text' => ["SELECT ST_SRID(ST_GeomFromText('POINT(100 200)'), '4326')", 3732, '22S03'], // MariaDB: 1582
            'a latitude out of range for a number that is rounded to 4326' => ["SELECT ST_SRID(ST_GeomFromText('POINT(100 200)'), 4325.5)", 3732, '22S03'], // MariaDB: 1582
            'a latitude out of range, from another system of the plane' => ["SELECT ST_SRID(ST_GeomFromText('POINT(100 200)', 3857), 4326)", 3732, '22S03'], // MariaDB: 1582
            'a reference system for a line of one point' => ["SELECT ST_SRID(x'000000000102000000010000000000000000000000000000000000F03F', 4326)", 3037, '22023'], // MariaDB: 1582
            'no reference system for a line of one point' => ["SELECT ST_SRID(x'000000000102000000010000000000000000000000000000000000F03F', 0)", 3037, '22023'], // MariaDB: 1582
            'a reference system for a ring of three points' => ["SELECT ST_SRID(x'000000000103000000010000000300000000000000000000000000000000000000000000000000F03F000000000000F03F00000000000000000000000000000000', 3857)", 3037, '22023'], // MariaDB: 1582
            'a reference system for a ring of two points' => ["SELECT ST_SRID(x'00000000010300000001000000020000000000000000000000000000000000000000000000000010400000000000000000', 0)", 3037, '22023'], // MariaDB: 1582
            'a reference system for a ring of three points that is not closed' => ["SELECT ST_SRID(x'0000000001030000000100000003000000000000000000000000000000000000000000000000001040000000000000000000000000000010400000000000001040', 0)", 3037, '22023'], // MariaDB: 1582
            'a ring of three points that is not closed, next to a point' => ["SELECT ST_Intersects(x'0000000001030000000100000003000000000000000000000000000000000000000000000000001040000000000000000000000000000010400000000000001040', ST_GeomFromText('POINT(3 1)'))", 3037, '22023'], // MariaDB: [[0]]
            'many points with many points in them, next to a point' => ["SELECT ST_Intersects(x'000000000104000000010000000104000000010000000101000000000000000000F03F000000000000F03F', ST_GeomFromText('POINT(1 1)'))", 3037, '22023'], // MariaDB: [[0]]
            'a point next to many points with many points in them' => ["SELECT ST_Intersects(ST_GeomFromText('POINT(1 1)'), x'000000000104000000010000000104000000010000000101000000000000000000F03F000000000000F03F')", 3037, '22023'], // MariaDB: [[0]]
            'the kind of many points with many points in them' => ["SELECT ST_GeometryType(x'000000000104000000010000000104000000010000000101000000000000000000F03F000000000000F03F')", 3037, '22023'], // MariaDB: e
            'the points of many points with many points in them' => ["SELECT ST_NumPoints(x'000000000104000000010000000104000000010000000101000000000000000000F03F000000000000F03F')", 3037, '22023'], // MariaDB: [[null]]
            'a reference system for many points with many points in them' => ["SELECT ST_SRID(x'000000000104000000010000000104000000010000000101000000000000000000F03F000000000000F03F', 4326)", 3037, '22023'], // MariaDB: 1582
            'the text of many points with many points in them' => ["SELECT ST_AsText(x'000000000104000000010000000104000000010000000101000000000000000000F03F000000000000F03F')", 3037, '22023'], // MariaDB: e
            'the bytes of many points with many points in them' => ["SELECT ST_AsBinary(x'000000000104000000010000000104000000010000000101000000000000000000F03F000000000000F03F')", 3037, '22023'], // MariaDB: POINT(5.432309229935e-312 3.25056e-319)
            'many points with a line in them, next to a point' => ["SELECT ST_Intersects(x'000000000104000000010000000102000000020000000000000000000000000000000000000000000000000000400000000000000040', ST_GeomFromText('POINT(1 1)'))", 3037, '22023'], // MariaDB: [[0]]
            'a point next to many points with a line in them' => ["SELECT ST_Intersects(ST_GeomFromText('POINT(1 1)'), x'000000000104000000010000000102000000020000000000000000000000000000000000000000000000000000400000000000000040')", 3037, '22023'], // MariaDB: [[0]]
            'the kind of many points with a line in them' => ["SELECT ST_GeometryType(x'000000000104000000010000000102000000020000000000000000000000000000000000000000000000000000400000000000000040')", 3037, '22023'], // MariaDB: e
            'the points of many points with a line in them' => ["SELECT ST_NumPoints(x'000000000104000000010000000102000000020000000000000000000000000000000000000000000000000000400000000000000040')", 3037, '22023'], // MariaDB: [[null]]
            'a reference system for many points with a line in them' => ["SELECT ST_SRID(x'000000000104000000010000000102000000020000000000000000000000000000000000000000000000000000400000000000000040', 4326)", 3037, '22023'], // MariaDB: 1582
            'the text of many points with a line in them' => ["SELECT ST_AsText(x'000000000104000000010000000102000000020000000000000000000000000000000000000000000000000000400000000000000040')", 3037, '22023'], // MariaDB: e
            'the bytes of many points with a line in them' => ["SELECT ST_AsBinary(x'000000000104000000010000000102000000020000000000000000000000000000000000000000000000000000400000000000000040')", 3037, '22023'], // MariaDB: POINT(1.0864618452277e-311 0)
            'many points with a polygon in them, next to a point' => ["SELECT ST_Intersects(x'000000000104000000010000000103000000010000000400000000000000000000000000000000000000000000000000104000000000000000000000000000001040000000000000104000000000000000000000000000000000', ST_GeomFromText('POINT(1 1)'))", 3037, '22023'], // MariaDB: [[0]]
            'a point next to many points with a polygon in them' => ["SELECT ST_Intersects(ST_GeomFromText('POINT(1 1)'), x'000000000104000000010000000103000000010000000400000000000000000000000000000000000000000000000000104000000000000000000000000000001040000000000000104000000000000000000000000000000000')", 3037, '22023'], // MariaDB: [[0]]
            'the kind of many points with a polygon in them' => ["SELECT ST_GeometryType(x'000000000104000000010000000103000000010000000400000000000000000000000000000000000000000000000000104000000000000000000000000000001040000000000000104000000000000000000000000000000000')", 3037, '22023'], // MariaDB: e
            'the points of many points with a polygon in them' => ["SELECT ST_NumPoints(x'000000000104000000010000000103000000010000000400000000000000000000000000000000000000000000000000104000000000000000000000000000001040000000000000104000000000000000000000000000000000')", 3037, '22023'], // MariaDB: [[null]]
            'a reference system for many points with a polygon in them' => ["SELECT ST_SRID(x'000000000104000000010000000103000000010000000400000000000000000000000000000000000000000000000000104000000000000000000000000000001040000000000000104000000000000000000000000000000000', 4326)", 3037, '22023'], // MariaDB: 1582
            'the text of many points with a polygon in them' => ["SELECT ST_AsText(x'000000000104000000010000000103000000010000000400000000000000000000000000000000000000000000000000104000000000000000000000000000001040000000000000104000000000000000000000000000000000')", 3037, '22023'], // MariaDB: e
            'the bytes of many points with a polygon in them' => ["SELECT ST_AsBinary(x'000000000104000000010000000103000000010000000400000000000000000000000000000000000000000000000000104000000000000000000000000000001040000000000000104000000000000000000000000000000000')", 3037, '22023'], // MariaDB: POINT(5.43230922867e-312 5.06e-321)
            'many polygons with a collection in them, next to a point' => ["SELECT ST_Intersects(x'000000000106000000010000000107000000010000000101000000000000000000F03F000000000000F03F', ST_GeomFromText('POINT(1 1)'))", 3037, '22023'], // MariaDB: [[null]]
            'a point next to many polygons with a collection in them' => ["SELECT ST_Intersects(ST_GeomFromText('POINT(1 1)'), x'000000000106000000010000000107000000010000000101000000000000000000F03F000000000000F03F')", 3037, '22023'], // MariaDB: [[null]]
            'the kind of many polygons with a collection in them' => ["SELECT ST_GeometryType(x'000000000106000000010000000107000000010000000101000000000000000000F03F000000000000F03F')", 3037, '22023'], // MariaDB: e
            'the points of many polygons with a collection in them' => ["SELECT ST_NumPoints(x'000000000106000000010000000107000000010000000101000000000000000000F03F000000000000F03F')", 3037, '22023'], // MariaDB: [[null]]
            'a reference system for many polygons with a collection in them' => ["SELECT ST_SRID(x'000000000106000000010000000107000000010000000101000000000000000000F03F000000000000F03F', 4326)", 3037, '22023'], // MariaDB: 1582
            'the text of many polygons with a collection in them' => ["SELECT ST_AsText(x'000000000106000000010000000107000000010000000101000000000000000000F03F000000000000F03F')", 3037, '22023'], // MariaDB: [[null]]
            'the bytes of many polygons with a collection in them' => ["SELECT ST_AsBinary(x'000000000106000000010000000107000000010000000101000000000000000000F03F000000000000F03F')", 3037, '22023'], // MariaDB: POINT(5.43230923373e-312 3.25056e-319)
            'many polygons with a line in them, next to a point' => ["SELECT ST_Intersects(x'000000000106000000010000000102000000020000000000000000000000000000000000000000000000000000400000000000000040', ST_GeomFromText('POINT(1 1)'))", 3037, '22023'], // MariaDB: [[null]]
            'a point next to many polygons with a line in them' => ["SELECT ST_Intersects(ST_GeomFromText('POINT(1 1)'), x'000000000106000000010000000102000000020000000000000000000000000000000000000000000000000000400000000000000040')", 3037, '22023'], // MariaDB: [[null]]
            'the kind of many polygons with a line in them' => ["SELECT ST_GeometryType(x'000000000106000000010000000102000000020000000000000000000000000000000000000000000000000000400000000000000040')", 3037, '22023'], // MariaDB: e
            'the points of many polygons with a line in them' => ["SELECT ST_NumPoints(x'000000000106000000010000000102000000020000000000000000000000000000000000000000000000000000400000000000000040')", 3037, '22023'], // MariaDB: [[null]]
            'a reference system for many polygons with a line in them' => ["SELECT ST_SRID(x'000000000106000000010000000102000000020000000000000000000000000000000000000000000000000000400000000000000040', 4326)", 3037, '22023'], // MariaDB: 1582
            'the text of many polygons with a line in them' => ["SELECT ST_AsText(x'000000000106000000010000000102000000020000000000000000000000000000000000000000000000000000400000000000000040')", 3037, '22023'], // MariaDB: e
            'the bytes of many polygons with a line in them' => ["SELECT ST_AsBinary(x'000000000106000000010000000102000000020000000000000000000000000000000000000000000000000000400000000000000040')", 3037, '22023'], // MariaDB: POINT(1.0864618452277e-311 0)
            'many lines with a point in them, next to a point' => ["SELECT ST_Intersects(x'000000000105000000010000000101000000000000000000F03F000000000000F03F', ST_GeomFromText('POINT(1 1)'))", 3037, '22023'], // MariaDB: [[null]]
            'a point next to many lines with a point in them' => ["SELECT ST_Intersects(ST_GeomFromText('POINT(1 1)'), x'000000000105000000010000000101000000000000000000F03F000000000000F03F')", 3037, '22023'], // MariaDB: [[null]]
            'the kind of many lines with a point in them' => ["SELECT ST_GeometryType(x'000000000105000000010000000101000000000000000000F03F000000000000F03F')", 3037, '22023'], // MariaDB: e
            'the points of many lines with a point in them' => ["SELECT ST_NumPoints(x'000000000105000000010000000101000000000000000000F03F000000000000F03F')", 3037, '22023'], // MariaDB: [[null]]
            'a reference system for many lines with a point in them' => ["SELECT ST_SRID(x'000000000105000000010000000101000000000000000000F03F000000000000F03F', 4326)", 3037, '22023'], // MariaDB: 1582
            'the text of many lines with a point in them' => ["SELECT ST_AsText(x'000000000105000000010000000101000000000000000000F03F000000000000F03F')", 3037, '22023'], // MariaDB: e
            'the bytes of many lines with a point in them' => ["SELECT ST_AsBinary(x'000000000105000000010000000101000000000000000000F03F000000000000F03F')", 3037, '22023'], // MariaDB: POINT(1.27e-321 1.35675105885e-312)
            'many lines with a polygon in them, next to a point' => ["SELECT ST_Intersects(x'000000000105000000010000000103000000010000000400000000000000000000000000000000000000000000000000104000000000000000000000000000001040000000000000104000000000000000000000000000000000', ST_GeomFromText('POINT(1 1)'))", 3037, '22023'], // MariaDB: [[0]]
            'a point next to many lines with a polygon in them' => ["SELECT ST_Intersects(ST_GeomFromText('POINT(1 1)'), x'000000000105000000010000000103000000010000000400000000000000000000000000000000000000000000000000104000000000000000000000000000001040000000000000104000000000000000000000000000000000')", 3037, '22023'], // MariaDB: [[0]]
            'the kind of many lines with a polygon in them' => ["SELECT ST_GeometryType(x'000000000105000000010000000103000000010000000400000000000000000000000000000000000000000000000000104000000000000000000000000000001040000000000000104000000000000000000000000000000000')", 3037, '22023'], // MariaDB: e
            'the points of many lines with a polygon in them' => ["SELECT ST_NumPoints(x'000000000105000000010000000103000000010000000400000000000000000000000000000000000000000000000000104000000000000000000000000000001040000000000000104000000000000000000000000000000000')", 3037, '22023'], // MariaDB: [[null]]
            'a reference system for many lines with a polygon in them' => ["SELECT ST_SRID(x'000000000105000000010000000103000000010000000400000000000000000000000000000000000000000000000000104000000000000000000000000000001040000000000000104000000000000000000000000000000000', 4326)", 3037, '22023'], // MariaDB: 1582
            'the text of many lines with a polygon in them' => ["SELECT ST_AsText(x'000000000105000000010000000103000000010000000400000000000000000000000000000000000000000000000000104000000000000000000000000000001040000000000000104000000000000000000000000000000000')", 3037, '22023'], // MariaDB: e
            'the bytes of many lines with a polygon in them' => ["SELECT ST_AsBinary(x'000000000105000000010000000103000000010000000400000000000000000000000000000000000000000000000000104000000000000000000000000000001040000000000000104000000000000000000000000000000000')", 3037, '22023'], // MariaDB: POINT(5.43230922867e-312 5.06e-321)
            'many points with a point and then a line in them, next to a point' => ["SELECT ST_Intersects(x'000000000104000000020000000101000000000000000000F03F000000000000F03F0102000000020000000000000000000000000000000000000000000000000000400000000000000040', ST_GeomFromText('POINT(1 1)'))", 3037, '22023'], // MariaDB: [[1]]
            'a point next to many points with a point and then a line in them' => ["SELECT ST_Intersects(ST_GeomFromText('POINT(1 1)'), x'000000000104000000020000000101000000000000000000F03F000000000000F03F0102000000020000000000000000000000000000000000000000000000000000400000000000000040')", 3037, '22023'], // MariaDB: [[1]]
            'the kind of many points with a point and then a line in them' => ["SELECT ST_GeometryType(x'000000000104000000020000000101000000000000000000F03F000000000000F03F0102000000020000000000000000000000000000000000000000000000000000400000000000000040')", 3037, '22023'], // MariaDB: e
            'the points of many points with a point and then a line in them' => ["SELECT ST_NumPoints(x'000000000104000000020000000101000000000000000000F03F000000000000F03F0102000000020000000000000000000000000000000000000000000000000000400000000000000040')", 3037, '22023'], // MariaDB: [[null]]
            'a reference system for many points with a point and then a line in them' => ["SELECT ST_SRID(x'000000000104000000020000000101000000000000000000F03F000000000000F03F0102000000020000000000000000000000000000000000000000000000000000400000000000000040', 4326)", 3037, '22023'], // MariaDB: 1582
            'the text of many points with a point and then a line in them' => ["SELECT ST_AsText(x'000000000104000000020000000101000000000000000000F03F000000000000F03F0102000000020000000000000000000000000000000000000000000000000000400000000000000040')", 3037, '22023'], // MariaDB: e
            'the bytes of many points with a point and then a line in them' => ["SELECT ST_AsBinary(x'000000000104000000020000000101000000000000000000F03F000000000000F03F0102000000020000000000000000000000000000000000000000000000000000400000000000000040')", 3037, '22023'], // MariaDB: bytes
        ];
        foreach ($refusals as $name => $refusal) {
            yield $name . ', direct' => [...$refusal, true];
            yield $name . ', translated' => [...$refusal, false];
        }
    }

    #[DataProvider('refusals')]
    public function testWhatMysqlRefuses(string $sql, int $errno, string $sqlState, bool $passthrough): void
    {
        $this->assertRefused($sql, $errno, $sqlState, $passthrough);
    }

    /**
     * What both servers answer and the engine does not: it says so. 1305 is a function that is not there, and 1235 a
     * use of one that is: the buffer of something else than a point, and a reference system other than 0, for
     * which MySQL measures on the ellipsoid.
     *
     * @return iterable<string, array{string, int, string, bool}>
     */
    public static function unsupported(): iterable
    {
        $point = "ST_GeomFromText('POINT(1 2)')";
        $polygon = "ST_GeomFromText('POLYGON((0 0,1 0,1 1,0 0))')";
        $unsupported = [
            // DataTypeGeometry 3.4.10 and Cartography 3.4.5 search with these.
            "ST_Distance($point, $polygon)" => "This version of MySQL on SQLite doesn't yet support 'ST_Distance() of POINT and POLYGON in the reference system 0'",
            "ST_Distance(ST_SRID($point,4326),ST_SRID($point,4326))" => "This version of MySQL on SQLite doesn't yet support 'ST_Distance() of POINT and POINT in the reference system 4326'",
            "ST_Distance_Sphere(ST_SRID($point,4269),ST_SRID($point,4269))" => "This version of MySQL on SQLite doesn't yet support 'ST_Distance_Sphere() in the reference system 4269'",
            "ST_Contains(ST_GeomFromText('MULTIPOLYGON(((0 0,2 0,2 2,0 0)),((3 3,4 3,4 4,3 3)))',4326),ST_SRID($point,4326))" => "This version of MySQL on SQLite doesn't yet support 'ST_Contains() in the reference system 4326'",
            "ST_Contains(ST_SRID($polygon,4326),ST_SRID($polygon,4326))" => "This version of MySQL on SQLite doesn't yet support 'ST_Contains() in the reference system 4326'",
            "ST_Within($point, ST_GeomFromText('MULTIPOINT(1 2,3 4)'))" => "This version of MySQL on SQLite doesn't yet support 'Containment by more than one geometry'",
            "MBRContains(ST_GeomFromText('MULTIPOINT(1 2,3 4)',4326),ST_GeomFromText('POINT(1 2)',4326))" => "This version of MySQL on SQLite doesn't yet support 'MBRContains() in the reference system 4326'",
            "ST_Envelope(ST_GeomFromText('POINT(1 2)',4269))" => "This version of MySQL on SQLite doesn't yet support 'ST_Envelope() in the reference system 4269'",
            "ST_Centroid(ST_GeomFromText('POINT(1 2)',4269))" => "This version of MySQL on SQLite doesn't yet support 'ST_Centroid() in the reference system 4269'",
            "ST_ConvexHull(ST_GeomFromText('POINT(1 2)',4269))" => "This version of MySQL on SQLite doesn't yet support 'ST_ConvexHull() in the reference system 4269'",
            // No application of the three asked for these.
            "ST_Touches($point, $polygon)" => 'no such function: ST_Touches',
            "ST_Area(ST_GeomFromText('POLYGON((0 0,1 0,1 1,0 0))',4326))" => "This version of MySQL on SQLite doesn't yet support 'ST_Area() in the reference system 4326'",
            "ST_Length(ST_GeomFromText('LINESTRING(0 0,1 1)',4326))" => "This version of MySQL on SQLite doesn't yet support 'ST_Length() in the reference system 4326'",
            "ST_Buffer_Strategy('point_circle', 8)" => 'no such function: ST_Buffer_Strategy',
            // The functions that are there, with what they do not do.
            "ST_Buffer(ST_GeomFromText('LINESTRING(0 0,1 1,2 0)'), 1)" => "This version of MySQL on SQLite doesn't yet support 'ST_Buffer() of a LINESTRING in the reference system 0'",
            "ST_Buffer($polygon, 1)" => "This version of MySQL on SQLite doesn't yet support 'ST_Buffer() of a POLYGON in the reference system 0'",
            "ST_Buffer(ST_GeomFromText('MULTIPOINT((1 2))'), 1)" => "This version of MySQL on SQLite doesn't yet support 'ST_Buffer() of a MULTIPOINT in the reference system 0'",
            "ST_Buffer(ST_GeomFromText('POINT(1 2)', 4269), 1)" => "This version of MySQL on SQLite doesn't yet support 'ST_Buffer() of a POINT in the reference system 4269'",
            "ST_Buffer(ST_GeomFromText('LINESTRING(1 2,3 4)', 4326), 1)" => "This version of MySQL on SQLite doesn't yet support 'ST_Buffer() of a LINESTRING in the reference system 4326'",
            "ST_Intersects(ST_GeomFromText('POINT(1 2)', 4326), ST_GeomFromText('LINESTRING(1 2,3 4)', 4326))" => "This version of MySQL on SQLite doesn't yet support 'ST_Intersects() in the reference system 4326'",
            "ST_Intersects(ST_GeomFromText('POINT(1 2)', 4269), ST_GeomFromText('POINT(1 2)', 4269))" => "This version of MySQL on SQLite doesn't yet support 'ST_Intersects() in the reference system 4269'",
        ];
        foreach ($unsupported as $expression => $message) {
            [$errno, $sqlState] = str_starts_with($message, 'no such function') ? [1305, '42000'] : [1235, '42000'];
            yield $expression . ', direct' => ['SELECT ' . $expression, $errno, $sqlState, $message, true];
            yield $expression . ', translated' => ['SELECT ' . $expression, $errno, $sqlState, $message, false];
        }
    }

    #[DataProvider('unsupported')]
    public function testWhatIsNotSupportedSaysSo(string $sql, int $errno, string $sqlState, string $message, bool $passthrough): void
    {
        try {
            Engine::open(':memory:', ['translator' => MYSQL_SHIM_TRANSLATOR, 'passthrough' => $passthrough])->query($sql);
            self::fail($sql);
        } catch (QueryException $e) {
            self::assertSame([$errno, $sqlState], [$e->errno, $e->sqlState], $sql);
            self::assertStringContainsString($message, $e->getMessage());
        }
    }

    /** The messages of MySQL, which an application may show or look into. */
    #[DataProvider('bothPaths')]
    public function testTheWordsOfARefusal(bool $passthrough): void
    {
        $engine = Engine::open(':memory:', ['translator' => MYSQL_SHIM_TRANSLATOR, 'passthrough' => $passthrough]);
        foreach ([
            "SELECT ST_Buffer(ST_GeomFromText('POINT(1 2)'), -1)" => 'Incorrect arguments to st_buffer',
            "SELECT ST_Buffer(ST_GeomFromText('POINT(1 2)'), 1e-10)" => 'Unknown GIS error occurred in function st_buffer.',
            "SELECT ST_Intersects(ST_GeomFromText('POINT(1 2)'), ST_GeomFromText('POINT(1 2)', 4326))" => 'Binary geometry function st_intersects given two geometries of different srids: 0 and 4326, which should have been identical.',
            "SELECT ST_Intersects(ST_GeomFromText('POINT(1 2)', 3857), ST_GeomFromText('POINT(1 2)', 4326))" => 'Binary geometry function st_intersects given two geometries of different srids: 3857 and 4326, which should have been identical.',
            "SELECT ST_SRID(ST_GeomFromText('POINT(1 2)'), -1)" => "SRID value is out of range in 'st_srid'",
            "SELECT ST_Intersects(x'E6100000010100000000000000001069400000000000002440', ST_GeomFromText('POINT(1 2)',4326))" => 'A parameter of function st_intersects contains a geometry with longitude 200.500000, which is out of range. It must be within (-180.000000, 180.000000].',
            "SELECT ST_SRID(ST_GeomFromText('POINT(200.5 10)'), 4326)" => 'A parameter of function st_srid contains a geometry with longitude 200.500000, which is out of range. It must be within (-180.000000, 180.000000].',
            "SELECT ST_SRID(ST_GeomFromText('LINESTRING(1 2,10 -90.25)'), 4326)" => 'A parameter of function st_srid contains a geometry with latitude -90.250000, which is out of range. It must be within [-90.000000, 90.000000].',
            "SELECT ST_GeomFromText('POINT(200 100)',4326)" => 'Latitude 200.000000 is out of range in function st_geomfromtext. It must be within [-90.000000, 90.000000].',
            "SELECT ST_PointFromText('POINT(0 -181)',4326)" => 'Longitude -181.000000 is out of range in function st_pointfromtext. It must be within (-180.000000, 180.000000].',
            "SELECT ST_PointFromText('GEOMETRYCOLLECTION EMPTY')" => 'WKT value is a geometry of unexpected type GEOMCOLLECTION in st_pointfromtext.',
            "SELECT ST_Y(ST_GeomFromText('LINESTRING(0 0,1 1)'))" => 'POINT value is a geometry of unexpected type LINESTRING in st_y.',
            "SELECT ST_AsText(POINT(1,1),',x=y')" => "The options argument in function st_astext starts with the invalid character ','.",
            "SELECT ST_AsBinary(POINT(1,1),'axis-order=')" => "The options argument in function st_aswkb ends with the invalid character '='.",
            "SELECT ST_AsWKT(POINT(1,1),'x= =y')" => "The options argument in function st_astext contains the invalid character sequence '=='.",
            'SELECT ST_Collect(g) FROM (SELECT Point(1,1) AS g UNION ALL SELECT ST_SRID(Point(1,1),4326)) AS points' => 'Arguments to function st_collect contains geometries with different SRIDs: 0 and 4326. All geometries must have the same SRID.',
        ] as $sql => $message) {
            try {
                $engine->query($sql);
                self::fail($sql);
            } catch (QueryException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    /** The table of Mapping 2.4.2 with features in and around Paris, and geometries of every kind that a column keeps. */
    private const FEATURES = 'CREATE TABLE mapping_feature (id INT UNSIGNED AUTO_INCREMENT NOT NULL, item_id INT NOT NULL, media_id INT DEFAULT NULL, `label` VARCHAR(255) DEFAULT NULL,'
        . " geography GEOMETRY NOT NULL COMMENT '(DC2Type:geography)', INDEX IDX_34879C46126F525E (item_id), INDEX IDX_34879C46EA9FDD75 (media_id), PRIMARY KEY(id))";

    private const TABLES = [
        'no features' => [self::FEATURES],
        'features' => [
            self::FEATURES,
            "INSERT INTO mapping_feature (item_id, `label`, geography) VALUES (1, 'Notre-Dame', ST_GeomFromText('POINT(2.3499 48.853)')), (2, 'Louvre', ST_GeomFromText('POINT(2.3376 48.8606)')),"
                . " (3, 'Versailles', ST_GeomFromText('POINT(2.1204 48.8049)')), (4, 'Madrid', ST_GeomFromText('POINT(-3.7038 40.4168)')),"
                . " (5, 'Rue de Rivoli', ST_GeomFromText('LINESTRING(2.3255 48.8655, 2.3615 48.8555)')), (6, 'Le Marais', ST_GeomFromText('POLYGON((2.352 48.853, 2.368 48.853, 2.368 48.864, 2.352 48.864, 2.352 48.853))')),"
                . " (7, 'Orly', ST_GeomFromText('POLYGON((2.35 48.72, 2.38 48.72, 2.38 48.74, 2.35 48.74, 2.35 48.72))')), (1, 'Notre-Dame again', ST_GeomFromText('POINT(2.3499 48.853)')),"
                . " (8, 'The south', ST_GeomFromText('POINT(-70.6693 -33.4489)'))",
        ],
        'shapes' => [
            'CREATE TABLE shapes (id INT PRIMARY KEY, g GEOMETRY)',
            "INSERT INTO shapes VALUES (1, ST_GeomFromText('POINT(0.5 0.5)')), (2, NULL), (3, ST_Buffer(ST_GeomFromText('POINT(10 10)'), 2)), (4, ST_GeomFromText('POINT(0.5 0.5)', 4326)),"
                . " (5, ST_ExteriorRing(ST_Buffer(ST_GeomFromText('POINT(0 0)'), '1'))), (6, ST_SRID(ST_GeomFromText('POINT(0.5 0.5)'), 3857)), (7, ST_GeomFromText('GEOMETRYCOLLECTION EMPTY'))",
        ],
    ];

    /** @var array<int, Engine> */
    private static array $engines = [];

    private static function with(string $tables, bool $passthrough): Engine
    {
        $engine = Engine::open(':memory:', ['translator' => MYSQL_SHIM_TRANSLATOR, 'passthrough' => $passthrough]);
        foreach (self::TABLES[$tables] as $sql) {
            $engine->query($sql);
        }

        return $engine;
    }

    private function assertRefused(string $sql, int $errno, string $sqlState, bool $passthrough = true): void
    {
        try {
            Engine::open(':memory:', ['translator' => MYSQL_SHIM_TRANSLATOR, 'passthrough' => $passthrough])->query($sql);
            self::fail($sql);
        } catch (QueryException $e) {
            self::assertSame([$errno, $sqlState], [$e->errno, $e->sqlState], $sql);
            // Not what PHP says of a mistake of the library, with the place where it is installed.
            self::assertStringNotContainsString('.php', $e->getMessage(), $sql);
        }
    }
}
