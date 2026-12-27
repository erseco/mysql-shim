<?php

declare(strict_types=1);

use MysqlShim\Engine;
use MysqlShim\ParameterBinder;
use MysqlShim\QueryException;
use MysqlShim\Tests\Mysqlnd\Session;

function insist(bool $ok, string $test): void
{
    if (!$ok) {
        throw new RuntimeException($test);
    }
}

$settings = json_decode(file_get_contents('/copy/settings.json'), true, 512, JSON_THROW_ON_ERROR);
$api = $settings['api'];
$plugin = $api !== 'engine';
insist(PHP_SAPI === $settings['sapiName'] && PHP_INT_SIZE === 8, 'Unexpected guest ABI');
$opcache = function_exists('opcache_get_status') && opcache_get_status(false) !== false;
insist($opcache === $settings['opcache'], 'Unexpected OPcache state');
insist(extension_loaded('mysqlnd_bridge') === $plugin, 'Unexpected backend');
insist(extension_loaded('mysql_sqlite_bridge') === $native, 'Unexpected accelerator state');
$extensions = [];
foreach (['mysqlnd', 'mysqli', 'pdo_mysql', 'mysqlnd_bridge', 'mysql_sqlite_bridge'] as $name) {
    if (extension_loaded($name)) {
        $extensions[$name] = phpversion($name);
    }
}
if ($plugin) {
    // Fail before even constructing a client on a host without the plugin.
    insist(phpversion('mysqlnd_bridge') === '0.1.0-dev' && phpversion('mysqlnd') === 'mysqlnd ' . PHP_VERSION, 'Wrong mysqlnd');
    foreach (['mysqli', 'pdo_mysql'] as $module) {
        $expected = in_array($module, $settings['frontends'], true) ? PHP_VERSION : false;
        insist(phpversion($module) === $expected, 'Wrong frontend ' . $module);
    }
    if (extension_loaded('mysqli')) {
        insist(!ini_get('mysqli.allow_persistent') && mysqli_get_client_info() === phpversion('mysqlnd'), 'Unexpected mysqli client');
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    }
}
$contract = null;
if ($visit === 1) {
    foreach (['check.php', 'corpus.php'] as $name) {
        $test = '/copy/tests/native/mysqlnd/' . $name;
        if (is_file($test)) {
            $contract = (static function (string $file): string {
                $argv = [$file, '/copy'];
                ob_start();
                require $file;

                return trim(ob_get_clean());
            })($test);
        }
    }
}

require_once '/copy/autoload.php';
if ($plugin) {
    require_once '/copy/tests/native/mysqlnd/Session.php';
}
$file = '/tmp/visits.db';
insist(is_file($file) === ($visit > 1), 'Missing or shared database');
putenv('MYSQL_SQLITE_BRIDGE_PATH=' . $file);
putenv('MYSQL_SQLITE_BRIDGE_DBNAME=lab');
define('MYSQL_SQLITE_BRIDGE_OPTIONS', ['pragmas' => ['journal_mode = DELETE', 'synchronous = FULL']]);
$prior = $native ? mysql_sqlite_bridge_stats()['connections'] : 0;
$started = hrtime(true);
if ($api === 'mysqli') {
    $db = mysqli_init();
    insist($db->real_connect('bridge.invalid', '', '', 'lab'), 'Connect');
    $engine = Session::$last->get()->engine;
    $read = static fn (string $sql): string => $db->query($sql)->fetch_row()[0];
} elseif ($api === 'pdo_mysql') {
    $db = new PDO('mysql:host=bridge.invalid;dbname=lab', '', '', [PDO::ATTR_EMULATE_PREPARES => false]);
    insist($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' && $db->getAttribute(PDO::ATTR_CLIENT_VERSION) === phpversion('mysqlnd'), 'PDO client');
    $engine = Session::$last->get()->engine;
    $read = static fn (string $sql): string => $db->query($sql)->fetchColumn();
} else {
    $db = $engine = Engine::open($file, ['database' => 'lab', 'mysql_version' => 80400] + MYSQL_SQLITE_BRIDGE_OPTIONS);
    $read = static fn (string $sql): string => $db->query($sql)->rows[0][0];
}
$opened = hrtime(true);
$sqlite = $engine->pdo();
if ($visit === 1) {
    $db->query('CREATE TABLE visits (id INT PRIMARY KEY, label VARCHAR(100) NOT NULL)');
    $values = array_map(static fn (int $i): string => "($i,'Peña?$i')", range(1, 1000));
    $db->query('INSERT INTO visits VALUES ' . implode(',', $values));
    insist($engine->stats()['translated'] > 0, 'Translator was never reached');
}
$ready = hrtime(true);
$db->query('START TRANSACTION');
$db->query("INSERT INTO visits VALUES (1001, 'rolled back')");
insist($sqlite->query('SELECT label FROM visits WHERE id = 1001')->fetchColumn() === 'rolled back', 'Connection identity');
$db->query('ROLLBACK');
insist($sqlite->query('SELECT COUNT(*) FROM visits WHERE id = 1001')->fetchColumn() === 0, 'Rollback');
try {
    $db->query("INSERT INTO visits VALUES (1, 'duplicate')");
    throw new RuntimeException('Unexpected duplicate key success');
} catch (mysqli_sql_exception|PDOException|QueryException $error) {
    [$number, $state] = match (true) {
        $error instanceof QueryException => [$error->errno, $error->sqlState],
        $error instanceof PDOException => [$error->errorInfo[1], $error->errorInfo[0]],
        default => [$error->getCode(), $error->getSqlState()],
    };
    insist((int) $number === 1062 && $state === '23000', 'Duplicate key mapping');
}
$db->query('INSERT INTO visits VALUES (' . (2000 + $visit) . ", 'saved')");
insist($sqlite->query('SELECT COUNT(*) FROM visits')->fetchColumn() === 1000 + $visit, 'Stale or repeated write');
insist($sqlite->query("SELECT LOWER('Δέλτα') = 'δέλτα'
    AND 'Árbol' = 'arbol' COLLATE mysql_fold AND mysql_fold('Árbol') = 'arbol'")->fetchColumn() === 1, 'Callbacks');

$prefix = 'SELECT label FROM visits WHERE id = ';
$param = $prefix . "? AND '?' = '?'";
if ($api === 'mysqli') {
    $statement = $db->prepare($param);
    $key = 0;
    $statement->bind_param('i', $key);
    $bound = static function (int $id) use ($statement, &$key): string {
        $key = $id;
        $statement->execute();

        return $statement->get_result()->fetch_row()[0];
    };
} elseif ($api === 'pdo_mysql') {
    $statement = $db->prepare($param);
    // Keep this native statement, but use the text path for later PDO::query calls.
    insist($db->setAttribute(PDO::ATTR_EMULATE_PREPARES, true), 'Text query mode');
    $bound = static function (int $id) use ($statement): string {
        $statement->bindValue(1, $id, PDO::PARAM_INT);
        $statement->execute();
        $label = $statement->fetchColumn();
        $statement->closeCursor();

        return $label;
    };
} else {
    $bound = static fn (int $id): string => $read(ParameterBinder::bind($param, [$id]));
}
insist($read($prefix . '1') === 'Peña?1' && $bound(1) === 'Peña?1' && $bound(1000) === 'Peña?1000', 'Binding lifetime');
insist($engine->stats()['direct'] > 0, 'No direct SQL');
$samples = [];
if ($rounds > 0) {
    $keys = array_map(static fn (int $i): int => 1 + $i * 37 % 1000, range(1, 100));
    $expected = array_map(static fn (int $k): string => "Peña?$k", $keys);
    for ($i = -3; $i < $rounds; ++$i) {
        $text = $prepared = [];
        $before = hrtime(true);
        foreach ($keys as $id) {
            $text[] = $read($prefix . $id);
        }
        $middle = hrtime(true);
        foreach ($keys as $id) {
            $prepared[] = $bound($id);
        }
        $after = hrtime(true);
        insist($text === $expected && $prepared === $expected, 'Lookup results');
        if ($i >= 0) {
            $samples[] = [($middle - $before) / 1e6, ($after - $middle) / 1e6];
        }
    }
}
$stats = $native ? mysql_sqlite_bridge_stats() : null;
if ($native) {
    insist($stats['scans'] > 0 && $stats['classifications'] > 0, 'Accelerator was not used');
    if ($stats['sqlite_callbacks']) {
        insist($stats['connections'] === $prior + 1 && $stats['functions'] > 0 && $stats['comparisons'] > 0, 'SQLite callbacks');
    }
    if ($settings['unicode']) {
        insist($stats['native_unicode'] > 0 && $stats['native_folds'] > 0, 'Inactive Unicode module');
    }
}
echo json_encode([
    'visit' => $visit,
    'api' => $api,
    'sapi' => PHP_SAPI,
    'php' => PHP_VERSION,
    'integer_bytes' => PHP_INT_SIZE,
    'sqlite' => $sqlite->query('SELECT sqlite_version()')->fetchColumn(),
    'sqlite_options' => $sqlite->query('PRAGMA compile_options')->fetchAll(PDO::FETCH_COLUMN),
    'journal_mode' => $sqlite->query('PRAGMA journal_mode')->fetchColumn(),
    'synchronous' => $sqlite->query('PRAGMA synchronous')->fetchColumn(),
    'mysql_extensions' => $extensions,
    'peak_php_bytes' => memory_get_peak_usage(),
    'statements' => $engine->stats() + ['api' => $api, 'open_ms' => ($opened - $started) / 1e6,
        'setup_ms' => ($ready - $opened) / 1e6, 'source' => $settings['source'], 'sapi' => PHP_SAPI,
        'opcache' => $opcache],
    'accelerator' => $stats,
    'samples_ms' => $samples,
    'contract' => $contract,
], JSON_THROW_ON_ERROR);
