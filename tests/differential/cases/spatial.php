<?php

declare(strict_types=1);

/**
 * The spatial statements of Omeka S and of its modules Mapping, DataTypeGeometry and Cartography, and what stands
 * around them: the polygon that a server builds for the buffer of a point, what touches it, and what is refused.
 *
 * MySQL builds that polygon with 32 corners and MariaDB with 126, MySQL takes two numbers that differ in their last
 * bit for the same one and MariaDB does not, and only MySQL tells two reference systems apart. Where they do not
 * agree the engine gives the answer of MySQL, and both are in answers/.
 */
$features = 'CREATE TABLE mapping_feature (id INT UNSIGNED AUTO_INCREMENT NOT NULL, item_id INT NOT NULL, media_id INT DEFAULT NULL, `label` VARCHAR(255) DEFAULT NULL,'
    . " geography GEOMETRY NOT NULL COMMENT '(DC2Type:geography)', INDEX IDX_34879C46126F525E (item_id), INDEX IDX_34879C46EA9FDD75 (media_id), PRIMARY KEY(id))"
    . ' DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB';
// As the module inserts a feature.
$feature = static fn (int $item, string $label, string $wkt): array => ['INSERT INTO mapping_feature (`label`, geography, item_id, media_id) VALUES (?, ST_GeomFromText(?), ?, NULL)', [$label, $wkt, $item]];
// What buildGeographicLocationQuery() gives for a list of features and for a list of items.
$near = 'SELECT m0_.id AS id_0, m0_.`label` AS label_1, ST_AsBinary(m0_.geography) AS geography_2, m0_.item_id AS item_id_3, m0_.media_id AS media_id_4 FROM mapping_feature m0_'
    . ' WHERE ST_Intersects(ST_Buffer(ST_GeomFromText(?), ?), m0_.geography) = 1 GROUP BY m0_.id ORDER BY m0_.id ASC LIMIT 100';
$ids = 'SELECT m0_.id AS id_0 FROM mapping_feature m0_ WHERE ST_Intersects(ST_Buffer(ST_GeomFromText(?), ?), m0_.geography) = 1 GROUP BY m0_.id ORDER BY m0_.id ASC LIMIT 100';
$items = 'SELECT r0_.id AS id_0, r0_.title AS title_1 FROM item i1_ INNER JOIN resource r0_ ON i1_.id = r0_.id INNER JOIN mapping_feature m2_ ON (m2_.item_id = r0_.id)'
    . ' WHERE ST_Intersects(ST_Buffer(ST_GeomFromText(?), ?), m2_.geography) = 1 GROUP BY r0_.id ORDER BY r0_.id ASC, r0_.id ASC LIMIT 100';
// What copyCoordinates() asks before it adds a marker to an item.
$copied = 'SELECT m0_.id AS id_0, m0_.`label` AS label_1, ST_AsBinary(m0_.geography) AS geography_2, m0_.item_id AS item_id_3, m0_.media_id AS media_id_4 FROM mapping_feature m0_'
    . " WHERE m0_.item_id = ? AND ST_GeometryType(m0_.geography) = 'POINT' AND ST_Intersects(ST_Buffer(ST_GeomFromText(?), 0.00001), m0_.geography) = 1 LIMIT 1";
$marker = 'INSERT INTO mapping_feature (`label`, geography, item_id, media_id) VALUES (NULL, ST_GeomFromText(?), ?, NULL)';

$unit = "ST_Buffer(ST_GeomFromText('POINT(0 0)'), 1)";
$meets = static fn (string $wkt, string $name): string => "ST_Intersects($unit, ST_GeomFromText('$wkt')) AS $name";
// Two geometries in a row, asked in both orders.
$pairs = static fn (array $pairs): array => [
    'CREATE TABLE pairs (id INT AUTO_INCREMENT PRIMARY KEY, a GEOMETRY NOT NULL, b GEOMETRY NOT NULL)',
    ...array_map(static fn (array $pair): array => ['INSERT INTO pairs (a, b) VALUES (ST_GeomFromText(?), ST_GeomFromText(?))', $pair], $pairs),
    'SELECT id, ST_Intersects(a, b) AS a_b, ST_Intersects(b, a) AS b_a FROM pairs ORDER BY id',
];
$square = 'POLYGON((0 0,4 0,4 4,0 4,0 0))';
$holed = 'POLYGON((0 0,10 0,10 10,0 10,0 0),(4 4,6 4,6 6,4 6,4 4))';
$slab = 'POLYGON((1 1,1 2,4 2,4 1,1 1))';

$geographies = 'CREATE TABLE `data_type_geography` (`id` INT AUTO_INCREMENT NOT NULL, `resource_id` INT NOT NULL, `property_id` INT NOT NULL,'
    . " `value` GEOMETRY NOT NULL COMMENT '(DC2Type:geography)', INDEX IDX_9107FC8E89329D25 (`resource_id`), INDEX IDX_9107FC8E549213EC (`property_id`), SPATIAL INDEX idx_value (`value`), PRIMARY KEY(`id`))"
    . ' DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB';
$geography = static fn (int $resource, string $wkt): array => ['INSERT INTO data_type_geography (value, resource_id, property_id) VALUES (ST_GeomFromText(?), ?, ?)', [$wkt, $resource, 40]];
// What fixSridInDatabase() runs after a resource is saved.
$fixed = static fn (int $resource): array => ['UPDATE `data_type_geography` SET `value` = ST_SRID(`value`, 4326) WHERE `resource_id` = ? AND ST_SRID(`value`) != 4326', [$resource]];
$found = static fn (string $table, string $where): string => "SELECT d2_.resource_id AS id_0 FROM $table d2_ WHERE $where GROUP BY d2_.resource_id ORDER BY d2_.resource_id ASC LIMIT 100";
$text = static fn (string $point): string => "ST_AsText(ST_GeomFromText('POINT($point)'))";
// The bytes of a geometry without a reference system: its kind, and what comes after it.
$member = static fn (int $kind, string $rest): string => "\1" . pack('V', $kind) . $rest;
$bytes = static fn (int $kind, string $rest): string => "x'" . strtoupper(bin2hex(pack('V', 0) . $member($kind, $rest))) . "'";
$count = static fn (int $count): string => pack('V', $count);
$xy = static fn (float ...$numbers): string => pack('e*', ...$numbers);

return [
    'Mapping searches a radius over features of every kind' => [
        'origin' => 'Omeka S 4.3.0 with Mapping 2.4.2, MappingFeatureAdapter::buildGeographicLocationQuery(), with the radius in degrees as a text, as Doctrine binds it. The centre is a captured answer of the geocoder: Santa Cruz de Tenerife, 28.4671780 -16.2507843',
        'steps' => [
            $features,
            'CREATE TABLE resource (id INT AUTO_INCREMENT NOT NULL, title LONGTEXT DEFAULT NULL, PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB',
            'CREATE TABLE item (id INT NOT NULL, PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB',
            "INSERT INTO resource (title) VALUES ('Santa Cruz'), ('La Laguna'), ('Madrid'), ('Reykjavik'), ('Not on the map'), ('Las Palmas'), ('El Hierro'), ('Lanzarote and Fuerteventura'), ('La Gomera')",
            'INSERT INTO item (id) VALUES (1), (2), (3), (4), (5), (6), (7), (8), (9)',
            $feature(1, 'Santa Cruz point', 'POINT(-16.2518 28.4636)'),
            $feature(2, 'La Laguna point', 'POINT(-16.3159 28.4874)'),
            $feature(2, 'La Laguna line', 'LINESTRING(-16.32 28.48,-16.3 28.5)'),
            $feature(2, 'North Tenerife area', 'POLYGON((-16.4 28.4,-16.2 28.4,-16.2 28.6,-16.4 28.6,-16.4 28.4))'),
            $feature(3, 'Madrid, moved', 'POINT(-3.7 40.42)'),
            $feature(4, 'Reykjavik point', 'POINT(-21.9426 64.1466)'),
            $feature(6, 'Marker from the form', 'POINT(-15.4134 28.0997)'),
            // A polygon with a hole, the three kinds of many geometries, a collection, and the first point again.
            $feature(7, 'An island with a lake', 'POLYGON((-18 27.5,-17.5 27.5,-17.5 28,-18 28,-18 27.5),(-17.9 27.6,-17.6 27.6,-17.6 27.9,-17.9 27.9,-17.9 27.6))'),
            $feature(8, 'Two towns', 'MULTIPOINT(-13.55 28.96,-13.86 28.5)'),
            $feature(8, 'Two roads', 'MULTILINESTRING((-13.6 29,-13.5 29.1),(-14 28.3,-13.9 28.4))'),
            $feature(8, 'Two islands', 'MULTIPOLYGON(((-14.5 28,-13.8 28,-13.8 28.8,-14.5 28.8,-14.5 28)),((-13.9 28.9,-13.4 28.9,-13.4 29.3,-13.9 29.3,-13.9 28.9)))'),
            $feature(9, 'A town and its road', 'GEOMETRYCOLLECTION(POINT(-17.1 28.1),LINESTRING(-17.3 28,-17.2 28.2))'),
            $feature(1, 'Santa Cruz point again', 'POINT(-16.2518 28.4636)'),
            // 20 km, 2 km and 3 miles around Santa Cruz, and 50 km around Reykjavik.
            [$near, ['POINT(-16.2507843 28.4671780)', '0.17966305541376168']],
            [$near, ['POINT(-16.2507843 28.4671780)', '0.017966305541376168']],
            [$near, ['POINT(-16.2507843 28.4671780)', '0.043370949198522926']],
            [$near, ['POINT(-21.9422367 64.1459810)', '0.44915763853440416']],
            [$items, ['POINT(-16.2507843 28.4671780)', '0.17966305541376168']],
            [$items, ['POINT(-16.2507843 28.4671780)', '0.017966305541376168']],
            // In the lake: the island is not there, and it is from where the radius reaches the shore.
            [$ids, ['POINT(-17.75 27.75)', '0.05']],
            [$ids, ['POINT(-17.75 27.75)', '0.2']],
            // The second town, the second road and the second island, each on its own, and the road of a collection.
            [$ids, ['POINT(-13.86 28.5)', '0.0001']],
            [$ids, ['POINT(-13.95 28.35)', '0.001']],
            [$ids, ['POINT(-13.5 29.2)', '0.01']],
            [$ids, ['POINT(-17.25 28.1)', '0.01']],
            // Nothing near, everything near, and a radius of nothing, which leaves the point.
            [$ids, ['POINT(10 10)', '0.44915763853440416']],
            [$ids, ['POINT(0 0)', '1000']],
            [$ids, ['POINT(-16.2518 28.4636)', '0']],
            [$ids, ['POINT(-16.2518 28.4636)', '']],
            'SELECT COUNT(*) FROM mapping_feature',
        ],
    ],
    'Mapping copies the coordinates of two items, twice' => [
        'origin' => 'Omeka S 4.3.0 with Mapping 2.4.2, Module::copyCoordinates(), for an item and for a batch of items: it looks for a point within 0.00001 degrees, adds the marker that it did not find, and finds it the second time',
        'steps' => [
            $features,
            $feature(5, 'A polygon of the item', 'POLYGON((-16.3 28.4,-16.2 28.4,-16.2 28.5,-16.3 28.5,-16.3 28.4))'),
            [$copied, [5, 'POINT(-16.2518 28.4636)']],
            [$marker, ['POINT(-16.2518 28.4636)', 5]],
            [$copied, [5, 'POINT(-16.2518 28.4636)']],
            [$copied, [6, 'POINT(-16.2518 28.4636)']],
            [$marker, ['POINT(-16.2518 28.4636)', 6]],
            [$copied, [5, 'POINT(-16.2518 28.4636)']],
            [$copied, [6, 'POINT(-16.2518 28.4636)']],
            // Half a metre away it is the same place, and two metres away it is not.
            [$copied, [5, 'POINT(-16.251805 28.4636)']],
            [$copied, [5, 'POINT(-16.25182 28.4636)']],
            [$copied, [5, 'POINT(-16.2518 28.46362)']],
            // Coordinates south of the equator and east of Greenwich, and the same ones in the other order.
            [$copied, [7, 'POINT(151.2093 -33.8688)']],
            [$marker, ['POINT(151.2093 -33.8688)', 7]],
            [$copied, [7, 'POINT(151.2093 -33.8688)']],
            [$copied, [7, 'POINT(-33.8688 151.2093)']],
            'SELECT id, item_id, ST_AsText(geography), ST_SRID(geography) FROM mapping_feature ORDER BY id',
        ],
    ],
    'the polygon around a point has 32 corners in MySQL' => [
        'origin' => 'Omeka S 4.3.0 with Mapping 2.4.2: what ST_Buffer() gives to ST_Intersects() in its searches. A feature between two corners of the polygon is within the radius and is not found',
        'gaps' => ['servers-disagree'],
        'steps' => [
            "SELECT ST_AsText($unit) AS corners",
            "SELECT HEX(ST_AsBinary(ST_Buffer(ST_GeomFromText('POINT(-16.2507843 28.4671780)'), '0.17966305541376168'))) AS bytes",
            "SELECT ST_GeometryType($unit) AS kind, ST_NumPoints(ST_ExteriorRing($unit)) AS points, ST_SRID($unit) AS srid, LENGTH($unit) AS bytes",
            // On a corner, and next to the edge between the first two corners: inside it, and outside it but inside the circle.
            'SELECT ' . $meets('POINT(1 0)', 'first_corner') . ', ' . $meets('POINT(0.7071067811865499 0.7071067811865451)', 'fifth_corner') . ', ' . $meets('POINT(-1 7.657137397853899e-16)', 'left_corner') . ', '
                . $meets('POINT(0.9903 0.0976)', 'inside_the_edge') . ', ' . $meets('POINT(0.9905 0.0976)', 'outside_the_edge') . ', ' . $meets('POINT(0.9912 0.0976)', 'in_the_circle') . ', ' . $meets('POINT(1.001 0)', 'outside'),
            'SELECT ' . $meets('LINESTRING(2 0,0.9903 0.0976)', 'line_inside') . ', ' . $meets('LINESTRING(2 0,0.9912 0.0976)', 'line_in_the_circle') . ', ' . $meets('LINESTRING(0.9912 0.0976,0.9912 -0.0976)', 'line_across') . ', '
                . $meets('POLYGON((0.9903 0.0976,2 0,2 1,0.9903 0.0976))', 'polygon_inside') . ', ' . $meets('POLYGON((0.9912 0.0976,2 0,2 1,0.9912 0.0976))', 'polygon_in_the_circle') . ', '
                . $meets('POLYGON((-5 -5,5 -5,5 5,-5 5,-5 -5),(-2 -2,2 -2,2 2,-2 2,-2 -2))', 'in_a_hole'),
            "SELECT ST_Intersects($unit, ST_Buffer(ST_GeomFromText('POINT(2 0)'), 1)) AS touching, ST_Intersects($unit, ST_Buffer(ST_GeomFromText('POINT(1.4 1.4)'), 1)) AS over_the_corners,"
                . " ST_Intersects($unit, ST_Buffer(ST_GeomFromText('POINT(1.5 1.5)'), 1)) AS apart",
        ],
    ],
    'the radius of a buffer' => [
        'origin' => 'Omeka S 4.3.0 with Mapping 2.4.2: the radius is what the visitor wrote, divided by the length of a degree',
        'gaps' => ['servers-disagree'],
        'steps' => [
            ["SELECT ST_Buffer(ST_GeomFromText(?), ?) = ST_Buffer(ST_GeomFromText('POINT(1 2)'), 0.5) AS as_a_text, ST_NumPoints(ST_ExteriorRing(ST_Buffer(ST_GeomFromText(?), ?))) AS points", ['POINT(1 2)', '0.5', 'POINT(1 2)', '1e2']],
            ['SELECT ST_AsText(ST_Buffer(ST_GeomFromText(?), ?)) AS no_number, ST_AsText(ST_Buffer(ST_GeomFromText(?), ?)) AS nothing', ['POINT(1 2)', 'abc', 'POINT(1 2)', '']],
            "SELECT ST_AsText(ST_Buffer(ST_GeomFromText('POINT(1 2)'), 0)) AS zero, ST_AsText(ST_Buffer(ST_GeomFromText('LINESTRING(0 0,1 1)'), 0)) AS zero_of_a_line",
            "SELECT ST_AsText(ST_Buffer(ST_GeomFromText('POINT(1 2)'), 1e-11)) AS as_good_as_zero",
            "SELECT ST_AsText(ST_Buffer(ST_GeomFromText('POINT(1 2)'), -1e-11)) AS as_good_as_zero",
            // A circle that is too small has no area for MySQL, which has nothing to give then.
            "SELECT ST_GeometryType(ST_Buffer(ST_GeomFromText('POINT(1 2)'), 1.1e-11)) AS too_small",
            "SELECT ST_GeometryType(ST_Buffer(ST_GeomFromText('POINT(1 2)'), 8.434e-9)) AS too_small",
            "SELECT ST_GeometryType(ST_Buffer(ST_GeomFromText('POINT(1 2)'), 8.435e-9)) AS large_enough",
            // Two numbers next to each other: the area of the first polygon is the largest that Boost takes for none.
            ['SELECT ST_GeometryType(ST_Buffer(ST_GeomFromText(?), ?)) AS the_last_without_an_area', ['POINT(0 0)', '8.434168216620582e-9']],
            ['SELECT ST_GeometryType(ST_Buffer(ST_GeomFromText(?), ?)) AS the_first_with_an_area', ['POINT(0 0)', '8.434168216620583e-9']],
            "SELECT ST_GeometryType(ST_Buffer(ST_GeomFromText('POINT(100000000000 100000000000)'), 0.00001)) AS lost_in_the_rounding",
            // No number near the end of the doubles, here or in a coordinate: a server computes beyond them with it, and
            // MariaDB ends at the buffer of an infinite coordinate. What the engine does with them is in GeometryTest.
            "SELECT ST_GeometryType(ST_Buffer(ST_GeomFromText('POINT(1 2)'), 1e9)) AS large",
            "SELECT ST_Buffer(ST_GeomFromText('POINT(1 2)'), -1) AS negative",
            ['SELECT ST_Buffer(ST_GeomFromText(?), ?) AS negative', ['POINT(1 2)', '-0.5']],
            "SELECT ST_Buffer(ST_GeomFromText('POINT(1 2)'), NULL) AS no_radius, ST_Buffer(NULL, 1) AS no_point",
            "SELECT ST_Buffer(ST_GeomFromText('POINT(1 2)')) AS one_argument",
            "SELECT ST_Buffer(x'00', 1) AS no_geometry",
        ],
    ],
    'a table with no features, and a column with nothing' => [
        'origin' => 'Shared: a site before its first marker, and a geometry column that takes NULL',
        'steps' => [
            $features,
            [$near, ['POINT(-16.2507843 28.4671780)', '0.17966305541376168']],
            [$copied, [5, 'POINT(-16.2518 28.4636)']],
            'CREATE TABLE places (id INT PRIMARY KEY, g GEOMETRY)',
            ['SELECT id FROM places WHERE ST_Intersects(ST_Buffer(ST_GeomFromText(?), ?), g) = 1 ORDER BY id', ['POINT(0 0)', '1']],
            "INSERT INTO places VALUES (1, ST_GeomFromText('POINT(0.5 0.5)')), (2, NULL), (3, ST_GeomFromText('POINT(5 5)')), (4, ST_GeomFromText('GEOMETRYCOLLECTION EMPTY')), (5, ST_GeomFromText('POLYGON((0.5 0,3 0,3 1,0.5 1,0.5 0))'))",
            ['SELECT id FROM places WHERE ST_Intersects(ST_Buffer(ST_GeomFromText(?), ?), g) = 1 ORDER BY id', ['POINT(0 0)', '1']],
            ['SELECT id, ST_Intersects(ST_Buffer(ST_GeomFromText(?), ?), g) AS meets, ST_Intersects(g, g) AS itself FROM places ORDER BY id', ['POINT(0 0)', '1']],
            "SELECT ST_Intersects(NULL, ST_GeomFromText('POINT(1 1)')) AS first, ST_Intersects(ST_GeomFromText('POINT(1 1)'), NULL) AS second, ST_Intersects(NULL, NULL) AS both_of_them",
            'SELECT a.id AS a, b.id AS b FROM places a JOIN places b ON ST_Intersects(a.g, b.g) = 1 AND a.id < b.id ORDER BY a.id, b.id',
            'SELECT id, ST_GeometryType(g) AS kind, ST_NumPoints(ST_ExteriorRing(g)) AS points FROM places WHERE id <> 4 ORDER BY id',
            // The same search over a column with a spatial index, which the servers want NOT NULL.
            'CREATE TABLE indexed (id INT PRIMARY KEY, g GEOMETRY NOT NULL, SPATIAL INDEX around_g (g))',
            "INSERT INTO indexed VALUES (1, ST_GeomFromText('POINT(0.5 0.5)')), (3, ST_GeomFromText('POINT(5 5)')), (5, ST_GeomFromText('POLYGON((0.5 0,3 0,3 1,0.5 1,0.5 0))'))",
            ['SELECT id FROM indexed WHERE ST_Intersects(ST_Buffer(ST_GeomFromText(?), ?), g) = 1 ORDER BY id', ['POINT(0 0)', '1']],
            ['SELECT id FROM indexed WHERE ST_Intersects(ST_Buffer(ST_GeomFromText(?), ?), g) = 1 ORDER BY id', ['POINT(5 5.5)', '0.6']],
        ],
    ],
    'points, lines and polygons that meet, touch or miss' => [
        'origin' => 'Shared: the kinds of features that Mapping draws, each with the others, and many of them in one geometry',
        'steps' => $pairs([
            ['POINT(1 2)', 'POINT(1 2)'], ['POINT(1 2)', 'POINT(2 1)'],
            ['POINT(1 1)', 'LINESTRING(0 0,2 2)'], ['POINT(2 2)', 'LINESTRING(0 0,2 2)'], ['POINT(3 3)', 'LINESTRING(0 0,2 2)'], ['POINT(1 2)', 'LINESTRING(0 0,2 2)'], ['POINT(2 2)', 'LINESTRING(0 0,2 2,4 0)'],
            ['POINT(2 2)', $holed], ['POINT(5 5)', $holed], ['POINT(4 5)', $holed], ['POINT(4 4)', $holed], ['POINT(0 5)', $holed], ['POINT(10 10)', $holed], ['POINT(11 5)', $holed], ['POINT(12 0)', $holed],
            ['LINESTRING(0 0,2 2)', 'LINESTRING(0 2,2 0)'], ['LINESTRING(0 0,2 0)', 'LINESTRING(0 1,2 1)'], ['LINESTRING(0 0,1 1)', 'LINESTRING(3 0,2 1)'], ['LINESTRING(0 0,2 0)', 'LINESTRING(1 5,1 0)'],
            ['LINESTRING(0 0,1 1)', 'LINESTRING(1 1,2 0)'], ['LINESTRING(0 0,2 0)', 'LINESTRING(1 0,3 0)'], ['LINESTRING(0 0,1 0)', 'LINESTRING(1 0,2 0)'], ['LINESTRING(0 0,1 0)', 'LINESTRING(2 0,3 0)'],
            ['LINESTRING(0 0,1 1,2 0)', 'LINESTRING(0 2,1 1,2 2)'], ['LINESTRING(9 9,8 8,0 0)', 'LINESTRING(9 0,0 2,2 0)'], ['LINESTRING(1 1,1 1)', 'LINESTRING(0 0,2 2)'], ['LINESTRING(1 1,1 1)', 'LINESTRING(0 1,2 3)'],
            ['LINESTRING(-1 2,2 2)', $square], ['LINESTRING(1 1,3 3)', $square], ['LINESTRING(5 5,6 6)', $square], ['LINESTRING(4 4,6 6)', $square], ['LINESTRING(3 5,5 3)', $square], ['LINESTRING(1 0,3 0)', $square],
            ['LINESTRING(4 2,6 2)', $square], ['LINESTRING(6 1,4 2,6 3)', $square], ['LINESTRING(4.5 4.5,5.5 5.5)', $holed], ['LINESTRING(5 5,7 7)', $holed], ['LINESTRING(5 5,6 5)', $holed], ['LINESTRING(-1 5,11 5)', $holed],
            [$square, 'POLYGON((2 2,6 2,6 6,2 6,2 2))'], [$square, 'POLYGON((5 5,6 5,6 6,5 6,5 5))'], [$square, 'POLYGON((1 1,2 1,2 2,1 2,1 1))'], [$holed, 'POLYGON((4.5 4.5,5.5 4.5,5.5 5.5,4.5 5.5,4.5 4.5))'],
            [$holed, 'POLYGON((3 3,7 3,7 7,3 7,3 3))'], [$holed, 'POLYGON((4 4,6 4,6 6,4 6,4 4))'], [$square, 'POLYGON((4 4,5 4,5 5,4 5,4 4))'], [$square, 'POLYGON((4 0,8 0,8 4,4 4,4 0))'], [$square, 'POLYGON((0 0,0 4,4 4,4 0,0 0))'],
            ['MULTIPOINT(0 0,5 5)', 'POINT(5 5)'], ['MULTIPOINT(0 0,5 5)', 'LINESTRING(4 7,7 4)'], ['MULTIPOINT(9 9,2 2)', $square], ['MULTILINESTRING((0 0,1 1),(5 5,6 6))', 'LINESTRING(5 6,6 5)'],
            ['MULTILINESTRING((0 0,1 1),(5 5,6 6))', 'LINESTRING(2 3,3 2)'], ['MULTIPOLYGON(((0 0,1 0,1 1,0 1,0 0)),((5 5,6 5,6 6,5 6,5 5)))', 'POINT(5.5 5.5)'], ['MULTIPOLYGON(((0 0,1 0,1 1,0 1,0 0)),((5 5,6 5,6 6,5 6,5 5)))', 'POINT(3 3)'],
            ['MULTIPOLYGON(((20 20,21 20,21 21,20 21,20 20)),((0 0,10 0,10 10,0 10,0 0),(4 4,6 4,6 6,4 6,4 4)))', 'LINESTRING(4.5 4.5,5.5 5.5)'],
            ['GEOMETRYCOLLECTION(POINT(9 9),LINESTRING(0 0,1 1))', 'POINT(0.5 0.5)'], ['GEOMETRYCOLLECTION(POINT(9 9),LINESTRING(0 0,1 1))', 'POINT(2 2)'], ['GEOMETRYCOLLECTION(POINT(1 1),POINT(3 3))', 'GEOMETRYCOLLECTION(LINESTRING(0 2,2 0))'],
            ['GEOMETRYCOLLECTION EMPTY', 'POINT(1 1)'], ['GEOMETRYCOLLECTION EMPTY', 'GEOMETRYCOLLECTION EMPTY'],
        ]),
    ],
    'two numbers that differ in their last bit are the same for MySQL' => [
        'origin' => 'Shared: coordinates that come from a computation, such as the ones of a geocoder. MySQL compares with the tolerance of Boost.Geometry and MariaDB exactly, and for MySQL a line that only ends within that tolerance of a corner does not meet it',
        'gaps' => ['servers-disagree'],
        'steps' => $pairs([
            ['POINT(1 1)', 'POINT(1.0000000000000002 1)'], ['POINT(1 1)', 'POINT(1.0000000000000004 1)'], ['POINT(100 100)', 'POINT(100.00000000000001 100)'], ['POINT(100 100)', 'POINT(100.00000000000003 100)'],
            ['POINT(0 0)', 'POINT(2.220446049250313e-16 0)'], ['POINT(0 0)', 'POINT(2.2204460492503136e-16 0)'],
            ['POINT(0.5 2.220446049250313e-16)', 'LINESTRING(0 0,1 0)'], ['POINT(0.5 2.2204460492503136e-16)', 'LINESTRING(0 0,1 0)'], ['POINT(1.0000000000000002 0)', 'LINESTRING(0 0,1 0)'], ['POINT(1.0000000000000004 0)', 'LINESTRING(0 0,1 0)'],
            ['POINT(1.0000000000000004 2)', $slab], ['LINESTRING(3.9999999999999996 3,1.0000000000000004 2)', $slab], ['LINESTRING(1.0000000000000004 2,3.9999999999999996 3)', $slab],
            ['LINESTRING(3.9999999999999996 3,1.0000000000000004 2)', 'POLYGON((1 1,4 1,4 2,1 2,1 1))'], ['LINESTRING(3.9999999999999996 3,1.0000000000000004 2)', 'LINESTRING(1 2,4 2)'],
            ['LINESTRING(3.9999999999999996 3,1.0000000000000004 2)', 'LINESTRING(1 1,1 2,4 2)'], ['LINESTRING(3.9999999999999996 3,1.0000000000000004 2)', 'LINESTRING(4 2,1 2,1 1)'],
            ['LINESTRING(1 2,1.0000000000000002 4)', 'LINESTRING(0 3,1 4.0000000000000018,2 0)'], ['LINESTRING(1 2,1.0000000000000002 4)', 'LINESTRING(1 4.0000000000000018,2 0)'],
        ]),
    ],
    'features and a place in two reference systems' => [
        'origin' => 'Omeka S 4.3.0 with Mapping 2.4.2, whose features have no reference system, next to DataTypeGeometry 3.4.10, whose geographies have the number 4326. MySQL refuses to compare the two, and it measures the ones of 4326 on the ellipsoid, which the engine does not do',
        'gaps' => ['spatial-functions', 'servers-disagree'],
        'steps' => [
            'CREATE TABLE places (id INT AUTO_INCREMENT PRIMARY KEY, g GEOMETRY NOT NULL)',
            ['INSERT INTO places (g) VALUES (ST_GeomFromText(?, 4326)), (ST_GeomFromText(?, 4326))', ['POINT(28.4636 -16.2518)', 'POINT(40.42 -3.7)']],
            'SELECT id, ST_SRID(g) AS srid, ST_AsText(g) AS latitude_first, ST_X(g) AS x, ST_Y(g) AS y FROM places ORDER BY id',
            // Features of 4326 and a buffer without a reference system.
            ['SELECT id FROM places WHERE ST_Intersects(ST_Buffer(ST_GeomFromText(?), ?), g) = 1 ORDER BY id', ['POINT(-16.2507843 28.4671780)', '0.17966305541376168']],
            ['SELECT id FROM places WHERE ST_Intersects(ST_GeomFromText(?), g) = 1 ORDER BY id', ['POINT(28.4636 -16.2518)']],
            "SELECT ST_Intersects(ST_GeomFromText('GEOMETRYCOLLECTION EMPTY'), ST_GeomFromText('POINT(1 1)', 4326)) AS nothing_and_a_point",
            // The reverse: a buffer of 4326, whose radius is in metres for MySQL, and features without a reference system.
            'CREATE TABLE plane (id INT AUTO_INCREMENT PRIMARY KEY, g GEOMETRY NOT NULL)',
            ['INSERT INTO plane (g) VALUES (ST_GeomFromText(?)), (ST_GeomFromText(?))', ['POINT(-16.2518 28.4636)', 'POINT(-3.7 40.42)']],
            ['SELECT id FROM plane WHERE ST_Intersects(ST_Buffer(ST_GeomFromText(?, 4326), ?), g) = 1 ORDER BY id', ['POINT(28.4671780 -16.2507843)', '20000']],
            // Both of 4326.
            ['SELECT id FROM places WHERE ST_Intersects(ST_Buffer(ST_GeomFromText(?, 4326), ?), g) = 1 ORDER BY id', ['POINT(28.4671780 -16.2507843)', '20000']],
            ['SELECT id FROM places WHERE ST_Intersects(ST_GeomFromText(?, 4326), g) = 1 ORDER BY id', ['POINT(28.4636 -16.2518)']],
            "SELECT ST_SRID(ST_Buffer(ST_GeomFromText('POINT(1 2)', 4326), 0)) AS srid, ST_AsText(ST_Buffer(ST_GeomFromText('POINT(1 2)', 4326), 0)) AS no_radius",
            // A place that is no geometry: the text of the visitor was cut.
            ['SELECT id FROM plane WHERE ST_Intersects(ST_Buffer(ST_GeomFromText(?), ?), g) = 1 ORDER BY id', ['POINT(-16.2518', '0.01']],
        ],
    ],
    'DataTypeGeometry gives its geographies the reference system 4326' => [
        'origin' => 'Omeka S 4.3.0 with DataTypeGeometry 3.4.10, Module::fixSridInDatabase(), after every resource that is saved, and for every annotation of Cartography 3.4.5. MariaDB has no ST_SRID() of two arguments: the module catches its error and the values keep the number 0',
        'gaps' => ['servers-disagree'],
        'steps' => [
            $geographies,
            $geography(1, 'POINT(-16.2518 28.4636)'),
            $geography(1, 'POLYGON((-16.4 28.4,-16.2 28.4,-16.2 28.6,-16.4 28.6,-16.4 28.4))'),
            $geography(2, 'LINESTRING(-16.32 28.48,-16.3 28.5)'),
            'SELECT ST_SRID(value), COUNT(*) FROM data_type_geography GROUP BY ST_SRID(value) ORDER BY 1',
            $fixed(1),
            'SELECT ST_SRID(value), COUNT(*) FROM data_type_geography GROUP BY ST_SRID(value) ORDER BY 1',
            // The second time there is nothing to change.
            $fixed(1),
            'SELECT id, ST_SRID(value) AS srid, ST_AsText(value) AS as_text, HEX(ST_AsBinary(value)) AS bytes FROM data_type_geography ORDER BY id',
            'SELECT ST_X(value) AS x, ST_Y(value) AS y FROM data_type_geography WHERE id = 1',
        ],
    ],
    'DataTypeGeometry gives the reference system 4326 to a geography that is not on the globe' => [
        'origin' => 'Omeka S 4.3.0 with DataTypeGeometry 3.4.10, Module::fixSridInDatabase(), over a value whose latitude is no latitude. MySQL refuses the whole UPDATE, and no row of it changes; MariaDB has no ST_SRID() of two arguments',
        'gaps' => ['servers-disagree'],
        'steps' => [
            $geographies,
            $geography(1, 'POINT(-16.2518 28.4636)'),
            $geography(1, 'POINT(100 200)'),
            $geography(2, 'POINT(180 90)'),
            $geography(3, 'LINESTRING(0 0,200 0)'),
            $fixed(1),
            $fixed(2),
            $fixed(3),
            'SELECT id, ST_SRID(value) AS srid, ST_AsText(value) AS as_text FROM data_type_geography ORDER BY id',
            // MySQL compares in radians: these are the last doubles that it takes, and the first that it does not.
            "SELECT HEX(ST_SRID(ST_GeomFromText('POINT(180.00000000000017 90.000000000000085)'), 4326)) AS the_last, HEX(ST_SRID(ST_GeomFromText('POINT(-180 -90)'), 4326)) AS the_west",
            "SELECT ST_SRID(ST_GeomFromText('POINT(180.0000000000002 0)'), 4326) AS east",
            "SELECT ST_SRID(ST_GeomFromText('POINT(-180.00000000000017 0)'), 4326) AS west",
            "SELECT ST_SRID(ST_GeomFromText('POINT(0 90.000000000000099)'), 4326) AS north",
            "SELECT ST_SRID(ST_GeomFromText('POINT(0 -90.000000000000099)'), 4326) AS south",
            "SELECT HEX(ST_SRID(ST_GeomFromText('POINT(100 200)'), 3857)) AS of_the_plane",
        ],
    ],
    'the reference system, the points of a line and the ring of a polygon' => [
        'origin' => 'Shared: what an application reads from a geometry, and ST_SRID() with a second argument, which only MySQL has',
        'gaps' => ['servers-disagree'],
        'steps' => [
            "SELECT ST_SRID(ST_GeomFromText('POINT(1 2)')) AS none, ST_SRID(ST_GeomFromText('POINT(1 2)', 4326)) AS wgs84, ST_SRID(ST_GeomFromText('POINT(1 2)', 3857)) + 1 AS a_number, ST_SRID(NULL) AS of_nothing",
            "SELECT ST_NumPoints(ST_GeomFromText('LINESTRING(0 0,1 1,2 2)')) AS of_a_line, ST_NumPoints(ST_GeomFromText('POINT(1 1)')) AS of_a_point, ST_NumPoints(ST_GeomFromText('POLYGON((0 0,1 0,1 1,0 0))')) AS of_a_polygon, ST_NumPoints(NULL) AS of_nothing",
            "SELECT ST_AsText(ST_ExteriorRing(ST_GeomFromText('$holed'))) AS ring, ST_ExteriorRing(ST_GeomFromText('LINESTRING(0 0,1 1)')) AS of_a_line, ST_ExteriorRing(NULL) AS of_nothing,"
                . " ST_SRID(ST_ExteriorRing(ST_GeomFromText('POLYGON((0 0,1 0,1 1,0 0))', 4326))) AS srid",
            "SELECT ST_NumPoints(x'00') AS no_geometry",
            "SELECT ST_ExteriorRing(x'00') AS no_geometry",
            "SELECT HEX(ST_SRID(ST_GeomFromText('POINT(1 2)'), 4326)) AS bytes, ST_SRID(ST_SRID(ST_GeomFromText('POINT(1 2)'), 3857)) AS srid, ST_AsText(ST_SRID(ST_GeomFromText('POINT(1 2)'), 4326)) AS latitude_first,"
                . " ST_SRID(ST_SRID(ST_GeomFromText('POINT(1 2)', 4326), 0)) AS taken_away",
            ['SELECT ST_SRID(ST_SRID(ST_GeomFromText(?), ?)) AS as_a_text, ST_SRID(ST_SRID(ST_GeomFromText(?), 4326.4)) AS rounded', ['POINT(1 2)', '4326', 'POINT(1 2)']],
            "SELECT ST_SRID(NULL, 4326) AS of_nothing, ST_SRID(ST_GeomFromText('POINT(1 2)'), NULL) AS to_nothing",
            "SELECT ST_SRID(ST_GeomFromText('POINT(1 2)'), -1) AS under_zero",
            "SELECT ST_SRID(ST_GeomFromText('POINT(1 2)'), 4294967296) AS too_large",
            'SELECT ST_SRID(NULL, -1) AS under_zero_of_nothing',
            "SELECT ST_SRID(x'00', 4326) AS no_geometry",
        ],
    ],
    'the numbers of a geometry as a text, and a collection with nothing in it' => [
        'origin' => 'Shared: what ST_AsText() gives to an application, such as the corners of a buffer next to an axis. MySQL writes a number in at most 25 characters, and MariaDB writes a small one in full',
        'gaps' => ['servers-disagree'],
        'steps' => [
            'SELECT ' . $text('1e-15 1e-16') . ' AS small, ' . $text('1.23456789e-15 1.234567891e-15') . ' AS smaller, ' . $text('-1.23456789e-15 -1.2345678e-15') . ' AS negative, ' . $text('1.2345678901234567e-8 1.2345678901234567e-7') . ' AS long_ones',
            'SELECT ' . $text('1e14 1e15') . ' AS large, ' . $text('999999999999999 1000000000000001') . ' AS larger, ' . $text('1234567890123456.7 -123456789012345.67') . ' AS with_decimals, ' . $text('1.5e100 -1.5e-300') . ' AS far',
            'SELECT ' . $text('0 -0') . ' AS zero, ' . $text('0.1 100') . ' AS plain, ' . $text('5e-324 1e100') . ' AS the_ends',
            "SELECT ST_AsText(ST_GeomFromText('GEOMETRYCOLLECTION EMPTY')) AS nothing_in_it, ST_AsText(ST_GeomFromText('GEOMETRYCOLLECTION()')) AS parentheses, ST_AsText(ST_GeomFromText(' geometrycollection  empty ')) AS small_letters,"
                . " HEX(ST_AsBinary(ST_GeomFromText('GEOMETRYCOLLECTION EMPTY'))) AS bytes, ST_SRID(ST_GeomFromText('GEOMETRYCOLLECTION EMPTY', 4326)) AS srid",
            "SELECT ST_GeometryType(ST_GeomFromText('GEOMETRYCOLLECTION EMPTY')) AS kind",
            "SELECT ST_AsText(ST_GeomFromText('GEOMETRYCOLLECTION(GEOMETRYCOLLECTION EMPTY,POINT(1 2))')) AS inside_another",
            "SELECT ST_Intersects(ST_GeomFromText('GEOMETRYCOLLECTION(GEOMETRYCOLLECTION(POINT(1 1)),POINT(3 3))'), ST_GeomFromText('LINESTRING(0 2,2 0)')) AS a_point_inside_another",
            "SELECT ST_GeomFromText('GEOMETRYCOLLECTIONEMPTY') AS no_space",
            "SELECT ST_GeomFromText('GEOMETRYCOLLECTION EMPTY x') AS something_after",
            "SELECT ST_GeomFromText('POINT EMPTY') AS a_point",
        ],
    ],
    'bytes with too few points are no geometry for MySQL' => [
        'origin' => 'Shared: a value that did not come from ST_GeomFromText(), such as one of a dump. MySQL refuses a list with nothing in it wherever it reads one, and a line of one point or a ring of three where it compares them',
        'gaps' => ['servers-disagree'],
        'steps' => [
            'SELECT ST_AsText(' . $bytes(2, $count(0)) . ') AS a_line_with_no_points',
            'SELECT ST_AsText(' . $bytes(3, $count(0)) . ') AS a_polygon_with_no_rings',
            'SELECT ST_AsText(' . $bytes(4, $count(0)) . ') AS no_points_in_many',
            'SELECT ST_Intersects(' . $bytes(2, $count(0)) . ", ST_GeomFromText('$square')) AS a_line_with_no_points",
            'SELECT ST_Intersects(' . $bytes(3, $count(1) . $count(0)) . ", ST_GeomFromText('POINT(1 1)')) AS a_ring_with_no_points",
            'SELECT ST_AsText(' . $bytes(3, $count(1) . $count(3) . $xy(0, 0, 1, 1, 0, 0)) . ') AS a_ring_of_three_points',
            'SELECT ST_Intersects(' . $bytes(3, $count(1) . $count(3) . $xy(0, 0, 1, 1, 0, 0)) . ", ST_GeomFromText('POINT(1 1)')) AS a_ring_of_three_points",
            'SELECT ST_Intersects(' . $bytes(2, $count(1) . $xy(1, 1)) . ", ST_GeomFromText('POINT(1 1)')) AS a_line_of_one_point",
            'SELECT ST_AsText(' . $bytes(3, $count(1) . $count(4) . $xy(0, 0, 4, 0, 4, 4, 0, 4)) . ') AS a_ring_left_open, ST_Intersects(' . $bytes(3, $count(1) . $count(4) . $xy(0, 0, 4, 0, 4, 4, 0, 4)) . ", ST_GeomFromText('POINT(1 1)')) AS meets",
            'SELECT ST_AsText(' . $bytes(7, $count(0)) . ') AS a_collection_with_nothing',
        ],
    ],
    'a ring that bytes leave open has its last side' => [
        'origin' => 'Shared: a value that did not come from ST_GeomFromText(), such as one of a dump. MySQL reads it as it is and compares it as if it were closed',
        'gaps' => ['servers-disagree'],
        'steps' => [
            'CREATE TABLE open_rings (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(20) NOT NULL, g GEOMETRY NOT NULL)',
            // Without the side on the left, with a slope for a last side, and with a hole without its left side.
            "INSERT INTO open_rings (name, g) VALUES ('square', " . $bytes(3, $count(1) . $count(4) . $xy(0, 0, 4, 0, 4, 4, 0, 4)) . "), ('slope', " . $bytes(3, $count(1) . $count(4) . $xy(0, 0, 4, 0, 4, 4, 2, 4))
                . "), ('hole', " . $bytes(3, $count(2) . $count(5) . $xy(0, 0, 10, 0, 10, 10, 0, 10, 0, 0) . $count(4) . $xy(4, 4, 6, 4, 6, 6, 4, 6)) . ')',
            'SELECT name, ST_AsText(g) AS as_text, ST_NumPoints(ST_ExteriorRing(g)) AS points FROM open_rings ORDER BY id',
            ...array_map(static fn (string $wkt): array => ['SELECT name, ST_Intersects(g, ST_GeomFromText(?)) AS a_b, ST_Intersects(ST_GeomFromText(?), g) AS b_a FROM open_rings ORDER BY id', [$wkt, $wkt]], [
                'LINESTRING(-1 2,1 2)', 'LINESTRING(-1 2,0 2)', 'POLYGON((-1 1,0.5 1,0.5 3,-1 3,-1 1))', 'POINT(0.5 3)', 'LINESTRING(0 2,2 2)', 'POINT(5 5)', 'LINESTRING(3.5 5,4.5 5)', 'LINESTRING(4.5 5,5.5 5)',
            ]),
        ],
    ],
    'a multi-geometry with a member of another kind' => [
        'origin' => 'Shared: a value that did not come from ST_GeomFromText(), such as one of a dump. MySQL refuses it wherever it reads it',
        'gaps' => ['servers-disagree'],
        'steps' => array_merge(...array_map(static fn (string $value, string $name): array => [
            "SELECT ST_Intersects($value, ST_GeomFromText('POINT(1 1)')) AS $name",
            "SELECT ST_GeometryType($value) AS $name",
            "SELECT ST_NumPoints($value) AS $name",
            "SELECT ST_SRID($value, 4326) AS $name",
            "SELECT ST_AsText($value) AS $name",
        ], [
            $bytes(4, $count(1) . $member(4, $count(1) . $member(1, $xy(1, 1)))),
            $bytes(4, $count(1) . $member(2, $count(2) . $xy(0, 0, 2, 2))),
            $bytes(4, $count(1) . $member(3, $count(1) . $count(4) . $xy(0, 0, 4, 0, 4, 4, 0, 0))),
            $bytes(6, $count(1) . $member(7, $count(1) . $member(1, $xy(1, 1)))),
            $bytes(6, $count(1) . $member(2, $count(2) . $xy(0, 0, 2, 2))),
        ], ['points_of_points', 'points_of_a_line', 'points_of_a_polygon', 'polygons_of_a_collection', 'polygons_of_a_line'])),
    ],
    'the searches of DataTypeGeometry are refused' => [
        'origin' => 'Omeka S 4.3.0 with DataTypeGeometry 3.4.10, QueryGeometryTrait and ConfigForm, reduced to the tables they read; Cartography 3.4.5 searches its annotations with the same ones. On MySQL the geographies are of 4326 by then and are read latitude first, so that what the module asks longitude first finds nothing, and on MariaDB it finds rows. The engine has none of these functions and says so',
        'gaps' => ['spatial-functions', 'servers-disagree'],
        'steps' => [
            $geographies,
            str_replace(['data_type_geography', '(DC2Type:geography)', 'IDX_9107FC8E'], ['data_type_geometry', '(DC2Type:geometry)', 'IDX_6D1F4C8E'], $geographies),
            $geography(1, 'POINT(-16.2518 28.4636)'),
            $fixed(1),
            $geography(2, 'POINT(-16.3159 28.4874)'),
            $fixed(2),
            $geography(3, 'POINT(-3.7038 40.4168)'),
            $fixed(3),
            "INSERT INTO data_type_geometry (resource_id, property_id, value) VALUES (4, 40, ST_GeomFromText('POINT(5 5)')), (5, 40, ST_GeomFromText('POINT(500 500)')), (6, 40, ST_GeomFromText('POINT(3 4)')),"
                . " (10, 40, ST_GeomFromText('POLYGON((1 1,9 1,9 9,1 9,1 1))'))",
            // 20 km around a point, the box of a map and an area, for geographies.
            [$found('data_type_geography', 'ST_Distance_Sphere(ST_GeomFromText(?, ?), d2_.value) <= ?'), ['POINT(-16.2507843 28.467178)', 4326, '20000']],
            [$found('data_type_geography', 'MBRContains(ST_GeomFromText(?, ?), d2_.value) = 1'), ['Polygon((-17 28, -16 28, -16 29, -17 29, -17 28))', 4326]],
            [$found('data_type_geography', 'ST_Contains(ST_GeomFromText(?, ?), d2_.value) = 1'), ['POLYGON((-17 28,-16 28,-16 29,-17 29,-17 28))', 4326]],
            // A box and a zone, for the geometries of a plane.
            [$found('data_type_geometry', 'MBRContains(ST_GeomFromText(?, ?), d2_.value) = 1'), ['Polygon((0 0, 20 0, 20 20, 0 20, 0 0))', 0]],
            [$found('data_type_geometry', 'ST_Contains(ST_GeomFromText(?, ?), d2_.value) = 1'), ['POLYGON((0 0,20 0,20 20,0 20,0 0))', 0]],
            // The check of the configuration page for values that are not on the globe.
            'SELECT DISTINCT `g`.`resource_id` FROM `data_type_geography` AS `g` WHERE ST_X(ST_Centroid(`g`.`value`)) NOT BETWEEN -180 AND 180 OR ST_Y(ST_Centroid(`g`.`value`)) NOT BETWEEN -90 AND 90 ORDER BY `g`.`resource_id`',
            'SELECT DISTINCT `g`.`resource_id` FROM `data_type_geometry` AS `g` WHERE ST_X(ST_Centroid(`g`.`value`)) NOT BETWEEN -180 AND 180 OR ST_Y(ST_Centroid(`g`.`value`)) NOT BETWEEN -90 AND 90 ORDER BY `g`.`resource_id`',
        ],
    ],
    'the groups of maps of Mapping, and what else measures, are refused' => [
        'origin' => 'Omeka S 4.3.0 with Mapping 2.4.2, MapGroups, reduced to the table of the features: the block asks whether the server has ST_Collect(), and leaves itself out of the page when it does not, as on MariaDB. Then the functions that the survey of the modules asked for one by one',
        'gaps' => ['spatial-functions', 'servers-disagree'],
        'steps' => [
            $features,
            $feature(1, 'Santa Cruz point', 'POINT(-16.2518 28.4636)'),
            $feature(2, 'North Tenerife area', 'POLYGON((-16.4 28.4,-16.2 28.4,-16.2 28.6,-16.4 28.6,-16.4 28.4))'),
            $feature(3, 'Madrid, moved', 'POINT(-3.7 40.42)'),
            $feature(4, 'Reykjavik point', 'POINT(-21.9426 64.1466)'),
            'SELECT ST_COLLECT(null)',
            'SELECT COUNT(DISTINCT item_id) AS count, ST_AsGeoJSON(ST_ConvexHull(ST_Collect(geography))) AS geography FROM mapping_feature',
            'SELECT COUNT(DISTINCT item_id) AS count, ST_AsGeoJSON(ST_Centroid(ST_ConvexHull(ST_Collect(geography)))) AS geography FROM mapping_feature',
            "SELECT ST_Distance(ST_GeomFromText('POINT(0 0)'), ST_GeomFromText('POINT(3 4)')) AS distance",
            "SELECT ST_Within(ST_GeomFromText('POINT(1 1)'), ST_GeomFromText('$square')) AS within",
            "SELECT ST_AsText(ST_Envelope(ST_GeomFromText('LINESTRING(0 0,2 3)'))) AS envelope",
            "SELECT ST_NumPoints(ST_ExteriorRing(ST_Buffer(ST_GeomFromText('LINESTRING(0 0,1 1)'), 1))) AS around_a_line",
            "SELECT ST_NumPoints(ST_ExteriorRing(ST_Buffer(ST_GeomFromText('$square'), 1))) AS around_a_polygon",
        ],
    ],
];
