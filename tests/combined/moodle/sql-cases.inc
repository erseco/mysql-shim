// The cases of sql-cases.md as statements, sent to $connection (mysqli, or the bridge's
// lookalike under Moodle's driver). No "<?php": sql-cases.php and sql-cases.mjs evaluate it.
// Returns, for each case, each statement and what the connection answered.
$text = 'VARCHAR(255) COLLATE utf8mb4_unicode_ci';
$end = 'ENGINE = InnoDB DEFAULT COLLATE = utf8mb4_unicode_ci';
$cases = [
    'M-01 = between texts' => [
        "CREATE TABLE b8_m01 (id BIGINT(10) NOT NULL auto_increment, name $text, name2 $text, CONSTRAINT PRIMARY KEY (id)) $end ROW_FORMAT=Compressed",
        "INSERT INTO b8_m01 (name,name2) VALUES('one','one'),('ONE','ONE'),('two','TWO'),('öne','one'),('öne','ÖNE')",
        "SELECT id FROM b8_m01 WHERE name = 'one' ORDER BY id",
        'SELECT id FROM b8_m01 WHERE name = name2 ORDER BY id',
        "SELECT id FROM b8_m01 WHERE name COLLATE utf8mb4_bin = 'one' ORDER BY id",
        "SELECT id FROM b8_m01 WHERE name COLLATE utf8mb4_bin <> 'one' ORDER BY id",
        'SELECT id FROM b8_m01 WHERE name COLLATE utf8mb4_bin = name2 ORDER BY id',
        "SELECT id FROM b8_m01 WHERE LOWER(name) COLLATE utf8mb4_bin = LOWER('one') ORDER BY id",
        "SELECT id FROM b8_m01 WHERE name IN ('one', 'x') ORDER BY id",
        "SELECT id FROM b8_m01 WHERE name LIKE 'one' ORDER BY id",
        'SELECT COUNT(DISTINCT name) FROM b8_m01',
        'SELECT COUNT(*) FROM b8_m01 GROUP BY name ORDER BY COUNT(*)',
    ],
    'M-02 a shorter VARCHAR than the data' => [
        "CREATE TABLE b8_m02 (id BIGINT(10) NOT NULL auto_increment, secondname VARCHAR(30) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '', CONSTRAINT PRIMARY KEY (id)) $end",
        "INSERT INTO b8_m02 (secondname) VALUES('first record')",
        "ALTER TABLE b8_m02 MODIFY COLUMN secondname VARCHAR(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT ''",
        "ALTER TABLE b8_m02 MODIFY COLUMN secondname VARCHAR(10) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT ''",
        'SELECT secondname FROM b8_m02',
    ],
    'M-03 a unique key and accents' => [
        "CREATE TABLE b8_m03 (id BIGINT(10) NOT NULL auto_increment, name $text, CONSTRAINT PRIMARY KEY (id), UNIQUE KEY b8_m03_nam_uix (name)) $end ROW_FORMAT=Compressed",
        "INSERT INTO b8_m03 (name) VALUES('aaa')",
        "INSERT INTO b8_m03 (name) VALUES('AAA')",
        "INSERT INTO b8_m03 (name) VALUES('aäa')",
        "INSERT INTO b8_m03 (name) VALUES('aáa')",
        'SELECT COUNT(*) FROM b8_m03',
    ],
    'M-04 the scale of a decimal' => [
        "CREATE TABLE b8_m04 (id BIGINT(10) NOT NULL auto_increment, g NUMERIC(10,5), q NUMERIC(10,5) NOT NULL DEFAULT 0, CONSTRAINT PRIMARY KEY (id)) $end",
        'INSERT INTO b8_m04 (g, q) VALUES (7.125, 10), (9.99999, 0), (NULL, 1.5)',
        'SELECT g, q FROM b8_m04 ORDER BY id',
        'SELECT SUM(g), MAX(q), g + q FROM b8_m04 WHERE id = 1 GROUP BY g, q',
        'SELECT SUM(g), AVG(q), MIN(g), COALESCE(g, 0), ROUND(g, 2) FROM b8_m04 GROUP BY g ORDER BY g',
    ],
    'M-06 what the server says of its full-text index, and the searches' => [
        "CREATE TABLE b8_m06 (id BIGINT(10) NOT NULL auto_increment, title $text, content LONGTEXT COLLATE utf8mb4_unicode_ci, CONSTRAINT PRIMARY KEY (id)) $end",
        'CREATE FULLTEXT INDEX b8_m06_ix ON b8_m06 (title, content)',
        "INSERT INTO b8_m06 (title, content) VALUES ('Fotosíntesis', 'La fotosíntesis convierte la luz en energía química.'), ('Light', 'What the plants do with the light')",
        'SELECT @@innodb_ft_min_token_size',
        'SELECT @@innodb_ft_enable_stopword',
        'SELECT @@innodb_ft_server_stopword_table',
        'SELECT @@innodb_ft_min_token_size, @@innodb_ft_enable_stopword',
        ...array_map(fn($q) => "SELECT id FROM b8_m06 WHERE MATCH (title, content) AGAINST ('$q' IN BOOLEAN MODE) ORDER BY id", ['+luz*', '+what* +luz*', '+the* +light*', '+the*', '+what*', '+la*', '+l*', '+plants* +light*', '"energía química"', '+fotosintesis* -luz*']),
        "SELECT id FROM b8_m06 WHERE MATCH (title, content) AGAINST ('+(' IN BOOLEAN MODE)",
        "SELECT id FROM b8_m06 WHERE MATCH (title) AGAINST ('luz' IN BOOLEAN MODE)",
    ],
    'M-07 ADD … AFTER' => [
        "CREATE TABLE b8_m07 (id BIGINT(10) NOT NULL auto_increment, a VARCHAR(10), z VARCHAR(10), CONSTRAINT PRIMARY KEY (id)) $end",
        'ALTER TABLE b8_m07 ADD b VARCHAR(10) DEFAULT NULL AFTER a',
        "SELECT column_name FROM information_schema.columns WHERE table_name = 'b8_m07' AND table_schema = DATABASE() ORDER BY ordinal_position",
    ],
    'M-08 a text longer than its column' => [
        "CREATE TABLE b8_m08 (id BIGINT(10) NOT NULL auto_increment, v VARCHAR(5) COLLATE utf8mb4_unicode_ci, CONSTRAINT PRIMARY KEY (id)) $end",
        "INSERT INTO b8_m08 (v) VALUES ('ñandú')",
        "INSERT INTO b8_m08 (v) VALUES ('ñandúes')",
        "UPDATE b8_m08 SET v = 'ñandúes'",
        "INSERT INTO b8_m08 (v) VALUES ('ñandú   ')",
        'SELECT v FROM b8_m08 ORDER BY id',
    ],
    'M-09 counts, ids and CURRENT_DATE' => [
        "CREATE TABLE b8_m09 (id BIGINT(10) NOT NULL auto_increment, k VARCHAR(10) COLLATE utf8mb4_unicode_ci NOT NULL, n INT NOT NULL, d DATE, CONSTRAINT PRIMARY KEY (id), UNIQUE KEY b8_m09_k_uix (k)) $end",
        "INSERT INTO b8_m09 (k, n) VALUES ('a', 1), ('b', 2), ('c', 3)",
        'SELECT LAST_INSERT_ID()',
        'UPDATE b8_m09 SET n = 1',
        'UPDATE b8_m09 SET n = 1',
        "INSERT INTO b8_m09 (k, n) VALUES ('a', 1) ON DUPLICATE KEY UPDATE n = VALUES(n)",
        "INSERT INTO b8_m09 (k, n) VALUES ('a', 9) ON DUPLICATE KEY UPDATE n = VALUES(n)",
        "INSERT INTO b8_m09 (k, n) VALUES ('d', 4) ON DUPLICATE KEY UPDATE n = VALUES(n)",
        'SELECT ROW_COUNT()',
        'UPDATE b8_m09 SET d = CURRENT_DATE',
        'SELECT COUNT(*) FROM b8_m09 WHERE d = CURDATE()',
    ],
];
$answers = [];
foreach ($cases as $case => $statements) {
    $table = 'b8_' . strtolower(str_replace('-', '', substr($case, 0, 4)));
    $connection->query("DROP TABLE IF EXISTS $table");
    foreach ($statements as $number => $statement) {
        // Two statements of a case can be the same one.
        $sql = $number + 1 . ". $statement";
        $result = $connection->query($statement);
        if ($result === false) {
            $answers[$case][$sql] = ['errno' => $connection->errno, 'error' => $connection->error];
        } else if ($result === true) {
            $answers[$case][$sql] = ['affected' => $connection->affected_rows] + ($connection->insert_id ? ['insert_id' => $connection->insert_id] : []);
        } else {
            $answers[$case][$sql] = ['rows' => $result->fetch_all()];
            $result->free();
        }
    }
    $connection->query("DROP TABLE $table");
}
// M-05 is a method, not a statement.
$result = $connection->query('SELECT 1 AS one');
$answers['M-05 fetch_fields()']['SELECT 1 AS one'] = method_exists($result, 'fetch_fields') ? ['names' => array_map(fn($f) => $f->name, $result->fetch_fields())] : ['missing' => true];
return $answers;
