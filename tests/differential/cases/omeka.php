<?php

declare(strict_types=1);

/**
 * Statements of Omeka S and of its Mapping module, as Doctrine writes them: with the parameters bound as
 * texts, unless they are integers.
 */
$features = [
    'CREATE TABLE mapping_feature (id INT UNSIGNED AUTO_INCREMENT NOT NULL, item_id INT NOT NULL, media_id INT DEFAULT NULL, `label` VARCHAR(255) DEFAULT NULL,'
        . " geography GEOMETRY NOT NULL COMMENT '(DC2Type:geography)', INDEX IDX_34879C46126F525E (item_id), INDEX IDX_34879C46EA9FDD75 (media_id), PRIMARY KEY(id))"
        . ' DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB',
    // Paris and around it, Madrid, and a street and a district of Paris.
    ...array_map(
        static fn (array $feature): array => ['INSERT INTO mapping_feature (item_id, media_id, `label`, geography) VALUES (?, NULL, ?, ST_GeomFromText(?))', $feature],
        [
            [1, 'Notre-Dame', 'POINT(2.3499 48.853)'],
            [2, 'Louvre', 'POINT(2.3376 48.8606)'],
            [3, 'Versailles', 'POINT(2.1204 48.8049)'],
            [4, 'Madrid', 'POINT(-3.7038 40.4168)'],
            [5, 'Rue de Rivoli', 'LINESTRING(2.3255 48.8655, 2.3615 48.8555)'],
            [6, 'Le Marais', 'POLYGON((2.352 48.853, 2.368 48.853, 2.368 48.864, 2.352 48.864, 2.352 48.853))'],
            [7, 'Orly', 'POLYGON((2.35 48.72, 2.38 48.72, 2.38 48.74, 2.35 48.74, 2.35 48.72))'],
        ],
    ),
];
$near = 'SELECT m0_.id AS id_0, m0_.`label` AS label_1 FROM mapping_feature m0_ WHERE ST_Intersects(ST_Buffer(ST_GeomFromText(?), ?), m0_.geography) = 1 ORDER BY m0_.id ASC';

$values = [
    'CREATE TABLE resource (id INT AUTO_INCREMENT NOT NULL, title LONGTEXT DEFAULT NULL, PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB',
    'CREATE TABLE value (id INT AUTO_INCREMENT NOT NULL, resource_id INT NOT NULL, property_id INT NOT NULL, value_resource_id INT DEFAULT NULL, value LONGTEXT DEFAULT NULL,'
        . ' uri LONGTEXT DEFAULT NULL, INDEX IDX_1D77583489329D25 (resource_id), INDEX IDX_1D775834549213EC (property_id){key}, PRIMARY KEY(id))'
        . ' DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB',
    "INSERT INTO resource (title) VALUES ('Jose'), ('José'), ('JOSE'), ('Josefa'), ('Strasse'), ('Straße'), (NULL)",
    "INSERT INTO `value` (resource_id, property_id, value, uri) VALUES (1, 1, 'Jose', NULL), (2, 1, 'José', NULL), (3, 1, 'JOSE', NULL), (4, 1, 'Josefa', NULL),"
        . " (5, 1, 'Strasse', NULL), (6, 1, 'Straße', NULL), (7, 1, NULL, 'https://example.org/jose'), (1, 2, 'José', NULL)",
];
// What buildPropertyQuery() gives for "is exactly" and "is not exactly", without the access checks.
$exactly = 'SELECT r0_.id AS id_0 FROM resource r0_ LEFT JOIN value v1_ ON r0_.id = v1_.resource_id AND (v1_.property_id = 1)'
    . ' WHERE (v1_.value_resource_id IN (SELECT r2_.id FROM resource r2_ WHERE r2_.title = ?) OR v1_.value = ? OR v1_.uri = ?) GROUP BY r0_.id ORDER BY r0_.id ASC';
$notExactly = 'SELECT r0_.id AS id_0 FROM resource r0_ LEFT JOIN value v1_ ON r0_.id = v1_.resource_id AND (v1_.property_id = 1'
    . ' AND (v1_.value_resource_id IN (SELECT r2_.id FROM resource r2_ WHERE r2_.title = ?) OR v1_.value = ? OR v1_.uri = ?)) WHERE v1_.id IS NULL GROUP BY r0_.id ORDER BY r0_.id ASC';

$fulltext = [
    'CREATE TABLE fulltext_search (id INT NOT NULL, resource VARCHAR(190) NOT NULL, owner_id INT DEFAULT NULL, is_public TINYINT(1) NOT NULL, title LONGTEXT DEFAULT NULL,'
        . ' text LONGTEXT DEFAULT NULL, INDEX IDX_AA31FE4A7E3C61F9 (owner_id), FULLTEXT INDEX IDX_AA31FE4A2B36786B3B8BA7C7 (title, text), PRIMARY KEY(id, resource))'
        . ' DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB',
];
// FulltextSearch::save() names each parameter twice, and Doctrine numbers them.
$save = 'INSERT INTO `fulltext_search` (`id`, `resource`, `owner_id`, `is_public`, `title`, `text`) VALUES (?, ?, ?, ?, ?, ?)'
    . ' ON DUPLICATE KEY UPDATE `owner_id` = ?, `is_public` = ?, `title` = ?, `text` = ?';
$saved = static fn (int $id, string $title, string $text): array => [$save, [$id, 'items', 1, 1, $title, $text, 1, 1, $title, $text]];
$found = 'SELECT f0_.id AS id_0 FROM fulltext_search f0_ WHERE f0_.resource = ? AND MATCH(f0_.title, f0_.text) AGAINST (?)';

return [
    'Mapping finds the features around a place' => [
        'origin' => 'Omeka S 4.3.0 with Mapping 2.4.2, Module::install() and MappingFeatureAdapter::buildGeographicLocationQuery(), which gives the radius in degrees',
        'gaps' => ['spatial-functions'],
        'steps' => [
            ...$features,
            // 2 km, 5 km and 20 km around Notre-Dame, and 5 km around a place with nothing near.
            [$near, ['POINT(2.3499 48.853)', '0.017966305682391']],
            [$near, ['POINT(2.3499 48.853)', '0.044915764205976']],
            [$near, ['POINT(2.3499 48.853)', '0.1796630568239']],
            [$near, ['POINT(10 10)', '0.044915764205976']],
            'SELECT COUNT(*) FROM mapping_feature',
        ],
    ],
    'Mapping does not copy the coordinates of a place twice' => [
        'origin' => 'Omeka S 4.3.0 with Mapping 2.4.2, Module::copyCoordinates(), which looks for a point in 0.00001 degrees',
        'gaps' => ['spatial-functions'],
        'steps' => [
            ...$features,
            ...array_map(
                static fn (array $params): array => ["SELECT m0_.id AS id_0 FROM mapping_feature m0_ WHERE m0_.item_id = ? AND ST_GeometryType(m0_.geography) = 'POINT'"
                    . ' AND ST_Intersects(ST_Buffer(ST_GeomFromText(?), 0.00001), m0_.geography) = 1 LIMIT 1', $params],
                [[1, 'POINT(2.3499 48.853)'], [1, 'POINT(2.34991 48.853)'], [1, 'POINT(2.35 48.853)'], [2, 'POINT(2.3499 48.853)'], [6, 'POINT(2.36 48.86)']],
            ),
        ],
    ],
    'the buffer of a point is not the same polygon in MySQL and in MariaDB' => [
        'origin' => 'Omeka S 4.3.0 with Mapping 2.4.2: a feature next to the edge of the radius. MySQL draws the circle with 32 points and MariaDB with more',
        'gaps' => ['spatial-functions'],
        'steps' => [
            "SELECT ST_GeometryType(ST_Buffer(ST_GeomFromText('POINT(0 0)'), 1)) AS kind, ST_NumPoints(ST_ExteriorRing(ST_Buffer(ST_GeomFromText('POINT(0 0)'), 1))) AS points",
            // Between two of the 32 corners, at 0.996 of the radius; on a corner; and outside.
            "SELECT ST_Intersects(ST_Buffer(ST_GeomFromText('POINT(0 0)'), 1), ST_GeomFromText('POINT(0.9912 0.0976)')) AS between_corners,"
                . " ST_Intersects(ST_Buffer(ST_GeomFromText('POINT(0 0)'), 1), ST_GeomFromText('POINT(0.98 0.19)')) AS at_a_corner,"
                . " ST_Intersects(ST_Buffer(ST_GeomFromText('POINT(0 0)'), 1), ST_GeomFromText('POINT(1.001 0)')) AS outside",
            "SELECT ST_AsText(ST_Buffer(ST_GeomFromText('POINT(1 2)'), 0)) AS no_radius, ST_SRID(ST_Buffer(ST_GeomFromText('POINT(1 2)', 4326), 1)) AS srid",
            "SELECT ST_AsText(ST_Buffer(ST_GeomFromText('POINT(1 2)'), -1)) AS negative",
            "SELECT ST_Intersects(ST_GeomFromText('POINT(1 1)'), ST_GeomFromText('POINT(1 1)', 4326)) AS two_reference_systems",
            "SELECT ST_Intersects(ST_GeomFromText('POINT(1 1)'), NULL) AS nothing",
        ],
    ],
    'a property that is exactly a text, or is not' => [
        'origin' => 'Omeka S 4.3.0, AbstractResourceEntityAdapter::buildPropertyQuery(), types "eq" and "neq", reduced to the tables it reads',
        'gaps' => ['unicode-equality'],
        'variants' => ['scan' => ['{key}' => ''], 'indexed' => ['{key}' => ', INDEX value_ix (value(190))']],
        'steps' => [
            ...$values,
            [$exactly, ['jose', 'jose', 'jose']],
            [$notExactly, ['jose', 'jose', 'jose']],
            [$exactly, ['strasse', 'strasse', 'strasse']],
            [$notExactly, ['strasse', 'strasse', 'strasse']],
            [$exactly, ['https://example.org/JOSE', 'https://example.org/JOSE', 'https://example.org/JOSE']],
            'SELECT v0_.value AS value_0, COUNT(*) AS sclr_1 FROM value v0_ WHERE v0_.property_id = 1 GROUP BY v0_.value ORDER BY sclr_1 DESC, MIN(v0_.id) ASC',
            'SELECT COUNT(DISTINCT v0_.value) AS sclr_0 FROM value v0_',
        ],
    ],
    'the full-text search and its order' => [
        'origin' => 'Omeka S 4.3.0, FulltextSearch::save() and Module::searchFulltext(), which sorts by MATCH … AGAINST',
        'gaps' => ['fulltext-relevance', 'upsert-affected-rows'],
        'steps' => [
            ...$fulltext,
            $saved(1, 'Harbour lights', 'The harbour at night, with the lighthouse and the harbour master'),
            $saved(2, 'Lighthouse keepers', 'A lighthouse, and nothing else for miles'),
            $saved(3, 'Fishing boats', 'Boats in the harbour'),
            $saved(4, 'Mountain huts', 'Nothing about the sea'),
            $saved(5, 'The lighthouse', 'lighthouse lighthouse lighthouse harbour'),
            // Saved again with the same texts, and then with other ones.
            $saved(4, 'Mountain huts', 'Nothing about the sea'),
            $saved(4, 'Mountain huts', 'Far from any harbour'),
            [$found . ' ORDER BY f0_.id ASC', ['items', 'harbour']],
            [$found . ' ORDER BY f0_.id ASC', ['items', 'harbour lighthouse']],
            [$found . ' ORDER BY MATCH(f0_.title, f0_.text) AGAINST (?) DESC, f0_.id ASC', ['items', 'harbour', 'harbour']],
            [$found . ' ORDER BY MATCH(f0_.title, f0_.text) AGAINST (?) DESC, f0_.id ASC', ['items', 'harbour lighthouse', 'harbour lighthouse']],
            [$found . ' ORDER BY MATCH(f0_.title, f0_.text) AGAINST (?) DESC, f0_.id ASC', ['items', 'lighthouse', 'lighthouse']],
            ['DELETE FROM `fulltext_search` WHERE `id` = ? AND `resource` = ?', [5, 'items']],
            [$found . ' ORDER BY f0_.id ASC', ['items', 'lighthouse']],
        ],
    ],
];
