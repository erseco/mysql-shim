# Omeka S: statements to replay on MySQL, MariaDB and the bridge

Each case is a statement that Omeka S or one of its modules sent through
Doctrine DBAL 2 in a browser site (PHP-WASM), reduced to a schema, a few rows,
the statement and its bound values. "Observed on B0" is what the baseline arm
(B0, bridge checksum `5079306f…2d88`, commit `0a37fdd`) answered on 2026-12-29.

What the servers answer was observed the same day, in two ways:

- **The requests**, on a native Omeka S 4.3.0 (PHP 8.3.38, `pdo_mysql`, the
  release ZIP and module archives of the arm) on **MySQL 8.4.13**, database and
  tables `utf8mb4_unicode_ci` as Omeka creates them, driven by the same two
  workflow scripts: `results/native-mysql/` and, check by check next to B0,
  `results/native-mysql/comparison.md`.
- **The minimized statements** below, with `native/minimized.php`, on
  **MySQL 8.4.13**, on **MariaDB 11.8.10** and on B0 (SQLite 3.55.0, native
  PHP): `results/minimized.md` (84 answers each; MariaDB differs from MySQL in
  23, B0 in 59 and in the PHP type of one more).

Nothing below is a computed expectation any more. Where an earlier version of
this file computed one and the servers answered otherwise, it says so.

Application: Omeka S 4.3.0 (official release ZIP). Types are the DBAL types
that the SQL logger reported (`PARAM_STR` is `PDO::PARAM_STR`).
Full records: `results/<arm>/core-workflows.json`,
`results/<arm>/mapping-workflows.json`, `results/<arm>/module-breadth.json`.

---

## 1. `=` on a `utf8mb4_unicode_ci` column: "is exactly" finds fewer rows

- Module: Omeka S core 4.3.0. Operation: item search with a property row
  "is exactly" (`GET /api/items?property[0][property]=dcterms:creator&property[0][type]=eq&property[0][text]=José`),
  code `AbstractResourceEntityAdapter::buildPropertyQuery`.

```sql
CREATE TABLE `value` (
  `id` int NOT NULL AUTO_INCREMENT,
  `resource_id` int NOT NULL,
  `property_id` int NOT NULL,
  `value` longtext COLLATE utf8mb4_unicode_ci,
  `uri` longtext COLLATE utf8mb4_unicode_ci,
  PRIMARY KEY (`id`),
  KEY `value` (`value`(190))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
INSERT INTO `value` (resource_id, property_id, `value`) VALUES
  (1, 2, 'José'), (2, 2, 'Jose'), (3, 2, 'JOSÉ'), (4, 2, 'jose'), (5, 2, 'Josefina'),
  (6, 2, 'María José'), (7, 2, 'Straße'), (8, 2, 'Strasse'), (9, 2, 'Ñandú'), (10, 2, 'Nandu');

-- reduced form of the predicate; bound value 'José', type PARAM_STR
SELECT resource_id FROM `value` WHERE property_id = 2 AND (`value` = ? OR uri = ?);
```

Statement as sent (the count query has the same predicate):

```sql
SELECT r0_.id AS id_0, r0_.title AS title_1, r0_.is_public AS is_public_2, r0_.created AS created_3, r0_.modified AS modified_4, r0_.resource_type AS resource_type_5, r0_.owner_id AS owner_id_6, r0_.resource_class_id AS resource_class_id_7, r0_.resource_template_id AS resource_template_id_8, r0_.thumbnail_id AS thumbnail_id_9, i1_.primary_media_id AS primary_media_id_10 FROM item i1_ INNER JOIN resource r0_ ON i1_.id = r0_.id LEFT JOIN `value` v2_ ON r0_.id = v2_.resource_id AND (v2_.property_id = 2) WHERE (v2_.value_resource_id IN (SELECT r3_.id FROM resource r3_ LEFT JOIN item i4_ ON r3_.id = i4_.id LEFT JOIN item_set i5_ ON r3_.id = i5_.id LEFT JOIN media m6_ ON r3_.id = m6_.id LEFT JOIN value_annotation v7_ ON r3_.id = v7_.id WHERE r3_.title = ?) OR v2_.`value` = ? OR v2_.uri = ?) GROUP BY r0_.id ORDER BY r0_.id ASC, r0_.id ASC LIMIT 100
-- params ["José", "José", "José"], types [PARAM_STR, PARAM_STR, PARAM_STR]
```

| bound value | observed on B0 (resource ids) | observed on MySQL 8.4.13 and on MariaDB 11.8.10 |
|---|---|---|
| `José` | 1 | 1, 2, 3, 4 |
| `Jose` | 2, 4 | 1, 2, 3, 4 |
| `JOSÉ` | 3 | 1, 2, 3, 4 |
| `jose` | 2, 4 | 1, 2, 3, 4 |
| `josé` | 1 | 1, 2, 3, 4 |
| `Straße` | 7 | 7, 8 |
| `strasse` | 8 | 7, 8 |
| `Ñandú` | 9 | 9, 10 |
| `nandu` | 10 | 9, 10 |

Through Omeka on MySQL 8.4.13 the 14 requests of this kind in the workflow
(nine `eq`, three `neq`, `eq` on any property, `eq` joined with OR) answer what
the table says, e.g. `eq José` → 4 items, `eq Straße` → 2, `José OR Straße` → 6;
B0 answers 1, 1 and 2.

The same on B0 and on MySQL: `LIKE` forms (contains, starts with, ends with and
their negations), "has any value", and `=` on Greek and Japanese text. One more
difference of the same kind: sorting by title, MySQL returns `Straße` before
`Strasse` (the two are equal in this collation) and B0 `Strasse` before
`Straße`.

## 2. The negated form: "is not exactly" returns rows that equal the value

- Module: Omeka S core 4.3.0. Operation: `property[0][type]=neq`.

Same table and rows as case 1, plus one row per resource in `resource` (ids 1
to 10). The predicate moves into the join and the query keeps resources
without a matching value:

```sql
SELECT r0_.id FROM resource r0_ LEFT JOIN `value` v2_ ON r0_.id = v2_.resource_id AND (v2_.property_id = 2 AND (v2_.`value` = ? OR v2_.uri = ?)) WHERE v2_.id IS NULL GROUP BY r0_.id ORDER BY r0_.id ASC;
-- params ["José", "José"], types [PARAM_STR, PARAM_STR]
```

| bound value | observed on B0 | observed on MySQL 8.4.13 and on MariaDB 11.8.10 |
|---|---|---|
| `José` | 2, 3, 4, 5, 6, 7, 8, 9, 10 | 5, 6, 7, 8, 9, 10 |
| `Jose` | 1, 3, 5, 6, 7, 8, 9, 10 | 5, 6, 7, 8, 9, 10 |
| `Straße` | 1, 2, 3, 4, 5, 6, 8, 9, 10 | 1, 2, 3, 4, 5, 6, 9, 10 |

Through Omeka, in the full data set of the run (36 items): `neq José` 35 items
on B0 and 32 on MySQL 8.4.13; `neq Jose` 34 and 32; `neq Straße` 35 and 34.

## 3. `MATCH … AGAINST` in natural-language mode: order of the results

- Module: Omeka S core 4.3.0. Operation: `GET /api/items?fulltext_search=<text>`
  (and the admin and public browse pages). Omeka writes
  `MATCH(omeka_fulltext_search.title, omeka_fulltext_search.text) AGAINST (:omeka_fulltext_search)`
  with no modifier (`application/Module.php`), filters with `> 0` and sorts by
  the same expression, descending.

```sql
CREATE TABLE `fulltext_search` (
  `id` int NOT NULL,
  `resource` varchar(190) COLLATE utf8mb4_unicode_ci NOT NULL,
  `owner_id` int DEFAULT NULL,
  `is_public` tinyint(1) NOT NULL,
  `title` longtext COLLATE utf8mb4_unicode_ci,
  `text` longtext COLLATE utf8mb4_unicode_ci,
  PRIMARY KEY (`id`,`resource`),
  FULLTEXT KEY `IDX_AA31FE4A2B36786B3B8BA7C7` (`title`,`text`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
-- rows as Omeka wrote them (read back from the site; `text` is the title, a line break, the description)
INSERT INTO fulltext_search (id, resource, owner_id, is_public, title, `text`) VALUES
  (1, 'items', 1, 1, 'Lighthouse survey', 'Lighthouse survey\nNotes on the keeper and the tide tables.'),
  (2, 'items', 1, 1, 'Lighthouse lighthouse lighthouse', 'Lighthouse lighthouse lighthouse\nThe lighthouse keeper kept a lighthouse ledger.'),
  (3, 'items', 1, 1, 'Harbor ledger', 'Harbor ledger\nA lighthouse stands by the harbor; the lighthouse lamp.'),
  (4, 'items', 1, 1, 'Zanzibar lighthouse survey', 'Zanzibar lighthouse survey\nRare zanzibar record.'),
  (5, 'items', 1, 1, 'Tide keeper', 'Tide keeper\nThe keeper tide phrase is reversed here: tide keeper.'),
  (6, 'items', 1, 1, 'Archive box alpha', 'Archive box alpha\nCommon archive shelf.'),
  (7, 'items', 1, 1, 'Archive box beta', 'Archive box beta\nCommon archive shelf.'),
  (8, 'items', 1, 1, 'Archive box gamma', 'Archive box gamma\nCommon archive shelf.'),
  (9, 'items', 1, 1, 'Archive box delta', 'Archive box delta\nCommon archive shelf.'),
  (10, 'items', 1, 1, 'Archive box epsilon', 'Archive box epsilon\nCommon archive shelf.'),
  (11, 'items', 1, 1, 'Archive box zeta', 'Archive box zeta\nCommon archive shelf.'),
  (12, 'items', 1, 1, 'Archive box eta', 'Archive box eta\nCommon archive shelf.'),
  (13, 'items', 1, 1, 'Archive box theta', 'Archive box theta\nCommon archive shelf.'),
  (14, 'items', 1, 1, 'Archive box iota', 'Archive box iota\nCommon archive shelf.'),
  (15, 'items', 1, 1, 'Archive box kappa', 'Archive box kappa\nCommon archive shelf.'),
  (16, 'items', 1, 1, 'Archive box lambda', 'Archive box lambda\nCommon archive shelf.'),
  (17, 'items', 1, 1, 'Archive box omicron', 'Archive box omicron\nCommon archive shelf.'),
  (18, 'items', 1, 1, 'Canción del mar', 'Canción del mar\nUna canción sobre el mar y el faro.'),
  (19, 'items', 1, 1, 'cancion popular', 'cancion popular\nLetra de cancion sin tilde.');

SELECT f2_.id, f2_.title FROM fulltext_search f2_ WHERE f2_.resource = ? AND MATCH (f2_.title, f2_.text) AGAINST (?) > 0 ORDER BY MATCH (f2_.title, f2_.text) AGAINST (?) DESC LIMIT 100;
-- params ["items", "lighthouse", "lighthouse"], types [PARAM_STR ×3]
```

Statement as sent:

```sql
SELECT r0_.id AS id_0, r0_.title AS title_1, r0_.is_public AS is_public_2, r0_.created AS created_3, r0_.modified AS modified_4, r0_.resource_type AS resource_type_5, r0_.owner_id AS owner_id_6, r0_.resource_class_id AS resource_class_id_7, r0_.resource_template_id AS resource_template_id_8, r0_.thumbnail_id AS thumbnail_id_9, i1_.primary_media_id AS primary_media_id_10 FROM item i1_ INNER JOIN resource r0_ ON i1_.id = r0_.id INNER JOIN fulltext_search f2_ ON (f2_.id = r0_.id AND f2_.resource = ?) WHERE MATCH (f2_.title, f2_.text) AGAINST (?) > 0 GROUP BY r0_.id ORDER BY MATCH (f2_.title, f2_.text) AGAINST (?) DESC LIMIT 100
-- an anonymous visitor adds: AND (r0_.is_public = 1) to the resource join, AND f2_.is_public = 1 to WHERE
```

Through Omeka (`GET /api/items?fulltext_search=…`, titles in the order returned;
LLL is "Lighthouse lighthouse lighthouse"):

| search text | observed on B0 | observed on MySQL 8.4.13 |
|---|---|---|
| `lighthouse` (and `LIGHTHOUSE`) | LLL; Zanzibar lighthouse survey; Harbor ledger; Lighthouse survey | LLL; Lighthouse survey; Harbor ledger; Zanzibar lighthouse survey |
| `zanzibar lighthouse` | the same four, in the same order as `lighthouse` | Zanzibar lighthouse survey; LLL; Lighthouse survey; Harbor ledger |
| `+lighthouse -survey` | LLL; Zanzibar lighthouse survey; Lighthouse survey; Harbor ledger | LLL; Lighthouse survey; Zanzibar lighthouse survey; Harbor ledger |
| `+zanzibar +lighthouse`, `~lighthouse zanzibar` | as `lighthouse` | as `zanzibar lighthouse` |
| `+(lighthouse harbor) -zanzibar` | as `lighthouse` | Harbor ledger; Zanzibar lighthouse survey; LLL; Lighthouse survey |
| `archive` (12 rows with identical text), pages of 5 | omicron, lambda, kappa, iota, theta / eta, zeta, epsilon, delta, gamma / beta, alpha (descending id): 12 distinct rows | kappa, theta, iota, eta, lambda / zeta, eta, theta, iota, kappa / lambda, omicron: 7 distinct rows, five of them twice and five never |
| `keeper` | Tide keeper; LLL; Lighthouse survey | Tide keeper; Lighthouse survey; LLL |
| `+harbor +(lamp ledger)` | Harbor ledger; LLL | the same |
| `"keeper tide"` | Tide keeper | the same |
| `light*` | no rows | no rows |
| `the`, `de`, `el`, `by` | no rows | no rows |
| `cancion`, `canción` | cancion popular; Canción del mar | Canción del mar; cancion popular |

The same rows are found on both in every search; the order differs. On MySQL
no operator acts as one either (`-survey` and `-zanzibar` exclude nothing).

The reduced statement, with the rows above (ids, in the order returned):

| search text | B0 | MySQL 8.4.13 and MariaDB 11.8.10 |
|---|---|---|
| `lighthouse` | 2, 1, 3, 4 | 2, 1, 3, 4 |
| `zanzibar lighthouse` | 2, 4, 1, 3 | 4, 2, 1, 3 |
| `+lighthouse -survey` | 2, 1, 4, 3 | 2, 1, 4, 3 |
| `keeper` | 5, 1, 2 | 5, 1, 2 |
| `"keeper tide"` | 5 | 5 |
| `+harbor +(lamp ledger)` | 3, 2 | 3, 2 |
| `cancion`, `canción` | 18, 19 | 18, 19 |
| `light*`, `the` | none | none |
| `archive` with `LIMIT 5`, `LIMIT 5 OFFSET 5`, `LIMIT 5 OFFSET 10` | 6–10, 11–15, 16–17 | 6–10, 11–15, 16–17 |

`SELECT id, MATCH (title, text) AGAINST ('zanzibar lighthouse') FROM fulltext_search …`
gives for ids 1 to 4:

- on B0 the whole numbers 2, 8, 2, 5: the number of times the words occur, so
  the row that repeats the common word (id 2) comes before the row with the
  rare one (id 4);
- on MySQL 8.4.13 and MariaDB 11.8.10 0.9158284664154053, 3.663313865661621,
  0.9158284664154053, 5.821460723876953: the rare word weighs more and id 4
  comes first.

The twelve `archive` rows have one score on all three. Rows with equal scores:
in the reduced statement all three return them in ascending id and the three
pages do not overlap; in Omeka's own statement (with its joins and
`GROUP BY r0_.id`) B0 returns them in descending id and MySQL in an order that
changes from page to page, so its pages repeat rows. Omeka gives no second
sort key; the order of ties is not something MySQL keeps.

## 4. Mapping: search by radius (`ST_Intersects(ST_Buffer(ST_GeomFromText(…)…)…)`)

- Module: Mapping 2.4.2 (`src/Api/Adapter/MappingFeatureAdapter.php`,
  `buildGeographicLocationQuery`). Operations:
  `GET /api/mapping_features?address=…&radius=…&radius_unit=km|miles`,
  `GET /api/items?mapping_address=…&mapping_radius=…&mapping_radius_unit=…`,
  the admin item browse with the same parameters, and the public
  `/s/<site>/mapping/index/get-features?features_query={"address":…}`.
  The centre comes from a geocoder (a captured answer in the tests:
  Santa Cruz de Tenerife = lat 28.4671780, lon -16.2507843).

```sql
CREATE TABLE mapping_feature (id INT UNSIGNED AUTO_INCREMENT NOT NULL, item_id INT NOT NULL, media_id INT DEFAULT NULL, `label` VARCHAR(255) DEFAULT NULL, geography GEOMETRY NOT NULL COMMENT '(DC2Type:geography)', INDEX IDX_34879C46126F525E (item_id), INDEX IDX_34879C46EA9FDD75 (media_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB;
-- the module inserts with: INSERT INTO mapping_feature (label, geography, item_id, media_id) VALUES (?, ST_GeomFromText(?), ?, ?)
INSERT INTO mapping_feature (item_id, label, geography) VALUES
  (1, 'Santa Cruz point', ST_GeomFromText('POINT(-16.2518 28.4636)')),
  (2, 'La Laguna point', ST_GeomFromText('POINT(-16.3159 28.4874)')),
  (2, 'La Laguna line', ST_GeomFromText('LINESTRING(-16.32 28.48,-16.3 28.5)')),
  (2, 'North Tenerife area', ST_GeomFromText('POLYGON((-16.4 28.4,-16.2 28.4,-16.2 28.6,-16.4 28.6,-16.4 28.4))')),
  (3, 'Madrid, moved', ST_GeomFromText('POINT(-3.7 40.42)')),
  (4, 'Reykjavik point', ST_GeomFromText('POINT(-21.9426 64.1466)')),
  (6, 'Marker from the form', ST_GeomFromText('POINT(-15.4134 28.0997)'));

SELECT m0_.id AS id_0, m0_.label AS label_1, ST_AsBinary(m0_.geography) AS geography_2, m0_.item_id AS item_id_3, m0_.media_id AS media_id_4 FROM mapping_feature m0_ WHERE ST_Intersects(ST_Buffer(ST_GeomFromText(?), ?), m0_.geography) = 1 GROUP BY m0_.id ORDER BY m0_.id ASC LIMIT 100;
-- params ["POINT(-16.2507843 28.4671780)", 0.17966305541376168], types [PARAM_STR, PARAM_STR]   (20 km: radius / 111.319491667)
-- 2 km: 0.017966305541376168; 3 miles: 0.043370949198522926 (radius / 69.170725)
-- far: ["POINT(-21.9422367 64.1459810)", 0.44915763853440416]   (Reykjavik, 50 km)
```

The item search joins instead:

```sql
SELECT r0_.id AS id_0, … FROM item i1_ INNER JOIN resource r0_ ON i1_.id = r0_.id INNER JOIN mapping_feature m2_ ON (m2_.item_id = r0_.id) WHERE ST_Intersects(ST_Buffer(ST_GeomFromText(?), ?), m2_.geography) = 1 GROUP BY r0_.id ORDER BY r0_.id ASC, r0_.id ASC LIMIT 100
```

and the public map adds `INNER JOIN (item i1_ LEFT JOIN resource r2_ ON i1_.id = r2_.id) ON m0_.item_id = i1_.id AND (r2_.id IN (?, ?, ?, ?))`
with an integer array (`PARAM_INT_ARRAY`) before the two spatial parameters.

Observed on B0: every one of these requests answers HTTP 500. Doctrine
`DriverException`, SQLSTATE `42000`, code 1305, previous
`MysqlSqliteBridge\Doctrine\Dbal2\Exception`: `no such function: ST_Buffer`.
Asked alone, `ST_Intersects` is refused the same way.

Observed on MySQL 8.4.13 and on MariaDB 11.8.10 (reduced statement, the same
rows on both): 20 km → Santa Cruz point, La Laguna point, La Laguna line, North
Tenerife area (ids 1, 2, 3, 4); 2 km and 3 miles → Santa Cruz point, North
Tenerife area (ids 1, 4); Reykjavik 50 km → Reykjavik point (id 6).
An address the geocoder does not know gives `WHERE m0_.id = 0` (no spatial
function), which all three answer with no rows.

Through Omeka on MySQL 8.4.13 every one of these requests answers HTTP 200:
features within 20 km → the four above and the unlabelled marker that case 5
creates at `POINT(-16.2518 28.4636)`; within 2 km and 3 miles → Santa Cruz
point, North Tenerife area and that marker; Reykjavik → Reykjavik point; items
within 20 km and within 2 km → three items; the admin browse and the public
map's feature list (5 features) answer 200.

## 5. Mapping: "copy coordinates to markers" and its duplicate check

- Module: Mapping 2.4.2 (`Module::copyCoordinates`). Operations:
  `PATCH /api/items/<id>` with `{"mapping_copy_coordinates": {"copy_action": "by_item_property", "property": <id of dcterms:spatial>, "order": "latlng", "delimiter": ","}}`
  and the admin batch edit of items with the same fields. The item has the
  value `28.4636,-16.2518`. Before it adds a marker the module looks for one
  within 0.00001 degrees:

```sql
SELECT m0_.id AS id_0, m0_.label AS label_1, ST_AsBinary(m0_.geography) AS geography_2, m0_.item_id AS item_id_3, m0_.media_id AS media_id_4 FROM mapping_feature m0_ WHERE m0_.item_id = ? AND ST_GeometryType(m0_.geography) = 'POINT' AND ST_Intersects(ST_Buffer(ST_GeomFromText(?), 0.00001), m0_.geography) = 1 LIMIT 1;
-- params [5, "POINT(-16.2518 28.4636)"], types [integer, PARAM_STR]
```

Observed on B0: HTTP 500 on the API (`no such function: ST_Buffer`) and on the
batch edit; no marker is created, so the second run cannot be compared.

Observed on MySQL 8.4.13 through Omeka: the first `PATCH` answers 200 and the
item has one marker, `POINT(-16.2518 28.4636)`; the second `PATCH` answers 200
and the item still has that one marker. The batch edit of two selected items
answers 200 both times, with one marker for the item (no row is added to
`job`). The reduced statement on MySQL 8.4.13 and
MariaDB 11.8.10: no row before the first copy; after the module's `INSERT`,
the same statement returns the new row.

## 6. Mapping: the grouped map block (`ST_Collect`, `ST_ConvexHull`, `ST_Centroid`, `ST_AsGeoJSON`)

- Module: Mapping 2.4.2 (`src/Site/BlockLayout/MapGroups.php`). Operation: a
  site page with the block `mappingMapGroups`, as a visitor.

```sql
SELECT ST_COLLECT(null);   -- the block's test of the server; it prints nothing when this fails

SELECT COUNT(DISTINCT item.id) AS count, value.property_id, ST_AsGeoJSON(ST_ConvexHull(ST_Collect(geography))) AS geography FROM mapping_feature INNER JOIN item ON mapping_feature.item_id = item.id INNER JOIN value ON item.id = value.resource_id INNER JOIN item_site ON item.id = item_site.item_id INNER JOIN resource ON item.id = resource.id WHERE value.property_id IN (?) AND item_site.site_id = ? AND resource.is_public = 1 GROUP BY value.property_id;
-- params [[1], 1], types [PARAM_INT_ARRAY, integer]; for point groups the expression is
-- ST_AsGeoJSON(ST_Centroid(ST_ConvexHull(ST_Collect(geography))))
```

Observed on B0: `no such function: ST_COLLECT` (code 1305, SQLSTATE 42000); the
module catches it and the page is served without the block (HTTP 200). The
group statements, sent directly, fail with `no such function: ST_Collect`.
The module's own text says the block needs MySQL 8.0.24+ or MariaDB 12.0.1+.

Observed on MySQL 8.4.13: `SELECT ST_COLLECT(null)` returns one row, `NULL`,
and the page is served with the block (four elements of class
`mapping-block` in the page, two on B0). The group statements answer one row each; in the run through Omeka
`(5, 1, {"type": "Polygon", "coordinates": [[[-21.9426, 64.1466], [-16.4, 28.4], [-16.2, 28.4], [-3.7, 40.42], [-21.9426, 64.1466]]]})`
and `(5, 1, {"type": "Point", "coordinates": [-14.005401400502054, 44.2674303805222]})`,
and with the seven rows of case 4 the hull
`[[-21.9426, 64.1466], [-16.4, 28.4], [-15.4134, 28.0997], [-3.7, 40.42], [-21.9426, 64.1466]]`
and the point `[-13.95059447479468, 43.971041817294065]`.

Observed on MariaDB 11.8.10: error 1305, SQLSTATE 42000,
`FUNCTION b8_omeka.ST_COLLECT does not exist`, for the three statements: the
number and state that B0 gives, so there too the block would be left out.

## 7. DataTypeGeometry: geographic searches

- Module: DataTypeGeometry 3.4.10 (with Common 3.4.98),
  `src/DataType/QueryGeometryTrait.php`. Operations: `GET /api/items?geo[…]`
  (also `GET /api/annotations?geo[…]` with Cartography 3.4.5 and Annotate 3.4.14).

```sql
CREATE TABLE `data_type_geography` (
    `id` INT AUTO_INCREMENT NOT NULL,
    `resource_id` INT NOT NULL,
    `property_id` INT NOT NULL,
    `value` GEOMETRY NOT NULL COMMENT '(DC2Type:geography)',
    INDEX IDX_9107FC8E89329D25 (`resource_id`),
    INDEX IDX_9107FC8E549213EC (`property_id`),
    SPATIAL INDEX idx_value (`value`),
    PRIMARY KEY(`id`)
) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB;
-- `data_type_geometry` is the same with COMMENT '(DC2Type:geometry)'.
-- the module inserts with: INSERT INTO data_type_geography (value, resource_id, property_id) VALUES (ST_GeomFromText(?), ?, ?)
-- and then runs the UPDATE of case 8 for the resource.
INSERT INTO data_type_geography (resource_id, property_id, value) VALUES
  (1, 40, ST_GeomFromText('POINT(-16.2518 28.4636)')), (2, 40, ST_GeomFromText('POINT(-16.3159 28.4874)')), (3, 40, ST_GeomFromText('POINT(-3.7038 40.4168)')),
  (8, 40, ST_GeomFromText('POLYGON((-16.4 28.4,-16.2 28.4,-16.2 28.6,-16.4 28.6,-16.4 28.4))')), (9, 40, ST_GeomFromText('LINESTRING(-16.32 28.48,-16.3 28.5)'));
INSERT INTO data_type_geometry (resource_id, property_id, value) VALUES
  (4, 40, ST_GeomFromText('POINT(5 5)')), (5, 40, ST_GeomFromText('POINT(500 500)')), (6, 40, ST_GeomFromText('POINT(3 4)')), (7, 40, ST_GeomFromText('POINT(12 -34)')),
  (10, 40, ST_GeomFromText('POLYGON((1 1,9 1,9 9,1 9,1 1))'));
```

| request | predicate as sent | params, types | observed on B0 | MySQL 8.4.13 (reduced; resource ids) | MariaDB 11.8.10 (reduced) |
|---|---|---|---|---|---|
| `geo[around][latitude]=28.467178&geo[around][longitude]=-16.2507843&geo[around][radius]=20&geo[around][unit]=km` | `… LEFT JOIN data_type_geography d2_ ON (d2_.resource_id = r0_.id) WHERE ST_Distance_Sphere(ST_GeomFromText(?, ?), d2_.value) <= ? GROUP BY r0_.id …` | `["POINT(-16.2507843 28.467178)", 4326, 20000]`, `[PARAM_STR, integer, PARAM_STR]` | HTTP 500, `no such function: ST_Distance_Sphere` | no rows (also with 2000 km) | 1, 2 |
| `geo[mapbox][0]=28&geo[mapbox][1]=-17&geo[mapbox][2]=29&geo[mapbox][3]=-16` | `… WHERE MBRContains(ST_GeomFromText(?, ?), d2_.value) = 1 …` | `["Polygon((-17 28, -16 28, -16 29, -17 29, -17 28))", 4326]`, `[PARAM_STR, integer]` | HTTP 500, `no such function: MBRContains` | no rows | 1, 2, 8, 9 |
| `geo[area]=POLYGON((-17 28,-16 28,-16 29,-17 29,-17 28))` | `… WHERE ST_Contains(ST_GeomFromText(?, ?), d2_.value) = 1 …` | `["POLYGON((-17 28,-16 28,-16 29,-17 29,-17 28))", 4326]`, `[PARAM_STR, integer]` | HTTP 500, `no such function: ST_Contains` | no rows | 1, 2, 8, 9 |
| `geo[box][0]=0&geo[box][1]=0&geo[box][2]=20&geo[box][3]=20` | `… LEFT JOIN data_type_geometry d2_ … WHERE MBRContains(ST_GeomFromText(?, ?), d2_.value) = 1 …` | `["Polygon((0 0, 20 0, 20 20, 0 20, 0 0))", 0]`, `[PARAM_STR, integer]` | HTTP 500, `no such function: MBRContains` | 4, 6, 10 | 4, 6, 10 |
| `geo[zone]=POLYGON((0 0,20 0,20 20,0 20,0 0))` | `… WHERE ST_Contains(ST_GeomFromText(?, ?), d2_.value) = 1 …` | `["POLYGON((0 0,20 0,20 20,0 20,0 0))", 0]`, `[PARAM_STR, integer]` | HTTP 500, `no such function: ST_Contains` | 4, 6, 10 | 4, 6, 10 |
| `geo[around][x]=5&geo[around][y]=5&geo[around][radius]=3` | none | none | HTTP 500 before any SQL: `DBAL platform "mysql" is not currently supported.` (raised by the module's DQL function; the bridge is not involved) | the same HTTP 500 and message through Omeka | not run |

The full SELECT list is that of case 1 (`SELECT r0_.id AS id_0, … FROM item i1_ INNER JOIN resource r0_ ON i1_.id = r0_.id`),
ending in `GROUP BY r0_.id ORDER BY r0_.id ASC, r0_.id ASC LIMIT 100`.

The two servers do not agree, and an earlier version of this file computed the
MariaDB answer as "what Omeka expects":

- **MySQL 8.4.13.** The module's `UPDATE` of case 8 gives every stored
  geography SRID 4326, and MySQL reads and prints the text of an SRID 4326
  value latitude first (`ST_AsText` of the first row is
  `POINT(28.4636 -16.2518)`). The module writes its search point and its boxes
  longitude first, so on MySQL they lie elsewhere and the three geographic
  searches find nothing: through Omeka HTTP 200 with no items, for 20 km, 2 km
  and 2000 km, for the map box and for the area. With the latitude written
  first the reduced statements find rows 1, 2 (20 km) and 1, 2, 8, 9 (map box).
- **MariaDB 11.8.10.** The `UPDATE` fails (case 8), the values keep SRID 0 and
  the text is read as written: 20 km → 1, 2; 2000 km → 1, 2, 3; map box and
  area → 1, 2, 8, 9. With the latitude first: no rows.
- **Plane geometries** (`data_type_geometry`, SRID 0): the same on both, box and
  zone → 4, 6, 10; through Omeka on MySQL the box and the zone find the two
  points, and the three resources once the polygon is stored.
- **With a polygon and a line stored**, the search by distance fails on both:
  MySQL error 3618, SQLSTATE 22S00, `st_distance_sphere(POINT, POLYGON) has not
  been implemented for geographic spatial reference systems.` (HTTP 500
  through Omeka); MariaDB error 3034, SQLSTATE HY000, `Calling geometry
  function st_distance_sphere with unsupported types of arguments.`
- **Cartography** (`GET /api/annotations?geo[mapbox]=28,-17,29,-16`, two
  annotations stored): HTTP 200 and no annotation on MySQL 8.4.13, for the same
  reason; HTTP 500 on B0 (`no such function: MBRContains`).

## 8. DataTypeGeometry: `ST_SRID(value, 4326)` fails silently and leaves SRID 0

- Module: DataTypeGeometry 3.4.10 (`Module::fixSridInDatabase`, after every
  create and update of a resource; also with Cartography 3.4.5 on every
  annotation). Same table as case 7.

```sql
UPDATE `data_type_geography`
SET `value` = ST_SRID(`value`, 4326)
WHERE `resource_id` = :resource_id
    AND ST_SRID(`value`) != 4326;
-- params {"resource_id": 1}, no types given
SELECT ST_SRID(value), COUNT(*) FROM data_type_geography GROUP BY ST_SRID(value);
```

Observed on B0: the UPDATE fails with
`wrong number of arguments to function ST_SRID()` (DBAL `DriverException`,
SQLSTATE `HY000`, code 1). The module catches the error, so the request
answers 200 and the row keeps SRID 0: the last SELECT gives `("0", 5)`.

Observed on MySQL 8.4.13: the UPDATE changes the rows and the last SELECT
gives `(4326, 5)`. From then on `ST_AsText(value)` prints the latitude first
(`POINT(28.4636 -16.2518)` for the value written as `POINT(-16.2518 28.4636)`)
and `ST_X(value)` is 28.4636. Through Omeka the same: geographies of
DataTypeGeometry and of Cartography read `POINT(28.4636 -16.2518)` with SRID
4326 on MySQL and `POINT(-16.2518 28.4636)` with SRID 0 on B0; the `value`
table and the module's JSON hold the text as it was written on both.

Observed on MariaDB 11.8.10: the UPDATE fails, error 1582, SQLSTATE 42000,
`Incorrect parameter count in the call to native function 'ST_SRID'`; the rows
keep SRID 0, `(0, 5)`, and the text stays longitude first. So B0 ends where
MariaDB ends, with another error number and state, and MySQL does not.

Type: `ST_SRID(value)` comes back as the string `"0"` on B0 and as an integer
on both servers (`pdo_mysql`).

## 9. DataTypeGeometry: the configuration page's check (`ST_Centroid`)

- Module: DataTypeGeometry 3.4.10 (`src/Form/ConfigForm.php`). Operation:
  `GET /admin/module/configure?id=DataTypeGeometry` (also right after install).

```sql
SELECT DISTINCT `g`.`resource_id`, `r`.`resource_type`
FROM `data_type_geography` AS `g`
INNER JOIN `resource` AS `r` ON `r`.`id` = `g`.`resource_id`
WHERE ST_X(ST_Centroid(`g`.`value`)) NOT BETWEEN -180 AND 180
    OR ST_Y(ST_Centroid(`g`.`value`)) NOT BETWEEN -90 AND 90
ORDER BY `g`.`resource_id`;
```

Observed on B0: `no such function: ST_Centroid` (code 1305, SQLSTATE 42000),
caught by the module; the page is served (HTTP 200) without the list.

Observed on MariaDB 11.8.10, and on MySQL 8.4.13 while the rows have SRID 0:
no rows (none of the rows of case 7 lies outside the globe). On MySQL 8.4.13
after the UPDATE of case 8, which is the state the module itself creates:
error 3618, SQLSTATE 22S00, `st_centroid(POINT) has not been implemented for
geographic spatial reference systems.` Through Omeka on MySQL the page was
opened with an empty table and answered 200 with no failed statement.

## 10. Spatial functions asked one by one

On `mapping_feature` (case 4) and `data_type_geography` (case 7), each as
`SELECT COUNT(*), COUNT(<call>) FROM <table> WHERE ST_GeometryType(<column>) = 'POINT'`.

- Answered on B0: `ST_AsText`, `ST_AsBinary`, `ST_GeometryType`, `ST_SRID(g)`,
  `ST_X`, `ST_Y`, `ST_GeomFromText(wkt)`, `ST_GeomFromText(wkt, 4326)`.
- Refused on B0 with `no such function: <name>` (code 1305, SQLSTATE 42000):
  `ST_AsGeoJSON`, `ST_Intersects`, `ST_Buffer`, `ST_Contains`, `ST_Within`,
  `ST_Distance`, `ST_Distance_Sphere`, `ST_Centroid`, `ST_Envelope`,
  `ST_ConvexHull`, `ST_Length`, `ST_Area`, `MBRContains`, `MBRIntersects`,
  `ST_Collect`, `Point(x, y)`.
- Refused with `wrong number of arguments to function ST_SRID()` (code 1,
  SQLSTATE HY000): `ST_SRID(g, 4326)`.
- MySQL 8.4.13, on `mapping_feature` (SRID 0, five points): every call answers
  with a value for each point, except `ST_Length(point)` (`NULL` for each) and
  `ST_Area(point)` (error 3516, SQLSTATE 22S01, `POLYGON/MULTIPOLYGON value is
  a geometry of unexpected type POINT in st_area.`).
- MariaDB 11.8.10, same rows: every call answers with a value, except
  `ST_Centroid(point)` (`NULL` for each) and `ST_SRID(g, 4326)` (error 1582,
  SQLSTATE 42000).
- MySQL 8.4.13 through Omeka, on `data_type_geography` with SRID 4326:
  `ST_Centroid(value)` is refused (error 3618, as in case 9) and
  `ST_Contains(ST_Buffer(Point(-16.25, 28.46), 0.18), value)` too (error 3033,
  two geometries of different SRIDs); the others answer.

## 11. `SHOW CREATE TABLE` of a table with a SPATIAL index

- Module: DataTypeGeometry 3.4.10, after install (schema of case 7).

Observed on B0: `SPATIAL KEY \`idx_value\` (\`value\`(32))`, printed right
after the primary key and before the other keys.

Observed on MySQL 8.4.13 and MariaDB 11.8.10: `SPATIAL KEY \`idx_value\` (\`value\`)`,
with no length, printed after the other keys (MariaDB writes `int(11)` where
MySQL writes `int`). Also on MySQL 8.4.13, for Mapping's table:
`\`label\` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL`; B0 prints
the column without `COLLATE utf8mb4_unicode_ci`. No module read this text in
the runs.

## 12. A module asks for a table that may not exist

- Module: EasyAdmin 3.4.55 (with Common 3.4.98). Operation: opening its admin
  pages; the module learns which other modules are installed by reading one
  row of their tables.

```sql
SELECT 1 FROM `annotation` LIMIT 1;
SELECT 1 FROM `concept` LIMIT 1;
SELECT 1 FROM `digital_object` LIMIT 1;
```

Observed on B0 (none of the three tables exists): error 1146, SQLSTATE
`42S02`, `Table 'annotation' doesn't exist`; the module catches it and the
page is served. Omeka expects an error for a missing table and a row or an
empty result for an existing one. Observed on MySQL 8.4.13 and MariaDB
11.8.10: the same number and state, and the message names the schema too
(`Table 'b8_omeka.annotation' doesn't exist`); an existing empty table gives
no rows on all three. The module does not read the text. This is not counted
as an incompatibility in the module table.

## 13. NumericDataTypes: a `NUMERIC(32, 16)` column comes back as an integer

- Module: NumericDataTypes 1.15.0. Operation: an item with a `numeric:integer`
  value of 42; the module keeps it in a `NUMERIC(32, 16)` column. Found in
  the native control of the module run, not in the workflows.

```sql
CREATE TABLE numeric_data_types_integer (id INT AUTO_INCREMENT NOT NULL, resource_id INT NOT NULL, property_id INT NOT NULL, value NUMERIC(32, 16) NOT NULL, PRIMARY KEY(id));
INSERT INTO numeric_data_types_integer (resource_id, property_id, value) VALUES (1, 10, 42), (2, 10, -7), (3, 10, 9007199254740993);
SELECT value FROM numeric_data_types_integer ORDER BY id;
SELECT SUM(value), MAX(value), value + 1 FROM numeric_data_types_integer WHERE resource_id = 1 GROUP BY value;
```

Observed on MySQL 8.4.13: `42.0000000000000000`, `-7.0000000000000000`,
`9007199254740993.0000000000000000`; then `42.0000000000000000`,
`42.0000000000000000`, `43.0000000000000000`. Observed on B0: the integers
42, -7 and 9007199254740992 (the last one is not the number that was stored);
then 42, 42, 43. Not asked of MariaDB. The module's pages and its search
`numeric[int][gt]` give the same items on both, so the module passes on
both; the difference is in the value read from the table.
