<?php

declare(strict_types=1);

use FacturaScripts\Core\Base\DataBase;
use FacturaScripts\Core\Base\MiniLog;
use FacturaScripts\Core\Controller\Installer;
use FacturaScripts\Core\Kernel;
use FacturaScripts\Core\Lib\Calculator;
use FacturaScripts\Core\Plugins;
use FacturaScripts\Dinamic\Model\Cliente;
use FacturaScripts\Dinamic\Model\Empresa;
use FacturaScripts\Dinamic\Model\FacturaCliente;
use FacturaScripts\Dinamic\Model\FacturaProveedor;
use FacturaScripts\Dinamic\Model\Producto;
use FacturaScripts\Dinamic\Model\Proveedor;
use MysqlShim\Tests\Mysqli\Session;
use MysqlShim\Tests\Mysqlnd\Session as PluginSession;

function ensure(bool $condition, string $test): void
{
    if (!$condition) {
        $codes = array_filter(
            array_column(MiniLog::read('', ['warning', 'error', 'critical']), 'original'),
            static fn ($value) => preg_match('/^[a-zA-Z0-9._-]+$/D', $value),
        );
        fwrite(STDERR, implode(' ', $codes) . "\n");
        throw new RuntimeException("FacturaScripts test failed: $test");
    }
}

$start = hrtime(true);
[$script, $site, $dist, $phase] = $argv;
$plugin = extension_loaded('mysqlnd_bridge');
$session = $plugin ? PluginSession::class : Session::class;
ensure($plugin || phpversion('mysqli') === '0.1.0-sqlite-dev', 'Isolated build required');
chdir($site);
define('FS_FOLDER', $site);
define('MYSQL_SQLITE_BRIDGE_INSTALL', $phase === 'install');
define('MYSQL_SQLITE_BRIDGE_OPTIONS', [
    'variables' => ['version' => '8.4.0'],
    'pragmas' => ['journal_mode=WAL', 'synchronous=NORMAL'],
]);
require "$dist/autoload.php";
require $plugin ? $argv[5] : __DIR__ . '/Session.php';
require "$site/vendor/autoload.php";
$_SERVER['REQUEST_METHOD'] = $phase === 'install' ? 'POST' : 'GET';
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['HTTP_HOST'] = '127.0.0.1';
$_SERVER['SCRIPT_NAME'] = '/index.php';
if ($phase === 'install') {
    $_POST = [
        'fs_db_type' => 'mysql', 'fs_db_name' => 'facturascripts', 'fs_db_host' => $plugin ? 'bridge.invalid' : 'localhost',
        'fs_db_user' => '', 'fs_db_pass' => '', 'fs_db_port' => '3306', 'unattended' => '1',
        'fs_initial_user' => 'lab_admin', 'fs_initial_pass' => bin2hex(random_bytes(16)),
    ];
    Kernel::init();
    $controller = new Installer('Installer');
    ob_start();
    $controller->run();
    $response = ob_get_clean();
    ensure(trim($response) === 'OK' && is_file("$site/config.php"), 'Unattended installer');
    ensure(is_file(getenv('MYSQL_SQLITE_BRIDGE_PATH')), 'Database created');
} elseif ($phase === 'wizard') {
    require "$site/config.php";
    Kernel::init();
    Plugins::init();
    ob_start();
    require $argv[4];
    $result = json_decode(ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);
    ensure($result['ok'] && $result['codimpuesto'] === 'IVA21' && $result['codejercicio'] !== ''
        && !empty($result['codalmacen']) && $result['defaultplan'], 'Playground wizard');
} else {
    require "$site/config.php";
    Kernel::init();
    Plugins::init();
    $db = new DataBase();
    ensure($db->connect(), 'Connect');
    $company = new Empresa();
    ensure($company->count() > 0, 'Initial company');
    if ($phase === 'init') {
        $customer = new Cliente();
        $customer->nombre = 'Cliente José';
        $customer->cifnif = 'A00000000';
        $customer->tipoidfiscal = 'CIF';
        ensure($customer->save(), 'Customer');
        $supplier = new Proveedor();
        $supplier->nombre = 'Proveedor Zoë';
        $supplier->cifnif = 'B00000000';
        $supplier->tipoidfiscal = 'CIF';
        ensure($supplier->save(), 'Supplier');
        $product = new Producto();
        $product->referencia = 'DEMO';
        $product->descripcion = 'Demo product';
        $product->precio = 19.99;
        $product->codimpuesto = 'IVA21';
        $product->nostock = true;
        ensure($product->save(), 'Product');
        foreach ([[new FacturaCliente(), $customer], [new FacturaProveedor(), $supplier]] as [$doc, $subject]) {
            ensure($doc->setSubject($subject), 'Invoice subject');
            ensure($doc->save(), 'Invoice header');
            $line = $doc->getNewProductLine('DEMO');
            $line->cantidad = 1;
            $line->pvpunitario = 19.99;
            $lines = [$line];
            ensure(Calculator::calculate($doc, $lines, true), 'Persist invoice and taxes');
        }
    }
    foreach ([Cliente::class, Proveedor::class, Producto::class, FacturaCliente::class, FacturaProveedor::class] as $class) {
        ensure((new $class())->count() > 0, "Persisted $class");
    }
    foreach ([FacturaCliente::class, FacturaProveedor::class] as $class) {
        $doc = $class::find(1);
        ensure($doc !== null && count($doc->getLines()) === 1, 'Invoice lines');
        $cents = static fn ($value): int => (int) round($value * 100);
        ensure([$cents($doc->neto), $cents($doc->totaliva), $cents($doc->total)] === [1999, 420, 2419], 'Invoice amount, VAT and total');
        $entry = $doc->getAccountingEntry();
        ensure($entry->exists(), 'Accounting entry');
        $debits = $credits = 0;
        foreach ($entry->getLines() as $posting) {
            $debits += $cents($posting->debe);
            $credits += $cents($posting->haber);
        }
        ensure($debits === 2419 && $credits === $debits, 'Balanced accounting entries');
    }
    $routes = $session::$last->get()->engine->stats();
    $tables = count($db->getTables());
    $db->close();
}
echo json_encode([
    'phase' => $phase, 'php' => PHP_VERSION, 'module' => $plugin ? 'mysqlnd_bridge' : 'mysqli',
    'version' => phpversion($plugin ? 'mysqlnd_bridge' : 'mysqli'),
    'tables' => $tables ?? null, 'routes' => $routes ?? null, 'elapsed_ms' => (hrtime(true) - $start) / 1e6,
], JSON_THROW_ON_ERROR), "\n";
