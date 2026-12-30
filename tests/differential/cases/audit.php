<?php

declare(strict_types=1);

/**
 * What the audits of Omeka S and FacturaScripts on the engine found that no other file asks, each reduced to a few
 * statements. The tables and the values are made up, and each scenario names the case of the audit that it came from.
 * What the audit of Moodle found is in moodle.php and shared.php.
 *
 * The time is never an answer of its own, which would not be the same twice: it is compared with CURDATE(), or its length is.
 */
$lines = 'order_lines (id INT PRIMARY KEY, order_id INT, CONSTRAINT lines_order FOREIGN KEY (order_id) REFERENCES orders (id))';

return [
    'seed rows that take the day from a bare CURRENT_DATE' => [
        'origin' => 'A FacturaScripts plugin that inserts its seed rows with a bare CURRENT_DATE, and the other words that MySQL has for the time now',
        'steps' => [
            // Columns may have the name of one of the words, and then they are quoted.
            'CREATE TABLE fees (id INT PRIMARY KEY, name VARCHAR(30), since DATE, hour TIME, stamp DATETIME, `CURRENT_DATE` INT, `utc_date` VARCHAR(20))',
            "INSERT INTO fees (id, name, since, hour, stamp, `CURRENT_DATE`, `utc_date`) VALUES (1, 'general', CURRENT_DATE, CURRENT_TIME, CURRENT_TIMESTAMP, 7, 'UTC_DATE')",
            "INSERT INTO fees (id, name, since, hour, stamp) VALUES (2, 'reduced', UTC_DATE, UTC_TIME, UTC_TIMESTAMP), (3, 'old', '2001-02-03', '04:05:06', '2001-02-03 04:05:06')",
            "INSERT INTO fees (id, name, since, hour, stamp) VALUES (4, 'calls', CURRENT_DATE(), CURRENT_TIME(), UTC_TIMESTAMP()), (5, 'more calls', UTC_DATE(), CURTIME(), SYSDATE()),"
                . " (6, 'local', CURDATE(), UTC_TIME(), LOCALTIMESTAMP)",
            'INSERT INTO fees (id, name, since, hour, stamp) SELECT id + 10, name, CURRENT_DATE, CURRENT_TIME, UTC_TIMESTAMP FROM fees WHERE since < CURRENT_DATE',
            "INSERT INTO fees (id, name, since) SELECT 20, 'no table', UTC_DATE",
            'SELECT id, name, since = CURDATE() AS today, LENGTH(since) AS day, LENGTH(hour) AS hour, LENGTH(stamp) AS stamp, stamp >= since AS later, `CURRENT_DATE`, `utc_date` FROM fees ORDER BY id',
            'UPDATE fees SET since = CURRENT_DATE, hour = UTC_TIME, stamp = UTC_TIMESTAMP, `CURRENT_DATE` = 8 WHERE id = 3 AND since < CURRENT_DATE',
            'UPDATE fees SET `CURRENT_DATE` = `CURRENT_DATE` + 1, since = CURRENT_DATE WHERE id = 3',
            'SELECT id, `CURRENT_DATE`, since = CURRENT_DATE AS today, LENGTH(hour) AS hour, LENGTH(stamp) AS stamp FROM fees WHERE `CURRENT_DATE` IS NOT NULL ORDER BY id',
            'SELECT COUNT(*) AS total FROM fees WHERE since = CURRENT_DATE AND since = UTC_DATE AND since <= UTC_TIMESTAMP AND hour IS NOT NULL',
            'SELECT COUNT(*) AS total FROM fees WHERE stamp <= CURRENT_TIMESTAMP AND stamp > CURRENT_DATE - INTERVAL 1 DAY AND since < CURRENT_DATE + INTERVAL 1 DAY',
            'SELECT CURRENT_DATE = CURDATE() AS a, UTC_DATE = CURDATE() AS b, CURRENT_DATE() = UTC_DATE() AS c, LENGTH(CURRENT_TIME) AS d, LENGTH(UTC_TIME) AS e, LENGTH(CURTIME()) AS f,'
                . ' LENGTH(UTC_TIMESTAMP) AS g, LENGTH(SYSDATE()) AS h, LENGTH(LOCALTIMESTAMP) AS i, CURRENT_TIMESTAMP IS NOT NULL AS j',
            // No row, for the names of the columns.
            'SELECT CURRENT_DATE, current_time, UTC_DATE, UTC_TIME(), UTC_TIMESTAMP, CURRENT_DATE() FROM fees WHERE id = 0',
            // In a text and in a comment they are not the time.
            "SELECT 'CURRENT_DATE' AS word, `utc_date` /* CURRENT_TIME */ FROM fees WHERE id = 1 AND name <> 'UTC_TIMESTAMP'",
            'SELECT DATEDIFF(CURRENT_DATE, since) AS days, YEAR(CURRENT_DATE) = YEAR(CURDATE()) AS year, DATE(UTC_TIMESTAMP) = since AS day FROM fees WHERE id = 1',
            'DELETE FROM fees WHERE since = UTC_DATE AND id > 10',
            'SELECT COUNT(*) AS total FROM fees',
        ],
    ],
    'a column whose default is the day' => [
        'origin' => 'The same audit: the same words as the default of a column, which MySQL takes in parentheses',
        'steps' => [
            'CREATE TABLE notes (id INT PRIMARY KEY, made DATE DEFAULT (CURRENT_DATE), hour TIME DEFAULT (CURRENT_TIME), stamp DATETIME DEFAULT CURRENT_TIMESTAMP,'
                . ' utc DATETIME DEFAULT (UTC_TIMESTAMP), due DATE DEFAULT (CURRENT_DATE + INTERVAL 1 DAY))',
            'INSERT INTO notes (id) VALUES (1)',
            "INSERT INTO notes (id, made) VALUES (2, '2001-02-03')",
            'SELECT id, made = CURDATE() AS today, LENGTH(hour) AS hour, LENGTH(stamp) AS stamp, utc IS NOT NULL AS utc, DATEDIFF(due, CURDATE()) AS days FROM notes ORDER BY id',
        ],
    ],
    'what the audit found and is as it was' => [
        'origin' => 'The same audit: the drop of a column that is not there, the user of the connection, and the time now with a precision',
        'gaps' => ['drop-missing', 'current-user', 'time-precision', 'servers-disagree'],
        'steps' => [
            'CREATE TABLE taxes (id INT PRIMARY KEY, name VARCHAR(30))',
            "INSERT INTO taxes (id, name) VALUES (1, 'general')",
            'ALTER TABLE taxes DROP COLUMN nosuch',
            'SELECT id, name FROM taxes',
            'SELECT CURRENT_USER AS who',
            'SELECT CURRENT_USER() AS who',
            'SELECT LENGTH(NOW(3)) AS a, LENGTH(CURRENT_TIMESTAMP(3)) AS b, LENGTH(CURTIME(3)) AS c, LENGTH(CURRENT_TIME(3)) AS d, LENGTH(UTC_TIME(3)) AS e, LENGTH(UTC_TIMESTAMP(3)) AS f,'
                . ' LENGTH(SYSDATE(3)) AS g, LENGTH(LOCALTIMESTAMP(3)) AS h',
            // For MariaDB, LOCALTIME is a time without its day, and a default needs no parentheses.
            'SELECT LENGTH(LOCALTIME) AS a, LENGTH(LOCALTIME()) AS b',
            'CREATE TABLE plain (id INT PRIMARY KEY, made DATE DEFAULT CURRENT_DATE)',
        ],
    ],
    // Omeka S, case 12, and FacturaScripts, case 6.
    'a table and a column that are not there' => [
        'origin' => 'Omeka S 4.3.0 with EasyAdmin 3.4.55, which reads one row of a table to learn whether a module is installed, and FacturaScripts 2026.85 with Verifactu 1.52,'
            . ' whose migrations name columns that a new table does not have. The number and the SQLSTATE of the error are the ones of the servers. Its text is not, and it is not compared',
        'steps' => [
            'CREATE TABLE settings (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(40), since DATE)',
            'SELECT 1 FROM plugins LIMIT 1',
            'SELECT 1 FROM settings LIMIT 1',
            'SELECT missing FROM settings',
            "UPDATE settings SET name = SUBSTRING(name, LOCATE('x', missing)) WHERE name LIKE '%x%'",
            // The servers name the first column that is not there, and the engine the second one.
            'SELECT * FROM `settings` WHERE `missing_a` IS NOT NULL AND `missing_b` IS NOT NULL AND `since` IS NULL',
            "INSERT INTO settings (missing) VALUES ('b')",
        ],
    ],
    // FacturaScripts, case 9.
    'a foreign key to a table that is made later' => [
        'origin' => 'FacturaScripts 2026.85 with the plugins POS 2.91, Proyectos 5.32 and Servicios 4.5, which create a table with a foreign key to a table that a later statement creates.'
            . ' MySQL answers error 1824 and MariaDB 1005',
        'gaps' => ['missing-parent-table'],
        'steps' => [
            'CREATE TABLE ' . $lines,
            "SELECT COUNT(*) AS tables FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'order_lines'",
            // Once the other table is there, the three have both and refuse the same row.
            'CREATE TABLE orders (id INT PRIMARY KEY)',
            'CREATE TABLE IF NOT EXISTS ' . $lines,
            'INSERT INTO orders VALUES (1)',
            'INSERT INTO order_lines VALUES (1, 1), (2, NULL)',
            'INSERT INTO order_lines VALUES (3, 9)',
            // With the checks off the servers take the table too. A row for it has no table to look its key up in.
            'SET foreign_key_checks = 0',
            'CREATE TABLE notes (id INT PRIMARY KEY, author_id INT, CONSTRAINT notes_author FOREIGN KEY (author_id) REFERENCES authors (id))',
            'SET foreign_key_checks = 1',
            'INSERT INTO notes VALUES (1, NULL)',
            'INSERT INTO notes VALUES (2, 5)',
            'CREATE TABLE authors (id INT PRIMARY KEY)',
            'INSERT INTO notes VALUES (2, 5)',
            // A foreign key that is added to a table that is there.
            'ALTER TABLE authors ADD COLUMN editor_id INT, ADD CONSTRAINT authors_editor FOREIGN KEY (editor_id) REFERENCES editors (id)',
        ],
    ],
    // FacturaScripts, cases 7 and 10.
    'what a session answers about its variables' => [
        'origin' => 'FacturaScripts 2026.85, whose connection was asked for the variables of its session. The collation is the one of the connection of the recorder:'
            . ' PDO asks for the charset utf8mb4, for which MySQL 8.4 takes utf8mb4_general_ci, and utf8mb4_0900_ai_ci only after a SET NAMES',
        'gaps' => ['session-variables'],
        'steps' => [
            'SELECT @@autocommit',
            'SELECT @@character_set_connection AS charset',
            'SELECT @@collation_connection AS collation',
            'SELECT @@time_zone',
            'SELECT @@sql_mode',
            // A variable has a value once it is given one.
            'SET autocommit = 1',
            'SELECT @@autocommit',
            // No server has this one.
            'SELECT @@nosuch_variable',
            'SET nosuch_variable = 1',
        ],
    ],
    // Omeka S, case 11.
    'how SHOW CREATE TABLE writes a spatial index and a text column' => [
        'origin' => 'Omeka S 4.3.0 with DataTypeGeometry 3.4.10 and Mapping 2.4.2: the tables of the two modules, reduced, as SHOW CREATE TABLE gives them back. No module read that text.'
            . ' MariaDB writes int(11) where MySQL writes int, and no collation for a column that has the one of its table',
        'gaps' => ['show-create-table', 'servers-disagree'],
        'steps' => [
            'CREATE TABLE shapes (id INT AUTO_INCREMENT NOT NULL, owner_id INT NOT NULL, shape GEOMETRY NOT NULL, INDEX shapes_owner (owner_id), SPATIAL INDEX shapes_shape (shape), PRIMARY KEY(id))'
                . ' DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB',
            'SHOW CREATE TABLE shapes',
            'CREATE TABLE labels (code VARCHAR(20) NOT NULL, label VARCHAR(255) DEFAULT NULL, exact VARCHAR(20) COLLATE utf8mb4_bin DEFAULT NULL, PRIMARY KEY(code))'
                . ' DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB',
            'SHOW CREATE TABLE labels',
        ],
    ],
    // Omeka S, case 10.
    'what measures a geometry or builds one, asked one by one' => [
        'origin' => 'Omeka S 4.3.0 with Mapping 2.4.2 and DataTypeGeometry 3.4.10: the functions that the survey of the modules asked for one by one, and that no other scenario asks on their own.'
            . ' For the length and the area of a point the two servers do not agree',
        'gaps' => ['spatial-functions'],
        'steps' => [
            'CREATE TABLE shapes (id INT PRIMARY KEY, shape GEOMETRY NOT NULL)',
            "INSERT INTO shapes VALUES (1, ST_GeomFromText('POINT(1 2)')), (2, ST_GeomFromText('LINESTRING(0 0,3 4)')), (3, ST_GeomFromText('POLYGON((0 0,4 0,4 4,0 4,0 0))'))",
            'SELECT id, ST_Length(shape) AS length FROM shapes ORDER BY id',
            'SELECT id, ST_Area(shape) AS area FROM shapes WHERE id = 3',
            'SELECT ST_Area(shape) AS area FROM shapes WHERE id = 1',
            "SELECT id FROM shapes WHERE MBRIntersects(ST_GeomFromText('POINT(1 2)'), shape) = 1 ORDER BY id",
            'SELECT ST_AsText(Point(1, 2)) AS made',
            'SELECT ST_AsGeoJSON(shape) AS json FROM shapes WHERE id = 1',
            'SELECT ST_AsText(ST_ConvexHull(shape)) AS hull FROM shapes WHERE id = 3',
        ],
    ],
    // Omeka S, case 13.
    'a number of more than 15 digits in a DECIMAL column' => [
        'origin' => 'Omeka S 4.3.0 with NumericDataTypes 1.15.0, which keeps its integers in a NUMERIC(32,16) column: one above 2^53 came back as the number before it',
        'gaps' => ['decimal-digits', 'decimal-display'],
        'steps' => [
            'CREATE TABLE measures (id INT PRIMARY KEY, value NUMERIC(32, 16) NOT NULL)',
            'INSERT INTO measures VALUES (1, 9007199254740993), (2, 1234567890123456.1234567890123456)',
            'SELECT id, value FROM measures ORDER BY id',
            'SELECT id FROM measures WHERE value = 9007199254740993',
            'SELECT id FROM measures WHERE value > 9007199254740992 ORDER BY id',
            'SELECT value + 1 AS next, value = 9007199254740992 AS one_less FROM measures WHERE id = 1',
        ],
    ],
    // Omeka S, case 1: the order of a list, next to the search that case is about.
    'letters that are not another one with an accent, in the order of a list' => [
        'origin' => 'Omeka S 4.3.0, a list of items sorted by title: Straße came after Strasse, although it was added before it. For utf8mb4_unicode_ci the two are the same text,'
            . ' and the id then decides',
        'gaps' => ['letters-order'],
        'steps' => [
            'CREATE TABLE titles (id INT PRIMARY KEY, title VARCHAR(40)) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            "INSERT INTO titles VALUES (1, 'Straße'), (2, 'Strasse'), (3, 'Strasa'), (4, 'Strast'), (5, 'cœur'), (6, 'coeur'), (7, 'cod'), (8, 'cof')",
            'SELECT id, title FROM titles ORDER BY title, id',
            'SELECT id, title FROM titles ORDER BY title DESC, id DESC',
            // So the second page of a list does not have the same titles.
            'SELECT id, title FROM titles ORDER BY title, id LIMIT 3 OFFSET 3',
            'CREATE TABLE letters (id INT PRIMARY KEY, letter VARCHAR(10)) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            "INSERT INTO letters VALUES (1, 'æ'), (2, 'b'), (3, 'đ'), (4, 'e'), (5, 'é'), (6, 'f'), (7, 'ł'), (8, 'm'), (9, 'n'), (10, 'ñ'), (11, 'ø'), (12, 'p'), (13, 'z')",
            'SELECT letter FROM letters ORDER BY letter, id',
        ],
    ],
    // Omeka S, case 7, the searches of DataTypeGeometry with the latitude first and with a polygon stored.
    'a distance and a box on the globe, with the latitude first and the longitude first' => [
        'origin' => 'Omeka S 4.3.0 with DataTypeGeometry 3.4.10, which asks longitude first for places that are of the reference system 4326, and finds nothing on MySQL. With the latitude'
            . ' first the servers find them. Neither measures the distance to a polygon',
        'gaps' => ['spatial-functions'],
        'steps' => [
            'CREATE TABLE places (id INT PRIMARY KEY, g GEOMETRY NOT NULL)',
            "INSERT INTO places VALUES (1, ST_GeomFromText('POINT(28.5 -16.2)', 4326)), (2, ST_GeomFromText('POINT(28.6 -16.3)', 4326)), (3, ST_GeomFromText('POINT(40.4 -3.7)', 4326))",
            "SELECT id FROM places WHERE ST_Distance_Sphere(ST_GeomFromText('POINT(28.5 -16.25)', 4326), g) <= '20000' ORDER BY id",
            "SELECT id FROM places WHERE ST_Distance_Sphere(ST_GeomFromText('POINT(-16.25 28.5)', 4326), g) <= '20000' ORDER BY id",
            "SELECT id FROM places WHERE MBRContains(ST_GeomFromText('POLYGON((28 -17,28 -16,29 -16,29 -17,28 -17))', 4326), g) = 1 ORDER BY id",
            "SELECT id FROM places WHERE MBRContains(ST_GeomFromText('POLYGON((-17 28,-16 28,-16 29,-17 29,-17 28))', 4326), g) = 1 ORDER BY id",
            "SELECT ST_Distance_Sphere(ST_GeomFromText('POINT(1 1)', 4326), ST_GeomFromText('POLYGON((0 0,1 0,1 1,0 0))', 4326)) AS to_a_polygon",
        ],
    ],
    // FacturaScripts, case 7, with the statement. The method of mysqli does nothing here, as docs/known-differences.md says.
    'a write that nobody commits with autocommit off' => [
        'origin' => 'FacturaScripts 2026.85, which turns autocommit off when it connects and commits its own work: a write without a COMMIT is lost when the connection ends',
        'gaps' => ['autocommit-transaction'],
        'steps' => [
            'CREATE TABLE logs (id INT PRIMARY KEY)',
            'SET autocommit = 0',
            'SELECT @@autocommit',
            'INSERT INTO logs VALUES (1)',
            'SELECT COUNT(*) AS total FROM logs',
            '-- reconnect',
            'SELECT COUNT(*) AS total FROM logs',
            'SET autocommit = 0',
            'INSERT INTO logs VALUES (2)',
            'COMMIT',
            'INSERT INTO logs VALUES (3)',
            // Turning it on commits what is open.
            'SET autocommit = 1',
            'INSERT INTO logs VALUES (4)',
            '-- reconnect',
            'SELECT id FROM logs ORDER BY id',
        ],
    ],
    'a name that is an alias too, and what comes after an operator that is a word' => [
        'origin' => 'Shared: lists of names in a report, such as the authors of an item or the groups of a user, under the name of their column',
        'gaps' => ['accents-by-name'],
        'steps' => [
            'CREATE TABLE people (id INT PRIMARY KEY, name VARCHAR(40), town VARCHAR(40)) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            "INSERT INTO people VALUES (1, 'Zoe', 'Úbeda'), (2, 'Álvaro', 'zamora'), (3, 'alba', 'Ávila')",
            'SELECT GROUP_CONCAT(name ORDER BY name) AS names FROM people',
            'SELECT GROUP_CONCAT(name ORDER BY name) AS name FROM people',
            'SELECT id, name FROM people ORDER BY name',
            'SELECT id, BINARY name FROM people ORDER BY name',
            'SELECT id, name REGEXP town AS same FROM people ORDER BY town',
            "SELECT id FROM people WHERE name LIKE 'zóe'",
            "SELECT id FROM people WHERE name LIKE 'zóe' COLLATE utf8mb4_0900_as_ci",
            "SELECT id FROM people WHERE name LIKE 'zóe' COLLATE utf8mb4_bin",
            "SELECT 'José' LIKE 'jose' AS alike",
            "SELECT 'José' LIKE 'jose'",
        ],
    ],
];
