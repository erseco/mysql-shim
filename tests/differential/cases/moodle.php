<?php

declare(strict_types=1);

/**
 * Statements of Moodle, as its mysqli driver writes them.
 */
$table = 'CREATE TABLE mdl_test_table1 (id BIGINT(10) NOT NULL AUTO_INCREMENT, name VARCHAR(255) COLLATE utf8mb4_unicode_ci, name2 VARCHAR(255) COLLATE utf8mb4_unicode_ci,'
    . ' CONSTRAINT PRIMARY KEY (id){key}) ENGINE = InnoDB DEFAULT COLLATE = utf8mb4_unicode_ci ROW_FORMAT = Dynamic';
$names = [['one', 'one'], ['ONE', 'ONE'], ['two', 'TWO'], ['öne', 'one'], ['öne', 'ÖNE']];
$insert = static fn (array $row): array => ['INSERT INTO mdl_test_table1 (name,name2) VALUES(?,?)', $row];

return [
    'sql_equal() with and without the case and the accents' => [
        'origin' => 'Moodle 5.3, lib/dml/tests/dml_test.php, test_sql_equal(), with what mysqli_native_moodle_database::sql_equal() writes',
        'gaps' => ['unicode-equality'],
        'variants' => ['scan' => ['{key}' => ''], 'indexed' => ['{key}' => ', KEY mdl_testtabl_nam_ix (name), KEY mdl_testtabl_nam2_ix (name2)']],
        'steps' => [
            $table,
            ...array_map($insert, $names),
            // Case sensitive and accent sensitive.
            ['SELECT * FROM mdl_test_table1 WHERE name COLLATE utf8mb4_bin = ?', ['one']],
            ['SELECT * FROM mdl_test_table1 WHERE name COLLATE utf8mb4_bin <> ?', ['one']],
            'SELECT * FROM mdl_test_table1 WHERE name COLLATE utf8mb4_bin = name2',
            // Case insensitive and accent sensitive.
            ['SELECT * FROM mdl_test_table1 WHERE LOWER(name) COLLATE utf8mb4_bin = LOWER(?)', ['one']],
            ['SELECT * FROM mdl_test_table1 WHERE LOWER(name) COLLATE utf8mb4_bin <> LOWER(?)', ['one']],
            'SELECT * FROM mdl_test_table1 WHERE LOWER(name) COLLATE utf8mb4_bin = LOWER(name2)',
            // Case insensitive and accent insensitive: the test only asks for a minimum of rows.
            ['SELECT * FROM mdl_test_table1 WHERE name  = ?', ['one']],
            ['SELECT * FROM mdl_test_table1 WHERE name  <> ?', ['one']],
            'SELECT * FROM mdl_test_table1 WHERE name  = name2',
        ],
    ],
    'change_field_precision() refuses to cut what a column holds' => [
        'origin' => 'Moodle 5.3, lib/ddl/tests/ddl_test.php, test_change_field_precision(), with what mysql_sql_generator writes',
        'gaps' => ['column-limits', 'alter-affected-rows'],
        'steps' => [
            'CREATE TABLE mdl_test_table1 (id BIGINT(10) NOT NULL AUTO_INCREMENT, course BIGINT(10) NOT NULL DEFAULT 0,'
                . " secondname VARCHAR(30) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'Moodle', intro MEDIUMTEXT COLLATE utf8mb4_unicode_ci NOT NULL,"
                . ' grade DECIMAL(20,10), userid BIGINT(10) NOT NULL DEFAULT 0, CONSTRAINT PRIMARY KEY (id), UNIQUE KEY mdl_testtabl_cou_uix (course))'
                . ' ENGINE = InnoDB DEFAULT COLLATE = utf8mb4_unicode_ci ROW_FORMAT = Dynamic',
            ['INSERT INTO mdl_test_table1 (course,secondname,intro) VALUES(?,?,?)', [1, 'first record', 'first record']],
            ['INSERT INTO mdl_test_table1 (course,secondname,intro) VALUES(?,?,?)', [2, 'second record', 'second record']],
            'ALTER TABLE mdl_test_table1 MODIFY COLUMN intro LONGTEXT COLLATE utf8mb4_unicode_ci NOT NULL',
            // From 30 to 20: everything fits.
            'ALTER TABLE mdl_test_table1 MODIFY COLUMN secondname VARCHAR(20) COLLATE utf8mb4_unicode_ci NOT NULL',
            // From 20 to 10, with longer contents: the test expects ddl_change_structure_exception, and no change.
            'ALTER TABLE mdl_test_table1 MODIFY COLUMN secondname VARCHAR(10) COLLATE utf8mb4_unicode_ci NOT NULL',
            "SELECT COLUMN_NAME, CHARACTER_MAXIMUM_LENGTH FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'mdl_test_table1' AND COLUMN_NAME = 'secondname'",
            'ALTER TABLE mdl_test_table1 MODIFY COLUMN grade DECIMAL(10,2)',
            'ALTER TABLE mdl_test_table1 MODIFY COLUMN userid TINYINT(2) NOT NULL DEFAULT 0',
            'ALTER TABLE mdl_test_table1 MODIFY COLUMN userid MEDIUMINT(6)',
            ['INSERT INTO mdl_test_table1 (course,secondname,intro,userid) VALUES(?,?,?,?)', [10, 'third record', 'third record', 123456]],
            // From 6 digits to 2, with a bigger number: the same exception.
            'ALTER TABLE mdl_test_table1 MODIFY COLUMN userid TINYINT(2) NOT NULL DEFAULT 0',
            "SELECT COLUMN_NAME, DATA_TYPE FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'mdl_test_table1' AND COLUMN_NAME = 'userid'",
            'SELECT id, secondname, grade, userid FROM mdl_test_table1 ORDER BY id',
        ],
    ],
    'insert_record() and the id it reads back' => [
        'origin' => 'Moodle 5.3, mysqli_native_moodle_database::insert_record_raw(), which reads mysqli::$insert_id',
        'steps' => [
            'CREATE TABLE mdl_user_private_key (id BIGINT(10) NOT NULL AUTO_INCREMENT, script VARCHAR(128) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT \'\','
                . ' value VARCHAR(128) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT \'\', userid BIGINT(10) NOT NULL, CONSTRAINT PRIMARY KEY (id),'
                . ' KEY mdl_userprivkey_scrval_ix (script, value)) ENGINE = InnoDB DEFAULT COLLATE = utf8mb4_unicode_ci ROW_FORMAT = Dynamic',
            ['INSERT INTO mdl_user_private_key (script,value,userid) VALUES(?,?,?)', ['rss', 'a1', 2]],
            ['INSERT INTO mdl_user_private_key (script,value,userid) VALUES(?,?,?)', ['rss', 'a2', 3]],
            ['UPDATE mdl_user_private_key SET value = ? WHERE id = ?', ['b2', 2]],
            ['DELETE FROM mdl_user_private_key WHERE userid = ?', [2]],
            ['INSERT INTO mdl_user_private_key (script,value,userid) VALUES(?,?,?)', ['rss', 'a3', 4]],
            'SELECT id, script, value, userid FROM mdl_user_private_key ORDER BY id',
        ],
    ],
    'the full-text search of the simple search engine' => [
        'origin' => 'Moodle 5.3, search/engine/simpledb/classes/engine.php, execute_query() for MySQL: MATCH (…) AGAINST (? IN BOOLEAN MODE)',
        'gaps' => ['fulltext-boolean'],
        'steps' => [
            'CREATE TABLE mdl_search_simpledb_index (id BIGINT(10) NOT NULL AUTO_INCREMENT, docid VARCHAR(255) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT \'\','
                . ' title LONGTEXT COLLATE utf8mb4_unicode_ci, content LONGTEXT COLLATE utf8mb4_unicode_ci, description1 LONGTEXT COLLATE utf8mb4_unicode_ci,'
                . ' description2 LONGTEXT COLLATE utf8mb4_unicode_ci, CONSTRAINT PRIMARY KEY (id), UNIQUE KEY mdl_searsimpinde_doc_uix (docid),'
                . ' FULLTEXT KEY mdl_search_simpledb_index_index (title, content, description1, description2)) ENGINE = InnoDB DEFAULT COLLATE = utf8mb4_unicode_ci ROW_FORMAT = Dynamic',
            "INSERT INTO mdl_search_simpledb_index (docid, title, content, description1, description2) VALUES ('d1', 'apple banana', 'apple banana cherry', '', ''),"
                . " ('d2', 'apple orange', 'apple orange', '', ''), ('d3', 'apple', 'apple apple apple apple', '', ''), ('d4', 'banana orange', 'banana orange kiwi', '', ''),"
                . " ('d5', 'Café con leche', 'el café de José está aquí', '', ''), ('d6', 'pineapple', 'pineapple applesauce', '', ''),"
                . " ('d7', 'apple pie', 'an apple a day', '', ''), ('d8', 'orange', 'orange orange apple', '', ''), ('d9', 'kiwi', 'it is a kiwi', '', '')",
            ...array_map(
                static fn (string $query): array => ['SELECT docid FROM mdl_search_simpledb_index WHERE MATCH (title, content, description1, description2) AGAINST (? IN BOOLEAN MODE) ORDER BY docid', [$query]],
                [
                    'apple banana', '+apple -banana', 'app*', '"apple banana"', '+"apple pie" kiwi', 'cafe', 'JOSE',
                    // Groups, and how much a word counts.
                    '+apple +(banana orange)', '+apple +(>banana <orange)', '+(apple banana) -(orange kiwi)', '+(+apple +banana) orange', '~apple banana',
                    // Mistakes.
                    '+', '+(apple', 'apple)', '++apple', '+apple +-banana',
                ],
            ),
        ],
    ],
];
