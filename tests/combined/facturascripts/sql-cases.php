<?php

declare(strict_types=1);

// The statements of sql-cases.json on a MySQL or MariaDB server, answered in the same form as
// the Playground's probe: rows, affected rows, or the error number and message.
//
//   php sql-cases.php <host> <port> <user> <password> <database> [cases.json] > output.json
[$host, $port, $user, $password, $database] = array_slice($argv, 1, 5) + [null, null, null, null, null];
if ($database === null) {
    fwrite(STDERR, "usage: sql-cases.php <host> <port> <user> <password> <database> [cases.json]\n");
    exit(2);
}
mysqli_report(MYSQLI_REPORT_OFF);
$link = new mysqli($host, $user, $password, $database, (int) $port);
$link->set_charset('utf8mb4');
$result = ['arm' => 'control', 'on' => $link->server_info, 'cases' => []];
foreach (json_decode((string) file_get_contents($argv[6] ?? __DIR__ . '/sql-cases.json'), true) as $case) {
    $answers = [];
    foreach ($case['statements'] as $sql) {
        if (is_array($sql)) {
            $done = $link->multi_query($sql['multi']);
            $answer = ['multi' => $done, 'affected_rows' => $link->affected_rows, 'insert_id' => $link->insert_id, 'error' => $link->errno, 'message' => $link->error];
            // The loop of FacturaScripts' MysqlEngine::exec(), and the error that it reads after it.
            if ($done) {
                do {
                    $more = $link->more_results() && $link->next_result();
                } while ($more);
            }
            $answer += ['error_after_the_rest' => $link->errno, 'message_after_the_rest' => $link->error];
        } else {
            $rows = $link->query($sql);
            $answer = match ($rows) {
                false => ['error' => $link->errno, 'message' => $link->error],
                true => $link->affected_rows,
                default => $rows->fetch_all(MYSQLI_NUM),
            };
        }
        $answers[] = ['statement' => $sql, 'answer' => $answer];
    }
    $result['cases'][] = ['id' => $case['id'], 'answers' => $answers];
}
echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
