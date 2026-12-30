<?php

declare(strict_types=1);

// Test fixture for the plugin and core-flow runs. It answers in JSON:
//
//   ?step=<name>           the statements of that step in statements.json, on FacturaScripts' own
//                          connection: rows, affected rows or the MySQL error. The runner writes
//                          the file when it makes the ZIP, so no SQL comes in a request.
//                          On a MySQL server the step is committed, unless &uncommitted=1.
//                          {"multi": "..."} in place of a statement uses multi_query().
//   ?logs=<id>             the rows of FacturaScripts' `logs` table after that id (it keeps the
//                          failed statement of each database error), and the crash files.
//   ?csv=<name>            imports csv/<name>.csv with the core's own CSVImport, into the table
//                          that statements.json names for it, updating the rows that exist.
//   ?row=<Model>&code=<c>  loads one record with its model, as the application does.
//   ?models=<Plugin>       makes each model of a plugin, which creates or checks its table.
//   ?plugin=<Plugin>&action=disable|enable|remove   what the plugin administration page calls.
//   ?mark=<text>           only with a library that its tests/workload/instrument.php has
//   ?trace=1               instrumented: names what the application does next in the trace of
//                          statements, and gives the trace back as text (one JSON for each line).
//
// Every answer has which library the connection uses, with the checksum of the files that are
// installed now, the size of the database file, and what FacturaScripts logged while it ran.
error_reporting(E_ALL & ~E_DEPRECATED);
ini_set('display_errors', '0');
// On a server where Plugins is a link to another directory, the address of the request tells
// where FacturaScripts is.
define('FS_FOLDER', is_file(dirname(__DIR__, 2) . '/config.php') ? dirname(__DIR__, 2) : dirname((string) $_SERVER['SCRIPT_FILENAME'], 3));
require FS_FOLDER . '/config.php';
require FS_FOLDER . '/vendor/autoload.php';

use FacturaScripts\Core\Base\DataBase;
use FacturaScripts\Core\Base\MiniLog;
use FacturaScripts\Core\Lib\Import\CSVImport;
use FacturaScripts\Core\Plugins;

$failures = [];
set_error_handler(static function (int $type, string $message, string $file, int $line) use (&$failures): bool {
    if ($type !== E_DEPRECATED && $type !== E_USER_DEPRECATED) {
        $failures[] = ['type' => $type, 'message' => $message, 'file' => $file, 'line' => $line];
    }

    return true;
});

// The same checksum as the host's scripts/copy-mysql-sqlite-bridge.sh.
function installedChecksum(string $directory, int &$count = 0): string
{
    $files = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() === 'php') {
            $files['./' . substr($file->getPathname(), strlen($directory) + 1)] = hash_file('sha256', $file->getPathname());
        }
    }
    ksort($files, SORT_STRING);
    $list = '';
    foreach ($files as $path => $checksum) {
        $list .= "$checksum  $path\n";
    }

    $count = count($files);

    return hash('sha256', $list);
}

function logged(): array
{
    $rows = [];
    foreach (MiniLog::read('', ['warning', 'error', 'critical']) as $item) {
        $rows[] = ['channel' => $item['channel'], 'level' => $item['level'], 'message' => $item['message'], 'context' => $item['context']];
    }

    return $rows;
}

if (isset($_GET['mark']) || isset($_GET['trace'])) {
    $file = class_exists(\MysqlSqliteBridge\Trace::class) ? (new ReflectionClassConstant(\MysqlSqliteBridge\Trace::class, 'FILE'))->getValue() : null;
    if ($file === null) {
        header('Content-Type: application/json');
        exit('{"trace":null,"reason":"the library is not instrumented"}');
    }
    if (isset($_GET['mark'])) {
        header('Content-Type: application/json');
        exit(json_encode(['marked' => file_put_contents($file . '.step', (string) $_GET['mark']) !== false]));
    }
    header('Content-Type: text/plain; charset=utf-8');
    is_file($file) && readfile($file);
    exit;
}

$db = new DataBase();
$db->connect();
$link = (new ReflectionProperty(DataBase::class, 'link'))->getValue();
$answer = ['php' => PHP_VERSION];

try {
    if (isset($_GET['step'])) {
        $steps = json_decode((string) file_get_contents(__DIR__ . '/statements.json'), true);
        $answer['answers'] = [];
        foreach ($steps[$_GET['step']] ?? [] as $sql) {
            // {"multi": "..."} goes through multi_query(), as FacturaScripts' DataBase::exec() does.
            if (is_array($sql)) {
                $done = $link->multi_query($sql['multi']);
                $counters = ['multi' => $done, 'affected_rows' => $link->affected_rows, 'insert_id' => $link->insert_id, 'error' => $link->errno, 'message' => $link->error];
                // The loop of the core's MysqlEngine::exec(), and the error that it reads after it.
                if ($done) {
                    do {
                        $more = $link->more_results() && $link->next_result();
                    } while ($more);
                }
                $answer['answers'][] = $counters + ['error_after_the_rest' => $link->errno, 'message_after_the_rest' => $link->error];
                continue;
            }
            // PHP's own mysqli throws where the statement fails, unless reporting is off.
            try {
                $result = $link->query($sql);
            } catch (mysqli_sql_exception $error) {
                $answer['answers'][] = ['error' => $error->getCode(), 'message' => $error->getMessage(), 'thrown' => true];
                continue;
            }
            $answer['answers'][] = match ($result) {
                false => ['error' => $link->errno, 'message' => $link->error],
                true => $link->affected_rows,
                default => $result->fetch_all(MYSQLI_NUM),
            };
        }
        // FacturaScripts turns autocommit off on its connection. A MySQL server then discards at
        // the end of the request what nobody committed, so the writes of a step are committed
        // there. The library at the baseline ignores autocommit(false) and keeps them without
        // a commit; nothing is added on that side. &uncommitted=1 leaves a step as it is, to
        // show that difference.
        if (!method_exists($link, 'engine') && !isset($_GET['uncommitted'])) {
            $link->query('COMMIT');
        }
    }

    if (isset($_GET['csv'])) {
        $name = preg_replace('/[^A-Za-z0-9_-]/', '', (string) $_GET['csv']);
        $tables = json_decode((string) file_get_contents(__DIR__ . '/statements.json'), true)['#csv'] ?? [];
        $sql = CSVImport::importFileSQL($tables[$name], __DIR__ . "/csv/$name.csv", true);
        $answer['csv'] = ['table' => $tables[$name], 'sql' => $sql, 'done' => $db->exec($sql),
            'affected_rows' => $link->affected_rows, 'insert_id' => $link->insert_id, 'error' => $link->error];
    }

    if (isset($_GET['logs'])) {
        $result = $link->query('SELECT id, channel, level, message, context, uri FROM logs WHERE id > ' . (int) $_GET['logs'] . ' ORDER BY id');
        $answer['logs'] = $result === false ? ['error' => $link->errno, 'message' => $link->error] : $result->fetch_all(MYSQLI_ASSOC);
        $answer['crashes'] = [];
        foreach (glob(FS_FOLDER . '/MyFiles/crash_*.json') ?: [] as $file) {
            $crash = json_decode((string) file_get_contents($file), true) ?: [];
            $answer['crashes'][] = array_intersect_key($crash, array_flip(['code', 'message', 'file', 'line', 'url', 'created_at', 'plugin_list']));
        }
    }

    if (isset($_GET['models'])) {
        $name = preg_replace('/[^A-Za-z0-9_]/', '', (string) $_GET['models']);
        $answer['models'] = [];
        foreach (glob(FS_FOLDER . "/Plugins/$name/Model/*.php") ?: [] as $file) {
            $class = 'FacturaScripts\\Dinamic\\Model\\' . basename($file, '.php');
            $entry = ['model' => basename($file, '.php')];
            try {
                // A plugin can also replace a core class that has no table of its own.
                if (!method_exists($class, 'tableName')) {
                    $entry['table'] = null;
                } elseif ((new ReflectionClass($class))->isInstantiable()) {
                    $model = new $class();
                    $entry['table'] = $class::tableName();
                    $entry['exists'] = $db->tableExists($entry['table']);
                    $entry['rows'] = $entry['exists'] ? $model->count() : null;
                }
            } catch (Throwable $error) {
                $entry['thrown'] = get_class($error) . ': ' . $error->getMessage();
            }
            $answer['models'][] = $entry;
        }
    }

    if (isset($_GET['row'], $_GET['code'])) {
        $class = 'FacturaScripts\\Dinamic\\Model\\' . preg_replace('/[^A-Za-z0-9_]/', '', (string) $_GET['row']);
        $model = new $class();
        $found = method_exists($model, 'load') ? $model->load($_GET['code']) : $model->loadFromCode($_GET['code']);
        $answer['row'] = $found ? $model->toArray() : null;
        $answer['table'] = $class::tableName();
    }

    if (isset($_GET['plugin'], $_GET['action'])) {
        $name = preg_replace('/[^A-Za-z0-9_]/', '', (string) $_GET['plugin']);
        $answer['plugin'] = ['name' => $name, 'action' => $_GET['action'], 'done' => match ($_GET['action']) {
            'disable' => Plugins::disable($name),
            'enable' => Plugins::enable($name),
            'remove' => Plugins::remove($name),
            default => null,
        }, 'enabled' => Plugins::isEnabled($name), 'installed' => Plugins::isInstalled($name)];
    }
} catch (Throwable $error) {
    $answer['thrown'] = get_class($error) . ': ' . $error->getMessage() . ' at ' . $error->getFile() . ':' . $error->getLine();
}

$answer['enabled'] = Plugins::enabled();
$answer['versions'] = array_column(array_map(static fn ($plugin): array => [$plugin->name, (string) $plugin->version], Plugins::list()), 1, 0);
$answer['library'] = null;
if (class_exists('MysqlSqliteBridge\Engine', false) && $link->engine() instanceof MysqlSqliteBridge\Engine) {
    $file = (new ReflectionClass($link->engine()))->getFileName();
    $directory = dirname($file, 2);
    $phpFiles = 0;
    $answer['library'] = [
        'file' => $file,
        'source' => json_decode((string) file_get_contents("$directory/SOURCE.json"), true),
        'sha256' => installedChecksum($directory, $phpFiles),
        'php_files' => $phpFiles,
        'statements' => array_sum($link->engine()->stats()),
        'stats' => $link->engine()->stats(),
        'sqlite' => $link->engine()->pdo()->query('SELECT sqlite_version()')->fetchColumn(),
        'server_info' => $link->server_info,
        // The option of the connections, and how many tables were created with it: a table with a
        // text column has `COLLATE mysql_…` in its definition then, and `COLLATE NOCASE` without it.
        'mysql_collations' => property_exists($link, 'options') ? $link::$options['mysql_collations'] ?? false : null,
        'tables' => array_map('intval', $link->engine()->pdo()->query("SELECT COUNT(*) AS every, SUM(sql LIKE '%COLLATE mysql_%') AS with_the_option, SUM(sql LIKE '%COLLATE NOCASE%') AS without_it FROM sqlite_master WHERE type = 'table'")->fetch(PDO::FETCH_ASSOC)),
    ];
    // The database file as PHP has it, which is what the Playground keeps between visits.
    $pdo = $link->engine()->pdo();
    $main = (string) ($pdo->query('PRAGMA database_list')->fetchAll(PDO::FETCH_ASSOC)[0]['file'] ?? '');
    clearstatcache();
    $answer['database'] = [
        'file' => $main,
        'bytes' => is_file($main) ? filesize($main) : null,
        'pages' => (int) $pdo->query('PRAGMA page_count')->fetchColumn(),
        'page_bytes' => (int) $pdo->query('PRAGMA page_size')->fetchColumn(),
        'other_files' => array_map(static fn (string $file): array => [basename($file), filesize($file)], array_values(array_filter(glob($main . '-*') ?: [], is_file(...)))),
    ];
}
$answer['logged'] = logged();
$answer['php_errors'] = $failures;

header('Content-Type: application/json');
echo json_encode($answer, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
