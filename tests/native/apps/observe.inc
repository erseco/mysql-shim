// Test-only, inside the disposable application's generated request bootstrap.
if (($_GET['bridge_sample'] ?? null) === '1') {
    register_shutdown_function(static function (): void {
        $stats = extension_loaded('mysql_sqlite_bridge') ? mysql_sqlite_bridge_stats() : null;
        $keys = ['connections', 'scans', 'classifications', 'plain', 'comparisons', 'functions', 'unicode'];
        $counters = [];
        foreach ($keys as $key) {
            $counters[$key] = $stats[$key] ?? 0;
        }
        $counters['peak_php_bytes'] = memory_get_peak_usage();
        file_put_contents('/tmp/bridge-counters.jsonl', json_encode($counters) . PHP_EOL, FILE_APPEND);
    });
}
