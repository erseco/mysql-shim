<?php

declare(strict_types=1);

/**
 * Times the searches of the Mapping module of Omeka S over tables of features, and gives the times in milliseconds:
 *
 *     php tests/workload/spatial.php 1000 10000 50000
 *
 * Nine features of ten are points and the others lines and polygons, spread over two degrees around the place of the
 * search. No row has an index to help: SQLite calls ST_Intersects() once for each one.
 */
require __DIR__ . '/../../autoload.php';

foreach (array_map(intval(...), array_slice($argv, 1)) as $features) {
    $engine = MysqlSqliteBridge\Engine::open(':memory:');
    $engine->query('CREATE TABLE mapping_feature (id INT UNSIGNED AUTO_INCREMENT NOT NULL, item_id INT NOT NULL, media_id INT DEFAULT NULL, `label` VARCHAR(255) DEFAULT NULL,'
        . ' geography GEOMETRY NOT NULL, INDEX IDX_34879C46126F525E (item_id), INDEX IDX_34879C46EA9FDD75 (media_id), PRIMARY KEY(id))');
    // The same features every time.
    mt_srand(20261230);
    $inserts = [];
    $engine->query('START TRANSACTION');
    for ($i = 0; $i < $features; ++$i) {
        [$x, $y] = [-17.25 + mt_rand(0, 2000000) / 1e6, 27.47 + mt_rand(0, 2000000) / 1e6];
        $wkt = match ($i % 20) {
            0 => sprintf('LINESTRING(%F %F,%F %F)', $x, $y, $x + 0.01, $y + 0.01),
            1 => sprintf('POLYGON((%1$F %2$F,%3$F %2$F,%3$F %4$F,%1$F %4$F,%1$F %2$F))', $x, $y, $x + 0.01, $y + 0.01),
            default => sprintf('POINT(%F %F)', $x, $y),
        };
        $before = hrtime(true);
        $engine->query("INSERT INTO mapping_feature (geography, item_id) VALUES (ST_GeomFromText('$wkt'), " . (intdiv($i, 3) + 1) . ')');
        $inserts[] = (hrtime(true) - $before) / 1e6;
    }
    $engine->query('COMMIT');

    $columns = 'm0_.id AS id_0, m0_.`label` AS label_1, ST_AsBinary(m0_.geography) AS geography_2, m0_.item_id AS item_id_3, m0_.media_id AS media_id_4';
    $near = static fn (string $radius): string => "FROM mapping_feature m0_ WHERE ST_Intersects(ST_Buffer(ST_GeomFromText('POINT(-16.2507843 28.4671780)'), '$radius'), m0_.geography) = 1";
    $kinds = [
        'the search of the module, 20 km, 100 rows at most' => "SELECT $columns " . $near('0.17966305541376168') . ' GROUP BY m0_.id ORDER BY m0_.id ASC LIMIT 100',
        'the search of the module, 2 km' => "SELECT $columns " . $near('0.017966305541376168') . ' GROUP BY m0_.id ORDER BY m0_.id ASC LIMIT 100',
        'every row, 20 km: most are left or right of the place' => 'SELECT COUNT(*) ' . $near('0.17966305541376168'),
        'every row, 200 km: none is, and each one is compared' => 'SELECT COUNT(*) ' . $near('1.7966305541376168'),
        'is there a point of the item here, before a copy' => "SELECT m0_.id AS id_0 FROM mapping_feature m0_ WHERE m0_.item_id = 7 AND ST_GeometryType(m0_.geography) = 'POINT'"
            . " AND ST_Intersects(ST_Buffer(ST_GeomFromText('POINT(-16.2518 28.4636)'), 0.00001), m0_.geography) = 1 LIMIT 1",
        'every row, the kind of its geometry and nothing compared' => "SELECT COUNT(*) FROM mapping_feature WHERE ST_GeometryType(geography) = 'POINT'",
        'every row, without a function of ours' => 'SELECT COUNT(*) FROM mapping_feature WHERE LENGTH(geography) > 0',
    ];
    sort($inserts);
    $times = ['INSERT of a feature' => [$inserts[0], $inserts[intdiv($features, 2)], $inserts[$features - 1], $features]];
    foreach ($kinds as $name => $sql) {
        $taken = [];
        for ($i = 0; $i < 15; ++$i) {
            $before = hrtime(true);
            $rows = $engine->query($sql)->rows;
            $taken[] = (hrtime(true) - $before) / 1e6;
        }
        sort($taken);
        // The least, the median and the most, and what was found: the number of rows, or the number that a COUNT gives.
        $times[$name] = [$taken[0], $taken[7], $taken[14], count($rows) === 1 && count($rows[0]) === 1 ? $rows[0][0] : count($rows)];
    }
    echo json_encode(['features' => $features, 'php' => PHP_VERSION, 'ms' => array_map(static fn (array $time): array => [round($time[0], 3), round($time[1], 3), round($time[2], 3), $time[3]], $times)]), "\n";
}
