<?php

declare(strict_types=1);

/**
 * Texts under the collation of their column, where the scenarios of shared.php do not look: each collation that
 * has a table of keys, a collation that the statement names, the statements that change a table, and what is
 * computed from a column.
 *
 * Without "mysql_collations" the engine compares them as release 0.3.0 does, which baseline.json tells. With it,
 * collations.json tells what is left.
 */

$words = 'CREATE TABLE words (id INT PRIMARY KEY, general VARCHAR(20) COLLATE utf8mb4_general_ci, unicode VARCHAR(20) COLLATE utf8mb4_unicode_ci,'
    . ' newer VARCHAR(20) COLLATE utf8mb4_unicode_520_ci, spanish VARCHAR(20) COLLATE utf8mb4_spanish_ci, bytes VARCHAR(20) COLLATE utf8mb4_bin{key}) DEFAULT CHARSET=utf8mb4';
$insertWords = 'INSERT INTO words VALUES ' . implode(', ', array_map(
    static fn (int $id, string $word): string => '(' . $id . str_repeat(", '" . $word . "'", 5) . ')',
    range(1, 9),
    ['Straße', 'STRASSE', 'strase', 'Peña', 'pena ', '😀', '😁', 'cœur', 'COEUR'],
));

$authors = 'CREATE TABLE authors (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(40) NOT NULL, code VARCHAR(40) COLLATE utf8mb4_bin NOT NULL) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
$insertAuthors = "INSERT INTO authors (name, code) VALUES ('José', 'Abc'), ('jose ', 'abc'), ('JOSE', 'ABC '), ('Peña', 'x')";

return [
    'each collation takes its own texts for the same one' => [
        'origin' => 'Shared: utf8mb4_unicode_520_ci is the collation of the FacturaScripts installer, utf8mb4_general_ci the one of an old site, and the others what a site may have chosen',
        'gaps' => ['unicode-equality', 'trailing-spaces'],
        'variants' => [
            'scan' => ['{key}' => ''],
            'indexed' => ['{key}' => ', KEY general_ix (general), KEY unicode_ix (unicode), KEY newer_ix (newer), KEY spanish_ix (spanish), KEY bytes_ix (bytes)'],
        ],
        'steps' => [
            $words,
            $insertWords,
            "SELECT id FROM words WHERE general = 'strasse' ORDER BY id",
            "SELECT id FROM words WHERE general = 'STRASE' ORDER BY id",
            "SELECT id FROM words WHERE unicode = 'strasse' ORDER BY id",
            "SELECT id FROM words WHERE newer = 'strasse' ORDER BY id",
            "SELECT id FROM words WHERE spanish = 'PENA' ORDER BY id",
            "SELECT id FROM words WHERE unicode = 'PENA' ORDER BY id",
            "SELECT id FROM words WHERE bytes = 'pena' ORDER BY id",
            "SELECT id FROM words WHERE general = '😀' ORDER BY id",
            "SELECT id FROM words WHERE unicode = '😀' ORDER BY id",
            "SELECT id FROM words WHERE newer = '😀' ORDER BY id",
            "SELECT id FROM words WHERE general IN ('coeur', 'x') ORDER BY id",
            "SELECT id FROM words WHERE unicode IN ('coeur', 'x') ORDER BY id",
            "SELECT id FROM words WHERE newer <> 'coeur' AND id > 5 ORDER BY id",
            'SELECT COUNT(DISTINCT general) AS generals, COUNT(DISTINCT unicode) AS unicodes, COUNT(DISTINCT newer) AS newers, COUNT(DISTINCT spanish) AS spanishes, COUNT(DISTINCT bytes) AS all_bytes FROM words',
            'SELECT MIN(id) AS first, COUNT(*) AS many FROM words GROUP BY general ORDER BY first',
            'SELECT MIN(id) AS first, COUNT(*) AS many FROM words GROUP BY newer ORDER BY first',
            'SELECT a.id, b.id FROM words a JOIN words b ON a.spanish = b.spanish AND a.id < b.id ORDER BY a.id, b.id',
            'SELECT a.id, b.id FROM words a JOIN words b ON a.unicode = b.bytes AND a.id <> b.id ORDER BY a.id, b.id',
        ],
    ],
    'a collation that the statement names' => [
        'origin' => 'Moodle 5.2, mysqli_native_moodle_database::sql_equal(), and Doctrine DBAL 2 in Omeka S, which name a collation for one comparison',
        'gaps' => ['unicode-equality', 'trailing-spaces'],
        'steps' => [
            $authors,
            $insertAuthors,
            "SELECT id FROM authors WHERE name COLLATE utf8mb4_bin = 'jose' ORDER BY id",
            "SELECT id FROM authors WHERE name COLLATE utf8mb4_general_ci = 'JOSÉ' ORDER BY id",
            "SELECT id FROM authors WHERE LOWER(name) COLLATE utf8mb4_bin = LOWER('JOSE') ORDER BY id",
            "SELECT id FROM authors WHERE code COLLATE utf8mb4_unicode_ci = 'abc' ORDER BY id",
            "SELECT id FROM authors WHERE code = 'ÁBC' COLLATE utf8mb4_general_ci ORDER BY id",
            "SELECT id FROM authors WHERE name COLLATE utf8mb4_spanish_ci IN ('pena', 'JOSÉ') ORDER BY id",
            'SELECT MIN(id) AS first, COUNT(*) AS many FROM authors GROUP BY name COLLATE utf8mb4_bin ORDER BY first',
            'SELECT MIN(id) AS first, COUNT(*) AS many FROM authors GROUP BY code COLLATE utf8mb4_unicode_ci ORDER BY first',
            'SELECT COUNT(DISTINCT name COLLATE utf8mb4_bin) AS names, COUNT(DISTINCT code COLLATE utf8mb4_general_ci) AS codes FROM authors',
        ],
    ],
    'a table that changes keeps the collation of its columns' => [
        'origin' => 'Moodle 5.2, xmldb and its temporary tables; Omeka S 4.2, the migrations of Doctrine; FacturaScripts 2026.85, DbUpdater',
        'gaps' => ['unicode-equality', 'trailing-spaces', 'alter-affected-rows', 'refused-row-id'],
        'steps' => [
            'CREATE TABLE notes (id INT AUTO_INCREMENT PRIMARY KEY, title VARCHAR(40) NOT NULL, slug VARCHAR(40) COLLATE utf8mb4_bin NOT NULL, UNIQUE KEY title_uix (title)) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            "INSERT INTO notes (title, slug) VALUES ('Café', 'cafe'), ('Té', 'te ')",
            "ALTER TABLE notes ADD COLUMN author VARCHAR(40) NOT NULL DEFAULT 'Ana'",
            "INSERT INTO notes (title, slug, author) VALUES ('cafe', 'other', 'ana')",
            "SELECT id FROM notes WHERE author = 'ÁNA ' ORDER BY id",
            "SELECT id FROM notes WHERE slug = 'te' ORDER BY id",
            "SELECT id FROM notes WHERE slug = 'CAFE' ORDER BY id",
            'ALTER TABLE notes MODIFY slug VARCHAR(40) NOT NULL',
            "SELECT id FROM notes WHERE slug = 'CAFÉ' ORDER BY id",
            'ALTER TABLE notes ADD UNIQUE KEY slug_uix (slug)',
            "INSERT INTO notes (title, slug) VALUES ('Mate', 'CAFE')",
            'CREATE TABLE copies LIKE notes',
            'INSERT INTO copies (title, slug, author) SELECT title, slug, author FROM notes',
            "INSERT INTO copies (title, slug) VALUES ('TE', 'mate')",
            'CREATE TABLE picked AS SELECT title, slug FROM notes',
            "SELECT COUNT(*) AS found FROM picked WHERE title = 'CAFE' OR slug = 'té'",
            'RENAME TABLE notes TO pages',
            "SELECT id FROM pages WHERE title = 'cafe ' ORDER BY id",
            'ALTER TABLE pages MODIFY title VARCHAR(40) COLLATE utf8mb4_bin NOT NULL',
            "INSERT INTO pages (title, slug) VALUES ('cafe', 'again')",
            "INSERT INTO pages (title, slug) VALUES ('Café ', 'padded')",
            "SELECT COLUMN_NAME, COLLATION_NAME FROM information_schema.columns WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pages' AND COLLATION_NAME IS NOT NULL ORDER BY ORDINAL_POSITION",
            'SELECT id, title, slug FROM pages ORDER BY id',
        ],
    ],
    'a table without a text column gets one' => [
        'origin' => 'Shared: a table of ids, dates or JSON that a later version of the application adds a name to, as the upgrades of the three do',
        'gaps' => ['unicode-equality', 'refused-row-id'],
        'variants' => [
            'a date' => ['{columns}' => 'made DATETIME'],
            'JSON' => ['{columns}' => 'doc JSON'],
            'dates and a number' => ['{columns}' => 'd DATE, t TIME, y YEAR, m DECIMAL(10,2)'],
        ],
        'steps' => [
            'CREATE TABLE onlydate (id INT AUTO_INCREMENT PRIMARY KEY, {columns})',
            'ALTER TABLE onlydate ADD COLUMN name VARCHAR(50) COLLATE utf8mb4_unicode_ci, ADD UNIQUE KEY name_ux (name)',
            "INSERT INTO onlydate (name) VALUES ('José'), ('jose')",
            "INSERT INTO onlydate (name) VALUES ('José')",
            "SELECT name FROM onlydate WHERE name = 'JOSE ' ORDER BY id",
        ],
    ],
    'what is computed from a text column' => [
        'origin' => 'Shared: Moodle compares LOWER() and CONCAT() of its columns, and the three sort, group and filter what a subquery gives',
        'gaps' => ['unicode-equality', 'trailing-spaces', 'text-functions'],
        'steps' => [
            $authors,
            $insertAuthors,
            "SELECT id FROM authors WHERE CONCAT(name, '') = 'jose' ORDER BY id",
            "SELECT id FROM authors WHERE TRIM(name) = 'JOSÉ' ORDER BY id",
            "SELECT id FROM authors WHERE COALESCE(name, '') = 'jose' ORDER BY id",
            "SELECT id FROM authors WHERE UPPER(code) = 'abc' ORDER BY id",
            "SELECT COUNT(*) AS found FROM (SELECT name FROM authors) AS s WHERE s.name = 'jose'",
            'SELECT COUNT(*) AS names FROM (SELECT name FROM authors UNION SELECT name FROM authors) AS u',
            "SELECT id, CASE name WHEN 'jose' THEN 'same' ELSE 'other' END AS which FROM authors ORDER BY id",
            "SELECT id FROM authors WHERE name > 'josd' AND name < 'josf' ORDER BY id",
            "SELECT id FROM authors WHERE name BETWEEN 'JOSE' AND 'josé' ORDER BY id",
            "SELECT id, STRCMP(name, 'jose') AS compared, FIELD(name, 'x', 'JOSÉ') AS position FROM authors ORDER BY id",
            "SELECT id FROM authors WHERE FIND_IN_SET(name, 'x,JOSÉ') ORDER BY id",
            "SELECT id, FIELD(code, 'x  ', 'Abc ') AS position FROM authors ORDER BY id",
            "SELECT id FROM authors WHERE name LIKE 'jos%' ORDER BY id",
            "SELECT id FROM authors WHERE code LIKE 'abc%' ORDER BY id",
            'SELECT id FROM authors ORDER BY name, id',
        ],
    ],
    'a text column next to one of another collation' => [
        'origin' => 'Shared: a comparison or a join of two columns that the application and one of its plugins declare with other collations',
        'gaps' => ['unicode-equality', 'trailing-spaces'],
        'steps' => [
            'CREATE TABLE people (id INT PRIMARY KEY, name VARCHAR(40), code VARCHAR(40) COLLATE utf8mb4_bin, old VARCHAR(40) CHARACTER SET latin1) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            "INSERT INTO people VALUES (1, 'José', 'jose', 'jose'), (2, 'jose ', 'jose ', 'José'), (3, 'JOSE', 'JOSE', 'JOSE'), (4, 'jose', 'José', 'x')",
            'SELECT id FROM people WHERE name = code ORDER BY id',
            'SELECT id FROM people WHERE code = name ORDER BY id',
            'SELECT a.id, b.id FROM people a JOIN people b ON a.name = b.code ORDER BY a.id, b.id',
            'SELECT a.id, b.id FROM people a JOIN people b ON a.code = b.name ORDER BY a.id, b.id',
            'SELECT id FROM people WHERE name IN (SELECT code FROM people WHERE id = 3) ORDER BY id',
            'SELECT COUNT(*) AS texts FROM (SELECT name FROM people UNION SELECT code FROM people) AS u',
            'SELECT id FROM people WHERE name = old ORDER BY id',
            'SELECT id FROM people WHERE old = name ORDER BY id',
            "SELECT COUNT(*) AS texts FROM (SELECT name FROM people UNION SELECT 'JOSE') AS u",
            "SELECT COUNT(*) AS texts FROM (SELECT 'JOSE' AS name UNION SELECT name FROM people) AS u",
        ],
    ],
    'which letter comes first' => [
        'origin' => 'Shared: a list from one letter to another, and the first and the last name of a table',
        'gaps' => ['letter-order'],
        'steps' => [
            'CREATE TABLE letters (id INT PRIMARY KEY, name VARCHAR(20), spanish VARCHAR(20) COLLATE utf8mb4_spanish_ci, newer VARCHAR(20) COLLATE utf8mb4_0900_ai_ci) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'INSERT INTO letters VALUES ' . implode(', ', array_map(
                static fn (int $id, string $word): string => '(' . $id . str_repeat(", '" . $word . "'", 3) . ')',
                range(1, 12),
                ['ñu', 'o', 'nz', 'ø', 'p', 'đ', 'e', 'ł', 'æ', 'ð', 'é', 'z'],
            )),
            "SELECT id FROM letters WHERE name > 'z' ORDER BY id",
            "SELECT id FROM letters WHERE name < 'o' ORDER BY id",
            "SELECT id FROM letters WHERE name BETWEEN 'n' AND 'p' ORDER BY id",
            "SELECT id FROM letters WHERE spanish BETWEEN 'n' AND 'p' ORDER BY id",
            "SELECT id FROM letters WHERE newer BETWEEN 'n' AND 'p' ORDER BY id",
            'SELECT MIN(name) AS first, MAX(name) AS last, MIN(newer) AS newer_first, MAX(newer) AS newer_last FROM letters',
        ],
    ],
    'a row that a unique key refuses takes an id' => [
        'origin' => 'Shared: a row that is inserted after a unique key refused another one, which with the collations of MySQL happens where it did not',
        'gaps' => ['refused-row-id'],
        'steps' => [
            'CREATE TABLE codes (id INT AUTO_INCREMENT PRIMARY KEY, code VARCHAR(20) NOT NULL, UNIQUE KEY code_uix (code)) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            "INSERT INTO codes (code) VALUES ('a')",
            "INSERT INTO codes (code) VALUES ('a')",
            "INSERT INTO codes (code) VALUES ('b')",
            "INSERT IGNORE INTO codes (code) VALUES ('b')",
            "INSERT INTO codes (code) VALUES ('c')",
            'SELECT id, code FROM codes ORDER BY id',
        ],
    ],
];
