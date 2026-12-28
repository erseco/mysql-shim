<?php

declare(strict_types=1);

/**
 * Runs what an application sent in one request, as PHP would: it loads the classes, opens the file and forgets everything
 * at the end. The clock starts before the first class is loaded. sessions.php and bench.mjs run it.
 *
 *     php tests/workload/request.php <lib or alone> <copy> <SQLite file> <database> <JSON file with the statements>
 */
require __DIR__ . '/lib.php';

[, $mode, $copy, $file, $database, $list] = $argv;
$statements = array_map(base64_decode(...), json_decode((string) file_get_contents($list), true, 2, JSON_THROW_ON_ERROR));
$errors = 0;
$start = hrtime(true);
$run = open_version($mode, $copy, $file, $database);
foreach ($statements as $statement) {
    try {
        $run($statement);
    } catch (Throwable) {
        ++$errors;
    }
}
echo json_encode(['ms' => (hrtime(true) - $start) / 1e6, 'errors' => $errors, 'peak' => memory_get_peak_usage() / 1e6]), "\n";
