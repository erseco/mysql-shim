<?php

declare(strict_types=1);

namespace MysqlSqliteBridge\Tests;

use MysqlSqliteBridge\Collations;
use MysqlSqliteBridge\Engine;
use MysqlSqliteBridge\QueryException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * A comparator of a "mysql_" collation that cannot read its table of keys. PDO takes whatever a comparator throws
 * for "the same text" until the statement ends, so a DELETE with a WHERE would delete every row. So the comparator
 * never throws: a connection with the option learns that the tables cannot be read when it opens, and any other one
 * compares by the bytes from then on, and its engine answers no more statements.
 *
 * The tests that need a library with something missing run another PHP with a copy of Collations.php and of
 * collations/, where they take it away.
 */
final class BrokenCollationsTest extends TestCase
{
    private const TABLE = 'CREATE TABLE t (id INT AUTO_INCREMENT PRIMARY KEY, u VARCHAR(30) COLLATE utf8mb4_unicode_ci, n INT, KEY u_ix (u))';
    private const ROWS = "INSERT INTO t (u, n) VALUES ('b', 1), ('d', 2), ('D', 3), ('h', 4), ('j', 5), ('l', 6)";

    /** From collations/ to the files of tests/unicode/broken, as Collations::keyOf() reads a family. */
    private const BROKEN = '../../tests/unicode/broken/';

    private const REFUSED = 'A collation of MySQL could not be loaded, so this connection runs no more statements: ';

    private string $file;

    private string $library;

    protected function setUp(): void
    {
        $this->file = (string) tempnam(sys_get_temp_dir(), 'shim');
        $this->library = $this->file . '.d';
    }

    protected function tearDown(): void
    {
        gc_collect_cycles();
        array_map(unlink(...), array_filter([$this->file, $this->file . '-journal', ...(glob($this->library . '/{,collations/}*.php', GLOB_BRACE) ?: [])], is_file(...)));
        array_map(rmdir(...), array_filter([$this->library . '/collations', $this->library], is_dir(...)));
    }

    /** @return iterable<string, array{bool}> */
    public static function paths(): iterable
    {
        yield 'direct' => [true];
        yield 'translated' => [false];
    }

    private function open(bool $passthrough, bool $mysql = true): Engine
    {
        return Engine::open($this->file, ['translator' => MYSQL_SHIM_TRANSLATOR, 'database' => 'app', 'passthrough' => $passthrough, 'mysql_collations' => $mysql]);
    }

    /** @return \Closure(string, string): int The comparator of a family for a connection, which Collations gives to SQLite. */
    private static function comparator(string $family, \PDO $pdo): \Closure
    {
        return (new \ReflectionMethod(Collations::class, 'exact'))->invoke(null, $family, \WeakReference::create($pdo));
    }

    /** An engine with the table, whose connection has a comparator that cannot read its table for the column. */
    private function broken(bool $passthrough, bool $mysql = true): Engine
    {
        $engine = $this->open($passthrough, $mysql);
        $engine->query(self::TABLE);
        $engine->query(self::ROWS);
        $pdo = $engine->pdo();
        $compare = self::comparator(self::BROKEN . 'not-json', $pdo);
        $pdo instanceof \Pdo\Sqlite ? $pdo->createCollation('mysql_unicode_ci', $compare) : $pdo->sqliteCreateCollation('mysql_unicode_ci', $compare);

        return $engine;
    }

    /** @return list<list<mixed>> The rows, without asking the engine nor the comparator. */
    private static function rows(Engine $engine): array
    {
        return $engine->pdo()->query('SELECT u, n FROM t ORDER BY id')->fetchAll(\PDO::FETCH_NUM);
    }

    private static function refused(Engine $engine, string $sql): QueryException
    {
        try {
            $engine->query($sql);
        } catch (QueryException $e) {
            return $e;
        }
        self::fail('Not refused: ' . $sql);
    }

    /** @return iterable<string, array{string}> */
    public static function unreadable(): iterable
    {
        yield 'no file' => ['missing'];
        yield 'a file cut short' => [self::BROKEN . 'number'];
        yield 'a file without the keys' => [self::BROKEN . 'without-classes'];
    }

    #[DataProvider('unreadable')]
    public function testATableThatCannotBeReadIsAnErrorOfMySql(string $family): void
    {
        // Twice: nothing is kept of a table that could not be read.
        foreach ([1, 2] as $time) {
            try {
                Collations::keyOf($family);
                self::fail('It was read.');
            } catch (QueryException $e) {
                self::assertSame(
                    ["Can't initialize the collation mysql_" . $family . ' (path: ' . dirname(__DIR__) . '/src/collations/' . $family . '.php)', 2019, 'HY000'],
                    [$e->getMessage(), $e->errno, $e->sqlState],
                    (string) $time,
                );
            }
        }
    }

    /** What Laravel and Symfony do with the warning of a file that is not there. */
    public function testATableThatCannotBeReadIsTheSameErrorWhenWarningsAreExceptions(): void
    {
        set_error_handler(static fn (int $level, string $message) => throw new \ErrorException($message));
        try {
            Collations::keyOf('missing');
            self::fail('It was read.');
        } catch (QueryException $e) {
            self::assertSame(["Can't initialize the collation mysql_missing (path: " . dirname(__DIR__) . '/src/collations/missing.php)', 2019], [$e->getMessage(), $e->errno]);
            self::assertInstanceOf(\ErrorException::class, $e->getPrevious());
        } finally {
            restore_error_handler();
        }
    }

    public function testKeysThatCannotBeReadAreNotATable(): void
    {
        $this->expectException(\JsonException::class);
        Collations::keyOf(self::BROKEN . 'not-json');
    }

    public function testAComparatorWithoutItsTableComparesByTheBytesAndSaysSo(): void
    {
        Collations::register($pdo = mysql_shim_test_pdo());
        Collations::register($other = mysql_shim_test_pdo());
        // A table that is not there now, and is there later.
        $family = str_repeat('../', 30) . ltrim($this->file, '/');
        $compare = self::comparator($family, $pdo);

        // The same bytes are the same text for every collation, and need no table.
        self::assertSame(0, $compare('José', 'José'));
        self::assertNull(Collations::failure($pdo));

        self::assertSame([1, -1, 1, -1, 0], [$compare('a', 'A') <=> 0, $compare('A', 'a') <=> 0, $compare('a ', 'a') <=> 0, $compare('e', 'é') <=> 0, $compare('é', 'é')]);
        $failure = Collations::failure($pdo);
        self::assertInstanceOf(QueryException::class, $failure);
        self::assertSame("Can't initialize the collation mysql_" . $family . ' (path: ' . dirname(__DIR__) . '/src/collations/' . $family . '.php)', $failure->getMessage());
        // It is of the connection.
        self::assertNull(Collations::failure($other));

        // It does not try again: within a statement, two texts must not be the same one and then two.
        copy(dirname(__DIR__) . '/src/collations/general_ci.php', $this->file . '.php');
        try {
            self::assertSame([1, 1], [$compare('a', 'A') <=> 0, $compare('a ', 'a') <=> 0]);
            self::assertSame($failure, Collations::failure($pdo));
            // Another comparator, of this connection or not, has its own table.
            self::assertSame([0, 0], [self::comparator($family, $pdo)('a', 'A'), self::comparator($family, $other)('a ', 'a')]);
            self::assertSame($failure, Collations::failure($pdo));
            self::assertNull(Collations::failure($other));
        } finally {
            unlink($this->file . '.php');
        }
    }

    #[DataProvider('paths')]
    public function testAStatementWhoseComparatorFailsIsAnErrorAndTheNextOnesDoNotRun(bool $passthrough): void
    {
        $engine = $this->broken($passthrough);
        $before = self::rows($engine);
        $message = self::REFUSED . 'Syntax error';

        // PDO would have taken every row for 'zzz'.
        $e = self::refused($engine, "UPDATE t SET n = 99 WHERE u = 'zzz'");
        self::assertSame([$message, 2019, 'HY000'], [$e->getMessage(), $e->errno, $e->sqlState]);
        self::assertInstanceOf(\JsonException::class, $e->getPrevious());
        self::assertSame($before, self::rows($engine));

        foreach (["DELETE FROM t WHERE u = 'd'", 'DELETE FROM t', 'SELECT 1', 'SET NAMES utf8mb4', 'COMMIT', 'DROP TABLE t'] as $sql) {
            $e = self::refused($engine, $sql);
            self::assertSame([$message, 2019, 'HY000'], [$e->getMessage(), $e->errno, $e->sqlState], $sql);
        }
        self::assertSame($before, self::rows($engine));

        try {
            $engine->cursor('SELECT id FROM t');
            self::fail('A cursor was given.');
        } catch (QueryException $e) {
            self::assertSame($message, $e->getMessage());
        }
        try {
            $engine->migrateCollations(false);
            self::fail('It migrated.');
        } catch (QueryException $e) {
            self::assertSame($message, $e->getMessage());
        }
        self::assertSame(['u' => 'mysql_unicode_ci'], Collations::columns($engine->pdo(), 't'));

        // Another connection to the file has its own comparators.
        self::assertSame([[2], [3]], $this->open($passthrough)->query("SELECT id FROM t WHERE u = 'd' ORDER BY id")->rows);
    }

    /** @return iterable<string, array{bool, string}> */
    public static function writes(): iterable
    {
        foreach (self::paths() as $path => [$passthrough]) {
            // By the bytes, 'É' goes after 'l' in the index, where no other connection would find it.
            foreach (["INSERT INTO t (u, n) VALUES ('É', 7)", "REPLACE INTO t (id, u, n) VALUES (1, 'É', 7)", "UPDATE t SET u = 'É' WHERE id = 1", "DELETE FROM t WHERE u = 'd'",
                'INSERT INTO t (u, n) SELECT UPPER(u), n FROM t', 'ALTER TABLE t ADD KEY both_ix (u, n)', 'CREATE TABLE copy (u VARCHAR(30) COLLATE utf8mb4_unicode_ci PRIMARY KEY) SELECT DISTINCT u FROM t', 'OPTIMIZE TABLE t'] as $sql) {
                yield $sql . ', ' . $path => [$passthrough, $sql];
            }
        }
    }

    /** What a statement has written by the bytes is not in the order of the collation, so it must not stay. */
    #[DataProvider('writes')]
    public function testAWriteWhoseComparatorFailsChangesNothing(bool $passthrough, string $sql): void
    {
        $engine = $this->broken($passthrough);
        $before = self::rows($engine);

        self::assertSame([self::REFUSED . 'Syntax error', 2019], [($e = self::refused($engine, $sql))->getMessage(), $e->errno]);
        self::assertFalse($engine->inTransaction());
        self::assertSame($before, self::rows($engine));
        // Nor is there a transaction that another connection would have to wait for.
        $other = $this->open($passthrough);
        self::assertSame(['ok'], $other->pdo()->query('PRAGMA integrity_check')->fetchAll(\PDO::FETCH_COLUMN));
        self::assertSame([[2]], $other->query("SELECT COUNT(*) FROM t WHERE u = 'd'")->rows);
        self::assertSame(1, $other->query("DELETE FROM t WHERE u = 'B'")->affectedRows);
    }

    /** The engine is not there to tell, but what was written does not stay either. */
    public function testAWriteThroughThePdoWhoseComparatorFailsIsUndoneByTheNextStatement(): void
    {
        $engine = $this->broken(true);
        $before = self::rows($engine);

        self::assertSame(1, $engine->pdo()->exec("INSERT INTO t (u, n) VALUES ('É', 7)"));
        self::assertCount(7, self::rows($engine));
        self::assertSame(2019, self::refused($engine, 'SELECT 1')->errno);
        self::assertSame($before, self::rows($engine));
        self::assertSame(1, $this->open(true)->query("INSERT INTO t (u, n) VALUES ('É', 7)")->affectedRows);
    }

    #[DataProvider('paths')]
    public function testAStatementWhoseComparatorFailsUndoesItsTransaction(bool $passthrough): void
    {
        $engine = $this->broken($passthrough);
        $before = self::rows($engine);
        $engine->query('START TRANSACTION');
        $engine->query('UPDATE t SET n = 50 WHERE id = 1');
        self::assertTrue($engine->inTransaction());

        self::assertSame(2019, self::refused($engine, "UPDATE t SET n = 99 WHERE u = 'd'")->errno);
        self::assertFalse($engine->inTransaction());
        self::assertSame($before, self::rows($engine));
    }

    /** An index that is built by the bytes would be a wrong one for every other connection. */
    #[DataProvider('paths')]
    public function testMigratingWithAComparatorThatFailsChangesNothing(bool $passthrough): void
    {
        $engine = $this->broken($passthrough, false);
        $before = $engine->pdo()->query('SELECT type, name, sql FROM sqlite_master ORDER BY type, name')->fetchAll(\PDO::FETCH_NUM);

        try {
            $engine->migrateCollations();
            self::fail('It migrated.');
        } catch (QueryException $e) {
            self::assertSame([self::REFUSED . 'Syntax error', 2019, 'HY000'], [$e->getMessage(), $e->errno, $e->sqlState]);
        }
        self::assertSame($before, $engine->pdo()->query('SELECT type, name, sql FROM sqlite_master ORDER BY type, name')->fetchAll(\PDO::FETCH_NUM));
        self::assertFalse($engine->inTransaction());

        // Another connection can.
        self::assertSame(['t'], $this->open($passthrough, false)->migrateCollations());
        self::assertSame([[2], [3]], $this->open($passthrough)->query("SELECT id FROM t WHERE u = 'd' ORDER BY id")->rows);
    }

    /** A cursor reads its rows after the statement has returned. */
    #[DataProvider('paths')]
    public function testACursorWhoseComparatorFailsDoesNotEndWithFewerRows(bool $passthrough): void
    {
        $engine = $this->broken($passthrough);

        try {
            $ids = array_column(iterator_to_array($engine->cursor("SELECT id FROM t WHERE u = 'D' OR n = 6 ORDER BY id")), 0);
            self::fail('It answered ' . json_encode($ids));
        } catch (QueryException $e) {
            self::assertSame([self::REFUSED . 'Syntax error', 2019], [$e->getMessage(), $e->errno]);
        }
    }

    /** What is read when a connection opens stays in the process: nothing is asked of the disk afterwards. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testOnlyAConnectionWithTheOptionReadsTheTablesWhenItOpens(): void
    {
        $read = static fn (): array => array_keys((new \ReflectionProperty(Collations::class, 'files'))->getValue());

        $this->open(true, false)->query('SELECT 1');
        self::assertSame([], $read());

        $this->open(true);
        self::assertSame(['unicode_ci', 'unicode_520_ci', 'general_ci', 'spanish_ci', '0900_ai_ci'], $read());
    }

    /**
     * Runs $scenario in another PHP whose Collations is the copy of $this->library, and gives its $out. There, $open
     * opens the file, with the option or without it, and $try gives what a statement answers or how it fails.
     *
     * @param \Closure(string): void $break Takes something away from the copy, which is in the given folder.
     *
     * @return array<string, mixed>
     */
    private function elsewhere(\Closure $break, bool $passthrough, string $scenario): array
    {
        $source = dirname(__DIR__) . '/src';
        mkdir($this->library . '/collations', 0o777, true);
        foreach (['Collations.php', ...array_map(static fn (string $path): string => 'collations/' . basename($path), glob($source . '/collations/*.php') ?: [])] as $name) {
            copy($source . '/' . $name, $this->library . '/' . $name);
        }
        $break($this->library);
        file_put_contents($this->library . '/run.php', <<<'PHP'
            <?php
            [, $library, $autoload, $translator, $file, $passthrough, $source] = $argv;
            require $library . '/Collations.php';
            require $autoload;
            $open = static fn (bool $mysql): MysqlSqliteBridge\Engine => MysqlSqliteBridge\Engine::open($file, ['translator' => $translator, 'database' => 'app', 'passthrough' => (bool) $passthrough, 'mysql_collations' => $mysql]);
            $try = static function (Closure $work): mixed {
                try {
                    return $work();
                } catch (MysqlSqliteBridge\QueryException $e) {
                    return [$e->errno, $e->sqlState, $e->getMessage()];
                } catch (Throwable $e) {
                    return [get_class($e), $e->getMessage()];
                }
            };
            $rows = static fn (MysqlSqliteBridge\Engine $engine): array => $engine->pdo()->query('SELECT u, n FROM t ORDER BY id')->fetchAll(PDO::FETCH_NUM);
            $out = [];

            PHP . $scenario . "\necho json_encode(\$out);\n");

        // A warning or a notice of the other PHP would not be JSON.
        exec(implode(' ', array_map(escapeshellarg(...), [
            PHP_BINARY, '-d', 'display_errors=1', '-d', 'error_reporting=-1', '-d', 'xdebug.mode=off', $this->library . '/run.php',
            $this->library, dirname(__DIR__) . '/autoload.php', MYSQL_SHIM_TRANSLATOR, $this->file, (string) (int) $passthrough, $source,
        ])), $output);

        return json_decode(implode("\n", $output), true, flags: JSON_THROW_ON_ERROR);
    }

    private function withRows(): void
    {
        $engine = $this->open(true);
        $engine->query(self::TABLE);
        $engine->query(self::ROWS);
    }

    /** @return iterable<string, array{bool, bool}> */
    public static function pathsAndHandlers(): iterable
    {
        yield 'direct' => [true, false];
        yield 'translated' => [false, false];
        // What Laravel and Symfony do with a warning.
        yield 'direct, warnings are exceptions' => [true, true];
    }

    #[DataProvider('pathsAndHandlers')]
    public function testWithoutTheFileOfATable(bool $passthrough, bool $handler): void
    {
        $this->withRows();
        $path = $this->library . '/collations/unicode_ci.php';
        $missing = "Can't initialize the collation mysql_unicode_ci (path: " . $path . ')';
        $rows = [['b', 1], ['d', 2], ['D', 3], ['h', 4], ['j', 5], ['l', 6]];

        $out = $this->elsewhere(static fn (string $library) => unlink($library . '/collations/unicode_ci.php'), $passthrough, ($handler ? 'set_error_handler(static fn (int $level, string $message) => throw new ErrorException($message));' : '') . <<<'PHP'
            // With the option, it is known when the connection opens.
            $out['with'] = $try(static fn () => $open(true) instanceof MysqlSqliteBridge\Engine);

            $engine = $open(false);
            $out['update'] = $try(static fn () => $engine->query("UPDATE t SET n = 99 WHERE u = 'zzz'")->affectedRows);
            $out['after the update'] = $rows($engine);
            $out['next'] = $try(static fn () => $engine->query('SELECT COUNT(*) FROM t')->rows);

            $second = $open(false);
            $out['delete'] = $try(static fn () => $second->query("DELETE FROM t WHERE u = 'd'")->affectedRows);
            $out['after the delete'] = $rows($second);

            // The file is there again. A connection that compared by the bytes goes on like that, and a new one does not.
            copy($source . '/collations/unicode_ci.php', $library . '/collations/unicode_ci.php');
            $out['by the bytes'] = $engine->pdo()->query("SELECT COUNT(*) FROM t WHERE u = 'B'")->fetchColumn();
            $out['still'] = $try(static fn () => $engine->query('SELECT 1')->rows);
            $out['another'] = $try(static fn () => $open(false)->query("SELECT id FROM t WHERE u = 'B'")->rows);
            PHP);

        self::assertSame([2019, 'HY000', $missing], $out['with']);
        self::assertSame([2019, 'HY000', self::REFUSED . $missing], $out['update']);
        self::assertSame($rows, $out['after the update']);
        self::assertSame($out['update'], $out['next']);
        self::assertSame($out['update'], $out['delete']);
        self::assertSame($rows, $out['after the delete']);
        self::assertSame(0, $out['by the bytes']);
        self::assertSame($out['update'], $out['still']);
        self::assertSame([[1]], $out['another']);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function functions(): iterable
    {
        foreach (['mb_str_split', 'mb_ord', 'mb_chr'] as $function) {
            yield $function => [$function, true];
        }
        yield 'mb_chr, translated' => ['mb_chr', false];
    }

    /** A PHP without a function that the comparators call does not have them, and SQLite says that it does not know the collation. */
    #[DataProvider('functions')]
    public function testWithoutAFunctionOfMbstring(string $function, bool $passthrough): void
    {
        $this->withRows();
        $rename = static function (string $library) use ($function): void {
            $code = (string) file_get_contents($library . '/Collations.php');
            self::assertStringContainsString($function, $code);
            file_put_contents($library . '/Collations.php', str_replace($function, $function . '_that_is_not_there', $code));
        };

        $out = $this->elsewhere($rename, $passthrough, <<<'PHP'
            $out['with'] = $try(static fn () => $open(true) instanceof MysqlSqliteBridge\Engine);
            $engine = $open(false);
            $out['select'] = $try(static fn () => $engine->query("SELECT id FROM t WHERE u = 'D'")->rows);
            $out['delete'] = $try(static fn () => $engine->query("DELETE FROM t WHERE u = 'd'")->affectedRows);
            $out['insert'] = $try(static fn () => $engine->query("INSERT INTO t (u, n) VALUES ('x', 7)")->affectedRows);
            $out['rows'] = $rows($engine);
            // What needs no comparator is answered.
            $out['other'] = $try(static fn () => $engine->query('SELECT id FROM t WHERE n = 2')->rows);
            $out['named'] = $try(static fn () => $engine->query("SELECT 'a' = 'A' COLLATE utf8mb4_unicode_ci")->rows);
            PHP);

        self::assertSame([2019, 'HY000', 'The collations of MySQL need the mbstring extension of PHP'], $out['with']);
        foreach (['select', 'delete', 'insert'] as $statement) {
            self::assertSame([1, 'HY000', 'no such collation sequence: mysql_unicode_ci'], $out[$statement], $statement);
        }
        self::assertSame([['b', 1], ['d', 2], ['D', 3], ['h', 4], ['j', 5], ['l', 6]], $out['rows']);
        self::assertSame([[2]], $out['other']);
        self::assertSame([[1]], $out['named']);
    }

    /** With the option, the tables are in the process once the connection is open. */
    #[DataProvider('paths')]
    public function testAfterAConnectionWithTheOptionOpensTheFilesMayGo(bool $passthrough): void
    {
        $this->withRows();

        $out = $this->elsewhere(static fn (string $library) => null, $passthrough, <<<'PHP'
            $with = $open(true);
            $without = $open(false);
            array_map(unlink(...), glob($library . '/collations/*.php'));
            $out['with'] = $try(static fn () => $with->query("SELECT id FROM t WHERE u = 'D' ORDER BY id")->rows);
            $out['every family'] = $try(static fn () => $with->query("SELECT 'é' = 'E' COLLATE utf8mb4_unicode_ci, 'é' = 'E' COLLATE utf8mb4_unicode_520_ci, 'é' = 'E' COLLATE utf8mb4_general_ci,"
                . " 'ñ' = 'n' COLLATE utf8mb4_spanish_ci, '한' = '한' COLLATE utf8mb4_0900_ai_ci")->rows);
            // Read by the first connection, they are there for every connection of the process.
            $out['without'] = $try(static fn () => $without->query("SELECT id FROM t WHERE u = 'D' ORDER BY id")->rows);
            PHP);

        self::assertSame(['with' => [[2], [3]], 'every family' => [[1, 1, 1, 0, 1]], 'without' => [[2], [3]]], $out);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function contents(): iterable
    {
        yield 'cut short' => ['number', false];
        yield 'without the keys' => ['without-classes', false];
        yield 'keys that cannot be read' => ['not-json', true];
    }

    /** A file that is there and is not a table. Only reading every key would tell that they cannot be read. */
    #[DataProvider('contents')]
    public function testWithAFileThatIsNotATable(string $content, bool $opens): void
    {
        $this->withRows();
        $path = $this->library . '/collations/unicode_ci.php';

        $out = $this->elsewhere(static fn (string $library) => copy(__DIR__ . '/unicode/broken/' . $content . '.php', $library . '/collations/unicode_ci.php'), true, <<<'PHP'
            $out['open'] = $try(static function () use ($open, $try, &$out): bool {
                $engine = $open(true);
                $out['delete'] = $try(static fn () => $engine->query("DELETE FROM t WHERE u = 'd'")->affectedRows);
                $out['next'] = $try(static fn () => $engine->query('SELECT 1')->rows);

                return true;
            });
            $out['rows'] = count($open(false)->pdo()->query('SELECT id FROM t')->fetchAll());
            PHP);

        if (!$opens) {
            self::assertSame(['open' => [2019, 'HY000', "Can't initialize the collation mysql_unicode_ci (path: " . $path . ')'], 'rows' => 6], $out);

            return;
        }
        self::assertTrue($out['open']);
        self::assertSame([2019, 'HY000', self::REFUSED . 'Syntax error'], $out['delete']);
        self::assertSame($out['delete'], $out['next']);
        self::assertSame(6, $out['rows']);
    }
}
