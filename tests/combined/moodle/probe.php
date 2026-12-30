<?php

declare(strict_types=1);
// Fixture of the Moodle runners (plugins.mjs, core-flows.mjs). The blueprint writes it
// into the web root of a disposable Playground site, and the runner posts JSON to it:
//
//   {"do": "...", "args": {...}, "sql": ["SELECT ...", ...]}
//
// It does what "do" says through Moodle's own API and connection, runs the statements of
// "sql", and answers in JSON. An exception is not an error page here: it comes back with
// its class, its code, Moodle's debug information (for a database error: the statement and
// its parameters) and what the connection says.

define('NO_MOODLE_COOKIES', true);
require(__DIR__ . '/config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once($CFG->libdir . '/upgradelib.php');

/** The mysqli lookalike under Moodle's driver, or null in the default database mode. */
function b8_connection()
{
    global $DB;
    return $DB instanceof mysqli_sqlite_moodle_database ? (fn () => $this->mysqli)->call($DB) : null;
}

/** The same checksum as the Playground's scripts/copy-mysql-sqlite-bridge.sh, over the files that are here. */
function b8_installed_checksum(string $directory): string
{
    return b8_installed_files($directory)['sha256'];
}

/** The checksum, and how many PHP files it covers and their bytes. */
function b8_installed_files(string $directory): array
{
    $files = [];
    $bytes = 0;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() === 'php') {
            $files['./' . substr($file->getPathname(), strlen($directory) + 1)] = hash_file('sha256', $file->getPathname());
            $bytes += $file->getSize();
        }
    }
    ksort($files, SORT_STRING);
    $list = '';
    foreach ($files as $path => $checksum) {
        $list .= "$checksum  $path\n";
    }
    return ['sha256' => hash('sha256', $list), 'phpFiles' => count($files), 'phpBytes' => $bytes];
}

/** Where an instrumented copy of the library (tests/workload/instrument.php) writes its statements, or null. */
function b8_trace_file(): ?string
{
    return class_exists('MysqlSqliteBridge\\Trace') ? (new ReflectionClassConstant('MysqlSqliteBridge\\Trace', 'FILE'))->getValue() : null;
}

/** Which driver and which copy of the library answer, and how many statements it has run. */
function b8_identity(): array
{
    global $DB, $CFG;
    $connection = b8_connection();
    $library = null;
    if ($connection instanceof MysqlSqliteBridge\Mysqli\Connection) {
        $engine = $connection->engine();
        $file = (new ReflectionClass($engine))->getFileName();
        $directory = dirname($file, 2);
        $library = [
            'engineFile' => $file,
            'engineSha256' => hash_file('sha256', $file),
            'source' => json_decode(file_get_contents("$directory/SOURCE.json"), true),
            'installedSha256' => b8_installed_checksum($directory),
            'statements' => $engine->stats(),
            'sqlite' => $engine->pdo()->getAttribute(PDO::ATTR_SERVER_VERSION),
        ] + array_diff_key(b8_installed_files($directory), ['sha256' => 1]);
        // The file that SQLite has open, as it is now.
        foreach ($engine->pdo()->query('PRAGMA database_list')->fetchAll(PDO::FETCH_ASSOC) as $attached) {
            if ($attached['name'] === 'main' && $attached['file'] !== '') {
                clearstatcache();
                $library['databaseFile'] = $attached['file'];
                $library['databaseBytes'] = filesize($attached['file']);
            }
        }
        $library['traceFile'] = b8_trace_file();
    }
    return [
        'driver' => get_class($DB),
        'family' => $DB->get_dbfamily(),
        'server' => $DB->get_server_info(),
        'dbname' => $CFG->dbname,
        'php' => PHP_VERSION,
        'moodle' => ['release' => $CFG->release, 'version' => $CFG->version],
        'library' => $library,
    ];
}

/** What the database says of a plugin: its version, its tables with their rows, whether it is enabled. */
function b8_state(string $component, array $tables): array
{
    global $DB;
    $manager = $DB->get_manager();
    $rows = [];
    $columns = [];
    foreach ($tables as $table) {
        $rows[$table] = $manager->table_exists($table) ? $DB->count_records($table) : null;
        if ($rows[$table] !== null) {
            // As Moodle reads them from the database: name, type, length, NOT NULL, default.
            foreach ($DB->get_columns($table, false) as $column) {
                $columns[$table][] = implode(' ', [$column->name, $column->meta_type, $column->max_length,
                    $column->not_null ? 'notnull' : 'null', $column->has_default ? 'default=' . $column->default_value : 'nodefault']);
            }
        }
    }
    core_plugin_manager::reset_caches();
    $info = core_plugin_manager::instance()->get_plugin_info($component);
    return [
        'version' => $DB->get_field('config_plugins', 'value', ['plugin' => $component, 'name' => 'version']),
        'tables' => $rows,
        'columns' => $columns,
        'onDisk' => $info ? is_dir($info->rootdir) : false,
        'diskVersion' => $info->versiondisk ?? null,
        'enabled' => $info ? $info->is_enabled() : null,
        'needsUpgrade' => moodle_needs_upgrading(),
        // The host empties this on purpose after it puts a plugin's files back (on every
        // reload), and Moodle then says that it needs upgrading until an administrator
        // opens Site administration. It says nothing of the database.
        'versionsHashEmpty' => empty($CFG->allversionshash),
    ];
}

function b8_error(Throwable $e): array
{
    $connection = b8_connection();
    return [
        'class' => get_class($e),
        'message' => $e->getMessage(),
        'errorcode' => $e->errorcode ?? null,
        'debuginfo' => $e->debuginfo ?? null,
        // A database error keeps the statement and its parameters apart.
        'sql' => $e->sql ?? null,
        'params' => $e->params ?? null,
        'dberror' => $e->error ?? null,
        'errno' => $connection?->errno,
        'at' => basename($e->getFile()) . ':' . $e->getLine(),
        'trace' => array_slice(array_map(
            fn ($frame) => basename($frame['file'] ?? '?') . ':' . ($frame['line'] ?? '?') . ' ' . ($frame['class'] ?? '') . ($frame['type'] ?? '') . $frame['function'],
            $e->getTrace(),
        ), 0, 12),
    ];
}

$in = json_decode(file_get_contents('php://input') ?: '{}', true) ?: [];
$args = $in['args'] ?? [];
$out = ['ok' => true];
ob_start();
// A fatal error ends the request without reaching the end of this file.
register_shutdown_function(function () use (&$out) {
    if (!array_key_exists('done', $out)) {
        $out['ok'] = false;
        $out['fatal'] = error_get_last();
        $out['output'] = ob_get_level() ? ob_get_clean() : '';
        echo "\n@@B8@@" . json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }
});

try {
    \core\session\manager::set_user(get_admin());
    $course = $DB->get_record('course', ['shortname' => 'SMOKE']);
    switch ($in['do'] ?? '') {
        case 'identity':
            $out['identity'] = b8_identity();
            break;

        case 'state':
            $out['state'] = b8_state($args['component'], $args['tables'] ?? []);
            break;

        case 'trace':
            // Of an instrumented copy only: a piece of what it has written, and the name of
            // what the runner does next, which the tracer writes into each line.
            $file = b8_trace_file();
            $out['trace'] = null;
            if ($file !== null) {
                if (isset($args['step'])) {
                    file_put_contents($file . '.step', $args['step']);
                }
                clearstatcache();
                $size = is_file($file) ? filesize($file) : 0;
                $length = (int) ($args['length'] ?? 0);
                $out['trace'] = ['file' => $file, 'size' => $size,
                    'chunk' => $length > 0 && $size > 0 ? base64_encode((string) file_get_contents($file, false, null, (int) ($args['offset'] ?? 0), $length)) : ''];
            }
            break;

        case 'register':
            // A plugin whose files were put in place without installMoodlePlugin.
            core_component::playground_refresh_installed_plugin_cache($args['component'], $args['dir']);
            core_component::reset();
            // Then as "upgrade".
            // no break
        case 'upgrade':
            // What the Playground's installMoodlePlugin step runs, with the whole error.
            purge_all_caches();
            set_config('allversionshash', '');
            upgrade_noncore(true);
            break;

        case 'defaults':
            // What Moodle's own upgrade page does after a plugin is installed, and the host's
            // install step does not: give every new setting its default value.
            // Of the whole site: a module keeps its settings under its short name.
            $count = fn () => $DB->count_records('config_plugins') + $DB->count_records('config');
            $out['settingsBefore'] = $count();
            admin_apply_default_settings(admin_get_root(true, true), false);
            $out['settingsAfter'] = $count();
            break;

        case 'enable':
            [$type, $name] = core_component::normalize_component($args['component']);
            if ($type === 'theme') {
                set_config('theme', $name);
                $out['enabled'] = get_config('core', 'theme') === $name;
            } else {
                $class = core_plugin_manager::resolve_plugininfo_class($type);
                // Log stores are listed by their full name; every other type by its short one.
                $out['changed'] = $class::enable_plugin($type === 'logstore' ? $args['component'] : $name, (int) ($args['enabled'] ?? 1));
                core_plugin_manager::reset_caches();
                // null: a type that cannot be disabled, and so is always on.
                $out['enabled'] = core_plugin_manager::instance()->get_plugin_info($args['component'])->is_enabled();
            }
            break;

        case 'uninstall':
            $manager = core_plugin_manager::instance();
            $out['canUninstall'] = $manager->can_uninstall_plugin($args['component']);
            if ($out['canUninstall']) {
                $trace = new progress_trace_buffer(new text_progress_trace(), false);
                $out['uninstalled'] = $manager->uninstall_plugin($args['component'], $trace);
                $out['log'] = $trace->get_buffer();
            }
            break;

        case 'code':
            // A piece of PHP of the runner's recipes, with $DB, $CFG, $course and $args.
            // In a scope of its own: the recipe's variables are not the probe's.
            $out['result'] = (function () use ($args, $course) {
                global $DB, $CFG, $USER, $PAGE, $OUTPUT, $SITE;
                return eval($args['code']);
            })();
            break;
    }

    $out['answers'] = [];
    foreach ($in['sql'] ?? [] as $sql) {
        try {
            $rows = [];
            foreach ($DB->get_recordset_sql($sql) as $row) {
                $rows[] = array_values((array) $row);
            }
            $out['answers'][] = $rows;
        } catch (dml_exception $e) {
            $out['answers'][] = ['error' => b8_error($e)];
        }
    }
} catch (Throwable $e) {
    $out['ok'] = false;
    $out['error'] = b8_error($e);
}

// Moodle may have flushed the buffer on the way (an uninstall prints as it goes), so the
// answer starts at a marker and whatever came before it is not part of it.
$out['output'] = ob_get_level() ? ob_get_clean() : '';
// On an instrumented copy: the tracer's name for this request, so that the runner can tell
// its own requests from those of the pages.
if (b8_trace_file() !== null) {
    $out['traceRequest'] = (new ReflectionProperty('MysqlSqliteBridge\\Trace', 'request'))->getValue();
}
// The bridge's own count of what this request sent through it.
$out['statementsOfThisRequest'] = ($connection = b8_connection()) ? (fn () => $this->engine->stats())->call($connection) : null;
$out['done'] = true;
if (!headers_sent()) {
    header('Content-Type: application/json');
}
echo "\n@@B8@@" . json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
