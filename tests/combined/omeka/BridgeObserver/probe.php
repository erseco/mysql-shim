<?php

declare(strict_types=1);
// Test fixture for disposable browser sites. Answers in JSON, only to an
// authenticated global administrator of the site:
//
//   {"do":"info"}                          library, driver, PHP, modules
//   {"do":"sql","statements":[...]}       rows, affected rows or the error; a statement is a string or {"sql","params"}
//   {"do":"drain","trace":true|false}     what Recorder wrote since the last time, and whether to trace from now on
//   {"do":"module","id":"Mapping"}        what an active module adds to Omeka
//   {"do":"apikey","email":"x@y"}         a new API key for that user
//   {"do":"storage"}                      size of the database file
//   {"do":"swap","id":"Mapping"}          the files that came in upgrade/Mapping in place of modules/Mapping
//   {"do":"take","file":"/tmp/x.jsonl"}   the text of a file under /tmp, which is then deleted
error_reporting(E_ALL & ~E_DEPRECATED);
$omeka = dirname(__DIR__, 2);
if (!is_file("$omeka/bootstrap.php")) {
    // modules/ is a link to another place (a container image): Omeka is the document root.
    $omeka = $_SERVER['DOCUMENT_ROOT'];
}
require "$omeka/bootstrap.php";

use BridgeObserver\Recorder;

$application = Omeka\Mvc\Application::init(require OMEKA_PATH . '/application/config/application.config.php');
$services = $application->getServiceManager();
$connection = $services->get('Omeka\Connection');
$identity = $services->get('Omeka\AuthenticationService')->getIdentity();

header('Content-Type: application/json');
$reply = static function (array $answer): void {
    echo json_encode($answer, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
};
if (!$identity || $identity->getRole() !== 'global_admin') {
    http_response_code(403);
    $reply(['error' => 'An authenticated administrator session is required.']);
    return;
}
$ask = json_decode(file_get_contents('php://input') ?: '{}', true) ?: [];

// The same checksum as the host's scripts/copy-mysql-sqlite-bridge.sh, over the files that are here now.
$installedChecksum = static function (string $directory): string {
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
    return hash('sha256', $list);
};

$scalar = static function ($value) {
    if (is_string($value) && !mb_check_encoding($value, 'UTF-8')) {
        return ['hex' => bin2hex($value)];
    }
    return is_resource($value) ? ['hex' => bin2hex(stream_get_contents($value))] : $value;
};

switch ($ask['do'] ?? '') {
    case 'info':
        $connection->connect();
        $wrapped = $connection->getWrappedConnection();
        $library = null;
        if ($wrapped instanceof MysqlSqliteBridge\Doctrine\Dbal2\Connection) {
            $engine = $wrapped->engine();
            $file = (new ReflectionClass($engine))->getFileName();
            $directory = dirname($file, 2);
            $phpFiles = 0;
            $phpBytes = 0;
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)) as $one) {
                if ($one->getExtension() === 'php') {
                    ++$phpFiles;
                    $phpBytes += $one->getSize();
                }
            }
            $library = [
                'file' => $file,
                'source' => json_decode(file_get_contents("$directory/SOURCE.json"), true),
                'sha256' => $installedChecksum($directory),
                'php_files' => $phpFiles,
                'php_bytes' => $phpBytes,
                'stats' => $engine->stats(),
                'statements' => array_sum($engine->stats()),
            ];
        }
        $reply([
            'driver' => get_class($connection->getDriver()),
            'wrapped' => get_class($wrapped),
            'library' => $library,
            'php' => PHP_VERSION,
            // null on a real MySQL or MariaDB server, which has no such function
            'sqlite' => $wrapped instanceof MysqlSqliteBridge\Doctrine\Dbal2\Connection ? $connection->executeQuery('SELECT sqlite_version()')->fetchOne() : null,
            'server_version' => $connection->executeQuery('SELECT VERSION()')->fetchOne(),
            'extensions' => get_loaded_extensions(),
            'omeka' => Omeka\Module::VERSION,
            'modules' => $connection->executeQuery('SELECT id, is_active, version FROM module ORDER BY id')->fetchAllAssociative(),
            'memory_limit' => ini_get('memory_limit'),
        ]);
        break;

    case 'storage':
        // The database file as PHP sees it, and the files SQLite keeps beside it.
        $path = (string) ($connection->getParams()['path'] ?? '');
        clearstatcache();
        $beside = [];
        foreach (glob($path . '-*') ?: [] as $one) {
            $beside[substr($one, strlen($path))] = filesize($one);
        }
        $reply(['path' => $path, 'bytes' => $path !== '' && is_file($path) ? filesize($path) : null, 'beside' => $beside]);
        break;

    case 'swap':
        // As an administrator who replaces the directory of a module: Omeka then offers the upgrade.
        $id = (string) ($ask['id'] ?? '');
        $from = __DIR__ . "/upgrade/$id";
        $to = OMEKA_PATH . "/modules/$id";
        if (!preg_match('~^\w+$~', $id) || !is_dir($from) || !is_dir($to)) {
            $reply(['error' => 'No such release or module.']);
            break;
        }
        $to = realpath($to);
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($to, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $one) {
            $one->isDir() && !$one->isLink() ? rmdir($one->getPathname()) : unlink($one->getPathname());
        }
        $files = 0;
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST) as $one) {
            $target = $to . substr($one->getPathname(), strlen($from));
            $one->isDir() ? mkdir($target) : ++$files && copy($one->getPathname(), $target);
        }
        clearstatcache();
        $reply(['files' => $files]);
        break;

    case 'take':
        // The statement trace of an instrumented copy of the library (tests/workload/instrument.php).
        $path = realpath((string) ($ask['file'] ?? ''));
        $text = $path !== false && str_starts_with($path, '/tmp/') && is_file($path) ? (string) file_get_contents($path) : '';
        $text !== '' && unlink($path);
        echo json_encode(['text' => $text], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        break;

    case 'sql':
        $answers = [];
        foreach ($ask['statements'] ?? [] as $statement) {
            $sql = is_array($statement) ? $statement['sql'] : $statement;
            $params = is_array($statement) ? ($statement['params'] ?? []) : [];
            try {
                if (preg_match('~^\s*(?:SELECT|SHOW|DESCRIBE|EXPLAIN|WITH)\b~i', $sql)) {
                    $rows = $connection->executeQuery($sql, $params)->fetchAllNumeric();
                    $answers[] = ['rows' => array_map(static fn ($row) => array_map($scalar, $row), $rows)];
                } else {
                    $answers[] = ['affected' => $connection->executeStatement($sql, $params)];
                }
            } catch (Doctrine\DBAL\Exception\DriverException $e) {
                $answers[] = ['error' => [
                    'code' => $e->getErrorCode(),
                    'sqlstate' => $e->getSQLState(),
                    'class' => get_class($e),
                    'message' => $e->getPrevious() ? $e->getPrevious()->getMessage() : $e->getMessage(),
                ]];
            } catch (Throwable $e) {
                $answers[] = ['error' => ['code' => $e->getCode(), 'class' => get_class($e), 'message' => $e->getMessage()]];
            }
        }
        $reply(['answers' => $answers]);
        break;

    case 'drain':
        $drained = [];
        // outbound: what the native site's HTTP double answered and refused
        foreach (['trace', 'failed', 'exceptions', 'php', 'outbound'] as $name) {
            $path = Recorder::dir() . "/$name.jsonl";
            $rows = [];
            if (is_file($path)) {
                foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
                    $rows[] = json_decode($line, true);
                }
                unlink($path);
            }
            $drained[$name] = $rows;
        }
        foreach (['requests', 'statements'] as $name) {
            $path = Recorder::dir() . "/$name.count";
            $drained[$name] = is_file($path) ? array_sum(array_map('intval', file($path))) : 0;
            is_file($path) && unlink($path);
        }
        // The largest memory_get_peak_usage(true) of a request since the last time.
        $path = Recorder::dir() . '/memory.peak';
        $drained['php_peak_bytes'] = is_file($path) ? max(array_map('intval', file($path))) : null;
        is_file($path) && unlink($path);
        foreach (['omeka', 'php'] as $name) {
            $log = Recorder::dir() . "/$name.log";
            $drained[$name . '_log'] = is_file($log) ? mb_substr((string) file_get_contents($log), 0, 20000) : '';
            is_file($log) && unlink($log);
        }
        if (array_key_exists('trace', $ask)) {
            $flag = Recorder::dir() . '/trace-on';
            $ask['trace'] ? touch($flag) : (is_file($flag) && unlink($flag));
        }
        $reply($drained);
        break;

    case 'module':
        $id = (string) ($ask['id'] ?? '');
        $module = $services->get('Omeka\ModuleManager')->getModule($id);
        if (!$module) {
            $reply(['id' => $id, 'state' => 'missing']);
            break;
        }
        $answer = ['id' => $id, 'state' => $module->getState(), 'ini' => $module->getIni(), 'db' => $module->getDb()];
        $instance = $services->get('ModuleManager')->getModule($id);
        if ($instance) {
            $config = method_exists($instance, 'getConfig') ? (array) $instance->getConfig() : [];
            $keys = static fn ($section, $kinds = ['invokables', 'factories', 'aliases']) => array_values(array_unique(array_merge(
                ...array_map(static fn ($kind) => array_keys((array) ($config[$section][$kind] ?? [])), $kinds),
                ...[[]],
            )));
            $router = $services->get('Router');
            $pages = [];
            $walk = static function (array $list) use (&$walk, &$pages, $router): void {
                foreach ($list as $page) {
                    // A page that the menu hides is a step of a form, not a place to open.
                    if (!is_array($page) || ($page['visible'] ?? true) === false) {
                        continue;
                    }
                    $url = $page['uri'] ?? null;
                    if (!$url && isset($page['route'])) {
                        try {
                            $params = (array) ($page['params'] ?? []);
                            foreach (['controller', 'action'] as $key) {
                                if (isset($page[$key])) {
                                    $params[$key] = $page[$key];
                                }
                            }
                            $url = $router->assemble($params, ['name' => $page['route'], 'query' => $page['query'] ?? []]);
                        } catch (Throwable $e) {
                            $url = null;
                        }
                    }
                    if ($url) {
                        $pages[] = ['label' => (string) ($page['label'] ?? ''), 'url' => $url];
                    }
                    $walk((array) ($page['pages'] ?? []));
                }
            };
            foreach ((array) ($config['navigation'] ?? []) as $name => $list) {
                if (is_array($list) && str_starts_with((string) $name, 'Admin')) {
                    $walk($list);
                }
            }
            $routes = [];
            $names = static function (array $list, string $prefix) use (&$names, &$routes): void {
                foreach ($list as $name => $route) {
                    $routes[] = ['name' => $prefix . $name, 'type' => (string) ($route['type'] ?? ''), 'route' => (string) ($route['options']['route'] ?? '')];
                    $names((array) ($route['child_routes'] ?? []), $prefix . $name . '/');
                }
            };
            $names((array) ($config['router']['routes'] ?? []), '');
            $answer['adds'] = [
                'admin_pages' => $pages,
                'routes' => $routes,
                'api_resources' => $keys('api_adapters'),
                'data_types' => $keys('data_types', ['invokables', 'factories', 'abstract_factories']),
                'block_layouts' => $keys('block_layouts'),
                'resource_page_block_layouts' => $keys('resource_page_block_layouts'),
                'media_ingesters' => $keys('media_ingesters'),
                'media_renderers' => $keys('media_renderers'),
                'navigation_links' => $keys('navigation_links'),
                'controllers' => $keys('controllers'),
                'view_helpers' => $keys('view_helpers'),
                'form_elements' => $keys('form_elements'),
                'entity_paths' => array_values((array) ($config['entity_manager']['mapping_classes_paths'] ?? [])),
                'config_form' => method_exists($instance, 'getConfigForm') && (bool) ($module->getIni('configurable') ?? false),
                'listeners' => method_exists($instance, 'attachListeners'),
            ];
        }
        $reply($answer);
        break;

    case 'apikey':
        $entityManager = $services->get('Omeka\EntityManager');
        $user = $entityManager->getRepository(Omeka\Entity\User::class)->findOneBy(['email' => (string) ($ask['email'] ?? '')]);
        if (!$user) {
            $reply(['error' => 'No such user.']);
            break;
        }
        $key = new Omeka\Entity\ApiKey();
        $key->setId();
        $key->setLabel('bridge-observer');
        $key->setOwner($user);
        $credential = $key->setCredential();
        $entityManager->persist($key);
        $entityManager->flush();
        $reply(['identity' => $key->getId(), 'credential' => $credential, 'user' => $user->getId(), 'role' => $user->getRole()]);
        break;

    default:
        http_response_code(400);
        $reply(['error' => 'Unknown request.']);
}
