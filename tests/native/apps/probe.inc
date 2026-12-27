// Called from the existing application's test fixture, after its real database calls.
if (extension_loaded('mysql_sqlite_bridge') !== EXPECTED_NATIVE) {
    throw new RuntimeException('Unexpected PHP extension state');
}
if ($library === null && (!isset($DB) || $DB->get_dbfamily() !== 'sqlite')) {
    throw new RuntimeException('Expected an application connection through the bridge');
}
if ($library !== null) {
    $observed = ENGINE_CALL;
    $nativeStats = extension_loaded('mysql_sqlite_bridge') ? mysql_sqlite_bridge_stats() : null;
    if ($nativeStats && (!$nativeStats['connections'] || !$nativeStats['scans'] || !$nativeStats['classifications'])) {
        throw new RuntimeException('The application did not exercise the native path');
    }
    $library['diagnostics'] = [
        'php' => PHP_VERSION,
        'integer_bytes' => PHP_INT_SIZE,
        'sqlite' => $observed->pdo()->getAttribute(PDO::ATTR_SERVER_VERSION),
        'peak_php_bytes' => memory_get_peak_usage(),
        'statements' => $observed->stats(),
        'native' => $nativeStats,
    ];
    $samples = '/tmp/bridge-counters.jsonl';
    if (file_exists($samples)) {
        $library['diagnostics']['warm'] = array_map(
            static fn (string $row): array => json_decode($row, true, 16, JSON_THROW_ON_ERROR),
            file($samples, FILE_IGNORE_NEW_LINES)
        );
        unlink($samples);
    }
}
header('Content-Type: application/json');
