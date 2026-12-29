<?php

declare(strict_types=1);

/**
 * What the three applications have in common, reduced to tables of a few columns: how texts compare under each
 * collation, what a write tells its caller, and what is still there after the database is opened again.
 */
$people = 'CREATE TABLE people (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(40) COLLATE utf8mb4_unicode_ci, plain VARCHAR(40) COLLATE utf8mb4_general_ci,'
    . ' spanish VARCHAR(40) COLLATE utf8mb4_spanish_ci, bytes VARCHAR(40) COLLATE utf8mb4_bin{key}) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
$names = ['José', 'Jose', 'JOSE', 'jose ', 'Peña', 'Pena', 'Straße', 'Strasse', 'İstanbul', 'istanbul', 'cœur', 'coeur', 'Zoë'];
$insertPeople = 'INSERT INTO people (name, plain, spanish, bytes) VALUES ' . implode(', ', array_map(static fn (string $name): string => "('$name', '$name', '$name', '$name')", $names));
$counters = 'CREATE TABLE counters (id INT AUTO_INCREMENT PRIMARY KEY, k VARCHAR(20) NOT NULL, v INT NOT NULL DEFAULT 0, UNIQUE KEY k (k)) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

return [
    'texts are equal under the collation of their column' => [
        'origin' => 'Shared: utf8mb4_unicode_ci is the collation of Moodle and Omeka S, and the other ones are what a site may have chosen',
        'gaps' => ['unicode-equality', 'trailing-spaces', 'text-functions'],
        'variants' => [
            'scan' => ['{key}' => ''],
            'indexed' => ['{key}' => ', KEY name_ix (name), KEY plain_ix (plain), KEY spanish_ix (spanish), KEY bytes_ix (bytes)'],
        ],
        'steps' => [
            $people,
            $insertPeople,
            "SELECT id FROM people WHERE name = 'jose' ORDER BY id",
            "SELECT id FROM people WHERE name <> 'jose' ORDER BY id",
            "SELECT id FROM people WHERE name IN ('pena', 'STRASSE', 'coeur') ORDER BY id",
            "SELECT id FROM people WHERE name NOT IN ('pena', 'STRASSE', 'coeur') ORDER BY id",
            "SELECT id FROM people WHERE plain = 'jose' ORDER BY id",
            "SELECT id FROM people WHERE plain IN ('strasse', 'istanbul', 'coeur') ORDER BY id",
            "SELECT id FROM people WHERE spanish = 'pena' ORDER BY id",
            "SELECT id FROM people WHERE spanish = 'jose' ORDER BY id",
            "SELECT id FROM people WHERE bytes = 'jose' ORDER BY id",
            "SELECT id FROM people WHERE bytes = 'Jose' ORDER BY id",
            "SELECT id FROM people WHERE name = 'jose' COLLATE utf8mb4_bin ORDER BY id",
            "SELECT id FROM people WHERE name LIKE 'jos_' ORDER BY id",
            'SELECT a.id, b.id FROM people a JOIN people b ON a.name = b.name AND a.id < b.id ORDER BY a.id, b.id',
            'SELECT MIN(id) AS first, COUNT(*) AS many FROM people GROUP BY name ORDER BY first',
            'SELECT COUNT(DISTINCT name) AS names, COUNT(DISTINCT plain) AS plains, COUNT(DISTINCT spanish) AS spanishes, COUNT(DISTINCT bytes) AS all_bytes FROM people',
            'SELECT COUNT(*) AS names FROM (SELECT DISTINCT name FROM people) AS d',
            'SELECT COUNT(*) AS both_ways FROM (SELECT name FROM people WHERE id < 4 UNION SELECT name FROM people WHERE id < 4) AS u',
            "SELECT id FROM people WHERE name BETWEEN 'jose' AND 'josé' ORDER BY id",
            'SELECT MAX(name) AS last, MIN(name) AS first FROM people WHERE id < 5',
        ],
    ],
    'a unique key refuses what its collation takes for the same text' => [
        'origin' => 'Shared: mdl_user.username, the titles of Omeka S vocabularies and the references of FacturaScripts are all unique texts',
        'gaps' => ['unicode-equality', 'trailing-spaces', 'upsert-affected-rows', 'refused-row-id'],
        'steps' => [
            'CREATE TABLE tags (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(40) NOT NULL, code VARCHAR(40) COLLATE utf8mb4_bin NOT NULL, UNIQUE KEY name_uix (name), UNIQUE KEY code_uix (code))'
                . ' DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            "INSERT INTO tags (name, code) VALUES ('José', 'a')",
            "INSERT INTO tags (name, code) VALUES ('jose', 'b')",
            "INSERT INTO tags (name, code) VALUES ('JOSÉ', 'c')",
            "INSERT INTO tags (name, code) VALUES ('José ', 'd')",
            "INSERT INTO tags (name, code) VALUES ('Josefa', 'A')",
            "INSERT INTO tags (name, code) VALUES ('Josefina', 'a')",
            "INSERT IGNORE INTO tags (name, code) VALUES ('JOSE', 'e'), ('Pepe', 'f')",
            "INSERT INTO tags (name, code) VALUES ('jose', 'g') ON DUPLICATE KEY UPDATE code = 'h'",
            "REPLACE INTO tags (name, code) VALUES ('JOSEFA', 'i')",
            "UPDATE tags SET name = 'pepe' WHERE name = 'josé'",
            'SELECT id, name, code FROM tags ORDER BY id',
        ],
    ],
    'two literals are equal under the collation of the connection' => [
        'origin' => 'Shared: a comparison without a column, which MySQL 8.4 makes with utf8mb4_0900_ai_ci and MariaDB 11.8 with utf8mb4_uca1400_ai_ci',
        'gaps' => ['unicode-equality', 'trailing-spaces', 'text-functions'],
        'steps' => [
            "SELECT 'José' = 'jose' AS accent, 'a' = 'A' AS letter_case, 'ß' = 'ss' AS sharp_s, 'œ' = 'oe' AS ligature, 'ı' = 'i' AS dotless, 'a ' = 'a' AS space_after",
            "SELECT 'José' = 'jose' COLLATE utf8mb4_unicode_ci AS accent, 'ß' = 'ss' COLLATE utf8mb4_unicode_ci AS sharp_s, 'ß' = 's' COLLATE utf8mb4_general_ci AS general_sharp_s,"
                . " 'ñ' = 'n' COLLATE utf8mb4_spanish_ci AS spanish, 'a ' = 'a' COLLATE utf8mb4_unicode_ci AS space_after, 'a' = 'A' COLLATE utf8mb4_bin AS bytes",
            "SELECT 'José' LIKE 'jose' AS accent, 'Straße' LIKE 'strasse' AS sharp_s, STRCMP('José', 'jose') AS compared, FIELD('JOSÉ', 'x', 'jose') AS position",
        ],
    ],
    'what a write tells its caller' => [
        'origin' => 'Shared: mysqli::$affected_rows and $insert_id, PDOStatement::rowCount() and LAST_INSERT_ID() after each kind of write',
        'gaps' => ['affected-rows', 'insert-id', 'row-count'],
        'steps' => [
            $counters,
            "INSERT INTO counters (k, v) VALUES ('a', 1)",
            'SELECT LAST_INSERT_ID() AS id',
            "INSERT INTO counters (k, v) VALUES ('b', 1), ('c', 1), ('d', 1)",
            'SELECT LAST_INSERT_ID() AS id',
            // The same value again, another one, and two rows of which one changes.
            "UPDATE counters SET v = 1 WHERE k = 'a'",
            "UPDATE counters SET v = 2 WHERE k = 'a'",
            "UPDATE counters SET v = 2 WHERE k IN ('a', 'b')",
            'SELECT ROW_COUNT() AS changed',
            "UPDATE counters SET v = v WHERE k = 'none'",
            "DELETE FROM counters WHERE k = 'none'",
            "DELETE FROM counters WHERE k = 'd'",
            // An id that the row brings does not move LAST_INSERT_ID().
            "INSERT INTO counters (id, k, v) VALUES (100, 'h', 1)",
            'SELECT LAST_INSERT_ID() AS id',
            "INSERT INTO counters (id, k, v) VALUES (NULL, 'i', 1), (200, 'j', 1), (NULL, 'l', 1)",
            'SELECT LAST_INSERT_ID() AS id',
            "INSERT INTO counters (k, v) VALUES ('a', 1)",
            'SELECT LAST_INSERT_ID() AS id',
            "INSERT INTO counters (k, v) SELECT CONCAT(k, k), v FROM counters WHERE k IN ('a', 'b')",
            'SELECT LAST_INSERT_ID() AS id',
            'SELECT id, k, v FROM counters ORDER BY id',
        ],
    ],
    'an upsert tells whether it inserted, changed or left the row' => [
        'origin' => 'Shared: INSERT … ON DUPLICATE KEY UPDATE, REPLACE and INSERT IGNORE, as the caches and the settings of the three applications write',
        'gaps' => ['upsert-affected-rows', 'insert-id'],
        'steps' => [
            $counters,
            "INSERT INTO counters (k, v) VALUES ('a', 1), ('b', 1)",
            // It changes the row, leaves it as it was, and inserts one.
            "INSERT INTO counters (k, v) VALUES ('a', 5) ON DUPLICATE KEY UPDATE v = VALUES(v)",
            'SELECT LAST_INSERT_ID() AS id',
            "INSERT INTO counters (k, v) VALUES ('a', 5) ON DUPLICATE KEY UPDATE v = VALUES(v)",
            "INSERT INTO counters (k, v) VALUES ('z', 9) ON DUPLICATE KEY UPDATE v = VALUES(v)",
            'SELECT LAST_INSERT_ID() AS id',
            "INSERT INTO counters (k, v) VALUES ('a', 6), ('y', 9) ON DUPLICATE KEY UPDATE v = VALUES(v)",
            'SELECT LAST_INSERT_ID() AS id',
            "INSERT INTO counters (k, v) VALUES ('a', 7) ON DUPLICATE KEY UPDATE v = VALUES(v), id = LAST_INSERT_ID(id)",
            'SELECT LAST_INSERT_ID() AS id',
            "INSERT INTO counters (k, v) VALUES ('b', 1) ON DUPLICATE KEY UPDATE v = v + 1",
            "REPLACE INTO counters (k, v) VALUES ('a', 8)",
            'SELECT LAST_INSERT_ID() AS id',
            "REPLACE INTO counters (k, v) VALUES ('new', 8)",
            "REPLACE INTO counters (id, k, v) VALUES (2, 'b', 1)",
            "INSERT IGNORE INTO counters (k, v) VALUES ('b', 3)",
            'SELECT LAST_INSERT_ID() AS id',
            "INSERT IGNORE INTO counters (k, v) VALUES ('b', 3), ('w', 3)",
            'SELECT LAST_INSERT_ID() AS id',
            'SELECT id, k, v FROM counters ORDER BY id',
        ],
    ],
    'an id that a transaction took is not given again' => [
        'origin' => 'Shared: a request that fails after an INSERT, and the next one',
        'gaps' => ['insert-id'],
        'steps' => [
            $counters,
            "INSERT INTO counters (k) VALUES ('a')",
            'START TRANSACTION',
            "INSERT INTO counters (k) VALUES ('b')",
            'ROLLBACK',
            "INSERT INTO counters (k) VALUES ('c')",
            'SELECT LAST_INSERT_ID() AS id',
            "INSERT INTO counters (k) VALUES ('c')",
            "INSERT INTO counters (k) VALUES ('d')",
            'SELECT id, k FROM counters ORDER BY id',
        ],
    ],
    'a write to a temporary table' => [
        'origin' => 'Shared: Moodle and the reports of FacturaScripts plugins fill temporary tables',
        'gaps' => ['upsert-affected-rows', 'affected-rows'],
        'steps' => [
            'CREATE TEMPORARY TABLE scratch (id INT AUTO_INCREMENT PRIMARY KEY, k VARCHAR(10) UNIQUE, v INT)',
            "INSERT INTO scratch (k, v) VALUES ('a', 1), ('b', 2)",
            "INSERT INTO scratch (k, v) VALUES ('a', 3) ON DUPLICATE KEY UPDATE v = VALUES(v)",
            'SELECT LAST_INSERT_ID() AS id',
            "UPDATE scratch SET v = 3 WHERE k = 'a'",
            'SELECT id, k, v FROM scratch ORDER BY id',
        ],
    ],
    'the database is the same after it is opened again' => [
        'origin' => 'Shared: a Playground keeps the SQLite file of a site in the browser, and reads it again at the next visit',
        'gaps' => ['unicode-equality', 'decimal-display', 'result-types', 'insert-id', 'refused-row-id'],
        'steps' => [
            'CREATE TABLE kept (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(10) COLLATE utf8mb4_unicode_ci NOT NULL, code VARCHAR(10) COLLATE utf8mb4_bin, amount DECIMAL(10,2) NOT NULL DEFAULT 0,'
                . ' raw VARBINARY(8), shape GEOMETRY, UNIQUE KEY name_uix (name)) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            "INSERT INTO kept (name, code, amount, raw, shape) VALUES ('José', 'a', 12.50, x'00FF10', ST_GeomFromText('POINT(1 2)')), ('Pena', 'A', 0.10, NULL, NULL)",
            'START TRANSACTION',
            "INSERT INTO kept (name) VALUES ('lost')",
            '-- reconnect',
            'SELECT id, name, code, amount, raw, ST_AsText(shape) AS shape FROM kept ORDER BY id',
            "SELECT COLUMN_NAME, DATA_TYPE, CHARACTER_MAXIMUM_LENGTH, NUMERIC_SCALE, COLLATION_NAME FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'kept' ORDER BY ORDINAL_POSITION",
            "INSERT INTO kept (name) VALUES ('jose')",
            "INSERT INTO kept (name) VALUES ('Much too long a name')",
            "INSERT INTO kept (name, code) VALUES ('Zoë', 'a')",
            'SELECT LAST_INSERT_ID() AS id',
            "SELECT id FROM kept WHERE name = 'pena' OR code = 'a' ORDER BY id",
            '-- reconnect',
            'SELECT LAST_INSERT_ID() AS id',
            'SELECT id, name, SUM(amount) AS total FROM kept GROUP BY id, name ORDER BY id',
        ],
    ],
    'bytes, NULL and rows that repeat come back as they are' => [
        'origin' => 'Shared: the hashes of mdl_files and of the media of Omeka S, and any list without an ORDER BY',
        'steps' => [
            'CREATE TABLE blobs (id INT AUTO_INCREMENT PRIMARY KEY, hash VARBINARY(20), body BLOB, label VARCHAR(20), n INT) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            "INSERT INTO blobs (hash, body, label, n) VALUES (x'DA39A3EE5E6B4B0D3255BFEF95601890AFD80709', x'00010203FF', 'a', 1), (x'00', '', '', 0), (NULL, NULL, NULL, NULL),"
                . " (x'DA39A3EE5E6B4B0D3255BFEF95601890AFD80709', x'00010203FF', 'a', 1), (x'C3A9', 'é', 'é', 2)",
            'SELECT hash, body, label, n FROM blobs',
            'SELECT HEX(hash) AS hex, LENGTH(hash) AS bytes, LENGTH(body) AS body_bytes, CHAR_LENGTH(label) AS chars FROM blobs ORDER BY id',
            'SELECT label, n FROM blobs WHERE n IS NULL OR label IS NULL',
            "SELECT id FROM blobs WHERE hash = x'DA39A3EE5E6B4B0D3255BFEF95601890AFD80709' ORDER BY id",
            'SELECT label FROM blobs UNION ALL SELECT label FROM blobs',
            'SELECT n, COUNT(*) AS many, COUNT(n) AS with_n, COUNT(DISTINCT label) AS labels FROM blobs GROUP BY n',
            'SELECT COALESCE(label, \'none\') AS label, IFNULL(n, -1) AS n, n IS NULL AS missing, NULLIF(n, 1) AS not_one FROM blobs ORDER BY id',
        ],
    ],
    'the names and the types of the columns of a result' => [
        'origin' => 'Shared: the keys of the rows that mysqli and PDO give, which the applications read by name',
        'gaps' => ['result-types', 'decimal-display'],
        'steps' => [
            'CREATE TABLE notes (id INT AUTO_INCREMENT PRIMARY KEY, title VARCHAR(40), score DOUBLE, price DECIMAL(8,2), seen TINYINT(1), made DATETIME) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            "INSERT INTO notes (title, score, price, seen, made) VALUES ('a', 1.5, 2.50, 1, '2024-01-05 10:00:00'), ('b', 2, 3, 0, '2024-02-29 23:59:59')",
            'SELECT id, title, score, price, seen, made FROM notes ORDER BY id',
            "SELECT COUNT(*), MAX(id), SUM(id), AVG(id), SUM(score), SUM(price), 'x', 1 + 1, id * 2, n.title, n.title AS t, UPPER(title), NULL, id = 1, score > 1 FROM notes n GROUP BY id ORDER BY id",
            'SELECT COUNT(*) AS total, MIN(made) AS first, DATE(made) AS day, YEAR(made) AS year, CONCAT(title, id) AS code, CAST(id AS CHAR) AS text, id / 2 AS half, id DIV 2 AS whole FROM notes GROUP BY id ORDER BY id',
            'SELECT * FROM notes WHERE id = 0',
            'SELECT n.*, m.id FROM notes n JOIN notes m ON m.id = n.id ORDER BY n.id',
        ],
    ],
];
