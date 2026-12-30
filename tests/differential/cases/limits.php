<?php

declare(strict_types=1);

/**
 * How much fits a column: the characters of a CHAR and a VARCHAR, the bytes of a BINARY and a VARBINARY, and
 * what an ALTER TABLE does with the rows when it makes a column smaller. The statements of the applications
 * that led here are in facturascripts.php and moodle.php: these are the cases around them.
 */
$notes = 'CREATE TABLE notes (id INT PRIMARY KEY, title VARCHAR(5), code CHAR(3), hash VARBINARY(4), pad BINARY(2), body TEXT, KEY title_ix (title)) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
$shown = "SELECT id, CONCAT('[', title, ']') AS title, CONCAT('[', code, ']') AS code, HEX(hash) AS hash, HEX(pad) AS pad FROM notes ORDER BY id";

return [
    'a text that is longer than its column is refused' => [
        'origin' => 'Limits: every table of the three applications has VARCHAR columns, and Moodle and Omeka S have CHAR and VARBINARY ones for hashes and codes',
        'steps' => [
            $notes,
            // Characters for a text, whatever bytes they take. Bytes for a binary.
            "INSERT INTO notes (id, title, code, hash, pad) VALUES (1, 'abcde', 'abc', 'abcd', 'ab'), (2, 'ñañáñ', '😀😀😀', 'ññ', 'ñ'), (3, NULL, NULL, NULL, NULL)",
            'INSERT INTO notes (id, title) VALUES (4, 12345)',
            "INSERT INTO notes (id, title) VALUES (5, 'abcdef')",
            "INSERT INTO notes (id, title) VALUES (5, 'ñañáñ1')",
            'INSERT INTO notes (id, title) VALUES (5, 123456)',
            "INSERT INTO notes (id, code) VALUES (5, 'abcd')",
            "INSERT INTO notes (id, hash) VALUES (5, 'abcde')",
            "INSERT INTO notes (id, hash) VALUES (5, 'ñññ')",
            "INSERT INTO notes (id, pad) VALUES (5, 'ññ')",
            ['INSERT INTO notes (id, title) VALUES (?, ?)', [5, 'abcdef']],
            // No row of a statement is written when one of them does not fit.
            "INSERT INTO notes (id, title) VALUES (5, 'ok'), (6, 'abcdef'), (7, 'ok2')",
            "UPDATE notes SET title = 'abcdef'",
            "UPDATE notes SET title = CONCAT(title, 'x') WHERE id = 1",
            "UPDATE notes SET body = 'a text has room for it', hash = 'abcde' WHERE id = 1",
            'CREATE TABLE drafts (id INT PRIMARY KEY, title VARCHAR(20))',
            "INSERT INTO drafts VALUES (1, 'abcd'), (2, 'abcde')",
            "INSERT INTO notes (id, title) SELECT id + 10, CONCAT(title, 'x') FROM drafts",
            "REPLACE INTO notes (id, title) VALUES (1, 'abcdef')",
            "INSERT INTO notes (id, title) VALUES (1, 'ok') ON DUPLICATE KEY UPDATE title = 'abcdef'",
            "UPDATE notes AS a JOIN notes AS b ON b.id = a.id SET a.code = CONCAT(b.code, 'x') WHERE a.id = 1",
            // And the transaction goes on.
            'START TRANSACTION',
            "INSERT INTO notes (id, title) VALUES (8, 'kept')",
            "INSERT INTO notes (id, title) VALUES (9, 'abcdef')",
            "UPDATE notes SET body = 'a text has room for it', title = 'kept2' WHERE id = 8",
            'COMMIT',
            $shown,
            'SELECT id, body FROM notes WHERE body IS NOT NULL ORDER BY id',
        ],
    ],
    'spaces after the length are cut, and IGNORE cuts the rest' => [
        'origin' => 'Limits: a form field that is pasted with spaces, and the INSERT IGNORE of an import',
        'gaps' => ['warnings'],
        'steps' => [
            $notes,
            "INSERT INTO notes (id, title, code, hash) VALUES (1, 'abcde   ', 'abc   ', 'abcd')",
            'SHOW WARNINGS',
            "INSERT INTO notes (id, title) VALUES (2, 'ab      '), (3, 'ñañáñ ')",
            "UPDATE notes SET title = 'abcd     ' WHERE id = 3",
            "INSERT INTO notes (id, title) SELECT 4, CONCAT('vwxyz', '   ')",
            // The spaces of a binary are bytes, and a text that is too long without its spaces is refused whole.
            "INSERT INTO notes (id, hash) VALUES (5, 'abcd ')",
            "INSERT INTO notes (id, title) VALUES (5, 'abcdef  ')",
            "INSERT INTO notes (id, title) VALUES (5, 'abcde  '), (6, 'abcdef')",
            "INSERT IGNORE INTO notes (id, title, hash) VALUES (5, 'abcdefgh', 'ñññ')",
            'SHOW WARNINGS',
            "INSERT IGNORE INTO notes (id, title) VALUES (6, 'toolong'), (1, 'twice'), (7, 'ok')",
            "UPDATE IGNORE notes SET code = 'abcdef' WHERE id = 7",
            "INSERT IGNORE INTO notes (id, title) SELECT id + 10, CONCAT(title, 'toolong') FROM notes WHERE id = 7",
            $shown,
        ],
    ],
    'a text that is copied from a column into a shorter one' => [
        'origin' => 'Limits: MySQL copies a column into another one, and the rows of a temporary table into the table that a query reads and fills, without looking at what it cuts',
        'gaps' => ['copied-text'],
        'steps' => [
            'CREATE TABLE drafts (id INT PRIMARY KEY, title VARCHAR(20), short VARCHAR(5))',
            "INSERT INTO drafts (id, title) VALUES (1, 'abcde   '), (2, 'abcdefgh')",
            // MySQL answers 1265 to both, and MariaDB cuts the spaces of the first one and answers 1406 to the second.
            'UPDATE drafts SET short = title WHERE id = 1',
            'UPDATE drafts SET short = title WHERE id = 2',
            'INSERT INTO drafts (id, short) SELECT id + 10, title FROM drafts WHERE id = 2',
            // What a query computes is written as any other text, unless MySQL keeps its rows in a temporary table first.
            "INSERT INTO drafts (id, short) SELECT id + 20, CONCAT(title, 'x') FROM drafts WHERE id = 2",
            "INSERT INTO drafts (id, short) SELECT id + 30, CONCAT(title, 'x') FROM drafts WHERE id < 3",
            "SELECT id, CONCAT('[', short, ']') AS short FROM drafts ORDER BY id",
        ],
    ],
    'a text is cut to its column when the mode is not strict' => [
        'origin' => 'Limits: the same writes on a server without STRICT_TRANS_TABLES',
        'gaps' => ['cut-then-read'],
        'mode' => 'NO_ENGINE_SUBSTITUTION',
        'steps' => [
            strtr($notes, ['KEY title_ix' => 'UNIQUE KEY title_ux']),
            "INSERT INTO notes (id, title, code, hash, pad) VALUES (1, 'abcdefgh', 'abcd  ', 'ñññ', 'abc'), (2, 'ñandúes', NULL, NULL, NULL)",
            'INSERT INTO notes (id, title) VALUES (3, 123456789)',
            "INSERT INTO notes (id, title) SELECT id + 10, CONCAT('x', title, 'yyyy') FROM notes WHERE id = 1",
            "UPDATE notes SET title = CONCAT('zz', title), body = 'a text has room for it' WHERE id = 2",
            "REPLACE INTO notes (id, title, hash) VALUES (5, 'replaced', 'abcdefgh')",
            // What is cut may be what another row has.
            "INSERT INTO notes (id, title) VALUES (4, 'abcdeXYZ')",
            $shown,
            'SELECT id, body FROM notes WHERE body IS NOT NULL ORDER BY id',
            // The mode is the one that the session has at each statement.
            "SET SESSION sql_mode = 'STRICT_TRANS_TABLES'",
            "INSERT INTO notes (id, title) VALUES (4, 'toolong')",
            "SET SESSION sql_mode = ''",
            "INSERT INTO notes (id, title) VALUES (4, 'toolong')",
            'SELECT title FROM notes WHERE id = 4',
            // MySQL gives the next assignment the text that the column keeps, and the engine the whole one.
            "UPDATE notes SET title = CONCAT('long', title), body = title WHERE id = 4",
            'SELECT title, body FROM notes WHERE id = 4',
        ],
    ],
    'a column is not made smaller than what it holds' => [
        'origin' => 'Limits: what xmldb, DbUpdater and a Doctrine migration write to change the size of a column, with rows that do not fit it',
        'gaps' => ['alter-affected-rows'],
        'steps' => [
            'CREATE TABLE people (id INT PRIMARY KEY, name VARCHAR(20) NOT NULL, code CHAR(6), hash VARBINARY(8), age INT, points INT, balance DECIMAL(10,4), UNIQUE KEY name_ux (name), KEY code_ix (code))'
                . ' DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            "INSERT INTO people VALUES (3, 'Ada', 'ab', 'ab', 30, 5, 10.5), (5, 'Grace Hopper', 'abcdef', 'abcdefgh', 300, -1, 99.996), (9, 'Linus', NULL, NULL, NULL, NULL, NULL)",
            // What fits, and one character less than that.
            'ALTER TABLE people MODIFY name VARCHAR(12) NOT NULL',
            'ALTER TABLE people MODIFY name VARCHAR(11) NOT NULL',
            'ALTER TABLE people CHANGE name fullname VARCHAR(5) NOT NULL',
            'ALTER TABLE people MODIFY code CHAR(5)',
            'ALTER TABLE people MODIFY hash VARBINARY(7)',
            // Numbers too: 1264 and not 1265.
            'ALTER TABLE people MODIFY age TINYINT',
            'ALTER TABLE people MODIFY age SMALLINT',
            'ALTER TABLE people MODIFY points INT UNSIGNED',
            'ALTER TABLE people MODIFY balance DECIMAL(4,2)',
            'ALTER TABLE people MODIFY balance DECIMAL(6,3)',
            // The first row that does not fit, and its first column.
            'ALTER TABLE people ADD COLUMN extra INT, MODIFY points TINYINT UNSIGNED, MODIFY code CHAR(2)',
            "SELECT COLUMN_NAME, DATA_TYPE, CHARACTER_MAXIMUM_LENGTH, NUMERIC_PRECISION, NUMERIC_SCALE, IS_NULLABLE FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'people' ORDER BY ORDINAL_POSITION",
            'SELECT id, name, code, HEX(hash) AS hash, age, points FROM people ORDER BY id',
            "SELECT id FROM people WHERE name = 'grace hopper' OR code = 'AB' ORDER BY id",
            // The length that the column keeps is the one that counts for what is written.
            "INSERT INTO people (id, name) VALUES (10, 'thirteen char')",
            "INSERT INTO people (id, name) VALUES (10, 'twelve chars')",
            'ALTER TABLE people MODIFY name VARCHAR(30) NOT NULL',
            "INSERT INTO people (id, name) VALUES (11, 'a name of thirty characters ok')",
            "INSERT INTO people (id, name) VALUES (12, 'a name of thirty-one characters')",
            // An ALTER TABLE ends the transaction, and then looks at the rows.
            'START TRANSACTION',
            "INSERT INTO people (id, name) VALUES (13, 'a name that is committed')",
            'ALTER TABLE people MODIFY name VARCHAR(40) NOT NULL',
            'ROLLBACK',
            'ALTER TABLE people MODIFY name VARCHAR(20) NOT NULL',
            'SELECT id, name FROM people ORDER BY id',
            // A table without rows takes any size, and a NULL fits all of them.
            'CREATE TABLE empty_one (id INT PRIMARY KEY, name VARCHAR(20), n INT)',
            'ALTER TABLE empty_one MODIFY name VARCHAR(1), MODIFY n TINYINT',
            'INSERT INTO empty_one (id) VALUES (1)',
            'ALTER TABLE empty_one CHANGE name label CHAR(1), MODIFY n TINYINT UNSIGNED',
            "INSERT INTO empty_one (id, label) VALUES (2, 'ab')",
            "INSERT INTO empty_one (id, label) VALUES (2, 'a')",
            'SELECT id, label, n FROM empty_one ORDER BY id',
        ],
    ],
    'a column that is made smaller cuts what it holds when the mode is not strict' => [
        'origin' => 'Limits: the same changes on a server without STRICT_TRANS_TABLES',
        'gaps' => ['alter-affected-rows'],
        'mode' => 'NO_ENGINE_SUBSTITUTION',
        'steps' => [
            'CREATE TABLE people (id INT PRIMARY KEY, name VARCHAR(20) NOT NULL, code CHAR(6), hash VARBINARY(8), age INT, points INT, balance DECIMAL(10,3), UNIQUE KEY name_ux (name))'
                . ' DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            "INSERT INTO people VALUES (3, 'Ada', 'ab', 'ab', 30, 5, 1.5), (5, 'Grace Hopper', 'abcdef', 'ñññ', 300, -1, 1234.567), (9, 'Ñandú', NULL, NULL, -70000, 70000, -99999.999)",
            'ALTER TABLE people MODIFY age TINYINT, MODIFY points SMALLINT UNSIGNED, MODIFY balance DECIMAL(4,2), MODIFY hash VARBINARY(3), MODIFY code CHAR(2)',
            'SELECT id, name, code, HEX(hash) AS hash, age, points, balance = 99.99 AS most, balance = -99.99 AS least FROM people ORDER BY id',
            // Two rows would be the same once they are cut: nothing changes.
            "INSERT INTO people (id, name) VALUES (10, 'Grave')",
            'ALTER TABLE people MODIFY name VARCHAR(3) NOT NULL',
            "SELECT COLUMN_TYPE FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'people' AND COLUMN_NAME = 'name'",
            'DELETE FROM people WHERE id = 10',
            'ALTER TABLE people CHANGE name short VARCHAR(3) NOT NULL',
            'SELECT id, short FROM people ORDER BY id',
        ],
    ],
    'the lengths follow a table through its changes' => [
        'origin' => 'Limits: the upgrades of the three applications add, rename and drop columns and tables, and their tests fill temporary ones',
        'steps' => [
            'CREATE TABLE things (id INT PRIMARY KEY, name VARCHAR(5), code CHAR(3))',
            'ALTER TABLE things ADD COLUMN label VARCHAR(2)',
            "INSERT INTO things (id, label) VALUES (1, 'abc')",
            'ALTER TABLE things DROP COLUMN code',
            "INSERT INTO things (id, name) VALUES (1, 'abcdef')",
            'ALTER TABLE things RENAME COLUMN name TO title',
            "INSERT INTO things (id, title) VALUES (1, 'abcdef')",
            'ALTER TABLE things ADD UNIQUE KEY title_ux (title)',
            "INSERT INTO things (id, title) VALUES (1, 'abcdef')",
            'RENAME TABLE things TO items',
            "INSERT INTO items (id, title) VALUES (1, 'abcdef')",
            "INSERT INTO items (id, title) VALUES (1, 'abcde')",
            "UPDATE items SET title = 'abcdef'",
            'CREATE TABLE copies LIKE items',
            "INSERT INTO copies (id, title) VALUES (1, 'abcdef')",
            'ALTER TABLE copies RENAME duplicates',
            "INSERT INTO duplicates (id, title) VALUES (1, 'abcdef')",
            // A table is not made from rows that do not fit it.
            "CREATE TABLE picked (title VARCHAR(3)) SELECT 'abcde' AS title",
            "SELECT COUNT(*) AS tables FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'picked'",
            'CREATE TABLE picked (title VARCHAR(5)) SELECT title FROM items',
            "UPDATE picked SET title = 'abcdef'",
            'TRUNCATE TABLE items',
            "INSERT INTO items (id, title) VALUES (1, 'abcdef')",
            // A temporary table has its own lengths, and the one that it hides keeps the ones it had.
            'CREATE TEMPORARY TABLE items (id INT, title VARCHAR(2))',
            "INSERT INTO items VALUES (1, 'abc')",
            "INSERT INTO items VALUES (1, 'ab')",
            'ALTER TABLE items MODIFY title VARCHAR(1)',
            'DELETE FROM items',
            'ALTER TABLE items MODIFY title VARCHAR(3)',
            "INSERT INTO items VALUES (1, 'abcd')",
            "INSERT INTO items VALUES (1, 'abc')",
            'DROP TEMPORARY TABLE items',
            "INSERT INTO items (id, title) VALUES (2, 'abcde')",
            "INSERT INTO items (id, title) VALUES (3, 'abcdef')",
            // And the tables keep them when the database is opened again.
            '-- reconnect',
            "INSERT INTO items (id, title) VALUES (3, 'abcdef')",
            "INSERT INTO duplicates (id, title) VALUES (1, 'abcdef')",
            'SELECT id, title FROM items ORDER BY id',
            // What measures them is not a constraint that the application made.
            'SELECT CONSTRAINT_TYPE, COUNT(*) AS constraints FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() GROUP BY CONSTRAINT_TYPE ORDER BY CONSTRAINT_TYPE',
        ],
    ],
    'what is not measured' => [
        'origin' => 'Limits: the range of a number, the bytes of a TEXT and what a text has after a NUL character, which the engine does not look at, so that the baseline tells it',
        'gaps' => ['column-limits', 'alter-affected-rows'],
        'steps' => [
            'CREATE TABLE counts (id INT PRIMARY KEY, small TINYINT, positive INT UNSIGNED, price DECIMAL(5,2), short TINYTEXT, raw TINYBLOB)',
            "INSERT INTO counts VALUES (1, 127, 0, 999.99, REPEAT('a', 255), REPEAT('b', 255))",
            'INSERT INTO counts (id, small) VALUES (2, 128)',
            'INSERT INTO counts (id, positive) VALUES (3, -1)',
            'INSERT INTO counts (id, price) VALUES (4, 1000)',
            'UPDATE counts SET small = small + 1 WHERE id = 1',
            "INSERT INTO counts (id, short) VALUES (5, REPEAT('a', 256))",
            "INSERT INTO counts (id, raw) VALUES (6, REPEAT('b', 256))",
            'SELECT id, small, positive, CHAR_LENGTH(short) AS short, LENGTH(raw) AS raw FROM counts ORDER BY id',
            // MySQL rounds what the rows have to the decimals of the new type, and the engine leaves them as they are.
            'ALTER TABLE counts MODIFY price DECIMAL(6,1)',
            'SELECT price = 1000 AS rounded, price = 999.99 AS kept FROM counts WHERE id = 1',
            // SQLite counts the characters before the first NUL. A default that is too long is refused, as on the servers.
            'CREATE TABLE codes (id INT PRIMARY KEY, code VARCHAR(2))',
            "INSERT INTO codes VALUES (1, CONCAT('a', CHAR(0), 'bcdef'))",
            'SELECT id, HEX(code) AS code FROM codes',
            "CREATE TABLE defaults (id INT PRIMARY KEY, code VARCHAR(2) DEFAULT 'abc')",
            "SELECT COUNT(*) AS tables FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'defaults'",
        ],
    ],
    'a text with a NUL character is written whole where it fits' => [
        'origin' => 'Limits: serialize() of an object with a private property, which Moodle, Omeka S and the plugins of the three keep in VARCHAR columns, has NUL characters around the name of its class',
        'steps' => [
            'CREATE TABLE packed (id INT PRIMARY KEY, name VARCHAR(60), token VARCHAR(10), code CHAR(10), raw VARBINARY(10))',
            // What IGNORE cuts, and the statement that the engine runs again for the spaces of another column.
            $object = "INSERT IGNORE INTO packed VALUES (1, 'O:6:\"Secret\":1:{s:13:\"\\0Secret\\0value\";i:7;}', 'x\\0yz', 'p\\0q', 'r\\0s')",
            "UPDATE IGNORE packed SET token = 'k\\0lmn' WHERE id = 1",
            "INSERT INTO packed (id, name, token) VALUES (2, 'O:6:\"Secret\":1:{s:13:\"\\0Secret\\0value\";i:7;}', 'abcdefghij   ')",
            "UPDATE packed SET token = 'jihgfedcba   ', code = 'k\\0lmn' WHERE id = 2",
            // One that is too long before its NUL character is cut, or refused, as any other.
            "INSERT IGNORE INTO packed (id, token, raw) VALUES (3, 'abcdefghijkl\\0xyz', 'abcdefghi\\0xyz')",
            "INSERT INTO packed (id, token) VALUES (4, 'abcdefghijkl\\0xyz')",
            $shown = 'SELECT id, HEX(name) AS name, HEX(token) AS token, HEX(code) AS code, HEX(raw) AS raw FROM packed ORDER BY id',
            "SET SESSION sql_mode = ''",
            "INSERT INTO packed VALUES (5, 'a\\0bcd', 'x\\0yz', 'p\\0q', 'r\\0s'), (6, NULL, 'abcdefghijkl\\0xyz', NULL, 'abcdefghi\\0xyz')",
            strtr($object, ['INSERT IGNORE INTO packed VALUES (1, ' => 'UPDATE packed SET name = ', ", 'x\\0yz', 'p\\0q', 'r\\0s')" => ' WHERE id = 5']),
            $shown,
        ],
    ],
    'IGNORE in a comment with a version, and in a name' => [
        'origin' => 'Limits: mysqldump and the installers that follow it write the words of a newer server as /*!50000 … */, and a name may hold any word',
        'steps' => [
            'CREATE TABLE `update ignore` (id INT PRIMARY KEY, name VARCHAR(5))',
            "INSERT INTO `update ignore` (id, name) VALUES (1, 'much too long')",
            "INSERT /*! IGNORE */ INTO `update ignore` (id, name) VALUES (2, 'much too long')",
            "INSERT /*!50000 IGNORE */ INTO `update ignore` (id, name) VALUES (3, 'another long one')",
            "UPDATE /*! IGNORE */ `update ignore` SET name = 'changed too long' WHERE id = 2",
            "UPDATE `update ignore` SET name = 'refused too long' WHERE id = 3",
            'SELECT * FROM `update ignore` ORDER BY id',
        ],
    ],
    'an ALTER TABLE looks at the rows only of a column that it makes smaller' => [
        'origin' => 'Limits: the upgrades of the three applications rename columns and give them longer types with CHANGE and MODIFY',
        'gaps' => ['alter-affected-rows'],
        'steps' => [
            'CREATE TABLE people (id INT PRIMARY KEY, name VARCHAR(5) NOT NULL, code CHAR(4), bio TEXT, age INT, hash VARBINARY(4))',
            "INSERT INTO people VALUES (1, 'abc', 'ab', 'short', 7, 'ab'), (2, 'abcde', 'abcd', 'a longer text', 12345, 'abcd')",
            'ALTER TABLE people CHANGE name fullname VARCHAR(5) NOT NULL',
            'ALTER TABLE people MODIFY FULLNAME VARCHAR(6) NOT NULL',
            'ALTER TABLE people CHANGE AGE years BIGINT',
            'ALTER TABLE people MODIFY code VARCHAR(4), MODIFY hash VARBINARY(8)',
            // What does not fit is truncated when the type is the same with less length, and too long for another type.
            'ALTER TABLE people CHANGE fullname label VARCHAR(4) NOT NULL',
            'ALTER TABLE people CHANGE fullname label CHAR(4) NOT NULL',
            'ALTER TABLE people CHANGE bio summary VARCHAR(5)',
            'ALTER TABLE people MODIFY years VARCHAR(2)',
            'ALTER TABLE people MODIFY hash VARCHAR(3)',
            // A column takes the name that another one had.
            'ALTER TABLE people CHANGE code old_code VARCHAR(4), CHANGE fullname code VARCHAR(4) NOT NULL',
            'ALTER TABLE people CHANGE code old_code VARCHAR(4), CHANGE fullname code VARCHAR(8) NOT NULL',
            'SELECT id, code AS name, old_code, bio, years, HEX(hash) AS hash FROM people ORDER BY id',
            "SET SESSION sql_mode = ''",
            'ALTER TABLE people CHANGE bio summary VARCHAR(5), MODIFY years VARCHAR(2), CHANGE code label CHAR(4) NOT NULL',
            'SELECT id, label, summary, years FROM people ORDER BY id',
        ],
    ],
    'an ALTER TABLE on a table with CHECK constraints of its own' => [
        'origin' => 'Limits: the constraints that an application declares have to hold for the rows that an ALTER TABLE cuts',
        'gaps' => ['check-constraint-error', 'new-check-unseen', 'alter-affected-rows'],
        'mode' => 'NO_ENGINE_SUBSTITUTION',
        'steps' => [
            'CREATE TABLE stock (id INT PRIMARY KEY, n INT, name VARCHAR(10), CONSTRAINT big CHECK (n > 200 OR n < 0))',
            "INSERT INTO stock VALUES (1, 300, 'abcde'), (2, 3000, 'ab')",
            // Cut to its new type, the number would break the constraint.
            'ALTER TABLE stock MODIFY n TINYINT',
            'SELECT id, n FROM stock ORDER BY id',
            'ALTER TABLE stock MODIFY name VARCHAR(3), ADD CONSTRAINT positive CHECK (n >= 0)',
            'SELECT id, name FROM stock ORDER BY id',
            "INSERT INTO stock VALUES (3, -1, 'x')",
            'ALTER TABLE stock ADD COLUMN `check` INT',
            // In strict mode the servers tell the text that does not fit before the constraint.
            "SET SESSION sql_mode = 'STRICT_TRANS_TABLES'",
            'ALTER TABLE stock MODIFY name VARCHAR(2), ADD CONSTRAINT small CHECK (n < 1000)',
            'ALTER TABLE stock MODIFY n TINYINT',
            // And without it they refuse a new constraint that a row breaks: the engine cuts the text and does not look.
            "SET SESSION sql_mode = ''",
            'ALTER TABLE stock MODIFY name VARCHAR(2), ADD CONSTRAINT small CHECK (n < 1000)',
            'SELECT id, name, n FROM stock ORDER BY id',
        ],
    ],
    'a default that is longer than its column is refused' => [
        'origin' => 'Limits: both servers answer 1067 to the CREATE TABLE and to the ALTER TABLE, and MariaDB also when only the spaces at the end of the default of a VARCHAR are too many',
        'gaps' => ['servers-disagree'],
        'steps' => [
            "CREATE TABLE labels (id INT PRIMARY KEY, name VARCHAR(3) DEFAULT 'abcd')",
            "CREATE TABLE labels (id INT PRIMARY KEY, code CHAR(3) DEFAULT 'ññññ')",
            "CREATE TABLE labels (id INT PRIMARY KEY, hash VARBINARY(3) DEFAULT 'ññ')",
            "CREATE TABLE labels (id INT PRIMARY KEY, name VARCHAR(3) DEFAULT 'abc', code CHAR(3) DEFAULT 'ñññ  ', hash VARBINARY(4) DEFAULT 'ññ')",
            'INSERT INTO labels (id) VALUES (1)',
            "ALTER TABLE labels ADD COLUMN extra VARCHAR(2) NOT NULL DEFAULT 'toolong'",
            "ALTER TABLE labels ALTER COLUMN name SET DEFAULT 'toolong'",
            "ALTER TABLE labels MODIFY name VARCHAR(2) DEFAULT 'abc'",
            "ALTER TABLE labels CHANGE name title VARCHAR(3) DEFAULT 'toolong'",
            "ALTER TABLE labels ALTER COLUMN name SET DEFAULT 'xyz'",
            'INSERT INTO labels (id) VALUES (2)',
            "SELECT id, CONCAT('[', name, ']') AS name, CONCAT('[', code, ']') AS code, HEX(hash) AS hash FROM labels ORDER BY id",
            "CREATE TABLE spaced (id INT PRIMARY KEY, name VARCHAR(3) DEFAULT 'abc   ')",
            'INSERT INTO spaced (id) VALUES (1)',
            "SELECT CONCAT('[', name, ']') AS name FROM spaced",
        ],
    ],
    'a number that is written into a text column' => [
        'origin' => 'Limits: SQLite and MySQL do not write the same text for a number with decimals or an exponent, and the text is what is measured',
        'gaps' => ['number-as-text'],
        'steps' => [
            'CREATE TABLE amounts (id INT PRIMARY KEY, shown VARCHAR(5))',
            'INSERT INTO amounts VALUES (1, 1e3)',
            // Not a sum such as 0.1 + 0.2: SQLite writes it with 15 digits or with 17, by its version.
            'INSERT INTO amounts VALUES (3, 100 / 4)',
            'INSERT INTO amounts VALUES (4, 1.5), (5, 12345)',
            'INSERT INTO amounts VALUES (6, 123456)',
            'SELECT * FROM amounts ORDER BY id',
        ],
    ],
];
