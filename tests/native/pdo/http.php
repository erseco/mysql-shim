<?php

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

[$script, $port, $backend] = $argv;
if (!ctype_digit($port) || !getenv('BRIDGE_TEST_PASSWORD', true)) {
    throw new RuntimeException('Run through omeka.sh.');
}
$curl = curl_init();
curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEFILE => '', CURLOPT_TIMEOUT => 30, CURLOPT_PROXY => '']);
$times = [];
$request = static function (string $path, array $data = []) use ($curl, $port, &$times): string {
    curl_setopt($curl, CURLOPT_URL, "http://127.0.0.1:$port$path");
    if ($data) {
        curl_setopt($curl, CURLOPT_POSTFIELDS, $data);
    } else {
        curl_setopt($curl, CURLOPT_HTTPGET, true);
    }
    $start = hrtime(true);
    $body = curl_exec($curl);
    $times[($data ? 'POST ' : 'GET ') . $path][] = (hrtime(true) - $start) / 1e6;
    if ($body === false) {
        throw new RuntimeException(curl_error($curl));
    }
    expectSame($data ? 302 : 200, curl_getinfo($curl, CURLINFO_RESPONSE_CODE), $path);

    return $body;
};
$form = static function (string $path) use ($request): array {
    $document = new DOMDocument();
    $document->loadHTML($request($path), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    foreach ($document->getElementsByTagName('input') as $input) {
        $name = $input->getAttribute('name');
        if (str_ends_with($name, 'csrf')) {
            return [$name => $input->getAttribute('value')];
        }
    }
    throw new RuntimeException("No CSRF token for $path");
};

$items = json_decode($request('/api/items'), true, 512, JSON_THROW_ON_ERROR);
expectSame('Tenerife España Ελληνικά', $items[0]['o:title']);
$page = $request('/s/test/page/intro');
expectSame(true, str_contains($page, 'Test page'));
$request('/login', $form('/login') + ['email' => 'test@example.org', 'password' => getenv('BRIDGE_TEST_PASSWORD', true)]);
expectSame(true, str_contains($request('/admin'), 'id="dashboard"'));
if (getenv('BRIDGE_TEST_ADDONS', true)) {
    expectSame(true, str_contains($page, 'omeka-foundation.js'));
    $request('/admin/easy-admin');
}
$client = match ($backend) {
    'replacement' => 'mysql_sqlite on SQLite',
    'mysqlnd' => '8.4.0-bridge',
    'portable' => 'mysql-shim on SQLite',
};
expectSame(true, str_contains($request('/admin/system-info'), $client), 'Observed database client');
$request('/admin/item/add', $form('/admin/item/add') + [
    'values_json' => '{}',
    'o:media[0][o:ingester]' => 'upload', 'o:media[0][file_index]' => 0,
    'file[0]' => new CURLStringFile("Disposable test\n", 'sample.txt', 'text/plain'),
]);
$media = json_decode($request('/api/media'), true, 512, JSON_THROW_ON_ERROR);
expectSame('sample.txt', $media[0]['o:source']);
for ($i = 0; $i < 3; ++$i) {
    expectSame(true, str_contains($request('/admin/item'), 'Tenerife'));
}

echo json_encode(['backend' => $backend, 'phase' => 'http', 'requests_ms' => $times], JSON_THROW_ON_ERROR), "\n";
