<?php

declare(strict_types=1);

/**
 * What a database that a strategy wrote is for another PHP, and for a SQLite that does not have this library:
 *
 *     php8.4 tests/unicode/persist.php cross /path/to/php8.3    Written by one PHP and read by the other, both ways.
 *     php tests/unicode/persist.php plain                       Opened by sqlite3, by PDO alone and by the release.
 *
 * "cross" needs two PHP whose mbstring does not give the same lower case to every character, as 8.3 and 8.4.
 * "plain" needs the sqlite3 of the system. Each one prints lines of JSON. The databases are temporary files.
 */

namespace MysqlSqliteBridge\Tests\Unicode;

use MysqlSqliteBridge\Engine;
use MysqlSqliteBridge\QueryException;

require_once __DIR__ . '/../../autoload.php';
require_once __DIR__ . '/lib.php';

const OPTIONS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

/** Distinct for every collation, not in the order of their bytes, and not in the same order for every key. */
const WORDS = ['José', 'Pena', 'Straße', 'strast', 'Zoë', 'zoz', 'İstanbul', 'cœur', 'abc'];

match ($argv[1] ?? '') {
    'lower' => lower(),
    'write' => print json_encode(write(new Strategy($argv[2], $argv[3]), $argv[4], json_decode((string) file_get_contents($argv[5]), true)), OPTIONS),
    'read' => print json_encode(read(new Strategy($argv[2], $argv[3]), $argv[4], json_decode((string) file_get_contents($argv[5]), true)), OPTIONS),
    'cross' => cross($argv[2] ?? throw new \InvalidArgumentException('Give the other PHP')),
    'plain' => plain(),
    default => exit("persist.php cross <other php> | plain\n"),
};

/** The lower case of every character that has one, as the mbstring of this PHP gives it. */
function lower(): void
{
    $lower = [];
    for ($n = 0x80; $n <= 0x10FFFF; ++$n) {
        if (($n < 0xD800 || $n > 0xDFFF) && ($to = mb_strtolower($from = mb_chr($n, 'UTF-8'), 'UTF-8')) !== $from) {
            $lower[$n] = $to;
        }
    }
    echo json_encode($lower, OPTIONS);
}

/**
 * @param list<string> $values
 *
 * @return array<string, mixed>
 */
function write(Strategy $strategy, string $file, array $values): array
{
    $db = open($file);
    $strategy->prepare($db);
    $db->exec('CREATE TABLE words (id INTEGER PRIMARY KEY, ' . $strategy->column('label', 'unicode_ci', ' NOT NULL') . ')');
    $db->exec($strategy->index('words_label', 'words', 'label', 'unicode_ci', true));
    $insert = $db->prepare('INSERT OR IGNORE INTO words (id, label) VALUES (?, ?)');
    foreach ($values as $id => $value) {
        $insert->execute([$id + 1, $value]);
    }

    return ['php' => PHP_VERSION, 'rows' => (int) $db->query('SELECT COUNT(*) FROM words')->fetchColumn(), 'integrity' => $db->query('PRAGMA integrity_check')->fetchAll(\PDO::FETCH_COLUMN)];
}

/**
 * @param list<string> $values
 *
 * @return array<string, mixed>
 */
function read(Strategy $strategy, string $file, array $values): array
{
    $db = open($file);
    $strategy->prepare($db);
    $label = $strategy->operand('label', 'unicode_ci');
    $unlike = [];
    foreach ($values as $value) {
        $where = "WHERE $label = " . $strategy->literal($value, 'unicode_ci') . ' ORDER BY id';
        $indexed = $db->query("SELECT id FROM words INDEXED BY words_label $where")->fetchAll(\PDO::FETCH_COLUMN);
        $scanned = $db->query("SELECT id FROM words NOT INDEXED $where")->fetchAll(\PDO::FETCH_COLUMN);
        if ($indexed !== $scanned) {
            $unlike[] = ['text' => sprintf('U+%04X', mb_ord($value, 'UTF-8')) . (mb_strlen($value, 'UTF-8') > 1 ? '…' : ''), 'index' => $indexed, 'scan' => $scanned];
        }
    }
    $integrity = $db->query('PRAGMA integrity_check')->fetchAll(\PDO::FETCH_COLUMN);

    return [
        'php' => PHP_VERSION,
        'integrity' => $integrity === ['ok'] ? 'ok' : count($integrity) . ' problems, the first: ' . $integrity[0],
        'lookups that the index answers in another way' => count($unlike),
        'first' => array_slice($unlike, 0, 2),
        'pairs that are one text for the reader' => (int) $db->query("SELECT COUNT(*) FROM (SELECT 1 FROM words NOT INDEXED GROUP BY $label HAVING COUNT(*) > 1)")->fetchColumn(),
    ];
}

function cross(string $other): void
{
    $run = static function (string $php, string ...$arguments): array {
        $process = proc_open([$php, __FILE__, ...$arguments], [1 => ['pipe', 'w']], $pipes);
        $output = (string) stream_get_contents($pipes[1]);
        if (proc_close($process) !== 0) {
            throw new \RuntimeException("$php failed: $output");
        }

        return json_decode($output, true, 512, JSON_THROW_ON_ERROR);
    };
    $phps = ['this' => PHP_BINARY, 'other' => $other];
    $lower = array_map(static fn (string $php): array => $run($php, 'lower'), $phps);
    $changed = array_keys(array_diff_assoc($lower['this'], $lower['other']) + array_diff_assoc($lower['other'], $lower['this']));
    sort($changed);
    // Each character whose lower case changed, and what each PHP takes for its lower case.
    $values = WORDS;
    foreach ($changed as $n) {
        array_push($values, mb_chr($n, 'UTF-8'), $lower['this'][$n] ?? mb_chr($n, 'UTF-8'), $lower['other'][$n] ?? mb_chr($n, 'UTF-8'));
    }
    $values = array_values(array_unique($values));
    $list = (string) tempnam(sys_get_temp_dir(), 'unicode');
    file_put_contents($list, json_encode($values, OPTIONS));
    echo json_encode(['characters whose lower case is not the same' => count($changed), 'which' => implode(' ', array_map(static fn (int $n): string => sprintf('U+%04X', $n), $changed)), 'texts' => count($values)], OPTIONS), "\n";
    foreach (['table', 'mb'] as $source) {
        foreach (['S1', 'S2', 'S3', 'S4'] as $strategy) {
            foreach ([['this', 'other'], ['other', 'this']] as [$writer, $reader]) {
                $file = (string) tempnam(sys_get_temp_dir(), 'unicode');
                unlink($file);
                $written = $run($phps[$writer], 'write', $strategy, $source, $file, $list);
                echo json_encode(['key' => $source, 'strategy' => $strategy, 'writer' => $written['php'], 'rows' => $written['rows'], 'reader' => $run($phps[$reader], 'read', $strategy, $source, $file, $list)], OPTIONS), "\n";
                unlink($file);
            }
        }
    }
    unlink($list);
}

function plain(): void
{
    $cases = ['S0' => new Strategy('S0'), 'S1' => new Strategy('S1'), 'S2' => new Strategy('S2'), 'S3' => new Strategy('S3'), 'S4' => new Strategy('S4'),
        // The release has a comparator of its own with this name, which is not the one of the table.
        'S2 with the name of MySQL' => new Strategy('S2', 'table', 'unicode_ci', 'utf8mb4_')];
    foreach ($cases as $name => $strategy) {
        $file = (string) tempnam(sys_get_temp_dir(), 'unicode');
        unlink($file);
        // A database of the release, and then what the strategy makes of it.
        $engine = Engine::open($file);
        $engine->query('CREATE TABLE words (id INT AUTO_INCREMENT PRIMARY KEY, label VARCHAR(40) NOT NULL, UNIQUE KEY label_uix (label)) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        foreach (WORDS as $word) {
            $engine->query("INSERT INTO words (label) VALUES ('$word')");
        }
        $engine = null;
        gc_collect_cycles();
        $db = open($file);
        if ($strategy->id !== 'S0') {
            $strategy->prepare($db);
            $strategy->migrate($db, 'words', 'label', 'unicode_ci', 'words__label_uix');
        }
        $report = ['strategy' => $name, 'schema' => implode('; ', $db->query("SELECT sql FROM sqlite_master WHERE tbl_name = 'words' AND sql IS NOT NULL ORDER BY rowid")->fetchAll(\PDO::FETCH_COLUMN))];
        $db = null;
        foreach (['sqlite3' => cli(...), 'PDO alone' => pdo(...), 'release, direct path' => release(...), 'release, translator' => release(...)] as $opener => $with) {
            $copy = $file . '.copy';
            copy($file, $copy);
            $ask = $with($copy, $opener !== 'release, translator');
            $found = 0;
            foreach (WORDS as $word) {
                $answer = $ask("SELECT COUNT(*) FROM words WHERE label = '$word'");
                if (is_string($answer)) {
                    break;
                }
                $found += (int) ($answer === ['1'] || $answer === [1]);
            }
            $report[$opener] = [
                'count' => text_of($ask('SELECT COUNT(*) FROM words')),
                'read' => is_string($answer = $ask('SELECT label FROM words ORDER BY id')) ? $answer : count($answer) . ' rows',
                'lookups' => is_string($answer = $ask("SELECT COUNT(*) FROM words WHERE label = 'abc'")) ? $answer : $found . ' of ' . count(WORDS) . ' find their row',
                'insert' => is_string($answer = $ask("INSERT INTO words (label) VALUES ('nuevo')")) ? $answer : 'done',
                'integrity' => text_of($ask('PRAGMA integrity_check')),
            ] + ($opener === 'sqlite3' ? ['dump' => is_string($answer = $ask('.dump')) ? $answer : count($answer) . ' lines'] : []);
            $ask = null;
            gc_collect_cycles();
            unlink($copy);
        }
        unlink($file);
        echo json_encode($report, OPTIONS), "\n";
    }
}

/** @param list<mixed>|string $answer */
function text_of(array|string $answer): string
{
    return is_string($answer) ? $answer : implode(' | ', array_slice($answer, 0, 3)) . (count($answer) > 3 ? ' | and ' . (count($answer) - 3) . ' more' : '');
}

/** @return \Closure(string): (list<string>|string) What a statement gives, or its error. */
function cli(string $file): \Closure
{
    return static function (string $sql) use ($file): array|string {
        $process = proc_open(['sqlite3', $file, $sql], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $lines = explode("\n", trim((string) stream_get_contents($pipes[1])));
        $errors = trim((string) stream_get_contents($pipes[2]));
        proc_close($process);

        return $errors === '' ? $lines : str_replace($file, 'file', strtok($errors, "\n"));
    };
}

function pdo(string $file): \Closure
{
    $db = open($file);

    return static function (string $sql) use ($db): array|string {
        try {
            return $db->query($sql)->fetchAll(\PDO::FETCH_COLUMN);
        } catch (\PDOException $e) {
            return $e->getMessage();
        }
    };
}

/** The code of this branch, which is the one of release 0.3.0. */
function release(string $file, bool $passthrough): \Closure
{
    $engine = null;

    return static function (string $sql) use ($file, $passthrough, &$engine): array|string {
        try {
            $engine ??= Engine::open($file, ['passthrough' => $passthrough]);
            if (str_starts_with($sql, 'PRAGMA')) {
                return $engine->pdo()->query($sql)->fetchAll(\PDO::FETCH_COLUMN);
            }

            return array_column($engine->query($sql)->rows, 0);
        } catch (QueryException $e) {
            return sprintf('%d (%s): %s', $e->errno, $e->sqlState, $e->getMessage());
        } catch (\Throwable $e) {
            return $e::class . ': ' . $e->getMessage();
        }
    };
}
