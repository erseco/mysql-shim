<?php

declare(strict_types=1);

/**
 * How many statements of the scenarios that compare texts each strategy answers like MySQL 8.4:
 *
 *     php tests/unicode/correctness.php templates [table|mb]   On SQLite alone, every strategy, with statements.php.
 *     php tests/unicode/correctness.php engine S0|S1|S2|S2r    On the engine, with all the scenarios of tests/differential.
 *
 * It needs no server: it reads tests/differential/answers. The engine only takes the strategies that do not change
 * a statement. S2 runs it with a copy of the translator that gives a text column the collation of MySQL, and S2r
 * also gives SQLite's RTRIM to a column with a binary one.
 */

namespace MysqlSqliteBridge\Tests\Unicode;

use MysqlSqliteBridge\Collations;
use MysqlSqliteBridge\Engine;
use MysqlSqliteBridge\Functions;
use MysqlSqliteBridge\ParameterBinder;
use MysqlSqliteBridge\QueryException;
use MysqlSqliteBridge\Tests\Differential;

require __DIR__ . '/../../autoload.php';
require __DIR__ . '/../differential/harness.php';
require __DIR__ . '/lib.php';

$mode = $argv[1] ?? '';
$recorded = Differential\recorded();
if ($mode === 'templates') {
    templates($recorded['mysql-8.4']['scenarios'], $argv[2] ?? 'table');
} elseif ($mode === 'engine' && in_array($argv[2] ?? '', ['S0', 'S1', 'S2', 'S2r'], true)) {
    engine($recorded, $argv[2]);
} else {
    fwrite(STDERR, "correctness.php templates [table|mb] | engine S0|S1|S2|S2r\n");
    exit(2);
}

/** @param array<string, list<array<string, mixed>>> $mysql The answers of MySQL 8.4, by scenario. */
function templates(array $mysql, string $source): void
{
    $scenarios = require __DIR__ . '/statements.php';
    $all = Differential\scenarios();
    $results = [];
    foreach (STRATEGIES as $id) {
        $results[$id] = ['checked' => 0, 'equal' => 0, 'fixed' => 0, 'broken' => 0, 'needs' => ['nothing' => 0, 'operands' => 0, 'another statement' => 0], 'unlike' => []];
    }
    $method = ['compared' => 0, 'unlike' => []];
    foreach ($scenarios as $name => $scenario) {
        // What the engine gives today on its direct path, to check that S0 is written here as the engine writes it.
        $engine = Differential\fromEngine($all[$name], true);
        $before = [];
        foreach (STRATEGIES as $id) {
            // S1 has one comparator for every column: the one of the first text column of the scenario.
            $strategy = new Strategy($id, $source, first_family($scenario));
            foreach (answer($scenario, $strategy) as $i => [$sql, $answer, $needs]) {
                $drop = $scenario['drop'][$i] ?? [];
                $same = same($mysql[$name][$i], $answer, $sql, $drop);
                if ($id === 'S0') {
                    $before[$i] = $same;
                    ++$method['compared'];
                    if (!same($engine[$i], $answer, $sql, $drop) && !str_contains($sql, '1 AS accent')) {
                        $method['unlike'][] = [$name, $i, $sql, $engine[$i]['rows'] ?? $engine[$i], $answer];
                    }
                }
                ++$results[$id]['checked'];
                ++$results[$id]['needs'][$needs];
                $results[$id]['equal'] += (int) $same;
                $results[$id]['fixed'] += (int) ($same && !$before[$i]);
                $results[$id]['broken'] += (int) (!$same && $before[$i]);
                if (!$same) {
                    $results[$id]['unlike'][] = ['scenario' => $name, 'step' => $i, 'sql' => $sql, 'mysql' => $mysql[$name][$i]['rows'] ?? (isset($mysql[$name][$i]['error']) ? 'refused' : 'accepted'), 'is' => $answer['rows'] ?? $answer];
                }
            }
        }
    }
    echo json_encode(['source' => $source, 'php' => PHP_VERSION, 'sqlite' => open(':memory:')->query('SELECT sqlite_version()')->fetchColumn(), 'method' => $method, 'strategies' => $results], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";
}

/** @param array{tables: array<string, array{columns: array<string, string>}>} $scenario */
function first_family(array $scenario): string
{
    foreach ($scenario['tables'] as $table) {
        foreach ($table['columns'] as $type) {
            if (isset(FAMILIES[strtok($type, ' ')])) {
                return (string) strtok($type, ' ');
            }
        }
    }

    return 'unicode_ci';
}

/**
 * Runs the steps of a scenario of statements.php as a strategy writes them.
 *
 * @param array<string, mixed> $scenario
 *
 * @return array<int, array{string, array<string, mixed>, string}> By the number of the step: the statement, its answer, and what the engine would have to do to it.
 */
function answer(array $scenario, Strategy $strategy): array
{
    $file = in_array(Differential\RECONNECT, $scenario['steps'], true) ? (string) tempnam(sys_get_temp_dir(), 'unicode') : ':memory:';
    $connect = static function () use ($file, $strategy): \PDO {
        $db = open($file);
        // What the engine gives a connection: the named collations of the release, lower() and mysql_fold().
        Collations::register($db);
        Functions::register($db);
        $strategy->prepare($db);

        return $db;
    };
    $db = $connect();
    $families = [];
    foreach ($scenario['tables'] as $table => $definition) {
        $columns = [];
        foreach ($definition['columns'] as $column => $type) {
            [$family, $rest] = explode(' ', $type . ' ', 2);
            $text = isset(FAMILIES[$family]) || $family === BIN;
            $families[$column] = $text ? $family : null;
            $columns[] = $text ? $strategy->column($column, $family, rtrim(' ' . $rest)) : "`$column` $type";
        }
        $db->exec("CREATE TABLE `$table` (" . implode(', ', $columns) . ')');
        foreach ($definition['indexes'] ?? [] as $index => $on) {
            $db->exec($families[$on[0]] === null ? "CREATE INDEX `$index` ON `$table` (`$on[0]`)" : $strategy->index($index, $table, $on[0], $families[$on[0]], $on[1] ?? false));
        }
    }
    $answers = $learned = [];
    try {
        foreach ($scenario['steps'] as $step) {
            if ($step === Differential\RECONNECT) {
                $db = null;
                $db = $connect();
                $learned = [];
                continue;
            }
            [$i, $plain, $keyed] = $step + [2 => null];
            $marked = preg_match('~[\[{]~', $plain) === 1;
            $needs = match (true) {
                $strategy->keyed() && $keyed !== null => 'another statement',
                $strategy->keyed() && $marked, $strategy->id === 'S2' && str_contains($plain, '{@') => 'operands',
                default => 'nothing',
            };
            $sql = expand($strategy->keyed() ? $keyed ?? $plain : $plain, $strategy, $families, $scenario['connection'] ?? 'unicode_ci');
            try {
                try {
                    $statement = $db->query($sql);
                } catch (\PDOException $e) {
                    // As the engine does with a collation of MySQL that the connection does not have yet.
                    if (!Collations::learn($db, $e->getMessage(), $learned)) {
                        throw $e;
                    }
                    $statement = $db->query($sql);
                }
                $answer = $statement->columnCount() > 0
                    ? ['rows' => Differential\rows(array_map(static fn (array $row): array => array_map(static fn (mixed $value): ?string => $value === null ? null : (string) $value, $row), $statement->fetchAll(\PDO::FETCH_NUM)), $sql)]
                    : ['affected' => $statement->rowCount()];
            } catch (\PDOException $e) {
                $answer = ['error' => $e->getMessage()];
            }
            if ($i !== null) {
                $answers[$i] = [$sql, $answer, $needs];
            }
        }
    } finally {
        $db = null;
        if ($file !== ':memory:') {
            unlink($file);
        }
    }

    return $answers;
}

/** @param array<string, string|null> $families The family of each text column, by its name. */
function expand(string $sql, Strategy $strategy, array $families, string $connection): string
{
    $old = in_array($strategy->id, ['S0', 'S1'], true);
    $sql = str_replace('COLLATE @bin', $old ? 'COLLATE utf8mb4_bin' : 'COLLATE RTRIM', $sql);
    $sql = (string) preg_replace_callback(
        "~\\{@(\\w*):'([^']*)'\\}~",
        static function (array $m) use ($strategy, $old, $connection): string {
            // The release has the collation that a statement names, and NOCASE for the one of the connection.
            return $old && $m[1] !== '' ? $strategy->literal($m[2], BIN) . ' COLLATE utf8mb4_' . ($m[1] === BIN ? 'bin' : $m[1]) : $strategy->constant($m[2], $m[1] === '' ? $connection : $m[1]);
        },
        $sql,
    );
    $sql = (string) preg_replace_callback("~\\{(\\w+):'([^']*)'\\}~", static fn (array $m): string => $strategy->literal($m[2], (string) $families[$m[1]]), $sql);

    return (string) preg_replace_callback('~\[((?:\w+\.)?(\w+))\]~', static fn (array $m): string => $strategy->operand($m[1], (string) $families[$m[2]]), $sql);
}

/**
 * Whether an answer is the one that was recorded: the same rows, or refused where the server refused, and the same
 * count of rows after an UPDATE. The ids and the counts of an upsert are not compared.
 *
 * @param array<string, mixed> $recorded
 * @param array<string, mixed> $answer
 * @param list<int>            $drop
 */
function same(array $recorded, array $answer, string $sql, array $drop): bool
{
    if (isset($recorded['rows'])) {
        $without = static fn (array $rows): array => array_map(static fn (array $row): array => array_values(array_diff_key($row, array_flip($drop))), $rows);

        return isset($answer['rows']) && $without($recorded['rows']) === $without($answer['rows']);
    }
    if (isset($recorded['error']) || isset($answer['error'])) {
        return isset($recorded['error'], $answer['error']);
    }

    return stripos(ltrim($sql), 'UPDATE') !== 0 || $recorded['affected'] === ($answer['affected'] ?? $answer['affectedRows'] ?? null);
}

/** @param array<string, array{server: string, scenarios: array<string, list<array<string, mixed>>>}> $recorded */
function engine(array $recorded, string $id): void
{
    $loader = dirname(__DIR__, 2) . '/translator/load.php';
    if ($id === 'S2' || $id === 'S2r') {
        $loader = patched_translator($id === 'S2r') . '/load.php';
    }
    $prepare = static function (Engine $engine) use ($id): Engine {
        $pdo = $engine->pdo();
        if ($id === 'S1') {
            collation($pdo, 'NOCASE', comparator(key_of('unicode_ci')));
        } elseif ($id !== 'S0') {
            foreach (FAMILIES as $family => ['collation' => $name]) {
                collation($pdo, $name, comparator(key_of($family)));
            }
            // A binary collation that a statement names ignores the spaces at the end too.
            collation($pdo, 'utf8mb4_bin', static fn (string $a, string $b): int => strcmp(rtrim($a, ' '), rtrim($b, ' ')));
        }

        return $engine;
    };
    $known = json_decode((string) file_get_contents(__DIR__ . '/../differential/baseline.json'), true, 512, JSON_THROW_ON_ERROR);
    $unicode = array_keys(require __DIR__ . '/statements.php');
    $count = ['statements' => 0, 'fixed' => 0, 'still' => 0, 'new' => 0];
    $lists = ['still' => [], 'new' => [], 'fixed elsewhere' => []];
    foreach (Differential\scenarios() as $name => $scenario) {
        $found = [];
        foreach (['direct' => true, 'translated' => false] as $path => $passthrough) {
            $file = in_array(Differential\RECONNECT, $scenario['steps'], true) ? (string) tempnam(sys_get_temp_dir(), 'unicode') : null;
            $answers = Differential\answers(
                $scenario,
                static fn (): Engine => $prepare(Engine::open($file ?? ':memory:', ['database' => Differential\DATABASE, 'passthrough' => $passthrough, 'sql_mode' => $scenario['mode'], 'translator' => $loader])),
                static function (Engine $engine, string $sql, array $params): array {
                    try {
                        return Differential\fromResult($engine->query($params === [] ? $sql : ParameterBinder::bind($sql, $params)), $sql) + ['tx' => $engine->inTransaction()];
                    } catch (QueryException $e) {
                        return ['error' => $e->errno, 'state' => $e->sqlState, 'message' => $e->getMessage(), 'tx' => $engine->inTransaction()];
                    }
                },
            );
            gc_collect_cycles();
            if ($file !== null) {
                array_map(unlink(...), array_filter([$file, $file . '-journal', $file . '-wal', $file . '-shm'], is_file(...)));
            }
            foreach ($answers as $i => $answer) {
                foreach (Differential\differences($recorded['mysql-8.4']['scenarios'][$name][$i], $answer) as $part) {
                    unset($answer['message']);
                    $found[$i][$part][$path] = $part === 'answer' ? $answer : $answer[$part];
                }
            }
        }
        $count['statements'] += count($scenario['steps']);
        foreach (array_keys($scenario['steps']) as $i) {
            // The statements that the baseline tells to be unlike MySQL 8.4, whatever MariaDB does.
            $was = array_filter($known[$name][$i] ?? [], static fn (array $paths): bool => array_filter($paths, static fn (array $path): bool => in_array('mysql-8.4', $path['unlike'], true)) !== []);
            $is = $found[$i] ?? [];
            $line = ['scenario' => $name, 'step' => $i, 'sql' => is_array($scenario['steps'][$i]) ? $scenario['steps'][$i][0] : $scenario['steps'][$i], 'parts' => $is];
            if ($was !== [] && $is === []) {
                ++$count['fixed'];
                if (!in_array($name, $unicode, true)) {
                    $lists['fixed elsewhere'][] = $line;
                }
            } elseif ($was !== [] && in_array($name, $unicode, true)) {
                ++$count['still'];
                $lists['still'][] = $line;
            } elseif ($was === [] && $is !== []) {
                ++$count['new'];
                $lists['new'][] = $line;
            }
        }
    }
    echo json_encode(['strategy' => $id, 'php' => PHP_VERSION, 'count' => $count] + $lists, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";
}

/** A copy of the translator that writes the collation of MySQL where the release writes NOCASE. Deleted at the end. */
function patched_translator(bool $rtrim): string
{
    $from = dirname(__DIR__, 2) . '/translator';
    $to = sys_get_temp_dir() . '/unicode-translator-' . getmypid();
    $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($from, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
    mkdir($to);
    foreach ($files as $file) {
        $copy = $to . substr($file->getPathname(), strlen($from));
        $file->isDir() ? mkdir($copy) : copy($file->getPathname(), $copy);
    }
    register_shutdown_function(static function () use ($to): void {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($to, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($to);
    });
    $class = $to . '/sqlite/class-wp-mysql-on-sqlite.php';
    $names = var_export(array_column(FAMILIES, 'collation'), true);
    $php = str_replace(
        "? ' COLLATE BINARY' : ' COLLATE NOCASE';",
        "? ' COLLATE " . ($rtrim ? 'RTRIM' : 'BINARY') . "' : ( in_array( \$column['COLLATION_NAME'] ?? '', $names, true ) ? ' COLLATE ' . \$column['COLLATION_NAME'] : ' COLLATE NOCASE' );",
        (string) file_get_contents($class),
        $changed,
    );
    if ($changed !== 1) {
        throw new \RuntimeException('The translator does not write the collation of a column where it did');
    }
    file_put_contents($class, $php);

    return $to;
}
