<?php

declare(strict_types=1);

/**
 * What a client sees of each statement of a scenario of cases/, written in the same way for a real server
 * and for the engine, so that the two can be compared: see README.md.
 *
 * It needs neither Composer nor PHPUnit, because record.php and baseline.php also run it where there are
 * none: next to a server, and in PHP-WASM.
 */

namespace MysqlSqliteBridge\Tests\Differential;

use MysqlSqliteBridge\Engine;
use MysqlSqliteBridge\Numbers;
use MysqlSqliteBridge\ParameterBinder;
use MysqlSqliteBridge\QueryException;
use MysqlSqliteBridge\Result;

/** The mode of the scenarios that do not name one, which is the one of reference/record.php. */
const SQL_MODE = 'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION';

/** The database of every scenario, with the collation that Moodle and Omeka S create theirs with. */
const DATABASE = 'bridge_differential';

/** A step that closes the connection and opens another one: the engine reads its file from the disk again. */
const RECONNECT = '-- reconnect';

/** The servers whose answers are recorded in answers/, each on its own. */
const SERVERS = ['mysql-8.4' => 'MySQL 8.4', 'mariadb-11.8' => 'MariaDB 11.8'];

/**
 * The files that tell where the engine differs from the servers, and the options of Engine::open() of each one: as
 * an application gets it, and with the collations of MySQL in its tables.
 */
const BASELINES = ['baseline.json' => [], 'collations.json' => ['mysql_collations' => true]];

/** What PDO gives as a number in PHP for each type of the server. Everything else is a string. */
const NUMBERS = [
    'TINY' => 'int', 'SHORT' => 'int', 'INT24' => 'int', 'LONG' => 'int', 'LONGLONG' => 'int',
    'FLOAT' => 'float', 'DOUBLE' => 'float', 'NULL' => 'null',
];

/**
 * The scenarios of cases/, with the ones that have variants written once for each of them.
 *
 * @return array<string, array{base: string, origin: string, gaps: list<string>, mode: string, found_rows: bool, steps: list<string|array{string, list<int|string>}>}>
 */
function scenarios(): array
{
    // Once: PHP keeps the memory that it takes to compile a file until it ends.
    static $scenarios = [];
    if ($scenarios !== []) {
        return $scenarios;
    }
    foreach (glob(__DIR__ . '/cases/*.php') ?: [] as $file) {
        foreach (require $file as $name => $scenario) {
            $base = basename($file, '.php') . ': ' . $name;
            foreach ($scenario['variants'] ?? ['' => []] as $variant => $replacements) {
                $scenarios[$base . ($variant === '' ? '' : ' [' . $variant . ']')] = [
                    'base' => $base,
                    'origin' => $scenario['origin'],
                    'gaps' => $scenario['gaps'] ?? [],
                    'mode' => $scenario['mode'] ?? SQL_MODE,
                    'found_rows' => $scenario['found_rows'] ?? false,
                    'steps' => array_map(
                        static fn (string|array $step): string|array => is_array($step) ? [strtr($step[0], $replacements), $step[1]] : strtr($step, $replacements),
                        $scenario['steps'],
                    ),
                ];
            }
        }
    }

    return $scenarios;
}

/**
 * Runs the steps of a scenario on a connection and gives the answer to each one.
 *
 * @template T of object
 *
 * @param array{steps: list<string|array{string, list<int|string>}>} $scenario
 * @param \Closure(): T                                             $open
 * @param \Closure(T, string, list<int|string>): array<string, mixed> $ask
 *
 * @return list<array<string, mixed>>
 */
function answers(array $scenario, \Closure $open, \Closure $ask): array
{
    $connection = $open();
    $answers = [];
    foreach ($scenario['steps'] as $step) {
        if ($step === RECONNECT) {
            // The engine holds closures that hold it, so it only lets go of its file, and of the transaction it
            // had open, when the cycles are collected.
            $connection = null;
            gc_collect_cycles();
            $connection = $open();
            $answers[] = ['reconnected' => true];
            continue;
        }
        [$sql, $params] = is_array($step) ? $step : [$step, []];
        $answers[] = $ask($connection, $sql, $params);
    }

    return $answers;
}

/**
 * The answers of a real server, through PDO as pdo_mysql is by default: the parameters are written into the
 * statement, as texts unless they are integers, which is how Doctrine DBAL 2 binds them.
 *
 * A scenario with "found_rows" connects with the flag that makes the server count the rows that a write matches.
 *
 * @param array{mode: string, found_rows?: bool, steps: list<string|array{string, list<int|string>}>} $scenario
 * @param \Closure(bool): \PDO                                                                       $connect  To the empty database, with PDO::ATTR_STRINGIFY_FETCHES, and with
 *                                                                                                             PDO::MYSQL_ATTR_FOUND_ROWS when it is given true.
 *
 * @return list<array<string, mixed>>
 */
function fromServer(array $scenario, \Closure $connect): array
{
    $open = static function () use ($connect, $scenario): \PDO {
        $pdo = $connect($scenario['found_rows'] ?? false);
        $pdo->exec("SET SESSION time_zone = '+00:00', sql_mode = " . $pdo->quote($scenario['mode']));

        return $pdo;
    };

    return answers($scenario, $open, static function (\PDO $pdo, string $sql, array $params): array {
        try {
            if ($params === []) {
                $statement = $pdo->query($sql);
            } else {
                $statement = $pdo->prepare($sql);
                foreach ($params as $i => $value) {
                    $statement->bindValue($i + 1, $value, is_int($value) ? \PDO::PARAM_INT : \PDO::PARAM_STR);
                }
                $statement->execute();
            }
            if ($statement->columnCount() === 0) {
                return ['affected' => $statement->rowCount(), 'id' => (int) $pdo->lastInsertId(), 'tx' => $pdo->inTransaction()];
            }
            $columns = $types = [];
            for ($i = 0; $i < $statement->columnCount(); ++$i) {
                $meta = $statement->getColumnMeta($i);
                $columns[] = (string) $meta['name'];
                $types[] = NUMBERS[$meta['native_type'] ?? ''] ?? 'string';
            }

            return ['columns' => $columns, 'types' => $types, 'rows' => rows($statement->fetchAll(\PDO::FETCH_NUM), $sql), 'tx' => $pdo->inTransaction()];
        } catch (\PDOException $e) {
            return ['error' => (int) ($e->errorInfo[1] ?? 0), 'state' => (string) ($e->errorInfo[0] ?? ''), 'message' => (string) ($e->errorInfo[2] ?? $e->getMessage()), 'tx' => $pdo->inTransaction()];
        }
    });
}

/**
 * The answers of the engine. It writes a number as text like its mysqli adapter, which is what Moodle and
 * FacturaScripts read, and it tells the type that PHP gets when it is not a text.
 *
 * @param array{mode: string, steps: list<string|array{string, list<int|string>}>} $scenario
 *
 * @return list<array<string, mixed>>
 */
function fromEngine(array $scenario, bool $passthrough, array $options = []): array
{
    return onEngine($scenario, $passthrough, static fn (Engine $engine): Engine => $engine, static function (Engine $engine, string $sql, array $params): array {
        try {
            return fromResult($engine->query($params === [] ? $sql : ParameterBinder::bind($sql, $params)), $sql) + ['tx' => $engine->inTransaction()];
        } catch (QueryException $e) {
            return ['error' => $e->errno, 'state' => $e->sqlState, 'message' => $e->getMessage(), 'tx' => $engine->inTransaction()];
        }
    }, $options);
}

/**
 * Runs a scenario on what $wrap builds around a new engine: the engine itself, or one of its adapters.
 * A scenario that reconnects runs on a file, which is deleted afterwards.
 *
 * @template T of object
 *
 * @param array{mode: string, found_rows?: bool, steps: list<string|array{string, list<int|string>}>} $scenario
 * @param \Closure(Engine): T                                                                        $wrap
 * @param \Closure(T, string, list<int|string>): array<string, mixed>                                $ask
 *
 * @return list<array<string, mixed>>
 */
function onEngine(array $scenario, bool $passthrough, \Closure $wrap, \Closure $ask, array $options = []): array
{
    $file = in_array(RECONNECT, $scenario['steps'], true) ? (string) tempnam(sys_get_temp_dir(), 'differential') : null;
    try {
        return answers(
            $scenario,
            static fn (): object => $wrap(Engine::open($file ?? ':memory:', [
                'database' => DATABASE, 'passthrough' => $passthrough, 'sql_mode' => $scenario['mode'], 'found_rows' => $scenario['found_rows'] ?? false,
            ] + $options)),
            $ask,
        );
    } finally {
        foreach ($file === null ? [] : [$file, $file . '-journal', $file . '-wal', $file . '-shm'] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }
}

/** @return array<string, mixed> */
function fromResult(Result $result, string $sql): array
{
    if (!$result->hasRows) {
        return ['affected' => $result->affectedRows, 'id' => $result->insertId];
    }
    $types = array_fill(0, count($result->columns), 'null');
    $rows = [];
    foreach ($result->rows as $row) {
        foreach ($row as $i => $value) {
            if ($value === null) {
                continue;
            }
            if ($types[$i] === 'null') {
                $types[$i] = get_debug_type($value);
            }
            $row[$i] = is_float($value) ? Numbers::text($value, !($result->computed[$i] ?? true)) : (string) $value;
        }
        $rows[] = $row;
    }

    return ['columns' => $result->columns, 'types' => $types, 'rows' => rows($rows, $sql)];
}

/**
 * Rows as they are written in answers/: bytes that are not a text as x'…', and in an order of their own when
 * the statement does not give one, so that two answers with the same rows are the same.
 *
 * @param list<list<string|null>> $rows
 *
 * @return list<list<string|null>>
 */
function rows(array $rows, string $sql): array
{
    foreach ($rows as $r => $row) {
        foreach ($row as $i => $value) {
            if ($value !== null && !mb_check_encoding($value, 'UTF-8')) {
                $rows[$r][$i] = "x'" . bin2hex($value) . "'";
            }
        }
    }
    if (stripos($sql, 'ORDER BY') === false) {
        usort($rows, static fn (array $a, array $b): int => strcmp(json_encode($a, JSON_THROW_ON_ERROR), json_encode($b, JSON_THROW_ON_ERROR)));
    }

    return $rows;
}

/**
 * The parts of an answer of the engine that are not what the server gave. The text of an error is not one
 * of them: the two servers do not write the same one either.
 *
 * @param array<string, mixed> $server
 * @param array<string, mixed> $engine
 *
 * @return list<string> "answer" when one failed, or gave rows, and the other one did not.
 */
function differences(array $server, array $engine): array
{
    unset($server['message'], $engine['message']);
    if (array_keys($server) !== array_keys($engine)) {
        return ['answer'];
    }
    $parts = [];
    foreach ($server as $part => $value) {
        if ($part === 'types' && count($value) === count($engine[$part])) {
            // A column of the engine with nothing but NULL has no type to tell.
            $value = array_map(static fn (string $type, string $seen): string => $seen === 'null' ? $seen : $type, $value, $engine[$part]);
        }
        if ($value !== $engine[$part]) {
            $parts[] = $part;
        }
    }

    return $parts;
}

/**
 * Where the engine does not answer a scenario like the servers, by step and part of the answer, with what it
 * gives and which servers give something else.
 *
 * @param array{mode: string, steps: list<string|array{string, list<int|string>}>} $scenario
 * @param array<string, list<array<string, mixed>>>                                $recorded The answers of each server.
 *
 * @return array<int, array<string, array<string, array{is: mixed, unlike: list<string>}>>>
 */
function mismatches(array $scenario, array $recorded, array $options = []): array
{
    $found = [];
    foreach (['direct' => true, 'translated' => false] as $path => $passthrough) {
        foreach (fromEngine($scenario, $passthrough, $options) as $i => $answer) {
            foreach ($recorded as $server => $answers) {
                foreach (differences($answers[$i], $answer) as $part) {
                    unset($answer['message']);
                    $found[$i][$part][$path]['is'] = $part === 'answer' ? $answer : $answer[$part];
                    $found[$i][$part][$path]['unlike'][] = $server;
                }
            }
        }
    }
    foreach ($found as $i => $parts) {
        foreach ($parts as $part => $paths) {
            // Nearly always the two paths of the engine give the same.
            if (count($paths) === 2 && $paths['direct'] === $paths['translated']) {
                $found[$i][$part] = ['both' => $paths['direct']];
            }
        }
    }
    ksort($found);

    return $found;
}

/**
 * @return array<string, array{server: string, scenarios: array<string, list<array<string, mixed>>>}> By server.
 */
function recorded(): array
{
    $recorded = [];
    foreach (SERVERS as $server => $name) {
        $recorded[$server] = json_decode((string) file_get_contents(__DIR__ . '/answers/' . $server . '.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    return $recorded;
}

/**
 * JSON with each answer or each difference in one line, so that a change shows as the lines that changed.
 *
 * @param array<int|string, mixed> $data
 */
function json(array $data, int $depth, int $level = 1): string
{
    $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;
    if ($depth === 0 || $data === []) {
        return json_encode($data, $flags);
    }
    $list = array_is_list($data);
    $lines = [];
    foreach ($data as $key => $value) {
        $lines[] = str_repeat('    ', $level) . ($list ? '' : json_encode((string) $key, $flags) . ': ')
            . (is_array($value) ? json($value, $depth - 1, $level + 1) : json_encode($value, $flags));
    }

    return ($list ? '[' : '{') . "\n" . implode(",\n", $lines) . "\n" . str_repeat('    ', $level - 1) . ($list ? ']' : '}');
}
