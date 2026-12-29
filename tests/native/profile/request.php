<?php

declare(strict_types=1);

use MysqlSqliteBridge\Engine;
use MysqlSqliteBridge\QueryException;
use MysqlSqliteBridge\Result;

// The runner owns a fresh directory, a database file and one batch of SQL per request.
[$backend, $copy, $database, $verify, $last, $batch, $metrics, $native, $dbal] = json_decode(
    file_get_contents('batch.json'),
    true,
    512,
    JSON_THROW_ON_ERROR,
);
$path = getcwd() . '/session.sqlite';
$wordpress = $backend === 'wordpress';
$sqliteOnly = $backend === 'sqlite';
if ($metrics && count($metrics) !== count($batch)) {
    throw new RuntimeException('Each statement needs a metric');
}
$pdoDriver = $backend === 'pdo';
$mysqli = str_ends_with($backend, 'mysqli');
$mysqlnd = str_starts_with($backend, 'mysqlnd');
if (($backend === 'mysqli') !== (phpversion('mysqli') === '0.1.0-sqlite-dev')) {
    throw new RuntimeException('Unexpected mysqli frontend');
}
if ($mysqlnd !== (phpversion('mysqlnd_bridge') === '0.1.0-dev')) {
    throw new RuntimeException('Unexpected mysqlnd backend');
}
if ($native !== extension_loaded('mysql_sqlite_bridge')) {
    throw new RuntimeException('Unexpected extension configuration');
}
$batch = array_map(static fn (string $encoded): string => base64_decode($encoded, true), $batch);
$cpu = static function (): ?float {
    if (PHP_SAPI !== 'cli' || !function_exists('getrusage')) {
        return null;
    }
    $usage = getrusage();

    return ($usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec']) * 1000
        + ($usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec']) / 1000;
};
$before = $cpu();
$started = hrtime(true);
if ($dbal) {
    require $dbal;
    if (Composer\InstalledVersions::getPrettyVersion('doctrine/dbal') !== '2.13.9') {
        throw new RuntimeException('Use the DBAL 2 version in Omeka S 4.3.0');
    }
}
if (!$sqliteOnly) {
    require $copy . ($wordpress ? '/load.php' : '/autoload.php');
}
if ($pdoDriver || $mysqlnd || $backend === 'mysqli') {
    require $copy . '/Session.php';
    putenv("MYSQL_SQLITE_BRIDGE_PATH=$path");
    putenv("MYSQL_SQLITE_BRIDGE_DBNAME=$database");
}
if ($pdoDriver) {
    $scheme = phpversion('pdo_mysql') === '0.1.0-dev' ? 'mysql' : 'mysql_sqlite';
    if (phpversion('pdo_' . $scheme) !== '0.1.0-dev') {
        throw new RuntimeException('Unexpected PDO extension');
    }
}
if ($pdoDriver || $backend === 'mysqli') {
    define('MYSQL_SQLITE_BRIDGE_OPTIONS', [
        'mysql_version' => 80400, 'pragmas' => ['journal_mode = WAL', 'synchronous = NORMAL'],
    ]);
}
$client = $dbal ? Doctrine\DBAL\Driver\PDO\Connection::class : PDO::class;
$loaded = hrtime(true);
if ($sqliteOnly) {
    $driver = $pdo = new PDO('sqlite:' . $path);
    $pdo->exec('PRAGMA journal_mode = WAL');
    $pdo->exec('PRAGMA synchronous = NORMAL');
} elseif ($wordpress) {
    $driver = new WP_MySQL_On_SQLite('mysql-on-sqlite:path=' . $path . ';dbname=' . $database, null, null, [
        'mysql_version' => 80400, 'sqlite_journal_mode' => 'WAL', 'sqlite_synchronous' => 'NORMAL',
    ]);
    $pdo = $driver->get_sqlite_pdo();
} elseif ($backend === 'mysqli' || $backend === 'mysqlnd-mysqli') {
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $driver = new mysqli($mysqlnd ? 'bridge.invalid' : 'localhost', '', '', $database);
    $session = ($mysqlnd ? MysqlSqliteBridge\Tests\Mysqlnd\Session::$last : MysqlSqliteBridge\Tests\Mysqli\Session::$last)->get();
    $pdo = $session->engine->pdo();
} elseif ($mysqlnd) {
    $driver = new $client("mysql:host=bridge.invalid;dbname=$database");
    $session = MysqlSqliteBridge\Tests\Mysqlnd\Session::$last->get();
    $pdo = $session->engine->pdo();
} elseif ($pdoDriver) {
    $driver = new $client("$scheme:host=localhost;dbname=$database");
    $pdo = $driver->getAttribute(10001);
} else {
    $driver = Engine::open($path, [
        'database' => $database, 'mysql_version' => 80400,
        'pragmas' => ['journal_mode = WAL', 'synchronous = NORMAL'],
    ]);
    $pdo = $driver->pdo();
    if ($mysqli) {
        $driver = new MysqlSqliteBridge\Mysqli\Connection($driver, '8.4.0');
    } elseif ($dbal) {
        $driver = new MysqlSqliteBridge\Doctrine\Dbal2\Connection($driver);
    }
}
$connected = hrtime(true);
$errors = $answers = [];
$rows = 0;
$samples = [];
foreach ($batch as $i => $sql) {
    if ($metrics) {
        $start = hrtime(true);
    }
    try {
        $result = $driver->query($sql);
        if ($mysqli) {
            if ($result === false) {
                throw new QueryException($driver->error, $driver->sqlstate, $driver->errno);
            }
            // The common mysqli subset exposes the column count and string/null values.
            $columns = $driver->field_count;
            $data = $result === true ? [] : $result->fetch_all(2);
            $affected = $driver->affected_rows;
            $id = $driver->insert_id;
        } elseif ($dbal) {
            // The common DBAL 2 driver interface has no getColumnMeta().
            $columns = $result->columnCount();
            $data = $columns ? $result->fetchAll(PDO::FETCH_NUM) : [];
            $affected = $result->rowCount();
            $id = $driver->lastInsertId();
        } elseif ($result instanceof Result) {
            $data = $result->rows;
            $columns = $result->columns;
            $affected = $result->affectedRows;
            $id = $result->insertId;
        } else {
            $columns = [];
            for ($c = 0; $c < $result->columnCount(); ++$c) {
                $columns[] = $result->getColumnMeta($c)['name'];
            }
            $data = $columns ? $result->fetchAll(PDO::FETCH_NUM) : [];
            $affected = $columns ? 0 : $result->rowCount();
            $id = (int) $driver->lastInsertId();
        }
        $rows += count($data);
        if ($metrics) {
            $samples[$metrics[$i]][] = hrtime(true) - $start;
        }
        if ($verify) {
            $fields = [$columns, $data, $affected, $id];
            $answers[] = $verify === 'fields'
                ? array_map(static fn ($value) => hash('sha256', serialize($value)), $fields)
                : hash('sha256', serialize($fields));
            unset($fields);
        }
        unset($data, $result);
    } catch (QueryException|PDOException|mysqli_sql_exception|Doctrine\DBAL\Driver\Exception $e) {
        if ($metrics) {
            throw $e;
        }
        $number = $e instanceof QueryException ? $e->errno : ($e->errorInfo[1] ?? 0);
        $state = $e instanceof QueryException ? $e->sqlState : $e->getCode();
        if ($e instanceof mysqli_sql_exception) {
            $number = $e->getCode();
            $state = $e->getSqlState();
        }
        if ($e instanceof Doctrine\DBAL\Driver\Exception) {
            $number = $e->getErrorCode();
            $state = $e->getSQLState();
        }
        $key = "$state/$number";
        $errors[$key] = ($errors[$key] ?? 0) + 1;
        if ($verify) {
            $answers[] = $key;
        }
    }
}
$finished = hrtime(true);
$cpuMs = $before === null ? null : $cpu() - $before;
$peak = memory_get_peak_usage();
if ($dbal && (new ReflectionClass(Engine::class))->getFileName() !== realpath($copy . '/src/Engine.php')) {
    throw new RuntimeException('Unexpected Engine selected by an autoloader');
}
$engine = $session->engine ?? ($mysqli || ($dbal && !$pdoDriver) ? $driver->engine() : $driver);
$stats = $wordpress || $sqliteOnly ? [] : ($pdoDriver ? $driver->getAttribute(10000) : $engine->stats());
$profile = class_exists('MysqlSqliteBridge\\Profile', false) ? MysqlSqliteBridge\Profile::report() : null;
if (($backend === 'profile') !== ($profile !== null)) {
    throw new RuntimeException('Profile instrumentation must be isolated from timing runs');
}
if (($backend === 'cache') !== property_exists($driver, 'statementHits')) {
    throw new RuntimeException('Unexpected statement cache configuration');
}
if ($backend === 'cache') {
    $stats['statementHits'] = $driver->statementHits;
}
$extension = $native ? mysql_sqlite_bridge_stats() : ($pdoDriver ? ['driver' => $scheme] : null);
$sqlite = $pdo->getAttribute(PDO::ATTR_SERVER_VERSION);
$journal = $pdo->query('PRAGMA journal_mode')->fetchColumn();
$sync = (int) $pdo->query('PRAGMA synchronous')->fetchColumn();
if ($journal !== 'wal' || $sync !== 1) {
    throw new RuntimeException('Unexpected SQLite durability');
}
$dbalDriver = $dbal ? $driver::class : null;
$transaction = $engine->inTransaction();
unset($driver, $pdo, $session, $engine);
gc_collect_cycles();
$stored = [];
if ($last && $verify) {
    // Reopen after shutdown of the last connection. Include duplicate rows and sort without relying on scan order.
    $pdo = new PDO('sqlite:' . $path);
    $tables = $pdo->query("SELECT name FROM sqlite_schema WHERE type='table' AND name NOT GLOB 'sqlite_*' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($tables as $table) {
        $hashes = [];
        $name = '"' . str_replace('"', '""', $table) . '"';
        foreach ($pdo->query('SELECT * FROM ' . $name . ' NOT INDEXED', PDO::FETCH_ASSOC) as $row) {
            if ($table === '_wp_sqlite_mysql_information_schema_tables') {
                // Creation times differ because each replay creates its own tables.
                unset($row['CREATE_TIME']);
            }
            $hashes[] = hash('sha256', serialize($row), true);
        }
        sort($hashes, SORT_STRING);
        $stored[hash('sha256', $table)] = hash('sha256', implode('', $hashes));
    }
}
$op = function_exists('opcache_get_status') ? opcache_get_status(false) : false;
echo json_encode([
    'sapi' => PHP_SAPI, 'opcacheShared' => $op['opcache_enabled'] ?? false,
    'opcacheFileOnly' => $op !== false && (bool) ini_get('opcache.file_cache_only'),
    'php' => PHP_VERSION, 'sqlite' => $sqlite, 'intBytes' => PHP_INT_SIZE,
    'opcache' => $op !== false,
    'peakRss' => PHP_SAPI === 'cli' ? (getrusage()['ru_maxrss'] ?? null) : null,
    'dbalDriver' => $dbalDriver, 'databaseBytes' => $last ? filesize($path) : null,
    'extensionVersion' => phpversion($pdoDriver ? 'pdo_' . $scheme : ($mysqlnd ? 'mysqlnd_bridge' : ($backend === 'mysqli' ? 'mysqli' : 'mysql_sqlite_bridge'))) ?: null,
    'autoloadMs' => ($loaded - $started) / 1e6, 'connectMs' => ($connected - $loaded) / 1e6,
    'queryMs' => ($finished - $connected) / 1e6, 'peakBytes' => $peak, 'statements' => count($batch),
] + compact('cpuMs', 'errors', 'rows', 'stats', 'profile', 'extension', 'answers', 'stored', 'transaction', 'samples'), JSON_THROW_ON_ERROR);
