<?php

declare(strict_types=1);

namespace MysqlSqliteBridge\Tests;

use MysqlSqliteBridge\ColumnLimits;
use MysqlSqliteBridge\Engine;
use MysqlSqliteBridge\QueryException;
use MysqlSqliteBridge\SqlScanner;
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

    #[DataProvider('bothPaths')]
    public function testIgnoreAcceptsZeroDatesWithoutChangingTheNextWrite(bool $passthrough): void
    {
        $db = self::engine($passthrough);
        $db->query('CREATE TABLE dates (id INT AUTO_INCREMENT PRIMARY KEY, d DATE NOT NULL, dt DATETIME NOT NULL, ts TIMESTAMP NOT NULL, t TIME NOT NULL, y YEAR NOT NULL)');
        $db->query('INSERT IGNORE INTO dates () VALUES ()');
        $db->query("INSERT IGNORE INTO dates VALUES (2,'0000-00-00','0000-00-00 00:00:00','0000-00-00','00:00:00',0),"
            . "(3,'2024-02-31','2024-00-01','bad','bad',2200)");
        $db->query("INSERT INTO dates VALUES (4,'2024-03-10','2024-03-10','2024-03-10','13:47:01',2024)");
        self::assertSame(1, $db->query("UPDATE IGNORE dates SET d='2024-02-30', dt='0000-00-00', ts='2024-11-31' WHERE id=4")->affectedRows);
        $zero = ['0000-00-00', '0000-00-00 00:00:00', '0000-00-00 00:00:00', '00:00:00', '0000'];
        self::assertSame(
            [$zero, $zero, $zero, ['0000-00-00', '0000-00-00 00:00:00', '0000-00-00 00:00:00', '13:47:01', '2024']],
            $db->query('SELECT d, dt, ts, t, y FROM dates ORDER BY id')->rows,
        );
        foreach ([
            "INSERT IGNORE INTO dates (d) VALUES ('2024-02-30',1)" => [1136, '21S01'],
            "INSERT INTO dates VALUES (5,'2024-01-01','2024-01-01','0000-00-00','14:00:00',2024)" => [1292, '22007'],
            "UPDATE dates SET d='2024-02-30'" => [1292, '22007'],
        ] as $sql => $expected) {
            try {
                $db->query($sql);
                self::fail($sql);
            } catch (QueryException $e) {
                self::assertSame($expected, [$e->errno, $e->sqlState]);
            }
            self::assertNull(ColumnLimits::$forgiven);
        }
    }

    #[DataProvider('bothPaths')]
    public function testIgnoreWritesTheTypeDefaultForExplicitNull(bool $passthrough): void
    {
        $db = self::engine($passthrough);
        $db->query("CREATE TABLE ni (id INT AUTO_INCREMENT PRIMARY KEY, label VARCHAR(8) NOT NULL DEFAULT 'typed', n INT NOT NULL DEFAULT 9,"
            . " state ENUM('a','b') NOT NULL DEFAULT 'b', b VARBINARY(2) NOT NULL, dt DATE NOT NULL, tm TIME NOT NULL, opt INT DEFAULT 3)");
        $result = $db->query("INSERT IGNORE INTO ni VALUES (NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL),(NULL,'ok',4,'a',X'12','2024-01-01','01:02:03',8)");
        self::assertSame([2, 1], [$result->affectedRows, $result->insertId]);
        self::assertSame(1, $db->query('UPDATE IGNORE ni SET label=NULL, n=NULL, state=NULL, b=NULL, dt=NULL, tm=NULL, opt=NULL WHERE id=2')->affectedRows);
        $db->query('INSERT IGNORE INTO ni SET id=NULL, label=NULL, n=NULL, state=NULL, b=NULL, dt=NULL, tm=NULL, opt=NULL');
        $db->query('INSERT IGNORE INTO ni SELECT NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL');
        $db->query('INSERT IGNORE INTO ni (label) VALUES (NULL)');
        $db->query('INSERT IGNORE INTO ni (label,n) VALUES (DEFAULT,DEFAULT)');
        self::assertSame([
            [1, '', 0, '', '', '0000-00-00', '00:00:00', null],
            [2, '', 0, '', '', '0000-00-00', '00:00:00', null],
            [3, '', 0, '', '', '0000-00-00', '00:00:00', null],
            [4, '', 0, '', '', '0000-00-00', '00:00:00', null],
            [5, '', 9, 'b', '', '0000-00-00', '00:00:00', 3],
            [6, 'typed', 9, 'b', '', '0000-00-00', '00:00:00', 3],
        ], $db->query('SELECT id,label,n,state,HEX(b),dt,tm,opt FROM ni ORDER BY id')->rows);
        $db->query("INSERT IGNORE INTO ni (id,label,n) VALUES (6,'new',2) ON DUPLICATE KEY UPDATE label=NULL,n=NULL");
        self::assertSame([['', 0]], $db->query('SELECT label,n FROM ni WHERE id=6')->rows);
        foreach (['INSERT INTO ni (label) VALUES (NULL)', 'UPDATE ni SET n=NULL WHERE id=2'] as $sql) {
            try {
                $db->query($sql);
                self::fail($sql);
            } catch (QueryException $e) {
                self::assertSame(1048, $e->errno);
            }
        }
        self::assertNull(ColumnLimits::$forgiven);
    }

    #[DataProvider('bothPaths')]
    public function testIgnoredBinaryDefaultsStayBytesAndDuplicateKeysStillSkipRows(bool $passthrough): void
    {
        $db = self::engine($passthrough);
        $db->query('CREATE TABLE bytes (id INT PRIMARY KEY, b BINARY(3) NOT NULL, v BLOB NOT NULL)');
        self::assertSame(2, $db->query('INSERT IGNORE INTO bytes VALUES (NULL,NULL,NULL),(0,NULL,NULL),(2,DEFAULT,DEFAULT)')->affectedRows);
        $db->query('INSERT IGNORE INTO bytes (id) VALUES (3)');
        self::assertSame([[0, '000000', ''], [2, '000000', ''], [3, '000000', '']], $db->query('SELECT id,HEX(b),HEX(v) FROM bytes ORDER BY id')->rows);
        self::assertSame([['blob', 'blob']], $db->pdo()->query('SELECT DISTINCT typeof(b), typeof(v) FROM bytes')->fetchAll(\PDO::FETCH_NUM));
        $db->query('CREATE TABLE more_bytes (a TINYBLOB NOT NULL, b MEDIUMBLOB NOT NULL, c LONGBLOB NOT NULL)');
        self::assertSame(1, $db->query('INSERT IGNORE INTO more_bytes VALUES (NULL,NULL,NULL)')->affectedRows);
        self::assertSame([['blob', 'blob', 'blob']], $db->pdo()->query('SELECT typeof(a),typeof(b),typeof(c) FROM more_bytes')->fetchAll(\PDO::FETCH_NUM));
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
    public function testTemporalDefaultsAreStoredInTheColumnAndItsMetadata(bool $passthrough): void
    {
        $db = self::engine($passthrough);
        $db->query("CREATE TABLE moments (id INT, tm TIME DEFAULT '10:00', y YEAR DEFAULT 24, ts TIMESTAMP NULL DEFAULT '2026-01-05',"
            . " dt DATETIME(2) DEFAULT '2024-01-05 10:20:30.755', k TIME(2) DEFAULT '101112.999', z DATE DEFAULT '2024-02-29 23:59:59.5')");
        $db->query('INSERT INTO moments (id) VALUES (1)');
        $expected = ['10:00:00', '2024', '2026-01-05 00:00:00', '2024-01-05 10:20:30.76', '10:11:13.00', '2024-03-01'];
        self::assertSame([$expected], $db->query('SELECT tm,y,ts,dt,k,z FROM moments')->rows);
        self::assertSame($expected, array_column($db->query("SELECT COLUMN_DEFAULT FROM information_schema.columns WHERE TABLE_NAME='moments' AND COLUMN_NAME<>'id' ORDER BY ORDINAL_POSITION")->rows, 0));
        self::assertStringContainsString("DEFAULT '2024-01-05 10:20:30.76'", $db->query('SHOW CREATE TABLE moments')->rows[0][1]);
        $db->query("SET sql_mode='STRICT_ALL_TABLES,TIME_TRUNCATE_FRACTIONAL'");
        $db->query("ALTER TABLE moments ALTER COLUMN tm SET DEFAULT ('12:00'), ALTER COLUMN k SET DEFAULT '101112.999', ALTER COLUMN dt SET DEFAULT '2024-01-05 10:20:30.755'");
        $db->query('INSERT INTO moments (id) VALUES (2)');
        self::assertSame([
            ['10:00:00', '10:11:13.00', '2024-01-05 10:20:30.76'],
            ['12:00:00', '10:11:12.99', '2024-01-05 10:20:30.75'],
        ], $db->query('SELECT tm,k,dt FROM moments ORDER BY id')->rows);
        self::assertSame(0, $db->query('UPDATE moments SET dt=DEFAULT WHERE id=2')->affectedRows);
    }

    public function testTemporalDefaultsForYearsAndNumbers(): void
    {
        $db = self::engine(true);
        $db->query("CREATE TEMPORARY TABLE yr(a YEAR DEFAULT 1,b YEAR DEFAULT ' 69 ',c YEAR DEFAULT 70,d YEAR DEFAULT 99,e YEAR DEFAULT 1901,f YEAR DEFAULT 2155,"
            . " g YEAR DEFAULT '0000',h YEAR DEFAULT '0',i YEAR DEFAULT 0,j TIME(1) DEFAULT '0', k TIME(1) DEFAULT -12345, dt DATETIME DEFAULT 240105, z DATE DEFAULT 20240229, p DATETIME(2) DEFAULT 20250105010203.456)");
        $db->query('INSERT INTO yr () VALUES ()');
        self::assertSame([['2001', '2069', '1970', '1999', '1901', '2155', '0000', '2000', '0000', '00:00:00.0', '-01:23:45.0', '2024-01-05 00:00:00', '2024-02-29', '2025-01-05 01:02:03.46']], $db->query('SELECT * FROM yr')->rows);
    }

    public function testTemporalDefaultsRespectTheCurrentMode(): void
    {
        $db = self::engine(true);
        $db->query('CREATE TABLE t(id INT)');
        foreach (['DATE DEFAULT 0', "DATETIME DEFAULT '2024-00-01'", "TIMESTAMP DEFAULT '0000-00-00'", "TIME DEFAULT ''", "TIME DEFAULT 'bad'",
            'YEAR DEFAULT 100', 'YEAR DEFAULT 1900', 'YEAR DEFAULT 2156', "YEAR DEFAULT 'bad'", "DATE DEFAULT '2024-02-30'"] as $column) {
            self::assertRefused($db, "ALTER TABLE t ADD x $column", [1067, '42000'], "Invalid default value for 'x'");
        }
        $db->query("SET sql_mode='STRICT_ALL_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE'");
        self::assertRefused($db, 'CREATE TABLE bad (x DATETIME DEFAULT 0)', [1067, '42000'], "Invalid default value for 'x'");
        $db->query("SET sql_mode='STRICT_TRANS_TABLES'");
        self::assertRefused($db, "CREATE TABLE bad (x DATE DEFAULT '0')", [1067, '42000'], "Invalid default value for 'x'");
        $db->query("ALTER TABLE t ADD d DATE DEFAULT '2024-00-01', ADD dt DATETIME(3) DEFAULT 0, ADD ts TIMESTAMP(1) NULL DEFAULT 0");
        $db->query("SET sql_mode='NO_ZERO_DATE,NO_ZERO_IN_DATE'");
        self::assertRefused($db, 'CREATE TABLE bad (x DATE DEFAULT 20250002)', [1067, '42000'], "Invalid default value for 'x'");
        $db->query("ALTER TABLE t ADD a DATE DEFAULT '2024-00-01', ADD b DATETIME(1) DEFAULT '2024-01-00', ADD c DATE DEFAULT '2024-02-29'");
        $db->query('INSERT INTO t (id) VALUES (1)');
        self::assertSame([['2024-00-01', '0000-00-00 00:00:00.000', '0000-00-00 00:00:00.0', '0000-00-00', '0000-00-00 00:00:00.0', '2024-02-29']], $db->query('SELECT d,dt,ts,a,b,c FROM t')->rows);
        $db->query("SET sql_mode=''");
        $db->query("ALTER TABLE t ADD x TIMESTAMP DEFAULT '2024-00-01'");
        self::assertSame([['0000-00-00 00:00:00']], $db->query('SELECT x FROM t')->rows);
        self::assertRefused($db, "ALTER TABLE t ALTER COLUMN ts SET DEFAULT '2040-01-01'", [1067, '42000'], "Invalid default value for 'ts'");
    }

    #[DataProvider('bothPaths')]
    public function testAlterConvertsDatesDuringTheCopy(bool $passthrough): void
    {
        $db = self::engine($passthrough);
        $db->query('CREATE TABLE moments (id INT PRIMARY KEY, a DATETIME(6), b DATETIME(6), c DATETIME(6), d DATE, e TIME(3), f TIMESTAMP(3) NULL)');
        $db->query("INSERT INTO moments VALUES (1,'2024-02-29 23:59:59.5','2024-02-29 23:59:59.999999','2024-02-29 23:59:59.999999',"
            . " '2024-02-29','25:30:30.678','2024-02-29 23:59:59.456'),(2,NULL,NULL,NULL,NULL,NULL,NULL)");
        $db->query('ALTER TABLE moments CHANGE A day DATE, MODIFY b TIME(2), MODIFY c TIMESTAMP(2) NULL,'
            . ' MODIFY d TIME, MODIFY e DATETIME(2), CHANGE f stamp DATETIME(2) AFTER id');
        self::assertSame([
            [1, '2024-02-29 23:59:59.46', '2024-03-01', '24:00:00.00', '2024-03-01 00:00:00.00', '00:00:00', '01:30:30.68'],
            [2, null, null, null, null, null, null],
        ], $db->query('SELECT id, stamp, day, b, c, d, SUBSTRING(e,12) FROM moments ORDER BY id')->rows);
        $db->query("SET sql_mode='STRICT_TRANS_TABLES,TIME_TRUNCATE_FRACTIONAL'");
        $db->query('ALTER TABLE moments MODIFY stamp DATETIME(1), MODIFY b TIME(4), MODIFY day DATETIME(3)');
        self::assertSame([['2024-02-29 23:59:59.4', '24:00:00.0000', '2024-03-01 00:00:00.000']], $db->query('SELECT stamp,b,day FROM moments WHERE id=1')->rows);
        $db->query('ALTER TABLE moments ADD created TIMESTAMP(4) NOT NULL');
        self::assertSame([['0000-00-00 00:00:00.0000']], $db->query('SELECT DISTINCT created FROM moments')->rows);
    }

    public function testAlterConvertsYearsAsNumbersAndPreservesLegacyDates(): void
    {
        $db = self::engine(true);
        $db->query('CREATE TEMPORARY TABLE yy (id INT, a DATE, tm TIME, y INT, d DATETIME(3), c CHAR(5))');
        $db->query("INSERT INTO yy VALUES (1,'2024-01-05','00:00:24',24,'2024-01-05 00:00:00.789','00'),(2,NULL,NULL,NULL,NULL,NULL)");
        self::assertRefused($db, 'ALTER TABLE yy MODIFY a YEAR', [1264, '22003'], "Out of range value: '20240105'");
        $db->query('ALTER TABLE yy MODIFY tm YEAR, MODIFY y YEAR, MODIFY c YEAR');
        self::assertSame([['2024', '2024', '2000'], [null, null, null]], $db->query('SELECT tm,y,c FROM yy ORDER BY id')->rows);
        $db->query("SET sql_mode=''");
        $db->query('ALTER TABLE yy MODIFY d YEAR');
        self::assertSame([['0000']], $db->query('SELECT d FROM yy WHERE id=1')->rows);
        $db->query("UPDATE yy SET a='0000-00-00' WHERE id=1");
        $db->query("SET sql_mode='STRICT_TRANS_TABLES,NO_ZERO_DATE'");
        $db->query('ALTER TABLE yy ADD n INT, CHANGE a other DATE');
        self::assertSame([['0000-00-00']], $db->query('SELECT other FROM yy WHERE id=1')->rows);
    }

    public function testFailedDateConversionsLeaveTheOriginalRowsAndKeys(): void
    {
        $db = self::engine(true);
        $db->query('CREATE TABLE t (dt DATETIME(3) UNIQUE, v VARCHAR(30))');
        $db->query("INSERT INTO t VALUES ('2024-01-05 10:20:30.111','2024-02-29'),('2024-01-05 10:20:31.112','2023-02-29')");
        self::assertRefused($db, 'ALTER TABLE t CHANGE v day DATETIME', [1292, '22007'], "Incorrect datetime value: '2023-02-29'");
        self::assertRefused($db, 'ALTER TABLE t CHANGE dt dd DATE', [1062, '23000'], 'UNIQUE constraint failed: t.dd');
        self::assertSame([
            ['2024-01-05 10:20:30.111', '2024-02-29'], ['2024-01-05 10:20:31.112', '2023-02-29'],
        ], $db->query('SELECT dt,v FROM t ORDER BY dt')->rows);
        $db->query("SET sql_mode=''");
        $db->query('ALTER TABLE t MODIFY v DATETIME');
        self::assertSame([['2024-02-29 00:00:00'], ['0000-00-00 00:00:00']], $db->query('SELECT v FROM t ORDER BY dt')->rows);
    }

    public function testAlterDistinguishesNumericAndTextZeroYears(): void
    {
        $db = self::engine(true);
        $db->query('CREATE TABLE years (id INT, a TIMESTAMP(6) NULL, b VARCHAR(10), c TINYTEXT, d TEXT, e MEDIUMTEXT, f LONGTEXT, n INT)');
        $db->query("INSERT INTO years VALUES (1,'2024-01-05','0','00','000','00000','00',0),(2,NULL,'69','70','1','0000','11',5)");
        self::assertRefused($db, 'ALTER TABLE years MODIFY a YEAR', [1264, '22003'], "Out of range value: '20240105'");
        $db->query('ALTER TABLE years MODIFY b YEAR, MODIFY c YEAR, MODIFY d YEAR, MODIFY e YEAR, MODIFY f YEAR, MODIFY n YEAR');
        self::assertSame([
            ['2000', '2000', '2000', '2000', '2000', '0000'],
            ['2069', '1970', '2001', '0000', '2011', '2005'],
        ], $db->query('SELECT b,c,d,e,f,n FROM years ORDER BY id')->rows);
    }

    #[DataProvider('bothPaths')]
    public function testNumericRangesApplyAfterRoundingAndRejectTheWholeStatement(bool $passthrough): void
    {
        $db = self::engine($passthrough);
        $db->query('CREATE TABLE nums (id INT PRIMARY KEY, s TINYINT, u INT UNSIGNED, n DECIMAL(5,2), us DECIMAL(4,2) UNSIGNED)');
        $db->query('INSERT INTO nums VALUES (1,127,0,999.994,99.99),(2,-128,4294967295,-999.99,0)');
        $db->query('START TRANSACTION');
        foreach ([
            'INSERT INTO nums (id,s) VALUES (3,1),(4,128)' => 's',
            'INSERT INTO nums (id,u) VALUES (3,-1)' => 'u',
            'INSERT INTO nums (id,n) VALUES (3,999.995)' => 'n',
            'INSERT INTO nums (id,us) SELECT 3,-0.01' => 'us',
            'UPDATE nums SET s = s + 1 WHERE id = 1' => 's',
            'INSERT INTO nums (id) VALUES (1) ON DUPLICATE KEY UPDATE u = 4294967296' => 'u',
            'REPLACE INTO nums (id,s) VALUES (2,-129)' => 's',
        ] as $sql => $column) {
            self::assertRefused($db, $sql, [1264, '22003'], "Out of range value for column '$column'");
            self::assertTrue($db->inTransaction());
        }
        self::assertSame([[1, 127, 0, '999.99', '99.99'], [2, -128, 4294967295, '-999.99', '0.00']], self::rows($db, 'SELECT * FROM nums ORDER BY id'));
        $db->query('COMMIT');
        $db->query('ALTER TABLE nums RENAME COLUMN s TO `new s`');
        self::assertRefused($db, 'UPDATE nums SET `new s` = 300', [1264, '22003'], "Out of range value for column 'new s'");
    }

    #[DataProvider('bothPaths')]
    public function testIgnoreAndPermissiveWritesClipNumbersAndKeepNulls(bool $passthrough): void
    {
        $db = self::engine($passthrough);
        $db->query('CREATE TEMPORARY TABLE nums (id INT PRIMARY KEY, s TINYINT, u INT UNSIGNED, n DECIMAL(5,2), us DECIMAL(4,2) UNSIGNED)');
        $db->query("INSERT IGNORE INTO nums VALUES (1,'300','-1',999.995,-1),(2,-200,4294967296,-1000,100),(3,NULL,NULL,NULL,NULL),(4,'5','7','2.3',0)");
        self::assertSame(0, $db->query('UPDATE IGNORE nums SET s = 128, n = 1000 WHERE id = 1')->affectedRows);
        self::assertSame(0, $db->query('INSERT IGNORE INTO nums (id) VALUES (1) ON DUPLICATE KEY UPDATE s = 130, u = -2')->affectedRows);
        $db->query("SET sql_mode = ''");
        $db->query('INSERT INTO nums (id,s,u,n) SELECT 5,-129,4294967296,-1000');
        $db->query('UPDATE nums SET s = 300, u = -2, us = us - 200 WHERE id = 2');
        self::assertSame([
            [1, 127, 0, '999.99', '0.00'], [2, 127, 0, '-999.99', '0.00'], [3, null, null, null, null],
            [4, 5, 7, '2.30', '0.00'], [5, -128, 4294967295, '-999.99', null],
        ], self::rows($db, 'SELECT * FROM nums ORDER BY id'));
    }

    public function testDecimalPrecisionAndScaleAreCheckedBeforeBuildingTheTable(): void
    {
        $db = self::engine(true);
        $db->query('CREATE TABLE nums (d DECIMAL(0,0), a NUMERIC(0) UNSIGNED, b DECIMAL(65,30), f DECIMAL(2,2))');
        foreach ([
            '66,31' => [1425, "Too big scale 31 specified for column 'cost'. Maximum is 30."],
            '66,30' => [1426, "Too-big precision 66 specified for 'cost'. Maximum is 65."],
            '2,4' => [1427, "For float(M,D), double(M,D) or decimal(M,D), M must be >= D (column 'cost')."],
        ] as $size => [$code, $message]) {
            self::assertRefused($db, "CREATE TABLE invalid (cost DECIMAL($size))", [$code, '42000'], $message);
            self::assertRefused($db, "ALTER TABLE nums ADD cost NUMERIC($size)", [$code, '42000'], $message);
        }
        self::assertSame([['nums']], self::rows($db, 'SHOW TABLES'));
        self::assertSame(
            [['decimal(10,0)'], ['decimal(10,0) unsigned'], ['decimal(65,30)'], ['decimal(2,2)']],
            self::rows($db, "SELECT column_type FROM information_schema.columns WHERE table_name = 'nums' ORDER BY ordinal_position"),
        );
        self::assertRefused($db, 'INSERT INTO nums (f) VALUES (-0.995)', [1264, '22003'], "Out of range value for column 'f'");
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
    public function testTextAndBlobLimitsCountBytesButOnlyTextPreservesCharacters(bool $passthrough): void
    {
        $db = self::engine($passthrough);
        $db->query('CREATE TABLE bytes (id INT PRIMARY KEY, a TINYTEXT, b TINYBLOB, c TEXT, d BLOB)');
        $db->query("INSERT INTO bytes VALUES (1, REPEAT('a',255), REPEAT('b',255), REPEAT('c',65535), REPEAT('d',65535))");
        foreach (['a' => "REPEAT('🚀',64)", 'b' => "CONCAT(REPEAT('b',255),' ')", 'c' => "REPEAT('ñ',32768)", 'd' => "REPEAT('d',65536)"] as $name => $value) {
            self::assertRefused($db, "UPDATE bytes SET $name = $value", self::TOO_LONG, "Data too long for column '$name'");
        }
        self::assertSame([[255, 255, 65535, 65535]], self::rows($db, 'SELECT LENGTH(a), LENGTH(b), LENGTH(c), LENGTH(d) FROM bytes'));
        $db->query("INSERT INTO bytes (id,a) VALUES (2, CONCAT(REPEAT('a',255),' '))");
        $db->query("INSERT IGNORE INTO bytes (id,a,b) VALUES (3, REPEAT('🚀',64), REPEAT('🚀',64)), (4, CONCAT('a',CHAR(0),REPEAT('ñ',127)),NULL), (5,NULL,NULL)");
        $db->query("UPDATE IGNORE bytes SET c = REPEAT('ñ',32768), d = REPEAT('d',65536) WHERE id = 1");
        self::assertSame([[65534, 65535]], self::rows($db, 'SELECT LENGTH(c), LENGTH(d) FROM bytes WHERE id = 1'));
        self::assertSame([
            [2, str_repeat('a', 255), null],
            [3, str_repeat('🚀', 63), substr(str_repeat('🚀', 64), 0, 255)],
            [4, "a\0" . str_repeat('ñ', 126), null],
            [5, null, null],
        ], self::rows($db, 'SELECT id, a, b FROM bytes WHERE id > 1 ORDER BY id'));
        $db->query("UPDATE IGNORE bytes SET a = CONCAT(UUID(), REPEAT('🚀',64))");
        self::assertSame([[5, 252]], self::rows($db, 'SELECT COUNT(DISTINCT a), MIN(LENGTH(a)) FROM bytes'));
    }

    #[DataProvider('bothPaths')]
    public function testShorterTextAndBlobColumnsKeepTheOldRowsOnFailure(bool $passthrough): void
    {
        $db = self::engine($passthrough);
        $db->query('CREATE TEMPORARY TABLE sizes (id INT PRIMARY KEY, a TEXT, b BLOB, c MEDIUMTEXT, d MEDIUMBLOB)');
        $db->query("INSERT INTO sizes (id,a,b) VALUES (1,REPEAT('🚀',64),REPEAT('a',256))");
        $alter = 'ALTER TABLE sizes MODIFY a TINYTEXT, MODIFY b TINYBLOB';
        self::assertRefused($db, $alter, self::TOO_LONG, "Data too long for column 'a' at row 1");
        self::assertSame([[256, 256]], self::rows($db, 'SELECT LENGTH(a), LENGTH(b) FROM sizes'));
        $db->query("SET sql_mode = ''");
        $db->query($alter);
        $db->query("INSERT INTO sizes (id,a,b) SELECT 2, REPEAT('é',128), REPEAT('a',300)");
        self::assertSame([[252, 255], [254, 255]], self::rows($db, 'SELECT LENGTH(a), LENGTH(b) FROM sizes ORDER BY id'));
        $limits = ColumnLimits::of($db->pdo(), true, 'sizes');
        self::assertSame(['mysql_cut_text(%s, 16777215)', 'substr(CAST(%s AS BLOB), 1, 16777215)'], [$limits['c'][1], $limits['d'][1]]);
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
        self::assertSame(0, $engine->query("UPDATE t SET name = CONCAT(name, '  ') WHERE id = 3")->affectedRows);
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
    public function testTruncationEvaluatesEachAssignmentOncePerRow(bool $passthrough): void
    {
        $db = self::engine($passthrough);
        $db->query('CREATE TABLE names (id INT PRIMARY KEY, value VARCHAR(36), flag CHAR(1))');
        $db->query('INSERT INTO names (id) VALUES (1), (2), (3)');
        foreach ([
            "UPDATE IGNORE names AS n SET n.value = UUID(), n.flag = CONCAT(GET_LOCK('hit', 0), 'long')",
            "INSERT IGNORE INTO names (id) VALUES (1), (2), (3) ON DUPLICATE KEY UPDATE value = UUID(), flag = CONCAT(GET_LOCK('hit', 0), 'long')",
            "UPDATE names SET value = UUID(), flag = CONCAT(GET_LOCK('hit', 0), '  ')",
        ] as $sql) {
            $db->query($sql);
            self::assertSame([[3, 1, 3]], self::rows($db, 'SELECT COUNT(DISTINCT value), COUNT(DISTINCT flag), RELEASE_ALL_LOCKS() FROM names'), $sql);
            self::assertNull(ColumnLimits::$forgiven);
        }
        foreach (["release_lock('held')", 'release_all_locks()'] as $release) {
            $db->query("SELECT GET_LOCK('held', 0)");
            $db->query("UPDATE names SET flag = CONCAT($release, ' ') WHERE id = 1");
            self::assertSame([['1']], self::rows($db, 'SELECT flag FROM names WHERE id = 1'), $release);
        }
        // A genuine overflow must not run the first assignment a second time either.
        $overflow = "UPDATE names SET flag = CONCAT(GET_LOCK('once', 0), 'long')";
        self::assertRefused($db, $overflow, self::TOO_LONG, "Data too long for column 'flag'");
        self::assertSame([[1]], self::rows($db, 'SELECT RELEASE_ALL_LOCKS()'));
        $db->query("SET sql_mode = ''");
        $db->query($overflow);
        self::assertSame([[3]], self::rows($db, 'SELECT RELEASE_ALL_LOCKS()'));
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
        self::assertSame([[1, 'a', 1], [2, 'b  ', 0]], self::rows($engine, 'SELECT id, code, hits FROM t ORDER BY id'));

        // A retry must give the same count and new id as a single pass.
        $once = self::engine($passthrough);
        $once->query('CREATE TABLE t (id INT AUTO_INCREMENT PRIMARY KEY, code VARCHAR(3) NOT NULL, hits INT NOT NULL DEFAULT 0, UNIQUE KEY code_ux (code))');
        $once->query("INSERT INTO t (code) VALUES ('a')");
        $answer = $once->query("INSERT INTO t (code) VALUES ('a'), ('b  ') ON DUPLICATE KEY UPDATE hits = hits + 1");
        self::assertSame([3, 2], [$answer->affectedRows, $answer->insertId]);
        self::assertSame([$answer->affectedRows, $answer->insertId], [$result->affectedRows, $result->insertId]);
    }

    /** The second run is only for the spaces: what it forgives is forgotten also when it fails for something else. */
    #[DataProvider('bothPaths')]
    public function testNothingIsForgivenAfterASecondRunThatFails(bool $passthrough): void
    {
        $engine = self::withTexts($passthrough);

        // The spaces of the first row are cut the second time, and then the key of the second one is there.
        try {
            $engine->query("INSERT INTO t (id, name) VALUES (1, 'abcde   '), (1, 'x')");
            self::fail('Not refused');
        } catch (QueryException $e) {
            self::assertSame([1062, '23000'], [$e->errno, $e->sqlState]);
        }
        self::assertNull(ColumnLimits::$forgiven);
        self::assertSame([], self::rows($engine, 'SELECT id FROM t'));
    }

    /**
     * Only a statement that writes rows of its own can gain from a second run. SQLite counts the changes that
     * a connection made, also the ones that it undid, so they tell how many times a statement ran: as many as
     * the same one when it fails with another error, which is never run again.
     */
    #[DataProvider('bothPaths')]
    public function testAChangeOfATableIsNotRunAgain(bool $passthrough): void
    {
        $changes = static function (string $type, string $refused, int $error) use ($passthrough): int {
            $engine = self::engine($passthrough);
            $engine->query("CREATE TABLE t (id INT PRIMARY KEY, `replace` $type)");
            $engine->query("INSERT INTO t VALUES (1, 'abcdefgh'), (2, NULL)");
            $before = (int) $engine->pdo()->query('SELECT total_changes()')->fetchColumn();
            try {
                $engine->query($refused);
                self::fail('Not refused: ' . $refused);
            } catch (QueryException $e) {
                self::assertSame($error, $e->errno, $refused);
            }

            return (int) $engine->pdo()->query('SELECT total_changes()')->fetchColumn() - $before;
        };

        self::assertGreaterThan(0, $changes('VARCHAR(10)', 'ALTER TABLE t MODIFY `replace` VARCHAR(2)', 1265));
        self::assertSame($changes('VARCHAR(10)', 'ALTER TABLE t MODIFY `replace` VARCHAR(2)', 1265), $changes('TEXT', 'ALTER TABLE t MODIFY `replace` VARCHAR(2)', 1406));
        self::assertSame(
            $changes('VARCHAR(10)', 'CREATE TABLE u (y VARCHAR(20) NOT NULL) SELECT `replace` AS y FROM t', 1048),
            $changes('VARCHAR(10)', 'CREATE TABLE u (y VARCHAR(2)) SELECT `replace` AS y FROM t WHERE id = 1', 1406),
        );
    }

    /** MySQL has a WITH before an UPDATE, and MariaDB does not. */
    #[DataProvider('bothPaths')]
    public function testEveryStatementThatWritesRowsIsRunAgainForTheSpaces(bool $passthrough): void
    {
        $engine = self::withTexts($passthrough);
        $engine->query("\n INSERT INTO t (id, name) VALUES (1, 'abcde   '), (2, 'b')");
        $engine->query("REPLACE INTO t (id, name) VALUES (2, 'vwxyz   ')");
        $engine->query("INSERT INTO t (id, name) SELECT 3, 'klmno  '");
        self::assertSame([[1, '[abcde]'], [2, '[vwxyz]'], [3, '[klmno]']], self::rows($engine, "SELECT id, CONCAT('[', name, ']') FROM t ORDER BY id"));
        $engine->query("UPDATE t SET name = 'fghij  ' WHERE id = 1");
        $engine->query("WITH c AS (SELECT 2 AS id) UPDATE t SET name = 'pqrst   ' WHERE id IN (SELECT id FROM c)");
        self::assertSame([[1, '[fghij]'], [2, '[pqrst]'], [3, '[klmno]']], self::rows($engine, "SELECT id, CONCAT('[', name, ']') FROM t ORDER BY id"));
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

    #[DataProvider('bothPaths')]
    public function testTruncationWarningsFollowTheInsertListAndCountNullRows(bool $passthrough): void
    {
        $db = self::engine($passthrough);
        $db->query('CREATE TABLE t (v VARCHAR(3), c CHAR(2), b VARBINARY(2))');
        $db->query("INSERT IGNORE INTO t (b,c,v) VALUES ('ab ','def','abcx'), (NULL,'xx  ','abc  '), ('😊',NULL,NULL)");
        $warnings = [
            ['Warning', 1265, "Data truncated for column 'b' at row 1"],
            ['Warning', 1265, "Data truncated for column 'c' at row 1"],
            ['Warning', 1265, "Data truncated for column 'v' at row 1"],
            ['Note', 1265, "Data truncated for column 'v' at row 2"],
            ['Warning', 1265, "Data truncated for column 'b' at row 3"],
        ];
        self::assertSame([], self::rows(self::engine($passthrough), 'SHOW WARNINGS'));
        self::assertSame([], self::rows($db, 'SHOW ERRORS'));
        self::assertSame($warnings, self::rows($db, 'SHOW WARNINGS;'));
        self::assertSame([], self::rows($db, 'SHOW WARNINGS LIMIT 0'));
        self::assertSame([$warnings[1], $warnings[2]], self::rows($db, 'show warnings limit 1, 2'));
        self::assertSame([$warnings[3]], self::rows($db, 'SHOW WARNINGS LIMIT 1 OFFSET 3'));
        $count = $db->query('show count(*) warnings');
        self::assertSame([['@@session.warning_count'], [[5]]], [$count->columns, $count->rows]);
        self::assertSame([[0]], self::rows($db, 'SHOW COUNT(*) ERRORS'));
        self::assertSame([[5, 0, 5]], self::rows($db, 'SELECT @@warning_count, @@error_count, @@session.warning_count'));
        self::assertSame([], self::rows($db, 'SHOW WARNINGS'));
        self::assertSame([['abc', 'de', '6162'], ['abc', 'xx', null], [null, null, 'F09F']], self::rows($db, 'SELECT v,c,HEX(b) FROM t'));
        $db->query("REPLACE INTO t (v,c) VALUES ('ab   ', 'ab  ')");
        self::assertSame([['Note', 1265, "Data truncated for column 'v' at row 1"]], self::rows($db, 'SHOW WARNINGS'));
        $db->query("INSERT INTO t VALUES ('abc','xy','ab')");
        self::assertSame([], self::rows($db, 'SHOW WARNINGS'));
    }

    #[DataProvider('bothPaths')]
    public function testNumbersBecomeTextBeforeTheLengthIsChecked(bool $passthrough): void
    {
        $db = self::engine($passthrough);
        $db->query('CREATE TABLE short_text (v VARCHAR(5))');
        $db->query("INSERT INTO short_text VALUES (1e3), ('1e3'), (01.50), (NULL)");
        self::assertRefused($db, 'INSERT INTO short_text VALUES (100 / 4)', self::TOO_LONG, "Data too long for column 'v'");
        $db->query('INSERT IGNORE INTO short_text VALUES (100 / 4)');
        self::assertSame([['1000'], ['1e3'], ['1.50'], [null], ['25.00']], self::rows($db, 'SELECT v FROM short_text'));
        $db->query('CREATE TABLE numbers (v TEXT, d DECIMAL(8,3), f DOUBLE)');
        $db->query('INSERT INTO numbers VALUES (0.1 + 0.2, 12, 1000)');
        foreach (['d' => '12.000', 'f' => '1000', '1e-8' => '0.00000001', '-1.250' => '-1.250', '(.50)' => '0.50'] as $value => $expected) {
            $sql = "UPDATE numbers SET v = $value";
            self::assertSame(1, $db->query($sql)->affectedRows);
            self::assertSame(0, $db->query($sql)->affectedRows, $sql);
            self::assertSame([[$expected]], self::rows($db, 'SELECT v FROM numbers'));
        }
        $db->query('INSERT INTO numbers (v) SELECT d FROM numbers');
        $db->query('INSERT INTO numbers (v) VALUES (0.1+0.2), (-0.00), (1.234567890123456789), (8/3), (1.0/3.0), (-1 / 3), (100 / 4), (0.5 / 2.5), (1e3 / 2)');
        self::assertSame(
            ['0.50', '12.000', '0.3', '0.00', '1.234567890123456789', '2.666666666', '0.333333333333333333', '-0.333333333', '25.000000000', '0.200000000000000000', '500'],
            array_column(self::rows($db, 'SELECT v FROM numbers'), 0),
        );
    }

    public function testWarningListIsBoundedButItsCountIsNot(): void
    {
        $db = self::engine(true, ['sql_mode' => 'NO_ENGINE_SUBSTITUTION']);
        $db->query('CREATE TABLE t (v VARCHAR(1))');
        $db->query('INSERT INTO t VALUES ' . implode(',', array_fill(0, 70, "('xy')")));
        self::assertCount(64, self::rows($db, 'SHOW WARNINGS'));
        self::assertSame([['Warning', 1265, "Data truncated for column 'v' at row 64"]], self::rows($db, 'SHOW WARNINGS LIMIT 63, 2'));
        self::assertSame([[70]], self::rows($db, 'SHOW COUNT ( * ) WARNINGS'));
        self::assertSame([[70]], self::rows($db, 'SELECT @@local.warning_count AS n'));
        self::assertSame([[0]], self::rows($db, 'SELECT @@warning_count'));
    }

    public function testShowErrorsReturnsTheLastQueryErrorAndPreservesIt(): void
    {
        $db = self::engine(true);
        $db->query('CREATE TABLE t (v VARCHAR(1))');
        self::assertRefused($db, "INSERT INTO t VALUES ('too long')", self::TOO_LONG, "Data too long for column 'v'");
        $error = [['Error', 1406, "Data too long for column 'v'"]];
        self::assertSame($error, self::rows($db, 'SHOW ERRORS LIMIT 1'));
        self::assertSame($error, self::rows($db, 'SHOW WARNINGS'));
        $result = $db->query('SHOW COUNT(*) ERRORS');
        self::assertSame([['@@session.error_count'], [[1]]], [$result->columns, $result->rows]);
        self::assertSame([[1, 1]], self::rows($db, 'SELECT @@session.error_count, @@warning_count'));
        self::assertSame([], self::rows($db, 'SHOW ERRORS'));
        foreach (['SHOW COUNT(*) WARNINGS LIMIT 1', 'SHOW ERRORS LIMIT 1,2 OFFSET 3', 'SELECT @@global.warning_count', 'SELECT @@GLOBAL.error_count'] as $sql) {
            try {
                $db->query($sql);
                self::fail($sql);
            } catch (QueryException $error) {
                self::assertSame(str_starts_with($sql, 'SHOW') ? 1064 : 1238, $error->errno);
                self::assertSame([['Error', $error->errno, $error->getMessage()]], self::rows($db, 'SHOW ERRORS'));
            }
        }
        $db->query('SELECT 1');
        self::assertSame([[0]], self::rows($db, 'SHOW COUNT(*) ERRORS'));
    }

    public function testWhatTheTranslatorWritesIsCutOnlyWhereMysqlCuts(): void
    {
        $varchar = ['COLUMN_NAME' => "t's", 'DATA_TYPE' => 'varchar', 'CHARACTER_MAXIMUM_LENGTH' => '005'];
        $varbinary = ['COLUMN_NAME' => 'v', 'DATA_TYPE' => 'varbinary', 'CHARACTER_MAXIMUM_LENGTH' => '4'];
        $int = ['DATA_TYPE' => 'int', 'CHARACTER_MAXIMUM_LENGTH' => null];

        $char = ['COLUMN_NAME' => 'c', 'DATA_TYPE' => 'char', 'CHARACTER_MAXIMUM_LENGTH' => 3];
        $binary = ['COLUMN_NAME' => 'b', 'DATA_TYPE' => 'binary', 'CHARACTER_MAXIMUM_LENGTH' => 2];
        // What fits is written as it came, and the value is in the statement once.
        $cut = "mysql_store_text(x, 5, 't''s', 'varchar', 1, NULL)";
        $bytes = "CAST(mysql_store_text(x, 4, 'v', 'varbinary', 1, NULL) AS BLOB)";

        self::assertSame("mysql_store_text(CAST(x AS TEXT), 5, 't''s', 'varchar', 0, NULL)", ColumnLimits::cut('CAST(x AS TEXT)', $varchar, true));
        self::assertSame("mysql_store_text(CAST(x AS TEXT), 5, 't''s', 'varchar', 1, NULL)", ColumnLimits::cut('CAST(x AS TEXT)', $varchar, false));
        self::assertSame("mysql_store_text(x, 3, 'c', 'char', 1, NULL)", ColumnLimits::cut('x', $char, false));
        self::assertSame($bytes, ColumnLimits::cut('x', $varbinary, false));
        self::assertSame("CAST(mysql_store_text(x, 2, 'b', 'binary', 1, NULL) AS BLOB)", ColumnLimits::cut('x', $binary, false));
        self::assertSame('MAX(-2147483648, MIN(2147483647, x))', ColumnLimits::cut('x', $int, false));
        self::assertSame('x', ColumnLimits::cut('x', ['DATA_TYPE' => 'longtext', 'CHARACTER_MAXIMUM_LENGTH' => '4294967295'], false));

        try {
            ColumnLimits::$forgiven = ColumnLimits::SPACES;
            self::assertSame("mysql_store_text(x, 5, 't''s', 'varchar', 0, NULL)", ColumnLimits::cut('x', $varchar, true));
            self::assertSame("mysql_store_text(x, 3, 'c', 'char', 0, NULL)", ColumnLimits::cut('x', $char, true));
            self::assertSame('x', ColumnLimits::cut('x', $varbinary, true));
            self::assertSame('x', ColumnLimits::cut('x', $binary, true));
            self::assertSame('x', ColumnLimits::cut('x', $int, true));
            self::assertSame($cut, ColumnLimits::cut('x', $varchar, false));
            ColumnLimits::$forgiven = ColumnLimits::EVERYTHING;
            self::assertSame($cut, ColumnLimits::cut('x', $varchar, true));
            self::assertSame($bytes, ColumnLimits::cut('x', $varbinary, true));
            self::assertSame('MAX(-2147483648, MIN(2147483647, CAST(x AS NUMERIC)))', ColumnLimits::cut('x', $int, true));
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
            'v' => ['length(%s) <= 30', 'substr(%s, 1, 30)', 'varchar', 0.0, 30.0],
            'c' => ['length(%s) <= 4', 'substr(%s, 1, 4)', 'char', 0.0, 4.0],
            'vb' => ['length(CAST(%s AS BLOB)) <= 6', 'substr(CAST(%s AS BLOB), 1, 6)', 'varbinary', 0.0, 6.0],
            'b' => ['length(CAST(%s AS BLOB)) <= 2', 'substr(CAST(%s AS BLOB), 1, 2)', 'binary', 0.0, 2.0],
            'body' => ['length(CAST(%s AS BLOB)) <= 65535', 'mysql_cut_text(%s, 65535)', 'text', 0.0, 65535.0],
            'tiny' => ['length(CAST(%s AS BLOB)) <= 255', 'mysql_cut_text(%s, 255)', 'tinytext', 0.0, 255.0],
            'raw' => ['length(CAST(%s AS BLOB)) <= 65535', 'substr(CAST(%s AS BLOB), 1, 65535)', 'blob', 0.0, 65535.0],
            't1' => ['%s BETWEEN -128 AND 127', 'MAX(-128, MIN(127, %s))', 'tinyint', -128.0, 127.0],
            't2' => ['%s BETWEEN 0 AND 255', 'MAX(0, MIN(255, %s))', 'tinyint', 0.0, 255.0],
            's1' => ['%s BETWEEN -32768 AND 32767', 'MAX(-32768, MIN(32767, %s))', 'smallint', -32768.0, 32767.0],
            's2' => ['%s BETWEEN 0 AND 65535', 'MAX(0, MIN(65535, %s))', 'smallint', 0.0, 65535.0],
            'm1' => ['%s BETWEEN -8388608 AND 8388607', 'MAX(-8388608, MIN(8388607, %s))', 'mediumint', -8388608.0, 8388607.0],
            'm2' => ['%s BETWEEN 0 AND 16777215', 'MAX(0, MIN(16777215, %s))', 'mediumint', 0.0, 16777215.0],
            'i1' => ['%s BETWEEN -2147483648 AND 2147483647', 'MAX(-2147483648, MIN(2147483647, %s))', 'int', -2147483648.0, 2147483647.0],
            'i2' => ['%s BETWEEN 0 AND 4294967295', 'MAX(0, MIN(4294967295, %s))', 'int', 0.0, 4294967295.0],
            'flag' => ['%s BETWEEN -128 AND 127', 'MAX(-128, MIN(127, %s))', 'tinyint', -128.0, 127.0],
            'big' => ['%s BETWEEN 0 AND 9223372036854775807', 'MAX(0, MIN(9223372036854775807, %s))', 'bigint', 0.0, 9223372036854775807.0],
            'd1' => ['CAST(mysql_round(CAST(%s AS TEXT), CAST(2 AS TEXT)) AS NUMERIC) BETWEEN -999.99 AND 999.99', 'MAX(-999.99, MIN(999.99, %s))', 'decimal', -999.99, 999.99, 2],
            'd2' => ['CAST(mysql_round(CAST(%s AS TEXT), CAST(2 AS TEXT)) AS NUMERIC) BETWEEN 0 AND 999.99', 'MAX(0, MIN(999.99, %s))', 'decimal', 0.0, 999.99, 2],
            'd3' => ['CAST(mysql_round(CAST(%s AS TEXT), CAST(0 AS TEXT)) AS NUMERIC) BETWEEN -999. AND 999.', 'MAX(-999., MIN(999., %s))', 'decimal', -999.0, 999.0, 0],
            'd4' => ['CAST(mysql_round(CAST(%s AS TEXT), CAST(2 AS TEXT)) AS NUMERIC) BETWEEN -.99 AND .99', 'MAX(-.99, MIN(.99, %s))', 'decimal', -0.99, 0.99, 2],
        ], ColumnLimits::of($engine->pdo(), false, 'T'));
        self::assertSame([], ColumnLimits::of($engine->pdo(), false, 'nothing'));
        // The translator writes about the temporary tables once there is one.
        self::assertSame([], ColumnLimits::of($engine->pdo(), true, 't'));
        $engine->query('CREATE TEMPORARY TABLE t (id INT, label VARCHAR(2))');
        self::assertSame(['id', 'label'], array_keys(ColumnLimits::of($engine->pdo(), true, 't')));
        self::assertCount(21, ColumnLimits::of($engine->pdo(), false, 't'));
    }

    #[DataProvider('bothPaths')]
    public function testAlterCountsOnlyCopies(bool $passthrough): void
    {
        $db = self::engine($passthrough);
        $db->query('CREATE TABLE docs (id INT AUTO_INCREMENT PRIMARY KEY, n INT, txt VARCHAR(10), raw VARBINARY(254),'
            . ' tag VARCHAR(10), code CHAR(4), balance DECIMAL(6,2), KEY tag_ix (id, tag)) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci');
        $db->query("INSERT INTO docs (n,txt,raw,tag) VALUES (1,'one','a','A'), (2,'two','b','B')");
        foreach ([
            'MODIFY n INT' => 0,
            'MODIFY n INT(7) NOT NULL' => 0,
            'MODIFY n INT UNSIGNED NOT NULL' => 2,
            'MODIFY n INT NULL' => 2,
            'CHANGE N amount INT AFTER txt' => 0,
            'CHANGE amount total BIGINT' => 2,
            'MODIFY total BIGINT, ADD COLUMN extra INT' => 0,
            'MODIFY txt VARCHAR(63)' => 0,
            'MODIFY txt VARCHAR(64)' => 2,
            'MODIFY txt VARCHAR(90)' => 0,
            'MODIFY txt VARCHAR(89)' => 2,
            'MODIFY txt VARCHAR(89) COLLATE utf8mb4_bin' => 0,
            'MODIFY tag VARCHAR(10) COLLATE utf8mb4_bin' => 2,
            'MODIFY raw VARBINARY(255)' => 0,
            'MODIFY raw VARBINARY(256)' => 2,
            'MODIFY raw VARBINARY(300)' => 0,
            'MODIFY raw VARBINARY(13)' => 2,
            'MODIFY code CHAR(4) CHARACTER SET latin1' => 2,
            'MODIFY code CHAR(4) CHARACTER SET utf8mb4' => 2,
            'MODIFY code CHAR(5)' => 2,
            'MODIFY balance DECIMAL(7,2), MODIFY code CHAR(3)' => 2,
            'ADD CONSTRAINT ok CHECK (total > 0) NOT ENFORCED' => 0,
            'ALTER CHECK ok ENFORCED' => 2,
            'ALTER CHECK ok NOT ENFORCED' => 0,
            'DROP CHECK ok' => 0,
            'ADD CHECK (total >= 0)' => 2,
            'MODIFY total BIGINT, ALGORITHM=INPLACE' => 0,
            'MODIFY total BIGINT, ALGORITHM=copy' => 2,
        ] as $clause => $expected) {
            $result = $db->query("ALTER TABLE docs $clause");
            self::assertSame([$expected, 0], [$result->affectedRows, $result->insertId], $clause);
            self::assertSame([[$expected]], self::rows($db, 'SELECT ROW_COUNT()'), $clause);
        }
        $db->query('CREATE TEMPORARY TABLE docs (n INT)');
        self::assertSame(0, $db->query('ALTER TABLE docs MODIFY n BIGINT')->affectedRows);
        $db->query('INSERT INTO docs VALUES (4), (5), (6)');
        self::assertSame(3, $db->query('ALTER TABLE docs CHANGE n label BIGINT')->affectedRows);
        $db->query('DROP TEMPORARY TABLE docs');
        self::assertSame([[1, 1], [2, 2]], self::rows($db, 'SELECT id, total FROM docs ORDER BY id'));
        self::assertSame(3, $db->query('INSERT INTO docs (total) VALUES (3)')->insertId);
    }

    public function testACopyAfterSeveralMetadataOnlyChangesStillCounts(): void
    {
        $db = self::engine(true);
        $db->query("CREATE TABLE sample (n INT, msg VARCHAR(4), state ENUM('a','b'), MixedCase INT)");
        $db->query("INSERT INTO sample VALUES (1,'yes','b',9)");
        self::assertSame(1, $db->query('ALTER TABLE sample ADD COLUMN extra INT FIRST, MODIFY n INT(7), MODIFY msg VARCHAR(5),'
            . " MODIFY state ENUM('a','b','c'), MODIFY MixedCase BIGINT")->affectedRows);
        self::assertSame(1, $db->query("ALTER TABLE sample MODIFY state ENUM('b','a','c')")->affectedRows);
        self::assertSame([[null, 1, 'yes', 'b', 9]], self::rows($db, 'SELECT * FROM sample'));
    }

    public function testExtendingAListOnlyCountsRowsWhenItNeedsMoreBytes(): void
    {
        $db = self::engine(true);
        foreach (['enum' => [3 => 0, 255 => 0, 256 => 1, 257 => 0], 'set' => [3 => 0, 8 => 0, 9 => 1, 16 => 0, 17 => 1, 32 => 1, 33 => 1, 41 => 0, 64 => 0]] as $type => $sizes) {
            $db->query("CREATE TABLE choices (id INT PRIMARY KEY, v $type('v1','v2'))");
            $db->query("INSERT INTO choices VALUES (1,'v1')");
            foreach ($sizes as $length => $expected) {
                $values = implode(',', array_map(static fn (int $n): string => "'v$n'", range(1, $length)));
                self::assertSame($expected, $db->query("ALTER TABLE choices MODIFY v $type($values)")->affectedRows, "$type $length");
            }
            self::assertSame(1, $db->query("ALTER TABLE choices MODIFY v $type('v2','v1')")->affectedRows);
            $db->query('DROP TABLE choices');
        }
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

    /** @return iterable<string, array{string, string, string, bool, 4?: float}> */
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
        yield 'what is rounded to the largest DECIMAL(4,2)' => ['DECIMAL(10,4)', '99.994', 'DECIMAL(4,2)', true, 99.99];
        yield 'what is rounded to more than a DECIMAL(4,2)' => ['DECIMAL(10,4)', '99.996', 'DECIMAL(4,2)', false];
        yield 'more than a DECIMAL(4,2)' => ['DECIMAL(10,4)', '100', 'DECIMAL(4,2)', false];
        yield 'the smallest DECIMAL(4,2)' => ['DECIMAL(10,4)', '-99.99', 'DECIMAL(4,2)', true];
        yield 'less than a DECIMAL(4,2)' => ['DECIMAL(10,4)', '-100', 'DECIMAL(4,2)', false];
        yield 'what is rounded to more than a DECIMAL(3,1)' => ['DECIMAL(10,4)', '99.99', 'DECIMAL(3,1)', false];
        yield 'the largest DECIMAL without decimals' => ['DECIMAL(10,4)', '999.4', 'DECIMAL(3,0)', true, 999.0];
        yield 'more than a DECIMAL without decimals' => ['DECIMAL(10,4)', '999.6', 'DECIMAL(3,0)', false];
        yield 'the largest DECIMAL with nothing but decimals' => ['DECIMAL(10,4)', '0.994', 'DECIMAL(2,2)', true, 0.99];
        yield 'more than a DECIMAL with nothing but decimals' => ['DECIMAL(10,4)', '-0.996', 'DECIMAL(2,2)', false];
        yield 'a negative number is not a DECIMAL UNSIGNED' => ['DECIMAL(10,4)', '-0.01', 'DECIMAL(4,2) UNSIGNED', false];
        yield 'what is rounded to zero is not negative' => ['DECIMAL(10,4)', '-0.001', 'DECIMAL(4,2) UNSIGNED', true, 0.0];
    }

    #[DataProvider('numbers')]
    public function testANumberTypeIsNotMadeSmallerThanWhatItHolds(string $from, string $value, string $to, bool $fits, ?float $rounded = null): void
    {
        foreach ([true, false] as $passthrough) {
            $engine = self::engine($passthrough);
            $engine->query("CREATE TABLE t (id INT PRIMARY KEY, n $from)");
            $engine->query("INSERT INTO t VALUES (1, NULL), (2, 0), (3, $value)");
            $type = "SELECT COLUMN_TYPE FROM information_schema.columns WHERE table_name = 't' AND COLUMN_NAME = 'n'";
            // The number that is kept, and not the digits of the scale that a DECIMAL shows.
            $kept = 'SELECT id, n + 0e0 FROM t ORDER BY id';
            $before = [self::rows($engine, $kept), self::rows($engine, $type)];

            if ($fits) {
                $engine->query("ALTER TABLE t MODIFY n $to");
                if ($rounded !== null) {
                    $before[0][2][1] = $rounded;
                }
                self::assertSame($before[0], self::rows($engine, $kept));
            } else {
                self::assertRefused($engine, "ALTER TABLE t MODIFY n $to", [1264, '22003'], "Out of range value for column 'n' at row 3");
                self::assertSame($before, [self::rows($engine, $kept), self::rows($engine, $type)]);
            }
        }
    }

    #[DataProvider('bothPaths')]
    public function testFewerDecimalPlacesRoundStoredValuesEvenWithAWiderRange(bool $passthrough): void
    {
        foreach (['STRICT_TRANS_TABLES', 'NO_ENGINE_SUBSTITUTION'] as $mode) {
            $db = self::engine($passthrough, ['sql_mode' => $mode]);
            $db->query('CREATE TABLE prices (id INT PRIMARY KEY, p DECIMAL(6,3), q DECIMAL(6,3))');
            $db->query('INSERT INTO prices VALUES (1, 1.005, -1.5), (2, -2.675, 1.5), (3, NULL, NULL), (4, 999.995, 0.1)');
            $db->query('ALTER TABLE prices CHANGE p amount DECIMAL(7,2), MODIFY q DECIMAL(7,0)');
            self::assertSame([[1.01, -2.0], [-2.68, 2.0], [null, null], [1000.0, 0.0]], self::rows($db, 'SELECT amount + 0e0, q + 0e0 FROM prices ORDER BY id'));
            $db->query('CREATE TEMPORARY TABLE amounts (price DECIMAL(6,3) UNIQUE)');
            $db->query('INSERT INTO amounts VALUES (1.001), (1.002)');
            self::assertRefused($db, 'ALTER TABLE amounts MODIFY price DECIMAL(7,2)', [1062, '23000'], 'UNIQUE constraint failed: amounts.price');
            self::assertSame([['1.001'], ['1.002']], self::rows($db, 'SELECT price FROM amounts ORDER BY price'));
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
            [[1, 'abcde', 'C3B1C3', 'ab', 127, '99.99', 0], [2, 'ñandúes', null, null, -128, '-99.99', 65535], [3, 'ab', '6162', 'ab', 5, '1.50', 5]],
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
        self::assertSame(
            [['id', 'int', 'NO', 'PRI', null, ''], ['name', 'varchar(5)', 'NO', 'MUL', 'x', ''], ['c', 'char(3)', 'YES', '', null, ''], ['vb', 'varbinary(4)', 'YES', '', null, ''],
                ['b', 'binary(2)', 'YES', '', null, ''], ['n', 'int', 'YES', '', null, ''], ['body', 'text', 'YES', '', null, '']],
            self::rows($engine, 'SHOW COLUMNS FROM t'),
        );
        self::assertSame([['PRIMARY', 'id'], ['name_ix', 'name']], array_map(static fn (array $row): array => [$row[2], $row[4]], self::rows($engine, 'SHOW INDEX FROM t')));
        self::assertSame([], self::rows($engine, 'SHOW TRIGGERS'));
        self::assertSame([], self::rows($engine, 'SELECT * FROM information_schema.TRIGGERS'));
        self::assertSame([], self::rows($engine, 'SELECT * FROM information_schema.CHECK_CONSTRAINTS'));
        self::assertSame([['PRIMARY', 'PRIMARY KEY']], self::rows($engine, "SELECT CONSTRAINT_NAME, CONSTRAINT_TYPE FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_NAME = 't'"));
        // The lengths are in the table that SQLite has, and nowhere else.
        $made = static fn (): string => (string) $engine->pdo()->query("SELECT group_concat(sql, '') FROM sqlite_master WHERE sql IS NOT NULL AND name NOT LIKE '\_%' ESCAPE '\'")->fetchColumn();
        preg_match_all('~ CHECK .+?\)(?=,?\n)~', $made(), $checks);
        self::assertSame(
            [' CHECK (+`id` BETWEEN -2147483648 AND 2147483647)', ' CHECK (length(`name`) <= 5)', ' CHECK (length(`c`) <= 3)', ' CHECK (length(CAST(`vb` AS BLOB)) <= 4)', ' CHECK (length(CAST(`b` AS BLOB)) <= 2)',
                ' CHECK (+`n` BETWEEN -2147483648 AND 2147483647)', ' CHECK (length(CAST(`body` AS BLOB)) <= 65535)'],
            $checks[0],
        );
        self::assertStringNotContainsString('TRIGGER', $made());
        // A table without such columns has none.
        $engine->query('ALTER TABLE t DROP COLUMN name, DROP COLUMN c, DROP COLUMN vb, DROP COLUMN b, DROP COLUMN body, MODIFY id BIGINT, MODIFY n BIGINT');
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

    /** MySQL looks at the rows when a table gets a CHECK constraint. */
    #[DataProvider('bothPaths')]
    public function testANewCheckConstraintLooksAtTheRows(bool $passthrough): void
    {
        $engine = self::withTexts($passthrough);
        $engine->query('INSERT INTO t (id, n) VALUES (1, -5)');

        try {
            $engine->query("alter table t\n add constraint positive check (n > 0)");
            self::fail('Not refused');
        } catch (QueryException $e) {
            self::assertStringContainsString("Check constraint 'positive' is violated.", $e->getMessage());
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
            foreach (['named', 'moved', 'tidied', 'mended'] as $table) {
                $engine->query("CREATE TABLE $table (id INT PRIMARY KEY, name VARCHAR(5))");
            }
            // The tables as that version wrote them for SQLite.
            $pdo = $engine->pdo();
            $written = $pdo->query("SELECT sql FROM sqlite_master WHERE tbl_name <> 'made' AND name NOT LIKE '\_%' ESCAPE '\' AND sql IS NOT NULL ORDER BY type DESC")->fetchAll(\PDO::FETCH_COLUMN);
            $pdo->exec('DROP TABLE old; DROP TABLE named; DROP TABLE moved; DROP TABLE tidied; DROP TABLE mended');
            foreach ($written as $sql) {
                $pdo->exec((string) preg_replace('~ CHECK \((?:length\(`\w+`\) <= 5|\+`\w+` BETWEEN -2147483648 AND 2147483647)\)~', '', $sql));
            }
            self::assertSame(['made'], $pdo->query("SELECT name FROM sqlite_master WHERE sql LIKE '%CHECK%' AND name NOT LIKE '\_%' ESCAPE '\'")->fetchAll(\PDO::FETCH_COLUMN));
            self::assertSame(6, (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name NOT LIKE '\_%' ESCAPE '\'")->fetchColumn());
            self::assertSame(2, (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE tbl_name = 'old' AND sql IS NOT NULL")->fetchColumn());
            unset($engine, $pdo);

            $engine = self::engine($passthrough, [], $file);
            $engine->query("INSERT INTO old (id, name) VALUES (1, 'much too long'), (2, 'ok')");
            $engine->query("UPDATE old SET name = 'even longer than before', n = 1 WHERE id = 2");
            // What MySQL cuts is cut for this table too: the translator does it, and not the constraint.
            $engine->query("INSERT IGNORE INTO old (id, name) VALUES (3, 'ignored long one')");
            self::assertSame([['ignor']], self::rows($engine, 'SELECT name FROM old WHERE id = 3'));
            $engine->query('DELETE FROM old WHERE id = 3');
            // The other tables of the file are checked, also after it is opened again.
            $engine->query("INSERT INTO made (id, name) VALUES (1, 'abcde')");
            self::assertRefused($engine, "INSERT INTO made (id, name) VALUES (2, 'abcdef')", self::TOO_LONG, "Data too long for column 'name'");
            self::assertRefused($engine, "UPDATE made SET name = 'abcdef'", self::TOO_LONG, "Data too long for column 'name'");

            // A table that gets another name, or is made again, keeps what it has, and from then on what is written to it is checked.
            foreach ([
                'RENAME TABLE named TO named_again' => ['named', 'named_again', []],
                'ALTER TABLE moved RENAME TO moved_again' => ['moved', 'moved_again', []],
                'OPTIMIZE TABLE tidied' => ['tidied', 'tidied', [['status', 'OK']]],
                'REPAIR TABLE mended' => ['mended', 'mended', [['status', 'OK']]],
            ] as $sql => [$from, $to, $answer]) {
                $engine->query("INSERT INTO $from (id, name) VALUES (1, 'much too long')");
                self::assertSame($answer, array_map(static fn (array $row): array => array_slice($row, 2), self::rows($engine, $sql)), $sql);
                self::assertSame([[1, 'much too long']], self::rows($engine, "SELECT * FROM $to"));
                self::assertRefused($engine, "INSERT INTO $to (id, name) VALUES (2, 'abcdef')", self::TOO_LONG, "Data too long for column 'name'");
            }

            // So does a change that does not touch the column.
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
            // CHECK TABLE is about the file, as in MySQL, and not about what the rows hold. SQLite tells of them.
            self::assertSame([['status', 'OK']], array_map(static fn (array $row): array => array_slice($row, 2), self::rows($engine, 'CHECK TABLE older')));
            self::assertContains('CHECK constraint failed in older', $engine->pdo()->query('PRAGMA integrity_check')->fetchAll(\PDO::FETCH_COLUMN));
            // A legacy text can stay, but a new application constraint still has to hold.
            $engine->query('ALTER TABLE older ADD COLUMN `check` INT, ADD CONSTRAINT positive CHECK (n > 0)');
            self::assertRefused($engine, 'ALTER TABLE older ADD CONSTRAINT negative CHECK (n < 0)', [3819, 'HY000'], "Check constraint 'negative' is violated.");
            $engine->query('ALTER TABLE older ADD CONSTRAINT negative CHECK (n < 0) NOT ENFORCED');
            $engine->query('ALTER TABLE older ALTER CHECK positive NOT ENFORCED');
            $engine->query('ALTER TABLE older DROP CHECK negative, DROP CHECK positive, DROP COLUMN `check`');
            // A longer type, another name or another case of it do not look at the rows, in either mode.
            foreach (['STRICT_TRANS_TABLES', ''] as $mode) {
                $engine->query("SET sql_mode = '$mode'");
                $engine->query('ALTER TABLE older MODIFY name VARCHAR(6)');
                $engine->query('ALTER TABLE older CHANGE name `full name` VARCHAR(6)');
                $engine->query('ALTER TABLE OLDER CHANGE `FULL NAME` name VARCHAR(6), MODIFY CODE VARCHAR(5)');
                self::assertSame([[1, 'much too long', 'abcde'], [2, 'even longer than before', 'abcde']], self::rows($engine, 'SELECT id, name, code FROM older ORDER BY id'));
            }
            // A shorter one is refused while it holds more.
            $engine->query("SET sql_mode = 'STRICT_TRANS_TABLES'");
            self::assertRefused($engine, 'ALTER TABLE older CHANGE name title VARCHAR(5)', [1265, '01000'], "Data truncated for column 'title' at row 1");
            self::assertRefused($engine, 'ALTER TABLE older MODIFY NAME CHAR(5)', [1406, '22001'], "Data too long for column 'NAME' at row 1");
            $engine->query('ALTER TABLE older MODIFY name TEXT');
            self::assertSame([[1, 'much too long'], [2, 'even longer than before']], self::rows($engine, 'SELECT id, name FROM older ORDER BY id'));
            // When the mode is not strict, it cuts them.
            $engine->query("SET sql_mode = ''");
            $engine->query('ALTER TABLE older MODIFY name VARCHAR(4), MODIFY code VARCHAR(2)');
            self::assertSame([[1, 'much', 'ab'], [2, 'even', 'ab']], self::rows($engine, 'SELECT id, name, code FROM older ORDER BY id'));
            self::assertSame('0', (string) $engine->pdo()->query('PRAGMA ignore_check_constraints')->fetchColumn());
        } finally {
            unset($engine, $pdo);
            unlink($file);
        }
    }

    /**
     * SQLite cuts a text at its first NUL character when it takes a part of it, so what fits is written as it
     * came: a PHP object with a private property has two of them when it is serialized.
     */
    #[DataProvider('bothPaths')]
    public function testATextWithANulCharacterIsWrittenWholeWhereItFits(bool $passthrough): void
    {
        $object = serialize(new Secret(7));
        self::assertSame(2, substr_count($object, "\0"));
        [$text, $hex] = [SqlScanner::quote($object), strtoupper(bin2hex($object))];
        $create = 'CREATE TABLE t (id INT PRIMARY KEY, name VARCHAR(100), token VARCHAR(10), c CHAR(10), vb VARBINARY(10))';
        $shown = 'SELECT id, HEX(name), HEX(token), HEX(c), HEX(vb) FROM t ORDER BY id';

        // What MySQL cuts when the mode is not strict, and with IGNORE.
        foreach (['NO_ENGINE_SUBSTITUTION' => ['INSERT', 'UPDATE'], 'STRICT_TRANS_TABLES' => ['INSERT IGNORE', 'UPDATE IGNORE']] as $mode => [$insert, $update]) {
            $engine = self::engine($passthrough, ['sql_mode' => $mode]);
            $engine->query($create);
            $engine->query("$insert INTO t (id, name, token, c, vb) VALUES (1, $text, 'x\\0yz', 'p\\0q', 'r\\0s'), (2, 'a', 'b', 'c', 'd')");
            $engine->query("$update t SET name = $text, token = 'x\\0yz', c = 'p\\0q', vb = 'r\\0s' WHERE id = 2");
            // One that is too long before its NUL character is cut as any other.
            $engine->query("$insert INTO t (id, token, vb) VALUES (3, 'abcdefghijkl\\0xyz', 'abcdefghi\\0xyz')");
            self::assertSame(
                [[1, $hex, '7800797A', '700071', '720073'], [2, $hex, '7800797A', '700071', '720073'], [3, null, '6162636465666768696A', null, '61626364656667686900']],
                self::rows($engine, $shown),
                $mode,
            );
            $read = unserialize(self::rows($engine, 'SELECT name FROM t WHERE id = 2')[0][0]);
            self::assertInstanceOf(Secret::class, $read);
            self::assertSame(7, $read->value());
        }

        // And the statement that is run again for the spaces of another column.
        $engine = self::engine($passthrough);
        $engine->query($create);
        $engine->query("INSERT INTO t (id, name, token, c) VALUES (1, $text, 'abcdefghij   ', 'p\\0q'), (2, 'a', 'b', 'c')");
        $engine->query("UPDATE t SET token = 'abcdefghij   ', name = $text, c = 'p\\0q' WHERE id = 2");
        self::assertSame([[1, $hex, '6162636465666768696A', '700071', null], [2, $hex, '6162636465666768696A', '700071', null]], self::rows($engine, $shown));
        self::assertRefused($engine, "INSERT INTO t (id, token) VALUES (3, 'abcdefghijkl\\0xyz')", self::TOO_LONG, "Data too long for column 'token'");
        self::assertRefused($engine, "INSERT INTO t (id, token) VALUES (3, 'ab\\0cdefghijklmnop')", self::TOO_LONG, "Data too long for column 'token'");
    }

    #[DataProvider('bothPaths')]
    public function testTheLengthAndTheCutIncludeTextAfterNul(bool $passthrough): void
    {
        $db = self::engine($passthrough);
        $db->query('CREATE TABLE t (id INT PRIMARY KEY, label VARCHAR(4), c CHAR(3))');
        self::assertRefused($db, "INSERT INTO t (id, label) VALUES (1,'ok'),(2,CONCAT('é',CHAR(0),'😀xy'))", self::TOO_LONG, "Data too long for column 'label'");
        self::assertSame([], self::rows($db, 'SELECT id FROM t'));
        $db->query("INSERT INTO t VALUES (1,'é\\0😀x  ','a\\0b')");
        self::assertRefused($db, "UPDATE t SET c='x\\0\\0y'", self::TOO_LONG, "Data too long for column 'c'");
        self::assertSame([["é\0😀x", "a\0b"]], self::rows($db, 'SELECT label,c FROM t'));
        self::assertRefused($db, 'UPDATE t SET c = label', self::TOO_LONG, "Data too long for column 'c'");
        $db->query("UPDATE IGNORE t SET label='\\0字\\0bc',c='a\\0😀b'");
        self::assertSame([["\0字\0b", "a\0😀"]], self::rows($db, 'SELECT label,c FROM t'));
        $db->query("INSERT INTO t VALUES (3,'é\\0😀x',NULL)");
        self::assertSame([["é\0😀x"]], self::rows($db, 'SELECT label FROM t WHERE id=3'));

        $db->query("SET sql_mode=''");
        $db->query("INSERT INTO t VALUES (2,CONCAT('é',CHAR(0),'😀xy'),NULL)");
        self::assertSame([["é\0😀x", null]], self::rows($db, 'SELECT label,c FROM t WHERE id=2'));
    }

    #[DataProvider('bothPaths')]
    public function testLaterAssignmentsReadTheStoredCharacters(bool $passthrough): void
    {
        $db = self::engine($passthrough);
        $db->query("CREATE TABLE t (id INT PRIMARY KEY, title VARCHAR(4) DEFAULT 'v ', code CHAR(4) DEFAULT 'c  ', body TEXT, copied TEXT)");
        $db->query('INSERT INTO t (id) VALUES (1)');
        $read = 'SELECT title, code, body, copied FROM t';
        self::assertSame([['v ', 'c', null, null]], self::rows($db, $read));
        $sql = "UPDATE IGNORE t SET title=CONCAT('long', title), code='a   ', body=title, copied=code";
        self::assertSame(1, $db->query($sql)->affectedRows);
        self::assertSame([['long', 'a', 'long', 'a']], self::rows($db, $read));
        self::assertSame(0, $db->query($sql)->affectedRows);
        self::assertSame(0, $db->query("UPDATE t SET code='a '")->affectedRows);
        $db->query("UPDATE t SET title='b    ', body=title, code=NULL, copied=code");
        self::assertSame([['b   ', null, 'b   ', null]], self::rows($db, $read));
        $db->query("SET sql_mode=''");
        $db->query("UPDATE t SET title='a\\0bcx', code='Å😊  x', body=title, copied=CONCAT(code,'!')");
        self::assertSame([["a\0bc", 'Å😊', "a\0bc", 'Å😊!']], self::rows($db, $read));
        $db->query('ALTER TABLE t MODIFY title VARCHAR(2)');
        $db->query("UPDATE t SET title='åéx', body=title");
        self::assertSame([['åé', 'åé']], self::rows($db, 'SELECT title, body FROM t'));
    }

    public function testCharRechecksSpacesForEveryLiteralOfTheSameShape(): void
    {
        $db = self::engine(true);
        $db->query('CREATE TABLE t (id INT PRIMARY KEY, c CHAR(3), v VARCHAR(3))');
        $db->query("INSERT INTO t (id,c,v) VALUES (1,'a','a ')");
        $db->query("INSERT INTO t (id,c,v) VALUES (2,'b ','b ')");
        $db->query("UPDATE t SET c='x' WHERE id=1");
        $db->query("UPDATE t SET c='y ' WHERE id=2");
        self::assertSame(2, $db->stats()['direct']);
        self::assertSame([['x', 'a '], ['y', 'b ']], self::rows($db, 'SELECT c,v FROM t ORDER BY id'));
        self::assertSame(1, $db->query("UPDATE t SET c='z\\t ' WHERE id=1")->affectedRows);
        self::assertSame([["z\t"]], self::rows($db, 'SELECT c FROM t WHERE id=1'));
    }

    public function testTextAssignmentsFromAnotherColumnAreMeasuredEvenOnAPlainUpdate(): void
    {
        $db = self::engine(true);
        $db->query('CREATE TABLE t (id INT PRIMARY KEY, label VARCHAR(3), c CHAR(3), body TEXT)');
        $db->query("INSERT INTO t VALUES (1,'x','y','a\\0bc')");
        $db->query("UPDATE t SET label='new', c='abc'");
        $db->query('UPDATE t SET label=123, c=456');
        $db->query('UPDATE t SET label=`LABEL`, c=c');
        $db->query("UPDATE t SET body=CONCAT(body,'d')");
        self::assertSame(3, $db->stats()['direct']);
        self::assertRefused($db, 'UPDATE t SET label=body', self::TOO_LONG, "Data too long for column 'label'");
        self::assertRefused($db, 'UPDATE t SET c=body', self::TOO_LONG, "Data too long for column 'c'");
        self::assertSame([['123', '456']], self::rows($db, 'SELECT label,c FROM t'));
    }

    public function testAnUpdateReusesTheColumnCheckButNotTheTextOrItsLength(): void
    {
        $db = self::engine(true);
        $db->query('CREATE TABLE t (id INT PRIMARY KEY, label VARCHAR(3), n INT)');
        $db->query("INSERT INTO t VALUES (1,'one',1), (2,'two',2)");
        foreach (['new' => 1, 'old' => 2] as $label => $id) {
            $sql = "UPDATE t SET label='$label', n=7 WHERE id=$id";
            self::assertSame(1, $db->query($sql)->affectedRows);
            self::assertSame(0, $db->query($sql)->affectedRows);
        }
        foreach (['long', 'a\\0bc'] as $label) {
            self::assertRefused($db, "UPDATE t SET label='$label', n=7 WHERE id=1", self::TOO_LONG, "Data too long for column 'label'");
        }
        self::assertSame([['new', 7], ['old', 7]], self::rows($db, 'SELECT label,n FROM t ORDER BY id'));
    }

    /**
     * MySQL and MariaDB end the message with the row of the statement: " at row 3" for this INSERT, and for an
     * UPDATE the place of the row among the ones that it read, " at row 1" here. SQLite tells the constraint
     * and not the row, so the message stops at the column (docs/known-differences.md).
     */
    #[DataProvider('bothPaths')]
    public function testTheMessageNamesTheColumnAndNotTheRow(bool $passthrough): void
    {
        $engine = self::withTexts($passthrough);

        self::assertRefused($engine, "INSERT INTO t (id, name) VALUES (1, 'a'), (2, 'b'), (3, 'abcdef'), (4, 'd')", self::TOO_LONG, "Data too long for column 'name'");
        $engine->query("INSERT INTO t (id, name) VALUES (1, 'a'), (2, 'b'), (3, 'c'), (4, 'd')");
        self::assertRefused($engine, "UPDATE t SET name = CONCAT(name, 'wxyz!') WHERE id >= 2", self::TOO_LONG, "Data too long for column 'name'");
        // An ALTER TABLE looks at the rows itself, and tells which one.
        $engine->query("UPDATE t SET name = 'abcd' WHERE id = 3");
        self::assertRefused($engine, 'ALTER TABLE t MODIFY name VARCHAR(3)', [1265, '01000'], "Data truncated for column 'name' at row 3");
    }

    /**
     * MySQL cuts what a statement with IGNORE writes, and SQLite would leave the row out, so the engine has to
     * know that the word is there as the translator will read it: as a word of the statement.
     */
    #[DataProvider('bothPaths')]
    public function testIgnoreIsFoundWhereTheStatementHasIt(bool $passthrough): void
    {
        $engine = self::withTexts($passthrough);
        $engine->query('CREATE TABLE `update ignore` (id INT PRIMARY KEY, `insert ignore ``me``` VARCHAR(5))');
        $engine->query("INSERT INTO t (id, name) VALUES (1, 'a')");

        // The column that refuses the text, or null when the text is cut.
        foreach ([
            "insert\n\tignore t set id = 2, name = 'much too long'" => null,
            "UPDATE IGNORE t SET name = 'much too long'" => null,
            "UPDATE LOW_PRIORITY IGNORE t SET name = 'much too long'" => null,
            "WITH c AS (SELECT 1 AS id) UPDATE IGNORE t SET name = 'much too long' WHERE id IN (SELECT id FROM c)" => null,
            // What a comment with a version has is part of the statement, unless the version is a later one.
            "INSERT /*! IGNORE */ INTO t (id, name) VALUES (3, 'much too long')" => null,
            "INSERT /*!50000 IGNORE */ INTO t (id, name) VALUES (4, 'much too long')" => null,
            "INSERT/*!IGNORE*/INTO t (id, name) VALUES (5, 'much too long')" => null,
            "INSERT /*!99999 IGNORE */ INTO t (id, name) VALUES (6, 'much too long')" => 'name',
            // What any other comment has is not, be it a hint for the optimizer.
            "UPDATE /*+ NO_MERGE(t)\n */ IGNORE t SET name = 'much too long'" => null,
            "UPDATE /*+ INSERT IGNORE */ t SET name = 'much too long'" => 'name',
            "UPDATE /* UPDATE IGNORE */ t SET name = 'much too long'" => 'name',
            // A name and a text may hold the word, and other clauses have it.
            "INSERT INTO `update ignore` VALUES (1, 'much too long')" => 'insert ignore `me`',
            "INSERT INTO `update ignore` (id, `insert ignore ``me```) VALUES (1, 'much too long')" => 'insert ignore `me`',
            "UPDATE t IGNORE INDEX (name_ix) SET name = 'much too long'" => 'name',
            "UPDATE `t` IGNORE INDEX (name_ix) SET name = 'much too long'" => 'name',
            "INSERT INTO t (id, name) SELECT id + 100, 'much too long' FROM t IGNORE INDEX (name_ix)" => 'name',
            "INSERT INTO t (id, name) VALUES (7, 'IGNORE too long')" => 'name',
            "REPLACE INTO t (id, name) VALUES (1, 'much too long')" => 'name',
        ] as $sql => $refuses) {
            $engine->query("UPDATE t SET name = 'a'");
            if ($refuses !== null) {
                self::assertRefused($engine, $sql, self::TOO_LONG, "Data too long for column '$refuses'");
            } else {
                $engine->query($sql);
            }
            self::assertSame($refuses === null, in_array(['much '], self::rows($engine, 'SELECT name FROM t'), true), $sql);
        }
        self::assertSame([], self::rows($engine, 'SELECT * FROM `update ignore`'));
    }

    /**
     * An older file can contain a number outside the range of its column (docs/known-differences.md). An
     * ALTER TABLE that does not make the column smaller must not find it: it would refuse a change of name, or
     * cut the rows for it.
     */
    #[DataProvider('bothPaths')]
    public function testAColumnThatGetsAnotherNameOrAWiderTypeIsNotLookedAt(bool $passthrough): void
    {
        foreach (['STRICT_TRANS_TABLES', 'NO_ENGINE_SUBSTITUTION'] as $mode) {
            $engine = self::engine($passthrough, ['sql_mode' => $mode]);
            $engine->query('CREATE TABLE t (id INT PRIMARY KEY, n TINYINT, u INT UNSIGNED, d DECIMAL(4,2), s SMALLINT, `old name` VARCHAR(5), vb VARBINARY(4), word VARCHAR(4), below INT)');
            $engine->pdo()->exec('PRAGMA ignore_check_constraints = ON');
            $engine->pdo()->exec("INSERT INTO t VALUES (1, 300, -5, 12345.68, 70000, 'abc', X'61626364', 'ññññ', -7)");
            $engine->pdo()->exec('PRAGMA ignore_check_constraints = OFF');
            foreach ([
                'ALTER TABLE t CHANGE n m TINYINT',
                'ALTER TABLE T MODIFY M TINYINT NOT NULL',
                'ALTER TABLE t MODIFY u BIGINT UNSIGNED',
                'ALTER TABLE t CHANGE u v BIGINT UNSIGNED',
                'ALTER TABLE t MODIFY d DECIMAL(6,2)',
                'ALTER TABLE t CHANGE d e DECIMAL(8,4)',
                'ALTER TABLE t MODIFY s MEDIUMINT, CHANGE `old name` `new name` VARCHAR(5)',
                'ALTER TABLE t MODIFY `new name` CHAR(5), MODIFY vb BINARY(4)',
                'ALTER TABLE t MODIFY s INT',
                // The name of a column that was wider goes to one that keeps its type.
                'ALTER TABLE t CHANGE s wide INT, CHANGE m s TINYINT',
            ] as $sql) {
                $engine->query($sql);
            }
            self::assertSame([[300, -5, 1, 70000, 'abc', '61626364']], self::rows($engine, 'SELECT s, v, e = 12345.68, wide, `new name`, HEX(vb) FROM t'), $mode);

            // A smaller one is looked at, also under its new name.
            $smaller = [
                'ALTER TABLE t MODIFY wide SMALLINT' => [[1264, '22003'], "Out of range value for column 'wide' at row 1"],
                'ALTER TABLE t CHANGE e f DECIMAL(6,2)' => [[1264, '22003'], "Out of range value for column 'f' at row 1"],
                'ALTER TABLE t CHANGE `new name` label CHAR(2)' => [[1265, '01000'], "Data truncated for column 'label' at row 1"],
                'ALTER TABLE t CHANGE v unsigned_one INT UNSIGNED' => [[1264, '22003'], "Out of range value for column 'unsigned_one' at row 1"],
                // As many bytes as it had characters, and a wider type that has no sign.
                'ALTER TABLE t MODIFY word VARBINARY(4)' => [[1406, '22001'], "Data too long for column 'word' at row 1"],
                'ALTER TABLE t MODIFY below BIGINT UNSIGNED' => [[1264, '22003'], "Out of range value for column 'below' at row 1"],
            ];
            if ($mode === 'STRICT_TRANS_TABLES') {
                foreach ($smaller as $sql => [$error, $message]) {
                    self::assertRefused($engine, $sql, $error, $message);
                }
                self::assertSame([[300, -5, 1, 70000, 'abc', 'ññññ', -7]], self::rows($engine, 'SELECT s, v, e = 12345.68, wide, `new name`, word, below FROM t'));
            } else {
                array_map($engine->query(...), array_keys($smaller));
                self::assertSame([[300, 0, 1, 32767, 'ab', 'C3B1C3B1', 0]], self::rows($engine, 'SELECT s, unsigned_one, f = 9999.99, wide, label, HEX(word), below FROM t'));
            }
        }
    }

    /** @return iterable<string, array{string, string, array{int, string}, string}> */
    public static function types(): iterable
    {
        $truncated = [[1265, '01000'], 'Data truncated'];
        $long = [[1406, '22001'], 'Data too long'];
        yield 'CHAR to a shorter CHAR' => ['CHAR(10)', 'CHAR(2)', ...$truncated];
        yield 'VARCHAR to a shorter VARCHAR' => ['VARCHAR(10)', 'VARCHAR(2)', ...$truncated];
        yield 'BINARY to a shorter BINARY' => ['BINARY(8)', 'BINARY(2)', ...$truncated];
        yield 'VARBINARY to a shorter VARBINARY' => ['VARBINARY(10)', 'VARBINARY(2)', ...$truncated];
        yield 'CHAR to VARCHAR' => ['CHAR(10)', 'VARCHAR(2)', ...$long];
        yield 'VARCHAR to CHAR' => ['VARCHAR(10)', 'CHAR(2)', ...$long];
        yield 'VARCHAR to VARBINARY' => ['VARCHAR(10)', 'VARBINARY(2)', ...$long];
        yield 'VARBINARY to BINARY' => ['VARBINARY(10)', 'BINARY(2)', ...$long];
        yield 'VARBINARY to VARCHAR' => ['VARBINARY(10)', 'VARCHAR(2)', ...$long];
        yield 'TEXT to VARCHAR' => ['TEXT', 'VARCHAR(2)', ...$long];
        yield 'TINYTEXT to CHAR' => ['TINYTEXT', 'CHAR(2)', ...$long];
        yield 'BLOB to VARBINARY' => ['BLOB', 'VARBINARY(2)', ...$long];
        yield 'INT to VARCHAR' => ['INT', 'VARCHAR(2)', ...$long];
        yield 'BIGINT to CHAR' => ['BIGINT', 'CHAR(2)', ...$long];
    }

    /**
     * What MySQL and MariaDB say of the first row that does not fit: that it is truncated when the type is the
     * same with less length, and that it is too long for another type.
     *
     * @param array{int, string} $error
     */
    #[DataProvider('types')]
    public function testWhatDoesNotFitAnotherTypeIsTooLong(string $from, string $to, array $error, string $says): void
    {
        foreach (self::bothPaths() as [$passthrough]) {
            $engine = self::engine($passthrough);
            $engine->query("CREATE TABLE t (id INT PRIMARY KEY, x $from)");
            $engine->query("INSERT INTO t VALUES (1, NULL), (2, '12345678'), (3, '12')");

            self::assertRefused($engine, "ALTER TABLE t MODIFY x $to", $error, "$says for column 'x' at row 2");
            self::assertSame([[null], ['12345678'], ['12']], self::rows($engine, 'SELECT CAST(x AS CHAR) FROM t ORDER BY id'));
            // When the mode is not strict it is cut, whatever the type was.
            $engine->query("SET sql_mode = ''");
            $engine->query("ALTER TABLE t MODIFY x $to");
            self::assertSame([[null], ['12'], ['12']], self::rows($engine, 'SELECT CAST(x AS CHAR) FROM t ORDER BY id'));
        }
    }

    /**
     * MySQL looks at the CHECK constraints of the application when an ALTER TABLE writes the rows again, and
     * says 3819 (MariaDB 4025). The bridge maps SQLite constraint failures to MySQL errors.
     */
    #[DataProvider('bothPaths')]
    public function testTheConstraintsOfTheApplicationAreLookedAtWhenATableIsMadeAgain(bool $passthrough): void
    {
        $engine = self::engine($passthrough, ['sql_mode' => 'NO_ENGINE_SUBSTITUTION']);
        $engine->query('CREATE TABLE t (id INT PRIMARY KEY, n INT, name VARCHAR(10), CONSTRAINT big CHECK (n > 200 OR n < 0), CONSTRAINT longish CHECK (CHAR_LENGTH(name) > 4))');
        $engine->query("INSERT INTO t VALUES (1, 300, 'abcdefgh'), (2, 3000, 'abcde')");
        $state = static fn (): array => [self::rows($engine, 'SELECT * FROM t ORDER BY id'), self::rows($engine, 'SHOW CREATE TABLE t')];
        $before = $state();

        // What an ALTER TABLE cuts when the mode is not strict has to pass them.
        self::assertRefused($engine, 'ALTER TABLE t MODIFY n TINYINT', [3819, 'HY000'], "Check constraint 'big' is violated.");
        self::assertRefused($engine, 'ALTER TABLE t MODIFY name VARCHAR(3)', [3819, 'HY000'], "Check constraint 'longish' is violated.");
        self::assertSame($before, $state());
        self::assertFalse($engine->inTransaction());

        // And so does a row that is only copied. This one got in behind the constraint.
        $pdo = $engine->pdo();
        $pdo->exec('PRAGMA ignore_check_constraints = ON');
        $pdo->exec('UPDATE t SET n = 5 WHERE id = 2');
        $pdo->exec('PRAGMA ignore_check_constraints = OFF');
        $before = $state();
        foreach (['ALTER TABLE t ADD COLUMN extra INT', 'ALTER TABLE t ADD INDEX n_ix (n)', 'ALTER TABLE t MODIFY name VARCHAR(20)', 'ALTER TABLE t CHANGE id ref INT'] as $sql) {
            self::assertRefused($engine, $sql, [3819, 'HY000'], "Check constraint 'big' is violated.");
        }
        self::assertSame($before, $state());

        // So does one that an OPTIMIZE TABLE makes again, which answers with the error.
        foreach (['OPTIMIZE', 'REPAIR'] as $verb) {
            self::assertSame([['Error', 'SQLSTATE[23000]: Integrity constraint violation: 19 CHECK constraint failed: big'], ['status', 'Operation failed']], array_map(
                static fn (array $row): array => array_slice($row, 2),
                self::rows($engine, "$verb TABLE t"),
            ));
        }
        self::assertSame($before, $state());

        // An application that told SQLite not to look at them is not told otherwise.
        $engine->query('CREATE TABLE plain (id INT PRIMARY KEY, name VARCHAR(5))');
        $pdo->exec('PRAGMA ignore_check_constraints = ON');
        $engine->query('CHECK TABLE plain');
        $engine->query('RENAME TABLE plain TO other');
        $engine->query('ALTER TABLE other ADD COLUMN extra INT');
        $engine->query('ALTER TABLE t ADD COLUMN extra INT');
        self::assertSame('1', (string) $pdo->query('PRAGMA ignore_check_constraints')->fetchColumn());
        $pdo->exec('PRAGMA ignore_check_constraints = OFF');
        $engine->query('CHECK TABLE other');
        $engine->query('ALTER TABLE other RENAME TO plain');
        self::assertSame('0', (string) $pdo->query('PRAGMA ignore_check_constraints')->fetchColumn());
    }

    /** Both servers tell the text that does not fit before the new constraint, and with it the ALTER TABLE cuts as without. */
    #[DataProvider('bothPaths')]
    public function testAnAlterTableMakesAColumnShorterAndAddsAConstraint(bool $passthrough): void
    {
        $engine = self::engine($passthrough);
        $engine->query('CREATE TABLE t (id INT PRIMARY KEY, name VARCHAR(10), n INT)');
        $engine->query("INSERT INTO t VALUES (1, 'abcde', 5), (2, 'ab', 1)");
        $alter = 'ALTER TABLE t MODIFY name VARCHAR(3), ADD CONSTRAINT positive CHECK (n > 0)';

        self::assertRefused($engine, $alter, [1265, '01000'], "Data truncated for column 'name' at row 1");
        self::assertStringNotContainsString('positive', self::rows($engine, 'SHOW CREATE TABLE t')[0][1]);
        $engine->query("SET sql_mode = ''");
        $engine->query($alter);
        self::assertSame([[1, 'abc', 5], [2, 'ab', 1]], self::rows($engine, 'SELECT * FROM t ORDER BY id'));
        self::assertRefused($engine, 'UPDATE t SET n = 0', [3819, 'HY000'], "Check constraint 'positive' is violated.");
        self::assertSame('0', (string) $engine->pdo()->query('PRAGMA ignore_check_constraints')->fetchColumn());
    }

    public function testOneUpdateTouchesOnlyTheRowsNeedingACut(): void
    {
        $db = self::engine(true);
        $db->query('CREATE TABLE short (a VARCHAR(3), b VARCHAR(3))');
        $pdo = $db->pdo();
        $limits = ColumnLimits::smaller([], ColumnLimits::of($pdo, false, 'short'), []);
        $pdo->exec('CREATE TABLE copied (a TEXT, b TEXT)');
        $pdo->exec("INSERT INTO copied VALUES ('abcdef', 'x'||char(0)||'y'), ('abc','def'), (NULL,NULL)");
        $before = (int) $pdo->query('SELECT total_changes()')->fetchColumn();
        ColumnLimits::fit($pdo, 'copied', $limits, false);
        self::assertSame($before + 1, (int) $pdo->query('SELECT total_changes()')->fetchColumn());
        self::assertSame([['abc', "x\0y"], ['abc', 'def'], [null, null]], $pdo->query('SELECT * FROM copied ORDER BY rowid')->fetchAll(\PDO::FETCH_NUM));
        ColumnLimits::fit($pdo, 'copied', $limits, false);
        self::assertSame(0, (int) $pdo->query('SELECT changes()')->fetchColumn());
    }

    #[DataProvider('bothPaths')]
    public function testChecksSeeTheFinalValuesOfAllResizedColumns(bool $passthrough): void
    {
        $db = self::engine($passthrough, ['sql_mode' => '']);
        $db->query('CREATE TABLE stock (id INT PRIMARY KEY, a VARCHAR(8), b VARCHAR(8), CONSTRAINT same_len CHECK (CHAR_LENGTH(a) = CHAR_LENGTH(b)))');
        $db->query("INSERT INTO stock VALUES (1,'abcde','hello'), (2,'ab','cd'), (3,NULL,'longer')");
        $db->query('ALTER TABLE stock MODIFY a VARCHAR(3), MODIFY b VARCHAR(3)');
        $rows = [[1, 'abc', 'hel'], [2, 'ab', 'cd'], [3, null, 'lon']];
        self::assertSame($rows, self::rows($db, 'SELECT * FROM stock ORDER BY id'));
        $schema = self::rows($db, 'SHOW CREATE TABLE stock');
        self::assertRefused($db, 'ALTER TABLE stock MODIFY a VARCHAR(2), MODIFY b VARCHAR(3)', [3819, 'HY000'], "Check constraint 'same_len' is violated.");
        self::assertSame($rows, self::rows($db, 'SELECT * FROM stock ORDER BY id'));
        self::assertSame($schema, self::rows($db, 'SHOW CREATE TABLE stock'));

        $db->query('CREATE TABLE boxes (id INT PRIMARY KEY, w INT, h INT, CONSTRAINT square CHECK (w = h))');
        $db->query('INSERT INTO boxes VALUES (1,500,500), (2,2,2), (3,-500,-500)');
        $db->query('ALTER TABLE boxes MODIFY w TINYINT, MODIFY h TINYINT');
        self::assertSame([[127, 127], [2, 2], [-128, -128]], self::rows($db, 'SELECT w,h FROM boxes ORDER BY id'));
    }

    #[DataProvider('bothPaths')]
    public function testPermissiveResizeRoundsAndClipsTogetherWithoutCuttingValuesThatFit(bool $passthrough): void
    {
        $db = self::engine($passthrough, ['sql_mode' => '']);
        $db->query('CREATE TABLE money (id INT PRIMARY KEY, label VARCHAR(8), val DECIMAL(9,3), code VARCHAR(8),'
            . ' CONSTRAINT short_ok CHECK (CHAR_LENGTH(label)>3 OR val<=1.23))');
        $db->query("INSERT INTO money VALUES (1,'abcdefgh',1.231,'a\\0b'), (2,NULL,999.995,'longer'), (3,'a',-999.999,'b'), (4,'xy',1.115,NULL), (5,'z',NULL,'a')");
        $db->query('ALTER TABLE money MODIFY label VARCHAR(3), MODIFY val DECIMAL(4,2), MODIFY code VARCHAR(4)');
        self::assertSame([
            ['abc', '1.23', '610062'], [null, '99.99', '6C6F6E67'], ['a', '-99.99', '62'], ['xy', '1.12', null], ['z', null, '61'],
        ], self::rows($db, 'SELECT label,val,IF(code IS NULL, NULL, HEX(code)) FROM money ORDER BY id'));
    }

    #[DataProvider('bothPaths')]
    public function testACheckOnAnotherColumnSurvivesAResizeRetry(bool $passthrough): void
    {
        foreach (['', 'TEMPORARY'] as $kind) {
            $db = self::engine($passthrough, ['sql_mode' => '']);
            $db->query("CREATE $kind TABLE stock (id INT PRIMARY KEY, label VARCHAR(10), n INT)");
            $db->query("INSERT INTO stock VALUES (1,'abcde',NULL), (2,'ab',3000)");
            $before = self::rows($db, 'SHOW CREATE TABLE stock');
            $rows = self::rows($db, 'SELECT * FROM stock ORDER BY id');
            $alter = 'ALTER TABLE stock MODIFY label VARCHAR(2), ADD CONSTRAINT ok CHECK (n > 0), ADD CONSTRAINT small CHECK (n < 1000)';
            self::assertRefused($db, $alter, [3819, 'HY000'], "Check constraint 'small' is violated.");
            self::assertSame($rows, self::rows($db, 'SELECT * FROM stock ORDER BY id'));
            self::assertSame($before, self::rows($db, 'SHOW CREATE TABLE stock'));
            self::assertFalse($db->inTransaction());
            self::assertSame('0', (string) $db->pdo()->query('PRAGMA ignore_check_constraints')->fetchColumn());
            $db->query('UPDATE stock SET n=10 WHERE id=2');
            $db->query($alter);
            self::assertSame([[1, 'ab', null], [2, 'ab', 10]], self::rows($db, 'SELECT * FROM stock ORDER BY id'));
            self::assertRefused($db, 'UPDATE stock SET n=1200 WHERE id=1', [3819, 'HY000'], "Check constraint 'small' is violated.");
        }
    }

    /** Both servers answer 1067 to a DEFAULT that is longer than its column. MySQL cuts the spaces at its end, and MariaDB refuses them. */
    #[DataProvider('bothPaths')]
    public function testADefaultThatIsLongerThanItsColumnIsRefused(bool $passthrough): void
    {
        $engine = self::engine($passthrough);
        $invalid = static fn (string $column): array => [[1067, '42000'], "Invalid default value for '$column'"];

        foreach ([
            "CREATE TABLE d (id INT PRIMARY KEY, name VARCHAR(3) DEFAULT 'abcd')" => 'name',
            "CREATE TABLE d (id INT PRIMARY KEY, code CHAR(3) DEFAULT 'ññññ')" => 'code',
            "CREATE TABLE d (id INT PRIMARY KEY, hash VARBINARY(3) DEFAULT 'ññ')" => 'hash',
            "CREATE TABLE d (id INT PRIMARY KEY, hash VARBINARY(3) DEFAULT 'abc ')" => 'hash',
            'CREATE TABLE d (id INT PRIMARY KEY, pad BINARY(2) DEFAULT 0x616263)' => 'pad',
        ] as $sql => $column) {
            self::assertRefused($engine, $sql, ...$invalid($column));
        }
        self::assertSame([], self::rows($engine, 'SHOW TABLES'));

        // What fits to the last character or byte is taken, and so are the spaces that MySQL cuts from a text.
        $engine->query("CREATE TABLE d (id INT PRIMARY KEY, name VARCHAR(3) DEFAULT 'abc   ', code CHAR(3) DEFAULT 'ñññ ', hash VARBINARY(4) DEFAULT 'ññ', pad BINARY(3) DEFAULT 0x616263,"
            . " body VARCHAR(3) DEFAULT (CONCAT('a', 'b')), n TINYINT DEFAULT 5, label VARCHAR(4) DEFAULT 'it''s')");
        $engine->query('INSERT INTO d (id) VALUES (1)');
        self::assertSame([[1, '[abc]', '[ñññ]', 'C3B1C3B1', '616263', 'ab', 5, "it's"]], self::rows($engine, "SELECT id, CONCAT('[', name, ']'), CONCAT('[', code, ']'), HEX(hash), HEX(pad), body, n, label FROM d"));

        // An ALTER TABLE is refused in the same way, and changes nothing.
        $before = self::rows($engine, 'SHOW CREATE TABLE d');
        foreach ([
            "ALTER TABLE d ADD COLUMN extra VARCHAR(2) NOT NULL DEFAULT 'toolong'" => 'extra',
            "ALTER TABLE d ALTER COLUMN name SET DEFAULT 'toolong'" => 'name',
            "ALTER TABLE d MODIFY name VARCHAR(3) DEFAULT 'toolong'" => 'name',
            "ALTER TABLE d MODIFY label VARCHAR(3) DEFAULT 'it''s'" => 'label',
            "ALTER TABLE d CHANGE name title VARCHAR(3) DEFAULT 'toolong'" => 'title',
        ] as $sql => $column) {
            self::assertRefused($engine, $sql, ...$invalid($column));
        }
        self::assertSame($before, self::rows($engine, 'SHOW CREATE TABLE d'));
        $engine->query("ALTER TABLE d ADD COLUMN extra VARCHAR(2) NOT NULL DEFAULT 'ok  ', ALTER COLUMN name SET DEFAULT 'xyz'");
        $engine->query('INSERT INTO d (id) VALUES (2)');
        self::assertSame([[1, 'abc', '[ok]'], [2, 'xyz', '[ok]']], self::rows($engine, "SELECT id, name, CONCAT('[', extra, ']') FROM d ORDER BY id"));

        $engine->query("CREATE TEMPORARY TABLE kept (name VARCHAR(3) DEFAULT 'abc ')");
        self::assertRefused($engine, "CREATE TEMPORARY TABLE scratch (name VARCHAR(3) DEFAULT 'abcd')", ...$invalid('name'));
        self::assertRefused($engine, 'SELECT * FROM scratch', [1146, '42S02'], "Table 'scratch' doesn't exist");
    }

    /** MySQL never took such a default, so only a table that an earlier version of this library made has one. */
    #[DataProvider('bothPaths')]
    public function testATableOfAnEarlierVersionHasToGetADefaultThatFits(bool $passthrough): void
    {
        $engine = self::engine($passthrough);
        $engine->query("CREATE TABLE t (id INT PRIMARY KEY, name VARCHAR(5) DEFAULT 'ok', n INT)");
        // What that version wrote about the column.
        $engine->pdo()->exec("UPDATE _wp_sqlite_mysql_information_schema_columns SET COLUMN_DEFAULT = 'toolong' WHERE table_name = 't' AND column_name = 'name'");

        foreach (['ALTER TABLE t ADD COLUMN x INT', 'ALTER TABLE t ADD INDEX n_ix (n)', 'RENAME TABLE t TO u', 'OPTIMIZE TABLE t'] as $sql) {
            self::assertRefused($engine, $sql, [1067, '42000'], "Invalid default value for 'name'");
        }
        $engine->query("ALTER TABLE t ALTER COLUMN name SET DEFAULT 'fine'");
        $engine->query('ALTER TABLE t ADD COLUMN x INT');
        $engine->query('INSERT INTO t (id) VALUES (1)');
        self::assertSame([[1, 'fine', null, null]], self::rows($engine, 'SELECT * FROM t'));
    }

    public function testTheDefaultThatATableGets(): void
    {
        $column = static fn (string $type, int $length, string $default): array => ['COLUMN_DEFAULT' => $default, 'COLUMN_NAME' => 'c', 'DATA_TYPE' => $type, 'CHARACTER_MAXIMUM_LENGTH' => $length];

        foreach ([
            ['varchar', 3, 'abc', 'abc'], ['varchar', 3, 'abc  ', 'abc'], ['varchar', 4, "ab \n  ", "ab \n"], ['char', 2, 'ñé', 'ñé'], ['char', 0, '  ', ''], ['varchar', 3, '', ''],
            ['varbinary', 3, '0x616263', '0x616263'], ['binary', 2, '0x6162', '0x6162'], ['varbinary', 5, 'abc  ', 'abc  '],
            ['int', 0, '300', '300'], ['text', 3, 'abcdef', 'abcdef'],
        ] as [$type, $length, $default, $kept]) {
            self::assertSame($column($type, $length, $kept), ColumnLimits::defined($column($type, $length, $default)), "$type($length) '$default'");
        }
        foreach ([['varchar', 3, 'abcd'], ['char', 2, 'ñéa'], ['varchar', 3, " abc\n"], ['varchar', 3, "abc\n"], ['varchar', 0, 'a'], ['varbinary', 3, '0x61626364'], ['binary', 1, 'ab'], ['varbinary', 3, 'abc ']] as [$type, $length, $default]) {
            try {
                ColumnLimits::defined($column($type, $length, $default));
                self::fail("Not refused: $type($length) '$default'");
            } catch (\WP_SQLite_Information_Schema_Exception $e) {
                self::assertSame("Invalid default value for 'c'.", $e->getMessage());
            }
        }
    }
}

/** An object that serialize() writes with NUL characters, around the name of the class of its private property. */
final class Secret
{
    public function __construct(private readonly int $value) {}

    public function value(): int
    {
        return $this->value;
    }
}
