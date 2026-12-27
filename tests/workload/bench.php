<?php

declare(strict_types=1);

/**
 * Times the library, or the translator of WordPress alone, with the same journal for both:
 *
 *     php tests/workload/bench.php lib <installed copy> [trace.jsonl]
 *     php tests/workload/bench.php alone <wp-includes/database of the plugin> [trace.jsonl]
 *
 * With a trace of instrument.php, it runs the whole of it. Without one, it gives the median of each kind of statement,
 * in microseconds, on a file with 5,000 users and 20,000 posts. bench.mjs runs this file in PHP-WASM.
 */
[, $mode, $copy] = $argv;
$trace = $argv[3] ?? '';
$file = (string) tempnam(sys_get_temp_dir(), 'bench');
$sql = [];
if ($trace !== '') {
    require __DIR__ . '/lib.php';
    foreach (read_trace($trace) as $entry) {
        $sql[] = $entry['sql'];
    }
}
$start = hrtime(true);
if ($mode === 'lib') {
    require $copy . '/autoload.php';
    $engine = MysqlShim\Engine::open($file, ['database' => 'replay', 'mysql_version' => 80400, 'pragmas' => ['journal_mode = WAL', 'synchronous = NORMAL']]);
    $run = static fn (string $statement): array => $engine->query($statement)->rows;
} else {
    require $copy . '/load.php';
    $driver = new WP_MySQL_On_SQLite("mysql-on-sqlite:path=$file;dbname=replay", null, null, ['mysql_version' => 80400]);
    $run = static function (string $statement) use ($driver): array {
        $result = $driver->query($statement);

        return $result->columnCount() > 0 ? $result->fetchAll(PDO::FETCH_NUM) : [];
    };
}

if ($sql !== []) {
    $errors = 0;
    foreach ($sql as $statement) {
        try {
            $run($statement);
        } catch (Throwable) {
            ++$errors;
        }
    }
    echo json_encode(['statements' => count($sql), 'ms' => round((hrtime(true) - $start) / 1e6, 1), 'errors' => $errors]), "\n";
    exit;
}

$run('CREATE TABLE users (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, name VARCHAR(60) NOT NULL, email VARCHAR(100) NOT NULL, status INT NOT NULL DEFAULT 0, KEY email (email))');
$run('CREATE TABLE posts (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, user_id BIGINT UNSIGNED NOT NULL, title VARCHAR(200) NOT NULL, body LONGTEXT NOT NULL, score INT NOT NULL, KEY user_id (user_id))');
$run('CREATE TABLE events (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, name VARCHAR(60) NOT NULL, made DATETIME NOT NULL)');
$insert = static function (string $into, int $first, int $rows, callable $row) use ($run): void {
    $run($into . ' VALUES ' . implode(',', array_map($row, range($first, $first + $rows - 1))));
};
$run('START TRANSACTION');
for ($i = 1; $i <= 5000; $i += 500) {
    $insert('INSERT INTO users (name, email, status)', $i, 500, static fn (int $j): string => "('user $j', 'u$j@example.com', " . $j % 5 . ')');
}
for ($i = 1; $i <= 20000; $i += 500) {
    $insert('INSERT INTO posts (user_id, title, body, score)', $i, 500, static fn (int $j): string => '(' . ($j % 5000 + 1) . ", 'title $j', 'some text for the post $j', " . $j * 7919 % 1000 . ')');
}
$run('COMMIT');

$kinds = [
    'SELECT by primary key' => [400, static fn (int $i): string => 'SELECT id, name, email FROM users WHERE id = ' . ($i * 37 % 5000 + 1)],
    'SELECT by a text, sorted' => [400, static fn (int $i): string => "SELECT id, name FROM users WHERE email = 'u" . ($i * 31 % 5000 + 1) . "@example.com' AND status > -1 ORDER BY name LIMIT 1"],
    'SELECT with a join' => [300, static fn (int $i): string => 'SELECT p.id, p.title, u.name FROM posts p JOIN users u ON u.id = p.user_id WHERE p.user_id = ' . ($i * 41 % 5000 + 1) . ' ORDER BY p.id'],
    'INSERT of one row' => [300, static fn (int $i): string => "INSERT INTO users (name, email, status) VALUES ('new $i', 'n$i@example.com', 1)"],
    'INSERT with a DATETIME' => [300, static fn (int $i): string => "INSERT INTO events (name, made) VALUES ('event $i', '2026-01-05 10:00:00')"],
    'INSERT of 500 rows' => [12, static fn (int $i): string => 'INSERT INTO posts (user_id, title, body, score) VALUES ' . implode(',', array_map(static fn (int $j): string => "($j, 'bulk $i $j', 'text of $j', $j)", range(1, 500)))],
    'UPDATE by primary key' => [300, static fn (int $i): string => "UPDATE users SET status = 3, name = 'renamed $i' WHERE id = " . ($i * 17 % 5000 + 1)],
    'DELETE by primary key' => [300, static fn (int $i): string => 'DELETE FROM posts WHERE id = ' . ($i * 13 + 1)],
    'information_schema.columns' => [60, static fn (int $i): string => "SELECT column_name, data_type, column_key FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = '" . ['users', 'posts', 'events'][$i % 3] . "' ORDER BY ordinal_position"],
    'GROUP BY of 5,000 rows' => [20, static fn (int $i): string => 'SELECT status, COUNT(*), MAX(id) FROM users GROUP BY status'],
    'SELECT of 10,000 rows' => [12, static fn (int $i): string => 'SELECT id, title, score FROM posts LIMIT 10000'],
    'ORDER BY of 20,000 numbers' => [12, static fn (int $i): string => 'SELECT id FROM posts ORDER BY score DESC, id LIMIT 50'],
    'ORDER BY of 20,000 texts' => [12, static fn (int $i): string => 'SELECT id FROM posts ORDER BY title LIMIT 50'],
    'CREATE TABLE' => [30, static fn (int $i): string => "CREATE TABLE t$i (id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, name VARCHAR(50) NOT NULL, KEY name (name))"],
    'ALTER TABLE' => [30, static fn (int $i): string => "ALTER TABLE t$i ADD COLUMN extra INT NULL"],
];
$medians = [];
foreach ($kinds as $name => [$times, $make]) {
    $taken = [];
    for ($i = 0; $i < $times; ++$i) {
        $statement = $make($i);
        $before = hrtime(true);
        $run($statement);
        $taken[] = (hrtime(true) - $before) / 1e3;
    }
    sort($taken);
    $medians[$name] = round($taken[intdiv($times, 2)], 1);
}
echo json_encode($medians), "\n";
