<?php

declare(strict_types=1);
// The minimized statements of sql-cases.md, asked of one engine.
//
//   php minimized.php mysql <host> <port> <user> <password>   a MySQL or MariaDB server; uses the database b8_omeka only
//   php minimized.php bridge <directory> [collations]         the bridge, on SQLite in memory; with the option mysql_collations
//   php minimized.php compare <name>=<result> <name>=<result>  the answers side by side, in Markdown
//   php minimized.php lines <result of the bridge> <result of a server>
//                                                             what the bridge refuses and the server answers, one statement
//                                                             in each line, for tests/differential/probe.php of the library
//
// Every case starts with an empty database. Prints JSON: for each step the
// statement, its values, and the rows, the affected rows or the error.
// Values are bound on a server as Doctrine binds them for Omeka (PDO with
// emulated prepared statements: a PHP string is sent quoted, an integer bare);
// the bridge's Engine takes text only, so they are written into the statement
// the same way.
const DATABASE = 'b8_omeka';

[$kind] = array_slice($argv, 1);
$text = static fn ($value) => is_string($value) && !mb_check_encoding($value, 'UTF-8') ? 'hex:' . bin2hex($value) : $value;
// A statement with its values written into it, in one line: a string as a
// MySQL literal, an integer bare, one per question mark.
$inline = static function (string $sql, array $params): string {
    $values = array_values($params);
    return preg_replace_callback('/\?/', static function () use (&$values) {
        $value = array_shift($values);
        return is_int($value) ? (string) $value : "'" . str_replace(['\\', "'"], ['\\\\', "''"], (string) $value) . "'";
    }, preg_replace('/\s*\n\s*/', ' ', $sql));
};

if ($kind === 'compare') {
    // The answers of several runs side by side in Markdown; the first run is the reference.
    $runs = [];
    foreach (array_slice($argv, 2) as $pair) {
        [$name, $file] = explode('=', $pair, 2);
        $runs[$name] = json_decode((string) file_get_contents($file), true, 64, JSON_THROW_ON_ERROR);
    }
    $asked = static fn (array $case) => array_values(array_filter($case['steps'], static fn ($step) => $step['step'] !== 'setup'));
    $answer = static fn (array $step) => isset($step['error'])
        ? "error {$step['error']['code']} {$step['error']['sqlstate']}: {$step['error']['message']}"
        : (isset($step['rows']) ? json_encode($step['rows'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : "affected {$step['affected']}");
    // What two answers must share to be "the same": the rows, or the number and state of the error.
    $key = static fn (array $step, bool $typed) => isset($step['error'])
        ? "error {$step['error']['code']} {$step['error']['sqlstate']}"
        : json_encode($typed ? ($step['rows'] ?? $step['affected']) : array_map(static fn ($row) => array_map(static fn ($v) => $v === null ? null : (string) $v, $row), $step['rows'] ?? [[$step['affected']]]));
    $cell = static fn (string $text) => '`' . str_replace(['`', '|', "\n"], ["'", '\\|', ' '], mb_strlen($text) > 150 ? mb_substr($text, 0, 150) . '…' : $text) . '`';
    $names = array_keys($runs);
    $reference = $runs[$names[0]];
    $counts = array_fill_keys(array_slice($names, 1), ['same' => 0, 'type only' => 0, 'differs' => 0]);
    $lines = [];
    foreach ($reference['cases'] as $number => $case) {
        $lines[] = "\n## $number. {$case['title']}\n";
        $lines[] = '| step | ' . implode(' | ', $names) . ' |';
        $lines[] = '|---|' . str_repeat('---|', count($names));
        foreach ($asked($case) as $i => $step) {
            $cells = [$cell($answer($step))];
            foreach (array_slice($names, 1) as $name) {
                $other = $asked($runs[$name]['cases'][$number])[$i];
                $verdict = $key($other, true) === $key($step, true) ? 'same' : ($key($other, false) === $key($step, false) ? 'type only' : 'differs');
                ++$counts[$name][$verdict];
                $cells[] = ['same' => '', 'type only' => '**type** ', 'differs' => '**differs** '][$verdict] . $cell($answer($other));
            }
            $lines[] = '| ' . str_replace('|', '\\|', $step['step']) . ' | ' . implode(' | ', $cells) . ' |';
        }
        foreach ($runs as $name => $run) {
            foreach ($run['cases'][$number]['steps'] as $step) {
                if ($step['step'] === 'setup') {
                    $lines[] = "\nSetup refused on $name: " . $cell($step['sql']) . ' → ' . $cell($answer($step));
                }
            }
        }
    }
    echo "# The minimized statements of sql-cases.md, answer by answer\n\n";
    foreach ($runs as $name => $run) {
        echo "- $name: ", $run['engine']['name'], isset($run['engine']['sqlite']) ? " on SQLite {$run['engine']['sqlite']}" . (($run['engine']['commit'] ?? null) ? ", commit {$run['engine']['commit']}" : '') : " ({$run['engine']['driver']})", "\n";
    }
    echo "\nThe reference is $names[0]. \"type\" marks an answer with the same values in another PHP type (a string for a number);\n\"differs\" marks other rows, or an error with another number or state. Two errors with the same number and state count as the same.\n\n";
    echo "| compared with $names[0] | same | type only | differs |\n|---|---:|---:|---:|\n";
    foreach ($counts as $name => $count) {
        echo "| $name | {$count['same']} | {$count['type only']} | {$count['differs']} |\n";
    }
    echo implode("\n", $lines), "\n";
    exit(0);
}

if ($kind === 'mysql') {
    [, , $host, $port, $user, $password] = $argv;
    $pdo = new PDO("mysql:host=$host;port=$port;charset=utf8mb4", $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $engine = ['name' => $pdo->query('SELECT VERSION()')->fetchColumn(), 'driver' => 'pdo_mysql, emulated prepares'];
    $fresh = static function () use ($pdo): void {
        $pdo->exec('DROP DATABASE IF EXISTS `' . DATABASE . '`');
        $pdo->exec('CREATE DATABASE `' . DATABASE . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        $pdo->exec('USE `' . DATABASE . '`');
    };
    $run = static function (string $sql, array $params) use ($pdo, $text): array {
        try {
            $statement = $pdo->prepare($sql);
            foreach (array_values($params) as $i => $value) {
                $statement->bindValue($i + 1, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
            }
            $statement->execute();
            return $statement->columnCount() > 0
                ? ['rows' => array_map(static fn ($row) => array_map($text, $row), $statement->fetchAll(PDO::FETCH_NUM))]
                : ['affected' => $statement->rowCount()];
        } catch (PDOException $e) {
            return ['error' => ['code' => $e->errorInfo[1] ?? $e->getCode(), 'sqlstate' => $e->errorInfo[0] ?? null, 'message' => $e->errorInfo[2] ?? $e->getMessage()]];
        }
    };
    $done = static fn () => $pdo->exec('DROP DATABASE IF EXISTS `' . DATABASE . '`');
} elseif ($kind === 'bridge') {
    require $argv[2] . '/autoload.php';
    $source = json_decode((string) @file_get_contents($argv[2] . '/SOURCE.json'), true);
    $db = null;
    $commit = trim((string) shell_exec('git -C ' . escapeshellarg($argv[2]) . ' rev-parse HEAD 2>/dev/null'));
    $engine = ['name' => 'mysql-sqlite-bridge', 'source' => $source, 'commit' => $commit ?: null, 'sqlite' => (new PDO('sqlite::memory:'))->query('SELECT sqlite_version()')->fetchColumn()];
    $fresh = static function () use (&$db): void {
        $db = MysqlSqliteBridge\Engine::open(':memory:', in_array('collations', $GLOBALS['argv'], true) ? ['mysql_collations' => true] : []);
    };
    $run = static function (string $sql, array $params) use (&$db, $text, $inline): array {
        try {
            $result = $db->query($inline($sql, $params));
            return $result->hasRows ? ['rows' => array_map(static fn ($row) => array_map($text, array_values($row)), $result->rows)] : ['affected' => $result->affectedRows];
        } catch (Throwable $e) {
            return ['error' => ['code' => $e->errno ?? $e->getCode(), 'sqlstate' => $e->sqlState ?? null, 'message' => $e->getMessage(), 'class' => get_class($e)]];
        }
    };
    $done = static fn () => null;
} elseif ($kind !== 'lines') {
    fwrite(STDERR, "usage: php minimized.php mysql <host> <port> <user> <password> | bridge <directory> | compare <name>=<result> … | lines <result of the bridge> <result of a server>\n");
    exit(2);
}

// ---- schemas and rows of sql-cases.md ------------------------------------------

$value = [
    'CREATE TABLE `value` (`id` int NOT NULL AUTO_INCREMENT, `resource_id` int NOT NULL, `property_id` int NOT NULL, `value` longtext COLLATE utf8mb4_unicode_ci, `uri` longtext COLLATE utf8mb4_unicode_ci, PRIMARY KEY (`id`), KEY `value` (`value`(190))) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
    "INSERT INTO `value` (resource_id, property_id, `value`) VALUES (1, 2, 'José'), (2, 2, 'Jose'), (3, 2, 'JOSÉ'), (4, 2, 'jose'), (5, 2, 'Josefina'), (6, 2, 'María José'), (7, 2, 'Straße'), (8, 2, 'Strasse'), (9, 2, 'Ñandú'), (10, 2, 'Nandu')",
];
$fulltext = [
    'CREATE TABLE `fulltext_search` (`id` int NOT NULL, `resource` varchar(190) COLLATE utf8mb4_unicode_ci NOT NULL, `owner_id` int DEFAULT NULL, `is_public` tinyint(1) NOT NULL, `title` longtext COLLATE utf8mb4_unicode_ci, `text` longtext COLLATE utf8mb4_unicode_ci, PRIMARY KEY (`id`,`resource`), FULLTEXT KEY `IDX_AA31FE4A2B36786B3B8BA7C7` (`title`,`text`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
    "INSERT INTO fulltext_search (id, resource, owner_id, is_public, title, `text`) VALUES
      (1, 'items', 1, 1, 'Lighthouse survey', 'Lighthouse survey\\nNotes on the keeper and the tide tables.'),
      (2, 'items', 1, 1, 'Lighthouse lighthouse lighthouse', 'Lighthouse lighthouse lighthouse\\nThe lighthouse keeper kept a lighthouse ledger.'),
      (3, 'items', 1, 1, 'Harbor ledger', 'Harbor ledger\\nA lighthouse stands by the harbor; the lighthouse lamp.'),
      (4, 'items', 1, 1, 'Zanzibar lighthouse survey', 'Zanzibar lighthouse survey\\nRare zanzibar record.'),
      (5, 'items', 1, 1, 'Tide keeper', 'Tide keeper\\nThe keeper tide phrase is reversed here: tide keeper.'),
      (6, 'items', 1, 1, 'Archive box alpha', 'Archive box alpha\\nCommon archive shelf.'),
      (7, 'items', 1, 1, 'Archive box beta', 'Archive box beta\\nCommon archive shelf.'),
      (8, 'items', 1, 1, 'Archive box gamma', 'Archive box gamma\\nCommon archive shelf.'),
      (9, 'items', 1, 1, 'Archive box delta', 'Archive box delta\\nCommon archive shelf.'),
      (10, 'items', 1, 1, 'Archive box epsilon', 'Archive box epsilon\\nCommon archive shelf.'),
      (11, 'items', 1, 1, 'Archive box zeta', 'Archive box zeta\\nCommon archive shelf.'),
      (12, 'items', 1, 1, 'Archive box eta', 'Archive box eta\\nCommon archive shelf.'),
      (13, 'items', 1, 1, 'Archive box theta', 'Archive box theta\\nCommon archive shelf.'),
      (14, 'items', 1, 1, 'Archive box iota', 'Archive box iota\\nCommon archive shelf.'),
      (15, 'items', 1, 1, 'Archive box kappa', 'Archive box kappa\\nCommon archive shelf.'),
      (16, 'items', 1, 1, 'Archive box lambda', 'Archive box lambda\\nCommon archive shelf.'),
      (17, 'items', 1, 1, 'Archive box omicron', 'Archive box omicron\\nCommon archive shelf.'),
      (18, 'items', 1, 1, 'Canción del mar', 'Canción del mar\\nUna canción sobre el mar y el faro.'),
      (19, 'items', 1, 1, 'cancion popular', 'cancion popular\\nLetra de cancion sin tilde.')",
];
$features = [
    "CREATE TABLE mapping_feature (id INT UNSIGNED AUTO_INCREMENT NOT NULL, item_id INT NOT NULL, media_id INT DEFAULT NULL, `label` VARCHAR(255) DEFAULT NULL, geography GEOMETRY NOT NULL COMMENT '(DC2Type:geography)', INDEX IDX_34879C46126F525E (item_id), INDEX IDX_34879C46EA9FDD75 (media_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB",
    "INSERT INTO mapping_feature (item_id, label, geography) VALUES
      (1, 'Santa Cruz point', ST_GeomFromText('POINT(-16.2518 28.4636)')),
      (2, 'La Laguna point', ST_GeomFromText('POINT(-16.3159 28.4874)')),
      (2, 'La Laguna line', ST_GeomFromText('LINESTRING(-16.32 28.48,-16.3 28.5)')),
      (2, 'North Tenerife area', ST_GeomFromText('POLYGON((-16.4 28.4,-16.2 28.4,-16.2 28.6,-16.4 28.6,-16.4 28.4))')),
      (3, 'Madrid, moved', ST_GeomFromText('POINT(-3.7 40.42)')),
      (4, 'Reykjavik point', ST_GeomFromText('POINT(-21.9426 64.1466)')),
      (6, 'Marker from the form', ST_GeomFromText('POINT(-15.4134 28.0997)'))",
];
$geometryTable = static fn (string $name, string $type) => "CREATE TABLE `$name` (`id` INT AUTO_INCREMENT NOT NULL, `resource_id` INT NOT NULL, `property_id` INT NOT NULL, `value` GEOMETRY NOT NULL COMMENT '(DC2Type:$type)', INDEX IDX_{$type}_R (`resource_id`), INDEX IDX_{$type}_P (`property_id`), SPATIAL INDEX idx_value (`value`), PRIMARY KEY(`id`)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB";
$geographyPoints = "INSERT INTO data_type_geography (resource_id, property_id, value) VALUES (1, 40, ST_GeomFromText('POINT(-16.2518 28.4636)')), (2, 40, ST_GeomFromText('POINT(-16.3159 28.4874)')), (3, 40, ST_GeomFromText('POINT(-3.7038 40.4168)'))";
$geographyShapes = "INSERT INTO data_type_geography (resource_id, property_id, value) VALUES (8, 40, ST_GeomFromText('POLYGON((-16.4 28.4,-16.2 28.4,-16.2 28.6,-16.4 28.6,-16.4 28.4))')), (9, 40, ST_GeomFromText('LINESTRING(-16.32 28.48,-16.3 28.5)'))";
// What the module runs after each save, here for every row at once.
$setSrid = 'UPDATE `data_type_geography` SET `value` = ST_SRID(`value`, 4326) WHERE ST_SRID(`value`) != 4326';
$selectList = 'm0_.id AS id_0, m0_.label AS label_1, ST_AsBinary(m0_.geography) AS geography_2, m0_.item_id AS item_id_3, m0_.media_id AS media_id_4';
$radius = "SELECT $selectList FROM mapping_feature m0_ WHERE ST_Intersects(ST_Buffer(ST_GeomFromText(?), ?), m0_.geography) = 1 GROUP BY m0_.id ORDER BY m0_.id ASC LIMIT 100";
$duplicate = "SELECT $selectList FROM mapping_feature m0_ WHERE m0_.item_id = ? AND ST_GeometryType(m0_.geography) = 'POINT' AND ST_Intersects(ST_Buffer(ST_GeomFromText(?), 0.00001), m0_.geography) = 1 LIMIT 1";
$match = 'SELECT f2_.id, f2_.title FROM fulltext_search f2_ WHERE f2_.resource = ? AND MATCH (f2_.title, f2_.text) AGAINST (?) > 0 ORDER BY MATCH (f2_.title, f2_.text) AGAINST (?) DESC LIMIT ';
$each = static fn (string $table, string $column, array $calls) => array_map(static fn ($call) => [$call, "SELECT COUNT(*), COUNT($call) FROM $table WHERE ST_GeometryType($column) = 'POINT'"], $calls);
$setup = static fn (array $statements) => array_map(static fn ($sql) => ['setup', $sql], $statements);

$cases = [
    '1' => ['title' => '= on a utf8mb4_unicode_ci column', 'steps' => [
        ...$setup($value),
        ...array_map(static fn ($bound) => [$bound, 'SELECT resource_id FROM `value` WHERE property_id = 2 AND (`value` = ? OR uri = ?) ORDER BY resource_id', [$bound, $bound]], ['José', 'Jose', 'JOSÉ', 'jose', 'josé', 'Straße', 'strasse', 'Ñandú', 'nandu']),
    ]],
    '2' => ['title' => 'the negated form', 'steps' => [
        ...$setup($value),
        ['setup', 'CREATE TABLE resource (id INT NOT NULL PRIMARY KEY)'],
        ['setup', 'INSERT INTO resource (id) VALUES (1), (2), (3), (4), (5), (6), (7), (8), (9), (10)'],
        ...array_map(static fn ($bound) => [$bound, 'SELECT r0_.id FROM resource r0_ LEFT JOIN `value` v2_ ON r0_.id = v2_.resource_id AND (v2_.property_id = 2 AND (v2_.`value` = ? OR v2_.uri = ?)) WHERE v2_.id IS NULL GROUP BY r0_.id ORDER BY r0_.id ASC', [$bound, $bound]], ['José', 'Jose', 'Straße']),
    ]],
    '3' => ['title' => 'MATCH … AGAINST in natural-language mode', 'steps' => [
        ...$setup($fulltext),
        ...array_map(static fn ($search) => [$search, $match . '100', ['items', $search, $search]], ['lighthouse', 'zanzibar lighthouse', '+lighthouse -survey', 'keeper', '"keeper tide"', '+harbor +(lamp ledger)', 'cancion', 'canción', 'light*', 'the']),
        ['archive, LIMIT 5', $match . '5', ['items', 'archive', 'archive']],
        ['archive, LIMIT 5 OFFSET 5', $match . '5 OFFSET 5', ['items', 'archive', 'archive']],
        ['archive, LIMIT 5 OFFSET 10', $match . '5 OFFSET 10', ['items', 'archive', 'archive']],
        ['scores of "zanzibar lighthouse"', "SELECT id, MATCH (title, text) AGAINST ('zanzibar lighthouse') FROM fulltext_search WHERE id <= 4 ORDER BY id"],
        ['scores of "archive"', "SELECT COUNT(*), COUNT(DISTINCT MATCH (title, text) AGAINST ('archive')) FROM fulltext_search WHERE MATCH (title, text) AGAINST ('archive') > 0"],
    ]],
    '4' => ['title' => 'Mapping: search by radius', 'steps' => [
        ...$setup($features),
        ['20 km of Santa Cruz', $radius, ['POINT(-16.2507843 28.4671780)', '0.17966305541376168']],
        ['2 km of Santa Cruz', $radius, ['POINT(-16.2507843 28.4671780)', '0.017966305541376168']],
        ['3 miles of Santa Cruz', $radius, ['POINT(-16.2507843 28.4671780)', '0.043370949198522926']],
        ['50 km of Reykjavik', $radius, ['POINT(-21.9422367 64.1459810)', '0.44915763853440416']],
        ['unknown address', "SELECT $selectList FROM mapping_feature m0_ WHERE m0_.id = 0 GROUP BY m0_.id ORDER BY m0_.id ASC LIMIT 100"],
    ]],
    '5' => ['title' => 'Mapping: the duplicate check of "copy coordinates"', 'steps' => [
        ...$setup($features),
        ['before the first copy', $duplicate, [5, 'POINT(-16.2518 28.4636)']],
        ['the copy', 'INSERT INTO mapping_feature (label, geography, item_id, media_id) VALUES (NULL, ST_GeomFromText(?), ?, NULL)', ['POINT(-16.2518 28.4636)', 5]],
        ['before the second copy', $duplicate, [5, 'POINT(-16.2518 28.4636)']],
    ]],
    '6' => ['title' => 'Mapping: the grouped map block', 'steps' => [
        ...$setup($features),
        ['setup', 'CREATE TABLE resource (id INT NOT NULL PRIMARY KEY, is_public TINYINT(1) NOT NULL)'],
        ['setup', 'CREATE TABLE item (id INT NOT NULL PRIMARY KEY)'],
        ['setup', 'CREATE TABLE `value` (id INT AUTO_INCREMENT NOT NULL PRIMARY KEY, resource_id INT NOT NULL, property_id INT NOT NULL)'],
        ['setup', 'CREATE TABLE item_site (item_id INT NOT NULL, site_id INT NOT NULL, PRIMARY KEY (item_id, site_id))'],
        ['setup', 'INSERT INTO resource (id, is_public) VALUES (1, 1), (2, 1), (3, 1), (4, 1), (6, 1)'],
        ['setup', 'INSERT INTO item (id) VALUES (1), (2), (3), (4), (6)'],
        ['setup', 'INSERT INTO `value` (resource_id, property_id) VALUES (1, 1), (2, 1), (3, 1), (4, 1), (6, 1)'],
        ['setup', 'INSERT INTO item_site (item_id, site_id) VALUES (1, 1), (2, 1), (3, 1), (4, 1), (6, 1)'],
        ['the block\'s test', 'SELECT ST_COLLECT(null)'],
        ['groups as polygons', 'SELECT COUNT(DISTINCT item.id) AS count, value.property_id, ST_AsGeoJSON(ST_ConvexHull(ST_Collect(geography))) AS geography FROM mapping_feature INNER JOIN item ON mapping_feature.item_id = item.id INNER JOIN value ON item.id = value.resource_id INNER JOIN item_site ON item.id = item_site.item_id INNER JOIN resource ON item.id = resource.id WHERE value.property_id IN (?) AND item_site.site_id = ? AND resource.is_public = 1 GROUP BY value.property_id', [1, 1]],
        ['groups as points', 'SELECT COUNT(DISTINCT item.id) AS count, value.property_id, ST_AsGeoJSON(ST_Centroid(ST_ConvexHull(ST_Collect(geography)))) AS geography FROM mapping_feature INNER JOIN item ON mapping_feature.item_id = item.id INNER JOIN value ON item.id = value.resource_id INNER JOIN item_site ON item.id = item_site.item_id INNER JOIN resource ON item.id = resource.id WHERE value.property_id IN (?) AND item_site.site_id = ? AND resource.is_public = 1 GROUP BY value.property_id', [1, 1]],
    ]],
    '7' => ['title' => 'DataTypeGeometry: searches', 'steps' => [
        ['setup', $geometryTable('data_type_geography', 'geography')],
        ['setup', $geometryTable('data_type_geometry', 'geometry')],
        ['setup', $geographyPoints],
        ['setup', "INSERT INTO data_type_geometry (resource_id, property_id, value) VALUES (4, 40, ST_GeomFromText('POINT(5 5)')), (5, 40, ST_GeomFromText('POINT(500 500)')), (6, 40, ST_GeomFromText('POINT(3 4)')), (7, 40, ST_GeomFromText('POINT(12 -34)')), (10, 40, ST_GeomFromText('POLYGON((1 1,9 1,9 9,1 9,1 1))'))"],
        ['the module\'s UPDATE after a save', $setSrid],
        ['around 20 km, points only', 'SELECT d2_.resource_id FROM data_type_geography d2_ WHERE ST_Distance_Sphere(ST_GeomFromText(?, ?), d2_.value) <= ? ORDER BY d2_.resource_id', ['POINT(-16.2507843 28.467178)', 4326, '20000']],
        ['around 2000 km, points only', 'SELECT d2_.resource_id FROM data_type_geography d2_ WHERE ST_Distance_Sphere(ST_GeomFromText(?, ?), d2_.value) <= ? ORDER BY d2_.resource_id', ['POINT(-16.2507843 28.467178)', 4326, '2000000']],
        ['around 20 km, latitude first', 'SELECT d2_.resource_id FROM data_type_geography d2_ WHERE ST_Distance_Sphere(ST_GeomFromText(?, ?), d2_.value) <= ? ORDER BY d2_.resource_id', ['POINT(28.467178 -16.2507843)', 4326, '20000']],
        ['setup', $geographyShapes],
        ['the module\'s UPDATE after a save', $setSrid],
        ['around 20 km, with a polygon and a line stored', 'SELECT d2_.resource_id FROM data_type_geography d2_ WHERE ST_Distance_Sphere(ST_GeomFromText(?, ?), d2_.value) <= ? ORDER BY d2_.resource_id', ['POINT(-16.2507843 28.467178)', 4326, '20000']],
        ['mapbox', 'SELECT d2_.resource_id FROM data_type_geography d2_ WHERE MBRContains(ST_GeomFromText(?, ?), d2_.value) = 1 ORDER BY d2_.resource_id', ['Polygon((-17 28, -16 28, -16 29, -17 29, -17 28))', 4326]],
        ['mapbox, latitude first', 'SELECT d2_.resource_id FROM data_type_geography d2_ WHERE MBRContains(ST_GeomFromText(?, ?), d2_.value) = 1 ORDER BY d2_.resource_id', ['Polygon((28 -17, 28 -16, 29 -16, 29 -17, 28 -17))', 4326]],
        ['area', 'SELECT d2_.resource_id FROM data_type_geography d2_ WHERE ST_Contains(ST_GeomFromText(?, ?), d2_.value) = 1 ORDER BY d2_.resource_id', ['POLYGON((-17 28,-16 28,-16 29,-17 29,-17 28))', 4326]],
        ['box', 'SELECT d2_.resource_id FROM data_type_geometry d2_ WHERE MBRContains(ST_GeomFromText(?, ?), d2_.value) = 1 ORDER BY d2_.resource_id', ['Polygon((0 0, 20 0, 20 20, 0 20, 0 0))', 0]],
        ['zone', 'SELECT d2_.resource_id FROM data_type_geometry d2_ WHERE ST_Contains(ST_GeomFromText(?, ?), d2_.value) = 1 ORDER BY d2_.resource_id', ['POLYGON((0 0,20 0,20 20,0 20,0 0))', 0]],
    ]],
    '8' => ['title' => 'DataTypeGeometry: ST_SRID(value, 4326)', 'steps' => [
        ['setup', $geometryTable('data_type_geography', 'geography')],
        ['setup', $geographyPoints],
        ['setup', $geographyShapes],
        ['before', 'SELECT ST_SRID(value), COUNT(*) FROM data_type_geography GROUP BY ST_SRID(value)'],
        ['the UPDATE for resource 1', 'UPDATE `data_type_geography` SET `value` = ST_SRID(`value`, 4326) WHERE `resource_id` = ? AND ST_SRID(`value`) != 4326', [1]],
        ['the UPDATE for every row', $setSrid],
        ['after', 'SELECT ST_SRID(value), COUNT(*) FROM data_type_geography GROUP BY ST_SRID(value)'],
        ['the text of the stored values', 'SELECT resource_id, ST_AsText(value), ST_X(value), ST_Y(value) FROM data_type_geography WHERE resource_id <= 3 ORDER BY resource_id'],
    ]],
    '9' => ['title' => 'DataTypeGeometry: the configuration page\'s check', 'steps' => [
        ['setup', $geometryTable('data_type_geography', 'geography')],
        ['setup', 'CREATE TABLE resource (id INT NOT NULL PRIMARY KEY, resource_type VARCHAR(190) NOT NULL)'],
        ['setup', "INSERT INTO resource (id, resource_type) VALUES (1, 'Omeka\\\\Entity\\\\Item'), (2, 'Omeka\\\\Entity\\\\Item'), (3, 'Omeka\\\\Entity\\\\Item'), (8, 'Omeka\\\\Entity\\\\Item'), (9, 'Omeka\\\\Entity\\\\Item')"],
        ['setup', $geographyPoints],
        ['setup', $geographyShapes],
        ['with SRID 0', 'SELECT DISTINCT `g`.`resource_id`, `r`.`resource_type` FROM `data_type_geography` AS `g` INNER JOIN `resource` AS `r` ON `r`.`id` = `g`.`resource_id` WHERE ST_X(ST_Centroid(`g`.`value`)) NOT BETWEEN -180 AND 180 OR ST_Y(ST_Centroid(`g`.`value`)) NOT BETWEEN -90 AND 90 ORDER BY `g`.`resource_id`'],
        ['the module\'s UPDATE after a save', $setSrid],
        ['with the SRID the module sets', 'SELECT DISTINCT `g`.`resource_id`, `r`.`resource_type` FROM `data_type_geography` AS `g` INNER JOIN `resource` AS `r` ON `r`.`id` = `g`.`resource_id` WHERE ST_X(ST_Centroid(`g`.`value`)) NOT BETWEEN -180 AND 180 OR ST_Y(ST_Centroid(`g`.`value`)) NOT BETWEEN -90 AND 90 ORDER BY `g`.`resource_id`'],
    ]],
    '10' => ['title' => 'spatial functions one by one', 'steps' => [
        ...$setup($features),
        ...$each('mapping_feature', 'geography', [
            'ST_AsText(geography)', 'ST_AsBinary(geography)', 'ST_GeometryType(geography)', 'ST_SRID(geography)', 'ST_X(geography)', 'ST_Y(geography)', 'ST_AsGeoJSON(geography)',
            "ST_Intersects(ST_GeomFromText('POINT(-16.2518 28.4636)'), geography)", "ST_Intersects(ST_Buffer(ST_GeomFromText('POINT(-16.2507843 28.4671780)'), 0.1), geography)",
            "ST_Contains(ST_GeomFromText('POLYGON((-17 28,-16 28,-16 29,-17 29,-17 28))'), geography)", "ST_Within(geography, ST_GeomFromText('POLYGON((-17 28,-16 28,-16 29,-17 29,-17 28))'))",
            "ST_Distance(ST_GeomFromText('POINT(-16.2507843 28.4671780)'), geography)", "ST_Distance_Sphere(ST_GeomFromText('POINT(-16.2507843 28.4671780)'), geography)",
            'ST_Centroid(geography)', 'ST_Envelope(geography)', 'ST_ConvexHull(geography)', 'ST_Buffer(geography, 0.01)', 'ST_Length(geography)', 'ST_Area(geography)',
            "MBRContains(ST_GeomFromText('POLYGON((-17 28,-16 28,-16 29,-17 29,-17 28))'), geography)", "MBRIntersects(ST_GeomFromText('POINT(-16.2518 28.4636)'), geography)",
            'ST_SRID(geography, 4326)', "ST_GeomFromText('POINT(-16.25 28.46)', 4326)", 'Point(-16.25, 28.46)',
        ]),
    ]],
    '11' => ['title' => 'SHOW CREATE TABLE with a SPATIAL index', 'steps' => [
        ['setup', $geometryTable('data_type_geography', 'geography')],
        ['the table', 'SHOW CREATE TABLE data_type_geography'],
    ]],
    '12' => ['title' => 'a table that does not exist', 'steps' => [
        ['missing', 'SELECT 1 FROM `annotation` LIMIT 1'],
        ['setup', 'CREATE TABLE annotation (id INT NOT NULL PRIMARY KEY)'],
        ['present and empty', 'SELECT 1 FROM `annotation` LIMIT 1'],
    ]],
];

if ($kind === 'lines') {
    // One session for every case: the tables of all of them are dropped before each one.
    [$bridge, $server] = array_map(static fn ($file) => json_decode((string) file_get_contents($file), true, 64, JSON_THROW_ON_ERROR), array_slice($argv, 2, 2));
    $asked = static fn (array $case) => array_values(array_filter($case['steps'], static fn ($step) => $step['step'] !== 'setup'));
    $said = static fn (array $step) => isset($step['error'])
        ? "error {$step['error']['code']}: {$step['error']['message']}"
        : (isset($step['rows']) ? substr(json_encode($step['rows'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 0, 300) : "{$step['affected']} rows affected");
    echo "-- Statements of Omeka S and its modules Mapping, DataTypeGeometry and Cartography that the bridge\n-- ({$bridge['engine']['name']}", ($bridge['engine']['commit'] ?? null) ? ", commit {$bridge['engine']['commit']}" : '', ') refuses and ', str_contains($server['engine']['name'], 'MariaDB') ? '' : 'MySQL ', "{$server['engine']['name']} answers,\n-- each with the tables and rows it needs. Before each one: what the two said.\n";
    foreach ($cases as $number => $case) {
        $lines = [];
        $found = 0;
        $at = 0;
        foreach ($case['steps'] as $step) {
            [$label, $sql] = $step;
            $line = $inline($sql, $step[2] ?? []);
            if ($label === 'setup') {
                $lines[] = $line;
                continue;
            }
            $refused = $asked($bridge['cases'][$number])[$at];
            $answered = $asked($server['cases'][$number])[$at];
            $at += 1;
            $wanted = isset($refused['error']) && !isset($answered['error']);
            $found += (int) $wanted;
            // A statement that changes rows is kept for the ones after it.
            if ($wanted || !preg_match('/^\s*(?:SELECT|SHOW)\b/i', $sql)) {
                array_push($lines, "-- $label. The bridge: " . $said($refused) . '. The server: ' . $said($answered) . '.', $line);
            }
        }
        if ($found) {
            echo "--\n-- Case $number: {$case['title']}\n", 'DROP TABLE IF EXISTS `value`, fulltext_search, mapping_feature, resource, item, item_site, data_type_geography, data_type_geometry, annotation', "\n", implode("\n", $lines), "\n";
        }
    }
    exit(0);
}

$out = ['engine' => $engine, 'cases' => []];
foreach ($cases as $number => $case) {
    $fresh();
    $steps = [];
    foreach ($case['steps'] as $step) {
        [$label, $sql] = $step;
        $params = $step[2] ?? [];
        $answer = $run($sql, $params);
        // The schema and the rows are shown only when one of them fails.
        if ($label !== 'setup' || isset($answer['error'])) {
            $steps[] = ['step' => $label, 'sql' => $sql, 'params' => $params] + $answer;
        }
    }
    $out['cases'][$number] = ['title' => $case['title'], 'steps' => $steps];
}
$done();
echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), "\n";
