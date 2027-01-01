<?php

declare(strict_types=1);

namespace MysqlSqliteBridge\Tests;

use MysqlSqliteBridge\ChangedRows;
use MysqlSqliteBridge\Schema;
use MysqlSqliteBridge\SqlScanner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ChangedRowsTest extends TestCase
{
    private const COLUMNS = [
        ['id', 'int', '0', 'auto_increment'], ['k', 'varchar', null, ''], ['v', 'int', '0', ''], ['note', 'varchar', null, ''],
        ['made', 'datetime', null, 'DEFAULT_GENERATED'], ['day', 'date', null, ''], ['año', 'int', '0', ''],
    ];

    private static function schema(): Schema
    {
        return new Schema(mysql_shim_test_pdo(), static fn (string $table): array => $table === 'c' ? self::COLUMNS : []);
    }

    /** A table "d" with a number and a column "x" of a type. */
    private static function dates(string $type): Schema
    {
        return new Schema(mysql_shim_test_pdo(), static fn (): array => [['n', 'int', '0', ''], ['x', $type, null, '']]);
    }

    /** How SQLite is asked whether a column already has a value. */
    private static function same(string $column, string $value): string
    {
        return "`$column` IS (+($value)) COLLATE `BINARY`";
    }

    /** @return iterable<string, array{string, string}> The statement, and what SQLite gets. */
    public static function updateProvider(): iterable
    {
        yield 'a number' => [
            "UPDATE c SET v = 1 WHERE k = 'a'",
            "UPDATE c SET v = 1 WHERE (k = 'a') AND NOT (`v` IS (+(1)) COLLATE `BINARY`)",
        ];
        yield 'a value that starts as a number, and a number with a sign and decimals' => [
            'UPDATE c SET v = 2 * v, amount = -1.5',
            'UPDATE c SET v = 2 * v, amount = -1.5 WHERE NOT (`v` IS (+(2 * v)) COLLATE `BINARY` AND `amount` IS (+(-1.5)) COLLATE `BINARY`)',
        ];
        yield 'no condition, a name with its table, and what comes after the statement' => [
            "UPDATE `c` SET `c`.`v` = v + 1,\n note = NULL ;\n",
            "UPDATE `c` SET `c`.`v` = v + 1,\n note = NULL  WHERE NOT (`v` IS (+(v + 1)) COLLATE `BINARY` AND `note` IS (+(NULL)) COLLATE `BINARY`);\n",
        ];
        yield 'a text with quotes, and one in double quotes' => [
            'UPDATE c SET note = \'it\\\'s a \\\\ "x"\' WHERE k = "a" OR id = 2',
            'UPDATE c SET note = \'it\'\'s a \\ "x"\' WHERE (k = \'a\' OR id = 2) AND NOT (`note` IS (+(\'it\'\'s a \\ "x"\')) COLLATE `BINARY`)',
        ];
        yield 'functions that give the same twice' => [
            "update c set note = CONCAT(UPPER(note), ' ', trim(k)), v = GREATEST(0, ABS(v) - 1), k = LOWER(COALESCE(IFNULL(NULLIF(k, ''), note), LEAST(k, note), ROUND(v, 2))) where id = 2",
            "update c set note = CONCAT(UPPER(note), ' ', trim(k)), v = GREATEST(0, ABS(v) - 1), k = LOWER(COALESCE(IFNULL(NULLIF(k, ''), note), LEAST(k, note), ROUND(v, 2))) WHERE (id = 2) AND NOT ("
                . "`note` IS (+(CONCAT(UPPER(note), ' ', trim(k)))) COLLATE `BINARY` AND `v` IS (+(GREATEST(0, ABS(v) - 1))) COLLATE `BINARY`"
                . " AND `k` IS (+(LOWER(COALESCE(IFNULL(NULLIF(k, ''), note), LEAST(k, note), ROUND(v, 2))))) COLLATE `BINARY`)",
        ];
        yield 'numbers, signs and words that are values' => [
            'UPDATE c SET v = -V % 2 * 1e3 / .5, `año` = año + 0x1F, note = True, k = false',
            'UPDATE c SET v = -V % 2 * 1e3 / .5, `año` = año + 0x1F, note = True, k = false WHERE NOT (`v` IS (+(-V % 2 * 1e3 / .5)) COLLATE `BINARY` AND `año` IS (+(año + 0x1F)) COLLATE `BINARY`'
                . ' AND `note` IS (+(True)) COLLATE `BINARY` AND `k` IS (+(false)) COLLATE `BINARY`)',
        ];
        yield 'a column twice, and spaces around the values' => [
            'UPDATE c SET v =  1 , v = (2) ',
            'UPDATE c SET v =  1 , v = (2) WHERE NOT (`v` IS (+((2))) COLLATE `BINARY`) ',
        ];
        yield 'columns with their table as a value' => [
            'UPDATE c SET v = c.v, note = CONCAT(`c` . `k`, c.note)',
            'UPDATE c SET v = c.v, note = CONCAT(`c` . `k`, c.note) WHERE NOT (`v` IS (+(c.v)) COLLATE `BINARY` AND `note` IS (+(CONCAT(`c` . `k`, c.note))) COLLATE `BINARY`)',
        ];
        yield 'a column in quotes as a value, and a comment for some versions in the condition' => [
            'UPDATE c SET v = `V` + 1 WHERE id = 1 /*!40000 OR id = 2 */',
            'UPDATE c SET v = `V` + 1 WHERE (id = 1 /*!40000 OR id = 2 */) AND NOT (`v` IS (+(`V` + 1)) COLLATE `BINARY`)',
        ];
    }

    #[DataProvider('updateProvider')]
    public function testAnUpdateLeavesAloneTheRowsThatAlreadyHaveItsValues(string $sql, string $sqlite): void
    {
        $scan = SqlScanner::scan($sql);

        self::assertSame($sqlite, ChangedRows::update($scan, self::schema()));
        // The translator asks the same, with the values that it has translated.
        $condition = ChangedRows::condition($scan, self::schema());
        self::assertNotNull($condition);
        self::assertSame("NOT (`v` IS (+(`c`.`v` + 1)) COLLATE `BINARY` AND `note` IS (+('it''s')) COLLATE `BINARY`)", $condition([['v', '`c`.`v` + 1'], ['note', "'it''s'"]]));
    }

    public function testOnlyAnIntegerEqualityAndPlainAssignmentsCanShareAnUpdate(): void
    {
        $schema = self::schema();
        $update = "UPDATE c SET note = 'a', v = NULL WHERE `id` = -123456789;";
        $compare = self::same('note', '?2') . ' AND ' . self::same('v', 'NULL');
        self::assertSame(["UPDATE c SET note = ?2, v = NULL WHERE (`id` = ?1) AND NOT ($compare);", -123456789], ChangedRows::update(SqlScanner::scan($update), $schema, true));
        foreach ([
            "note = 'a'", "note = 'b' WHERE id = 1234567890", "note = 'd' WHERE id = '1'", 'v = v + 1 WHERE id = 1',
            "note = CONCAT('x','y') WHERE id = 1", "note = 'c' WHERE id = 1 AND v = 2",
        ] as $tail) {
            $scan = SqlScanner::scan('UPDATE c SET ' . $tail);
            self::assertSame(ChangedRows::update($scan, $schema), ChangedRows::update($scan, $schema, true), $tail);
        }
    }

    public function testTheTranslatorSelectsTheRowsBeforeExcludingUnchangedOnes(): void
    {
        foreach (['LIMIT 1', "WHERE k = 'a' limit 1", 'ORDER  BY id', "WHERE k = 'a' ORDER\nBY id"] as $end) {
            $scan = SqlScanner::scan("UPDATE c SET v = 1 $end");
            self::assertNull(ChangedRows::update($scan, self::schema()));
            self::assertNotNull(ChangedRows::condition($scan, self::schema()));
        }
    }

    public function testOnlyATranslatedReadOfAUserVariableCanBeCompared(): void
    {
        $scan = SqlScanner::scan('UPDATE c SET v = @n, note = @My.note2');
        self::assertNull(ChangedRows::update($scan, self::schema()));
        self::assertNotNull(ChangedRows::condition($scan, self::schema()));
    }

    public function testOnlyLiteralUpsertsCanBindTheValuesOfAWholeRow(): void
    {
        $schema = new Schema(mysql_shim_test_pdo(), static fn (): array => [['uid', 'varchar', null, ''], ['body', 'blob', null, ''], ['n', 'int', '0', '']]);
        $sql = "INSERT INTO writes (uid,body,n) VALUES ('x','data',123) ON DUPLICATE KEY UPDATE Body='new',n=0";
        self::assertSame(
            'INSERT INTO writes (uid,body,n) VALUES (?1, CAST(?2 AS BLOB), 123) ON CONFLICT DO UPDATE SET body = CAST(?3 AS BLOB), n = 0'
                . ' WHERE mysql_updated_id(NULL, ' . self::same('body', 'CAST(?3 AS BLOB)') . ' AND ' . self::same('n', '0') . ')',
            ChangedRows::literalUpsert(SqlScanner::scan($sql), $schema),
        );
        foreach ([
            ['uid,body,n', 'uid,body'], ['uid,body,n', 'uid,body,n,label'], ['uid,body,n', 'body,body,n'], ['uid,body,n', 'uid,body,missing'],
            ["'data'", '42'], ["'data'", '?'], ['123', "'123'"], ['123', '1+2'], ['123', '12345678901'],
            ["'x','data',123", "'x','data',123),('a','b',3"], ['n=0', 'n=n+1'], ['n=0', 'n=VALUES(n)'],
            ['n=0', 'missing=0'], ['n=0', 'n=0,'], ['n=0', 'n='], ['n=0', 'n=0; DELETE FROM writes'],
        ] as [$before, $after]) {
            $other = str_replace($before, $after, $sql);
            self::assertNull(ChangedRows::literalUpsert(SqlScanner::scan($other), $schema), $other);
        }
    }

    public function testOnlyTranslatedLiteralDefaultsCanBeCompared(): void
    {
        $scan = SqlScanner::scan('UPDATE c SET v = default, note = DEFAULT');
        self::assertNull(ChangedRows::update($scan, self::schema()));
        self::assertNotNull(ChangedRows::condition($scan, self::schema()));
        self::assertNull(ChangedRows::condition(SqlScanner::scan('UPDATE c SET v = DEFAULT, note = UUID()'), self::schema()));
    }

    public function testConditionalValuesAndConstantSelectsAreComparable(): void
    {
        foreach ([
            'UPDATE c x SET x.v = IF(x.v != 2, 1, 2)',
            'UPDATE LOW_PRIORITY IGNORE c AS x SET x.v = CAST(x.v AS UNSIGNED)',
            'UPDATE c SET v = CASE WHEN v <> 1 THEN CAST(v AS SIGNED) ELSE 1 END',
            "UPDATE c SET v = (SELECT -1), note = (select 'abc'), k = (SELECT NULL)",
        ] as $sql) {
            self::assertNotNull(ChangedRows::condition(SqlScanner::scan($sql), self::schema()), $sql);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function matchedProvider(): iterable
    {
        yield 'a query that reads a value' => ['UPDATE c SET v = (SELECT RAND())'];
        yield 'a query with a condition' => ['UPDATE c SET v = (SELECT 1 FROM c WHERE id = 1) WHERE id = 2'];
        yield 'the time' => ['UPDATE c SET made = NOW()'];
        yield 'the time without parentheses' => ['UPDATE c SET made = CURRENT_TIMESTAMP'];
        yield 'a new value each time' => ['UPDATE c SET note = UUID()'];
        yield 'a function that is not known, after one that is' => ['UPDATE c SET v = ABS(RAND())'];
        yield 'a system variable' => ['UPDATE c SET v = @@session.sql_mode'];
        yield 'an assignment to a variable' => ['UPDATE c SET v = @n := 2'];
        yield 'a variable followed by a function' => ['UPDATE c SET v = @n + RAND()'];
        yield 'a variable that is assigned' => ['UPDATE c SET v = (@n := 1)'];
        yield 'a column that the table does not have' => ['UPDATE c SET v = other'];
        yield 'a quoted column that the table does not have' => ['UPDATE c SET v = `NOW`'];
        yield 'a generated default' => ['UPDATE c SET v = DEFAULT, made = DEFAULT'];
        yield 'an unknown default' => ['UPDATE c SET missing = DEFAULT'];
        yield 'an operator that is a word' => ['UPDATE c SET v = v DIV 2'];
        yield 'a condition that calls a function' => ['UPDATE c SET v = CASE WHEN v > 1 THEN v ELSE RAND() END'];
        yield 'pipes' => ["UPDATE c SET note = note || 'x'"];
        yield 'a function that may change' => ['UPDATE c SET v = IF(v, RAND(), 2)'];
        yield 'a name with its table that the table does not have' => ['UPDATE c SET v = c.other'];
        yield 'a word before UPDATE' => ['EXPLAIN UPDATE c SET v = 1'];
        yield 'a value that does not end, after one that does' => ['UPDATE c SET v = 1, note = (2'];
        yield 'a question mark that is not a literal, in the condition' => ['UPDATE c SET v = 1 WHERE `what?` = 1'];
        yield 'two tables' => ['UPDATE c, d SET c.v = 1'];
        yield 'a table of another database' => ['UPDATE db.c SET v = 1'];
        yield 'what SQLite reads as a comment' => ['UPDATE c SET v = v--1'];
        yield 'a comment for some versions' => ['UPDATE c SET v = 1 /*!40000 WHERE id = 1 */'];
        yield 'two statements' => ['UPDATE c SET v = 1; DELETE FROM c'];
        yield 'two statements after a condition' => ['UPDATE c SET v = 1 WHERE id = 1; DELETE FROM c'];
        yield 'a question mark that is not a literal' => ['UPDATE c SET `what?` = 1'];
        yield 'a text that does not end' => ["UPDATE c SET v = 1 WHERE k = 'a"];
        yield 'a byte that marks the literals' => ["UPDATE c SET v = 1 WHERE k = \0"];
        yield 'no value' => ['UPDATE c SET v = '];
        yield 'no assignment' => ['UPDATE c SET v'];
        yield 'a parenthesis that does not close' => ['UPDATE c SET v = (1'];
        yield 'another statement' => ['DELETE FROM c'];
        yield 'an insert that sets' => ['INSERT INTO c SET v = 1'];
    }

    #[DataProvider('matchedProvider')]
    public function testAnUpdateThatIsNotKnownToGiveTheSameTwiceIsLeftAsItIs(string $sql): void
    {
        $scan = SqlScanner::scan($sql);

        self::assertNull(ChangedRows::update($scan, self::schema()));
        self::assertNull(ChangedRows::condition($scan, self::schema()));
    }

    /** @return iterable<string, array{string, string, bool}> The type of a column, a value that it is given, and whether the rows that have it are left out. */
    public static function dateProvider(): iterable
    {
        foreach ([
            'date' => [["'2024-01-05'", 'NULL', 'null'], ["'2024-1-5'", "'20240105'", "'2024-01-05 00:00:00'", "'2024-02-30'", "'0000-00-00'", "''", '20240105', '2024-01-05', 'x', 'COALESCE(x, x)', "('2024-01-05')", "'2024-01-05' + 0", "0 + '2024-01-05'", 'CONCAT(x)']],
            'datetime' => [["'2024-01-05 10:00:00'", 'NULL'], ["'2024-01-05'", "'2024-01-05T10:00:00'", "'2024-01-05 10:00:00.5'", "'0000-00-00 00:00:00'", 'x', 'TRIM(x)']],
            'timestamp' => [["'2024-01-05 10:00:00'"], ["'2024-01-05'", 'x']],
            'time' => [["'00:00:00'", "'10:00:00'", "'19:59:59'", "'23:00:00'", 'NULL'], ["'10:00'", "'24:00:00'", "'10:60:00'", "'10:00:60'", "'10:00:00.5'", "'110:00:00'", "'-10:00:00'", '100000', 'x']],
            'year' => [['2024', "'2024'", '1901', '2099', 'NULL'], ['24', "'24'", '1900', '1899', '2100', '20240', '12024', '0', '-2024', '2024.0', 'x']],
            // Any other type.
            'int' => [['24', 'x', "'10:00'"], []],
        ] as $type => [$compared, $counted]) {
            foreach ([...$compared, ...$counted] as $i => $value) {
                yield "$type given $value" => [$type, $value, $i < count($compared)];
            }
        }
    }

    /** The translator supplies converted values. The direct path can only compare values already in their stored form. */
    #[DataProvider('dateProvider')]
    public function testADateIsComparedWithAValueInTheFormOfItsType(string $type, string $value, bool $isCompared): void
    {
        // The name of a column has no case.
        $scan = SqlScanner::scan("UPDATE d SET n = 1, X = $value");
        self::assertSame($isCompared, ChangedRows::update($scan, self::dates($type)) !== null);
        self::assertNotNull(ChangedRows::condition($scan, self::dates($type)));
    }

    /** With the mode that takes a date of zeros, that is a form too. No other one with zeros. */
    public function testADateOfZerosIsComparedWhenTheModeTakesIt(): void
    {
        foreach ([
            ['date', '0000-00-00', true], ['date', '0000-00-00 00:00:00', false], ['date', '2024-00-05', false],
            ['datetime', '0000-00-00 00:00:00', true], ['timestamp', '0000-00-00 00:00:00', true], ['datetime', '0000-00-00', false],
        ] as [$type, $text, $isCompared]) {
            $schema = self::dates($type);
            self::assertNull(ChangedRows::update(SqlScanner::scan("UPDATE d SET x = '$text'"), $schema));
            $schema->zeroInDate = true;
            self::assertSame($isCompared, ChangedRows::update(SqlScanner::scan("UPDATE d SET x = '$text'"), $schema) !== null, "$type $text");
        }
    }

    public function testAColumnOfATableThatIsNotKnownIsNotAValue(): void
    {
        self::assertNull(ChangedRows::update(SqlScanner::scan('UPDATE d SET v = v + 1'), self::schema()));
        self::assertSame('UPDATE d SET v = 1 WHERE NOT (`v` IS (+(1)) COLLATE `BINARY`)', ChangedRows::update(SqlScanner::scan('UPDATE d SET v = 1'), self::schema()));
    }

    /**
     * The list, the AUTO_INCREMENT column, the assignments as the translator gives them, and the two things that the
     * condition tells: the id that the row is left with, and whether it stays as it was.
     *
     * @return iterable<string, array{string, string|null, list<array{string, string}>, string, string}>
     */
    public static function upsertProvider(): iterable
    {
        yield 'the value of the row' => ['v = VALUES(v)', 'id', [['v', '`excluded`.`v`']], '`id`', self::same('v', '`excluded`.`v`')];
        yield 'what comes after the statement' => ['v = v + 1 ; ', 'id', [['v', '`v` + 1']], '`id`', self::same('v', '`v` + 1')];
        yield 'the id is given a value' => ["id = id + 100, note = 'x'", 'id', [['id', '`id` + 100'], ['note', "'x'"]], '(`id` + 100)', self::same('id', '`id` + 100') . ' AND ' . self::same('note', "'x'")];
        yield 'the id is given a value that is not known' => ['v = 2, ID = id + RAND()', 'id', [['v', '2'], ['ID', '`id` + RAND()']], 'NULL', '0'];
        yield 'the id is the one that the function keeps' => ['v = 2, `id` = last_insert_id( `id` )', 'id', [['v', '2'], ['id', 'mysql_give_insert_id(`id`)']], 'NULL', self::same('v', '2')];
        yield 'the id is kept before another value' => ['ID = LAST_INSERT_ID(ID), v = 2', 'id', [['ID', 'mysql_give_insert_id(`ID`)'], ['v', '2']], 'NULL', self::same('v', '2')];
        yield 'only the id that the function keeps' => ['id = LAST_INSERT_ID(id)', 'id', [['id', 'mysql_give_insert_id(`id`)']], 'NULL', '1'];
        yield 'the function keeps another value' => ['id = LAST_INSERT_ID(v)', 'id', [['id', 'mysql_give_insert_id(`v`)']], 'NULL', '0'];
        yield 'the function gives the id to another column' => ['v = LAST_INSERT_ID(id)', 'id', [['v', 'mysql_give_insert_id(`id`)']], '`id`', '0'];
        yield 'the function keeps a column that is not the id' => ['v = LAST_INSERT_ID(v)', 'id', [['v', 'mysql_give_insert_id(`v`)']], '`id`', '0'];
        yield 'the function is a part of the value' => ['id = LAST_INSERT_ID(id) + 1, v = 1', 'id', [['id', 'mysql_give_insert_id(`id`) + 1'], ['v', '1']], 'NULL', '0'];
        yield 'the function is the end of the value' => ['id = 1 + LAST_INSERT_ID(id), v = 1', 'id', [['id', '1 + mysql_give_insert_id(`id`)'], ['v', '1']], 'NULL', '0'];
        yield 'a column with its table as a value' => ['v = c.v', 'id', [['v', '`c`.`v`']], '`id`', self::same('v', '`c`.`v`')];
        yield 'a value that may not be the same twice, and one that is' => ['v = (SELECT MAX(v) FROM c), note = note', 'id', [['v', '(SELECT MAX(`v`) FROM `c`)'], ['note', '`note`']], '`id`', '0'];
        yield 'a table without an id' => ['v = 1', null, [['v', '1']], 'NULL', self::same('v', '1')];
        yield 'a date, which an upsert always writes' => ["made = made, day = '2024-1-5'", 'id', [['made', '`made`'], ['day', "'2024-01-05'"]], '`id`', self::same('made', '`made`') . ' AND ' . self::same('day', "'2024-01-05'")];
        // What cannot be read is not known.
        yield 'a comment for some versions' => ['v = 1 /*!40000 + 1 */', 'id', [['v', '1 + 1']], '`id`', '0'];
        yield 'a comment that has another assignment' => ['v = 1 /*!40000 , id = 5 */', 'id', [['v', '1'], ['id', '5']], '(5)', '0'];
        yield 'a comment that is for another version' => ['v = 1 /*!99999 , id = 5 */', 'id', [['v', '1']], '`id`', '0'];
        yield 'a list that cannot be read' => ['v = (1', 'id', [['v', '1']], '`id`', '0'];
        yield 'two statements' => ['v = 1; DELETE FROM c', 'id', [['v', '1']], '`id`', '0'];
        yield 'a question mark that is not a literal' => ['`what?` = 1', 'id', [['what?', '1']], '`id`', '0'];
        yield 'the id in a list that cannot be read' => ['id = id /*!40000 + 1 */', 'id', [['id', '`id` + 1']], 'NULL', '0'];
    }

    /** @param list<array{string, string}> $assigned */
    #[DataProvider('upsertProvider')]
    public function testAnUpsertTellsWhichRowsItUpdatesAndWhetherTheyChange(string $list, ?string $generated, array $assigned, string $id, string $same): void
    {
        $columns = self::schema()->columns('c');
        // Words in lower case, with comments between them, and a literal that looks like them.
        foreach (["INSERT INTO c (k, v) VALUES ('it''s', 1) ON DUPLICATE KEY UPDATE ", "insert into c (k)\nvalues ('ON DUPLICATE KEY UPDATE v = 1') on /* a */ duplicate\nkey  update "] as $insert) {
            self::assertSame("mysql_updated_id($id, $same)", ChangedRows::upsert(SqlScanner::scan($insert . $list), $columns, $generated)($assigned));
        }
    }
}
