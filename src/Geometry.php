<?php

declare(strict_types=1);

namespace MysqlSqliteBridge;

/**
 * MySQL stores the number of the reference system in four bytes followed by the geometry in WKB.
 * The planar operations support SRIDs 0 and 3857. ST_Intersects() follows the comparisons of
 * Boost.Geometry 1.84 in MySQL 8.4, including the tolerance at the last bit of a coordinate.
 */
final class Geometry
{
    /** WKB type number, member type of a multi-geometry, and GeoJSON name. */
    private const KINDS = [
        'POINT' => [1, null, 'Point'], 'LINESTRING' => [2, null, 'LineString'], 'POLYGON' => [3, null, 'Polygon'],
        'MULTIPOINT' => [4, 'POINT', 'MultiPoint'], 'MULTILINESTRING' => [5, 'LINESTRING', 'MultiLineString'],
        'MULTIPOLYGON' => [6, 'POLYGON', 'MultiPolygon'], 'GEOMETRYCOLLECTION' => [7, null, 'GeometryCollection'],
    ];

    /**
     * MySQL reads and writes the latitude first in this reference system, and stores the longitude first.
     * ponytail: it does the same with some 480 more, which nobody has asked for. Add their numbers here.
     */
    private const LATITUDE_FIRST = 4326;

    private const CARTESIAN = [0, 3857];

    private const FLATTENING = 1 / 298.257223563;

    /** A degree of 4326 in radians, with the digits that MySQL has for it. */
    private const DEGREE = 0.017453292519943278;

    private const NUMBER = '[+-]?(?:\d+\.?\d*|\.\d+)(?:[eE][+-]?\d+)?';

    /** What cross() answers for two segments that meet in a point where neither of them starts. */
    private const MEET = [false, false];

    /**
     * The corners that MySQL 8.4 gives to the circle of radius 1 around a point, to the left from the first one.
     * Boost takes one step of a 32nd of a turn from the angle each time, so the rounding adds up and no corner
     * mirrors another one. With these numbers a buffer has the bytes of the one of MySQL, whatever the cosine of
     * the C library is here.
     */
    private const CIRCLE = [
        [1.0, 0.0], [0.9807852804032312, 0.19509032201612436], [0.9238795325112882, 0.3826834323650863], [0.8314696123025472, 0.5555702330195993],
        [0.7071067811865499, 0.7071067811865451], [0.5555702330196048, 0.8314696123025435], [0.38268343236509245, 0.9238795325112856], [0.1950903220161309, 0.9807852804032299],
        [2.4808382392282726e-15, 1.0], [-0.19509032201612606, 0.9807852804032309], [-0.3826834323650879, 0.9238795325112875], [-0.5555702330196007, 0.8314696123025462],
        [-0.7071067811865464, 0.7071067811865487], [-0.8314696123025445, 0.5555702330196034], [-0.9238795325112863, 0.3826834323650909], [-0.9807852804032302, 0.19509032201612922],
        [-1.0, 7.657137397853899e-16], [-0.9807852804032305, -0.19509032201612772], [-0.9238795325112868, -0.38268343236508945], [-0.8314696123025453, -0.5555702330196022],
        [-0.7071067811865475, -0.7071067811865476], [-0.555570233019602, -0.8314696123025455], [-0.3826834323650897, -0.9238795325112867], [-0.1950903220161282, -0.9807852804032304],
        [6.123233995736766e-17, -1.0], [0.19509032201612833, -0.9807852804032304], [0.38268343236508984, -0.9238795325112867], [0.5555702330196023, -0.8314696123025452],
        [0.7071067811865476, -0.7071067811865475], [0.8314696123025452, -0.5555702330196022], [0.9238795325112867, -0.3826834323650898], [0.9807852804032304, -0.19509032201612825],
    ];

    public static function register(\PDO $pdo): void
    {
        foreach ([
            'st_geomfromtext' => null, 'st_geometryfromtext' => null, 'st_pointfromtext' => 'POINT',
            'st_linefromtext' => 'LINESTRING', 'st_linestringfromtext' => 'LINESTRING',
            'st_polyfromtext' => 'POLYGON', 'st_polygonfromtext' => 'POLYGON',
            'st_mpointfromtext' => 'MULTIPOINT', 'st_multipointfromtext' => 'MULTIPOINT',
            'st_mlinefromtext' => 'MULTILINESTRING', 'st_multilinestringfromtext' => 'MULTILINESTRING',
            'st_mpolyfromtext' => 'MULTIPOLYGON', 'st_multipolygonfromtext' => 'MULTIPOLYGON',
            'st_geomcollfromtext' => 'GEOMETRYCOLLECTION', 'st_geomcollfromtxt' => 'GEOMETRYCOLLECTION',
            'st_geometrycollectionfromtext' => 'GEOMETRYCOLLECTION',
        ] as $name => $kind) {
            Functions::define($pdo, $name, static fn (?string $text, string $srid = '0', ?string $options = ''): ?string
                => self::fromText($name, $kind, $text, $srid, $options), -1);
        }
        Functions::define($pdo, 'POINT', static fn (?float $x, ?float $y): ?string => $x === null || $y === null
            ? null : pack('V', 0) . self::binary(['POINT', [[$x, $y]]]), 2);
        $read = [
            'ST_Length' => self::length(...), 'ST_Area' => self::polygonArea(...), 'ST_Envelope' => self::envelope(...),
            'ST_ConvexHull' => self::convexHull(...), 'ST_Centroid' => self::centroid(...),
            'ST_GeometryType' => self::kind(...),
            'ST_SRID' => static fn (string $value): string => (string) self::number($value, 0),
            'ST_X' => static fn (string $value): float => self::coordinates($value, 'st_x')[0],
            'ST_Y' => static fn (string $value): float => self::coordinates($value, 'st_y')[1],
            'ST_NumPoints' => static function (string $value): ?int {
                [$kind, $points] = self::raw($value);

                return $kind === 'LINESTRING' ? count($points) : null;
            },
            'ST_ExteriorRing' => static function (string $value): ?string {
                [$kind, $rings] = self::raw($value);

                return $kind === 'POLYGON' ? substr($value, 0, 4) . self::binary(['LINESTRING', $rings[0]]) : null;
            },
        ];
        foreach ($read as $name => $function) {
            Functions::define($pdo, $name, static fn (?string $value): string|float|int|null => $value === null ? null : $function($value), 1);
        }
        foreach (['ST_AsBinary' => 'st_aswkb', 'ST_AsWKB' => 'st_aswkb', 'ST_AsText' => 'st_astext', 'ST_AsWKT' => 'st_astext'] as $name => $format) {
            $export = static fn (?string $value, ?string $options = ''): ?string => self::export($value, $options, $format);
            Functions::define($pdo, $name, $export, 1);
            Functions::define($pdo, $name, $export, 2);
        }
        Functions::aggregate($pdo, 'ST_Collect', self::collect(...), self::collection(...));
        Functions::define($pdo, 'ST_SRID', self::moved(...), 2);
        foreach ([1, 2, 3] as $count) {
            Functions::define($pdo, 'ST_AsGeoJSON', self::geoJson(...), $count);
        }
        Functions::define($pdo, 'ST_Buffer', self::buffer(...), 2);
        Functions::define($pdo, 'ST_Distance', self::distance(...), 2);
        Functions::define($pdo, 'ST_Distance_Sphere', static fn (?string $a, ?string $b): ?float => self::distance($a, $b, true), 2);
        Functions::define($pdo, 'ST_Distance_Sphere', static fn (?string $a, ?string $b, ?float $radius): ?float => $radius === null ? null : self::distance($a, $b, true, $radius), 3);
        foreach (['ST_Intersects', 'ST_Disjoint', 'ST_Contains', 'ST_Within', 'MBRIntersects', 'MBRDisjoint', 'MBRContains', 'MBRWithin'] as $name) {
            Functions::define($pdo, $name, static fn (?string $a, ?string $b): ?int => self::relation($name, $a, $b), 2);
        }
    }

    /**
     * Keep each member in WKB. PDO passes the group by value, so a plain array would copy all members per row.
     *
     * @param array{int, int, \ArrayObject<int, string>}|\RuntimeException|null $group
     * @return array{int, int, \ArrayObject<int, string>}|\RuntimeException|null
     */
    private static function collect(array|\RuntimeException|null $group, int $row, ?string $value): array|\RuntimeException|null
    {
        if ($value === null || $group instanceof \RuntimeException) {
            return $group;
        }
        // PDO SQLite on PHP 8.1 can crash if the step throws. Report the first error at finalization.
        try {
            $geometry = self::checked($value);
        } catch (\PDOException $e) {
            return $e;
        }
        $srid = self::number($value, 0);
        // WKB types 1–3 become 4–6. Everything else goes in a GeometryCollection.
        $kind = min(7, self::KINDS[$geometry[0]][0] + 3);
        $group ??= [$srid, $kind, new \ArrayObject()];
        if ($group[0] !== $srid) {
            return new QueryException("Arguments to function st_collect contains geometries with different SRIDs: {$group[0]} and $srid. All geometries must have the same SRID.", '22S05', 4034);
        }
        if ($group[1] !== $kind) {
            $group[1] = 7;
        }
        $group[2][] = substr($value, 4);

        return $group;
    }

    /** @param array{int, int, \ArrayObject<int, string>}|\RuntimeException|null $group */
    private static function collection(array|\RuntimeException|null $group): ?string
    {
        if ($group instanceof \RuntimeException) {
            throw $group;
        }
        if ($group === null) {
            return null;
        }
        [$srid, $kind, $members] = $group;

        return pack('VCVV', $srid, 1, $kind, count($members)) . implode('', $members->getArrayCopy());
    }

    /** @return array{string, array} */
    private static function planar(string $value, string $function): array
    {
        $geometry = self::raw($value);
        if (!self::finite($geometry)) {
            throw self::invalid();
        }
        $srid = self::number($value, 0);
        if (!in_array($srid, self::CARTESIAN, true)) {
            throw self::unsupported("$function() in the reference system $srid");
        }

        return $geometry;
    }

    private static function length(string $value): ?float
    {
        [$kind, $parts] = self::planar($value, 'ST_Length');
        if ($kind !== 'LINESTRING' && $kind !== 'MULTILINESTRING') {
            return null;
        }
        $length = 0.0;
        foreach ($kind === 'LINESTRING' ? [$parts] : $parts as $line) {
            if (count($line) < 2) {
                throw self::invalid();
            }
            for ($i = count($line) - 1; $i > 0; --$i) {
                $length += hypot($line[$i][0] - $line[$i - 1][0], $line[$i][1] - $line[$i - 1][1]);
            }
        }

        return $length;
    }

    private static function polygonArea(string $value): float
    {
        [$kind, $parts] = self::planar($value, 'ST_Area');
        if ($kind !== 'POLYGON' && $kind !== 'MULTIPOLYGON') {
            throw self::unexpected('st_area', 'POLYGON/MULTIPOLYGON', $kind);
        }
        $area = 0.0;
        foreach ($kind === 'POLYGON' ? [$parts] : $parts as $rings) {
            foreach ($rings as $hole => $ring) {
                if (count($ring) < 4) {
                    throw self::invalid();
                }
                if ($ring[0] !== end($ring)) {
                    $ring[] = $ring[0];
                }
                $area += ($hole === 0 ? 1 : -1) * abs(self::area($ring));
            }
        }

        return $area;
    }

    private static function srid(string $quoted, string $function): ?int
    {
        $srid = $quoted === '0' ? '0' : Functions::signed($quoted);
        if ($srid === null) {
            return null;
        }
        if ($srid < 0 || $srid > 0xFFFFFFFF) {
            throw new \PDOException("SRID value is out of range in '$function'");
        }

        return (int) $srid;
    }

    /** The same geometry in another reference system: MySQL changes the number, and no coordinate. */
    private static function moved(?string $value, string $quoted): ?string
    {
        $srid = self::srid($quoted, 'st_srid');
        if ($srid === null || $value === null) {
            return null;
        }
        $geometry = self::checked($value);
        if ($srid === self::LATITUDE_FIRST) {
            self::geographic($geometry, 'st_srid');
        }

        return pack('V', $srid) . substr($value, 4);
    }

    /** @return array{string, array} */
    private static function checked(string $value): array
    {
        $geometry = self::raw($value);
        if (!self::finite($geometry)) {
            throw self::invalid();
        }
        // MySQL also refuses a line of one point or a ring of three.
        self::simple($geometry);

        return $geometry;
    }

    private static function geographic(array $geometry, string $function): void
    {
        // MySQL compares in radians: the last bits after 180 and 90 pass, and so does -180.
        array_walk_recursive($geometry, static function (mixed $number, int $axis) use ($function): void {
            // The names of the kinds are in the geometry too.
            if (is_float($number) && ($axis === 0 ? $number * self::DEGREE <= -M_PI || $number * self::DEGREE > M_PI : abs($number * self::DEGREE) > M_PI_2)) {
                if (str_contains($function, 'from')) {
                    throw self::outOfRange($function, $axis === 0, $number);
                }
                throw new \PDOException(sprintf('A parameter of function %s contains a geometry with %s %F, which is out of range. It must be within %s.', $function, ...($axis === 0 ? ['longitude', $number, '(-180.000000, 180.000000]'] : ['latitude', $number, '[-90.000000, 90.000000]'])));
            }
        });
    }

    private static function outOfRange(string $function, bool $longitude, float $number): QueryException
    {
        return $longitude
            ? new QueryException(sprintf('Longitude %F is out of range in function %s. It must be within (-180.000000, 180.000000].', $number, $function), '22S02', 3616)
            : new QueryException(sprintf('Latitude %F is out of range in function %s. It must be within [-90.000000, 90.000000].', $number, $function), '22S03', 3617);
    }

    /**
     * MySQL uses 32 steps for a full turn around a point, the ends of a segment or the corners of a box.
     *
     * The radius is in metres for WGS 84, in coordinate units for the plane.
     */
    private static function buffer(?string $value, mixed $radius): ?string
    {
        if ($value === null || $radius === null) {
            return null;
        }
        $radius = (float) $radius;
        if (abs($radius) <= 1e-11) {
            // MySQL gives back what it got, without a look at it.
            return $value;
        }
        [$kind, $parts] = self::raw($value);
        if (!self::finite($parts)) {
            throw self::invalid();
        }
        $srid = self::number($value, 0);
        $geographic = $srid === self::LATITUDE_FIRST;
        $planar = in_array($srid, self::CARTESIAN, true);
        if ($planar && $kind === 'POLYGON' && count($parts) === 1 && self::rectangle($parts[0])
            && $parts[0][0] === $parts[0][4] && is_finite($area = self::area($parts[0])) && $area !== 0.0) {
            $corners = $area < 0 ? array_reverse($parts[0]) : $parts[0];
            array_pop($corners);
            $ring = self::rounded($corners, $radius);
            if ($ring === []) {
                return substr($value, 0, 4) . self::binary(['GEOMETRYCOLLECTION', []]);
            }
        } elseif (($kind === 'POINT' && ($planar || $geographic)) || ($planar && $kind === 'LINESTRING' && count($parts) === 2)) {
            if ($radius < 0) {
                throw new \PDOException('Incorrect arguments to st_buffer');
            }
            $ring = match (true) {
                $geographic => self::geographicCircle($parts[0], $radius),
                $kind === 'LINESTRING' && $parts[0] !== $parts[1] => self::rounded($parts, $radius),
                default => array_map(static fn (array $corner): array => [$parts[0][0] + $radius * $corner[0], $parts[0][1] + $radius * $corner[1]], self::CIRCLE),
            };
        } else {
            throw self::unsupported("ST_Buffer() of a $kind in the reference system $srid");
        }
        $ring[] = $ring[0];
        // Boost keeps a ring whose area is larger than nothing, which starts at a radius of 8.435e-9, and MySQL has
        // nothing to give without it. An area that is not a number, as so far away that the sums overflow, is not larger.
        // Written without a negation: the optimizer of PHP 8.5 takes "not larger" for "smaller or equal", which a NAN is not.
        // Nor is there a polygon when a corner is beyond the doubles: its bytes would be refused by what reads them.
        $area = $geographic ? null : self::area($ring);
        $empty = $area === null ? $ring[0] === $ring[16] : is_nan($area) || $area <= PHP_FLOAT_EPSILON;
        if (!self::finite($ring) || $empty) {
            throw new \PDOException('Unknown GIS error occurred in function st_buffer.');
        }

        return substr($value, 0, 4) . self::binary(['POLYGON', [$ring]]);
    }

    /**
     * A half turn around each end of a segment or a quarter turn at each corner of a rectangle.
     *
     * @param list<array{float, float}> $corners
     *
     * @return list<array{float, float}>
     */
    private static function rounded(array $corners, float $radius): array
    {
        $steps = intdiv(32, count($corners));
        $last = end($corners);
        $ring = [];
        foreach ($corners as $index => [$x, $y]) {
            $dx = $x - $last[0];
            $dy = $y - $last[1];
            $last = [$x, $y];
            $length = hypot($dx, $dy);
            // The outward normal of the edge arriving here, scaled to the radius.
            $u = $radius * ($dy / $length);
            $v = $radius * (-$dx / $length);
            if ($radius < 0) {
                if ($length <= -2 * $radius) {
                    return [];
                }
                // The two inset edges meet at a right angle.
                $ring[] = [$x + $u - $v, $y + $v + $u];
                continue;
            }
            if ($steps === 16 && $index === 1) {
                // MySQL includes both the end of the straight side and the start of the second cap.
                $ring[] = [$x + $u, $y + $v];
            }
            for ($i = 0; $i <= $steps; ++$i) {
                [$a, $b] = match ($i) {
                    8 => [0.0, 1.0],
                    16 => [-1.0, 0.0],
                    default => self::CIRCLE[$i],
                };
                $ring[] = [$x + ($a * $u - $b * $v), $y + ($a * $v + $b * $u)];
            }
        }
        if ($radius < 0) {
            $ring[] = array_shift($ring);
        }

        return $ring;
    }

    /**
     * Thomas's first-order direct solution on WGS 84, with the arc measured from the equator.
     * MySQL starts at the southern vertex and walks eastward.
     *
     * @param array{float, float} $point
     *
     * @return list<array{float, float}>
     */
    private static function geographicCircle(array $point, float $radius): array
    {
        self::geographic($point, 'st_buffer');
        $ratio = 1 - self::FLATTENING;
        $latitude = atan($ratio * tan($point[1] * self::DEGREE));
        $cos = cos($latitude);
        $sin = sin($latitude);
        $ring = [];
        for ($i = 0; $i < 32; ++$i) {
            $bearing = (16 - $i) * (M_PI / 16);
            $east = sin($bearing);
            $north = cos($bearing);
            $equatorial = $cos * $east;
            $start = atan2($sin, $cos * $north);
            $factor = self::FLATTENING * (1 - $equatorial * $equatorial) / 2;
            $scale = $ratio + $factor;
            $distance = $radius / (6378137 * $scale);
            $correction = $factor / $scale;
            $arc = $distance + $correction * sin($distance) * cos(2 * $start + $distance) * (1 + $correction * cos(2 * ($start + $distance)));

            $along = sin($arc);
            $across = cos($arc);
            $y = atan2($sin * $across + $cos * $along * $north, $ratio * hypot($equatorial, $sin * $along - $cos * $across * $north));
            $angle = atan2($along * $east, $cos * $across - $sin * $along * $north);
            $x = $point[0] + ($angle - self::FLATTENING * $equatorial * $arc) / self::DEGREE;
            if (abs($x) > 180) {
                $halfTurn = $x > 0 ? 180 : -180;
                $x = fmod($x + $halfTurn, 360) - $halfTurn;
            }
            $ring[] = [$x, $y / self::DEGREE];
        }

        return $ring;
    }

    /**
     * @param list<array> $shapes
     *
     * @return array{float, float, float, float} Left, bottom, right and top.
     */
    private static function bounds(array $shapes): array
    {
        if (count($shapes) === 1) {
            return $shapes[0][2];
        }
        $boxes = array_column($shapes, 2);

        return [min(array_column($boxes, 0)), min(array_column($boxes, 1)), max(array_column($boxes, 2)), max(array_column($boxes, 3))];
    }

    /** @return list<array{int, list<list<array{float, float}>>, array{float, float, float, float}}> */
    private static function planarShapes(string $value, string $function): array
    {
        $shapes = self::shapes($value, 'one');
        $srid = self::number($value, 0);
        if ($srid === self::LATITUDE_FIRST) {
            throw new QueryException(strtolower($function) . '(' . self::kind($value) . ') has not been implemented for geographic spatial reference systems.', '22S00', 3618);
        }
        if (!in_array($srid, self::CARTESIAN, true)) {
            throw self::unsupported("$function() in the reference system $srid");
        }

        return $shapes;
    }

    private static function centroid(string $value): ?string
    {
        $shapes = self::planarShapes($value, 'ST_Centroid');
        if ($shapes === []) {
            return null;
        }
        // Only the highest dimension contributes. Translate polygons to their first vertex to avoid cancellation.
        $dimensions = array_column($shapes, 0);
        $dimension = max($dimensions);
        $first = $shapes[array_search($dimension, $dimensions, true)][1][0][0];
        [$x0, $y0] = $dimension === 2 ? $first : [0.0, 0.0];
        $x = $y = $total = 0.0;
        foreach ($shapes as [$kind, $lines]) {
            if ($kind !== $dimension) {
                continue;
            }
            if ($kind === 0) {
                $x += $lines[0][0][0];
                $y += $lines[0][0][1];
                ++$total;
                continue;
            }
            foreach ($lines as $line) {
                // MySQL visits the exterior counterclockwise and the holes clockwise.
                if ($kind === 2) {
                    $line = array_reverse($line);
                }
                $a = $line[0][0] - $x0;
                $b = $line[0][1] - $y0;
                for ($i = 1, $n = count($line); $i < $n; ++$i) {
                    $c = $line[$i][0] - $x0;
                    $d = $line[$i][1] - $y0;
                    $weight = $kind === 1 ? sqrt(($c - $a) ** 2 + ($d - $b) ** 2) : $a * $d - $b * $c;
                    $x += $weight * ($a + $c);
                    $y += $weight * ($b + $d);
                    $total += $weight;
                    [$a, $b] = [$c, $d];
                }
            }
        }
        if ($dimension === 2 && $total === 0.0) {
            throw self::invalid();
        }
        // Average the points, segment midpoints or triangle centroids by count, length or signed area.
        $divisor = $total * ($dimension + 1);
        $point = self::same($total, 0.0) ? $first : [$x0 + $x / $divisor, $y0 + $y / $divisor];
        if (!self::finite($point)) {
            throw self::invalid();
        }

        return substr($value, 0, 4) . self::binary(['POINT', [$point]]);
    }

    private static function convexHull(string $value): ?string
    {
        $shapes = self::planarShapes($value, 'ST_ConvexHull');
        if ($shapes === []) {
            return null;
        }
        // A hole cannot extend the hull. The first line holds every other shape's vertices too.
        $points = array_merge(...array_column(array_column($shapes, 1), 0));
        sort($points);
        $hull = $points[0] === end($points) ? [$points[0]]
            : array_merge(self::halfHull($points), self::halfHull(array_reverse($points)));
        if (count($hull) < 3 && in_array(2, array_column($shapes, 0), true)) {
            throw self::invalid();
        }
        $geometry = match (count($hull)) {
            1 => ['POINT', $hull],
            2 => ['LINESTRING', $hull],
            default => ['POLYGON', [[...$hull, $hull[0]]]],
        };

        return substr($value, 0, 4) . self::binary($geometry);
    }

    /** Andrew's monotone chain. The last point starts the other half. */
    private static function halfHull(array $points): array
    {
        $edge = [];
        foreach ($points as $point) {
            for ($n = count($edge); $n > 1 && self::side($edge[$n - 2], $edge[$n - 1], $point) <= 0; --$n) {
                array_pop($edge);
            }
            $edge[] = $point;
        }
        array_pop($edge);

        return $edge;
    }

    private static function envelope(string $value): string
    {
        $shapes = self::planarShapes($value, 'ST_Envelope');
        if ($shapes === []) {
            return substr($value, 0, 4) . self::binary(['GEOMETRYCOLLECTION', []]);
        }
        [$x, $y, $right, $top] = self::bounds($shapes);
        $box = match (true) {
            $x === $right && $y === $top => ['POINT', [[$x, $y]]],
            $x === $right || $y === $top => ['LINESTRING', [[$x, $y], [$right, $top]]],
            default => ['POLYGON', [[[$x, $y], [$right, $y], [$right, $top], [$x, $top], [$x, $y]]]],
        };

        return substr($value, 0, 4) . self::binary($box);
    }

    private static function sharedSrid(string $function, string $one, string $other): int
    {
        [$srid, $otherSrid] = [self::number($one, 0), self::number($other, 0)];
        if ($srid !== $otherSrid) {
            throw new \PDOException(sprintf('Binary geometry function %s given two geometries of different srids: %d and %d, which should have been identical.', strtolower($function), $srid, $otherSrid));
        }

        return $srid;
    }

    private static function distance(?string $one, ?string $other, bool $sphere = false, ?float $radius = null): ?float
    {
        if ($one === null || $other === null) {
            return null;
        }
        [$a, $left] = self::raw($one);
        [$b, $right] = self::raw($other);
        if (!self::finite($left) || !self::finite($right)) {
            throw self::invalid();
        }
        $srid = self::sharedSrid($sphere ? 'ST_Distance_Sphere' : 'ST_Distance', $one, $other);
        $points = ['POINT', 'MULTIPOINT'];
        $onlyPoints = in_array($a, $points, true) && in_array($b, $points, true);
        $minimum = INF;
        if (!$sphere) {
            if ($left === [] || $right === []) {
                return null;
            }
            if (!$onlyPoints || !in_array($srid, self::CARTESIAN, true)) {
                throw self::unsupported("ST_Distance() of $a and $b in the reference system $srid");
            }
            foreach ($left as [$x, $y]) {
                foreach ($right as [$u, $v]) {
                    $minimum = min($minimum, ($x - $u) ** 2 + ($y - $v) ** 2);
                }
            }

            return is_finite($minimum) ? sqrt($minimum) : throw self::invalid();
        }

        // WGS 84 uses the mean radius (2a + b) / 3. In SRID 0 MySQL assumes a different sphere.
        $radius ??= $srid === self::LATITUDE_FIRST ? 6371008.7714150598 : 6370986.0;
        if ($radius <= 0) {
            throw new QueryException('Invalid radius provided to function st_distance_sphere: Radius must be greater than zero.', '22003', 3706);
        }
        if (!$onlyPoints || ($srid !== 0 && $srid !== self::LATITUDE_FIRST)) {
            [$system, $code] = match ($srid) {
                0 => ['Cartesian', 3704],
                self::LATITUDE_FIRST => ['geographic', 3618],
                3857 => ['projected', 3705],
                default => throw self::unsupported("ST_Distance_Sphere() in the reference system $srid"),
            };
            throw new QueryException(sprintf('st_distance_sphere(%s, %s) has not been implemented for %s spatial reference systems.', self::kind($one), self::kind($other), $system), '22S00', $code);
        }
        $left = self::radians($left, $srid);
        $right = self::radians($right, $srid);
        foreach ($left as [$x, $y, $cosY]) {
            foreach ($right as [$u, $v, $cosV]) {
                $minimum = min($minimum, sin(($y - $v) / 2) ** 2 + $cosY * $cosV * sin(($x - $u) / 2) ** 2);
            }
        }
        // Rounding at opposite ends of the sphere can put the haversine just above one.
        $distance = $radius * (2 * asin(min(1.0, sqrt($minimum))));

        return is_finite($distance) ? $distance : throw new QueryException('Overflow error: INFINITY in function st_distance_sphere.', 'HY000', 3049);
    }

    /** @return list<array{float, float, float}> Longitude, latitude and cosine of the latitude. */
    private static function radians(array $points, int $srid): array
    {
        if ($srid === self::LATITUDE_FIRST) {
            self::geographic($points, 'st_distance_sphere');
        }
        $degree = $srid === 0 ? M_PI / 180 : self::DEGREE;
        $result = [];
        foreach ($points as [$x, $y]) {
            if ($srid === 0 && ($x <= -180 || $x > 180)) {
                throw self::outOfRange('st_distance_sphere', true, $x);
            }
            if ($srid === 0 && abs($y) > 90) {
                throw self::outOfRange('st_distance_sphere', false, $y);
            }
            $result[] = [$x * $degree, $y * $degree, cos($y * $degree)];
        }

        return $result;
    }

    private static function relation(string $function, ?string $one, ?string $other): ?int
    {
        if ($one === null || $other === null) {
            return null;
        }
        [$shapes, $otherShapes] = [self::shapes($one, 'one'), self::shapes($other, 'other')];
        $srid = self::sharedSrid($function, $one, $other);
        if ($srid !== self::LATITUDE_FIRST && !in_array($srid, self::CARTESIAN, true)) {
            throw self::unsupported("$function() in the reference system $srid");
        }
        if ($shapes === [] || $otherShapes === []) {
            return null;
        }
        if (str_starts_with($function, 'MBR')) {
            $a = $srid === self::LATITUDE_FIRST ? self::geographicBounds($shapes, $function) : self::bounds($shapes);
            $b = $srid === self::LATITUDE_FIRST ? self::geographicBounds($otherShapes, $function) : self::bounds($otherShapes);
            if ($function === 'MBRIntersects' || $function === 'MBRDisjoint') {
                $meet = $a[0] <= $b[2] && $a[1] <= $b[3] && $b[0] <= $a[2] && $b[1] <= $a[3];

                return (int) ($function === 'MBRIntersects' ? $meet : !$meet);
            }
            if ($function === 'MBRWithin') {
                [$a, $b] = [$b, $a];
            }
            // The interiors must meet. A point on the edge is outside, and a point contains itself.
            foreach ([0, 1] as $i) {
                if ($a[$i] === $a[$i + 2] && $b[$i] === $b[$i + 2] && self::same($a[$i], $b[$i])) {
                    continue;
                }
                if ($a[$i] > $b[$i] || $a[$i + 2] < $b[$i + 2] || $b[$i] === $a[$i + 2] || $b[$i + 2] === $a[$i]) {
                    return 0;
                }
            }

            return 1;
        }
        if ($srid === self::LATITUDE_FIRST) {
            $polygonFirst = $shapes[0][0] === 2;
            if ($polygonFirst || $otherShapes[0][0] === 2) {
                $where = $polygonFirst ? self::geographicLocation($shapes, $otherShapes, $function) : self::geographicLocation($otherShapes, $shapes, $function);

                return (int) match ($function) {
                    'ST_Contains' => $polygonFirst && $where === 1,
                    'ST_Within' => !$polygonFirst && $where === 1,
                    'ST_Intersects' => $where >= 0,
                    default => $where < 0,
                };
            }
            $same = self::samePoint(self::geographicPoint($shapes, $function), self::geographicPoint($otherShapes, $function));

            return (int) ($function === 'ST_Disjoint' ? !$same : $same);
        }
        if ($function === 'ST_Contains' || $function === 'ST_Within') {
            return (int) ($function === 'ST_Contains' ? self::contains($shapes, $otherShapes) : self::contains($otherShapes, $shapes));
        }
        foreach ($shapes as $shape) {
            foreach ($otherShapes as $otherShape) {
                // Unlike MBRIntersects, Boost compares the coordinates with a tolerance.
                [$a, $b] = [$shape[2], $otherShape[2]];
                if (self::apart($a[2], $b[0]) || self::apart($b[2], $a[0])) {
                    continue;
                }
                if (self::meet($shape, $otherShape)) {
                    return (int) ($function === 'ST_Intersects');
                }
            }
        }

        return (int) ($function === 'ST_Disjoint');
    }

    /** @return array{float, float} MySQL compares geographic coordinates in radians. */
    private static function geographicPoint(array $shapes, string $function): array
    {
        if (count($shapes) !== 1 || $shapes[0][0] !== 0) {
            throw self::unsupported("$function() in the reference system " . self::LATITUDE_FIRST);
        }
        $point = $shapes[0][1][0][0];
        self::geographic($point, strtolower($function));

        return [$point[0] * self::DEGREE, $point[1] * self::DEGREE];
    }

    private static function geographicLocation(array $polygon, array $point, string $function): int
    {
        // A search tests the same polygon against every row.
        static $previous = null;
        static $radians = [];
        if ($polygon !== $previous) {
            [[, $rings, [$west, $south, $east, $north]]] = $polygon;
            if (count($polygon) !== 1 || $east - $west >= 180 || $south <= -90 || $north >= 90) {
                throw self::unsupported("$function() in the reference system " . self::LATITUDE_FIRST);
            }
            self::geographic($rings, strtolower($function));
            array_walk_recursive($rings, static function (float &$number): void {
                $number *= self::DEGREE;
            });
            $radians = $rings;
            $previous = $polygon;
        }

        return self::inside(self::geographicPoint($point, $function), $radians, true);
    }

    /** The meridians bound the longitude. The geodesic between equal latitudes bends towards the pole. */
    private static function geographicBounds(array $shapes, string $function): array
    {
        if ($shapes[0][0] === 0) {
            [$x, $y] = self::geographicPoint($shapes, $function);

            return [$x, $y, $x, $y];
        }
        [[$dimension, $parts, [$west, $south, $east, $north]]] = $shapes;
        if (count($shapes) !== 1 || $dimension !== 2 || count($parts) !== 1 || !self::rectangle($parts[0])
            || $east - $west >= 180 || $east === $west || $south === $north || $south <= -90 || $north >= 90) {
            throw self::unsupported("$function() in the reference system " . self::LATITUDE_FIRST);
        }
        self::geographic($parts, strtolower($function));
        $span = ($east - $west) * self::DEGREE;
        $south *= self::DEGREE;
        $north *= self::DEGREE;

        return [$west * self::DEGREE, $south < 0 ? -self::vertexLatitude(-$south, $span) : $south,
            $east * self::DEGREE, $north > 0 ? self::vertexLatitude($north, $span) : $north];
    }

    private static function rectangle(array $ring): bool
    {
        if (count($ring) !== 5) {
            return false;
        }
        [$a, $b, $c, $d] = $ring;
        if ($a[0] === $b[0]) {
            [$b, $d] = [$d, $b];
        }

        return $a[1] === $b[1] && $b[0] === $c[0] && $c[1] === $d[1] && $d[0] === $a[0];
    }

    /** Andoyer's azimuth to first order in the flattening of WGS 84. Angles are in radians. */
    private static function azimuth(float $from, float $to, float $longitude): float
    {
        $cos = cos($from);
        $sin = sin($from);
        $cosTo = cos($to);
        $sinTo = sin($to);
        $delta = cos($longitude);
        $north = $cos * $sinTo - $sin * $cosTo * $delta;
        $east = $cosTo * sin($longitude);
        $angle = atan2($east, $north);
        $length = hypot($east, $north);
        if ($length === 0.0) {
            return $angle;
        }
        $arc = atan2($length, $sin * $sinTo + $cos * $cosTo * $delta);
        $back = ($cosTo * $sin - $sinTo * $cos * $delta) / $length;

        return $angle + self::FLATTENING * $cos * sin($angle) * ($cos * cos($angle) - $cosTo * $back * ($arc / $length));
    }

    /** Clairaut's relation at the vertex of a geodesic between equal latitudes. */
    private static function vertexLatitude(float $latitude, float $span): float
    {
        $azimuth = self::azimuth($latitude, $latitude, $span);
        $ratio = 1 - self::FLATTENING;
        $vertex = sin($azimuth) * cos(atan($ratio * tan($latitude)));

        return max($latitude, atan2(sqrt(1 - $vertex * $vertex), $ratio * $vertex));
    }

    /** All of the inner geometry must be covered, and some of its interior must be inside. */
    private static function contains(array $outer, array $inner): bool
    {
        if (count($outer) !== 1) {
            throw self::unsupported('Containment by more than one geometry');
        }
        [$dimension, $parts] = $outer[0];
        $line = $parts[0];
        $highest = max(array_column($inner, 0));
        if ($highest > $dimension) {
            return false;
        }
        if ($highest > 0) {
            // In a convex polygon the whole segment between any two covered vertices is covered.
            if ($dimension !== 2 || count($parts) !== 1) {
                throw self::unsupported('Containment of lines and polygons outside a convex polygon');
            }
            // walked() makes the outer ring clockwise. Check the first corner too.
            for ($i = 1; $i < count($line); ++$i) {
                if ($line[$i - 1] === $line[$i] || self::side($line[$i - 1], $line[$i], $line[$i + 1] ?? $line[1]) > 0) {
                    throw self::unsupported('Containment of lines and polygons in a concave polygon or a ring with repeated vertices');
                }
            }
        }
        $inside = false;
        foreach ($inner as [$kind, $lines]) {
            foreach ($lines[0] as $i => $point) {
                if ($dimension === 0) {
                    $where = self::samePoint($line[0], $point) ? 1 : -1;
                } elseif ($dimension === 1) {
                    if (self::around($point, $line) !== 0) {
                        return false;
                    }
                    $last = $line[count($line) - 1];
                    $where = !self::samePoint($line[0], $last) && (self::samePoint($point, $line[0]) || self::samePoint($point, $last)) ? 0 : 1;
                } else {
                    $where = self::inside($point, $parts);
                }
                if ($where < 0) {
                    return false;
                }
                $inside = $inside || $where === 1 || $kind === 2;
                if (!$inside && $kind === 1 && $i > 0) {
                    // A chord can join two boundary points without lying on the boundary.
                    [$x, $y] = $lines[0][$i - 1];
                    $inside = self::inside([($x + $point[0]) / 2, ($y + $point[1]) / 2], $parts) === 1;
                }
            }
        }

        return $inside;
    }

    /**
     * The points, lines and polygons of a stored value, each as its dimension, its lines of points and its bounds.
     *
     * The last value of each argument is kept: one of the two is the same in every row of a search.
     *
     * @return list<array{int, list<list<array{float, float}>>, array{float, float, float, float}}>
     */
    private static function shapes(string $value, string $argument): array
    {
        static $values = [];
        static $shapes = [];
        if (($values[$argument] ?? null) !== $value) {
            $geometry = self::raw($value);
            if (!self::finite($geometry)) {
                throw self::invalid();
            }
            $shapes[$argument] = self::simple($geometry);
            $values[$argument] = $value;
        }

        return $shapes[$argument];
    }

    /** @param array{string, array} $geometry */
    private static function simple(array $geometry): array
    {
        [$kind, $parts] = $geometry;

        return match ($kind) {
            'POINT' => [self::shape(0, [$parts])],
            'LINESTRING' => [self::shape(1, [$parts])],
            'POLYGON' => [self::shape(2, $parts)],
            'MULTIPOINT' => array_map(static fn (array $point): array => self::shape(0, [[$point]]), $parts),
            'MULTILINESTRING' => array_map(static fn (array $line): array => self::shape(1, [$line]), $parts),
            'MULTIPOLYGON' => array_map(static fn (array $rings): array => self::shape(2, $rings), $parts),
            default => array_merge(...array_map(self::simple(...), $parts)),
        };
    }

    /**
     * @param list<list<array{float, float}>> $lines
     *
     * @return array{int, list<list<array{float, float}>>, array{float, float, float, float}}
     */
    private static function shape(int $dimension, array $lines): array
    {
        if ($dimension === 0) {
            [$x, $y] = $lines[0][0];

            return [0, $lines, [$x, $y, $x, $y]];
        }
        foreach ($lines as $line) {
            // MySQL does not compare a line of one point, nor a ring of three.
            if (count($line) < 2 * $dimension) {
                throw self::invalid();
            }
        }
        $points = array_merge(...$lines);
        $xs = array_column($points, 0);
        $ys = array_column($points, 1);

        return [$dimension, $dimension === 2 ? self::walked($lines) : $lines, [min($xs), min($ys), max($xs), max($ys)]];
    }

    /** Whether a number is under another one, and not the same one for Boost. */
    private static function apart(float $high, float $low): bool
    {
        return $high < $low && !self::same($high, $low);
    }

    /**
     * The rings of a polygon in the direction in which Boost walks them: the outer one to the right, a hole to the left.
     *
     * MySQL first turns round a ring that goes the other way, and tells Boost that its rings go to the left, which
     * Boost then reads from the end.
     *
     * @param list<list<array{float, float}>> $rings
     *
     * @return list<list<array{float, float}>>
     */
    private static function walked(array $rings): array
    {
        foreach ($rings as $hole => $ring) {
            // Bytes can leave a ring open, which a text cannot: MySQL compares it as if its last side were there.
            if ($ring[0] !== end($ring)) {
                $ring[] = $ring[0];
            }
            $area = self::area($ring);
            $rings[$hole] = ($hole === 0 ? $area < 0 : $area > 0) ? $ring : array_reverse($ring);
        }

        return $rings;
    }

    /**
     * The area that Boost finds in a ring that MySQL gives it: more than nothing when the ring goes to the left.
     *
     * @param list<array{float, float}> $ring
     */
    private static function area(array $ring): float
    {
        $area = 0.0;
        for ($i = count($ring) - 1; $i > 0; --$i) {
            $area += ($ring[$i][0] + $ring[$i - 1][0]) * ($ring[$i][1] - $ring[$i - 1][1]);
        }

        return $area / 2;
    }

    /**
     * Consecutive groups of 16 segments share an endpoint. Keep the original indices for touches at a vertex.
     *
     * @param list<array{float, float}> $line
     *
     * @return list<array{int, int, float, float, float, float}>
     */
    private static function sections(array $line): array
    {
        $sections = [];
        for ($first = 1; $first < count($line); $first += 16) {
            $points = array_slice($line, $first - 1, 17);
            $x = array_column($points, 0);
            $y = array_column($points, 1);
            $sections[] = [$first, min($first + 16, count($line)), min($x), max($x), min($y), max($y)];
        }

        return $sections;
    }

    /**
     * Only sections whose bounding boxes overlap can have a crossing.
     *
     * @param list<array{float, float}> $line
     * @param list<array{float, float}> $other
     *
     * @return iterable<array{int, int, int, int}>
     */
    private static function candidates(array $line, array $other): iterable
    {
        $sections = self::sections($other);
        foreach (self::sections($line) as [$first, $end, $left, $right, $bottom, $top]) {
            foreach ($sections as [$start, $stop, $x1, $x2, $y1, $y2]) {
                if (self::apart($right, $x1) || self::apart($x2, $left) || self::apart($top, $y1) || self::apart($y2, $bottom)) {
                    continue;
                }
                yield [$first, $end, $start, $stop];
            }
        }
    }

    /**
     * Whether a point, a line or a polygon has a point in common with another one.
     *
     * @param array{int, list<list<array{float, float}>>, array{float, float, float, float}} $one
     * @param array{int, list<list<array{float, float}>>, array{float, float, float, float}} $other
     */
    private static function meet(array $one, array $other): bool
    {
        [[$dimension, $lines], [$otherDimension, $otherLines]] = $one[0] <= $other[0] ? [$one, $other] : [$other, $one];
        if ($otherDimension === 0) {
            return self::samePoint($lines[0][0], $otherLines[0][0]);
        }
        if ($dimension === 0 && $otherDimension === 1) {
            return self::around($lines[0][0], $otherLines[0]) === 0;
        }
        // A gap in y rules out segment crossings. The winding test below uses x and its own tolerance.
        $crossings = self::apart($one[2][3], $other[2][1]) || self::apart($other[2][3], $one[2][1]) ? [] : $lines;
        foreach ($crossings as $line) {
            foreach ($otherLines as $otherLine) {
                foreach (self::candidates($line, $otherLine) as [$first, $end, $otherFirst, $otherEnd]) {
                    for ($i = $first; $i < $end; ++$i) {
                        for ($j = $otherFirst; $j < $otherEnd; ++$j) {
                            $starts = self::cross($line[$i - 1], $line[$i], $otherLine[$j - 1], $otherLine[$j]);
                            // Boost leaves a touch where a segment starts to the segment before it, which ends there. Only
                            // the first segment of a line has none, and between two polygons every touch counts.
                            if ($starts !== null && ($dimension === 2 || !(($starts[0] && $i > 1) || ($starts[1] && ($j > 1 || $otherDimension === 2))))) {
                                return true;
                            }
                        }
                    }
                }
            }
        }
        // No line crosses another one: one of the two may be inside the other.
        foreach ([[$lines, $otherLines, $otherDimension], [$otherLines, $lines, $dimension]] as [$inner, $rings, $outer]) {
            foreach ($outer === 2 ? $inner : [] as $line) {
                if (self::inside($line[0], $rings) >= 0) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Where a point is for a polygon: 1 inside, 0 on its edge, -1 outside or in a hole.
     *
     * @param array{float, float}             $point
     * @param list<list<array{float, float}>> $rings
     */
    private static function inside(array $point, array $rings, bool $geographic = false): int
    {
        $where = self::around($point, $rings[0], $geographic);
        foreach (array_slice($rings, 1) as $hole) {
            $inHole = $where === 1 ? self::around($point, $hole, $geographic) : -1;
            if ($inHole !== -1) {
                return -$inHole;
            }
        }

        return $where;
    }

    /**
     * Where a point is for a line: 0 on it, and for a ring, 1 inside and -1 outside. The winding of Boost.
     *
     * @param array{float, float}       $point
     * @param list<array{float, float}> $line
     */
    private static function around(array $point, array $line, bool $geographic = false): int
    {
        $turns = 0;
        for ($i = 1; $i < count($line); ++$i) {
            [$from, $to] = [$line[$i - 1], $line[$i]];
            $atFrom = self::same($from[0], $point[0]);
            $atTo = self::same($to[0], $point[0]);
            if ($atFrom && $atTo) {
                // Straight above or below: the point is on the segment, or the segment does not count.
                if (min($from[1], $to[1]) <= $point[1] && $point[1] <= max($from[1], $to[1])) {
                    return 0;
                }
                continue;
            }
            // 2 when the segment passes over the point from left to right, 1 when it starts or ends over it, and their negatives.
            $count = ($atTo ? 0 : $to[0] <=> $point[0]) - ($atFrom ? 0 : $from[0] <=> $point[0]);
            if ($count === 0) {
                continue;
            }
            if (abs($count) === 2 && $geographic) {
                $edge = self::azimuth($from[1], $to[1], $to[0] - $from[0]);
                $bearing = self::azimuth($from[1], $point[1], $point[0] - $from[0]);
                $side = self::same($edge, $bearing) ? 0 : $edge <=> $bearing;
            } elseif (abs($count) === 2) {
                $side = self::side($from, $to, $point);
            } else {
                $end = $atFrom ? $from : $to;
                $side = self::same($point[1], $end[1]) ? 0 : ($point[1] <=> $end[1]) * $count;
            }
            if ($side === 0) {
                return 0;
            }
            // Boost adds only the segments that have the point on one side. In a ring, which passes over it as often to
            // the right as to the left, the ones of both sides add up to twice that.
            $turns += $side * abs($count);
        }

        return $turns === 0 ? -1 : 1;
    }

    /**
     * How two segments meet, like Boost tells it: not at all, which is null, or in a point in which the first one
     * starts, the second one starts, or both. Any other way of meeting is neither.
     *
     * @param array{float, float} $p1
     * @param array{float, float} $p2
     * @param array{float, float} $q1
     * @param array{float, float} $q2
     *
     * @return array{bool, bool}|null
     */
    private static function cross(array $p1, array $p2, array $q1, array $q2): ?array
    {
        $pIsPoint = self::samePoint($p1, $p2);
        $qIsPoint = self::samePoint($q1, $q2);
        if ($pIsPoint && $qIsPoint) {
            return self::samePoint($p1, $q2) ? self::MEET : null;
        }
        foreach ([0, 1] as $axis) {
            [$lowP, $highP, $lowQ, $highQ] = [min($p1[$axis], $p2[$axis]), max($p1[$axis], $p2[$axis]), min($q1[$axis], $q2[$axis]), max($q1[$axis], $q2[$axis])];
            if (self::apart($highP, $lowQ) || self::apart($highQ, $lowP)) {
                return null;
            }
        }
        $sides = [self::side($q1, $q2, $p1), self::side($q1, $q2, $p2), self::side($p1, $p2, $q1), self::side($p1, $p2, $q2)];
        if ($sides[0] * $sides[1] === 1 || $sides[2] * $sides[3] === 1) {
            // Both ends of one are on the same side of the other.
            return null;
        }
        [$dxP, $dyP, $dxQ, $dyQ] = [$p2[0] - $p1[0], $p2[1] - $p1[1], $q2[0] - $q1[0], $q2[1] - $q1[1]];
        if ($sides !== [0, 0, 0, 0] && abs($dxP * $dyQ - $dyP * $dxQ) > PHP_FLOAT_EPSILON * max(1.0, abs($dxP), abs($dyP), abs($dxQ), abs($dyQ))) {
            // They cross, or an end of one is on the other: the one whose start it is says so, unless both end there.
            return $sides[1] === 0 && $sides[3] === 0 ? self::MEET : [$sides[0] === 0, $sides[2] === 0];
        }
        // On one line, or as good as parallel: they meet when they overlap along the axis in which they are longer.
        [$minX, $minY] = [min(abs($dxP), abs($dxQ)), min(abs($dyP), abs($dyQ))];
        $axis = match (true) {
            $pIsPoint => abs($dxQ) >= abs($dyQ) ? 0 : 1,
            $qIsPoint => abs($dxP) >= abs($dyP) ? 0 : 1,
            // One goes straight up and the other one straight across.
            $minX === 0.0 && $minY === 0.0 => null,
            default => $minX >= $minY ? 0 : 1,
        };
        if ($axis === null) {
            return [true, true];
        }
        if ($pIsPoint || $qIsPoint) {
            [$at, $from, $to] = $pIsPoint ? [$p1[$axis], $q1[$axis], $q2[$axis]] : [$q1[$axis], $p1[$axis], $p2[$axis]];

            return min($from, $to) <= $at && $at <= max($from, $to) ? self::MEET : null;
        }
        $ends = [self::along($p1[$axis], $q1[$axis], $q2[$axis]), self::along($p2[$axis], $q1[$axis], $q2[$axis]), self::along($q1[$axis], $p1[$axis], $p2[$axis]), self::along($q2[$axis], $p1[$axis], $p2[$axis])];

        // A touch is one end of each on an end of the other, and its other end off it. The one whose second end is off starts there.
        return $ends[0] + $ends[1] === 1 && $ends[2] + $ends[3] === 1 ? [$ends[1] === 0, $ends[3] === 0] : self::MEET;
    }

    /** Where a number is for two others: 1 on one of them, 2 between them and 0 off them. */
    private static function along(float $at, float $from, float $to): int
    {
        if (self::same($at, $from) || self::same($at, $to)) {
            return 1;
        }

        return ($at <=> $from) === ($at <=> $to) ? 0 : 2;
    }

    /**
     * On which side of the way from a point to another a third point is: 1 on the left, -1 on the right, and 0 on it.
     *
     * @param array{float, float} $from
     * @param array{float, float} $to
     * @param array{float, float} $point
     */
    private static function side(array $from, array $to, array $point): int
    {
        if (self::samePoint($from, $to) || self::samePoint($from, $point) || self::samePoint($to, $point)) {
            return 0;
        }
        // Boost starts from the first of the three in order, so that the rounding does not depend on which one comes first.
        [$from, $to, $point] = match (true) {
            self::before($point, $from) && self::before($point, $to) => [$point, $from, $to],
            !self::before($point, $from) && self::before($from, $to) => [$from, $to, $point],
            default => [$to, $point, $from],
        };
        [$dx, $dy, $px, $py] = [$to[0] - $from[0], $to[1] - $from[1], $point[0] - $from[0], $point[1] - $from[1]];
        $area = $dx * $py - $dy * $px;

        return abs($area) <= PHP_FLOAT_EPSILON * max(1.0, abs($dx), abs($dy), abs($px), abs($py)) ? 0 : $area <=> 0.0;
    }

    /**
     * Whether a point comes before another one, from left to right and then from bottom to top.
     *
     * @param array{float, float} $one
     * @param array{float, float} $other
     */
    private static function before(array $one, array $other): bool
    {
        return self::same($one[0], $other[0]) ? $one[1] < $other[1] && !self::same($one[1], $other[1]) : $one[0] < $other[0];
    }

    /**
     * @param array{float, float} $one
     * @param array{float, float} $other
     */
    private static function samePoint(array $one, array $other): bool
    {
        return self::same($one[0], $other[0]) && self::same($one[1], $other[1]);
    }

    /** Whether two numbers are the same one for Boost: no further apart than the last bit of the larger one, or of 1. */
    private static function same(float $one, float $other): bool
    {
        return abs($one - $other) <= PHP_FLOAT_EPSILON * max(1.0, abs($one), abs($other));
    }

    /** MySQL checks the syntax and duplicate keys before it interprets the options. */
    private static function longitudeFirst(string $options, string $name): bool
    {
        $options = strtolower(trim($options));
        if ($options === '') {
            return false;
        }
        if (str_contains(',=', $options[0])) {
            throw new QueryException("The options argument in function $name starts with the invalid character '{$options[0]}'.", '22023', 3561);
        }
        if (str_contains(',=', $options[-1])) {
            throw new QueryException("The options argument in function $name ends with the invalid character '{$options[-1]}'.", '22023', 3562);
        }
        if (preg_match('~([,=])\s*\1~', $options, $match) === 1) {
            throw new QueryException("The options argument in function $name contains the invalid character sequence '{$match[1]}{$match[1]}'.", '22023', 3563);
        }
        $values = [];
        foreach (explode(',', $options) as $pair) {
            $pair = trim($pair);
            if (str_starts_with($pair, '=')) {
                throw new QueryException("The options argument in function $name starts with the invalid character '='.", '22023', 3561);
            }
            if (substr_count($pair, '=') !== 1 || str_ends_with($pair, '=')) {
                throw new QueryException("The string '$pair' is not a valid key = value pair in function $name.", '22023', 3560);
            }
            [$key, $value] = array_map('trim', explode('=', $pair));
            if (isset($values[$key])) {
                // MySQL 8.4 spells it "funtion" in error 3564.
                throw new QueryException("Duplicate option key '$key' in funtion '$name'.", '22023', 3564);
            }
            $values[$key] = $value;
        }
        ksort($values);
        foreach ($values as $key => $value) {
            if ($key !== 'axis-order') {
                throw new QueryException("Invalid option key '$key' in function $name.", '22023', 3558);
            }
            if (!in_array($value, ['lat-long', 'long-lat', 'srid-defined'], true)) {
                throw new QueryException("Invalid value '$value' for option 'axis-order' in function '$name'.", '22023', 3559);
            }
        }

        return $values['axis-order'] === 'long-lat';
    }

    /** What is stored for a geometry in WKT. */
    private static function fromText(string $name, ?string $kind, ?string $text, string $quoted, ?string $options): ?string
    {
        if ($text === null || ($srid = self::srid($quoted, $name)) === null || $options === null) {
            return null;
        }
        $longitudeFirst = $options !== '' && self::longitudeFirst($options, $name);
        $at = 0;
        $geometry = self::read($text, $at);
        if (trim(substr($text, $at)) !== '') {
            throw self::invalid();
        }

        // The collection constructors also accept all three multi-geometries without wrapping them.
        if ($kind !== null && $geometry[0] !== $kind && !($kind === 'GEOMETRYCOLLECTION' && str_starts_with($geometry[0], 'MULTI'))) {
            throw self::unexpected($name, 'WKT', $geometry[0]);
        }
        if ($srid === self::LATITUDE_FIRST) {
            if (!$longitudeFirst) {
                $geometry = self::swapped($geometry);
            }
            self::geographic($geometry, $name);
        }

        return pack('V', $srid) . self::binary($geometry);
    }

    /** @return array{string, array} The kind, and its points, or the geometries that it has. */
    private static function read(string $text, int &$at): array
    {
        if (preg_match('~\G\s*GEOMETRYCOLLECTION(?:\s+EMPTY|\s*\(\s*\))~i', $text, $match, 0, $at) === 1) {
            $at += strlen($match[0]);

            return ['GEOMETRYCOLLECTION', []];
        }
        if (preg_match('~\G\s*(' . implode('|', array_keys(self::KINDS)) . ')\s*(?=\()~i', $text, $match, 0, $at) !== 1) {
            throw self::invalid();
        }
        $at += strlen($match[0]);
        $kind = strtoupper($match[1]);

        return [$kind, match ($kind) {
            'POINT' => self::list($text, $at, self::point(...), 1, 1),
            'LINESTRING' => self::list($text, $at, self::point(...), 2),
            'POLYGON' => self::list($text, $at, self::ring(...)),
            // Each point may have parentheses of its own, or not.
            'MULTIPOINT' => self::list($text, $at, static fn (string $text, int &$at): array => preg_match('~\G\s*\(~', $text, $open, 0, $at) === 1
                ? self::list($text, $at, self::point(...), 1, 1)[0] : self::point($text, $at)),
            'MULTILINESTRING' => self::list($text, $at, static fn (string $text, int &$at): array => self::list($text, $at, self::point(...), 2)),
            'MULTIPOLYGON' => self::list($text, $at, static fn (string $text, int &$at): array => self::list($text, $at, self::ring(...))),
            default => self::list($text, $at, self::read(...)),
        }];
    }

    /**
     * What there is between two parentheses, with commas.
     *
     * @param callable(string, int): array $item
     */
    private static function list(string $text, int &$at, callable $item, int $least = 1, int $most = PHP_INT_MAX): array
    {
        $list = [];
        $sign = '(';
        do {
            if (preg_match('~\G\s*' . preg_quote($sign, '~') . '~', $text, $match, 0, $at) !== 1) {
                throw self::invalid();
            }
            $at += strlen($match[0]);
            $list[] = $item($text, $at);
            $sign = ',';
        } while (preg_match('~\G\s*,~', $text, $match, 0, $at) === 1);
        if (count($list) < $least || count($list) > $most || preg_match('~\G\s*\)~', $text, $match, 0, $at) !== 1) {
            throw self::invalid();
        }
        $at += strlen($match[0]);

        return $list;
    }

    /** @return array{float, float} */
    private static function point(string $text, int &$at): array
    {
        if (preg_match('~\G\s*(' . self::NUMBER . ')\s+(' . self::NUMBER . ')~', $text, $match, 0, $at) !== 1) {
            throw self::invalid();
        }
        $at += strlen($match[0]);

        [, $x, $y] = $match;
        $point = [(float) $x, (float) $y];

        // A number too large for a double is no number for MySQL.
        return self::finite($point) ? $point : throw self::invalid();
    }

    /** A line that ends where it starts. */
    private static function ring(string $text, int &$at): array
    {
        $ring = self::list($text, $at, self::point(...), 4);

        return $ring[0] === $ring[count($ring) - 1] ? $ring : throw self::invalid();
    }

    /** @param array{string, array} $geometry */
    private static function write(array $geometry): string
    {
        [$kind, $parts] = $geometry;
        $point = static fn (array $point): string => self::coordinate($point[0]) . ' ' . self::coordinate($point[1]);
        $line = static fn (array $line): string => '(' . implode(',', array_map($point, $line)) . ')';

        return $parts === [] ? $kind . ' EMPTY' : $kind . '(' . implode(',', array_map(match ($kind) {
            'POINT', 'LINESTRING' => $point,
            'MULTIPOINT' => static fn (array $one): string => $line([$one]),
            'POLYGON', 'MULTILINESTRING' => $line,
            'MULTIPOLYGON' => static fn (array $polygon): string => '(' . implode(',', array_map($line, $polygon)) . ')',
            default => self::write(...),
        }, $parts)) . ')';
    }

    /**
     * A coordinate like MySQL writes it: the fewest digits that give the number back, and an exponent when the
     * number is under 1e-15, is a whole number of 1e15 or more, or would take more than 25 characters without one.
     */
    private static function coordinate(float $number): string
    {
        // As in Numbers::text(), independent of PHP's precision and serialize_precision.
        $text = sprintf('%.*H', -1, $number);
        if (!str_contains($text, 'E') && (abs($number) < 1e15 || str_contains($text, '.'))) {
            return $text;
        }
        $sign = $number < 0 ? '-' : '';
        [$mantissa, $power] = explode('E', ltrim($text, '-')) + [1 => 0];
        $digits = rtrim(str_replace('.', '', $mantissa), '0');
        $exponent = strcspn($mantissa, '.') - 1 + (int) $power;
        // MySQL expands a small number when the sign, "0.", leading zeros and digits fit in 25 characters.
        if ($exponent < 0 && $exponent >= -15 && strlen($sign . $digits) + 1 - $exponent <= 25) {
            return $sign . '0.' . str_repeat('0', -1 - $exponent) . $digits;
        }

        return $sign . $digits[0] . rtrim('.' . substr($digits, 1), '.') . 'e' . $exponent;
    }

    /** @param array{string, array} $geometry */
    private static function binary(array $geometry): string
    {
        [$kind, $parts] = $geometry;
        [$number, $inside] = self::KINDS[$kind];
        $point = static fn (array $point): string => pack('e2', ...$point);
        $line = static fn (array $line): string => pack('V', count($line)) . implode('', array_map($point, $line));

        return "\1" . pack('V', $number) . match (true) {
            $kind === 'POINT' => $point($parts[0]),
            $kind === 'LINESTRING' => $line($parts),
            $kind === 'POLYGON' => pack('V', count($parts)) . implode('', array_map($line, $parts)),
            $inside === 'POINT' => pack('V', count($parts)) . implode('', array_map(static fn (array $one): string => self::binary(['POINT', [$one]]), $parts)),
            $inside !== null => pack('V', count($parts)) . implode('', array_map(static fn (array $one): string => self::binary([$inside, $one]), $parts)),
            default => pack('V', count($parts)) . implode('', array_map(self::binary(...), $parts)),
        };
    }

    private static function export(?string $value, ?string $options, string $format): ?string
    {
        if ($value === null) {
            return null;
        }
        $geometry = self::raw($value);
        if ($options === null) {
            return null;
        }
        $swap = ($options === '' || !self::longitudeFirst($options, $format)) && self::number($value, 0) === self::LATITUDE_FIRST;
        if ($format === 'st_aswkb') {
            // The validated bytes already contain WKB in longitude-first order after the SRID.
            return $swap ? self::binary(self::swapped($geometry)) : substr($value, 4);
        }

        return self::finite($geometry) ? self::write($swap ? self::swapped($geometry) : $geometry) : null;
    }

    private static function kind(string $value): string
    {
        [$kind] = self::stored($value);

        return $kind === 'GEOMETRYCOLLECTION' ? 'GEOMCOLLECTION' : $kind;
    }

    private static function unexpected(string $name, string $expected, string $kind): QueryException
    {
        $type = $kind === 'GEOMETRYCOLLECTION' ? 'GEOMCOLLECTION' : $kind;

        return new QueryException("$expected value is a geometry of unexpected type $type in $name.", '22S01', 3516);
    }

    /** @return array{float, float} */
    private static function coordinates(string $value, string $name): array
    {
        [$kind, $parts] = self::stored($value);

        if ($kind !== 'POINT') {
            throw self::unexpected($name, 'POINT', $kind);
        }

        return self::finite($parts) ? $parts[0] : throw self::invalid();
    }

    private static function geoJson(?string $value, string $digits = '2147483647', string $options = '0'): ?string
    {
        $precision = self::jsonOption($digits, 'max decimal digits', 2147483647);
        if ($precision === null || ($flags = self::jsonOption($options, 'options', 7)) === null || $value === null) {
            return null;
        }
        // GeoJSON always has longitude first, also when the WKT of the SRS starts with latitude.
        return self::jsonGeometry(self::raw($value), 10.0 ** $precision, $flags, self::number($value, 0));
    }

    /** Calls passes the optional arguments through SQLite's quote() to retain the type and all integer bits. */
    private static function jsonOption(string $value, string $name, int $max): ?int
    {
        if (is_numeric($value) && strpbrk($value, '.eE') !== false) {
            throw new QueryException("Incorrect type for argument $name in function st_asgeojson.", 'HY000', 3064);
        }
        $number = Functions::signed($value);
        if ($number === null) {
            return null;
        }
        if ($number < 0 || $number > $max) {
            throw new QueryException("Incorrect $name value: '$number' for function st_asgeojson", 'HY000', 1411);
        }

        return (int) $number;
    }

    /** @param array{string, array} $geometry */
    private static function jsonGeometry(array $geometry, float $factor, int $flags, int $srid = 0): string
    {
        [$kind, $parts] = $geometry;
        $fields = [];
        if ($srid && ($flags & 6)) {
            $crs = ($flags & 4) ? 'urn:ogc:def:crs:EPSG::' : 'EPSG:';
            $fields[] = '"crs": {"type": "name", "properties": {"name": "' . $crs . $srid . '"}}';
        }
        if (($flags & 1) && ($shapes = self::simple($geometry)) !== []) {
            $fields[] = '"bbox": ' . self::jsonCoordinates(self::bounds($shapes), $factor);
        }
        $fields[] = '"type": "' . self::KINDS[$kind][2] . '"';
        $fields[] = $kind === 'GEOMETRYCOLLECTION'
            ? '"geometries": [' . implode(', ', array_map(static fn (array $part): string => self::jsonGeometry($part, $factor, $flags), $parts)) . ']'
            : '"coordinates": ' . self::jsonCoordinates($kind === 'POINT' ? $parts[0] : $parts, $factor);

        return '{' . implode(', ', $fields) . '}';
    }

    private static function jsonCoordinates(array $parts, float $factor): string
    {
        $values = [];
        foreach ($parts as $number) {
            if (is_array($number)) {
                $values[] = self::jsonCoordinates($number, $factor);
                continue;
            }
            if (!is_finite($number)) {
                throw self::invalid();
            }
            // Round the scaled binary value to even, keeping negative zero on all supported PHP versions.
            if (is_finite($number * $factor)) {
                $number = (float) sprintf('%.0F', $number * $factor) / $factor;
            }
            $text = self::coordinate($number);
            $values[] = strpbrk($text, '.e') === false ? $text . '.0' : $text;
        }

        return '[' . implode(', ', $values) . ']';
    }

    /** Whether every coordinate is a finite number: MySQL has no text for another one, and does not compute with it. */
    private static function finite(array $geometry): bool
    {
        foreach ($geometry as $part) {
            if (is_array($part) ? !self::finite($part) : is_float($part) && !is_finite($part)) {
                return false;
            }
        }

        return true;
    }

    /** @return array{string, array} The geometry in a stored value, like read() gives it. */
    private static function stored(string $value): array
    {
        $geometry = self::raw($value);

        return self::number($value, 0) === self::LATITUDE_FIRST ? self::swapped($geometry) : $geometry;
    }

    /** @return array{string, array} The geometry in a stored value, with the coordinates in the order of its bytes. */
    private static function raw(string $value): array
    {
        $at = 4;
        $geometry = self::parse($value, $at);

        return $at === strlen($value) ? $geometry : throw self::invalid();
    }

    /** @return array{string, array} */
    private static function parse(string $value, int &$at): array
    {
        $kind = array_keys(self::KINDS)[self::number($value, $at + 1) - 1] ?? null;
        if ($kind === null || $value[$at] !== "\1") {
            throw self::invalid();
        }
        $at += 5;
        $point = static function () use ($value, &$at): array {
            if ($at + 16 > strlen($value)) {
                throw self::invalid();
            }
            $numbers = unpack('e2', $value, $at);
            $at += 16;

            return array_values($numbers);
        };
        if ($kind === 'POINT') {
            return [$kind, [$point()]];
        }
        $list = static function (callable $item, bool $orNone = false) use ($value, &$at): array {
            $list = [];
            for ($left = self::number($value, $at), $at += 4; $left > 0; --$left) {
                if ($at >= strlen($value)) {
                    throw self::invalid();
                }
                $list[] = $item();
            }

            // Only a collection may have nothing in it.
            return $list === [] && !$orNone ? throw self::invalid() : $list;
        };
        // A member of a multi-geometry is of its kind, and a collection takes any.
        $inside = static function () use ($value, &$at, $kind): array {
            $member = self::parse($value, $at);

            return $kind === 'GEOMETRYCOLLECTION' || 'MULTI' . $member[0] === $kind ? $member : throw self::invalid();
        };

        return [$kind, match ($kind) {
            'LINESTRING' => $list($point),
            'POLYGON' => $list(static fn (): array => $list($point)),
            'MULTIPOINT' => $list(static fn (): array => $inside()[1][0]),
            'MULTILINESTRING', 'MULTIPOLYGON' => $list(static fn (): array => $inside()[1]),
            default => $list($inside, true),
        }];
    }

    /** The number in four bytes of a stored value. */
    private static function number(string $value, int $at): int
    {
        return strlen($value) >= $at + 4 ? unpack('V', $value, $at)[1] : throw self::invalid();
    }

    /** The same geometry, or a part of one, with the two coordinates of each point in the other order. */
    private static function swapped(array $part): array
    {
        return is_float($part[0] ?? null) ? [$part[1], $part[0]] : array_map(static fn (mixed $inside): mixed => is_array($inside) ? self::swapped($inside) : $inside, $part);
    }

    /** What the PDO of SQLite throws, because it may come in the middle of the rows. */
    private static function invalid(): \PDOException
    {
        return new \PDOException('Invalid GIS data provided to function.');
    }

    /** For what MySQL computes and this does not. */
    private static function unsupported(string $what): \PDOException
    {
        return new \PDOException("This version of MySQL on SQLite doesn't yet support '$what'");
    }
}
