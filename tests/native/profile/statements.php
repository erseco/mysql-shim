<?php

declare(strict_types=1);

// A ceiling on savings for already-compatible SELECTs. No changes to the engine's execution path.
$pdo = new PDO('sqlite::memory:');
$pdo->exec('CREATE TABLE items (id INTEGER PRIMARY KEY, label TEXT)');
$pdo->exec("WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i+1 FROM n WHERE i<10000)
    INSERT INTO items SELECT i, 'item ' || i FROM n");

$cpu = static function (): int {
    $usage = getrusage();

    return ($usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec']) * 1000000
        + $usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec'];
};
$sample = static function (int $limit, int $variants) use ($pdo, $cpu): array {
    $allocated = memory_get_usage();
    $cache = [];
    $hits = $checksum = 0;
    $before = $cpu();
    $started = hrtime(true);
    for ($i = 0; $i < 3000; ++$i) {
        $id = 1 + ($i * 43) % 10000;
        $sql = 'SELECT id FROM items WHERE id = ? AND id > ' . ($i % $variants);
        $stmt = $cache[$sql] ?? null;
        if ($stmt === null) {
            $stmt = $pdo->prepare($sql);
        } else {
            ++$hits;
            unset($cache[$sql]);
        }
        $stmt->bindValue(1, $id, PDO::PARAM_INT);
        $stmt->execute();
        $value = $stmt->fetchColumn();
        if ($value !== ($id > ($i % $variants) ? $id : false)) {
            throw new RuntimeException('Statement leaked a previous binding');
        }
        $checksum += (int) $value;
        $stmt->closeCursor();
        if ($limit > 0) {
            if (count($cache) === $limit) {
                unset($cache[array_key_first($cache)]);
            }
            $cache[$sql] = $stmt;
        }
        unset($stmt);
    }
    $ms = (hrtime(true) - $started) / 1e6;
    $cpuUs = $cpu() - $before;
    $retainedBytes = memory_get_usage() - $allocated;

    return compact('ms', 'cpuUs', 'hits', 'retainedBytes', 'checksum');
};

// Never give a live cursor to another caller, even if the SQL is byte-identical.
$sql = 'SELECT * FROM items ORDER BY id';
$a = $pdo->prepare($sql);
$b = $pdo->prepare($sql);
$a->execute();
$b->execute();
if ($a->fetchColumn() !== 1 || $a->fetchColumn() !== 2 || $b->fetchColumn() !== 1) {
    throw new RuntimeException('Cursors interfered');
}
$a->closeCursor();
$b->closeCursor();
$pdo->exec('ALTER TABLE items ADD COLUMN extra TEXT DEFAULT "new"');
$a->execute();
$after = $a->fetch(PDO::FETCH_ASSOC);
if (($after['extra'] ?? null) !== 'new') {
    throw new RuntimeException('Reused cursor returned stale columns after ALTER');
}
$a->closeCursor();
$raw = [];
foreach ([1, 16, 3000] as $variants) {
    for ($round = 0; $round <= 30; ++$round) {
        foreach ($round % 2 ? [0, 32] : [32, 0] as $limit) {
            $row = $sample($limit, $variants);
            if ($round > 0) {
                $raw["$variants/$limit"][] = $row;
            }
        }
        if ($round && $raw["$variants/0"][$round - 1]['checksum'] !== $raw["$variants/32"][$round - 1]['checksum']) {
            throw new RuntimeException('Mismatched reads');
        }
    }
}
echo json_encode(['php' => PHP_VERSION, 'sqlite' => $pdo->getAttribute(PDO::ATTR_SERVER_VERSION), 'samples' => $raw], JSON_THROW_ON_ERROR), "\n";
