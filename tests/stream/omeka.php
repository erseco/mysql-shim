<?php

declare(strict_types=1);

use EasyAdmin\Job\DatabaseBackup;
use MysqlSqliteBridge\Doctrine\Dbal2\Connection;
use MysqlSqliteBridge\SqlScanner;
use Omeka\Entity\Job;
use Omeka\Installation\Task\AddDefaultSettingsTask;
use Omeka\Installation\Task\CreateFirstUserTask;
use Omeka\Mvc\Application;

[, $dist, $work, $phase] = $argv;
$password = getenv('CURSOR_FIXTURE_PASSWORD');
if (!$password || !is_file($work . '/.mysql-shim-fixture') || extension_loaded('mysqlnd_bridge') || extension_loaded('mysql_sqlite_bridge')) {
    throw new RuntimeException('Run through omeka.sh without native candidates');
}
$work = realpath($work);
$root = $work . '/omeka-s';
$path = $work . (in_array($phase, ['restore', 'reopen'], true) ? '/restored.sqlite' : '/source.sqlite');
file_put_contents($root . '/config/database.ini', "user=\"\"\npassword=\"\"\ndbname=\"omeka\"\nhost=\"bridge.invalid\"\n"
    . "driverClass=\"MysqlSqliteBridge\\Doctrine\\Dbal2\\Driver\"\npath=\"$path\"\ndriverOptions.mysql_version=80400\n");
require $dist . '/autoload.php';
require $root . '/bootstrap.php';

$app = Application::init(require OMEKA_PATH . '/application/config/application.config.php');
$services = $app->getServiceManager();
$db = $services->get('Omeka\Connection');
$driver = $db->getWrappedConnection();
if (!$driver instanceof Connection || $driver->getAttribute(1000) !== true
    || $driver->engine()->pdo()->query('PRAGMA database_list')->fetchColumn(2) !== $path) {
    throw new RuntimeException('Unexpected Omeka backend, buffering state or database');
}
$email = 'export@example.org';
if ($phase === 'install') {
    $installer = $services->get('Omeka\Installer');
    $installer->registerVars(CreateFirstUserTask::class, [
        'name' => 'Export test', 'email' => $email, 'password-confirm' => ['password' => $password],
    ]);
    $installer->registerVars(AddDefaultSettingsTask::class, [
        'administrator_email' => $email, 'installation_title' => 'Export test', 'time_zone' => 'UTC', 'locale' => 'en_US',
    ]);
    if (!$installer->install()) {
        throw new RuntimeException(implode("\n", $installer->getErrors()));
    }
    return;
}
if ($phase === 'restore') {
    // Restore only the small archive created by this test. Never read a user-provided dump.
    $files = glob(OMEKA_PATH . '/files/backup/*.sql.gz');
    if (count($files) !== 1) {
        throw new RuntimeException('Expected one EasyAdmin archive');
    }
    $statements = SqlScanner::split(gzdecode(file_get_contents($files[0])));
    foreach ($statements as $statement) {
        $db->executeStatement($statement);
    }
    echo json_encode(['restoredStatements' => count($statements)], JSON_THROW_ON_ERROR), "\n";
    return;
}

$auth = $services->get('Omeka\AuthenticationService');
$auth->getAdapter()->setIdentity($email)->setCredential($password);
if (!$auth->authenticate()->isValid()) {
    throw new RuntimeException("Admin login failed during $phase");
}
$manager = $services->get('Omeka\ModuleManager');
if ($phase === 'Common' || $phase === 'EasyAdmin') {
    $manager->install($manager->getModule($phase));
    return;
}
foreach (['Common', 'EasyAdmin'] as $name) {
    if ($manager->getModule($name)->getState() !== 'active') {
        throw new RuntimeException("Inactive module $name");
    }
}
$api = $services->get('Omeka\ApiManager');
$title = 'Árbol España Κρήτη العربية';
$html = '<p>La Gomera</p>';
if ($phase === 'create') {
    $property = $api->search('properties', ['term' => 'dcterms:title'])->getContent()[0];
    $api->create('items', [
        'dcterms:title' => [['type' => 'literal', 'property_id' => $property->id(), '@value' => $title]],
        'o:media' => [['o:ingester' => 'html', 'html' => $html, 'o:is_public' => true]],
        'o:is_public' => true,
    ]);
}
$items = $api->search('items')->getContent();
$media = $api->search('media')->getContent();
if (count($items) !== 1 || (string) $items[0]->displayTitle() !== $title
    || count($media) !== 1 || $media[0]->mediaData()['html'] !== $html || $media[0]->item()->id() !== $items[0]->id()) {
    throw new RuntimeException("Unexpected item, media or relationship during $phase");
}
if ($phase === 'create') {
    return;
}
if ($phase === 'backup') {
    // Keep mysqldump off PATH so the job uses its own PHP writer.
    putenv('PATH=' . $work . '/no-system-commands');
    $em = $services->get('Omeka\EntityManager');
    $job = new Job();
    $job->setStatus(Job::STATUS_IN_PROGRESS);
    $job->setClass(DatabaseBackup::class);
    $job->setArgs([]);
    $job->setOwner($auth->getIdentity());
    $em->persist($job);
    $em->flush();
    (new DatabaseBackup($job, $services))->perform();
}

$tables = $db->executeQuery("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = 'omeka' AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME")->fetchFirstColumn();
$pdo = $driver->engine()->pdo();
$state = ['tables' => $tables, 'keys' => [], 'rows' => [], 'digests' => []];
foreach ($tables as $table) {
    $name = $pdo->quote($table);
    $keys = $pdo->query("PRAGMA foreign_key_list($name)")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($keys as $key) {
        unset($key['id']);
        $state['keys'][] = [$table, $key];
    }
    // EasyAdmin deliberately omits the rows of these tables.
    if (in_array($table, ['job', 'session', 'log', 'fulltext_search'], true)) {
        continue;
    }
    $hashes = [];
    foreach ($pdo->query("SELECT * FROM $name", PDO::FETCH_NUM) as $row) {
        $hashes[] = hash('sha256', serialize($row));
    }
    sort($hashes, SORT_STRING);
    $state['rows'][$table] = count($hashes);
    $state['digests'][$table] = hash('sha256', implode($hashes));
}
sort($state['keys']);
if (!$state['keys'] || $pdo->query('PRAGMA foreign_key_check')->fetch() !== false) {
    throw new RuntimeException('Missing or broken foreign keys');
}
if ($phase === 'backup') {
    file_put_contents($work . '/state.json', json_encode($state, JSON_THROW_ON_ERROR));
} elseif ($state !== json_decode(file_get_contents($work . '/state.json'), true, 512, JSON_THROW_ON_ERROR)) {
    throw new RuntimeException('Reopened table names, foreign keys, row counts or typed content differ');
}
echo json_encode([
    'phase' => $phase, 'tables' => count($tables), 'compared' => count($state['rows']),
    'rows' => array_sum($state['rows']), 'foreignKeyColumns' => count($state['keys']),
], JSON_THROW_ON_ERROR), "\n";
