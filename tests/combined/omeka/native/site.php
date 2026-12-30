<?php

declare(strict_types=1);
// The native control site made new for one run: an empty database, the modules
// of a blueprint, and Omeka S installed with the values the Playground uses.
//
//   php site.php <omeka directory> '<blueprint JSON>'
//
// Blueprint keys, as the workflow scripts give them: modules ({name, file,
// state}; "download" leaves a module unpacked and not installed), sites
// ({title, slug, setAsDefault}) and settings. The only database that is ever
// dropped is b8_omeka. Each module is installed by a PHP process of its own,
// so that the next one finds it active, as in the Playground.
const DATABASE = 'b8_omeka';
const ADMIN = 'admin@example.com';

$fail = static function (string $why): void {
    fwrite(STDERR, "site.php: $why\n");
    exit(1);
};
$omeka = realpath($argv[1] ?? '') ?: $fail('no Omeka directory');
$blueprint = json_decode($argv[2] ?? '', true) ?: $fail('no blueprint');
$step = $argv[3] ?? 'all';
$observer = getenv('BRIDGE_OBSERVER_DIR') ?: dirname($omeka) . '/observer';
putenv("BRIDGE_OBSERVER_DIR=$observer");

if ($step === 'all') {
    $ini = parse_ini_file("$omeka/config/database.ini");
    if (($ini['dbname'] ?? null) !== DATABASE) {
        $fail('config/database.ini does not name the database ' . DATABASE);
    }
    $server = new PDO(sprintf('mysql:host=%s;port=%d', $ini['host'], $ini['port']), $ini['user'], $ini['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $server->exec('DROP DATABASE IF EXISTS `' . DATABASE . '`');
    $server->exec('CREATE DATABASE `' . DATABASE . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');

    // Only what is inside the site's own directories.
    $empty = static function (string $directory) use ($omeka, $observer): void {
        if (!is_dir($directory)) {
            mkdir($directory, 0777, true);
            return;
        }
        $inside = realpath($directory);
        if (!str_starts_with($inside, $omeka . '/') && $inside !== $observer) {
            throw new RuntimeException("not a directory of the site: $directory");
        }
        $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($inside, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($entries as $entry) {
            $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
    };
    array_map($empty, ["$omeka/files", "$omeka/modules", $observer]);
    foreach ($blueprint['modules'] ?? [] as $module) {
        $archive = new ZipArchive();
        if ($archive->open($module['file']) !== true) {
            $fail("cannot open {$module['file']}");
        }
        $top = strtok($archive->getNameIndex(0), '/');
        $archive->extractTo("$omeka/modules");
        $archive->close();
        if ($top !== $module['name']) {
            rename("$omeka/modules/$top", "$omeka/modules/{$module['name']}");
        }
    }
    // The archives give their files the time they hold, so a changed module may
    // look unchanged to a cache of compiled PHP that compares times.
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$omeka/modules", FilesystemIterator::SKIP_DOTS)) as $entry) {
        if ($entry->getExtension() === 'php') {
            touch($entry->getPathname());
        }
    }

    $steps = ['install'];
    foreach ($blueprint['modules'] ?? [] as $module) {
        if (($module['state'] ?? 'activate') !== 'download') {
            $steps[] = 'module:' . $module['name'];
        }
    }
    $steps[] = 'finish';
    foreach ($steps as $next) {
        passthru(implode(' ', array_map('escapeshellarg', [PHP_BINARY, __FILE__, $omeka, $argv[2], $next])), $code);
        if ($code !== 0) {
            $fail("step $next ended with $code");
        }
    }
    exit(0);
}

error_reporting(E_ALL & ~E_DEPRECATED);
chdir($omeka);
require 'bootstrap.php';
$application = Omeka\Mvc\Application::init(require 'application/config/application.config.php');
$services = $application->getServiceManager();

if ($step === 'install') {
    // The same values as the Playground's own installation.
    $installer = $services->get('Omeka\Installer');
    $installer->registerVars('Omeka\Installation\Task\CreateFirstUserTask', [
        'name' => 'admin',
        'email' => ADMIN,
        'password-confirm' => ['password' => 'password'],
    ]);
    $installer->registerVars('Omeka\Installation\Task\AddDefaultSettingsTask', [
        'administrator_email' => ADMIN,
        'installation_title' => 'Omeka S Playground',
        'time_zone' => 'UTC',
        'locale' => 'en_US',
    ]);
    if (!$installer->install()) {
        $fail(implode('; ', $installer->getErrors()));
    }
    exit(0);
}

// As the administrator, with a controller for the plugins that a module's
// install code may use.
$entities = $services->get('Omeka\EntityManager');
$services->get('Omeka\AuthenticationService')->getStorage()->write($entities->getRepository(Omeka\Entity\User::class)->findOneBy(['email' => ADMIN]));
$controller = new class extends Laminas\Mvc\Controller\AbstractActionController {};
$controller->setEvent($application->getMvcEvent());
$services->get('ControllerPluginManager')->setController($controller);

if (str_starts_with($step, 'module:')) {
    $manager = $services->get('Omeka\ModuleManager');
    $module = $manager->getModule(substr($step, 7)) ?: $fail("$step is not in modules/");
    if ($module->getState() === Omeka\Module\Manager::STATE_NOT_INSTALLED) {
        $manager->install($module);
    } elseif ($module->getState() === Omeka\Module\Manager::STATE_NOT_ACTIVE) {
        $manager->activate($module);
    }
    exit(0);
}

if ($step === 'finish') {
    $settings = $services->get('Omeka\Settings');
    foreach ($blueprint['settings'] ?? [] as $name => $value) {
        $settings->set($name, $value);
    }
    foreach ($blueprint['sites'] ?? [] as $site) {
        $made = $services->get('Omeka\ApiManager')->create('sites', array_filter([
            'o:title' => $site['title'],
            'o:slug' => $site['slug'] ?? null,
            'o:theme' => 'default',
            'o:is_public' => true,
            'o:assign_new_items' => true,
            'o:item_pool' => [],
        ], static fn ($value) => $value !== null))->getContent();
        if (!empty($site['setAsDefault'])) {
            $settings->set('default_site', $made->id());
        }
    }
    exit(0);
}
$fail("unknown step $step");
