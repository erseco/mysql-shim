<?php

declare(strict_types=1);

namespace MysqlSqliteBridge\Tests;

use MysqlSqliteBridge\ColumnLimits;
use MysqlSqliteBridge\Engine;
use MysqlSqliteBridge\QueryException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What MySQL 8.4 and MariaDB 11.8 answered to these statements is in tests/differential/cases/limits.php.
 */
final class ColumnLimitsTest extends TestCase
{
    private const TOO_LONG = [1406, '22001'];

    /** @return iterable<string, array{bool}> */
    public static function bothPaths(): iterable
    {
        yield 'direct' => [true];
        yield 'translated' => [false];
    }

    /** @param array<string, mixed> $options */
    private static function engine(bool $passthrough, array $options = [], string $path = ':memory:'): Engine
    {
        return Engine::open($path, ['translator' => MYSQL_SHIM_TRANSLATOR, 'passthrough' => $passthrough] + $options);
    }

    /**
     * A table with a column of each kind that has a length.
     *
     * @param array<string, mixed> $options
     */
    private static function withTexts(bool $passthrough, array $options = []): Engine
    {
        $engine = self::engine($passthrough, $options);
        $engine->query("CREATE TABLE t (id INT PRIMARY KEY, name VARCHAR(5) NOT NULL DEFAULT 'x', c CHAR(3), vb VARBINARY(4), b BINARY(2), n INT, body TEXT, KEY name_ix (name))");

        return $engine;
    }

    /** @return list<list<mixed>> */
    private static function rows(Engine $engine, string $sql): array
    {
        return $engine->query($sql)->rows;
    }

    /** @param array{int, string} $error */
    private static function assertRefused(Engine $engine, string $sql, array $error, string $message): void
    {
        try {
            $engine->query($sql);
            self::fail('Not refused: ' . $sql);
        } catch (QueryException $e) {
            self::assertSame([...$error, $message], [$e->errno, $e->sqlState, $e->getMessage()], $sql);
        }
    }

    #[DataProvider('bothPaths')]
    public function testATextFitsUpToTheLengthOfItsColumn(bool $passthrough): void
    {
        $engine = self::withTexts($passthrough);

        // Characters for a text, whatever bytes they take, and bytes for a BINARY.
        $engine->query("INSERT INTO t (id, name, c, vb, b) VALUES (1, 'abcde', 'abc', 'abcd', 'ab'), (2, 'ñañáñ', 'ñññ', 'ññ', 'ñ'), (3, '😀😀😀😀😀', '😀😀😀', '😀', NULL)");
        $engine->query('INSERT INTO t (id, name) VALUES (4, 12345)');
        self::assertRefused($engine, "INSERT INTO t (id, name) VALUES (5, 'abcdef')", self::TOO_LONG, "Data too long for column 'name'");
        self::assertRefused($engine, "INSERT INTO t (id, name) VALUES (5, 'ñañáñ1')", self::TOO_LONG, "Data too long for column 'name'");
        self::assertRefused($engine, 'INSERT INTO t (id, name) VALUES (5, 123456)', self::TOO_LONG, "Data too long for column 'name'");
        self::assertRefused($engine, "INSERT INTO t (id, c) VALUES (5, 'abcd')", self::TOO_LONG, "Data too long for column 'c'");
        self::assertRefused($engine, "INSERT INTO t (id, vb) VALUES (5, 'abcde')", self::TOO_LONG, "Data too long for column 'vb'");
        self::assertRefused($engine, "INSERT INTO t (id, vb) VALUES (5, 'ñññ')", self::TOO_LONG, "Data too long for column 'vb'");
        self::assertRefused($engine, "INSERT INTO t (id, b) VALUES (5, 'ññ')", self::TOO_LONG, "Data too long for column 'b'");
        // The first column of the row that does not fit.
        self::assertRefused($engine, "INSERT INTO t (id, b, c, name) VALUES (5, 'abc', 'abcd', 'abcdef')", self::TOO_LONG, "Data too long for column 'name'");

        self::assertSame(
            [[1, 'abcde', 'abc', '61626364', '6162'], [2, 'ñañáñ', 'ñññ', 'C3B1C3B1', 'C3B1'], [3, '😀😀😀😀😀', '😀😀😀', 'F09F9880', null], [4, '12345', null, null, null]],
            self::rows($engine, 'SELECT id, name, c, HEX(vb), HEX(b) FROM t ORDER BY id'),
        );
    }

    #[DataProvider('bothPaths')]
    public function testAStatementThatIsRefusedWritesNoRowAndKeepsTheTransaction(bool $passthrough): void
    {
        $engine = self::withTexts($passthrough);
        $engine->query('START TRANSACTION');
        $engine->query("INSERT INTO t (id, name) VALUES (1, 'mine')");

        self::assertRefused($engine, "INSERT INTO t (id, name) VALUES (2, 'ok'), (3, 'abcdef'), (4, 'ok2')", self::TOO_LONG, "Data too long for column 'name'");
        self::assertTrue($engine->inTransaction());
        self::assertRefused($engine, "UPDATE t SET name = 'abcdef'", self::TOO_LONG, "Data too long for column 'name'");
        self::assertRefused($engine, "UPDATE t SET name = CONCAT(name, 'xx') WHERE id = 1", self::TOO_LONG, "Data too long for column 'name'");
        self::assertRefused($engine, "UPDATE t SET n = 1, vb = 'abcde' WHERE id = 1", self::TOO_LONG, "Data too long for column 'vb'");
        self::assertRefused($engine, "INSERT INTO t (id, name) SELECT id + 10, CONCAT(name, 'xx') FROM t", self::TOO_LONG, "Data too long for column 'name'");
        self::assertRefused($engine, "REPLACE INTO t (id, name) VALUES (1, 'abcdef')", self::TOO_LONG, "Data too long for column 'name'");
        self::assertRefused($engine, "INSERT INTO t (id, name) VALUES (1, 'ok') ON DUPLICATE KEY UPDATE name = 'abcdef'", self::TOO_LONG, "Data too long for column 'name'");
        self::assertTrue($engine->inTransaction());
        // What fits is written, also by the statements that change another column.
        self::assertSame(1, $engine->query("UPDATE t SET n = 7, name = CONCAT(name, 'x') WHERE id = 1")->affectedRows);
        $engine->query('COMMIT');

        self::assertSame([[1, 'minex', 7]], self::rows($engine, 'SELECT id, name, n FROM t'));
    }

    #[DataProvider('bothPaths')]
    public function testSpacesAfterTheLengthAreCutAndNothingElse(bool $passthrough): void
    {
        $engine = self::withTexts($passthrough);

        self::assertSame(1, $engine->query("INSERT INTO t (id, name, c) VALUES (1, 'abcde   ', 'abc   ')")->affectedRows);
        self::assertSame(2, $engine->query("INSERT INTO t (id, name) VALUES (2, 'ab      '), (3, 'ñañáñ ')")->affectedRows);
        self::assertSame(1, $engine->query("UPDATE t SET name = CONCAT(name, '  ') WHERE id = 3")->affectedRows);
        // The spaces of a BINARY are bytes, and a text that is too long without its spaces is refused whole.
        self::assertRefused($engine, "INSERT INTO t (id, vb) VALUES (4, 'abcd ')", self::TOO_LONG, "Data too long for column 'vb'");
        self::assertRefused($engine, "INSERT INTO t (id, name) VALUES (4, 'abcdef  ')", self::TOO_LONG, "Data too long for column 'name'");
        self::assertRefused($engine, "INSERT INTO t (id, name) VALUES (4, 'abcde  '), (5, 'abcdef')", self::TOO_LONG, "Data too long for column 'name'");

        self::assertSame([[1, '[abcde]', '[abc]'], [2, '[ab   ]', null], [3, '[ñañáñ]', null]], self::rows($engine, "SELECT id, CONCAT('[', name, ']'), CONCAT('[', c, ']') FROM t ORDER BY id"));
        self::assertNull(ColumnLimits::$forgiven);
    }

    #[DataProvider('bothPaths')]
    public function testIgnoreCutsWhatDoesNotFit(bool $passthrough): void
    {
        $engine = self::withTexts($passthrough);

        self::assertSame(1, $engine->query("INSERT IGNORE INTO t (id, name, vb) VALUES (1, 'abcdefgh', 'ñññ')")->affectedRows);
        self::assertSame(1, $engine->query("insert ignore into t (id, name) values (2, 'ñandúes')")->affectedRows);
        self::assertSame(1, $engine->query("UPDATE IGNORE t SET c = 'abcdef' WHERE id = 2")->affectedRows);
        self::assertSame(1, $engine->query("UPDATE LOW_PRIORITY IGNORE t SET b = 'abcdef' WHERE id = 2")->affectedRows);
        // Without the word, the same statements are refused.
        self::assertRefused($engine, "INSERT INTO t (id, name) VALUES (3, 'abcdefgh')", self::TOO_LONG, "Data too long for column 'name'");
        self::assertRefused($engine, "UPDATE t SET c = 'abcdef' WHERE id = 1", self::TOO_LONG, "Data too long for column 'c'");

        self::assertSame([[1, 'abcde', null, 'C3B1C3B1', null], [2, 'ñandú', 'abc', null, '6162']], self::rows($engine, 'SELECT id, name, c, HEX(vb), HEX(b) FROM t ORDER BY id'));
        self::assertNull(ColumnLimits::$forgiven);
    }

    #[DataProvider('bothPaths')]
    public function testAStatementThatIsRunAgainCountsItsRowsOnce(bool $passthrough): void
    {
        $engine = self::engine($passthrough);
        $engine->query('CREATE TABLE t (id INT AUTO_INCREMENT PRIMARY KEY, code VARCHAR(3) NOT NULL, hits INT NOT NULL DEFAULT 0, UNIQUE KEY code_ux (code))');
        $engine->query("INSERT INTO t (code) VALUES ('a')");

        // The first row updates the one that is there before the column refuses the second one.
        $translated = $engine->stats()['translated'];
        $result = $engine->query("INSERT INTO t (code) VALUES ('a'), ('b    ') ON DUPLICATE KEY UPDATE hits = hits + 1");
        self::assertSame($translated + 1, $engine->stats()['translated']);

        // As for the same statement when it is not run again: MySQL counts 3, and gives the row the id 2.
        self::assertSame([2, 3], [$result->affectedRows, $result->insertId]);
        self::assertSame([[1, 'a', 1], [3, 'b  ', 0]], self::rows($engine, 'SELECT id, code, hits FROM t ORDER BY id'));
    }

    #[DataProvider('bothPaths')]
    public function testWhenTheModeIsNotStrictATextIsCut(bool $passthrough): void
    {
        $engine = self::withTexts($passthrough, ['sql_mode' => 'NO_ENGINE_SUBSTITUTION']);

        $engine->query("INSERT INTO t (id, name, c, vb, b, n) VALUES (1, 'abcdefgh', 'abcd  ', 'ñññ', 'abc', 300), (2, 'ñandúes', NULL, NULL, NULL, NULL)");
        $engine->query('INSERT INTO t (id, name) VALUES (3, 123456789)');
        $engine->query("INSERT INTO t (id, name) SELECT id + 10, CONCAT('x', name, 'yyyyyy') FROM t WHERE id = 1");
        $engine->query("UPDATE t SET name = CONCAT(name, 'zzzzzz'), body = 'a text has no length' WHERE id = 2");
        $engine->query("INSERT INTO t (id, name) VALUES (3, 'ok') ON DUPLICATE KEY UPDATE c = 'vwxyz'");
        $engine->query("REPLACE INTO t (id, name, vb) VALUES (11, 'xabcdefgh', 'abcdefgh')");
        self::assertSame(
            [[1, 'abcde', 'abc', 'C3B1C3B1', '6162', 300, null], [2, 'ñandú', null, null, null, null, 'a text has no length'], [3, '12345', 'vwx', null, null, null, null], [11, 'xabcd', null, '61626364', null, null, null]],
            self::rows($engine, 'SELECT id, name, c, HEX(vb), HEX(b), n, body FROM t ORDER BY id'),
        );

        // The mode is the one of the session at each statement.
        $engine->query("SET sql_mode = 'STRICT_ALL_TABLES'");
        self::assertRefused($engine, "INSERT INTO t (id, name) VALUES (4, 'abcdefgh')", self::TOO_LONG, "Data too long for column 'name'");
        $engine->query("SET sql_mode = ''");
        $engine->query("INSERT INTO t (id, name) VALUES (4, 'abcdefgh')");
        self::assertSame([['abcde']], self::rows($engine, 'SELECT name FROM t WHERE id = 4'));
    }

    public function testWhatTheTranslatorWritesIsCutOnlyWhereMysqlCuts(): void
    {
        $varchar = ['DATA_TYPE' => 'varchar', 'CHARACTER_MAXIMUM_LENGTH' => 5];
        $varbinary = ['DATA_TYPE' => 'varbinary', 'CHARACTER_MAXIMUM_LENGTH' => '4'];
        $int = ['DATA_TYPE' => 'int', 'CHARACTER_MAXIMUM_LENGTH' => null];

        self::assertSame('CAST(x AS TEXT)', ColumnLimits::cut('CAST(x AS TEXT)', $varchar, true));
        self::assertSame('substr(CAST(x AS TEXT), 1, 5)', ColumnLimits::cut('CAST(x AS TEXT)', $varchar, false));
        self::assertSame('substr(x, 1, 3)', ColumnLimits::cut('x', ['DATA_TYPE' => 'char', 'CHARACTER_MAXIMUM_LENGTH' => 3], false));
        self::assertSame('substr(CAST(x AS BLOB), 1, 4)', ColumnLimits::cut('x', $varbinary, false));
        self::assertSame('substr(CAST(x AS BLOB), 1, 2)', ColumnLimits::cut('x', ['DATA_TYPE' => 'binary', 'CHARACTER_MAXIMUM_LENGTH' => 2], false));
        self::assertSame('x', ColumnLimits::cut('x', $int, false));
        self::assertSame('x', ColumnLimits::cut('x', ['DATA_TYPE' => 'text', 'CHARACTER_MAXIMUM_LENGTH' => 65535], false));

        try {
            ColumnLimits::$forgiven = ColumnLimits::SPACES;
            self::assertSame('CASE WHEN length(rtrim(x)) <= 5 THEN substr(x, 1, 5) ELSE x END', ColumnLimits::cut('x', $varchar, true));
            self::assertSame('x', ColumnLimits::cut('x', $varbinary, true));
            self::assertSame('x', ColumnLimits::cut('x', $int, true));
            self::assertSame('substr(x, 1, 5)', ColumnLimits::cut('x', $varchar, false));
            ColumnLimits::$forgiven = ColumnLimits::EVERYTHING;
            self::assertSame('substr(x, 1, 5)', ColumnLimits::cut('x', $varchar, true));
            self::assertSame('substr(CAST(x AS BLOB), 1, 4)', ColumnLimits::cut('x', $varbinary, true));
            self::assertSame('x', ColumnLimits::cut('x', $int, true));
        } finally {
            ColumnLimits::$forgiven = null;
        }
    }

    public function testTheLimitsOfEachType(): void
    {
        $engine = self::engine(true);
        $engine->query('CREATE TABLE t (id BIGINT PRIMARY KEY, v VARCHAR(30), c CHAR(4), vb VARBINARY(6), b BINARY(2), body TEXT, tiny TINYTEXT, raw BLOB, list ENUM(\'a\',\'bbb\'), doc JSON, f DOUBLE(5,2), y YEAR,'
            . ' t1 TINYINT, t2 TINYINT UNSIGNED, s1 SMALLINT, s2 SMALLINT UNSIGNED, m1 MEDIUMINT, m2 MEDIUMINT UNSIGNED, i1 INT, i2 INT UNSIGNED, flag BOOLEAN,'
            . ' big BIGINT UNSIGNED, d1 DECIMAL(5,2), d2 DECIMAL(5,2) UNSIGNED, d3 DECIMAL(3,0), d4 DECIMAL(2,2))');

        self::assertSame([
            'v' => ['length(%s) <= 30', 'substr(%s, 1, 30)', false],
            'c' => ['length(%s) <= 4', 'substr(%s, 1, 4)', false],
            'vb' => ['length(CAST(%s AS BLOB)) <= 6', 'substr(CAST(%s AS BLOB), 1, 6)', false],
            'b' => ['length(CAST(%s AS BLOB)) <= 2', 'substr(CAST(%s AS BLOB), 1, 2)', false],
            't1' => ['%s BETWEEN -128 AND 127', 'MAX(-128, MIN(127, %s))', true],
            't2' => ['%s BETWEEN 0 AND 255', 'MAX(0, MIN(255, %s))', true],
            's1' => ['%s BETWEEN -32768 AND 32767', 'MAX(-32768, MIN(32767, %s))', true],
            's2' => ['%s BETWEEN 0 AND 65535', 'MAX(0, MIN(65535, %s))', true],
            'm1' => ['%s BETWEEN -8388608 AND 8388607', 'MAX(-8388608, MIN(8388607, %s))', true],
            'm2' => ['%s BETWEEN 0 AND 16777215', 'MAX(0, MIN(16777215, %s))', true],
            'i1' => ['%s BETWEEN -2147483648 AND 2147483647', 'MAX(-2147483648, MIN(2147483647, %s))', true],
            'i2' => ['%s BETWEEN 0 AND 4294967295', 'MAX(0, MIN(4294967295, %s))', true],
            'flag' => ['%s BETWEEN -128 AND 127', 'MAX(-128, MIN(127, %s))', true],
            'big' => ['%s BETWEEN 0 AND 9223372036854775807', 'MAX(0, MIN(9223372036854775807, %s))', true],
            'd1' => ['ROUND(%s, 2) BETWEEN -999.99 AND 999.99', 'MAX(-999.99, MIN(999.99, %s))', true],
            'd2' => ['ROUND(%s, 2) BETWEEN 0 AND 999.99', 'MAX(0, MIN(999.99, %s))', true],
            'd3' => ['ROUND(%s, 0) BETWEEN -999. AND 999.', 'MAX(-999., MIN(999., %s))', true],
            'd4' => ['ROUND(%s, 2) BETWEEN -.99 AND .99', 'MAX(-.99, MIN(.99, %s))', true],
        ], ColumnLimits::of($engine->pdo(), false, 'T'));
        self::assertSame([], ColumnLimits::of($engine->pdo(), false, 'nothing'));
        // The translator writes about the temporary tables once there is one.
        self::assertSame([], ColumnLimits::of($engine->pdo(), true, 't'));
        $engine->query('CREATE TEMPORARY TABLE t (id INT, label VARCHAR(2))');
        self::assertSame(['id', 'label'], array_keys(ColumnLimits::of($engine->pdo(), true, 't')));
        self::assertCount(18, ColumnLimits::of($engine->pdo(), false, 't'));
    }

    /**
     * Moodle's ddl_test::test_change_field_precision(), with what its generator writes for MySQL.
     */
    #[DataProvider('bothPaths')]
    public function testAColumnIsNotMadeShorterThanWhatItHolds(bool $passthrough): void
    {
        $engine = self::engine($passthrough);
        $engine->query("CREATE TABLE mdl_test (id BIGINT(10) NOT NULL AUTO_INCREMENT, course BIGINT(10) NOT NULL DEFAULT 0, secondname VARCHAR(30) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'Moodle',"
            . ' grade DECIMAL(20,10), userid BIGINT(10) NOT NULL DEFAULT 0, CONSTRAINT PRIMARY KEY (id), UNIQUE KEY mdl_test_cou_uix (course), KEY mdl_test_sec_ix (secondname))');
        $engine->query("INSERT INTO mdl_test (id, course, secondname, userid) VALUES (5, 1, 'short', 1), (9, 2, 'second record', 123456)");
        $described = "SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'mdl_test' AND COLUMN_NAME IN ('secondname', 'userid')";

        $engine->query('ALTER TABLE mdl_test MODIFY COLUMN secondname VARCHAR(20) COLLATE utf8mb4_unicode_ci NOT NULL');
        self::assertFalse($engine->inTransaction());
        $before = [self::rows($engine, $described), self::rows($engine, 'SHOW CREATE TABLE mdl_test'), self::rows($engine, 'SELECT * FROM mdl_test ORDER BY id')];
        self::assertSame([['secondname', 'varchar(20)', 'NO', null], ['userid', 'bigint(10)', 'NO', '0']], $before[0]);

        // The second row, whatever its id: MySQL counts the rows that it copies.
        self::assertRefused($engine, 'ALTER TABLE mdl_test MODIFY COLUMN secondname VARCHAR(10) COLLATE utf8mb4_unicode_ci NOT NULL', [1265, '01000'], "Data truncated for column 'secondname' at row 2");
        self::assertRefused($engine, 'ALTER TABLE mdl_test CHANGE secondname surname VARCHAR(12) NOT NULL', [1265, '01000'], "Data truncated for column 'surname' at row 2");
        self::assertRefused($engine, 'ALTER TABLE mdl_test MODIFY COLUMN userid TINYINT(2) NOT NULL DEFAULT 0', [1264, '22003'], "Out of range value for column 'userid' at row 2");
        self::assertRefused($engine, 'ALTER TABLE mdl_test ADD COLUMN extra INT, MODIFY userid MEDIUMINT, MODIFY secondname VARCHAR(4) NOT NULL', [1265, '01000'], "Data truncated for column 'secondname' at row 1");

        self::assertFalse($engine->inTransaction());
        self::assertSame($before, [self::rows($engine, $described), self::rows($engine, 'SHOW CREATE TABLE mdl_test'), self::rows($engine, 'SELECT * FROM mdl_test ORDER BY id')]);
        // An ALTER TABLE ends the transaction before it looks at the rows, as in MySQL.
        $engine->query('START TRANSACTION');
        $engine->query("UPDATE mdl_test SET secondname = 'shorter' WHERE id = 5");
        self::assertRefused($engine, 'ALTER TABLE mdl_test MODIFY COLUMN secondname VARCHAR(10) NOT NULL', [1265, '01000'], "Data truncated for column 'secondname' at row 2");
        self::assertFalse($engine->inTransaction());
        $engine->query('ROLLBACK');
        self::assertSame([['shorter']], self::rows($engine, 'SELECT secondname FROM mdl_test WHERE id = 5'));
        $engine->query("UPDATE mdl_test SET secondname = 'short' WHERE id = 5");
        // The length that the column keeps is the one that counts for what is written.
        $engine->query("INSERT INTO mdl_test (course, secondname) VALUES (3, '" . str_repeat('x', 20) . "')");
        self::assertRefused($engine, "INSERT INTO mdl_test (course, secondname) VALUES (4, '" . str_repeat('x', 21) . "')", self::TOO_LONG, "Data too long for column 'secondname'");

        // What fits goes through, and then the new length counts.
        $engine->query('ALTER TABLE mdl_test MODIFY COLUMN secondname VARCHAR(20) NOT NULL, MODIFY userid MEDIUMINT(6), MODIFY grade DECIMAL(10,2)');
        $engine->query('ALTER TABLE mdl_test MODIFY COLUMN secondname VARCHAR(50) NOT NULL');
        $engine->query("UPDATE mdl_test SET secondname = '" . str_repeat('y', 50) . "' WHERE id = 5");
        self::assertSame([['secondname', 'varchar(50)', 'NO', null], ['userid', 'mediumint(6)', 'YES', null]], self::rows($engine, $described));
        self::assertSame([[5, str_repeat('y', 50), 1], [9, 'second record', 123456], [10, str_repeat('x', 20), 0]], self::rows($engine, 'SELECT id, secondname, userid FROM mdl_test ORDER BY id'));
    }

    /** @return iterable<string, array{string, string, string, bool}> */
    public static function numbers(): iterable
    {
        yield 'the largest TINYINT' => ['INT', '127', 'TINYINT', true];
        yield 'more than a TINYINT' => ['INT', '128', 'TINYINT', false];
        yield 'the smallest TINYINT' => ['INT', '-128', 'TINYINT', true];
        yield 'less than a TINYINT' => ['INT', '-129', 'TINYINT', false];
        yield 'the largest TINYINT UNSIGNED' => ['INT', '255', 'TINYINT UNSIGNED', true];
        yield 'more than a TINYINT UNSIGNED' => ['INT', '256', 'TINYINT UNSIGNED', false];
        yield 'zero is not negative' => ['INT', '0', 'TINYINT UNSIGNED', true];
        yield 'a negative number is not UNSIGNED' => ['INT', '-1', 'INT UNSIGNED', false];
        yield 'the largest SMALLINT' => ['INT', '32767', 'SMALLINT', true];
        yield 'more than a SMALLINT' => ['INT', '32768', 'SMALLINT', false];
        yield 'the largest INT' => ['BIGINT', '2147483647', 'INT', true];
        yield 'more than an INT' => ['BIGINT', '2147483648', 'INT', false];
        yield 'the smallest INT' => ['BIGINT', '-2147483648', 'INTEGER', true];
        yield 'less than an INT' => ['BIGINT', '-2147483649', 'INTEGER', false];
        yield 'a BIGINT takes all that SQLite has' => ['BIGINT', '-9223372036854775807', 'BIGINT(20)', true];
        yield 'a negative number is not a BIGINT UNSIGNED' => ['BIGINT', '-1', 'BIGINT UNSIGNED', false];
        yield 'the largest BIGINT UNSIGNED of SQLite' => ['BIGINT', '9223372036854775807', 'BIGINT UNSIGNED', true];
        yield 'the largest DECIMAL(4,2)' => ['DECIMAL(10,4)', '99.99', 'DECIMAL(4,2)', true];
        yield 'what is rounded to the largest DECIMAL(4,2)' => ['DECIMAL(10,4)', '99.994', 'DECIMAL(4,2)', true];
        yield 'what is rounded to more than a DECIMAL(4,2)' => ['DECIMAL(10,4)', '99.996', 'DECIMAL(4,2)', false];
        yield 'more than a DECIMAL(4,2)' => ['DECIMAL(10,4)', '100', 'DECIMAL(4,2)', false];
        yield 'the smallest DECIMAL(4,2)' => ['DECIMAL(10,4)', '-99.99', 'DECIMAL(4,2)', true];
        yield 'less than a DECIMAL(4,2)' => ['DECIMAL(10,4)', '-100', 'DECIMAL(4,2)', false];
        yield 'what is rounded to more than a DECIMAL(3,1)' => ['DECIMAL(10,4)', '99.99', 'DECIMAL(3,1)', false];
        yield 'the largest DECIMAL without decimals' => ['DECIMAL(10,4)', '999.4', 'DECIMAL(3,0)', true];
        yield 'more than a DECIMAL without decimals' => ['DECIMAL(10,4)', '999.6', 'DECIMAL(3,0)', false];
        yield 'the largest DECIMAL with nothing but decimals' => ['DECIMAL(10,4)', '0.994', 'DECIMAL(2,2)', true];
        yield 'more than a DECIMAL with nothing but decimals' => ['DECIMAL(10,4)', '-0.996', 'DECIMAL(2,2)', false];
        yield 'a negative number is not a DECIMAL UNSIGNED' => ['DECIMAL(10,4)', '-0.01', 'DECIMAL(4,2) UNSIGNED', false];
        yield 'what is rounded to zero is not negative' => ['DECIMAL(10,4)', '-0.001', 'DECIMAL(4,2) UNSIGNED', true];
    }

    #[DataProvider('numbers')]
    public function testANumberTypeIsNotMadeSmallerThanWhatItHolds(string $from, string $value, string $to, bool $fits): void
    {
        foreach ([true, false] as $passthrough) {
            $engine = self::engine($passthrough);
            $engine->query("CREATE TABLE t (id INT PRIMARY KEY, n $from)");
            $engine->query("INSERT INTO t VALUES (1, NULL), (2, 0), (3, $value)");
            $type = "SELECT COLUMN_TYPE FROM information_schema.columns WHERE table_name = 't' AND COLUMN_NAME = 'n'";
            $before = [self::rows($engine, 'SELECT id, n FROM t ORDER BY id'), self::rows($engine, $type)];

            if ($fits) {
                $engine->query("ALTER TABLE t MODIFY n $to");
                self::assertSame($before[0], self::rows($engine, 'SELECT id, n FROM t ORDER BY id'));
            } else {
                self::assertRefused($engine, "ALTER TABLE t MODIFY n $to", [1264, '22003'], "Out of range value for column 'n' at row 3");
                self::assertSame($before, [self::rows($engine, 'SELECT id, n FROM t ORDER BY id'), self::rows($engine, $type)]);
            }
        }
    }

    #[DataProvider('bothPaths')]
    public function testTheFirstRowAndItsFirstColumnAreTheOnesOfTheError(bool $passthrough): void
    {
        $engine = self::engine($passthrough, ['sql_mode' => 'STRICT_ALL_TABLES']);
        $engine->query('CREATE TABLE t (id INT PRIMARY KEY, name VARCHAR(10), c CHAR(6), vb VARBINARY(6), n INT)');
        $engine->query("INSERT INTO t VALUES (1, 'abc', 'ab', 'ab', 5), (2, NULL, NULL, NULL, NULL), (3, 'abcd', 'abcd', 'abcd', 300)");

        // The columns in the order of the table, and not in the one of the statement.
        self::assertRefused($engine, 'ALTER TABLE t MODIFY n TINYINT, MODIFY c CHAR(3)', [1265, '01000'], "Data truncated for column 'c' at row 3");
        self::assertRefused($engine, 'ALTER TABLE t MODIFY vb VARBINARY(3), MODIFY n TINYINT', [1265, '01000'], "Data truncated for column 'vb' at row 3");
        self::assertRefused($engine, 'ALTER TABLE t MODIFY n TINYINT, MODIFY name VARCHAR(2)', [1265, '01000'], "Data truncated for column 'name' at row 1");
        // The first column that does not fit, which is not always the first one that changed.
        self::assertRefused($engine, 'ALTER TABLE t MODIFY name VARCHAR(4), MODIFY n TINYINT', [1264, '22003'], "Out of range value for column 'n' at row 3");
        self::assertFalse($engine->inTransaction());
        // Characters and not bytes: four of four bytes each fit a VARCHAR(4).
        $engine->query("UPDATE t SET name = '😀😀😀😀' WHERE id = 3");
        $engine->query('ALTER TABLE t MODIFY name VARCHAR(4)');
        self::assertRefused($engine, 'ALTER TABLE t MODIFY name VARCHAR(3)', [1265, '01000'], "Data truncated for column 'name' at row 3");
        self::assertSame([['varchar(4)', '😀😀😀😀']], self::rows($engine, "SELECT COLUMN_TYPE, (SELECT name FROM t WHERE id = 3) FROM information_schema.columns WHERE table_name = 't' AND COLUMN_NAME = 'name'"));
        $engine->query('ALTER TABLE t MODIFY name VARCHAR(10)');
        // Spaces count for what a column holds.
        $engine->query("UPDATE t SET name = 'ab   ' WHERE id = 1");
        self::assertRefused($engine, 'ALTER TABLE t MODIFY name VARCHAR(4)', [1265, '01000'], "Data truncated for column 'name' at row 1");

        // Nothing to look at when no type changes, nor when the table is empty.
        $engine->query("ALTER TABLE t MODIFY name VARCHAR(10) DEFAULT 'none'");
        $engine->query('DELETE FROM t');
        $engine->query('ALTER TABLE t MODIFY name VARCHAR(1), MODIFY n TINYINT');
        self::assertFalse($engine->inTransaction());
        self::assertRefused($engine, "INSERT INTO t (id, name) VALUES (1, 'ab')", self::TOO_LONG, "Data too long for column 'name'");
        self::assertSame([['name', 'varchar(1)'], ['n', 'tinyint']], self::rows($engine, "SELECT COLUMN_NAME, COLUMN_TYPE FROM information_schema.columns WHERE table_name = 't' AND COLUMN_NAME IN ('name', 'n')"));
    }

    #[DataProvider('bothPaths')]
    public function testWhenTheModeIsNotStrictAnAlterTableCutsWhatTheRowsHold(bool $passthrough): void
    {
        $engine = self::engine($passthrough, ['sql_mode' => 'NO_ENGINE_SUBSTITUTION']);
        $engine->query('CREATE TABLE t (id INT PRIMARY KEY, name VARCHAR(10), vb VARBINARY(6), c CHAR(3), n INT, d DECIMAL(10,3), u INT, UNIQUE KEY name_ux (name))');
        $engine->query("INSERT INTO t VALUES (1, 'abcde', 'ñññ', 'abc', 300, 1234.567, -5), (2, 'ñandúes', NULL, NULL, -70000, -99999.999, 70000), (3, 'ab', 'ab', 'ab', 5, 1.5, 5)");

        $engine->query('ALTER TABLE t MODIFY n TINYINT, MODIFY d DECIMAL(4,2), MODIFY vb VARBINARY(3), MODIFY c CHAR(2), MODIFY u SMALLINT UNSIGNED');
        self::assertSame(
            [[1, 'abcde', 'C3B1C3', 'ab', 127, 99.99, 0], [2, 'ñandúes', null, null, -128, -99.99, 65535], [3, 'ab', '6162', 'ab', 5, 1.5, 5]],
            self::rows($engine, 'SELECT id, name, HEX(vb), c, n, d, u FROM t ORDER BY id'),
        );

        // Two rows would be the same once they are cut: MySQL says so, and changes nothing.
        self::assertRefused($engine, 'ALTER TABLE t MODIFY name VARCHAR(2)', [1062, '23000'], 'UNIQUE constraint failed: t.name');
        self::assertFalse($engine->inTransaction());
        self::assertSame([['abcde'], ['ñandúes'], ['ab']], self::rows($engine, 'SELECT name FROM t ORDER BY id'));
        self::assertSame([['varchar(10)']], self::rows($engine, "SELECT COLUMN_TYPE FROM information_schema.columns WHERE table_name = 't' AND COLUMN_NAME = 'name'"));

        $engine->query('ALTER TABLE t MODIFY name VARCHAR(3)');
        self::assertSame([['abc'], ['ñan'], ['ab']], self::rows($engine, 'SELECT name FROM t ORDER BY id'));
        self::assertFalse($engine->inTransaction());
    }

    #[DataProvider('bothPaths')]
    public function testAForeignKeyThatIsAddedWithANewLengthIsUndoneWithIt(bool $passthrough): void
    {
        $engine = self::engine($passthrough);
        $engine->query('CREATE TABLE parent (id INT PRIMARY KEY, label VARCHAR(10))');
        $engine->query('CREATE TABLE child (id INT PRIMARY KEY, pid INT NOT NULL, label VARCHAR(10))');
        $engine->query("INSERT INTO parent VALUES (1, 'one')");
        $engine->query("INSERT INTO child VALUES (1, 1, 'first'), (2, 1, 'second')");

        self::assertRefused($engine, 'ALTER TABLE child MODIFY label VARCHAR(5), ADD CONSTRAINT child_pid FOREIGN KEY (pid) REFERENCES parent (id)', [1265, '01000'], "Data truncated for column 'label' at row 2");
        self::assertFalse($engine->inTransaction());
        self::assertSame([], self::rows($engine, "SELECT CONSTRAINT_NAME FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE TABLE_NAME = 'child'"));
        $engine->query("INSERT INTO child VALUES (3, 99, 'no parent')");
        $engine->query('DELETE FROM child WHERE id = 3');

        $engine->query('ALTER TABLE child MODIFY label VARCHAR(6), ADD CONSTRAINT child_pid FOREIGN KEY (pid) REFERENCES parent (id)');
        self::assertRefused($engine, "INSERT INTO child VALUES (3, 1, 'seventh')", self::TOO_LONG, "Data too long for column 'label'");
        self::assertRefused($engine, "INSERT INTO child VALUES (3, 99, 'third')", [1452, '23000'], 'FOREIGN KEY constraint failed');
        // The rows that reference a table are still there when one of its columns gets another length.
        $engine->query('ALTER TABLE parent MODIFY label VARCHAR(3)');
        self::assertSame([[1, 1, 'first'], [2, 1, 'second']], self::rows($engine, 'SELECT * FROM child ORDER BY id'));
        self::assertRefused($engine, 'DELETE FROM parent', [1451, '23000'], 'FOREIGN KEY constraint failed');
    }

    /** @return iterable<string, array{list<string>, string, string}> */
    public static function changes(): iterable
    {
        yield 'a new column' => [['ALTER TABLE t ADD COLUMN extra VARCHAR(2)'], "INSERT INTO t (id, extra) VALUES (1, 'abc')", 'extra'];
        yield 'the columns that stay' => [['ALTER TABLE t ADD COLUMN extra INT, DROP COLUMN c'], "INSERT INTO t (id, name) VALUES (1, 'abcdef')", 'name'];
        yield 'a column with another name' => [['ALTER TABLE t RENAME COLUMN name TO label'], "INSERT INTO t (id, label) VALUES (1, 'abcdef')", 'label'];
        yield 'a column that changes its name and its length' => [['ALTER TABLE t CHANGE name label VARCHAR(6)'], "INSERT INTO t (id, label) VALUES (1, 'abcdefg')", 'label'];
        yield 'a table with another name' => [['RENAME TABLE t TO u'], "INSERT INTO u (id, name) VALUES (1, 'abcdef')", 'name'];
        yield 'two tables that change their names' => [['CREATE TABLE o (id INT PRIMARY KEY, name VARCHAR(2))', 'RENAME TABLE t TO u, o TO t'], "INSERT INTO t (id, name) VALUES (1, 'abc')", 'name'];
        yield 'a table that ALTER TABLE renames' => [['ALTER TABLE t RENAME TO u'], "UPDATE u SET name = 'abcdef'", 'name'];
        yield 'a table that ALTER TABLE renames with AS' => [['ALTER TABLE t RENAME AS u'], "INSERT INTO u (id, name) VALUES (1, 'abcdef')", 'name'];
        yield 'a table that ALTER TABLE renames without a word' => [['ALTER TABLE t RENAME u'], "INSERT INTO u (id, name) VALUES (1, 'abcdef')", 'name'];
        yield 'a table that is emptied' => [['TRUNCATE TABLE t'], "INSERT INTO t (id, name) VALUES (1, 'abcdef')", 'name'];
        yield 'a table that is made again to optimize it' => [['OPTIMIZE TABLE t'], "INSERT INTO t (id, name) VALUES (1, 'abcdef')", 'name'];
        yield 'a table that is made again to repair it' => [['REPAIR TABLE t'], "UPDATE t SET name = 'abcdef'", 'name'];
        yield 'a table with an index that is created' => [['CREATE INDEX c_ix ON t (c)'], "INSERT INTO t (id, c) VALUES (1, 'abcd')", 'c'];
        yield 'a table with an index that is dropped' => [['DROP INDEX name_ix ON t'], "INSERT INTO t (id, name) VALUES (1, 'abcdef')", 'name'];
        yield 'a table that is named in another case' => [['ALTER TABLE T ADD COLUMN extra VARCHAR(2)'], "INSERT INTO t (id, extra) VALUES (1, 'abc')", 'extra'];
        yield 'a table that references one that gets another name' => [
            ['CREATE TABLE parent (id INT PRIMARY KEY)', 'CREATE TABLE child (id INT PRIMARY KEY, pid INT, label VARCHAR(3), CONSTRAINT child_pid FOREIGN KEY (pid) REFERENCES parent (id))', 'RENAME TABLE parent TO elder'],
            "INSERT INTO child (id, label) VALUES (1, 'abcd')",
            'label',
        ];
        yield 'a table with a foreign key that gets another name' => [
            ['CREATE TABLE parent (id INT PRIMARY KEY)', 'CREATE TABLE child (id INT PRIMARY KEY, pid INT, label VARCHAR(3), CONSTRAINT child_pid FOREIGN KEY (pid) REFERENCES parent (id))', 'RENAME TABLE child TO younger'],
            "INSERT INTO younger (id, label) VALUES (1, 'abcd')",
            'label',
        ];
        yield 'a temporary table with another name' => [['CREATE TEMPORARY TABLE tmp (label VARCHAR(2))', "INSERT INTO tmp VALUES ('ab')", 'ALTER TABLE tmp RENAME TO tmp2'], "INSERT INTO tmp2 VALUES ('abc')", 'label'];
        yield 'a temporary table whose column gets another name' => [['CREATE TEMPORARY TABLE tmp (label VARCHAR(2))', 'ALTER TABLE tmp RENAME COLUMN label TO title'], "INSERT INTO tmp VALUES ('abc')", 'title'];
        yield 'a table like another one' => [['CREATE TABLE IF NOT EXISTS u LIKE t'], "INSERT INTO u (id, name) VALUES (1, 'abcdef')", 'name'];
        yield 'a table with the rows of a query' => [["CREATE TABLE u (label VARCHAR(3)) SELECT 'abc' AS label"], "UPDATE u SET label = 'abcd'", 'label'];
        yield 'a table with a key that is added' => [['ALTER TABLE t ADD UNIQUE KEY c_ux (c)'], "INSERT INTO t (id, c) VALUES (1, 'abcd')", 'c'];
        yield 'a table whose name has to be quoted' => [["CREATE TABLE `two words` (`it's` VARCHAR(2))"], "INSERT INTO `two words` VALUES ('abc')", "it's"];
    }

    /** @param list<string> $changes */
    #[DataProvider('changes')]
    public function testTheLengthsFollowATableThroughItsChanges(array $changes, string $write, string $column): void
    {
        foreach ([true, false] as $passthrough) {
            $engine = self::withTexts($passthrough);
            $engine->query("INSERT INTO t (id, name) VALUES (9, 'abcde')");
            foreach ($changes as $sql) {
                $engine->query($sql);
            }

            self::assertRefused($engine, $write, self::TOO_LONG, "Data too long for column '$column'");
        }
    }

    #[DataProvider('bothPaths')]
    public function testATableIsNotMadeFromRowsThatDoNotFitIt(bool $passthrough): void
    {
        $engine = self::withTexts($passthrough);
        $engine->query("INSERT INTO t (id, name) VALUES (1, 'abcde')");

        self::assertRefused($engine, 'CREATE TABLE u (name VARCHAR(3)) SELECT name FROM t', self::TOO_LONG, "Data too long for column 'name'");

        self::assertSame([['t']], self::rows($engine, 'SHOW TABLES'));
    }

    #[DataProvider('bothPaths')]
    public function testATemporaryTableHasItsOwnLengths(bool $passthrough): void
    {
        $engine = self::withTexts($passthrough);
        $engine->query('START TRANSACTION');
        $engine->query('CREATE TEMPORARY TABLE t (id INT, name VARCHAR(2))');
        self::assertTrue($engine->inTransaction());
        $engine->query("INSERT INTO t VALUES (1, 'ab')");
        self::assertRefused($engine, "INSERT INTO t VALUES (2, 'abc')", self::TOO_LONG, "Data too long for column 'name'");
        $engine->query('COMMIT');

        self::assertRefused($engine, 'ALTER TABLE t MODIFY name VARCHAR(1)', [1265, '01000'], "Data truncated for column 'name' at row 1");
        $engine->query('ALTER TABLE t MODIFY name VARCHAR(3)');
        $engine->query("UPDATE t SET name = 'abc'");
        self::assertRefused($engine, "UPDATE t SET name = 'abcd'", self::TOO_LONG, "Data too long for column 'name'");

        // The table that it hides keeps its own.
        $engine->query('DROP TEMPORARY TABLE t');
        $engine->query("INSERT INTO t (id, name) VALUES (1, 'abcde')");
        self::assertRefused($engine, "INSERT INTO t (id, name) VALUES (2, 'abcdef')", self::TOO_LONG, "Data too long for column 'name'");
    }

    #[DataProvider('bothPaths')]
    public function testATableThatIsMadeWhileATemporaryOneHidesItHasItsLengthsToo(bool $passthrough): void
    {
        $engine = self::engine($passthrough);
        // One that the translator knows nothing about, as an application makes them on the connection.
        $engine->pdo()->exec('CREATE TEMPORARY TABLE t (name TEXT)');
        $engine->query('CREATE TABLE t (name VARCHAR(2))');
        $engine->pdo()->exec("INSERT INTO temp.t VALUES ('abc')");
        $engine->pdo()->exec('DROP TABLE temp.t');

        self::assertRefused($engine, "INSERT INTO t VALUES ('abc')", self::TOO_LONG, "Data too long for column 'name'");
    }

    #[DataProvider('bothPaths')]
    public function testNothingOfTheLengthsShowsInWhatDescribesATable(bool $passthrough): void
    {
        $engine = self::withTexts($passthrough);

        self::assertSame(
            "CREATE TABLE `t` (\n  `id` int NOT NULL,\n  `name` varchar(5) NOT NULL DEFAULT 'x',\n  `c` char(3) DEFAULT NULL,\n  `vb` varbinary(4) DEFAULT NULL,\n  `b` binary(2) DEFAULT NULL,\n  `n` int DEFAULT NULL,\n"
            . "  `body` text DEFAULT NULL,\n  PRIMARY KEY (`id`),\n  KEY `name_ix` (`name`)\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci",
            self::rows($engine, 'SHOW CREATE TABLE t')[0][1],
        );
        self::assertSame([['t']], self::rows($engine, 'SHOW TABLES'));
        self::assertSame([], self::rows($engine, 'SHOW TRIGGERS'));
        self::assertSame([], self::rows($engine, 'SELECT * FROM information_schema.TRIGGERS'));
        self::assertSame([], self::rows($engine, 'SELECT * FROM information_schema.CHECK_CONSTRAINTS'));
        self::assertSame([['PRIMARY', 'PRIMARY KEY']], self::rows($engine, "SELECT CONSTRAINT_NAME, CONSTRAINT_TYPE FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_NAME = 't'"));
        // The lengths are in the table that SQLite has, and nowhere else.
        $made = static fn (): string => (string) $engine->pdo()->query("SELECT group_concat(sql, '') FROM sqlite_master WHERE sql IS NOT NULL AND name NOT LIKE '\_%' ESCAPE '\'")->fetchColumn();
        preg_match_all('~ CHECK .+?\)(?=,?\n)~', $made(), $checks);
        self::assertSame(
            [' CHECK (length(`name`) <= 5)', ' CHECK (length(`c`) <= 3)', ' CHECK (length(CAST(`vb` AS BLOB)) <= 4)', ' CHECK (length(CAST(`b` AS BLOB)) <= 2)'],
            $checks[0],
        );
        self::assertStringNotContainsString('TRIGGER', $made());
        // A table without such columns has none.
        $engine->query('ALTER TABLE t DROP COLUMN name, DROP COLUMN c, DROP COLUMN vb, DROP COLUMN b');
        self::assertStringNotContainsString('CHECK', $made());
        $engine->query('INSERT INTO t (id, n) VALUES (1, 2)');
        self::assertSame(1, $engine->query('UPDATE t SET n = 3')->affectedRows);
    }

    public function testWhatSqliteSaysOfAColumnIsWhatMysqlSays(): void
    {
        self::assertSame("Data too long for column 'name'", ColumnLimits::refused('CHECK constraint failed: length(`name`) <= 5'));
        self::assertSame("Data too long for column 'vb'", ColumnLimits::refused('SQLSTATE[23000]: Integrity constraint violation: 19 CHECK constraint failed: length(CAST(`vb` AS BLOB)) <= 4'));
        // The names that SQLite writes when a column gets another one, and the quotes inside a name.
        self::assertSame("Data too long for column 'new name'", ColumnLimits::refused('CHECK constraint failed: length("new name") <= 5'));
        self::assertSame('Data too long for column \'a`b"c\'', ColumnLimits::refused('CHECK constraint failed: length(`a``b"c`) <= 5'));
        self::assertSame('Data too long for column \'a`b"c\'', ColumnLimits::refused('CHECK constraint failed: length(CAST("a`b""c" AS BLOB)) <= 5'));
        // The constraints of an application are not these.
        self::assertNull(ColumnLimits::refused('CHECK constraint failed: positive'));
        self::assertNull(ColumnLimits::refused('CHECK constraint failed: length(`name`) <= 5 OR n > 0'));
        self::assertNull(ColumnLimits::refused('UNIQUE constraint failed: t.name'));
    }

    /**
     * MySQL looks at the rows when a table gets a CHECK constraint. The rows of a table that is made again for
     * anything else are copied as they are.
     */
    #[DataProvider('bothPaths')]
    public function testANewCheckConstraintLooksAtTheRows(bool $passthrough): void
    {
        $engine = self::withTexts($passthrough);
        $engine->query('INSERT INTO t (id, n) VALUES (1, -5)');

        try {
            $engine->query("alter table t\n add constraint positive check (n > 0)");
            self::fail('Not refused');
        } catch (QueryException $e) {
            self::assertStringContainsString('CHECK constraint failed: positive', $e->getMessage());
        }
        self::assertStringNotContainsString('positive', self::rows($engine, 'SHOW CREATE TABLE t')[0][1]);
        $engine->query('UPDATE t SET n = 5');
        $engine->query('ALTER TABLE t ADD CONSTRAINT positive CHECK (n > 0)');
        self::assertStringContainsString('CONSTRAINT `positive` CHECK', self::rows($engine, 'SHOW CREATE TABLE t')[0][1]);
        // And the texts are measured as before.
        self::assertRefused($engine, "UPDATE t SET name = 'abcdef'", self::TOO_LONG, "Data too long for column 'name'");
        self::assertSame(1, $engine->query("UPDATE t SET name = 'abcde'")->affectedRows);
    }

    /**
     * A table that an earlier version made is the same in the file but for the CHECK constraints of its
     * lengths, which it does not have: it takes what it took, and keeps what it has.
     */
    #[DataProvider('bothPaths')]
    public function testATableOfAnEarlierVersionIsCheckedOnceItIsMadeAgain(bool $passthrough): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'shim');
        try {
            $engine = self::engine($passthrough, [], $file);
            $engine->query('CREATE TABLE old (id INT PRIMARY KEY, name VARCHAR(5), code VARCHAR(5), n INT, KEY name_ix (name))');
            $engine->query('CREATE TABLE made (id INT PRIMARY KEY, name VARCHAR(5))');
            // The table as that version wrote it for SQLite.
            $pdo = $engine->pdo();
            $written = $pdo->query("SELECT sql FROM sqlite_master WHERE tbl_name = 'old' AND sql IS NOT NULL ORDER BY type DESC")->fetchAll(\PDO::FETCH_COLUMN);
            $pdo->exec('DROP TABLE old');
            foreach ($written as $sql) {
                $pdo->exec((string) preg_replace('~ CHECK \(length\(`\w+`\) <= 5\)~', '', $sql));
            }
            self::assertStringNotContainsString('CHECK', (string) $pdo->query("SELECT sql FROM sqlite_master WHERE name = 'old'")->fetchColumn());
            self::assertSame(2, (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE tbl_name = 'old' AND sql IS NOT NULL")->fetchColumn());
            unset($engine, $pdo);

            $engine = self::engine($passthrough, [], $file);
            $engine->query("INSERT INTO old (id, name) VALUES (1, 'much too long'), (2, 'ok')");
            $engine->query("UPDATE old SET name = 'even longer than before', n = 1 WHERE id = 2");
            // The other tables of the file are checked, also after it is opened again.
            $engine->query("INSERT INTO made (id, name) VALUES (1, 'abcde')");
            self::assertRefused($engine, "INSERT INTO made (id, name) VALUES (2, 'abcdef')", self::TOO_LONG, "Data too long for column 'name'");
            self::assertRefused($engine, "UPDATE made SET name = 'abcdef'", self::TOO_LONG, "Data too long for column 'name'");

            // A change that does not touch the column keeps what it has, and from then on what is written is checked.
            $engine->query('ALTER TABLE old ADD COLUMN extra INT, MODIFY n BIGINT');
            self::assertSame([[1, 'much too long'], [2, 'even longer than before']], self::rows($engine, 'SELECT id, name FROM old ORDER BY id'));
            self::assertRefused($engine, "INSERT INTO old (id, name) VALUES (3, 'abcdef')", self::TOO_LONG, "Data too long for column 'name'");
            self::assertRefused($engine, "UPDATE old SET name = 'abcdef' WHERE id = 2", self::TOO_LONG, "Data too long for column 'name'");
            self::assertRefused($engine, "UPDATE old SET name = CONCAT(name, '!') WHERE id = 1", self::TOO_LONG, "Data too long for column 'name'");
            self::assertRefused($engine, "UPDATE old SET name = 'much too long', code = 'vwxyz' WHERE id = 1", self::TOO_LONG, "Data too long for column 'name'");
            // The rest of a row is written while its text is left as it is.
            self::assertSame(2, $engine->query("UPDATE old SET n = 5, code = 'abcde'")->affectedRows);
            self::assertRefused($engine, "UPDATE old SET code = 'abcdef' WHERE id = 1", self::TOO_LONG, "Data too long for column 'code'");

            // So does a table that gets another name, or is made again.
            $engine->query('RENAME TABLE old TO older');
            $engine->query('OPTIMIZE TABLE older');
            $engine->query('ALTER TABLE older ADD INDEX code_ix (code)');
            self::assertSame([[1, 'much too long', 'abcde'], [2, 'even longer than before', 'abcde']], self::rows($engine, 'SELECT id, name, code FROM older ORDER BY id'));
            self::assertRefused($engine, "INSERT INTO older (id, name) VALUES (3, 'abcdef')", self::TOO_LONG, "Data too long for column 'name'");
            // CHECK TABLE is about the file, as in MySQL, and not about what the rows hold.
            self::assertSame([['status', 'OK']], array_map(static fn (array $row): array => array_slice($row, 2), self::rows($engine, 'CHECK TABLE older')));
            // And a change of the column itself is refused while it holds more.
            self::assertRefused($engine, 'ALTER TABLE older MODIFY name VARCHAR(6)', [1265, '01000'], "Data truncated for column 'name' at row 1");
            $engine->query('ALTER TABLE older MODIFY name VARCHAR(23)');
            self::assertSame([[1, 'much too long'], [2, 'even longer than before']], self::rows($engine, 'SELECT id, name FROM older ORDER BY id'));
            // When the mode is not strict, it cuts them.
            $engine->query("SET sql_mode = ''");
            $engine->query('ALTER TABLE older MODIFY name VARCHAR(4), MODIFY code VARCHAR(2)');
            self::assertSame([[1, 'much', 'ab'], [2, 'even', 'ab']], self::rows($engine, 'SELECT id, name, code FROM older ORDER BY id'));
        } finally {
            unset($engine, $pdo);
            unlink($file);
        }
    }
}
