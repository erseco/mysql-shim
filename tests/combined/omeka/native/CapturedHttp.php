<?php

declare(strict_types=1);

namespace BridgeObserverNative;

use Laminas\Http\Client\Adapter\AdapterInterface;
use Laminas\Http\Client\Adapter\Exception\RuntimeException;

// Test double for external providers on the native control site. It takes the
// place of the network adapter of Omeka's HTTP client: the geocoder gets the
// captured answers of captured/nominatim.json (the ones the browser runs use),
// the catalogs of modules get their captured copies when BRIDGE_CAPTURED_DIR
// names them, every other address is refused. Each request is written to the observer's
// directory. The database and Omeka are not touched by it.
class CapturedHttp implements AdapterInterface
{
    private string $answer = '';

    public function setOptions($options = []) {}

    public function connect($host, $port = 80, $secure = false) {}

    public function write($method, $url, $httpVer = '1.1', $headers = [], $body = '')
    {
        $address = $url->getScheme() . '://' . $url->getHost() . $url->getPath();
        $directory = getenv('BRIDGE_OBSERVER_DIR') ?: '/tmp/bridge-observer';
        is_dir($directory) || mkdir($directory, 0777, true);
        $note = static fn (array $line) => file_put_contents("$directory/outbound.jsonl", json_encode($line, JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND);
        if ($address === 'https://nominatim.openstreetmap.org/search') {
            $captured = json_decode((string) file_get_contents(dirname(__DIR__) . '/captured/nominatim.json'), true);
            $json = json_encode($captured['addresses'][$url->getQueryAsArray()['q'] ?? ''] ?? []);
            $this->answer = "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: " . strlen($json) . "\r\n\r\n" . $json;
            $note(['served' => $address . '?' . $url->getQuery()]);
            return "$method $address";
        }
        // The catalogs that some modules read, from the copies captured once for
        // the browser runs (their directory, with its index.json, in BRIDGE_CAPTURED_DIR).
        $catalogs = getenv('BRIDGE_CAPTURED_DIR');
        $copy = $catalogs ? (json_decode((string) file_get_contents("$catalogs/index.json"), true)['files'][$address] ?? null) : null;
        if ($copy) {
            $body = (string) file_get_contents("$catalogs/" . basename($copy['file']));
            $this->answer = "HTTP/1.1 200 OK\r\nContent-Type: {$copy['type']}\r\nContent-Length: " . strlen($body) . "\r\n\r\n" . $body;
            $note(['served' => $address]);
            return "$method $address";
        }
        $note(['refused' => "$method $address"]);
        throw new RuntimeException("refused by the harness: $address");
    }

    public function read()
    {
        return $this->answer;
    }

    public function close() {}
}
