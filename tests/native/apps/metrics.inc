// Read-only facts from the application's open handle, outside the warm GETs.
MEASURE_BEGIN
    $connectionFacts = static function (PDO $handle): array {
        if ($handle->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite') {
            throw new RuntimeException('Unexpected underlying PDO driver');
        }
        // Challenge the selected collation after recording the natural
        // workload counters. This query is outside the timed requests.
        $nativeWeights = null;
        if (SHIM_ENGINE) {
            $stats = static fn (): int => extension_loaded('mysql_sqlite_bridge')
                ? (mysql_sqlite_bridge_stats()['native_unicode'] ?? 0) : 0;
            $prior = $stats();
            $same = $handle->query("SELECT 'Café' = 'cafe' COLLATE mysql_fold")->fetchColumn();
            $nativeWeights = $stats() > $prior;
            if ((int) $same !== 1 || $nativeWeights !== NATIVE_WEIGHTS) {
                throw new RuntimeException('Unexpected application collation');
            }
        }
        $settings = [];
        foreach (['journal_mode', 'synchronous', 'locking_mode', 'temp_store', 'cache_size', 'foreign_keys', 'page_size'] as $name) {
            $settings[$name] = $handle->query('PRAGMA ' . $name)->fetchColumn();
        }
        $file = '';
        foreach ($handle->query('PRAGMA database_list')->fetchAll(PDO::FETCH_ASSOC) as $database) {
            if ($database['name'] === 'main') {
                $file = $database['file'];
            }
        }
        if ($file === '' || !is_file($file)) {
            throw new RuntimeException('Expected an on-disk Playground database in MEMFS');
        }
        $logical = (int) $handle->query('PRAGMA page_count')->fetchColumn() * (int) $settings['page_size'];
        clearstatcache();
        $modules = [];
        foreach (['mysql_sqlite_bridge', 'mysqli', 'pdo_mysql', 'mysqlnd', 'mysqlnd_bridge'] as $name) {
            if (extension_loaded($name)) {
                $modules[$name] = phpversion($name);
            }
        }
        $cache = function_exists('opcache_get_status') ? opcache_get_status(false) : false;
        return [
            'sapi' => PHP_SAPI,
            'opcache' => [
                'configured' => (bool) ini_get('opcache.enable'),
                'file_cache_only' => is_array($cache) && !empty($cache['file_cache_only']),
                'shared' => is_array($cache) && !empty($cache['opcache_enabled']),
            ],
            'memory_limit' => ini_get('memory_limit'),
            'native_weights' => $nativeWeights,
            'modules' => $modules,
            'pragmas' => $settings,
            'database_bytes' => $logical,
            'main_bytes' => filesize($file),
            'wal_bytes' => is_file($file . '-wal') ? filesize($file . '-wal') : 0,
        ];
    };
    MEASURE_OUTPUT['database'] = $connectionFacts(MEASURE_CONNECTION);
}
