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
        ['made', 'datetime', null, ''], ['day', 'date', null, ''], ['año', 'int', '0', ''],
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

    /** How the translator is asked whether a column already has a value. */
    private static function same(string $column, string $value): string
    {
        // A number or a text is never NULL, so it is asked in a shorter way.
        if (preg_match('~^(?:-?[\d.]+|\'(?:[^\'\\\\]|\\\\.|\'\')*\')$~Ds', $value) === 1) {
            return "`$column` IS NOT NULL AND `$column` = ($value) COLLATE `BINARY`";
        }

        return "COALESCE(`$column` = (+($value)) COLLATE `BINARY`, `$column` IS NULL AND (+($value)) COLLATE `BINARY` IS NULL)";
    }

    /** @return iterable<string, array{string, string, string}> The statement, and what SQLite and the translator get. */
    public static function updateProvider(): iterable
    {
        yield 'a number' => [
            "UPDATE c SET v = 1 WHERE k = 'a'",
            "UPDATE c SET v = 1 WHERE (k = 'a') AND NOT (`v` IS (+(1)) COLLATE `BINARY`)",
            "UPDATE c SET v = 1 WHERE (k = 'a') AND NOT (" . self::same('v', '1') . ')',
        ];
        yield 'a value that starts as a number, and a number with a sign and decimals' => [
            'UPDATE c SET v = 2 * v, amount = -1.5',
            'UPDATE c SET v = 2 * v, amount = -1.5 WHERE NOT (`v` IS (+(2 * v)) COLLATE `BINARY` AND `amount` IS (+(-1.5)) COLLATE `BINARY`)',
            'UPDATE c SET v = 2 * v, amount = -1.5 WHERE NOT (COALESCE(`v` = (+(2 * v)) COLLATE `BINARY`, `v` IS NULL AND (+(2 * v)) COLLATE `BINARY` IS NULL)'
                . ' AND `amount` IS NOT NULL AND `amount` = (-1.5) COLLATE `BINARY`)',
        ];
        yield 'no condition, a name with its table, and what comes after the statement' => [
            "UPDATE `c` SET `c`.`v` = v + 1,\n note = NULL ;\n",
            "UPDATE `c` SET `c`.`v` = v + 1,\n note = NULL  WHERE NOT (`v` IS (+(v + 1)) COLLATE `BINARY` AND `note` IS (+(NULL)) COLLATE `BINARY`);\n",
            "UPDATE `c` SET `c`.`v` = v + 1,\n note = NULL  WHERE NOT (" . self::same('v', 'v + 1') . ' AND ' . self::same('note', 'NULL') . ");\n",
        ];
        yield 'a text with quotes, and one in double quotes' => [
            'UPDATE c SET note = \'it\\\'s a \\\\ "x"\' WHERE k = "a" OR id = 2',
            'UPDATE c SET note = \'it\'\'s a \\ "x"\' WHERE (k = \'a\' OR id = 2) AND NOT (`note` IS (+(\'it\'\'s a \\ "x"\')) COLLATE `BINARY`)',
            'UPDATE c SET note = \'it\'\'s a \\\\ "x"\' WHERE (k = \'a\' OR id = 2) AND NOT (' . self::same('note', '\'it\'\'s a \\\\ "x"\'') . ')',
        ];
        yield 'functions that give the same twice' => [
            "update c set note = CONCAT(UPPER(note), ' ', trim(k)), v = GREATEST(0, ABS(v) - 1), k = LOWER(COALESCE(IFNULL(NULLIF(k, ''), note), LEAST(k, note), ROUND(v, 2))) where id = 2",
            "update c set note = CONCAT(UPPER(note), ' ', trim(k)), v = GREATEST(0, ABS(v) - 1), k = LOWER(COALESCE(IFNULL(NULLIF(k, ''), note), LEAST(k, note), ROUND(v, 2))) WHERE (id = 2) AND NOT ("
                . "`note` IS (+(CONCAT(UPPER(note), ' ', trim(k)))) COLLATE `BINARY` AND `v` IS (+(GREATEST(0, ABS(v) - 1))) COLLATE `BINARY`"
                . " AND `k` IS (+(LOWER(COALESCE(IFNULL(NULLIF(k, ''), note), LEAST(k, note), ROUND(v, 2))))) COLLATE `BINARY`)",
            "update c set note = CONCAT(UPPER(note), ' ', trim(k)), v = GREATEST(0, ABS(v) - 1), k = LOWER(COALESCE(IFNULL(NULLIF(k, ''), note), LEAST(k, note), ROUND(v, 2))) WHERE (id = 2) AND NOT ("
                . self::same('note', "CONCAT(UPPER(note), ' ', trim(k))") . ' AND ' . self::same('v', 'GREATEST(0, ABS(v) - 1)')
                . ' AND ' . self::same('k', "LOWER(COALESCE(IFNULL(NULLIF(k, ''), note), LEAST(k, note), ROUND(v, 2)))") . ')',
        ];
        yield 'numbers, signs and words that are values' => [
            'UPDATE c SET v = -V % 2 * 1e3 / .5, `año` = año + 0x1F, note = True, k = false',
            'UPDATE c SET v = -V % 2 * 1e3 / .5, `año` = año + 0x1F, note = True, k = false WHERE NOT (`v` IS (+(-V % 2 * 1e3 / .5)) COLLATE `BINARY` AND `año` IS (+(año + 0x1F)) COLLATE `BINARY`'
                . ' AND `note` IS (+(True)) COLLATE `BINARY` AND `k` IS (+(false)) COLLATE `BINARY`)',
            'UPDATE c SET v = -V % 2 * 1e3 / .5, `año` = año + 0x1F, note = True, k = false WHERE NOT (' . self::same('v', '-V % 2 * 1e3 / .5') . ' AND ' . self::same('año', 'año + 0x1F')
                . ' AND ' . self::same('note', 'True') . ' AND ' . self::same('k', 'false') . ')',
        ];
        yield 'a column twice, and spaces around the values' => [
            'UPDATE c SET v =  1 , v = (2) ',
            'UPDATE c SET v =  1 , v = (2) WHERE NOT (`v` IS (+(1)) COLLATE `BINARY` AND `v` IS (+((2))) COLLATE `BINARY`) ',
            'UPDATE c SET v =  1 , v = (2) WHERE NOT (' . self::same('v', '1') . ' AND ' . self::same('v', '(2)') . ') ',
        ];
        yield 'columns with their table as a value' => [
            'UPDATE c SET v = c.v, note = CONCAT(`c` . `k`, c.note)',
            'UPDATE c SET v = c.v, note = CONCAT(`c` . `k`, c.note) WHERE NOT (`v` IS (+(c.v)) COLLATE `BINARY` AND `note` IS (+(CONCAT(`c` . `k`, c.note))) COLLATE `BINARY`)',
            'UPDATE c SET v = c.v, note = CONCAT(`c` . `k`, c.note) WHERE NOT (' . self::same('v', 'c.v') . ' AND ' . self::same('note', 'CONCAT(`c` . `k`, c.note)') . ')',
        ];
        yield 'a column in quotes as a value, and a comment for some versions in the condition' => [
            'UPDATE c SET v = `V` + 1 WHERE id = 1 /*!40000 OR id = 2 */',
            'UPDATE c SET v = `V` + 1 WHERE (id = 1 /*!40000 OR id = 2 */) AND NOT (`v` IS (+(`V` + 1)) COLLATE `BINARY`)',
            'UPDATE c SET v = `V` + 1 WHERE (id = 1 /*!40000 OR id = 2 */) AND NOT (' . self::same('v', '`V` + 1') . ')',
        ];
    }

    #[DataProvider('updateProvider')]
    public function testAnUpdateLeavesAloneTheRowsThatAlreadyHaveItsValues(string $sql, string $sqlite, string $mysql): void
    {
        $scan = SqlScanner::scan($sql);

        self::assertSame($sqlite, ChangedRows::update($scan, self::schema(), true));
        self::assertSame($mysql, ChangedRows::update($scan, self::schema(), false));
        // What it gives to the translator is read as it was written.
        self::assertSame($scan->literals, array_slice(SqlScanner::scan($mysql)->literals, 0, count($scan->literals)));
    }

    /** @return iterable<string, array{string}> */
    public static function matchedProvider(): iterable
    {
        yield 'a query' => ['UPDATE c SET v = (SELECT 1)'];
        yield 'a query with a condition' => ['UPDATE c SET v = (SELECT 1 FROM c WHERE id = 1) WHERE id = 2'];
        yield 'the time' => ['UPDATE c SET made = NOW()'];
        yield 'the time without parentheses' => ['UPDATE c SET made = CURRENT_TIMESTAMP'];
        yield 'a new value each time' => ['UPDATE c SET note = UUID()'];
        yield 'a function that is not known, after one that is' => ['UPDATE c SET v = ABS(RAND())'];
        yield 'a variable' => ['UPDATE c SET v = @n'];
        yield 'a variable that is assigned' => ['UPDATE c SET v = (@n := 1)'];
        yield 'a column that the table does not have' => ['UPDATE c SET v = other'];
        yield 'a quoted column that the table does not have' => ['UPDATE c SET v = `NOW`'];
        yield 'the default' => ['UPDATE c SET v = DEFAULT'];
        yield 'an operator that is a word' => ['UPDATE c SET v = v DIV 2'];
        yield 'a comparison' => ['UPDATE c SET v = v > 1'];
        yield 'pipes' => ["UPDATE c SET note = note || 'x'"];
        yield 'a function that is not in the list' => ['UPDATE c SET v = IF(v, 1, 2)'];
        yield 'a name with its table that the table does not have' => ['UPDATE c SET v = c.other'];
        yield 'a limit' => ['UPDATE c SET v = 1 LIMIT 1'];
        yield 'a limit after a condition' => ["UPDATE c SET v = 1 WHERE k = 'a' limit 1"];
        yield 'an order' => ['UPDATE c SET v = 1 ORDER  BY id'];
        yield 'an order after a condition' => ["UPDATE c SET v = 1 WHERE k = 'a' ORDER\nBY id"];
        yield 'a word before UPDATE' => ['EXPLAIN UPDATE c SET v = 1'];
        yield 'a value that does not end, after one that does' => ['UPDATE c SET v = 1, note = (2'];
        yield 'a question mark that is not a literal, in the condition' => ['UPDATE c SET v = 1 WHERE `what?` = 1'];
        yield 'an alias' => ['UPDATE c x SET x.v = 1'];
        yield 'two tables' => ['UPDATE c, d SET c.v = 1'];
        yield 'a word after UPDATE' => ['UPDATE IGNORE c SET v = 1'];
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

        self::assertNull(ChangedRows::update($scan, self::schema(), true));
        self::assertNull(ChangedRows::update($scan, self::schema(), false));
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

    /** What is stored in a date is not always what is written, so only a value that is already in its form is compared. */
    #[DataProvider('dateProvider')]
    public function testADateIsComparedWithAValueInTheFormOfItsType(string $type, string $value, bool $isCompared): void
    {
        // The name of a column has no case.
        $scan = SqlScanner::scan("UPDATE d SET n = 1, X = $value");
        foreach ([true, false] as $forSqlite) {
            self::assertSame($isCompared, ChangedRows::update($scan, self::dates($type), $forSqlite) !== null);
        }
    }

    /** With the mode that takes a date of zeros, that is a form too. No other one with zeros. */
    public function testADateOfZerosIsComparedWhenTheModeTakesIt(): void
    {
        foreach ([
            ['date', '0000-00-00', true], ['date', '0000-00-00 00:00:00', false], ['date', '2024-00-05', false],
            ['datetime', '0000-00-00 00:00:00', true], ['timestamp', '0000-00-00 00:00:00', true], ['datetime', '0000-00-00', false],
        ] as [$type, $text, $isCompared]) {
            $schema = self::dates($type);
            self::assertNull(ChangedRows::update(SqlScanner::scan("UPDATE d SET x = '$text'"), $schema, false));
            $schema->zeroInDate = true;
            self::assertSame($isCompared, ChangedRows::update(SqlScanner::scan("UPDATE d SET x = '$text'"), $schema, false) !== null, "$type $text");
        }
    }

    public function testAColumnOfATableThatIsNotKnownIsNotAValue(): void
    {
        self::assertNull(ChangedRows::update(SqlScanner::scan('UPDATE d SET v = v + 1'), self::schema(), true));
        self::assertSame('UPDATE d SET v = 1 WHERE NOT (`v` IS (+(1)) COLLATE `BINARY`)', ChangedRows::update(SqlScanner::scan('UPDATE d SET v = 1'), self::schema(), true));
    }

    /** @return iterable<string, array{string, string|null, string|null}> The statement, the id column, and what the translator gets. */
    public static function upsertProvider(): iterable
    {
        $insert = "INSERT INTO c (k, v) VALUES ('it''s', 1) ON DUPLICATE KEY UPDATE ";
        yield 'the value of the row' => [
            $insert . 'v = VALUES(v)', 'id',
            $insert . '`v` = CASE WHEN mysql_updated_id(`id`, ' . self::same('v', 'VALUES(v)') . ') THEN VALUES(v) END',
        ];
        yield 'what comes after the statement, and words in lower case with comments' => [
            "insert into c (k)\nvalues ('a') on /* a */ duplicate\nkey  update v = v + 1 ; ", 'id',
            "insert into c (k)\nvalues ('a') on   duplicate\nkey  update `v` = CASE WHEN mysql_updated_id(`id`, " . self::same('v', 'v + 1') . ') THEN v + 1 END; ',
        ];
        yield 'the id is given a value' => [
            $insert . 'id = id + 100, note = \'x\'', 'id',
            $insert . '`id` = id + 100, `note` = CASE WHEN mysql_updated_id((id + 100), ' . self::same('id', 'id + 100') . ' AND ' . self::same('note', "'x'") . ") THEN 'x' END",
        ];
        yield 'the id is given a value that is not known' => [
            $insert . 'v = 2, ID = id + RAND()', 'id',
            $insert . '`v` = 2, `ID` = CASE WHEN mysql_updated_id(NULL, 0) THEN id + RAND() END',
        ];
        yield 'the id is the one that the function keeps' => [
            $insert . 'v = 2, `id` = last_insert_id( `id` )', 'id',
            $insert . '`v` = 2, `id` = CASE WHEN mysql_updated_id(NULL, ' . self::same('v', '2') . ') THEN last_insert_id( `id` ) END',
        ];
        yield 'the function keeps another value' => [
            $insert . 'id = LAST_INSERT_ID(v)', 'id',
            $insert . '`id` = CASE WHEN mysql_updated_id(NULL, 0) THEN LAST_INSERT_ID(v) END',
        ];
        yield 'the function gives the id to another column' => [
            $insert . 'v = LAST_INSERT_ID(id)', 'id',
            $insert . '`v` = CASE WHEN mysql_updated_id(`id`, 0) THEN LAST_INSERT_ID(id) END',
        ];
        yield 'the function is a part of the value' => [
            $insert . 'id = LAST_INSERT_ID(id) + 1, v = 1', 'id',
            $insert . '`id` = LAST_INSERT_ID(id) + 1, `v` = CASE WHEN mysql_updated_id(NULL, 0) THEN 1 END',
        ];
        yield 'the function is the end of the value' => [
            $insert . 'id = 1 + LAST_INSERT_ID(id), v = 1', 'id',
            $insert . '`id` = 1 + LAST_INSERT_ID(id), `v` = CASE WHEN mysql_updated_id(NULL, 0) THEN 1 END',
        ];
        yield 'only the id that the function keeps' => [
            $insert . 'id = LAST_INSERT_ID(id)', 'id',
            $insert . '`id` = CASE WHEN mysql_updated_id(NULL, 1) THEN LAST_INSERT_ID(id) END',
        ];
        yield 'a column with its table as a value' => [
            $insert . 'v = c.v', 'id',
            $insert . '`v` = CASE WHEN mysql_updated_id(`id`, ' . self::same('v', 'c.v') . ') THEN c.v END',
        ];
        yield 'a value that may not be the same twice' => [
            $insert . 'v = (SELECT MAX(v) FROM c), note = note', 'id',
            $insert . '`v` = (SELECT MAX(v) FROM c), `note` = CASE WHEN mysql_updated_id(`id`, 0) THEN note END',
        ];
        yield 'a table without an id' => [
            $insert . 'v = 1', null,
            $insert . '`v` = CASE WHEN mysql_updated_id(NULL, ' . self::same('v', '1') . ') THEN 1 END',
        ];
        yield 'a date goes without the call, which the last of the other values has' => [
            $insert . "v = 1, note = 'n', MADE = '2024-01-05 10:00:00', day = '2024-01-05'", 'id',
            $insert . '`v` = 1, `note` = CASE WHEN mysql_updated_id(`id`, ' . self::same('v', '1') . ' AND ' . self::same('note', "'n'") . ' AND ' . self::same('MADE', "'2024-01-05 10:00:00'")
                . ' AND ' . self::same('day', "'2024-01-05'") . ") THEN 'n' END, `MADE` = '2024-01-05 10:00:00', `day` = '2024-01-05'",
        ];
        yield 'only dates: a column that is not one carries the call' => [
            $insert . 'made = NOW()', 'id',
            $insert . '`id` = CASE WHEN mysql_updated_id(`id`, 0) THEN `id` END, `made` = NOW()',
        ];
        yield 'a comment for some versions' => [$insert . 'v = 1 /*!40000 + 1 */', 'id', null];
        yield 'a list that cannot be read' => [$insert . 'v = (1', 'id', null];
        yield 'two statements' => [$insert . 'v = 1; DELETE FROM c', 'id', null];
        yield 'no upsert' => ["INSERT INTO c (k) VALUES ('ON DUPLICATE KEY UPDATE v = 1')", 'id', null];
        yield 'a question mark that is not a literal' => [$insert . '`what?` = 1', 'id', null];
    }

    #[DataProvider('upsertProvider')]
    public function testAnUpsertTellsWhichRowsItUpdatesAndWhetherTheyChange(string $sql, ?string $generated, ?string $expected): void
    {
        $columns = self::schema()->columns('c');
        if ($generated === null) {
            unset($columns['id']);
        }

        self::assertSame($expected, ChangedRows::upsert(SqlScanner::scan($sql), $columns, $generated));
    }

    public function testAnUpsertOfATableThatOnlyHasDatesHasNoPlaceForTheCall(): void
    {
        $dates = ['day' => ['type' => 'date'], 'made' => ['type' => 'timestamp'], 'hour' => ['type' => 'time'], 'year' => ['type' => 'year'], 'at' => ['type' => 'datetime']];
        $scan = SqlScanner::scan("INSERT INTO d (day) VALUES ('2024-01-05') ON DUPLICATE KEY UPDATE made = '2024-01-05 10:00:00', hour = '10:00:00', year = 2024, at = made, day = day");

        self::assertNull(ChangedRows::upsert($scan, $dates, null));
        // With one more column that is not a date, that one carries it.
        self::assertStringContainsString(
            'UPDATE `n` = CASE WHEN mysql_updated_id(NULL, ' . self::same('made', "'2024-01-05 10:00:00'") . ' AND ' . self::same('hour', "'10:00:00'") . ' AND ' . self::same('year', '2024')
                . ' AND ' . self::same('at', 'made') . ' AND ' . self::same('day', 'day') . ') THEN `n` END, `made` = ',
            (string) ChangedRows::upsert($scan, $dates + ['n' => ['type' => 'int']], null),
        );
        // A table that is not known: the first value is not known to be a date.
        self::assertStringContainsString('`day` = CASE WHEN mysql_updated_id(NULL, 0) THEN day END', (string) ChangedRows::upsert($scan, [], null));
    }
}
