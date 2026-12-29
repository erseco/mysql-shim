<?php

declare(strict_types=1);

use MysqlSqliteBridge\Cursor;
use MysqlSqliteBridge\Engine;
use MysqlSqliteBridge\Tests\Mysqlnd\Session;

// One connection and one statement per export. Timed runs keep the database in memory.
[, $dist, $mode, $rowCount, $rowBytes, $passes, $session] = $argv + [null, null, null, null, null, 1, null];
if (!in_array($mode, ['buffered', 'cursor', 'generator', 'batch', 'translated', 'pdo', 'mysqlnd', 'mysqlnd-buffered'], true)
    || !is_file($dist . '/autoload.php')) {
    throw new InvalidArgumentException('bench.php <installed copy> <mode> <rows> <bytes per row> [passes] [#44 Session.php]');
}
foreach ([$rowCount, $rowBytes, $passes] as $number) {
    if (filter_var($number, FILTER_VALIDATE_INT) === false || (int) $number < 1) {
        throw new InvalidArgumentException('Expected positive integer sizes');
    }
}
require $dist . '/autoload.php';
$verify = getenv('VERIFY') === '1';
$wasm = function_exists('post_message_to_js');
$path = ':memory:';
if ($verify && !$wasm && getenv('ON_DISK') === '1') {
    // Keep the handle alive until shutdown. Each memory-limit check gets a fresh file.
    $file = tmpfile();
    $path = stream_get_meta_data($file)['uri'];
}
$mysqlnd = str_starts_with($mode, 'mysqlnd');
$options = ['database' => 'lab', 'mysql_version' => 80400, 'pragmas' => ['journal_mode = MEMORY', 'synchronous = NORMAL']];
if ($mysqlnd !== extension_loaded('mysqlnd_bridge') || extension_loaded('mysql_sqlite_bridge')) {
    throw new RuntimeException('Unexpected extension configuration');
}
if ($mysqlnd) {
    if (phpversion('mysqlnd_bridge') !== '0.1.0-dev' || !is_file($session)) {
        throw new RuntimeException('Expected the #44 bridge and session');
    }
    require $session;
    define('MYSQL_SQLITE_BRIDGE_OPTIONS', $options);
    putenv('MYSQL_SQLITE_BRIDGE_PATH=' . $path);
    putenv('MYSQL_SQLITE_BRIDGE_DBNAME=lab');
    $client = new PDO('mysql:host=bridge.invalid;dbname=lab', null, null, [PDO::ATTR_EMULATE_PREPARES => true]);
    $client->setAttribute(PHP_VERSION_ID >= 80400 ? Pdo\Mysql::ATTR_USE_BUFFERED_QUERY : PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, $mode === 'mysqlnd-buffered');
    $client->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_NUM);
    $engine = Session::$last->get()->engine;
} else {
    $engine = Engine::open($path, $options + ['passthrough' => $mode !== 'translated']);
}
$engine->query('CREATE TABLE payload (id INT NOT NULL PRIMARY KEY, label TEXT)');
$pdo = $engine->pdo();
if ($path !== ':memory:' && !is_file($pdo->query('PRAGMA database_list')->fetchColumn(2))) {
    throw new RuntimeException('Expected a file-backed SQLite database');
}
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_NUM);
$insert = $pdo->prepare('WITH RECURSIVE n(i) AS (VALUES (1) UNION ALL SELECT i+1 FROM n WHERE i < CAST(? AS INTEGER)) INSERT INTO payload SELECT i, ? FROM n');
$insert->execute([(int) $rowCount, str_repeat('0', (int) $rowBytes)]);
unset($insert);
// The #44 plugin supports this exact shape. Fail on any difference in the observed row order.
$sql = 'SELECT * FROM `payload`';
$engine->query('SELECT id FROM payload WHERE id = 0');
if (!$mysqlnd && method_exists($engine, 'cursor')) {
    $engine->cursor('SELECT id FROM payload WHERE id = 0')->close();
}
$pdo->query('SELECT id FROM payload WHERE id = 0')->closeCursor();
$batch = static function (Cursor $cursor): Generator {
    do {
        $rows = [];
        while (count($rows) < 64 && ($row = $cursor->fetch()) !== false) {
            $rows[] = $row;
        }
        yield from $rows;
    } while (count($rows) === 64);
};

for ($pass = 1; $pass <= (int) $passes; ++$pass) {
    $hash = hash_init('sha256');
    $count = 0;
    $first = $last = null;
    $expected = (int) $rowCount;
    $consume = static function (array $row) use (&$count, &$first, &$last, $hash, $verify, $expected): void {
        if (!$verify) {
            $first ??= hrtime(true);
        }
        if ($row[0] !== ++$count) {
            throw new RuntimeException('Unexpected row order or id type');
        }
        if ($count === $expected && !$verify) {
            $last = hrtime(true);
        }
        hash_update($hash, serialize($row));
    };
    $before = $engine->stats();
    if ($mysqlnd) {
        Session::$pulls = 0;
    }
    if ($wasm) {
        post_message_to_js('ready');
    }
    $usage = !$wasm && !$verify && function_exists('getrusage') ? getrusage() : false;
    if (!$verify && function_exists('memory_reset_peak_usage')) {
        memory_reset_peak_usage();
    }
    $startMemory = memory_get_usage();
    $startAllocated = memory_get_usage(true);
    $start = $verify ? 0 : hrtime(true);
    $rows = match ($mode) {
        'buffered' => $engine->query($sql)->rows,
        'cursor', 'generator', 'translated' => $engine->cursor($sql),
        'batch' => $batch($engine->cursor($sql)),
        'pdo' => $pdo->query($sql),
        'mysqlnd', 'mysqlnd-buffered' => $client->query($sql),
    };
    $opened = memory_get_usage();
    if (in_array($mode, ['buffered', 'generator', 'batch'], true)) {
        foreach ($rows as $row) {
            $consume($row);
        }
    } else {
        while (($row = $rows->fetch()) !== false) {
            $consume($row);
        }
    }
    if ($rows instanceof Cursor) {
        $rows->close();
    } elseif ($rows instanceof PDOStatement) {
        $rows->closeCursor();
    }
    unset($rows, $row);
    $end = $verify ? 0 : hrtime(true);
    $live = memory_get_usage();
    $peak = memory_get_peak_usage();
    $allocated = memory_get_peak_usage(true);
    $afterUsage = $usage ? getrusage() : false;
    if ($wasm) {
        post_message_to_js('finished');
    }
    $after = $engine->stats();
    $stats = [$after['direct'] - $before['direct'], $after['translated'] - $before['translated'], $after['canned'] - $before['canned']];
    $pulls = $mysqlnd ? Session::$pulls : 0;
    if ($count !== (int) $rowCount || $pulls !== ($mode === 'mysqlnd' ? $count + 1 : 0)
        || $stats !== match ($mode) {
            'translated' => [0, 1, 0],
            'pdo' => [0, 0, 0],
            default => [1, 0, 0],
        }) {
        throw new RuntimeException('Unexpected row count, cursor pulls or execution path');
    }
    $sample = [
        'mode' => $mode, 'pass' => $pass, 'rows' => $count, 'bytesPerRow' => (int) $rowBytes,
        'php' => PHP_VERSION, 'intSize' => PHP_INT_SIZE, 'sqlite' => $pdo->getAttribute(PDO::ATTR_SERVER_VERSION),
        'direct' => $stats[0], 'translated' => $stats[1], 'mysqlndPulls' => $pulls, 'digest' => hash_final($hash),
    ];
    if (!$verify) {
        $cpu = static fn (array $r): float => 1000 * ($r['ru_utime.tv_sec'] + $r['ru_stime.tv_sec'])
            + ($r['ru_utime.tv_usec'] + $r['ru_stime.tv_usec']) / 1000;
        $sample += [
            'firstRowMs' => round(($first - $start) / 1e6, 3),
            'lastRowMs' => round(($last - $start) / 1e6, 3),
            'totalMs' => round(($end - $start) / 1e6, 3),
            'cpuMs' => $afterUsage ? round($cpu($afterUsage) - $cpu($usage), 3) : null,
            'rowsPerSecond' => round(1e9 * $count / max(1, $end - $start)),
            'startPhpBytes' => $startMemory,
            'peakPhpBytes' => $peak,
            'startAllocatedPhpBytes' => $startAllocated,
            'livePhpBytes' => $live,
            'extraAfterQueryBytes' => $opened - $startMemory,
            'retainedPhpBytes' => $live - $startMemory,
            'extraPeakPhpBytes' => function_exists('memory_reset_peak_usage') ? $peak - $startMemory : null,
            'peakAllocatedPhpBytes' => $allocated,
            'extraAllocatedPhpBytes' => function_exists('memory_reset_peak_usage') ? $allocated - $startAllocated : null,
            'processPeakBytes' => $afterUsage ? $afterUsage['ru_maxrss'] * (PHP_OS_FAMILY === 'Darwin' ? 1 : 1024) : null,
        ];
    }
    echo json_encode($sample, JSON_THROW_ON_ERROR), "\n";
}
