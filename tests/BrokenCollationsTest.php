<?php

declare(strict_types=1);

namespace MysqlSqliteBridge\Tests;

use MysqlSqliteBridge\Collations;
use MysqlSqliteBridge\Engine;
use MysqlSqliteBridge\QueryException;
use MysqlSqliteBridge\Statistics;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * PHP does not come back from a comparator of a "mysql_" collation: it cannot read its table of keys, or the process ends
 * there. SQLite takes every two texts that are left for the same one, and ends the statement, so a DELETE with a WHERE
 * would delete every row. A connection with the option learns that a table cannot be read when it opens. In any other case
 * the statement is an error and changes nothing.
 *
 * The tests that need a library with something missing run another PHP with a copy of Collations.php and of
 * collations/, where they take it away. The ones where the process ends run tests/unicode/stopped.php.
 */
final class BrokenCollationsTest extends TestCase
{
    private const TABLE = 'CREATE TABLE t (id INT AUTO_INCREMENT PRIMARY KEY, u VARCHAR(30) COLLATE utf8mb4_unicode_ci, n INT, KEY u_ix (u))';
    private const ROWS = "INSERT INTO t (u, n) VALUES ('b', 1), ('d', 2), ('D', 3), ('h', 4), ('j', 5), ('l', 6)";

    /** From collations/ to the files of tests/unicode/broken, as Collations::keyOf() reads a family. */
    private const BROKEN = '../../tests/unicode/broken/';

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

    /** @return \Closure(string, string): int The comparator of a family, which Collations gives to SQLite. */
    private static function comparator(string $family): \Closure
    {
        return (new \ReflectionMethod(Collations::class, 'exact'))->invoke(null, $family);
    }

    /** @return array{string, int, string} What tells that the table of a family cannot be read. */
    private static function unread(string $family = self::BROKEN . 'not-json'): array
    {
        return ["Can't initialize the collation mysql_" . $family . ' (path: ' . dirname(__DIR__) . '/src/collations/' . $family . '.php)', 2019, 'HY000'];
    }

    /** @return array{string, int, string} */
    private static function said(QueryException $e): array
    {
        return [$e->getMessage(), $e->errno, $e->sqlState];
    }

    /** An engine with the table, whose connection has a comparator that cannot read its table for the column. */
    private function broken(bool $passthrough, bool $mysql = true, string ...$more): Engine
    {
        $engine = $this->open($passthrough, $mysql);
        array_map($engine->query(...), [self::TABLE, self::ROWS, ...$more]);
        $pdo = $engine->pdo();
        $compare = self::comparator(self::BROKEN . 'not-json');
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
        yield 'keys that are not JSON' => [self::BROKEN . 'not-json'];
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
                self::assertSame(self::unread($family), self::said($e), (string) $time);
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
            self::assertSame(self::unread('missing'), self::said($e));
            self::assertInstanceOf(\ErrorException::class, $e->getPrevious());
        } finally {
            restore_error_handler();
        }
    }

    public function testAComparatorWithoutItsTableThrowsUntilItHasIt(): void
    {
        // A table that is not there now, and is there later.
        $family = str_repeat('../', 30) . ltrim($this->file, '/');
        $compare = self::comparator($family);

        // The same bytes are the same text for every collation, and need no table.
        self::assertSame(0, $compare('José', 'José'));
        foreach ([1, 2] as $time) {
            try {
                $compare('a', 'A');
                self::fail('It compared.');
            } catch (QueryException $e) {
                self::assertSame(self::unread($family), self::said($e), (string) $time);
            }
        }

        copy(dirname(__DIR__) . '/src/collations/general_ci.php', $this->file . '.php');
        try {
            self::assertSame([0, 0, -1], [$compare('a', 'A'), $compare('a ', 'a'), $compare('a', 'b') <=> 0]);
        } finally {
            unlink($this->file . '.php');
        }
    }

    #[DataProvider('paths')]
    public function testAStatementWhoseComparatorFailsIsAnError(bool $passthrough): void
    {
        $engine = $this->broken($passthrough);
        $before = self::rows($engine);

        // PDO would have taken every row for 'zzz'.
        foreach (["UPDATE t SET n = 99 WHERE u = 'zzz'", "SELECT id FROM t WHERE u = 'D'", 'SELECT COUNT(DISTINCT u) FROM t', "DELETE FROM t WHERE u = 'zzz'"] as $sql) {
            self::assertSame(self::unread(), self::said(self::refused($engine, $sql)), $sql);
        }
        self::assertSame($before, self::rows($engine));

        // What compares no two texts is answered.
        self::assertSame([[2]], $engine->query('SELECT id FROM t WHERE n = 2')->rows);
        self::assertSame(1, $engine->query('UPDATE t SET n = 7 WHERE id = 2')->affectedRows);
        self::assertSame([['d', 7]], $engine->query('SELECT u, n FROM t WHERE id = 2')->rows);

        // Another connection to the file has its own comparators.
        self::assertSame([[2], [3]], $this->open($passthrough)->query("SELECT id FROM t WHERE u = 'd' ORDER BY id")->rows);
    }

    /** @return iterable<string, array{bool, string}> */
    public static function writes(): iterable
    {
        foreach (self::paths() as $path => [$passthrough]) {
            // By the bytes, 'É' goes after 'l' in the index, where no other connection would find it.
            foreach (["INSERT INTO t (u, n) VALUES ('É', 7)", "REPLACE INTO t (id, u, n) VALUES (1, 'É', 7)", "UPDATE t SET u = 'É' WHERE id = 1", "DELETE FROM t WHERE u = 'd'",
                'INSERT INTO t (u, n) SELECT UPPER(u), n FROM t', 'ALTER TABLE t ADD KEY both_ix (u, n)', 'CREATE TABLE copy (u VARCHAR(30) COLLATE utf8mb4_unicode_ci PRIMARY KEY) SELECT DISTINCT u FROM t', 'OPTIMIZE TABLE t',
                'RENAME TABLE plain TO moved, t TO away', 'ALTER TABLE t RENAME TO away', 'ALTER TABLE passing RENAME TO away', 'ALTER TABLE child ADD CONSTRAINT f FOREIGN KEY (u) REFERENCES parent (u)'] as $sql) {
                yield $sql . ', ' . $path => [$passthrough, $sql];
            }
        }
    }

    /** What a statement has written is not in the order of the collation, so it must not stay. */
    #[DataProvider('writes')]
    public function testAWriteWhoseComparatorFailsChangesNothing(bool $passthrough, string $sql): void
    {
        $engine = $this->broken(
            $passthrough,
            true,
            'CREATE TABLE plain (id INT PRIMARY KEY)',
            'CREATE TABLE parent (u VARCHAR(30) COLLATE utf8mb4_unicode_ci PRIMARY KEY)',
            "INSERT INTO parent VALUES ('x'), ('y'), ('z')",
            'CREATE TABLE child (id INT PRIMARY KEY, u VARCHAR(30) COLLATE utf8mb4_unicode_ci)',
            "INSERT INTO child VALUES (1, 'x')",
            'CREATE TEMPORARY TABLE passing (u VARCHAR(30) COLLATE utf8mb4_unicode_ci, KEY u_ix (u))',
            "INSERT INTO passing VALUES ('x'), ('y'), ('z')",
        );
        $schema = static fn (\PDO $pdo): array => $pdo->query('SELECT type, name, sql FROM (SELECT * FROM sqlite_master UNION ALL SELECT * FROM sqlite_temp_master) ORDER BY type, name')->fetchAll(\PDO::FETCH_NUM);
        $before = [$schema($engine->pdo()), self::rows($engine)];

        self::assertSame(self::unread(), self::said(self::refused($engine, $sql)));
        self::assertFalse($engine->inTransaction());
        self::assertSame($before, [$schema($engine->pdo()), self::rows($engine)]);
        // Nor is there a transaction that another connection would have to wait for.
        $other = $this->open($passthrough);
        self::assertSame(['ok'], $other->pdo()->query('PRAGMA integrity_check')->fetchAll(\PDO::FETCH_COLUMN));
        self::assertSame([[2]], $other->query("SELECT COUNT(*) FROM t WHERE u = 'd'")->rows);
        self::assertSame(1, $other->query("DELETE FROM t WHERE u = 'B'")->affectedRows);
    }

    /**
     * What an application runs through the PDO is its own: the exception comes out of it, and SQLite has already
     * committed the statement unless there is a transaction.
     */
    public function testAWriteThroughThePdoIsForTheApplicationToUndo(): void
    {
        $engine = $this->broken(true);
        $before = self::rows($engine);

        $engine->pdo()->beginTransaction();
        try {
            $engine->pdo()->exec("DELETE FROM t WHERE u = 'zzz'");
            self::fail('The comparator did not fail.');
        } catch (QueryException $e) {
            self::assertSame(self::unread(), self::said($e));
        }
        $engine->pdo()->rollBack();
        self::assertSame($before, self::rows($engine));
        self::assertSame([[1]], $engine->query('SELECT 1')->rows);
    }

    /** As any other error of a statement, in MySQL: the rest of the transaction is there. */
    #[DataProvider('paths')]
    public function testAStatementWhoseComparatorFailsKeepsItsTransaction(bool $passthrough): void
    {
        $engine = $this->broken($passthrough);
        $engine->query('START TRANSACTION');
        $engine->query('UPDATE t SET n = 50 WHERE id = 1');
        foreach (["UPDATE t SET n = 99 WHERE u = 'zzz'", "DELETE FROM t WHERE u = 'zzz'", "INSERT INTO t (u, n) VALUES ('É', 7)"] as $sql) {
            self::assertSame(2019, self::refused($engine, $sql)->errno, $sql);
            self::assertTrue($engine->inTransaction(), $sql);
        }
        $engine->query('COMMIT');

        self::assertFalse($engine->inTransaction());
        self::assertSame([['b', 50], ['d', 2], ['D', 3], ['h', 4], ['j', 5], ['l', 6]], self::rows($engine));
        self::assertSame(['ok'], $this->open(true)->pdo()->query('PRAGMA integrity_check')->fetchAll(\PDO::FETCH_COLUMN));
    }

    /** A file with no such table does not need to be guarded, until a statement names a collation. */
    public function testAWriteThatNamesACollationWhoseComparatorFailsChangesNothing(): void
    {
        $engine = $this->open(true, false);
        $engine->query(self::TABLE);
        $engine->query(self::ROWS);
        $before = self::rows($engine);
        $compare = self::comparator(self::BROKEN . 'not-json');
        $pdo = $engine->pdo();
        $pdo instanceof \Pdo\Sqlite ? $pdo->createCollation('utf8mb4_unicode_ci', $compare) : $pdo->sqliteCreateCollation('utf8mb4_unicode_ci', $compare);

        foreach (["DELETE FROM t WHERE u COLLATE utf8mb4_unicode_ci = 'zzz'", "UPDATE t SET n = 99 WHERE u = 'zzz' collate utf8mb4_unicode_ci"] as $sql) {
            self::assertSame(self::unread(), self::said(self::refused($engine, $sql)), $sql);
            self::assertSame($before, self::rows($engine), $sql);
        }
    }

    /** SQLite may not be able to end the transaction of one write. Then there is none, and no lock is kept. */
    #[DataProvider('paths')]
    public function testAWriteThatCannotBeCommittedKeepsNoLock(bool $passthrough): void
    {
        $engine = $this->open($passthrough);
        $engine->query(self::TABLE);
        $engine->query(self::ROWS);
        $engine->pdo()->exec('PRAGMA busy_timeout = 0');
        $reader = $this->open(true);
        $cursor = $reader->cursor('SELECT id FROM t ORDER BY id');
        $cursor->fetch();

        self::assertSame(1205, self::refused($engine, "UPDATE t SET n = 99 WHERE u = 'B'")->errno);
        self::assertFalse($engine->inTransaction());
        $cursor->close();
        self::assertSame(1, $reader->query("UPDATE t SET n = 98 WHERE u = 'B'")->affectedRows);
        self::assertSame(1, $engine->query("UPDATE t SET n = n + 1 WHERE u = 'B'")->affectedRows);
        self::assertSame([[99]], $reader->query('SELECT n FROM t WHERE id = 1')->rows);
    }

    /** The statistics are made when a connection ends, where nobody waits for an exception. */
    public function testStatisticsWhoseComparatorFailsAreNotMade(): void
    {
        $engine = $this->broken(true);
        $this->open(true)->pdo()->exec("WITH RECURSIVE s (i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM s WHERE i < 1200) INSERT INTO t (u, n) SELECT 'row ' || i, i FROM s; CREATE TABLE more (body BLOB); INSERT INTO more VALUES (zeroblob(1100000))");
        $pdo = $engine->pdo();
        self::assertGreaterThan(256, (int) $pdo->query('PRAGMA page_count')->fetchColumn());

        Statistics::refresh($pdo);
        self::assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE name = 'sqlite_stat1'")->fetchColumn());
        // It left no transaction, in which this would be an error.
        $pdo->exec('BEGIN');
        $pdo->exec('ROLLBACK');

        Statistics::refresh($this->open(true)->pdo());
        self::assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE name = 'sqlite_stat1'")->fetchColumn());
    }

    /** An index in another order would be a wrong one for every other connection. */
    #[DataProvider('paths')]
    public function testMigratingWithAComparatorThatFailsChangesNothing(bool $passthrough): void
    {
        $engine = $this->broken($passthrough, false);
        $before = $engine->pdo()->query('SELECT type, name, sql FROM sqlite_master ORDER BY type, name')->fetchAll(\PDO::FETCH_NUM);

        try {
            $engine->migrateCollations();
            self::fail('It migrated.');
        } catch (QueryException $e) {
            self::assertSame(self::unread(), self::said($e));
        }
        self::assertSame($before, $engine->pdo()->query('SELECT type, name, sql FROM sqlite_master ORDER BY type, name')->fetchAll(\PDO::FETCH_NUM));
        self::assertFalse($engine->inTransaction());

        // Another connection can.
        self::assertSame(['t'], $this->open($passthrough, false)->migrateCollations());
        self::assertSame([[2], [3]], $this->open($passthrough)->query("SELECT id FROM t WHERE u = 'd' ORDER BY id")->rows);
    }

    /** A cursor reads its rows after the statement has returned. */
    #[DataProvider('paths')]
    public function testACursorWhoseComparatorFailsGivesNoWrongRow(bool $passthrough): void
    {
        $engine = $this->broken($passthrough);

        // The first row needs no comparison. The second one does, and PDO would have given the third one, 'D'.
        foreach (['fetch', 'close'] as $end) {
            $cursor = $engine->cursor("SELECT id, u FROM t WHERE CASE WHEN id = 1 THEN 1 ELSE u = 'D' END ORDER BY id");
            self::assertSame([1, 'b'], $cursor->fetch());
            try {
                $cursor->fetch();
                self::fail('It gave a row.');
            } catch (QueryException $e) {
                self::assertSame(self::unread(), self::said($e));
            }
            $end === 'fetch' ? self::assertFalse($cursor->fetch()) : $cursor->close();
            // It keeps no lock.
            self::assertSame(1, $this->open($passthrough)->query("UPDATE t SET n = n + 1 WHERE u = 'l'")->affectedRows);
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

        // A warning or a notice of the other PHP would not be JSON. PHP 8.1 has one for each comparison after an exception.
        exec(implode(' ', array_map(escapeshellarg(...), [
            PHP_BINARY, '-d', 'display_errors=' . (PHP_VERSION_ID < 80200 ? '0' : '1'), '-d', 'error_reporting=-1', '-d', 'xdebug.mode=off', $this->library . '/run.php',
            $this->library, dirname(__DIR__) . '/autoload.php', MYSQL_SHIM_TRANSLATOR, $this->file, (string) (int) $passthrough, $source,
        ])), $output);

        return json_decode(implode("\n", $output), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return iterable<string, array{string, bool, string, string}> */
    public static function stops(): iterable
    {
        foreach (['a signal', 'the memory limit', 'the time limit'] as $how) {
            foreach (self::paths() as $path => [$passthrough]) {
                foreach ([
                    // No row has this text. The table without an index is read, and the one with it is searched.
                    'a DELETE that finds nothing' => ['', "DELETE FROM plain WHERE u = 'zzz'"],
                    'an UPDATE of an indexed text' => ['', "UPDATE t SET u = CONCAT('m', u) WHERE n <> 3"],
                    'a DELETE in a transaction' => ["START TRANSACTION;INSERT INTO plain (u, n) VALUES ('new', 9)", "DELETE FROM plain WHERE u = 'zzz'"],
                    'a RENAME' => ['', 'RENAME TABLE plain TO moved, t TO away'],
                    'a migration' => ['', 'migrateCollations'],
                ] as $what => [$before, $sql]) {
                    if ($how === 'a signal' || $what === 'an UPDATE of an indexed text') {
                        yield $what . ', ' . $how . ', ' . $path => [$how, $passthrough, $before, $sql];
                    }
                }
            }
        }
    }

    /**
     * exit() in the handler of a signal, and the limits of PHP, end the process without an exception. SQLite takes every
     * two texts that are left for the same one, ends the statement, and commits it if nobody has to say COMMIT. What
     * runs at shutdown must not say it for the statement either: Moodle writes its session there.
     */
    #[DataProvider('stops')]
    public function testAWriteThatPhpDoesNotComeBackFromChangesNothing(string $how, bool $passthrough, string $before, string $sql): void
    {
        if ($how === 'a signal' && !(function_exists('pcntl_async_signals') && function_exists('posix_kill'))) {
            self::markTestSkipped('It needs the extensions pcntl and posix.');
        }
        // What runs at shutdown, how many rows each statement counts, and how many are kept.
        foreach (['' => ['', 0], "START TRANSACTION;INSERT INTO kept VALUES (1, 'José');COMMIT" => ['0 1 0', 1], "INSERT INTO kept VALUES (1, 'José')" => ['1', 1]] as $after => [$answers, $kept]) {
            $this->tearDown();
            // Only a table of the release can be migrated.
            $engine = $this->open(true, $sql !== 'migrateCollations');
            $engine->query(self::TABLE);
            $engine->query(self::ROWS);
            $engine->query(str_replace(['TABLE t ', ', KEY u_ix (u)'], ['TABLE plain ', ''], self::TABLE));
            $engine->query('INSERT INTO plain (u, n) SELECT u, n FROM t');
            $engine->query('CREATE TABLE kept (id INT PRIMARY KEY, u VARCHAR(30) COLLATE utf8mb4_unicode_ci UNIQUE)');
            $columns = Collations::columns($engine->pdo(), 't');
            unset($engine);

            exec(implode(' ', array_map(escapeshellarg(...), [
                PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=0', '-d', 'xdebug.mode=off', __DIR__ . '/unicode/stopped.php',
                MYSQL_SHIM_TRANSLATOR, $this->file, (string) (int) $passthrough, $how, $before, $sql, $after,
            ])), $output, $status);
            self::assertGreaterThan(0, $status);
            if ($how === 'the time limit') {
                // For SQLite the statement is still running, so nothing that runs at shutdown can write, and it is told.
                $kept = 0;
                self::assertSame($after !== '', str_contains(implode($output), 'SQL statements in progress'));
            } elseif ($how === 'the memory limit' && $output === []) {
                // PHP 8.1 runs nothing at shutdown.
                $kept = 0;
            } else {
                self::assertSame($answers, trim(implode("\n", $output)));
            }
            $output = [];

            $engine = $this->open(true, false);
            foreach (['t', 'plain'] as $table) {
                self::assertSame([['b', 1], ['d', 2], ['D', 3], ['h', 4], ['j', 5], ['l', 6]], $engine->pdo()->query('SELECT u, n FROM ' . $table . ' NOT INDEXED ORDER BY id')->fetchAll(\PDO::FETCH_NUM), $table . ' ' . $after);
            }
            self::assertSame(['ok'], $engine->pdo()->query('PRAGMA integrity_check')->fetchAll(\PDO::FETCH_COLUMN));
            self::assertSame([['kept'], ['plain'], ['t']], $engine->query('SHOW TABLES')->rows);
            self::assertSame([[$kept]], $engine->query('SELECT COUNT(*) FROM kept')->rows);
            self::assertSame($columns, Collations::columns($engine->pdo(), 't'));
            unset($engine);
        }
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

            // The file is there again, as when a deploy ends.
            copy($source . '/collations/unicode_ci.php', $library . '/collations/unicode_ci.php');
            $out['again'] = $try(static fn () => $engine->query("SELECT id FROM t WHERE u = 'B'")->rows);
            PHP);

        self::assertSame([2019, 'HY000', $missing], $out['with']);
        self::assertSame($out['with'], $out['update']);
        self::assertSame($rows, $out['after the update']);
        self::assertSame([[6]], $out['next']);
        self::assertSame($out['with'], $out['delete']);
        self::assertSame($rows, $out['after the delete']);
        self::assertSame([[1]], $out['again']);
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

        $error = [2019, 'HY000', "Can't initialize the collation mysql_unicode_ci (path: " . $path . ')'];
        if (!$opens) {
            self::assertSame(['open' => $error, 'rows' => 6], $out);

            return;
        }
        self::assertTrue($out['open']);
        self::assertSame($error, $out['delete']);
        self::assertSame([[1]], $out['next']);
        self::assertSame(6, $out['rows']);
    }
}
