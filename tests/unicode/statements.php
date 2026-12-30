<?php

declare(strict_types=1);

/**
 * The statements of tests/differential/cases that compare texts, as SQLite gets them from the engine today, with
 * each comparison marked so that correctness.php can write it as a strategy needs:
 *
 *     [name], [a.name]    a text column in a comparison
 *     {name:'jose'}       a literal that is compared with that column
 *     {@:'jose'}          a literal that is compared with another one, under the collation of the connection
 *     {@unicode_ci:'x'}   the same under a collation that the statement names; {@bin:'x'} for a binary one
 *     COLLATE @bin        a binary collation that the statement gives to a column
 *
 * A step is [its number in the scenario, the statement, the statement when it has to be written in another way to
 * compare keys]. The number tells which recorded answer of MySQL it is compared with; null is only preparation.
 * The ORDER BY of a text and LIKE are not part of the experiment: a text is sorted by its id, and LIKE is left out.
 *
 * "columns" gives a text column its family, and any other one its type. "drop" leaves the ids that the server
 * gives after a refused INSERT out of a result, by position. "connection" is the collation of two literals.
 */

namespace MysqlSqliteBridge\Tests\Unicode;

$variants = ['codbarras' => 'unicode_520_ci', 'coste' => 'REAL DEFAULT 0', 'idproducto' => 'INTEGER NOT NULL', 'idvariante' => 'INTEGER PRIMARY KEY AUTOINCREMENT',
    'precio' => 'REAL DEFAULT 0', 'referencia' => 'unicode_520_ci NOT NULL', 'stockfis' => 'REAL DEFAULT 0'];
$variant = static fn (string $reference, string $price = '0'): string => "INSERT INTO variantes (codbarras,coste,idproducto,precio,referencia,stockfis) VALUES (NULL,0,1,$price,'$reference',0)";
$references = [
    [1, $variant('CAMISETA-ÑU', '12.5')],
    [3, $variant('camiseta-ñu')],
    [4, $variant('Camiseta-Nu')],
    [5, $variant('CAFÉ-01', '3.2')],
    [6, $variant('cafe-01')],
    [7, $variant('CAFE-02')],
    [9, 'SELECT idvariante, referencia FROM variantes ORDER BY idvariante ASC'],
    [10, "SELECT * FROM variantes WHERE [referencia] = {referencia:'camiseta-nu'}"],
    [11, "SELECT referencia FROM variantes WHERE [referencia] IN ({referencia:'cafe-01'},{referencia:'CAFE-02'}) ORDER BY idvariante ASC"],
    [12, "SELECT referencia FROM variantes WHERE [referencia] != {referencia:'CAFE-01'} ORDER BY idvariante ASC"],
    [13, 'SELECT COUNT(DISTINCT [referencia]) as total FROM variantes'],
    [14, "UPDATE variantes SET precio = 4 WHERE [referencia] = {referencia:'café-01'}"],
    [15, 'SELECT referencia, precio FROM variantes ORDER BY idvariante ASC'],
];

$moodle = ['id' => 'INTEGER PRIMARY KEY AUTOINCREMENT', 'name' => 'unicode_ci', 'name2' => 'unicode_ci'];
$equal = [
    [1, "INSERT INTO mdl_test_table1 (name,name2) VALUES('one','one')"],
    [2, "INSERT INTO mdl_test_table1 (name,name2) VALUES('ONE','ONE')"],
    [3, "INSERT INTO mdl_test_table1 (name,name2) VALUES('two','TWO')"],
    [4, "INSERT INTO mdl_test_table1 (name,name2) VALUES('öne','one')"],
    [5, "INSERT INTO mdl_test_table1 (name,name2) VALUES('öne','ÖNE')"],
    [6, "SELECT * FROM mdl_test_table1 WHERE name COLLATE @bin = 'one'"],
    [7, "SELECT * FROM mdl_test_table1 WHERE name COLLATE @bin <> 'one'"],
    [8, 'SELECT * FROM mdl_test_table1 WHERE name COLLATE @bin = name2'],
    [9, "SELECT * FROM mdl_test_table1 WHERE LOWER(name) COLLATE @bin = LOWER('one')"],
    [10, "SELECT * FROM mdl_test_table1 WHERE LOWER(name) COLLATE @bin <> LOWER('one')"],
    [11, 'SELECT * FROM mdl_test_table1 WHERE LOWER(name) COLLATE @bin = LOWER(name2)'],
    [12, "SELECT * FROM mdl_test_table1 WHERE [name] = {name:'one'}"],
    [13, "SELECT * FROM mdl_test_table1 WHERE [name] <> {name:'one'}"],
    [14, 'SELECT * FROM mdl_test_table1 WHERE [name] = [name2]'],
];

$omeka = [
    'resource' => ['columns' => ['id' => 'INTEGER PRIMARY KEY AUTOINCREMENT', 'title' => 'unicode_ci']],
    'value' => ['columns' => ['id' => 'INTEGER PRIMARY KEY AUTOINCREMENT', 'resource_id' => 'INTEGER NOT NULL', 'property_id' => 'INTEGER NOT NULL', 'value_resource_id' => 'INTEGER',
        'value' => 'unicode_ci', 'uri' => 'unicode_ci'], 'indexes' => ['resource_ix' => ['resource_id'], 'property_ix' => ['property_id']]],
];
$exactly = static fn (string $text): string => 'SELECT r0_.id AS id_0 FROM resource r0_ LEFT JOIN value v1_ ON r0_.id = v1_.resource_id AND (v1_.property_id = 1)'
    . " WHERE (v1_.value_resource_id IN (SELECT r2_.id FROM resource r2_ WHERE [r2_.title] = {title:'$text'}) OR [v1_.value] = {value:'$text'} OR [v1_.uri] = {uri:'$text'}) GROUP BY r0_.id ORDER BY r0_.id ASC";
$notExactly = static fn (string $text): string => 'SELECT r0_.id AS id_0 FROM resource r0_ LEFT JOIN value v1_ ON r0_.id = v1_.resource_id AND (v1_.property_id = 1'
    . " AND (v1_.value_resource_id IN (SELECT r2_.id FROM resource r2_ WHERE [r2_.title] = {title:'$text'}) OR [v1_.value] = {value:'$text'} OR [v1_.uri] = {uri:'$text'})) WHERE v1_.id IS NULL GROUP BY r0_.id ORDER BY r0_.id ASC";
$property = [
    [2, "INSERT INTO resource (title) VALUES ('Jose'), ('José'), ('JOSE'), ('Josefa'), ('Strasse'), ('Straße'), (NULL)"],
    [3, "INSERT INTO `value` (resource_id, property_id, value, uri) VALUES (1, 1, 'Jose', NULL), (2, 1, 'José', NULL), (3, 1, 'JOSE', NULL), (4, 1, 'Josefa', NULL),"
        . " (5, 1, 'Strasse', NULL), (6, 1, 'Straße', NULL), (7, 1, NULL, 'https://example.org/jose'), (1, 2, 'José', NULL)"],
    [4, $exactly('jose')],
    [5, $notExactly('jose')],
    [6, $exactly('strasse')],
    [7, $notExactly('strasse')],
    [8, $exactly('https://example.org/JOSE')],
    [9, 'SELECT v0_.value AS value_0, COUNT(*) AS sclr_1 FROM value v0_ WHERE v0_.property_id = 1 GROUP BY [v0_.value] ORDER BY sclr_1 DESC, MIN(v0_.id) ASC'],
    [10, 'SELECT COUNT(DISTINCT [v0_.value]) AS sclr_0 FROM value v0_'],
];

$people = ['id' => 'INTEGER PRIMARY KEY AUTOINCREMENT', 'name' => 'unicode_ci', 'plain' => 'general_ci', 'spanish' => 'spanish_ci', 'bytes' => BIN];
$names = ['José', 'Jose', 'JOSE', 'jose ', 'Peña', 'Pena', 'Straße', 'Strasse', 'İstanbul', 'istanbul', 'cœur', 'coeur', 'Zoë'];
$texts = [
    [1, 'INSERT INTO people (name, plain, spanish, bytes) VALUES ' . implode(', ', array_map(static fn (string $name): string => "('$name', '$name', '$name', '$name')", $names))],
    [2, "SELECT id FROM people WHERE [name] = {name:'jose'} ORDER BY id"],
    [3, "SELECT id FROM people WHERE [name] <> {name:'jose'} ORDER BY id"],
    [4, "SELECT id FROM people WHERE [name] IN ({name:'pena'}, {name:'STRASSE'}, {name:'coeur'}) ORDER BY id"],
    [5, "SELECT id FROM people WHERE [name] NOT IN ({name:'pena'}, {name:'STRASSE'}, {name:'coeur'}) ORDER BY id"],
    [6, "SELECT id FROM people WHERE [plain] = {plain:'jose'} ORDER BY id"],
    [7, "SELECT id FROM people WHERE [plain] IN ({plain:'strasse'}, {plain:'istanbul'}, {plain:'coeur'}) ORDER BY id"],
    [8, "SELECT id FROM people WHERE [spanish] = {spanish:'pena'} ORDER BY id"],
    [9, "SELECT id FROM people WHERE [spanish] = {spanish:'jose'} ORDER BY id"],
    [10, "SELECT id FROM people WHERE [bytes] = {bytes:'jose'} ORDER BY id"],
    [11, "SELECT id FROM people WHERE [bytes] = {bytes:'Jose'} ORDER BY id"],
    [12, "SELECT id FROM people WHERE name = 'jose' COLLATE @bin ORDER BY id"],
    [14, 'SELECT a.id, b.id FROM people a JOIN people b ON [a.name] = [b.name] AND a.id < b.id ORDER BY a.id, b.id'],
    [15, 'SELECT MIN(id) AS first, COUNT(*) AS many FROM people GROUP BY [name] ORDER BY first'],
    [16, 'SELECT COUNT(DISTINCT [name]) AS names, COUNT(DISTINCT [plain]) AS plains, COUNT(DISTINCT [spanish]) AS spanishes, COUNT(DISTINCT [bytes]) AS all_bytes FROM people'],
    [17, 'SELECT COUNT(*) AS names FROM (SELECT DISTINCT name FROM people) AS d', 'SELECT COUNT(*) AS names FROM (SELECT name FROM people GROUP BY [name]) AS d'],
    [18, 'SELECT COUNT(*) AS both_ways FROM (SELECT name FROM people WHERE id < 4 UNION SELECT name FROM people WHERE id < 4) AS u',
        'SELECT COUNT(*) AS both_ways FROM (SELECT name FROM (SELECT name FROM people WHERE id < 4 UNION ALL SELECT name FROM people WHERE id < 4) GROUP BY [name]) AS u'],
    [19, "SELECT id FROM people WHERE [name] BETWEEN {name:'jose'} AND {name:'josé'} ORDER BY id"],
    [20, 'SELECT MAX(name) AS last, MIN(name) AS first FROM people WHERE id < 5',
        'SELECT (SELECT name FROM people WHERE id < 5 ORDER BY [name] DESC, id LIMIT 1) AS last, (SELECT name FROM people WHERE id < 5 ORDER BY [name], id LIMIT 1) AS first'],
];

return [
    'facturascripts: the reference of a product is unique whatever its case and its accents [unique]' => [
        'tables' => ['variantes' => ['columns' => $variants, 'indexes' => ['uniq_variantes_referencia' => ['referencia', true]]]],
        'drop' => [9 => [0], 10 => [3]],
        'steps' => $references,
    ],
    'facturascripts: the reference of a product is unique whatever its case and its accents [scan]' => [
        'tables' => ['variantes' => ['columns' => $variants]],
        'steps' => $references,
    ],
    'moodle: sql_equal() with and without the case and the accents [scan]' => [
        'tables' => ['mdl_test_table1' => ['columns' => $moodle]],
        'steps' => $equal,
    ],
    'moodle: sql_equal() with and without the case and the accents [indexed]' => [
        'tables' => ['mdl_test_table1' => ['columns' => $moodle, 'indexes' => ['mdl_testtabl_nam_ix' => ['name'], 'mdl_testtabl_nam2_ix' => ['name2']]]],
        'steps' => $equal,
    ],
    'omeka: a property that is exactly a text, or is not [scan]' => [
        'tables' => $omeka,
        'steps' => $property,
    ],
    'omeka: a property that is exactly a text, or is not [indexed]' => [
        'tables' => array_replace_recursive($omeka, ['value' => ['indexes' => ['value_ix' => ['value']]]]),
        'steps' => $property,
    ],
    'shared: texts are equal under the collation of their column [scan]' => [
        'tables' => ['people' => ['columns' => $people]],
        'steps' => $texts,
    ],
    'shared: texts are equal under the collation of their column [indexed]' => [
        'tables' => ['people' => ['columns' => $people, 'indexes' => ['name_ix' => ['name'], 'plain_ix' => ['plain'], 'spanish_ix' => ['spanish'], 'bytes_ix' => ['bytes']]]],
        'steps' => $texts,
    ],
    'shared: a unique key refuses what its collation takes for the same text' => [
        'tables' => ['tags' => ['columns' => ['id' => 'INTEGER PRIMARY KEY AUTOINCREMENT', 'name' => 'unicode_ci NOT NULL', 'code' => BIN . ' NOT NULL'],
            'indexes' => ['name_uix' => ['name', true], 'code_uix' => ['code', true]]]],
        'drop' => [11 => [0]],
        'steps' => [
            [1, "INSERT INTO tags (name, code) VALUES ('José', 'a')"],
            [2, "INSERT INTO tags (name, code) VALUES ('jose', 'b')"],
            [3, "INSERT INTO tags (name, code) VALUES ('JOSÉ', 'c')"],
            [4, "INSERT INTO tags (name, code) VALUES ('José ', 'd')"],
            [5, "INSERT INTO tags (name, code) VALUES ('Josefa', 'A')"],
            [6, "INSERT INTO tags (name, code) VALUES ('Josefina', 'a')"],
            [7, "INSERT OR IGNORE INTO tags (name, code) VALUES ('JOSE', 'e'), ('Pepe', 'f')"],
            [8, "INSERT INTO tags (name, code) VALUES ('jose', 'g') ON CONFLICT DO UPDATE SET code = 'h'"],
            [9, "REPLACE INTO tags (name, code) VALUES ('JOSEFA', 'i')"],
            [10, "UPDATE tags SET name = 'pepe' WHERE [name] = {name:'josé'}"],
            [11, 'SELECT id, name, code FROM tags ORDER BY id'],
        ],
    ],
    'shared: two literals are equal under the collation of the connection' => [
        // What PDO gets from MySQL 8.4 with charset=utf8mb4 in the DSN, as the answers were recorded.
        'connection' => 'general_ci',
        'tables' => [],
        'steps' => [
            [0, "SELECT {@:'José'} = {@:'jose'} AS accent, {@:'a'} = {@:'A'} AS letter_case, {@:'ß'} = {@:'ss'} AS sharp_s, {@:'œ'} = {@:'oe'} AS ligature, {@:'ı'} = {@:'i'} AS dotless, {@:'a '} = {@:'a'} AS space_after"],
            [1, "SELECT {@unicode_ci:'José'} = {@unicode_ci:'jose'} AS accent, {@unicode_ci:'ß'} = {@unicode_ci:'ss'} AS sharp_s, {@general_ci:'ß'} = {@general_ci:'s'} AS general_sharp_s,"
                . " {@spanish_ci:'ñ'} = {@spanish_ci:'n'} AS spanish, {@unicode_ci:'a '} = {@unicode_ci:'a'} AS space_after, {@bin:'a'} = {@bin:'A'} AS bytes"],
            // The two LIKE are given as the servers answer them.
            [2, "SELECT 1 AS accent, 0 AS sharp_s, (({@:'José'} > {@:'jose'}) - ({@:'José'} < {@:'jose'})) AS compared, CASE {@:'JOSÉ'} WHEN {@:'x'} THEN 1 WHEN {@:'jose'} THEN 2 ELSE 0 END AS position"],
        ],
    ],
    'shared: the database is the same after it is opened again' => [
        'tables' => ['kept' => ['columns' => ['id' => 'INTEGER PRIMARY KEY AUTOINCREMENT', 'name' => 'unicode_ci NOT NULL', 'code' => BIN, 'amount' => 'REAL NOT NULL DEFAULT 0'],
            'indexes' => ['name_uix' => ['name', true]]]],
        'steps' => [
            [null, "INSERT INTO kept (name, code, amount) VALUES ('José', 'a', 12.5), ('Pena', 'A', 0.1)"],
            '-- reconnect',
            [7, "INSERT INTO kept (name) VALUES ('jose')"],
        ],
    ],
];
