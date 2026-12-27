<?php

declare(strict_types=1);

use Omeka\Installation\Task\AddDefaultSettingsTask;
use Omeka\Installation\Task\CreateFirstUserTask;
use Omeka\Mvc\Application;

[$script, $root, $backend, $phase] = $argv;
$start = hrtime(true);
$initial = getrusage();
if (($backend !== 'mysqlnd' && phpversion('pdo_mysql') !== '0.1.0-dev') || !getenv('BRIDGE_TEST_PASSWORD', true)) {
    throw new RuntimeException('Run through omeka.sh in an isolated replacement build.');
}
require __DIR__ . '/omeka-bootstrap.php';
require $root . '/bootstrap.php';

$application = Application::init(require OMEKA_PATH . '/application/config/application.config.php');
$services = $application->getServiceManager();
$db = $services->get('Omeka\Connection')->getWrappedConnection();
$pdo = $backend !== 'portable';
if ($pdo ? !$db instanceof PDO || $db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql' : !$db instanceof MysqlShim\Doctrine\Dbal2\Connection) {
    throw new RuntimeException('Unexpected Omeka database driver.');
}
$boot = hrtime(true);
$engine = match ($backend) {
    'mysqlnd' => MysqlShim\Tests\Mysqlnd\Session::$last?->get()->engine,
    'portable' => $db->engine(),
    'replacement' => null,
};
$sqlite = $engine?->pdo() ?? $db->getAttribute(10001);
expectSame('wal', $sqlite->query('PRAGMA journal_mode')->fetchColumn());
expectSame(1, $sqlite->query('PRAGMA synchronous')->fetchColumn());
expectSame(realpath(getenv('MYSQL_SQLITE_BRIDGE_PATH', true)), $sqlite->query('PRAGMA database_list')->fetchColumn(2));
$email = 'test@example.org';
$password = getenv('BRIDGE_TEST_PASSWORD', true);
$times = [];
$addons = getenv('BRIDGE_TEST_ADDONS', true);
if ($phase === 'install') {
    $installer = $services->get('Omeka\Installer');
    $installer->registerVars(CreateFirstUserTask::class, [
        'name' => 'Bridge test', 'email' => $email, 'password-confirm' => ['password' => $password],
    ]);
    $installer->registerVars(AddDefaultSettingsTask::class, [
        'administrator_email' => $email, 'installation_title' => 'Bridge test', 'time_zone' => 'UTC', 'locale' => 'en_US',
    ]);
    if (!$installer->install()) {
        throw new RuntimeException(implode("\n", $installer->getErrors()));
    }
} else {
    $auth = $services->get('Omeka\AuthenticationService');
    $auth->getAdapter()->setIdentity($email)->setCredential($password);
    if (!$auth->authenticate()->isValid()) {
        throw new RuntimeException('Admin login failed.');
    }
    $times['login_ms'] = (hrtime(true) - $boot) / 1e6;
    $api = $services->get('Omeka\ApiManager');
    if (in_array($phase, ['Common', 'EasyAdmin', 'Mapping'], true)) {
        $manager = $services->get('Omeka\ModuleManager');
        $module = $manager->getModule($phase);
        $manager->install($module);
        expectSame('active', $module->getState());
    } elseif ($phase === 'exercise') {
        $property = $api->search('properties', ['term' => 'dcterms:title'])->getContent()[0];
        $title = static fn (string $text): array => ['dcterms:title' => [[
            'type' => 'literal', 'property_id' => $property->id(), '@value' => $text,
        ]]];
        $before = hrtime(true);
        $set = $api->create('item_sets', $title('Collection'))->getContent();
        $times['first_write_ms'] = (hrtime(true) - $before) / 1e6;
        $site = $api->create('sites', ['o:title' => 'Test', 'o:slug' => 'test', 'o:theme' => $addons ? 'foundation' : 'default', 'o:is_public' => true, 'o:item_pool' => []])->getContent();
        $api->create('site_pages', [
            'o:site' => ['o:id' => $site->id()], 'o:title' => 'Test page', 'o:slug' => 'intro', 'o:is_public' => true,
        ]);
        $item = $api->create('items', $title('First') + [
            'o:item_set' => [['o:id' => $set->id()]], 'o:site' => [['o:id' => $site->id()]], 'o:is_public' => true,
        ])->getContent();
        $api->update('items', $item->id(), $title('Tenerife España Ελληνικά'), [], ['isPartial' => true]);
        if ($addons) {
            $api->create('mapping_features', [
                'o:item' => ['o:id' => $item->id()], 'o:label' => 'Canary Islands',
                'o-module-mapping:geography-type' => 'Point',
                'o-module-mapping:geography-coordinates' => [-16.5, 28.5],
            ]);
        }
    }
}
if ($phase === 'exercise' || $phase === 'reopen') {
    $before = hrtime(true);
    foreach (['sites', 'resource_templates', 'vocabularies', 'item_sets', 'items'] as $name) {
        if ($api->search($name)->getTotalResults() < 1) {
            throw new RuntimeException("No $name were found.");
        }
    }
    $times['read_resources_ms'] = (hrtime(true) - $before) / 1e6;
    $items = $api->search('items', ['fulltext_search' => 'Tenerife'])->getContent();
    if (count($items) !== 1 || (string) $items[0]->displayTitle() !== 'Tenerife España Ελληνικά') {
        throw new RuntimeException('Full-text search or saved item differs.');
    }
    expectSame(1, $api->search('items', ['search' => 'Ελληνικά'])->getTotalResults());
    if ($addons) {
        foreach (['Common', 'EasyAdmin', 'Mapping'] as $name) {
            expectSame('active', $services->get('Omeka\ModuleManager')->getModule($name)->getState());
        }
        $markers = $api->search('mapping_features')->getContent();
        expectSame([-16.5, 28.5], $markers[0]->geographyCoordinates());
    }
}

$cpu = static fn (array $r): float => 1000 * ($r['ru_utime.tv_sec'] + $r['ru_stime.tv_sec'])
    + ($r['ru_utime.tv_usec'] + $r['ru_stime.tv_usec']) / 1000;
echo json_encode([
    'backend' => $backend, 'phase' => $phase, 'php' => PHP_VERSION, 'omeka' => Omeka\Module::VERSION,
    'boot_ms' => ($boot - $start) / 1e6, 'total_ms' => (hrtime(true) - $start) / 1e6,
    'cpu_ms' => $cpu(getrusage()) - $cpu($initial), 'addons' => (bool) $addons,
    'peak_php_bytes' => memory_get_peak_usage(), 'stats' => $engine?->stats() ?? $db->getAttribute(10000),
    'client' => $db->getAttribute(PDO::ATTR_CLIENT_VERSION), 'driver' => get_class($db),
] + $times, JSON_THROW_ON_ERROR), "\n";
