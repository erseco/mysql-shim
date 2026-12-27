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
$server = $dist === 'server' && getenv('LAB_SERVER', true) === 'disposable' && is_file('/.dockerenv');
if ($server) {
    $password = getenv('MYSQL_PASSWORD', true);
    if ($plugin || !$password || phpversion('mysqli') === '0.1.0-sqlite-dev') {
        throw new RuntimeException('Run the real server comparison in an isolated container');
    }
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $deadline = time() + 90;
    do {
        try {
            $reference = new mysqli('127.0.0.1', 'ledger', $password, 'facturascripts');
            $version = $reference->server_info;
            $reference->close();
            break;
        } catch (mysqli_sql_exception) {
            if (time() >= $deadline) {
                throw new RuntimeException('Disposable reference did not start');
            }
            sleep(1);
        }
    } while (true);
} elseif (!$plugin && phpversion('mysqli') !== '0.1.0-sqlite-dev') {
    throw new RuntimeException('Isolated build required');
}
chdir($site);
define('FS_FOLDER', $site);
define('MYSQL_SQLITE_BRIDGE_INSTALL', $phase === 'install');
define('MYSQL_SQLITE_BRIDGE_OPTIONS', [
    'variables' => ['version' => '8.4.0'],
    'pragmas' => ['journal_mode=WAL', 'synchronous=NORMAL'],
]);
if (!$server) {
    require "$dist/autoload.php";
    require $plugin ? $argv[5] : __DIR__ . '/Session.php';
}
require "$site/vendor/autoload.php";
$_SERVER['REQUEST_METHOD'] = $phase === 'install' ? 'POST' : 'GET';
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['HTTP_HOST'] = '127.0.0.1';
$_SERVER['SCRIPT_NAME'] = '/index.php';
if ($phase === 'install') {
    $_POST = [
        'fs_db_type' => 'mysql', 'fs_db_name' => 'facturascripts', 'fs_db_host' => $server ? '127.0.0.1' : ($plugin ? 'bridge.invalid' : 'localhost'),
        'fs_db_user' => $server ? 'ledger' : '', 'fs_db_pass' => $password ?? '', 'fs_db_port' => '3306', 'unattended' => '1',
        'fs_initial_user' => 'lab_admin', 'fs_initial_pass' => bin2hex(random_bytes(16)),
    ];
    Kernel::init();
    $controller = new Installer('Installer');
    ob_start();
    $controller->run();
    $response = ob_get_clean();
    ensure(trim($response) === 'OK' && is_file("$site/config.php"), 'Unattended installer');
    ensure($server || is_file(getenv('MYSQL_SQLITE_BRIDGE_PATH')), 'Database created');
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
        $customer->nombre = 'José Muñoz';
        $customer->cifnif = 'A00000000';
        $customer->tipoidfiscal = 'CIF';
        ensure($customer->save(), 'Customer');
        $supplier = new Proveedor();
        $supplier->nombre = 'Café de prueba';
        $supplier->cifnif = 'B00000000';
        $supplier->tipoidfiscal = 'CIF';
        ensure($supplier->save(), 'Supplier');
        $products = [
            ['0001', 'Café molido', 19.99, 'IVA21', 3, 0],
            ['1', 'Pan', 1.35, 'IVA4', 7, 0],
            ['01', 'Queso', 12.70, 'IVA10', 2, 10],
        ];
        foreach ($products as [$key, $name, $price, $tax]) {
            $product = new Producto();
            $product->referencia = $key;
            $product->descripcion = $name;
            $product->precio = $price;
            $product->codimpuesto = $tax;
            $product->nostock = true;
            ensure($product->save(), 'Product');
        }
        foreach ([[new FacturaCliente(), $customer], [new FacturaProveedor(), $supplier]] as [$doc, $subject]) {
            ensure($doc->setSubject($subject), 'Invoice subject');
            $purchase = $doc instanceof FacturaProveedor;
            if ($purchase) {
                $doc->numproveedor = 'SQ-123';
            }
            ensure($doc->save(), 'Invoice header');
            $lines = [];
            foreach ($products as [$key, , $price, , $quantity, $discount]) {
                $line = $doc->getNewProductLine($key);
                $line->cantidad = $purchase ? 1 : $quantity;
                $line->pvpunitario = $price;
                $line->dtopor = $discount;
                $lines[] = $line;
                if ($purchase) {
                    break;
                }
            }
            ensure(Calculator::calculate($doc, $lines, true), 'Persist invoice and taxes');
        }
        // Exercise the same model operations as EditFacturaCliente::newRefundAction.
        $invoice = FacturaCliente::find(1);
        $db->beginTransaction();
        if ($invoice->editable) {
            foreach ($invoice->getAvailableStatus() as $status) {
                if (!$status->editable && $status->activo) {
                    $invoice->idestado = $status->idestado;
                    ensure($invoice->save(), 'Close the original invoice');
                    break;
                }
            }
        }
        $refund = new FacturaCliente();
        $refund->loadFromData($invoice->toArray(), $invoice::dontCopyFields());
        $refund->codigorect = $invoice->codigo;
        $refund->codserie = 'R';
        $refund->idfacturarect = $invoice->idfactura;
        ensure($refund->save(), 'Credit note');
        foreach ($invoice->getLines() as $line) {
            $reversal = $refund->getNewLine($line->toArray());
            $reversal->cantidad = -$line->cantidad;
            $reversal->idlinearect = $line->idlinea;
            ensure($reversal->save(), 'Reversed line');
        }
        $lines = $refund->getLines();
        ensure(Calculator::calculate($refund, $lines, true), 'Credit note totals');
        ensure($db->commit(), 'Commit the credit note');
    }
    foreach ([Cliente::class, Proveedor::class, Producto::class, FacturaCliente::class, FacturaProveedor::class] as $class) {
        ensure((new $class())->count() > 0, "Persisted $class");
    }
    $documents = [
        'sale' => [FacturaCliente::find(1), [9228, 1526, 10754], [
            ['4300000001', 10754, 0], ['4770000004', 0, 38], ['4770000010', 0, 229],
            ['4770000021', 0, 1259], ['7000000000', 0, 9228],
        ]],
        'purchase' => [FacturaProveedor::find(1), [1999, 420, 2419], [
            ['4000000001', 0, 2419], ['4720000021', 420, 0], ['6000000000', 1999, 0],
        ]],
        'refund' => [FacturaCliente::find(2), [-9228, -1526, -10754], [
            ['4300000001', 0, 10754], ['4770000004', 38, 0], ['4770000010', 229, 0],
            ['4770000021', 1259, 0], ['7080000000', 9228, 0],
        ]],
    ];
    $cents = static fn ($value): int => (int) round($value * 100);
    foreach ($documents as $name => [$doc, $expected, $accounts]) {
        ensure($doc !== null && count($doc->getLines()) === ($name === 'purchase' ? 1 : 3), "$name lines");
        $values = [$cents($doc->neto), $cents($doc->totaliva), $cents($doc->total)];
        ensure($values === $expected, "$name net amount, VAT and total");
        $entry = $doc->getAccountingEntry();
        ensure($entry->exists(), "$name accounting entry");
        $ledger = [];
        foreach ($entry->getLines() as $posting) {
            $ledger[] = [(string) $posting->codsubcuenta, $cents($posting->debe), $cents($posting->haber)];
        }
        sort($ledger);
        ensure($ledger === $accounts, "$name debit and credit per account");
        $posted[$name] = compact('values', 'ledger');
    }
    $routes = $server ? null : $session::$last->get()->engine->stats();
    $tables = count($db->getTables());
    $db->close();
}
echo json_encode([
    'phase' => $phase, 'php' => PHP_VERSION, 'module' => $plugin ? 'mysqlnd_bridge' : 'mysqli',
    'server' => $version ?? null, 'posted' => $posted ?? null,
    'version' => phpversion($plugin ? 'mysqlnd_bridge' : 'mysqli'),
    'tables' => $tables ?? null, 'routes' => $routes ?? null, 'elapsed_ms' => (hrtime(true) - $start) / 1e6,
], JSON_THROW_ON_ERROR), "\n";
