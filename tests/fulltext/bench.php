<?php

declare(strict_types=1);

use MysqlSqliteBridge\Engine;

// How long four full-text searches take on a table of made-up documents, which are the same in every run:
//
//     php tests/fulltext/bench.php <installed copy> <documents> [passes]
//
// It prints a line of JSON for each search. The digest tells whether two copies of the library give the same rows,
// and the two numbers of bytes what the search needs of PHP: its peak, over what was in use before it.
[, $dist, $documents, $passes] = $argv + [null, null, null, 7];
if (!is_file($dist . '/autoload.php') || filter_var($documents, FILTER_VALIDATE_INT) === false || (int) $documents < 1 || (int) $passes < 1) {
    throw new InvalidArgumentException('bench.php <installed copy> <documents> [passes]');
}
require $dist . '/autoload.php';

mt_srand(20260601);
$syllables = ['ba', 'ce', 'di', 'fo', 'gu', 'ha', 'je', 'ki', 'lo', 'mu', 'na', 'pe', 'ri', 'so', 'tu', 'va', 'we', 'xi', 'yo', 'zu'];
$words = [];
for ($n = 0; count($words) < 4000; ++$n) {
    // Three or four syllables: every word is long enough for the index, and none is a stop word.
    $words[$syllables[$n % 20] . $syllables[intdiv($n, 20) % 20] . $syllables[intdiv($n, 400) % 20] . ($n % 3 === 0 ? $syllables[intdiv($n, 7) % 20] : '')] = true;
}
$words = array_keys($words);
// A few words are in most documents and most words in a few, as in a real text.
$word = static fn (): string => $words[(int) (count($words) * (mt_rand() / (mt_getrandmax() + 1)) ** 3)];
$text = static fn (int $length): string => implode(' ', array_map(static fn (): string => $word(), array_fill(0, $length, null)));

$engine = Engine::open(':memory:', ['database' => 'lab', 'mysql_version' => 80400]);
$engine->query('CREATE TABLE docs (id INT NOT NULL PRIMARY KEY, title VARCHAR(255), body TEXT, FULLTEXT KEY docs_ft (title, body)) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
$pdo = $engine->pdo();
$pdo->beginTransaction();
$insert = $pdo->prepare('INSERT INTO docs (id, title, body) VALUES (?, ?, ?)');
$phrase = '';
for ($id = 1; $id <= (int) $documents; ++$id) {
    $body = $text(60);
    $insert->execute([$id, ucfirst($text(6)), $body]);
    // Two words that follow each other in a document of the middle of the table.
    $phrase = $id === intdiv((int) $documents + 1, 2) ? implode(' ', array_slice(explode(' ', $body), 20, 2)) : $phrase;
}
$pdo->commit();
unset($insert);

$boolean = 'SELECT id, MATCH (title, body) AGAINST (%1$s IN BOOLEAN MODE) AS score FROM docs WHERE MATCH (title, body) AGAINST (%1$s IN BOOLEAN MODE) ORDER BY score DESC, id LIMIT 20';
$searches = [
    'boolean with groups' => sprintf($boolean, "'+(" . $words[40] . ' ' . $words[90] . ') -(' . $words[10] . ' ' . $words[200] . ') >' . $words[300] . ' <' . $words[5] . "'"),
    'natural language by relevance' => sprintf(
        'SELECT id, MATCH (title, body) AGAINST (%1$s) AS score FROM docs WHERE MATCH (title, body) AGAINST (%1$s) ORDER BY score DESC, id LIMIT 20',
        "'" . $words[60] . ' ' . $words[700] . ' ' . $words[2500] . "'",
    ),
    'prefix' => sprintf($boolean, "'+" . substr($words[150], 0, 4) . "*'"),
    'phrase' => sprintf($boolean, "'\"" . $phrase . "\"'"),
    // What a page of results asks for after the rows: how many there are.
    'count of a boolean search' => "SELECT COUNT(*) FROM docs WHERE MATCH (title, body) AGAINST ('+" . $words[40] . ' -' . $words[10] . "' IN BOOLEAN MODE)",
];
foreach ($searches as $name => $sql) {
    // Not timed: the first statement of a kind also loads classes.
    $engine->query($sql);
    // Another statement, so that nothing of the search is kept. From PHP 8.2 the peak is then the one of this search alone.
    $engine->query('SELECT 1');
    if (function_exists('memory_reset_peak_usage')) {
        memory_reset_peak_usage();
    }
    $startMemory = memory_get_usage();
    $times = [];
    for ($pass = 0; $pass < (int) $passes; ++$pass) {
        $start = hrtime(true);
        $rows = $engine->query($sql)->rows;
        $times[] = round((hrtime(true) - $start) / 1e6, 3);
    }
    sort($times);
    echo json_encode([
        'search' => $name, 'documents' => (int) $documents, 'medianMs' => $times[intdiv(count($times), 2)], 'minMs' => $times[0], 'maxMs' => end($times),
        'rows' => count($rows), 'digest' => substr(hash('sha256', serialize($rows)), 0, 12), 'statement' => substr(hash('sha256', $sql), 0, 12),
        'php' => PHP_VERSION, 'intSize' => PHP_INT_SIZE, 'sqlite' => $pdo->getAttribute(PDO::ATTR_SERVER_VERSION),
        'startPhpBytes' => $startMemory, 'peakPhpBytes' => memory_get_peak_usage(),
    ], JSON_THROW_ON_ERROR), "\n";
}
