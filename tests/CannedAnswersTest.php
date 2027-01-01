<?php

declare(strict_types=1);

namespace MysqlSqliteBridge\Tests;

use MysqlSqliteBridge\CannedAnswers;
use MysqlSqliteBridge\Result;
use MysqlSqliteBridge\SqlScanner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CannedAnswersTest extends TestCase
{
    private static function answer(string $sql, array $variables = []): ?Result
    {
        return (new CannedAnswers($variables))->answer($sql, SqlScanner::scan($sql));
    }

    /** @return iterable<string, array{string}> */
    public static function isolationProvider(): iterable
    {
        yield 'session' => ['SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED'];
        yield 'global' => ['set global transaction isolation level serializable'];
        yield 'bare' => ["  SET\tTRANSACTION ISOLATION LEVEL REPEATABLE READ;"];
        yield 'read only' => ['SET TRANSACTION READ ONLY'];
    }

    #[DataProvider('isolationProvider')]
    public function testIsolationLevelsAreAccepted(string $sql): void
    {
        $result = self::answer($sql);

        self::assertNotNull($result);
        self::assertFalse($result->hasRows);
        self::assertSame(0, $result->affectedRows);
    }

    /** @return iterable<string, array{string}> */
    public static function notCannedProvider(): iterable
    {
        yield 'plain select' => ['SELECT 1'];
        yield 'isolation not at the start' => ['EXPLAIN SET TRANSACTION READ ONLY'];
        yield 'show variables not at the start' => ["EXPLAIN SHOW VARIABLES LIKE 'version'"];
        yield 'show variables with more after it' => ["SHOW VARIABLES LIKE 'version' WHERE 1"];
        yield 'lock inside a larger select' => ["SELECT GET_LOCK('a', 1), id FROM t"];
        yield 'lock with two aliases' => ["SELECT GET_LOCK('a', 1) AS a b"];
        yield 'lock with nested call' => ["SELECT GET_LOCK(CONCAT('a', 'b'), 1)"];
        yield 'lock name in a literal' => ["SELECT 'GET_LOCK(1)'"];
        yield 'set of something else' => ["SET SESSION sql_mode = 'TRANSACTION '"];
        yield 'set names' => ['SET NAMES utf8mb4'];
        yield 'transaction start' => ['START TRANSACTION'];
        yield 'unknown variable' => ["SHOW VARIABLES LIKE 'nope'"];
        yield 'unknown system variable' => ['SELECT @@nope'];
        yield 'show variables without filter' => ['SHOW VARIABLES'];
        yield 'show variables where' => ["SHOW VARIABLES WHERE Variable_name = 'version'"];
        yield 'unknown variable in a list' => ['SELECT @@version, @@nope'];
        yield 'expression after a variable' => ['SELECT @@version, @@version + 1'];
        yield 'expression between variables' => ['SELECT @@version, 1, @@version'];
        yield 'unfinished alias' => ['SELECT @@version, @@version AS `name'];
        yield 'unfinished list' => ['SELECT @@version,'];
        yield 'two statements' => ['SELECT @@version; SELECT @@version'];
        yield 'filter after the list' => ['SELECT @@version, @@version WHERE 0'];
        yield 'variable in a table query' => ['SELECT @@version FROM t'];
        yield 'not at the start' => ["EXPLAIN SELECT GET_LOCK('a', 1)"];
        yield 'a list that is not empty' => ["SHOW TABLES LIKE 'events'"];
        yield 'an empty list not at the start' => ['EXPLAIN SHOW TRIGGERS'];
        yield 'warnings in another statement' => ['EXPLAIN SHOW WARNINGS'];
        yield 'a statement after errors' => ['SHOW ERRORS; SELECT 1'];
        yield 'a negative offset' => ['SHOW WARNINGS LIMIT 1 OFFSET -2'];
        yield 'a longer word' => ['SHOW EVENTS_OF t'];
    }

    #[DataProvider('notCannedProvider')]
    public function testEverythingElseIsLeftAlone(string $sql): void
    {
        self::assertNull(self::answer($sql, ['version' => '8.4.0']));
    }

    /** @return iterable<string, array{string, int, string}> */
    public static function emptyListProvider(): iterable
    {
        yield 'triggers' => ["SHOW TRIGGERS WHERE `Table` = 't'", 11, 'Trigger'];
        yield 'full triggers' => ['show full triggers', 11, 'Trigger'];
        yield 'events' => ['SHOW EVENTS', 15, 'Db'];
        yield 'procedures' => ["SHOW PROCEDURE STATUS WHERE Db = 'x'", 11, 'Db'];
        yield 'functions' => [' SHOW FUNCTION  STATUS', 11, 'Db'];
        yield 'status' => ['SHOW STATUS', 2, 'Variable_name'];
        yield 'global status' => ["SHOW GLOBAL STATUS LIKE 'Uptime'", 2, 'Variable_name'];
        yield 'session status' => ['SHOW SESSION STATUS', 2, 'Variable_name'];
        yield 'warnings' => ['SHOW WARNINGS', 3, 'Level'];
        yield 'errors' => ['SHOW ERRORS LIMIT 1', 3, 'Level'];
    }

    #[DataProvider('emptyListProvider')]
    public function testWhatDoesNotExistHereIsListedAsEmpty(string $sql, int $columns, string $first): void
    {
        $result = self::answer($sql);

        self::assertNotNull($result);
        self::assertTrue($result->hasRows);
        self::assertSame([], $result->rows);
        self::assertCount($columns, $result->columns);
        self::assertSame($first, $result->columns[0]);
    }

    public function testEmptyTablesOfTheInformationSchema(): void
    {
        self::assertStringStartsWith('(SELECT NULL AS TABLE_CATALOG, NULL AS TABLE_SCHEMA, ', (string) CannedAnswers::emptyTable('views'));
        self::assertStringEndsWith(', NULL AS COLLATION_CONNECTION WHERE 0)', (string) CannedAnswers::emptyTable('views'));
        self::assertNull(CannedAnswers::emptyTable('tables'));
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function showVariablesProvider(): iterable
    {
        yield 'leading space' => ["\n  show\tvariables like 'version'", 'version', '8.4.0'];
        yield 'plain' => ["SHOW VARIABLES LIKE 'innodb_file_per_table'", 'innodb_file_per_table', 'ON'];
        yield 'escaped underscore' => ["SHOW VARIABLES LIKE 'innodb\\_file\\_per\\_table'", 'innodb_file_per_table', 'ON'];
        yield 'session, upper case name' => ["show session variables like 'VERSION' ;", 'version', '8.4.0'];
        yield 'global' => ['SHOW GLOBAL VARIABLES LIKE "max_allowed_packet"', 'max_allowed_packet', '67108864'];
    }

    #[DataProvider('showVariablesProvider')]
    public function testShowVariablesAnswersKnownVariables(string $sql, string $name, string $value): void
    {
        $result = self::answer($sql, ['Innodb_File_Per_Table' => 'ON', 'version' => '8.4.0', 'max_allowed_packet' => 67108864]);

        self::assertNotNull($result);
        self::assertSame(['Variable_name', 'Value'], $result->columns);
        self::assertSame([[$name, $value]], $result->rows);
    }

    /** Moodle leaves out of a search the words that these say that the index does not have. */
    public function testWhatTheFullTextIndexLeavesOut(): void
    {
        foreach (['innodb_ft_min_token_size' => [3, '3'], 'innodb_ft_max_token_size' => [84, '84'], 'innodb_ft_enable_stopword' => [1, 'ON']] as $name => [$value, $shown]) {
            self::assertSame([[$value]], self::answer("SELECT @@$name")?->rows);
            self::assertSame([[$value]], self::answer('SELECT @@GLOBAL.' . strtoupper($name))?->rows);
            self::assertSame([[$name, $shown]], self::answer("SHOW VARIABLES LIKE '$name'")?->rows);
            // What the application says comes first.
            self::assertSame([['2']], self::answer("SELECT @@$name", [$name => 2])?->rows);
            self::assertSame([[$name, '2']], self::answer("SHOW VARIABLES LIKE '$name'", [$name => 2])?->rows);
        }
        self::assertNull(self::answer('SELECT @@innodb_ft_server_stopword_table'));
        self::assertNull(self::answer("SHOW VARIABLES LIKE 'innodb_ft_server_stopword_table'"));
    }

    public function testSystemVariableListsKeepTheirOrderAndNames(): void
    {
        $result = self::answer(
            " SELECT @@innodb_ft_min_token_size, /* limit */ @@GLOBAL.INNODB_FT_MAX_TOKEN_SIZE AS `longest`,\n"
            . '@@session.innodb_ft_enable_stopword enabled, @@innodb_ft_min_token_size, @@version ; ',
            ['InnoDB_FT_MAX_TOKEN_SIZE' => 80, 'version' => '8.4.0'],
        );
        self::assertSame(['@@innodb_ft_min_token_size', 'longest', 'enabled', '@@innodb_ft_min_token_size', '@@version'], $result?->columns);
        self::assertSame([[3, '80', 1, 3, '8.4.0']], $result?->rows);
    }

    /** @return iterable<string, array{string, string}> */
    public static function systemVariableProvider(): iterable
    {
        yield 'bare' => ['SELECT @@default_storage_engine', '@@default_storage_engine'];
        yield 'alias' => ['SELECT @@default_storage_engine engine', 'engine'];
        yield 'as alias' => ['select @@DEFAULT_STORAGE_ENGINE as `engine`;', 'engine'];
        yield 'session scope' => ['SELECT @@session.default_storage_engine', '@@session.default_storage_engine'];
        yield 'global scope' => ['SELECT @@GLOBAL.default_storage_engine AS e', 'e'];
    }

    #[DataProvider('systemVariableProvider')]
    public function testSystemVariablesAreAnswered(string $sql, string $column): void
    {
        $result = self::answer($sql, ['default_storage_engine' => 'InnoDB']);

        self::assertNotNull($result);
        self::assertSame([$column], $result->columns);
        self::assertSame([['InnoDB']], $result->rows);
    }
}
