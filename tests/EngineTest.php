<?php

declare(strict_types=1);

namespace MysqlSqliteBridge\Tests;

use MysqlSqliteBridge\Engine;
use MysqlSqliteBridge\QueryException;
use MysqlSqliteBridge\Result;
use MysqlSqliteBridge\Rewriter;
use MysqlSqliteBridge\SqlScanner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EngineTest extends TestCase
{
    private const USERS = 'CREATE TABLE mdl_user (id BIGINT(10) NOT NULL auto_increment, name VARCHAR(100) NOT NULL DEFAULT \'\','
        . ' note LONGTEXT, score DECIMAL(10,5) DEFAULT NULL, age INT, PRIMARY KEY (id), UNIQUE KEY mdl_user_name_uix (name)) ENGINE = InnoDB';

    private static function engine(array $options = []): Engine
    {
        return Engine::open(':memory:', $options + ['translator' => MYSQL_SHIM_TRANSLATOR]);
    }

    public function testLogicalXor(): void
    {
        foreach ([true, false] as $passthrough) {
            $db = self::engine(['passthrough' => $passthrough]);
            foreach ([
                '0 XOR 0, 0 XOR 1, 1 XOR 0, 1 XOR 1, 2 XOR -1' => [0, 1, 1, 0, 0],
                'NULL XOR 1, 0 XOR NULL, NULL XOR NULL, TRUE OR NULL XOR 1' => [null, null, null, 1],
                '1 OR 0 XOR 1, 1 XOR 1 OR 1, 1 XOR 1 AND 0, 0 AND 1 XOR 1' => [1, 1, 1, 1],
                '1||0 XOR 1, 1 XOR 1||1, 1 XOR 1&&0, (1 XOR 1) AND 0' => [1, 1, 1, 0],
                "1 XOR 2 BETWEEN 1 AND 2, NOT 1 XOR NOT 1, '11abc' XOR 1, 'a' XOR 0" => [0, 0, 0, 0],
                'COUNT(DISTINCT 1 XOR 0), SUM(ALL 1 XOR 1), 1 XOR (SELECT 2), 1 XOR CASE WHEN 1 THEN 0 END' => [1, 0, 0, 1],
            ] as $sql => $expected) {
                self::assertSame([$expected], $db->query("SELECT $sql")->rows, $sql);
            }
            $db->query('CREATE TABLE flags (id INT PRIMARY KEY, a INT, b INT)');
            $db->query('INSERT INTO flags VALUES (1, 0, 1), (2, 2, 3), (3, NULL, 0)');
            $value = $db->query('SELECT a xor b, a XOR b XOR 1 toggled FROM flags ORDER BY id');
            self::assertSame(['a xor b', 'toggled'], $value->columns);
            self::assertSame([[1, 0], [0, 1], [null, null]], $value->rows);
            self::assertSame([[1]], $db->query('SELECT id FROM flags WHERE a XOR b')->rows);
            $db->query('UPDATE flags SET a = a XOR b');
            self::assertSame([[1], [0], [null]], $db->query('SELECT a FROM flags ORDER BY id')->rows);
        }
    }

    public function testCalendarDayNumbers(): void
    {
        foreach ([true, false] as $passthrough) {
            $db = self::engine(['passthrough' => $passthrough]);
            $db->query('CREATE TABLE moments (id INT PRIMARY KEY, stamp VARCHAR(40))');
            $db->query("INSERT INTO moments VALUES (1,'0000-01-01'),(2,'0001-01-01'),(3,'1969-12-31 23:59:59.999999'),"
                . "(4,'2024-02-29 12:34:56.912345'),(5,'2024-02-29 23:59:59.9999999'),(6,'9999-12-31 23:59:59'),"
                . "(7,'0000-00-00'),(8,'2024-02-30'),(9,NULL)");
            $numbers = $db->query('SELECT TO_DAYS(stamp), TO_SECONDS(stamp), FROM_DAYS(TO_DAYS(stamp)) AS again FROM moments ORDER BY id');
            self::assertSame(['TO_DAYS(stamp)', 'TO_SECONDS(stamp)', 'again'], $numbers->columns);
            self::assertSame([
                [1, 86400, '0000-00-00'], [366, 31622400, '0001-01-01'], [719527, 62167219199, '1969-12-31'],
                [739310, 63876429296, '2024-02-29'], [739311, 63876470400, '2024-03-01'], [3652424, 315569519999, '9999-12-31'],
                [null, null, null], [null, null, null], [null, null, null],
            ], $numbers->rows);
            self::assertSame([[4]], $db->query("SELECT id FROM moments WHERE TO_SECONDS(stamp) = '63876429296'")->rows);
            self::assertSame([[4]], $db->query('SELECT id FROM moments WHERE FROM_DAYS(TO_DAYS(stamp)) = 20240229')->rows);
            self::assertSame([[728779, 739251, 63871333199]], $db->query("SELECT TO_DAYS(950501), TO_DAYS('24-01-01'), TO_SECONDS(240101125959)")->rows);
            self::assertSame([['1970-01-02', '1970-01-01', '1970-01-01']], $db->query("SELECT FROM_DAYS(719528.5), FROM_DAYS(719528.5e0), FROM_DAYS('719528.5')")->rows);
            self::assertSame([['1970-01-01']], $db->query('SELECT FROM_DAYS(719528.5e0)')->rows);
        }
    }

    public function testWeeksAtYearBoundaries(): void
    {
        $db = self::engine();
        $db->query('CREATE TABLE days (d VARCHAR(10))');
        $db->query("INSERT INTO days VALUES ('0000-01-01'), ('0001-01-01'), ('0069-12-31'), ('0100-01-01'), ('2000-12-31'), ('2021-01-01'), ('2024-02-29')");
        self::assertSame([
            [1, 0, 1, 52, 1, 0, 1, 52, '0000/01 4294967295/52 Sunday 0 01 00 001 1st'],
            [0, 1, 53, 1, 1, 1, 1, 1, '0000/53 0001/01 Monday 1 00 01 001 1st'],
            [52, 53, 52, 1, 53, 52, 1, 52, '0069/52 0070/01 Tuesday 2 52 53 365 31st'],
            [0, 0, 52, 53, 0, 0, 52, 52, '0099/52 0099/53 Friday 5 00 00 001 1st'],
            [53, 52, 53, 52, 53, 52, 1, 52, '2000/53 2000/52 Sunday 0 53 52 366 31st'],
            [0, 0, 52, 53, 0, 0, 53, 52, '2020/52 2020/53 Friday 5 00 00 001 1st'],
            [8, 9, 8, 9, 9, 9, 9, 9, '2024/08 2024/09 Thursday 4 08 09 060 29th'],
        ], $db->query('SELECT WEEK(d,0), WEEK(d,1), WEEK(d,2), WEEK(d,3), WEEK(d,4), WEEK(d,5), WEEK(d,6), WEEK(d,7),'
            . " DATE_FORMAT(d,'%X/%V %x/%v %W %w %U %u %j %D') FROM days ORDER BY d")->rows);
    }

    public function testCompoundExtractUnits(): void
    {
        $units = 'YEAR_MONTH DAY_HOUR DAY_MINUTE DAY_SECOND HOUR_MINUTE HOUR_SECOND MINUTE_SECOND DAY_MICROSECOND HOUR_MICROSECOND MINUTE_MICROSECOND SECOND_MICROSECOND MICROSECOND';
        $fields = array_map(static fn (string $unit): string => "EXTRACT($unit FROM stamp)", explode(' ', $units));
        foreach ([true, false] as $passthrough) {
            $db = self::engine(['passthrough' => $passthrough]);
            $db->query('CREATE TABLE moments (id INT PRIMARY KEY, stamp VARCHAR(40))');
            $db->query("INSERT INTO moments VALUES (1, '2024-01-03 04:05:06.12345'), (2, '-127:38:05.321'), (3, 'bad'), (4, NULL)");
            $result = $db->query('SELECT ' . implode(', ', $fields) . ' FROM moments ORDER BY id');
            self::assertSame($fields, $result->columns);
            self::assertSame([
                [202401, 304, 30405, 3040506, 405, 40506, 506, 3040506123450, 40506123450, 506123450, 6123450, 123450],
                [null, -127, -12738, -1273805, -12738, -1273805, -3805, -1273805321000, -1273805321000, -3805321000, -5321000, -321000],
                array_fill(0, 12, null), array_fill(0, 12, null),
            ], $result->rows);
            self::assertSame([[1]], $db->query("SELECT id FROM moments WHERE extract(year_month FROM stamp) = '202401'")->rows);
            self::assertSame([[202402, 29000000, -1, 0, null, null]], $db->query(
                "SELECT EXTRACT(YEAR_MONTH FROM (SELECT '2024-02-29')), EXTRACT(DAY_SECOND FROM '2024-02-29'), EXTRACT(MICROSECOND FROM '-00:00:00.000001'),"
                . " EXTRACT(MICROSECOND FROM '12:00:00'), EXTRACT(YEAR_MONTH FROM '2024-02-30'), EXTRACT(YEAR_MONTH FROM '0000-00-00')",
            )->rows);
        }
    }

    public function testFractionalTimeArithmetic(): void
    {
        foreach ([true, false] as $passthrough) {
            $db = self::engine(['passthrough' => $passthrough]);
            self::assertSame([['-00:00:00.110', '1969-12-31 23:59:59.999']], $db->query(
                "SELECT TIMEDIFF('2024-01-01 01:00:00.110','2024-01-01 01:00:00.22'), TIMESTAMP('1970-01-01','-00:00:00.001')",
            )->rows);
        }
    }

    public function testTimestampDiffCountsOnlyWholeUnits(): void
    {
        foreach ([true, false] as $passthrough) {
            $db = self::engine(['passthrough' => $passthrough]);
            $db->query('CREATE TABLE moments (id INT PRIMARY KEY, a VARCHAR(40), b VARCHAR(40))');
            $db->query("INSERT INTO moments VALUES (1,'1969-12-31 23:59:59.999999','1970-01-01'),"
                . "(2,'2024-01-01 10:00:00.99','2024-01-01 10:00:01.1'), (3,'2024-01-01 00:00:00.1','2024-01-08'),"
                . "(4,'1000-01-01','9999-12-31 23:59:59.999999'), (5,NULL,'1970-01-01'), (6,'bad','2024-01-01')");
            $result = $db->query('SELECT TIMESTAMPDIFF(MICROSECOND,a,b), TIMESTAMPDIFF(microsecond,b,a) AS backwards FROM moments ORDER BY id');
            self::assertSame(['TIMESTAMPDIFF(MICROSECOND,a,b)', 'backwards'], $result->columns);
            self::assertSame([
                [1, -1], [110000, -110000], [604799900000, -604799900000],
                [284012524799999999, -284012524799999999], [null, null], [null, null],
            ], $result->rows);
            self::assertSame([[0, 0, 0, 0, 0, 0], [604799, -604799, 10079, 167, 6, 0]], $db->query(
                'SELECT TIMESTAMPDIFF(SECOND,a,b), TIMESTAMPDIFF(SECOND,b,a), TIMESTAMPDIFF(MINUTE,a,b),'
                . ' TIMESTAMPDIFF(HOUR,a,b), TIMESTAMPDIFF(DAY,a,b), TIMESTAMPDIFF(WEEK,a,b) FROM moments WHERE id IN (2,3) ORDER BY id',
            )->rows);
            self::assertSame([[2]], $db->query("SELECT id FROM moments WHERE TIMESTAMPDIFF(MICROSECOND,a,b) = '110000'")->rows);
            self::assertSame([[315569433599999999, -315569433599999999, 0, null]], $db->query(
                "SELECT TIMESTAMPDIFF(MICROSECOND,'0000-01-01','9999-12-31 23:59:59.999999'),"
                . " TIMESTAMPDIFF(MICROSECOND,'9999-12-31 23:59:59.999999','0000-01-01'),"
                . " TIMESTAMPDIFF(SECOND,'0000-02-28 23:59:59.999999','0000-03-01'), TIMESTAMPDIFF(DAY,NULL,'2024-01-01')",
            )->rows);
            self::assertSame([[86400, 0]], $db->query(
                "SELECT TIMESTAMPDIFF(SECOND,IF(GET_LOCK('bound',0),'2020-01-01','2020-01-02'),"
                . " IF(RELEASE_LOCK('bound'),'2020-01-02','2020-01-03')), RELEASE_ALL_LOCKS()",
            )->rows);
            self::assertSame([[86400000000, 0, 1, null]], $db->query(
                "SELECT TIMESTAMPDIFF(MICROSECOND,20240101,20240102), TIMESTAMPDIFF(MICROSECOND,'2024-01-01 00:00:00.9999995','2024-01-01 00:00:01'),"
                . " TIMESTAMPDIFF(MICROSECOND,'2024-01-01','2024-01-01 00:00:00.0000005'), TIMESTAMPDIFF(MICROSECOND,'2024-01-01','24:00:00')",
            )->rows);
        }
    }

    public function testTextFunctionsFormatDoublesBeforeMeasuringThem(): void
    {
        foreach ([true, false] as $passthrough) {
            $db = self::engine(['passthrough' => $passthrough]);
            $db->query('CREATE TABLE measures (id INT PRIMARY KEY, n DOUBLE, f FLOAT, label VARCHAR(40))');
            $db->query('INSERT INTO measures (id,n,f) VALUES (1,3,3),(2,3.14159265358979e-8,3.14159265358979e-8),(3,NULL,NULL),(4,1e15,1e15)');
            $result = $db->query('SELECT LENGTH(n), OCTET_LENGTH(n), BIT_LENGTH(f) FROM measures ORDER BY id');
            self::assertSame(['LENGTH(n)', 'OCTET_LENGTH(n)', 'BIT_LENGTH(f)'], $result->columns);
            self::assertSame([[1, 1, 8], [24, 24, 80], [null, null, null], [4, 4, 32]], $result->rows);
            self::assertSame([['3x', '3'], ['0.0000000314159265358979x', '3.14159e-8'], [null, null], ['1e15x', '1e15']], $db->query(
                "SELECT CONCAT(n, 'x'), CAST(f AS CHAR) FROM measures ORDER BY id",
            )->rows);
            self::assertSame([['3', '-0', 4, 17, 22, '-3.045102462551394e-15', '3.14159265358979e-8']], $db->query(
                'SELECT CONCAT(3e0), CONCAT(-0e0), CHAR_LENGTH(1e15), CHARACTER_LENGTH(1e-15), LENGTH(-3.0451024625513944e-15),'
                . ' CAST(-3.0451024625513944e-15 AS CHAR), CONCAT(3.14159265358979e-8)',
            )->rows);
            self::assertSame([['3,0.0000000314159265358979,1e15']], $db->query('SELECT GROUP_CONCAT(n ORDER BY id) FROM measures')->rows);
            $db->query('UPDATE measures SET n = 3.14159265358979e-9 WHERE id = 2');
            self::assertSame([['3.14159265358979e-9', '1e-300', '3.14159265358979e-9']], $db->query(
                'SELECT CONCAT(n), CAST(1e-300 AS CHAR), CONCAT(n + 0e0) FROM measures WHERE id = 2',
            )->rows);
            $db->query("UPDATE measures SET label = CONCAT('v', n)");
            self::assertSame([['v3'], ['v3.14159265358979e-9'], [null], ['v1e15']], $db->query('SELECT label FROM measures ORDER BY id')->rows);
        }
    }

    public function testCharacterLengthsKeepCountingAfterAnEmbeddedNul(): void
    {
        foreach ([true, false] as $passthrough) {
            $db = self::engine(['passthrough' => $passthrough]);
            $db->query('CREATE TABLE labels (id INT PRIMARY KEY, label VARCHAR(20) COLLATE utf8mb4_bin, data VARBINARY(20), n INT)');
            $db->query("INSERT INTO labels VALUES (1,'é\\0海','é\\0海',0),(2,'x','x',0),(3,NULL,NULL,0)");
            $result = $db->query('SELECT CHAR_LENGTH(label), CHARACTER_LENGTH(label), CHAR_LENGTH(data), LENGTH(label) FROM labels ORDER BY id');
            self::assertSame(['CHAR_LENGTH(label)', 'CHARACTER_LENGTH(label)', 'CHAR_LENGTH(data)', 'LENGTH(label)'], $result->columns);
            self::assertSame([[3, 3, 6, 6], [1, 1, 1, 1], [null, null, null, null]], $result->rows);
            $before = $db->stats()['direct'];
            self::assertSame([[3]], $db->query('SELECT CHAR_LENGTH(label) AS chars FROM labels WHERE id = 1')->rows);
            self::assertSame($before + (int) $passthrough, $db->stats()['direct']);
            self::assertSame([[1]], $db->query("SELECT id FROM labels WHERE CHARACTER_LENGTH(label) > '2'")->rows);
            self::assertSame([[3], [2], [1]], $db->query('SELECT id FROM labels ORDER BY CHAR_LENGTH(label)')->rows);
            $db->query('UPDATE labels SET n = CHAR_LENGTH(label)');
            self::assertSame([[3], [1], [null]], $db->query('SELECT n FROM labels ORDER BY id')->rows);
            self::assertSame([[3, 4, 6, 6, 6, 6]], $db->query(
                "SELECT CHAR_LENGTH(UPPER(label)), CHARACTER_LENGTH(CONCAT(label, 'x')), CHAR_LENGTH(BINARY label),"
                . " CHARACTER_LENGTH(CAST(label AS BINARY)), CHAR_LENGTH(X'C3A900E6B5B7'), CHAR_LENGTH(_binary'é\\0海') FROM labels WHERE id = 1",
            )->rows);
            self::assertSame([[0, 1, 6, 3, null, 12]], $db->query(
                "SELECT CHAR_LENGTH(''), CHAR_LENGTH('\\0'), CHAR_LENGTH('A\\0é\\0😀\\0'), CHARACTER_LENGTH('é\\0😀'), CHAR_LENGTH(NULL), CHAR_LENGTH(123456789012)",
            )->rows);
            self::assertSame([[3, 1, 0]], $db->query(
                "SELECT CHAR_LENGTH(CONCAT(IF(GET_LOCK('once',0), 'é\\0','x'), '風')), RELEASE_LOCK('once'), RELEASE_ALL_LOCKS()",
            )->rows);
        }
    }

    public function testSubstringsReadPastNulsAndSplitBinaryValuesByByte(): void
    {
        foreach ([true, false] as $passthrough) {
            $db = self::engine(['passthrough' => $passthrough]);
            $db->query('CREATE TABLE pages (id INT PRIMARY KEY, title VARCHAR(40), raw VARBINARY(40))');
            $db->query("INSERT INTO pages VALUES (1,'é\\0海x','é\\0海x'),(2,'a\\0漢','a\\0漢'),(3,NULL,NULL)");
            $result = $db->query('SELECT id, LEFT(title,3), SUBSTRING(title FROM 2 FOR 2), SUBSTR(title,-3,2), MID(title,3,1),'
                . ' CAST(title AS CHAR(3)) FROM pages ORDER BY id');
            self::assertSame(['id', 'LEFT(title,3)', 'SUBSTRING(title FROM 2 FOR 2)', 'SUBSTR(title,-3,2)', 'MID(title,3,1)', 'CAST(title AS CHAR(3))'], $result->columns);
            self::assertSame([
                [1, "é\0海", "\0海", "\0海", '海', "é\0海"],
                [2, "a\0漢", "\0漢", "a\0", '漢', "a\0漢"],
                [3, null, null, null, null, null],
            ], $result->rows);
            self::assertSame([
                [1, 'C3', 'B778', 'A900E6', 3, 'C3A900', 'B778'],
                [2, '61', 'BCA2', '00E6BC', 3, '6100E6', 'BCA2'],
                [3, null, null, null, null, null, null],
            ], $db->query('SELECT id, HEX(LEFT(raw,1)), HEX(RIGHT(raw,2)), HEX(SUBSTRING(raw FROM 2 FOR 3)), CHAR_LENGTH(SUBSTR(raw,1,3)),'
                . ' HEX(LEFT(CAST(title AS BINARY), 3)), HEX(RIGHT(BINARY title,2)) FROM pages ORDER BY id')->rows);
            self::assertSame([['ab', 'bcd', 'b', 'c', 'ab', 'ab', 'cd']], $db->query(
                "SELECT LEFT('abcd','2.8'),SUBSTR('abcd', '2.8'),MID('abcd',2.5e0,1),SUBSTR('abcd',2.5,1),"
                . " SUBSTR('abcd',1,2.5e0),MID('abcd','1x','2x'),SUBSTRING('abcd' FROM -2 FOR 3)",
            )->rows);
            self::assertSame([], $db->query("SELECT id FROM pages WHERE LEFT('a\\0海ñ\\0a',3) = title ORDER BY id")->rows);
            self::assertSame([['FF80', '00FE', '', '', '']], $db->query(
                "SELECT HEX(LEFT(x'FF806100FE',2)), HEX(RIGHT(x'FF806100FE',2)), HEX(SUBSTR(x'FF806100FE',-6)),"
                . " HEX(SUBSTRING(x'FF806100FE',0)), HEX(SUBSTRING(x'FF806100FE',1,-1))",
            )->rows);
            self::assertSame([["é\0海x", '', "é\0海x"]], $db->query(
                "SELECT LEFT('é\\0海x',18446744073709551615), SUBSTR('é\\0海x',18446744073709551615), SUBSTR('é\\0海x',1,18446744073709551615)",
            )->rows);
            self::assertSame([['B778', 'E6B5B778', 'C3A900E6B5B778', 'C3A900E6B5B778', '']], $db->query(
                "SELECT HEX(RIGHT(raw,'2e1')), HEX(RIGHT(title,'2e1')), HEX(RIGHT(raw,2147483648)),"
                . ' HEX(SUBSTR(title,1,2147483648)), SUBSTR(title,2147483648,1) FROM pages WHERE id = 1',
            )->rows);
            foreach (["SUBSTRING('abcd' FROM 1,2)", "SUBSTRING('abcd',1 FOR 2)"] as $invalid) {
                try {
                    $db->query("SELECT $invalid");
                    self::fail($invalid);
                } catch (QueryException $error) {
                    self::assertSame(1064, $error->errno);
                }
            }
        }
    }

    public function testNestedFunctionsKeepBinaryStringResults(): void
    {
        foreach ([true, false] as $passthrough) {
            $db = self::engine(['passthrough' => $passthrough]);
            $db->query('CREATE TABLE pages (id INT PRIMARY KEY, title VARCHAR(40), raw VARBINARY(40), note VARCHAR(40) COLLATE utf8mb4_bin)');
            $db->query("INSERT INTO pages VALUES (1,'é\\0海x','é\\0海x','é\\0海x'),(2,'a\\0漢','a\\0漢','a\\0漢'),(3,NULL,NULL,NULL)");
            self::assertSame([
                [3, 'B5B778', 9, 4, 'C38900E6B5B758', 'C3A900E6B5B778', 'C3A900E6B5B778', 7],
                [3, 'E6BCA2', 7, 3, '4100E6BCA2', '6100E6BCA2', '6100E6BCA2', 5],
                [null, null, null, null, null, null, null, null],
            ], $db->query("SELECT CHAR_LENGTH(LOWER(LEFT(raw,3))), HEX(UPPER(RIGHT(raw,3))), CHAR_LENGTH(CONCAT(raw,'ñ')),"
                . ' CHAR_LENGTH(LOWER(note)), HEX(UPPER(note)), HEX(LOWER(UNHEX(HEX(raw)))), HEX(UPPER(CONVERT(title USING binary))),'
                . ' CHAR_LENGTH(FROM_BASE64(TO_BASE64(raw))) FROM pages ORDER BY id')->rows);
            self::assertSame([
                ['C3A900E6B5B778', 'C3', 'B778', 9, 7, 7, 7, 7],
                ['6100E6BCA2', 'C3', 'BCA2', 7, 5, 5, 5, 5],
                [null, 'C3', null, 1, null, 0, null, null],
            ], $db->query("SELECT HEX(LOWER(UPPER(raw))), HEX(LEFT(UNHEX('C3A961'),1)), HEX(RIGHT(LOWER(CAST(title AS BINARY)),2)),"
                . " CHAR_LENGTH(CONCAT_WS('x',raw,'2')), CHAR_LENGTH(TRIM(raw)), CHAR_LENGTH(IFNULL(raw,'')),"
                . " CHAR_LENGTH(COALESCE(raw,title)), CHAR_LENGTH(REPLACE(raw,'x','X')) FROM pages ORDER BY id")->rows);
            self::assertSame([[7, 7, 5, 5, 14, 4, "é\0"], [5, 5, 4, 4, 10, 3, "a\0"], [null, null, null, null, null, 12, '12']], $db->query(
                'SELECT CHAR_LENGTH(IF(id=1,title,raw)), CHAR_LENGTH(CASE WHEN id=1 THEN title ELSE raw END),'
                . " CHAR_LENGTH(CONCAT(UNHEX('C3A9'),title)), CHAR_LENGTH(CONCAT(title,x'C3A9')), CHAR_LENGTH(CONCAT(title,raw)),"
                . ' CHAR_LENGTH(IFNULL(title,123456789012)), LEFT(IFNULL(title,123456789012),2) FROM pages ORDER BY id',
            )->rows);
            self::assertSame([[7, 7, 7, 'C3A900E6B5B778', 'C3A900E6B5B778', 'C38900E6B5B758C389']], $db->query(
                "SELECT CHAR_LENGTH(LTRIM(raw)), CHAR_LENGTH(RTRIM(raw)), CHAR_LENGTH(NULLIF(raw,'x')),"
                . " HEX(UCASE(CONVERT(raw USING binary))), HEX(LCASE(BINARY title)), HEX(UPPER(CONCAT(title,x'C3A9'))) FROM pages WHERE id = 1",
            )->rows);
            self::assertSame([[4, 8, 9, 4, 4, 5, 4]], $db->query(
                "SELECT CHAR_LENGTH(CONCAT(UNHEX('C3A9'),'ñ')), CHAR_LENGTH(CONCAT(CONVERT(title USING BINARY),'Z')),"
                . " CHAR_LENGTH(CONCAT(CASE WHEN id=1 THEN title ELSE raw END,'ñ')), CHAR_LENGTH(CONCAT(FROM_BASE64('w6k='),'ñ')),"
                . " CHAR_LENGTH(CONCAT(x'C3A9','ñ')), CHAR_LENGTH(CONCAT(note,'ñ')), CHAR_LENGTH(REPLACE(title,CAST('x' AS BINARY),'X')) FROM pages WHERE id = 1",
            )->rows);
            self::assertSame([['C3', 'C3', 'C3'], ['61', '61', '61'], ['', '', null]], $db->query(
                "SELECT HEX(LEFT(IFNULL(raw,''),1)), HEX(LEFT(COALESCE(raw,''),1)), HEX(LEFT(NULLIF(raw,'x'),1)) FROM pages ORDER BY id",
            )->rows);
            self::assertSame([[3, 3]], $db->query(
                "SELECT CHAR_LENGTH(CONCAT(UNHEX('C3A9'),id)), CHAR_LENGTH(CONCAT(UNHEX('C3A9'),UPPER('a'))) FROM pages WHERE id = 1",
            )->rows);
            self::assertSame([['6100E6BCA2', '6100E6BCA2', '6100E6BCA2']], $db->query(
                "SELECT HEX(UPPER(IFNULL(raw,'a'))), HEX(UPPER(COALESCE(raw,'x'))), HEX(UPPER(NULLIF(raw,'x'))) FROM pages WHERE id = 2",
            )->rows);
            self::assertSame([['12', '012', '23', '12']], $db->query(
                'SELECT LEFT(IFNULL(raw,123456789012),2), RIGHT(COALESCE(raw,123456789012),3), SUBSTRING(IF(id=1,raw,123456789012),2,2),'
                . ' RIGHT(IFNULL(BINARY title,123456789012),2) FROM pages WHERE id = 3',
            )->rows);
            self::assertSame([[5, 1, 0]], $db->query(
                "SELECT CHAR_LENGTH(CONCAT(IF(GET_LOCK('once',0),CAST('é' AS BINARY),title), '風')), RELEASE_LOCK('once'), RELEASE_ALL_LOCKS() FROM pages WHERE id = 1",
            )->rows);
        }
    }

    public function testCoalesceMeasuresAndSlicesTheSelectedString(): void
    {
        foreach ([true, false] as $passthrough) {
            $db = self::engine(['passthrough' => $passthrough]);
            $db->query('CREATE TABLE pages (id INT PRIMARY KEY, title VARCHAR(32), raw BLOB)');
            $db->query("INSERT INTO pages VALUES (1,'é\\0海',x'61'),(2,NULL,x'C3A900E6B5B7'),(3,NULL,NULL)");
            self::assertSame([
                [1, 3, 1, 'C3A9', 'E6B5B7', '00E6B5B7', '00'],
                [2, 6, 6, 'C3', 'B7', 'A900', 'B5'],
                [3, null, null, null, null, null, null],
            ], $db->query('SELECT id, CHAR_LENGTH(COALESCE(title,raw)), CHARACTER_LENGTH(COALESCE(raw,title)),'
                . ' HEX(LEFT(COALESCE(title,raw),1)), HEX(RIGHT(COALESCE(title,raw),1)),'
                . ' HEX(SUBSTRING(COALESCE(title,raw) FROM 2 FOR 2)), HEX(SUBSTR(COALESCE(title,raw),-2,1)) FROM pages ORDER BY id')->rows);
            self::assertSame([['00E6B5B7', 'C3A900'], ['B5B7', 'C3A9'], [null, null]], $db->query(
                "SELECT HEX(SUBSTRING(COALESCE(title,raw),-2)), HEX(SUBSTRING(COALESCE(title,raw),1,'2x')) FROM pages ORDER BY id",
            )->rows);
            self::assertSame([[6, 7, 'FF61', 'C3A900', '6180']], $db->query(
                "SELECT CHAR_LENGTH(COALESCE(_binary'a\\0é£',title)), CHAR_LENGTH(COALESCE(x'FF618063C3A900',title)),"
                . " HEX(LEFT(IFNULL(x'FF618063C3A900',title),2)), HEX(RIGHT(IFNULL(x'FF618063C3A900',title),2)),"
                . " HEX(SUBSTRING(IFNULL(x'FF618063C3A900',title),2,2)) FROM pages WHERE id = 1",
            )->rows);
            self::assertSame([['41', 'C3A900E6B5B7', 4, 2, 3]], $db->query(
                "SELECT HEX(UPPER(COALESCE(CAST(raw AS CHAR),x'C3A9'))), HEX(LOWER(COALESCE(UPPER(title),x'C3A9'))),"
                . " CHAR_LENGTH(CONCAT(UNHEX('C3A9'),CONVERT(title USING utf8mb4))), CHAR_LENGTH(CONCAT(UNHEX('C3A9'),CAST(id AS CHAR))),"
                . " CHAR_LENGTH(CONCAT(x'C3A9',UPPER('a'))) FROM pages WHERE id = 1",
            )->rows);
            self::assertSame([[3, null, 0]], $db->query(
                "SELECT CHAR_LENGTH(COALESCE(NULL,title,raw,GET_LOCK('miss',0))), RELEASE_LOCK('miss'), RELEASE_ALL_LOCKS() FROM pages WHERE id = 1",
            )->rows);
            self::assertSame([['FF', 0]], $db->query("SELECT HEX(LEFT(COALESCE(x'FF',GET_LOCK('second',0)),1)), RELEASE_ALL_LOCKS()")->rows);
            self::assertSame([[2], [2], [null]], $db->query('SELECT CHAR_LENGTH(LEFT(COALESCE(title,raw),2)) FROM pages ORDER BY id')->rows);
            self::assertSame([[1, 1, 3, 3, 'C3A9', '00E6B5B7'], [1, 1, 6, 6, 'C3', 'B5B7'], [null, null, 2, 4, 'C3', '3430']], $db->query(
                'SELECT CHAR_LENGTH(LEFT(COALESCE(title,raw),1)), CHAR_LENGTH(RIGHT(COALESCE(title,raw),1)),'
                . " CHAR_LENGTH(COALESCE(COALESCE(title,raw),x'C3A9')), CHAR_LENGTH(COALESCE(title,raw,1e15)),"
                . " HEX(LEFT(COALESCE(NULL,COALESCE(title,raw),x'C3A9'),1)), HEX(RIGHT(COALESCE(title,raw,12.340),2)) FROM pages ORDER BY id",
            )->rows);
        }
    }

    public function testHexAndBase64AsBinaryStrings(): void
    {
        foreach ([true, false] as $passthrough) {
            $db = self::engine(['passthrough' => $passthrough]);
            self::assertSame([['0012', '', null, null, null, '0A', '0123', '123456789012', '0ABC', '00ABFF']], $db->query(
                "SELECT HEX(UNHEX('012')), HEX(UNHEX('')), HEX(UNHEX(NULL)), HEX(UNHEX('12G')), HEX(UNHEX(' a')),"
                . " HEX(UNHEX('A')), HEX(UNHEX(123)), HEX(UNHEX(123456789012)), HEX(UNHEX('ABC')), HEX(UNHEX('00abFF'))",
            )->rows);
            self::assertSame([[str_repeat('eHh4', 19), str_repeat('eHh4', 19) . "\neA==", null, '61', '61', null, '00', '', '41', null]], $db->query(
                "SELECT TO_BASE64(REPEAT('x',57)), TO_BASE64(REPEAT('x',58)), HEX(FROM_BASE64('YQ')), HEX(FROM_BASE64('YQ==')),"
                . " HEX(FROM_BASE64('YQ= = ')), HEX(FROM_BASE64('YQ==YQ==')), HEX(FROM_BASE64('AB==')), HEX(FROM_BASE64('')),"
                . " HEX(FROM_BASE64('Q  Q==')), HEX(FROM_BASE64('YQ='))",
            )->rows);
        }
    }

    public function testStringPositionsAndLengths(): void
    {
        foreach ([true, false] as $passthrough) {
            $db = self::engine(['passthrough' => $passthrough]);
            foreach ([
                "CHAR_LENGTH('海x'), CHARACTER_LENGTH('海x'), LENGTH('海x'), BIT_LENGTH('海x'), OCTET_LENGTH('海x')" => [2, 2, 4, 32, 4],
                "BIT_LENGTH(NULL), BIT_LENGTH(''), BIT_LENGTH(X'0001FF'), CHARACTER_LENGTH(X'0001FF'), BIT_LENGTH(123456789012), BIT_LENGTH(-5.00)" => [null, 0, 24, 3, 96, 40],
                "INSERT('abc', 0, 1, 'X'), INSERT('abc', 4, 1, 'X'), INSERT('abc', 1, 0, 'X'), INSERT('abc', 3, 1, 'X')" => ['abc', 'abc', 'Xabc', 'abX'],
                "INSERT('aéあ', 2, 1, '😀'), INSERT('ñ', 2, 1, 'X'), INSERT('abc', 2, -1, 'X'), INSERT('abc', 2, 99, 'X')" => ['a😀あ', 'ñX', 'aX', 'aX'],
                "INSERT('abcd', 1.5, 1.5, 'X'), INSERT('abcd', '1.8', '1.8', 'X'), INSERT('abc', 2, NULL, 'X')" => ['aXd', 'Xbcd', null],
                "LEFT('abcd', 2.5), RIGHT('abcd', 2.5e0), REPEAT('a', 2.5), SPACE(1.7)" => ['abc', 'cd', 'aaa', '  '],
                "LEFT('abcd', '2.8'), RIGHT('abcd', 1.6), REPEAT('a', '2.8'), SPACE(2.5e0)" => ['ab', 'cd', 'aa', '  '],
                "LPAD('a', 4.5, 'ñü'), RPAD('a', 3.6, 'ñü'), LPAD('x', -0.5, 'z'), RPAD('abc', 1.1, '')" => ['ñüñüa', 'añüñ', null, 'a'],
            ] as $expressions => $expected) {
                self::assertSame([$expected], $db->query("SELECT $expressions")->rows, $expressions);
            }
            $db->query('CREATE TABLE lengths (d DOUBLE, n DECIMAL(5,2))');
            $db->query('INSERT INTO lengths VALUES (2.5, 2.5)');
            self::assertSame([[32, 4, 4, 4]], $db->query('SELECT BIT_LENGTH(n), CHARACTER_LENGTH(n), OCTET_LENGTH(n), LENGTH(n) FROM lengths')->rows);
            self::assertSame([['ab', 'abc', 'abc']], $db->query("SELECT LEFT('abcd', d), LEFT('abcd', n), LEFT('abcd', 5 / 2) FROM lengths")->rows);
            $db->query('UPDATE lengths SET d = 1.8');
            foreach ([
                "LEFT('abcd', d)" => 'ab', "RIGHT('abcd', d)" => 'cd', "REPEAT('c', d)" => 'cc', 'SPACE(d)' => '  ',
                "LPAD('a', d, 'x')" => 'xa', "RPAD('a', d, 'x')" => 'ax', "INSERT('abc', d, d, 'z')" => 'az',
            ] as $call => $expected) {
                self::assertSame([[$expected]], $db->query("SELECT $call FROM lengths")->rows, $call);
            }
        }
    }

    public function testCursorConsumesOneStatementAndReleasesItOnEarlyStop(): void
    {
        $engine = self::engine();
        $engine->query('CREATE TABLE stream_test (id INT PRIMARY KEY, label VARCHAR(50))');
        $engine->query("INSERT INTO stream_test VALUES (1, 'café'), (2, 'Zoe')");
        $before = $engine->stats();
        $cursor = $engine->cursor('SELECT id, label FROM stream_test ORDER BY id');
        self::assertSame(['id', 'label'], $cursor->columns);
        self::assertSame($before['direct'] + 1, $engine->stats()['direct']);
        self::assertSame([1, 'café'], $cursor->fetch());
        $cursor->close();
        self::assertFalse($cursor->fetch());
        self::assertSame([[2]], $engine->query('SELECT COUNT(*) FROM stream_test')->rows);
        self::assertSame([[1, 'café'], [2, 'Zoe']], iterator_to_array($engine->cursor('SELECT id, label FROM stream_test ORDER BY id')));
        self::assertSame([[1, 'café'], [2, 'Zoe']], $engine->query('SELECT id, label FROM stream_test ORDER BY id')->rows);
        $before = $engine->stats()['translated'];
        self::assertSame([['café,Zoe']], iterator_to_array($engine->cursor('SELECT GROUP_CONCAT(label ORDER BY id) FROM stream_test')));
        self::assertSame($before + 1, $engine->stats()['translated']);
        $this->expectException(\MysqlSqliteBridge\QueryException::class);
        $engine->cursor('DELETE FROM stream_test');
    }

    public function testCursorDoesNotMaterializeRowsBeforeFetch(): void
    {
        $engine = self::engine();
        $engine->query('CREATE TABLE stream_test (id INT PRIMARY KEY)');
        $engine->query('INSERT INTO stream_test VALUES (1), (2), (3)');
        $visits = 0;
        $observe = static function (int $id) use (&$visits): int {
            ++$visits;
            return $id;
        };
        if (method_exists($engine->pdo(), 'createFunction')) {
            $engine->pdo()->createFunction('observe_row', $observe, 1);
        } else {
            $engine->pdo()->sqliteCreateFunction('observe_row', $observe, 1);
        }
        $cursor = $engine->cursor('SELECT observe_row(id) FROM stream_test');
        self::assertLessThanOrEqual(1, $visits);
        self::assertSame([1], $cursor->fetch());
        self::assertLessThanOrEqual(2, $visits);
        $cursor->close();
        self::assertLessThan(3, $visits);
        self::assertSame([[3]], $engine->query('SELECT COUNT(*) FROM stream_test')->rows);
    }

    public function testCursorDoesNotReplayASelectToRecoverColumnNames(): void
    {
        $engine = self::engine();
        $engine->query('CREATE TABLE stream_test (id INT PRIMARY KEY, label VARCHAR(50))');
        $engine->query("INSERT INTO stream_test VALUES (1, 'año'), (2, 'ano')");
        $visits = 0;
        // LOWER is eligible for direct execution. SQLite changes the quotes in the column name.
        $observe = static function (string $text) use (&$visits): string {
            ++$visits;
            return strtolower($text);
        };
        if (method_exists($engine->pdo(), 'createFunction')) {
            $engine->pdo()->createFunction('lower', $observe, 1);
        } else {
            $engine->pdo()->sqliteCreateFunction('lower', $observe, 1);
        }
        $cursor = $engine->cursor('SELECT lower("Z") FROM stream_test');
        self::assertSame(['lower("Z")'], $cursor->columns);
        self::assertSame([['z'], ['z']], iterator_to_array($cursor));
        self::assertSame(2, $visits);

        // A missing collation prevents preparation, before any row has been evaluated.
        $collations = static fn (): array => $engine->pdo()->query('PRAGMA collation_list')->fetchAll(\PDO::FETCH_COLUMN, 1);
        self::assertNotContains('utf8mb4_spanish_ci', $collations());
        $cursor = $engine->cursor('SELECT lower(label) FROM stream_test ORDER BY label COLLATE utf8mb4_spanish_ci');
        self::assertSame([['ano'], ['año']], iterator_to_array($cursor));
        self::assertContains('utf8mb4_spanish_ci', $collations());
        self::assertSame(4, $visits);
    }

    public function testCursorReadsTypedRowsOnTheCurrentTransaction(): void
    {
        $engine = self::engine();
        $engine->query('CREATE TABLE stream_test (id INT PRIMARY KEY, label VARCHAR(50), raw_value BLOB, amount DECIMAL(10,2), created DATETIME)');
        $engine->query('START TRANSACTION');
        $engine->query("INSERT INTO stream_test VALUES (1, 'niño', X'0041ff', 10.25, '2026-03-01 11:22:33'), (2, NULL, NULL, NULL, NULL)");
        $sql = 'SELECT id, label AS label, raw_value AS label, amount, created FROM stream_test ORDER BY id';
        $result = $engine->query($sql);
        $cursor = $engine->cursor($sql);
        self::assertSame($result->columns, $cursor->columns);
        self::assertSame($result->computed, $cursor->computed);
        self::assertSame($result->rows[0], $cursor->fetch());
        self::assertSame([[2, null, null, null, null]], iterator_to_array($cursor));
        $engine->query('ROLLBACK');
        self::assertSame([], iterator_to_array($engine->cursor($sql)));
    }

    public function testCursorReportsFetchErrorsAndReleasesTheStatement(): void
    {
        $engine = self::engine();
        $engine->query('CREATE TABLE stream_test (id INT PRIMARY KEY)');
        $engine->query('INSERT INTO stream_test VALUES (1), (2)');
        $cursor = $engine->cursor('SELECT abs(CASE WHEN id = 2 THEN -9223372036854775808 ELSE id END) FROM stream_test');
        self::assertSame([1], $cursor->fetch());
        try {
            $cursor->fetch();
            self::fail('The second row should fail');
        } catch (\MysqlSqliteBridge\QueryException $error) {
            self::assertSame('HY000', $error->sqlState);
        }
        self::assertFalse($cursor->fetch());
        self::assertSame([[2]], $engine->query('SELECT COUNT(*) FROM stream_test')->rows);
    }

    public function testStreamingSelectsKeepQuotedDelimitersAndComments(): void
    {
        foreach ([true, false] as $passthrough) {
            $db = self::engine(['passthrough' => $passthrough]);
            foreach (['select', 'cursor'] as $method) {
                $cursor = $db->$method("/* ; */ SELECT 'a;b', 'c?d' /* ; */;");
                self::assertSame([['a;b', 'c?d']], iterator_to_array($cursor));
                try {
                    $db->$method("SELECT 'a;b'; SELECT 2");
                    self::fail('Second statement accepted');
                } catch (QueryException $e) {
                    self::assertSame([1235, '42000'], [$e->errno, $e->sqlState]);
                }
            }
        }
    }

    public function testCursorRejectsMultipleStatementsAndWritesBeforeExecutingThem(): void
    {
        $engine = self::engine();
        $engine->query('CREATE TABLE stream_test (id INT PRIMARY KEY)');
        $engine->query('INSERT INTO stream_test VALUES (1)');
        self::assertSame([[1]], iterator_to_array($engine->cursor('select id FROM stream_test')));
        foreach (['SELECT id FROM stream_test; DELETE FROM stream_test',
            'DELETE FROM stream_test WHERE id IN (SELECT id FROM stream_test)'] as $sql) {
            try {
                $engine->cursor($sql);
                self::fail('A cursor must reject writes and multiple statements');
            } catch (\MysqlSqliteBridge\QueryException $error) {
                self::assertSame(1235, $error->errno);
            }
        }
        self::assertSame([[1]], $engine->query('SELECT id FROM stream_test')->rows);
    }

    public function testCursorRejectsMetadataBeforeBufferingIt(): void
    {
        $engine = self::engine();
        $before = $engine->stats();
        try {
            $engine->cursor('SELECT column_name FROM information_schema.columns');
            self::fail('Metadata has no portable streaming statement');
        } catch (QueryException $error) {
            self::assertSame(1235, $error->errno);
        }
        self::assertSame($before, $engine->stats());
    }

    public function testCursorTranslatesASelectThatCannotBePreparedDirectly(): void
    {
        $engine = self::engine();
        $engine->query('CREATE TABLE b (id INT, name VARCHAR(20)) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        $engine->query("INSERT INTO b VALUES (1, 'José'), (2, 'JOSE'), (3, 'Jane')");
        foreach ([
            "SELECT id, name AS data FROM b HAVING data LIKE '%jose%' ORDER BY id",
            "SELECT id, CONCAT(name, '') AS data FROM b HAVING data LIKE 'JOSÉ' ORDER BY id",
        ] as $sql) {
            $translated = $engine->stats()['translated'];
            self::assertSame([[1, 'José'], [2, 'JOSE']], iterator_to_array($engine->cursor($sql)));
            self::assertSame($translated + 1, $engine->stats()['translated']);
        }
    }

    public function testCursorDoesNotRetryASelectAfterItsFunctionFails(): void
    {
        foreach ([['abs', true], ['abs', false], ['crash_on_read', false]] as [$name, $direct]) {
            $engine = self::engine(['passthrough' => $direct]);
            $engine->query('CREATE TABLE stream_test (id INT PRIMARY KEY)');
            $engine->query('INSERT INTO stream_test VALUES (1), (2)');
            $pdo = $engine->pdo();
            $before = $engine->stats()['translated'];
            $visits = 0;
            // Even a genuine SQLite error in a nested query cannot justify replaying the outer SELECT.
            $connection = \WeakReference::create($pdo);
            $crash = static function (int $id) use (&$visits, $connection, $name): int {
                if (++$visits === 1) {
                    if ($name === 'crash_on_read') {
                        throw new \RuntimeException('no such collation sequence: utf8mb4_spanish_ci');
                    }
                    $connection->get()->query("SELECT 'A' = 'a' COLLATE utf8mb4_spanish_ci");
                }

                return $id;
            };
            if (method_exists($pdo, 'createFunction')) {
                $pdo->createFunction($name, $crash, 1);
            } else {
                $pdo->sqliteCreateFunction($name, $crash, 1);
            }
            try {
                $engine->cursor("SELECT $name(id) FROM stream_test")->fetch();
                self::fail('The SQLite function must fail');
            } catch (QueryException $error) {
                self::assertStringContainsString('no such collation sequence: utf8mb4_spanish_ci', $error->getMessage());
                self::assertSame(1, $visits);
                self::assertSame($before + (int) !$direct, $engine->stats()['translated']);
                self::assertNotContains('utf8mb4_spanish_ci', $pdo->query('PRAGMA collation_list')->fetchAll(\PDO::FETCH_COLUMN, 1));
            }
        }
    }

    public function testCursorLearnsCollationsBeforeTranslationAfterReopening(): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'shim');
        try {
            $engine = Engine::open($file, ['translator' => MYSQL_SHIM_TRANSLATOR]);
            $engine->query("SELECT 'a' = 'A' COLLATE utf8mb4_spanish_ci");
            $engine->pdo()->exec('CREATE TABLE stream_test (label TEXT COLLATE utf8mb4_spanish_ci)');
            $engine->pdo()->exec("INSERT INTO stream_test VALUES ('año'), ('ano')");
            unset($engine);

            $engine = Engine::open($file, ['translator' => MYSQL_SHIM_TRANSLATOR, 'passthrough' => false]);
            self::assertSame([[2]], iterator_to_array($engine->cursor('SELECT COUNT(DISTINCT label) FROM stream_test')));
            $sql = "SELECT 'x' AS `? COLLATE utf8mb4_danish_ci`, COUNT(DISTINCT label COLLATE 'utf8mb4_swedish_ci') FROM stream_test";
            self::assertSame([['x', 1]], iterator_to_array($engine->cursor($sql)));
            $pdo = $engine->pdo();
            self::assertNotContains('utf8mb4_danish_ci', $pdo->query('PRAGMA collation_list')->fetchAll(\PDO::FETCH_COLUMN, 1));
            if (method_exists($pdo, 'createCollation')) {
                $pdo->createCollation('utf8mb4_danish_ci', 'strcmp');
            } else {
                $pdo->sqliteCreateCollation('utf8mb4_danish_ci', 'strcmp');
            }
            self::assertSame([[2]], iterator_to_array($engine->cursor('SELECT COUNT(DISTINCT label COLLATE utf8mb4_danish_ci) FROM stream_test')));
            $sql = "SELECT COUNT(DISTINCT label COLLATE 'UTF8MB4_ES_0900_AI_CI'), COUNT(DISTINCT label COLLATE 'utf8mb4_german2_ci') FROM stream_test";
            self::assertSame([[2, 1]], iterator_to_array($engine->cursor($sql)));
        } finally {
            unset($engine, $pdo);
            unlink($file);
        }
    }

    public function testTranslatedCursorRefreshesCollationsAfterExternalDdl(): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'shim');
        try {
            $reader = Engine::open($file, ['translator' => MYSQL_SHIM_TRANSLATOR]);
            // A quoted identifier under ANSI_QUOTES leaves the SELECT to the translator.
            $reader->query("SET SESSION sql_mode = 'ANSI_QUOTES'");
            self::assertSame([[1]], iterator_to_array($reader->cursor('SELECT 1')));

            $writer = Engine::open($file, ['translator' => MYSQL_SHIM_TRANSLATOR]);
            $writer->query("SELECT 'a' = 'A' COLLATE utf8mb4_spanish_ci");
            $writer->pdo()->exec('CREATE TABLE stream_test (label TEXT COLLATE utf8mb4_spanish_ci)');
            $writer->pdo()->exec("INSERT INTO stream_test VALUES ('año'), ('ano')");
            self::assertSame([[2]], iterator_to_array($reader->cursor('SELECT COUNT(DISTINCT "label") FROM stream_test')));
        } finally {
            unset($reader, $writer);
            unlink($file);
        }
    }

    private static function withUsers(array $options = []): Engine
    {
        $engine = self::engine($options);
        $engine->query(self::USERS);

        return $engine;
    }

    public function testNamedLocksInExpressionsBelongToOneSession(): void
    {
        foreach ([true, false] as $passthrough) {
            $db = self::engine(['passthrough' => $passthrough]);
            $other = self::engine(['passthrough' => $passthrough]);
            self::assertNotSame($db->query('SELECT CONNECTION_ID()')->rows, $other->query('SELECT CONNECTION_ID()')->rows);
            self::assertSame([[1, null, null]], $db->query("SELECT IS_FREE_LOCK ('a'), IS_USED_LOCK('a'), RELEASE_LOCK('a')")->rows);
            $db->query('START TRANSACTION');
            $result = $db->query("SELECT GET_LOCK('A', 0), 2, IS_FREE_LOCK('a') + 0 AS busy, IS_USED_LOCK('a') = CONNECTION_ID() AS mine");
            self::assertSame([["GET_LOCK('A', 0)", '2', 'busy', 'mine'], [[1, 2, 0, 1]]], [$result->columns, $result->rows]);
            self::assertSame([[1]], $db->query("SELECT GET_LOCK(CONCAT('a', ''), NULL) AS locked")->rows);
            $db->query('ROLLBACK');
            self::assertSame([[1]], $other->query("SELECT IS_FREE_LOCK('a')")->rows);
            self::assertSame([[1, 0, 1, 1, null]], $db->query("SELECT RELEASE_LOCK('a'), IS_FREE_LOCK('A'), RELEASE_LOCK('A'), IS_FREE_LOCK('a'), RELEASE_LOCK('a')")->rows);
            self::assertSame([[1], [1]], $db->query("SELECT GET_LOCK('ñ', 1) FROM (SELECT 1 UNION ALL SELECT 2) t")->rows);
            self::assertSame([[0, 1, 1, 1]], $db->query("SELECT IS_FREE_LOCK('Ñ'), IS_FREE_LOCK('n'), GET_LOCK(REPEAT('x', 64), 1), GET_LOCK('x)', 0)")->rows);
            self::assertSame([[4, 0, 1]], $db->query("SELECT RELEASE_ALL_LOCKS(), RELEASE_ALL_LOCKS(), IS_FREE_LOCK('ñ')")->rows);
            foreach (["GET_LOCK('', 0)" => 3057, 'IS_FREE_LOCK(NULL)' => 3057, "RELEASE_LOCK('😀')" => 3057, "GET_LOCK(x'FF', 0)" => 3057,
                "GET_LOCK(REPEAT('x', 65), 0)" => 4163, "GET_LOCK('x')" => 1582] as $call => $errno) {
                try {
                    $db->query("SELECT $call");
                    self::fail($call);
                } catch (QueryException $e) {
                    self::assertSame([$errno, '42000'], [$e->errno, $e->sqlState], $call);
                }
            }
        }
    }

    public function testSessionDefaultsAndSetNames(): void
    {
        $query = 'SELECT @@character_set_client, @@session.character_set_connection, @@CHARACTER_SET_RESULTS, @@collation_connection';
        foreach ([true, false] as $passthrough) {
            $db = self::engine(['passthrough' => $passthrough]);
            self::assertSame([[1, 1, '+00:00']], $db->query('SELECT @@AUTOCOMMIT, @@session.foreign_key_checks, @@time_zone')->rows);
            self::assertSame([['utf8mb4', 'utf8mb4', 'utf8mb4', 'utf8mb4_general_ci']], $db->query($query)->rows);
            $db->query("SET time_zone='+03:00', autocommit=OFF, foreign_key_checks=0");
            self::assertSame([[0, 0, '+03:00']], $db->query('SELECT @@autocommit, @@foreign_key_checks, @@time_zone')->rows);
            $db->query('SET autocommit=DEFAULT, time_zone=DEFAULT, foreign_key_checks=1');
            self::assertSame([[1, 1, '+00:00']], $db->query('SELECT @@autocommit, @@foreign_key_checks, @@time_zone')->rows);
            foreach ([
                'utf8mb4' => ['utf8mb4', 'utf8mb4_0900_ai_ci'],
                "'UTF8MB4' COLLATE 'UTF8MB4_BIN'" => ['utf8mb4', 'utf8mb4_bin'],
                'utf8' => ['utf8mb3', 'utf8mb3_general_ci'],
                'utf8mb3 COLLATE utf8_unicode_ci' => ['utf8mb3', 'utf8mb3_unicode_ci'],
                'DEFAULT' => ['utf8mb4', 'utf8mb4_0900_ai_ci'],
                'utf8mb4 COLLATE utf8mb4_unicode_ci' => ['utf8mb4', 'utf8mb4_unicode_ci'],
            ] as $names => [$charset, $collation]) {
                $db->query("SET NAMES $names");
                self::assertSame([[$charset, $charset, $charset, $collation]], $db->query($query)->rows, $names);
            }
            foreach (['latin1_swedish_ci' => [1253, '42000'], 'utf8mb4_impossible_ci' => [1273, 'HY000'], 'DEFAULT' => [1064, '42000']] as $collation => $error) {
                try {
                    $db->query("SET NAMES utf8mb4 COLLATE $collation");
                    self::fail($collation);
                } catch (QueryException $e) {
                    self::assertSame($error, [$e->errno, $e->sqlState]);
                }
            }
            $db->query('SET NAMES latin1');
            self::assertSame([['utf8mb4_unicode_ci']], $db->query('SELECT @@collation_connection')->rows);
            self::assertSame([['utf8mb4_general_ci']], self::engine()->query('SELECT @@collation_connection')->rows);
        }
        $db = self::engine(['mysql_version' => 50744]);
        $db->query('SET NAMES utf8mb4');
        self::assertSame([['utf8mb4_general_ci']], $db->query('SELECT @@collation_connection')->rows);
        $db->query('SET NAMES utf8');
        self::assertSame([['utf8', 'utf8', 'utf8', 'utf8_general_ci']], $db->query($query)->rows);
    }

    public function testConfiguredVariablesAreAnswered(): void
    {
        $engine = self::engine(['variables' => ['max_allowed_packet' => 123]]);

        self::assertSame([['123']], $engine->query('SELECT @@max_allowed_packet')->rows);
        self::assertSame(1, $engine->stats()['canned']);
    }

    public function testFullTextSettingsTogether(): void
    {
        $engine = self::engine();
        $sql = 'SELECT @@innodb_ft_min_token_size, @@innodb_ft_enable_stopword';
        self::assertSame([[3, 1]], $engine->query($sql)->rows);
        self::assertSame([[84, 1]], $engine->query('SELECT @@GLOBAL.innodb_ft_max_token_size, @@LOCAL.innodb_ft_enable_stopword')->rows);
        self::assertSame(2, $engine->stats()['canned']);
        foreach (['SESSION.innodb_ft_min_token_size', 'local.INNODB_FT_MAX_TOKEN_SIZE'] as $name) {
            try {
                $engine->query("SELECT @@$name");
                self::fail($name);
            } catch (QueryException $e) {
                self::assertSame([1238, 'HY000'], [$e->errno, $e->sqlState]);
            }
        }
    }

    public function testACommentIsAStatementAndABlankIsNot(): void
    {
        foreach (['-- x', "/* x */\n", '# x', '/* x */;'] as $sql) {
            $result = self::engine()->query($sql);
            self::assertFalse($result->hasRows, $sql);
            self::assertSame(0, $result->affectedRows, $sql);
        }
        foreach (['', " \r\n\t", ';'] as $sql) {
            try {
                self::engine()->query($sql);
                self::fail('A blank must be refused.');
            } catch (QueryException $e) {
                self::assertSame(['Query was empty', '42000', 1065], [$e->getMessage(), $e->sqlState, $e->errno]);
            }
        }
    }

    public function testTheTablesAboutWhatDoesNotExistAreEmpty(): void
    {
        $engine = self::engine();

        self::assertSame([], $engine->query("SELECT ROUTINE_NAME, ROUTINE_TYPE FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = 'moodle'")->rows);
        foreach (['TRIGGERS' => 22, 'VIEWS' => 10, 'EVENTS' => 24, 'PARAMETERS' => 16, 'routines' => 31] as $table => $columns) {
            $result = $engine->query('SELECT * FROM information_schema.' . $table);
            self::assertSame([], $result->rows, $table);
            self::assertCount($columns, $result->columns, $table);
        }
        self::assertSame([[0]], $engine->query('SELECT COUNT(*) FROM `information_schema`.`views` AS v WHERE v.TABLE_SCHEMA = DATABASE()')->rows);
    }

    /** @return iterable<string, array{string, int, string}> */
    public static function mistakes(): iterable
    {
        yield 'a column that does not exist' => ['SELECT nope FROM mdl_user', 1054, '42S22'];
        yield 'a column in two tables' => ['SELECT name FROM mdl_user a, mdl_user b', 1052, '23000'];
        yield 'a function that does not exist' => ['SELECT NOPE(1)', 1305, '42000'];
        yield 'an index that does not exist' => ['DROP INDEX nope ON mdl_user', 1091, '42000'];
        yield 'something that does not parse' => ['SELECT 1 FROM', 1064, '42000'];
        yield 'a text in a number' => ["INSERT INTO mdl_user (name, age) VALUES ('x', 'abc')", 1366, 'HY000'];
        yield 'a column that cannot be written' => ['INSERT INTO mdl_user (nope) VALUES (1)', 1054, '42S22'];
        yield 'more values than columns' => ["INSERT INTO mdl_user (name) VALUES ('a', 1)", 1136, '21S01'];
        yield 'fewer values than columns' => ["INSERT INTO mdl_user (name, age) VALUES ('a', 1), ('b')", 1136, '21S01'];
        yield 'a query with more values than columns' => ['REPLACE INTO mdl_user (name) SELECT name, age FROM mdl_user', 1136, '21S01'];
        yield 'queries that do not match' => ['SELECT 1 UNION SELECT 1, 2', 1222, '21000'];
        yield 'two columns for one value' => ['SELECT (SELECT 1, 2)', 1241, '21000'];
        yield 'an aggregate in WHERE' => ['SELECT id FROM mdl_user WHERE SUM(id) > 1', 1111, 'HY000'];
        yield 'a parent that does not exist' => ['INSERT INTO child VALUES (99)', 1452, '23000'];
        yield 'a parent that will not exist' => ['UPDATE child SET parent_id = 99', 1452, '23000'];
        yield 'a parent that is needed' => ['DELETE FROM mdl_user', 1451, '23000'];
    }

    #[DataProvider('mistakes')]
    public function testMistakesHaveTheNumberOfMysql(string $sql, int $errno, string $sqlState): void
    {
        $engine = self::withUsers();
        $engine->query('CREATE TABLE child (parent_id BIGINT NOT NULL, CONSTRAINT c FOREIGN KEY (parent_id) REFERENCES mdl_user (id)) ENGINE = InnoDB');
        $engine->query("INSERT INTO mdl_user (name) VALUES ('ana')");
        $engine->query('INSERT INTO child VALUES (1)');

        try {
            $engine->query($sql);
            self::fail($sql);
        } catch (QueryException $e) {
            self::assertSame([$errno, $sqlState], [$e->errno, $e->sqlState], $e->getMessage());
        }
    }

    public function testTextQueriesCannotTurnAnUnboundParameterIntoNull(): void
    {
        foreach ([true, false] as $passthrough) {
            $engine = self::engine(['passthrough' => $passthrough, 'mysql_version' => 80400]);
            $engine->query('CREATE TABLE book (id INT PRIMARY KEY, label VARCHAR(20))');
            $engine->query("INSERT INTO book VALUES (1, 'a'), (2, 'b')");
            foreach ([
                'DELETE FROM book WHERE ? IS NULL',
                'DELETE FROM book WHERE ?1 IS NULL',
                'DELETE FROM book WHERE :label IS NULL',
                'DELETE FROM book WHERE :1 IS NULL',
                'DELETE FROM book WHERE :ñ IS NULL',
                'DELETE FROM book WHERE 0 /*!80400 OR ? IS NULL */',
                // The MySQL lexer stops at this invalid unquoted identifier. SQLite accepts it.
                'DELETE FROM book WHERE EXISTS (SELECT 1 AS 😀) AND ? IS NULL',
                'UPDATE book SET label = ?',
                'INSERT INTO book VALUES (3, ?)',
                'SELECT ?',
            ] as $sql) {
                try {
                    $engine->query($sql);
                    self::fail($sql);
                } catch (QueryException $e) {
                    self::assertSame([1064, '42000'], [$e->errno, $e->sqlState], $sql);
                }
            }
            self::assertSame([[1, 'a'], [2, 'b']], $engine->query('SELECT * FROM book ORDER BY id')->rows);
        }
    }

    public function testQuotedMarkersAndDollarIdentifiersAreData(): void
    {
        $engine = self::engine();
        $engine->query('CREATE TABLE book (`$fee` INT NOT NULL, `?` INT)');
        $engine->query('INSERT INTO book VALUES (7, 9)');
        $engine->query('DELETE FROM book WHERE $fee IS NULL /* ? */');
        $engine->query('DELETE FROM book WHERE 0 /*!99999 OR ? IS NULL */');
        self::assertSame([[7, 9, '?']], $engine->query("SELECT \$fee, `?`, '?' FROM book -- ?\n")->rows);
    }

    public function testAQuotedIdentifierEndingInABackslashDoesNotHideAnUnboundMarker(): void
    {
        $engine = self::engine();
        $engine->query('CREATE TABLE book (`abc\\` INT)');
        $engine->query('INSERT INTO book VALUES (1), (2)');
        $engine->query("SET SESSION sql_mode = 'ANSI_QUOTES'");
        try {
            $engine->query('DELETE FROM book WHERE "abc\\" IS NULL OR ? IS NULL -- "');
            self::fail('An unbound parameter was accepted');
        } catch (QueryException $e) {
            self::assertSame(1064, $e->errno);
        }
        self::assertSame([[1], [2]], $engine->query('SELECT * FROM book ORDER BY 1')->rows);
    }

    public function testAnyValueOfAGroup(): void
    {
        $engine = self::withUsers();
        $engine->query("INSERT INTO mdl_user (name, age) VALUES ('ana', 5), ('eva', 6)");

        self::assertSame([['ANA', 5], ['EVA', 6]], $engine->query('SELECT ANY_VALUE(UPPER(name)) AS n, ANY_VALUE(age) FROM mdl_user GROUP BY name ORDER BY n')->rows);
    }

    public function testEmptyAndExplicitInsertDefaults(): void
    {
        foreach ([true, false] as $passthrough) {
            $db = self::engine(['passthrough' => $passthrough]);
            $db->query("CREATE TABLE d (id INT AUTO_INCREMENT PRIMARY KEY, label VARCHAR(20) NOT NULL DEFAULT 'a''b', n INT DEFAULT (40 + 2),"
                . " data VARBINARY(5) DEFAULT x'00FF', made DATETIME DEFAULT CURRENT_TIMESTAMP, extra INT, size ENUM('tiny','big') NOT NULL)");
            foreach ([
                'insert into d ( ) values ( )' => [1, 1],
                'INSERT INTO d VALUES (), ()' => [2, 2],
                'REPLACE INTO d () VALUES ()' => [1, 4],
                "INSERT INTO d (label, n) VALUES (DEFAULT,3), (CONCAT('x', 'y'),DEFAULT), ('DEFAULT',7)" => [3, 5],
                'INSERT INTO d SET label=DEFAULT, n=8' => [1, 8],
                "INSERT INTO d (id, label) VALUES (10,'hi'), (default, DEFAULT)" => [2, 11],
                "INSERT INTO d (n, label, id) VALUES (DEFAULT, 'new', DEFAULT), (1, DEFAULT, 99)" => [2, 13],
            ] as $sql => [$count, $first]) {
                $result = $db->query($sql);
                self::assertSame([$count, $first], [$result->affectedRows, $result->insertId], $sql);
                self::assertSame([[$first]], $db->query('SELECT LAST_INSERT_ID()')->rows, $sql);
            }
            self::assertSame([[12]], $db->query("SELECT COUNT(*) FROM d WHERE HEX(data)='00FF' AND LENGTH(made)=19 AND extra IS NULL AND size='tiny'")->rows);
            self::assertSame([
                [1, "a'b", 42], [2, "a'b", 42], [3, "a'b", 42], [4, "a'b", 42], [5, "a'b", 3], [6, 'xy', 42], [7, 'DEFAULT', 7],
                [8, "a'b", 8], [10, 'hi', 42], [11, "a'b", 42], [13, 'new', 42], [99, "a'b", 1],
            ], $db->query('SELECT id,label,n FROM d ORDER BY id')->rows);
            $db->query("CREATE TABLE e (id INT AUTO_INCREMENT PRIMARY KEY, s ENUM('A''b  ','blue') NOT NULL)");
            $db->query('INSERT INTO e VALUES (), ()');
            self::assertSame([["A'b"], ["A'b"]], $db->query('SELECT s FROM e')->rows);
            $db->query('UPDATE d SET n=DEFAULT, label=DEFAULT WHERE id=7');
            self::assertSame([["a'b", 42]], $db->query('SELECT label,n FROM d WHERE id=7')->rows);
        }
    }

    public function testDefaultRowsAreCheckedBeforeWriting(): void
    {
        foreach ([true, false] as $passthrough) {
            $db = self::engine(['passthrough' => $passthrough]);
            $db->query('CREATE TABLE d (id INT AUTO_INCREMENT PRIMARY KEY, label VARCHAR(10) NOT NULL, x INT NOT NULL)');
            foreach ([
                'INSERT INTO d (label) VALUES ()' => [1136, '21S01', 'row 1'],
                'INSERT INTO d VALUES (), (1,2,3)' => [1136, '21S01', 'row 2'],
                'INSERT INTO d VALUES (1,2,3), (), (1,2,3)' => [1136, '21S01', 'row 2'],
                'INSERT INTO d VALUES (1,2,3), (4,DEFAULT)' => [1136, '21S01', 'row 2'],
                'INSERT INTO d () VALUES ()' => [1364, 'HY000', 'label'],
                'INSERT INTO d VALUES (1,2,3), (4,5,DEFAULT)' => [1364, 'HY000', "Field 'x'"],
                'INSERT INTO d VALUES (1,2,3), (1,4,5), (DEFAULT,6,7)' => [1062, '23000', 'UNIQUE'],
            ] as $sql => [$errno, $state, $message]) {
                try {
                    $db->query($sql);
                    self::fail($sql);
                } catch (QueryException $e) {
                    self::assertSame([$errno, $state], [$e->errno, $e->sqlState], $sql);
                    self::assertStringContainsString($message, $e->getMessage(), $sql);
                }
                self::assertSame([[0]], $db->query('SELECT COUNT(*) FROM d')->rows);
            }
            $db->query('INSERT IGNORE INTO d () VALUES ()');
            $db->query('INSERT IGNORE INTO d (label) VALUES (DEFAULT)');
            $db->query("SET SESSION sql_mode=''");
            $db->query('INSERT INTO d VALUES ()');
            $db->query('INSERT INTO d VALUES (DEFAULT, DEFAULT, DEFAULT)');
            self::assertSame([[1, '', 0], [2, '', 0], [3, '', 0], [4, '', 0]], $db->query('SELECT * FROM d ORDER BY id')->rows);
        }
    }

    public function testReplaceCountsEachDeletedRowOnceAndKeepsTheGeneratedId(): void
    {
        foreach ([true, false] as $passthrough) {
            $db = self::engine(['passthrough' => $passthrough, 'found_rows' => $passthrough]);
            $db->query('CREATE TABLE r (id INT AUTO_INCREMENT PRIMARY KEY, code VARCHAR(10) UNIQUE, n INT)');
            $db->query("INSERT INTO r (code,n) VALUES ('a',1),('b',2)");
            self::assertSame(2, $db->query("REPLACE INTO r SET id=1, code='a', n=1")->affectedRows);
            self::assertSame(3, $db->query("REPLACE INTO r SELECT 1,'b',3")->affectedRows);
            $result = $db->query("REPLACE INTO r (code,n) VALUES ('b',3),('x',1),('x',2)");
            self::assertSame(5, $result->affectedRows);
            self::assertSame(3, $result->insertId);
            self::assertSame([[5, 3]], $db->query('SELECT ROW_COUNT(), LAST_INSERT_ID()')->rows);
            self::assertSame([[3, 'b', 3], [5, 'x', 2]], $db->query('SELECT * FROM r ORDER BY id')->rows);
            self::assertSame(1, $db->query("REPLACE INTO r (code,n) VALUES ('y',3)")->affectedRows);
        }
    }

    public function testDirectReplaceCountsConflictsOnceEvenAfterARetry(): void
    {
        foreach ([true, false] as $passthrough) {
            $db = self::engine(['passthrough' => $passthrough]);
            $db->query('CREATE TABLE r (id INT AUTO_INCREMENT PRIMARY KEY, code VARCHAR(3) UNIQUE)');
            $db->query("INSERT INTO r (code) VALUES ('a'), ('b')");
            $db->query('START TRANSACTION');
            $before = $db->stats()['direct'];
            $result = $db->query("REPLACE INTO r (id, code) VALUES (1,'b')");
            self::assertSame([3, 1], [$result->affectedRows, $result->insertId]);
            self::assertSame($before + (int) $passthrough, $db->stats()['direct']);
            self::assertSame([[3, 1]], $db->query('SELECT ROW_COUNT(), LAST_INSERT_ID()')->rows);
            $result = $db->query("REPLACE INTO r (id, code) VALUES (1,'b'), (3,'abc  ')");
            self::assertSame(3, $result->affectedRows);
            self::assertSame([[1, 'b'], [3, 'abc']], $db->query('SELECT * FROM r ORDER BY id')->rows);
            $db->query('ROLLBACK');
            self::assertSame([[1, 'a'], [2, 'b']], $db->query('SELECT * FROM r ORDER BY id')->rows);
        }
    }

    public function testReplaceRestoresTheConnectionAfterAnErrorInsideATransaction(): void
    {
        foreach ([0, 1] as $recursive) {
            $db = self::engine();
            $pdo = $db->pdo();
            $pdo->exec("PRAGMA recursive_triggers = $recursive");
            $db->query('CREATE TABLE r (id INT PRIMARY KEY, n INT)');
            $db->query('CREATE TEMPORARY TABLE r (id INT PRIMARY KEY, n INT CHECK(n>0))');
            $db->query('START TRANSACTION');
            $db->query('INSERT INTO r VALUES (1,1)');
            try {
                $db->query('REPLACE INTO r VALUES (1,2),(2,-1)');
                self::fail('The second row violates the check.');
            } catch (QueryException $e) {
                self::assertSame(3819, $e->errno);
            }
            self::assertSame($recursive, $pdo->query('PRAGMA recursive_triggers')->fetchColumn());
            self::assertSame(0, $pdo->query("SELECT COUNT(*) FROM sqlite_temp_master WHERE type = 'trigger'")->fetchColumn());
            self::assertSame([[1, 1]], $db->query('SELECT * FROM r')->rows);
            self::assertSame(2, $db->query('REPLACE INTO r VALUES (1,2)')->affectedRows);
            self::assertSame($recursive, $pdo->query('PRAGMA recursive_triggers')->fetchColumn());
            self::assertSame(0, $pdo->query("SELECT COUNT(*) FROM sqlite_temp_master WHERE type = 'trigger'")->fetchColumn());
            $db->query('ROLLBACK');
            self::assertSame([], $db->query('SELECT * FROM r')->rows);
        }
    }

    public function testTheReplaceCounterRunsForEachRowAndResetsBetweenStatements(): void
    {
        $db = self::engine();
        $pdo = $db->pdo();
        self::assertSame([1, 2], $pdo->query('SELECT mysql_replaced_row() FROM (SELECT 1 UNION ALL SELECT 2)')->fetchAll(\PDO::FETCH_COLUMN));
        $db->query('CREATE TABLE r (id INT PRIMARY KEY)');
        self::assertSame(1, $db->query('REPLACE INTO r VALUES (1)')->affectedRows);
        $pdo->setAttribute(\PDO::ATTR_STRINGIFY_FETCHES, true);
        $pdo->exec('CREATE TRIGGER audit AFTER DELETE ON r BEGIN SELECT 1; END');
        self::assertSame(2, $db->query('REPLACE INTO r VALUES (1)')->affectedRows);
    }

    public function testReplaceLeavesNativeTriggersAlone(): void
    {
        foreach (['main', 'temp'] as $schema) {
            $db = self::engine();
            $db->query('CREATE TABLE `two keys` (id INT PRIMARY KEY, n INT UNIQUE)');
            $db->query('INSERT INTO `two keys` VALUES (1,1),(2,2)');
            $pdo = $db->pdo();
            $pdo->exec('CREATE TABLE audit (id INT)');
            $pdo->exec("CREATE TRIGGER $schema.mysql_replaced AFTER DELETE ON `two keys` BEGIN INSERT INTO audit VALUES (OLD.id); END");
            $pdo->exec('PRAGMA recursive_triggers = OFF');
            self::assertSame(3, $db->query('REPLACE INTO `two keys` VALUES (1,2)')->affectedRows);
            self::assertSame([], $pdo->query('SELECT * FROM audit')->fetchAll());
            $pdo->exec('PRAGMA recursive_triggers = ON');
            self::assertSame(2, $db->query('REPLACE INTO `two keys` VALUES (1,2)')->affectedRows);
            self::assertSame([[1]], $pdo->query('SELECT * FROM audit')->fetchAll(\PDO::FETCH_NUM));
            // An extra row inserted by a native trigger cannot make the number of deletions negative.
            $pdo->exec('CREATE TRIGGER extra AFTER INSERT ON `two keys` WHEN NEW.id = 3 BEGIN INSERT INTO `two keys` VALUES (4,4); END');
            self::assertSame(1, $db->query('REPLACE INTO `two keys` VALUES (3,3)')->affectedRows);
            self::assertSame(3, $pdo->query('SELECT COUNT(*) FROM `two keys`')->fetchColumn());
        }
    }

    public function testInsertSelectOnlyEvaluatesTheSourceWhenWriting(): void
    {
        foreach ([true, false] as $passthrough) {
            $db = self::engine(['passthrough' => $passthrough]);
            $db->query('CREATE TABLE src (id INT PRIMARY KEY)');
            $db->query('INSERT INTO src VALUES (1), (2), (3)');
            $db->query('CREATE TABLE dst (id INT PRIMARY KEY, n INT)');
            self::assertSame(3, $db->query("INSERT INTO dst SELECT id, GET_LOCK('once', 0) AS n FROM src")->affectedRows);
            self::assertSame([[3, 3]], $db->query('SELECT ROW_COUNT(), RELEASE_ALL_LOCKS()')->rows);
            self::assertSame(2, $db->query("REPLACE INTO dst SELECT 1, SUM(GET_LOCK('sum', 0)) FROM src")->affectedRows);
            self::assertSame([[3]], $db->query('SELECT RELEASE_ALL_LOCKS()')->rows);
            self::assertSame([[1, 3], [2, 1], [3, 1]], $db->query('SELECT * FROM dst ORDER BY id')->rows);
            self::assertSame(0, $db->query("INSERT INTO dst SELECT id, GET_LOCK('empty', 0) FROM src WHERE 0")->affectedRows);
            try {
                $db->query("INSERT INTO dst (id) SELECT id, GET_LOCK('mismatch', 0) FROM src");
                self::fail('Too many columns in the source.');
            } catch (QueryException $e) {
                self::assertSame(1136, $e->errno);
            }
            self::assertSame([[0]], $db->query('SELECT RELEASE_ALL_LOCKS()')->rows);
        }
    }

    public function testInsertSelectMapsRepeatedNamesByPosition(): void
    {
        foreach ([true, false] as $passthrough) {
            $db = self::engine(['passthrough' => $passthrough]);
            $db->query('CREATE TABLE dst (id INT PRIMARY KEY, b INT, c INT, d INT, e INT, f BLOB)');
            $db->query("INSERT INTO dst SELECT 1 AS x, GET_LOCK('once', 0) AS x, 3 AS x, 4 AS x, 5 AS x, X'00FF' AS x");
            self::assertSame([[1]], $db->query('SELECT RELEASE_ALL_LOCKS()')->rows);
            self::assertSame([[1, 1, 3, 4, 5, '00FF']], $db->query('SELECT id, b, c, d, e, HEX(f) FROM dst')->rows);
            $result = $db->query('REPLACE INTO dst (b, c, d, e, f, id) WITH s AS (SELECT 2 AS n UNION ALL SELECT 1) '
                . "SELECT 10 AS x, 20 AS x, 30 AS x, 40 AS x, X'0123' AS x, n AS x FROM s ORDER BY n LIMIT 1");
            self::assertSame(2, $result->affectedRows);
            $db->query("INSERT INTO dst SELECT 1 AS `a:2`, 2, 2, 2, 2, X'FF' ON DUPLICATE KEY UPDATE b=VALUES(b)");
            self::assertSame([[1, 2, 20, 30, 40, '0123']], $db->query('SELECT id, b, c, d, e, HEX(f) FROM dst')->rows);
        }
    }

    public function testTheInsertIdIsReportedForInsertsAndReplacesOnly(): void
    {
        foreach ([true, false] as $passthrough) {
            $engine = self::withUsers(['passthrough' => $passthrough]);

            self::assertSame(1, $engine->query("INSERT INTO mdl_user (name, age) VALUES ('five', 5)")->insertId);
            self::assertSame(0, $engine->query("UPDATE mdl_user SET age = 6 WHERE name = 'five'")->insertId);
            self::assertSame(0, $engine->query("UPDATE mdl_user SET age = 7 WHERE name = 'five' LIMIT 1")->insertId);
            self::assertSame(0, $engine->query("DELETE FROM mdl_user WHERE name = 'nobody'")->insertId);
            self::assertSame(9, $engine->query("REPLACE INTO mdl_user (id, name, age) VALUES (9, 'nine', 9)")->insertId);
            self::assertSame([[7]], $engine->query("SELECT age FROM mdl_user WHERE name = 'five'")->rows);
        }
    }

    public function testTheTranslatorIsThereWithoutAnOption(): void
    {
        $engine = Engine::open(':memory:');
        $engine->query('CREATE TABLE t (id INT AUTO_INCREMENT PRIMARY KEY)');

        self::assertSame(1, $engine->stats()['translated']);
    }

    public function testAnotherCopyOfTheTranslatorIsRefused(): void
    {
        $refused = static function (callable $use): void {
            try {
                $use();
                self::fail('It was accepted.');
            } catch (\LogicException $e) {
                self::assertSame('Another copy of the translator is loaded: ' . realpath(MYSQL_SHIM_TRANSLATOR), $e->getMessage());
            }
        };
        // The one of the tests is loaded, and this one would do nothing without a word.
        $copy = sys_get_temp_dir() . '/shim-translator-' . bin2hex(random_bytes(4)) . '.php';
        copy(MYSQL_SHIM_TRANSLATOR, $copy);
        try {
            $refused(static fn (): Engine => Engine::open(':memory:', ['translator' => $copy]));

            // Another name for the same file is not a copy, until it is.
            unlink($copy);
            symlink((string) realpath(MYSQL_SHIM_TRANSLATOR), $copy);
            clearstatcache(true);
            $engine = Engine::open(':memory:', ['translator' => $copy]);
            unlink($copy);
            copy(MYSQL_SHIM_TRANSLATOR, $copy);
            clearstatcache(true);
            $refused(static fn () => $engine->query('CREATE TABLE t (id INT)'));
        } finally {
            unlink($copy);
        }
    }

    public function testOpenRejectsATranslatorPathThatIsNotAFile(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Engine::open(':memory:', ['translator' => __DIR__]);
    }

    public function testSessionUpsertsOnAnExistingDatabase(): void
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'sessions');
        try {
            $first = Engine::open($path);
            $first->query('CREATE TABLE sessions (uid VARCHAR(4) PRIMARY KEY, payload LONGBLOB NOT NULL, modified INT, label VARCHAR(8))');
            $first->query('CREATE TABLE items_with_ids (id INT AUTO_INCREMENT PRIMARY KEY, label VARCHAR(12))');
            unset($first);
            $sql = "INSERT INTO sessions (uid, Modified, payload, label) VALUES ('ab', 1700000000, 'a''b\\\\c', 'A')
                ON DUPLICATE KEY UPDATE label = 'A', modified = 1700000000, payload = 'a''b\\\\c';";
            foreach ([false, true] as $found) {
                $db = Engine::open($path, ['found_rows' => $found]);
                $db->query('DELETE FROM sessions');
                $new = $db->query($sql);
                self::assertSame([1, 0], [$new->affectedRows, $new->insertId]);
                self::assertSame((int) $found, $db->query($sql)->affectedRows);
                $changed = $db->query("INSERT INTO sessions (uid, payload, modified, label) VALUES ('ab','ignored',10,'x')
                    ON DUPLICATE KEY UPDATE label='a',modified=-10,payload='OTHER'");
                self::assertSame([2, 0], [$changed->affectedRows, $changed->insertId]);
                self::assertSame([['ab', 'OTHER', -10, 'a']], $db->query('SELECT uid, payload, modified, label FROM sessions')->rows);
                self::assertSame(['direct' => 5, 'translated' => 0, 'canned' => 0], $db->stats());
                self::assertNull((fn () => $this->translator)->call($db));
                try {
                    $db->query(str_replace("label = 'A'", "label = 'much too long'", $sql));
                    self::fail('An update that exceeds the limit must fail.');
                } catch (QueryException $error) {
                    self::assertSame([1406, '22001'], [$error->errno, $error->sqlState]);
                }
                self::assertSame([['OTHER', -10, 'a']], $db->query('SELECT payload, modified, label FROM sessions')->rows);
            }
            foreach ([['passthrough' => false], ['sql_mode' => ''], ['mysql_collations' => true]] as $options) {
                $db = Engine::open($path, $options);
                $db->query($sql);
                self::assertSame(1, $db->stats()['translated']);
            }
            $db = Engine::open($path);
            $db->query("INSERT INTO items_with_ids (id,label) VALUES (0,'x') ON DUPLICATE KEY UPDATE label='y'");
            self::assertSame(1, $db->stats()['translated']);
            self::assertSame([[1]], $db->query('SELECT LAST_INSERT_ID()')->rows);
        } finally {
            unlink($path);
        }
    }

    public function testForeignKeysAreEnforcedBeforeTheTranslatorStarts(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'shim');
        try {
            $first = Engine::open($file, ['translator' => MYSQL_SHIM_TRANSLATOR]);
            $first->query('CREATE TABLE parent (id INT NOT NULL, PRIMARY KEY (id))');
            $first->query('CREATE TABLE child (id INT NOT NULL, parent_id INT, PRIMARY KEY (id),'
                . ' CONSTRAINT fk FOREIGN KEY (parent_id) REFERENCES parent (id) ON DELETE CASCADE)');
            $first->query('INSERT INTO parent (id) VALUES (1)');
            $first->query('INSERT INTO child (id, parent_id) VALUES (10, 1)');
            unset($first);

            $second = Engine::open($file, ['translator' => MYSQL_SHIM_TRANSLATOR]);
            $second->query('DELETE FROM parent WHERE id = 1');

            self::assertSame(['direct' => 1, 'translated' => 0, 'canned' => 0], $second->stats());
            self::assertSame([[0]], $second->query('SELECT COUNT(*) FROM child')->rows);
        } finally {
            unlink($file);
        }
    }

    public function testAColumnWithABinaryCollationIsCaseSensitive(): void
    {
        foreach ([true, false] as $passthrough) {
            $engine = self::engine(['passthrough' => $passthrough]);
            $engine->query('CREATE TABLE property (id INT AUTO_INCREMENT NOT NULL, vocabulary_id INT NOT NULL,'
                . ' local_name VARCHAR(190) NOT NULL COLLATE `utf8mb4_bin`, label VARCHAR(255) NOT NULL,'
                . ' UNIQUE INDEX uniq_name (vocabulary_id, local_name), UNIQUE INDEX uniq_label (label), PRIMARY KEY(id))'
                . ' DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');

            $engine->query("INSERT INTO property (vocabulary_id, local_name, label) VALUES (4, 'givenName', 'Given name')");
            $engine->query("INSERT INTO property (vocabulary_id, local_name, label) VALUES (4, 'givenname', 'Given name 2')");

            self::assertSame([[1]], $engine->query("SELECT id FROM property WHERE local_name = 'givenName'")->rows);
            self::assertSame([[1], [2]], $engine->query("SELECT id FROM property WHERE label LIKE 'GIVEN%' ORDER BY id")->rows);
            self::assertSame([[1]], $engine->query("SELECT id FROM property WHERE label = 'GIVEN NAME'")->rows);
            try {
                $engine->query("INSERT INTO property (vocabulary_id, local_name, label) VALUES (5, 'other', 'GIVEN NAME')");
                self::fail('The other columns stay case-insensitive.');
            } catch (QueryException $e) {
                self::assertSame(1062, $e->errno);
            }
        }
    }

    /** @return iterable<string, array{string, int}> */
    public static function constraintProvider(): iterable
    {
        yield 'unique' => ["INSERT INTO mdl_user (name) VALUES ('ana')", 1062];
        yield 'primary key' => ["INSERT INTO mdl_user (id, name) VALUES (1, 'x')", 1062];
        yield 'not null' => ['INSERT INTO mdl_user (name) VALUES (NULL)', 1048];
        yield 'foreign key' => ['INSERT INTO child (id, parent_id) VALUES (1, 99)', 1452];
    }

    #[DataProvider('constraintProvider')]
    public function testBrokenConstraintsCarryTheMysqlErrorNumber(string $statement, int $errno): void
    {
        $engine = self::withUsers();
        $engine->query('CREATE TABLE child (id INT NOT NULL, parent_id BIGINT, PRIMARY KEY (id),'
            . ' CONSTRAINT fk FOREIGN KEY (parent_id) REFERENCES mdl_user (id))');
        $engine->query("INSERT INTO mdl_user (name) VALUES ('ana')");

        try {
            $engine->query($statement);
            self::fail('The constraint must be enforced.');
        } catch (QueryException $e) {
            self::assertSame($errno, $e->errno);
            self::assertSame('23000', $e->sqlState);
        }
    }

    public function testTheEmulatedMysqlVersionCanBeChosen(): void
    {
        self::assertStringStartsWith('8.0.38-', self::engine()->query('SELECT VERSION()')->rows[0][0]);
        self::assertStringStartsWith('8.4.3-', self::engine(['mysql_version' => 80403])->query('SELECT VERSION()')->rows[0][0]);
    }

    public function testTheDatabaseNameCanBeChosen(): void
    {
        self::assertSame([['moodle']], self::engine()->query('SELECT DATABASE()')->rows);
        self::assertSame([['omeka']], self::engine(['database' => 'omeka'])->query('SELECT DATABASE()')->rows);
    }

    public function testPragmasAreAppliedAndTheJournalModeIsKept(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'shim');
        try {
            $engine = Engine::open($file, ['translator' => MYSQL_SHIM_TRANSLATOR, 'pragmas' => ['journal_mode=MEMORY', 'cache_size=-123']]);
            $engine->query('CREATE TABLE t (id INT)');

            self::assertSame('memory', $engine->pdo()->query('PRAGMA journal_mode')->fetchColumn());
            self::assertSame(-123, $engine->pdo()->query('PRAGMA cache_size')->fetchColumn());
            self::assertSame(\PDO::ERRMODE_EXCEPTION, $engine->pdo()->getAttribute(\PDO::ATTR_ERRMODE));
        } finally {
            unlink($file);
        }
    }

    public function testSelectReturnsColumnsAndRows(): void
    {
        $engine = self::withUsers();
        $engine->query("INSERT INTO mdl_user (name, age) VALUES ('ana', 30)");
        $engine->query("INSERT INTO mdl_user (name, age) VALUES ('luis', 41)");

        $result = $engine->query('SELECT id, name, age FROM mdl_user ORDER BY id');

        self::assertTrue($result->hasRows);
        self::assertSame(['id', 'name', 'age'], $result->columns);
        self::assertSame([[1, 'ana', 30], [2, 'luis', 41]], $result->rows);
        self::assertSame(0, $result->affectedRows);
        self::assertSame(0, $result->insertId);
    }

    public function testEmptySelectStillReportsItsColumns(): void
    {
        $result = self::withUsers()->query('SELECT id, name AS n FROM mdl_user');

        self::assertTrue($result->hasRows);
        self::assertSame(['id', 'n'], $result->columns);
        self::assertSame([], $result->rows);
    }

    public function testWritesReportAffectedRowsAndInsertId(): void
    {
        $engine = self::withUsers();

        $first = $engine->query("INSERT INTO mdl_user (name) VALUES ('ana')");
        $second = $engine->query("INSERT INTO mdl_user (name) VALUES ('luis'), ('eva')");
        $update = $engine->query('UPDATE mdl_user SET age = 5 WHERE id > 1');
        $delete = $engine->query('DELETE FROM mdl_user WHERE id = 1');

        self::assertFalse($first->hasRows);
        self::assertSame([], $first->columns);
        self::assertSame([1, 1], [$first->affectedRows, $first->insertId]);
        self::assertSame([2, 2], [$second->affectedRows, $second->insertId]);
        self::assertSame([2, 0], [$update->affectedRows, $update->insertId]);
        self::assertSame([1, 0], [$delete->affectedRows, $delete->insertId]);
        self::assertSame(['direct' => 4, 'translated' => 1, 'canned' => 0], $engine->stats());
    }

    public function testReadsDoNotLoadTheTranslator(): void
    {
        $pdo = self::withUsers()->pdo();
        $created = 0;
        $engine = new Engine($pdo, function (\PDO $pdo) use (&$created): \WP_MySQL_On_SQLite {
            ++$created;

            return new \WP_MySQL_On_SQLite('mysql-on-sqlite:path=:memory:;dbname=moodle', null, null, ['sqlite_pdo' => $pdo]);
        });

        $engine->query('SELECT COUNT(*) FROM mdl_user');
        $engine->query('DELETE FROM mdl_user WHERE id = 99');
        // It asks for the type of the column.
        $engine->query("SELECT id FROM mdl_user WHERE name <> 'x' AND name > 5 AND id > 0");
        self::assertSame(0, $created);

        $engine->query("INSERT INTO mdl_user (name) VALUES ('ana')");
        $engine->query("INSERT INTO mdl_user (name) VALUES ('luis')");
        $engine->query('SHOW TABLES');
        self::assertSame(1, $created);
        self::assertSame(['direct' => 5, 'translated' => 1, 'canned' => 0], $engine->stats());
    }

    public function testSchemaChangesAreLoadedOnlyForTableOperations(): void
    {
        $db = self::engine();
        $ready = (fn (): bool => isset($this->changes))->bindTo($db, Engine::class);
        self::assertFalse($ready());
        $db->query('SELECT 1');
        $db->query('SHOW TABLES');
        self::assertFalse($ready());
        $db->query('CREATE TABLE t (id INT PRIMARY KEY)');
        self::assertTrue($ready());
        $db->query('ALTER TABLE t ADD name VARCHAR(9)');
        $db->query("INSERT INTO t (id, name) VALUES (1, 'Éva')");
        self::assertSame([[1, 'Éva']], $db->query('SELECT * FROM t')->rows);
    }

    public function testTheSqlModeCountsBeforeTheTranslatorIsLoaded(): void
    {
        $first = self::engine();
        $first->query('CREATE TABLE z (id INT, made DATETIME)');
        $first->query("INSERT INTO z VALUES (1, '2023-12-31 00:00:00'), (2, '2024-01-05 00:00:00')");
        foreach (['' => [[2]], 'STRICT_ALL_TABLES' => [[2]], 'STRICT_TRANS_TABLES,NO_ZERO_IN_DATE' => [[1], [2]]] as $mode => $rows) {
            $engine = new Engine($first->pdo(), static fn (\PDO $pdo): \WP_MySQL_On_SQLite => new \WP_MySQL_On_SQLite('mysql-on-sqlite:path=:memory:;dbname=moodle', null, null, ['sqlite_pdo' => $pdo]), ['sql_mode' => $mode]);
            self::assertSame($rows, $engine->query('SELECT id FROM z WHERE made >= 20240100 ORDER BY id')->rows, $mode);
            $engine->query('SHOW TABLES');
            self::assertSame($rows, $engine->query('SELECT id FROM z WHERE made >= 20240100 ORDER BY id')->rows, $mode);
        }
    }

    public function testStatementsSqliteCannotRunFallBackToTheTranslator(): void
    {
        $engine = self::withUsers();
        $engine->query("INSERT INTO mdl_user (name) VALUES ('ana')");

        $ignored = $engine->query("INSERT IGNORE INTO mdl_user (name) VALUES ('ana')");
        $concat = $engine->query("SELECT CONCAT_WS('-', name, id) AS label FROM mdl_user");

        self::assertSame(0, $ignored->affectedRows);
        self::assertSame([['ana-1']], $concat->rows);
        self::assertSame(['direct' => 1, 'translated' => 3, 'canned' => 0], $engine->stats());
    }

    /** SQLite gets another text than the one that gives its name to a column without an alias. */
    public function testAColumnWithoutAnAliasIsCalledAsItIsWritten(): void
    {
        $engine = Engine::open(':memory:', ['translator' => MYSQL_SHIM_TRANSLATOR]);
        $engine->query('CREATE TABLE t (a VARCHAR(9))');
        $engine->query("INSERT INTO t VALUES ('Q')");
        $before = $engine->stats()['direct'];
        foreach (['CONCAT(a, \'x\')' => 'Qx', "CONCAT(a,\n 'it''s')" => "Qit's", 'LOWER(a)' => 'q'] as $item => $value) {
            $result = $engine->query("SELECT $item FROM t");
            self::assertSame([[$item], [[$value]]], [$result->columns, $result->rows]);
        }
        self::assertSame($before + 3, $engine->stats()['direct']);
        // A string in double quotes that gives no name.
        $engine->query('ALTER TABLE t ADD other INT');
        self::assertSame([['a', 'other'], [['Q', null]]], [($result = $engine->query('SELECT * FROM t WHERE a = "Q"'))->columns, $result->rows]);
        self::assertSame([['LOWER(a)', 'a'], [['q', 'Q']]], [($result = $engine->query('SELECT LOWER(a), a FROM t WHERE a = "Q"'))->columns, $result->rows]);
        self::assertSame([["it's", 'a'], [["it's", 'Q']]], [($result = $engine->query('SELECT "it\'s", a FROM t'))->columns, $result->rows]);
        self::assertSame([['', 'a'], [['q', 'Q']]], [($result = $engine->query('SELECT LOWER("Q") AS `` , a FROM t'))->columns, $result->rows]);
        $before += 4;
        self::assertSame($before + 3, $engine->stats()['direct']);
        foreach (['LOWER("Q")' => 'q', 'CONCAT(a, "x")' => 'Qx', 'UPPER(a /* c */)' => 'Q'] as $item => $value) {
            $result = $engine->query("SELECT a, $item FROM t");
            self::assertSame([['a', $item], [['Q', $value]]], [$result->columns, $result->rows]);
        }
        self::assertSame($before + 3, $engine->stats()['direct']);
    }

    /** In PHP-WASM the regular expressions have no JIT, and a limit that a long text could reach. */
    public function testALongTextWithoutTheJit(): void
    {
        $code = 'require $argv[1]; $e = MysqlSqliteBridge\Engine::open(":memory:", ["translator" => $argv[2]]); $e->query("CREATE TABLE t (id INT, b LONGTEXT)");'
            . '$long = str_repeat("a", 3000000); $e->query("INSERT INTO t (id, b) VALUES (1, \'$long\')"); $e->query("UPDATE t SET b = CONCAT(\'$long\', \'z\')");'
            . 'echo json_encode([$e->query("SELECT LENGTH(b), CONCAT(id, \':\') FROM t")->rows, $e->stats()["direct"]]);';
        exec(implode(' ', array_map(escapeshellarg(...), [PHP_BINARY, '-d', 'pcre.jit=0', '-r', $code, __DIR__ . '/../autoload.php', MYSQL_SHIM_TRANSLATOR])), $output);
        self::assertSame('[[[3000001,"1:"]],2]', implode("\n", $output));
    }

    public function testSqliteErrorsOnTheDirectPathAreReportedByTheTranslator(): void
    {
        $engine = self::withUsers();
        $engine->query("INSERT INTO mdl_user (name) VALUES ('ana')");

        try {
            $engine->query("INSERT INTO mdl_user (name) VALUES ('ana')");
            self::fail('A duplicate key must be rejected.');
        } catch (QueryException $e) {
            self::assertSame('23000', $e->sqlState);
            self::assertStringContainsString('UNIQUE constraint failed', $e->getMessage());
        }

        self::assertSame([[1]], $engine->query('SELECT COUNT(*) FROM mdl_user')->rows);
    }

    /**
     * SQLite undoes the whole transaction when the disk is full. The statement must not run again outside it.
     */
    #[DataProvider('bothPaths')]
    public function testAStatementIsNotRepeatedWhenItsTransactionIsLost(bool $passthrough): void
    {
        $engine = self::engine(['passthrough' => $passthrough]);
        $engine->query('CREATE TABLE a (id INT PRIMARY KEY, n INT, body LONGTEXT)');
        $engine->query('INSERT INTO a (id, n) VALUES (1, 1)');
        $engine->query('START TRANSACTION');
        $engine->query('UPDATE a SET n = 2 WHERE id = 1');
        $body = str_repeat('x', 60000);
        $engine->pdo()->exec('PRAGMA max_page_count = ' . ($engine->pdo()->query('PRAGMA page_count')->fetchColumn() + 20));
        $engine->query("INSERT INTO a (id, n, body) VALUES (2, 2, '$body')");

        try {
            // It fits once the row before it is gone.
            $engine->query("INSERT INTO a (id, n, body) VALUES (3, 3, '$body')");
            self::fail('The disk is full.');
        } catch (QueryException $e) {
            self::assertSame([1114, 'HY000'], [$e->errno, $e->sqlState]);
        }
        $engine->query('ROLLBACK');

        self::assertFalse($engine->inTransaction());
        self::assertSame([[1, 1]], $engine->query('SELECT id, n FROM a')->rows);
    }

    public function testAnErrorOfTheStatementKeepsTheTransaction(): void
    {
        $engine = self::withUsers();
        $engine->query('START TRANSACTION');
        $engine->query("INSERT INTO mdl_user (name) VALUES ('a')");
        foreach (["INSERT INTO mdl_user (name) VALUES ('a')", 'INSERT INTO mdl_user (name) VALUES (NULL)', 'SELECT nothing FROM mdl_user'] as $sql) {
            try {
                $engine->query($sql);
                self::fail($sql);
            } catch (QueryException) {
                self::assertTrue($engine->inTransaction(), $sql);
            }
        }
        $engine->query('COMMIT');

        self::assertSame([['a']], $engine->query('SELECT name FROM mdl_user')->rows);
    }

    /** @return iterable<string, array{bool}> */
    public static function bothPaths(): iterable
    {
        yield 'direct' => [true];
        yield 'translated' => [false];
    }

    /** Whatever part of the library meets it: the adapters only know this exception. */
    public function testADatabaseThatAnotherConnectionLocksIsAMysqlError(): void
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'shim');
        try {
            Engine::open($path, ['translator' => MYSQL_SHIM_TRANSLATOR])->query('CREATE TABLE a (id INT PRIMARY KEY)');
            $engine = Engine::open($path, ['translator' => MYSQL_SHIM_TRANSLATOR, 'pragmas' => ['busy_timeout = 1']]);
            $other = new \PDO('sqlite:' . $path);
            foreach (['before the translator is loaded', 'after it'] as $when) {
                $other->exec('BEGIN EXCLUSIVE');
                foreach (['INSERT INTO a (id) VALUES (1)', 'SELECT * FROM a', 'SHOW TABLES', 'DROP TABLE a', 'START TRANSACTION',
                    'INSERT INTO a (id) VALUES (1) ON DUPLICATE KEY UPDATE id = 2'] as $sql) {
                    try {
                        $engine->query($sql);
                        self::fail($sql);
                    } catch (QueryException $e) {
                        self::assertSame([1205, 'HY000'], [$e->errno, $e->sqlState], $sql . ' ' . $when);
                    }
                }
                $other->exec('ROLLBACK');
                self::assertSame([['a']], $engine->query('SHOW TABLES')->rows);
            }
            self::assertSame(1, $engine->pdo()->query('PRAGMA busy_timeout')->fetchColumn());
        } finally {
            unlink($path);
        }
    }

    public function testADatabaseThatCannotBeWrittenIsAMysqlError(): void
    {
        $engine = self::withUsers();
        $engine->pdo()->exec('PRAGMA query_only = 1');
        foreach (["INSERT INTO mdl_user (name) VALUES ('a')", 'DELETE FROM mdl_user', 'CREATE TABLE b (id INT)'] as $sql) {
            try {
                $engine->query($sql);
                self::fail($sql);
            } catch (QueryException $e) {
                self::assertSame([1290, 'HY000'], [$e->errno, $e->sqlState], $sql);
            }
        }
    }

    public function testShowDistinguishesAMissingTableFromAnEmptyIndexList(): void
    {
        foreach ([true, false] as $passthrough) {
            $db = self::engine(['passthrough' => $passthrough, 'database' => 'app']);
            foreach (['SHOW CREATE TABLE `lost`', 'SHOW INDEX FROM app.lost', 'SHOW INDEXES IN lost', "SHOW KEYS FROM lost WHERE Key_name = 'k'"] as $sql) {
                try {
                    $db->query($sql);
                    self::fail($sql);
                } catch (QueryException $e) {
                    self::assertSame([1146, '42S02', "Table 'app.lost' doesn't exist"], [$e->errno, $e->sqlState, $e->getMessage()]);
                }
            }
            $db->query('CREATE TABLE lost (id INT)');
            self::assertSame([], $db->query('SHOW INDEX FROM app.lost')->rows);
            $db->query('CREATE TEMPORARY TABLE temp_keys (id INT PRIMARY KEY)');
            self::assertSame([], $db->query("SHOW KEYS FROM temp_keys WHERE Key_name = 'k'")->rows);
            self::assertSame('PRIMARY', $db->query('SHOW INDEX FROM temp_keys')->rows[0][2]);
            self::assertSame([], $db->query('SHOW INDEX FROM information_schema.tables')->rows);
        }
    }

    public function testOnlyTextPrefixesAreWrittenInShowCreateTable(): void
    {
        foreach ([true, false] as $passthrough) {
            $db = self::engine(['passthrough' => $passthrough]);
            $db->query('CREATE TABLE geo (g GEOMETRY NOT NULL, label VARCHAR(100), KEY names (label(5)), SPATIAL KEY places (g))');
            $ddl = $db->query('SHOW CREATE TABLE geo')->rows[0][1];
            self::assertStringContainsString("KEY `names` (`label`(5)),\n  SPATIAL KEY `places` (`g`)", $ddl);
            self::assertSame(32, $db->query("SHOW INDEX FROM geo WHERE Key_name = 'places'")->rows[0][7]);
            $db->query('DROP TABLE geo');
            $db->query($ddl);
            self::assertSame($ddl, $db->query('SHOW CREATE TABLE geo')->rows[0][1]);
        }
    }

    public function testMissingTableIsAMysqlError(): void
    {
        try {
            self::engine()->query('SELECT * FROM nope');
            self::fail('A missing table must be rejected.');
        } catch (QueryException $e) {
            self::assertSame('42S02', $e->sqlState);
            self::assertSame(1146, $e->errno);
            self::assertSame("Table 'nope' doesn't exist", $e->getMessage());
            self::assertInstanceOf(\PDOException::class, $e->getPrevious());
        }
    }

    public function testPassthroughCanBeDisabled(): void
    {
        $engine = self::withUsers(['passthrough' => false]);
        $engine->query("INSERT INTO mdl_user (name) VALUES ('ana')");
        $rows = $engine->query('SELECT name FROM mdl_user')->rows;

        self::assertSame([['ana']], $rows);
        self::assertSame(['direct' => 0, 'translated' => 3, 'canned' => 0], $engine->stats());
    }

    /** @return iterable<string, array{string}> */
    public static function specialColumnProvider(): iterable
    {
        yield 'datetime' => ['d DATETIME NULL'];
        yield 'date' => ['d DATE NULL'];
        yield 'timestamp' => ['d TIMESTAMP NULL'];
        yield 'blob' => ['d LONGBLOB'];
        yield 'bit' => ['d BIT(1)'];
    }

    #[DataProvider('specialColumnProvider')]
    public function testColumnsTheTranslatorCastsOnlyCountWhenTheyAreWritten(string $column): void
    {
        $engine = self::engine();
        $engine->query("CREATE TABLE t (id BIGINT NOT NULL auto_increment, n VARCHAR(10), $column, PRIMARY KEY (id))");

        $engine->query("INSERT INTO t (n) VALUES ('a')");
        $engine->query("UPDATE t SET n = 'b' WHERE id = 1");
        $engine->query('SELECT n FROM t');
        self::assertSame(['direct' => 3, 'translated' => 1, 'canned' => 0], $engine->stats());

        $engine->query('UPDATE t SET d = CONCAT(NULL) WHERE id = 1');
        self::assertSame(['direct' => 3, 'translated' => 2, 'canned' => 0], $engine->stats());
    }

    public function testAColumnThatChangesWithTheRowIsUpdatedByTheTranslator(): void
    {
        $engine = self::engine();
        $engine->query('CREATE TABLE t (n VARCHAR(10), e DATETIME DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP)');
        $engine->query("INSERT INTO t (n) VALUES ('a')");
        self::assertSame(1, $engine->stats()['direct']);

        $engine->query("UPDATE t SET n = 'b'");

        self::assertSame([[1]], $engine->query('SELECT COUNT(*) FROM t WHERE e IS NOT NULL')->rows);
    }

    /** @return iterable<string, array{string, bool}> The statement, and whether it runs directly. */
    public static function valuesOfSpecialColumns(): iterable
    {
        foreach ([
            "INSERT INTO t (n, d, dt) VALUES ('a', NULL, '2024-01-05 10:00:00'), ('it''s, (x)', '2024-02-29', null)" => true,
            "INSERT INTO t (n, d) VALUES ('a', '2024-1-5')" => true,
            "INSERT INTO t (n, d) VALUES ('a', '2024-02-30')" => false,
            "INSERT INTO t (n, d) VALUES ('a', '2024-01-05'), ('b', '2024-02-30')" => false,
            "INSERT INTO t (n, d) VALUES ('a', '0000-00-00')" => false,
            "INSERT INTO t (n, d) VALUES ('a', '')" => false,
            "INSERT INTO t (n, dt) VALUES ('a', '2024-01-05')" => true,
            "INSERT INTO t (n, dt) VALUES ('a', '1969-12-31 23:59:59')" => true,
            "INSERT INTO t (n, ts) VALUES ('a', '1970-01-01 00:00:01')" => true,
            "INSERT INTO t (n, ts) VALUES ('a', '2038-01-19 03:14:07')" => true,
            "INSERT INTO t (n, ts) VALUES ('a', '2038-01-19 03:14:08')" => false,
            "INSERT INTO t (n, ts) VALUES ('a', '1970-01-01 00:00:00')" => false,
            "INSERT INTO t (n, dt3) VALUES ('a', '2024-01-05 10:00:00')" => false,
            "INSERT INTO t (n, dt) VALUES ('a', DATE('2024-01-05'))" => false,
            "INSERT INTO t (n, dt) VALUES ('a')" => false,
            "INSERT INTO t (id, n) VALUES (50, 'x'), ('51', 'y'), (NULL, 'z');" => true,
            "REPLACE INTO t (id, n) VALUES (1, 'a'), (2, 'b')" => true,
            "REPLACE INTO t (n) VALUES ('a')" => true,
            "REPLACE INTO t (id, n) VALUES (0, 'a')" => false,
            "REPLACE INTO t (id, b) VALUES (1, 'bytes')" => false,
            "REPLACE INTO t (id, dt3) VALUES (1, '2026-03-01 10:11:12')" => false,
            "INSERT INTO t (id, n) VALUES (0, 'x')" => false,
            "INSERT INTO t (id, n) VALUES (60, 'x'), (0, 'x')" => false,
            "INSERT INTO t (id, n) VALUES (-5, 'x')" => false,
            "INSERT INTO t (id, n) VALUES (1.4, 'x')" => false,
            "INSERT INTO t (id, n) VALUES ('8.2', 'x')" => true,
            "INSERT INTO t (id, n) VALUES ('8\n', 'x')" => false,
            "INSERT INTO t (id, n) VALUES (9223372036854775808, 'x')" => false,
            "INSERT INTO t (n, b) VALUES ('a', NULL)" => true,
            "INSERT INTO t (n, b) VALUES ('a', 'x')" => false,
            "INSERT INTO t (n, y) VALUES ('a', 24)" => false,
            "INSERT INTO t (n, h) VALUES ('a', '10:00:00')" => false,
            "INSERT INTO t (e, s) VALUES ('B', 'x,y')" => true,
            "UPDATE t SET n = '? = (1, 2)', d = '2024-03-01' WHERE id = 1" => true,
            "UPDATE t SET n = 'x', d = '2024-3-1' WHERE n = 'one' AND (id = 1 OR id = 4)" => true,
            "UPDATE t SET `d` = '2024-01-01';" => true,
            "UPDATE t SET n = 'x', d = '2024-13-01'" => false,
            "UPDATE t SET n = 'x', n = n, d = 20240230 WHERE id = 1" => false,
            'UPDATE t SET d = dt WHERE id = 1' => false,
            'UPDATE t SET b = NULL, d = NULL WHERE id = 1' => true,
            "UPDATE t SET n = CONCAT(n, 'z'), d = '2024-01-01' WHERE id = 1" => false,
        ] as $sql => $isDirect) {
            yield $sql => [$sql, $isDirect];
        }
    }

    #[DataProvider('valuesOfSpecialColumns')]
    public function testValuesThatTheTranslatorWouldNotChangeAreWrittenDirectly(string $sql, bool $isDirect): void
    {
        $answers = [];
        foreach ([true, false] as $passthrough) {
            $engine = self::engine(['passthrough' => $passthrough]);
            $engine->query('CREATE TABLE t (id INT AUTO_INCREMENT PRIMARY KEY, n VARCHAR(20), d DATE, dt DATETIME DEFAULT \'2020-01-01 00:00:00\','
                . ' b BLOB, y YEAR, h TIME, e ENUM(\'a\', \'b\'), s SET(\'x\', \'y\'), ts TIMESTAMP NULL, dt3 DATETIME(3))');
            $engine->query("INSERT INTO t (n) VALUES ('one')");
            $before = $engine->stats()['direct'];
            try {
                $result = $engine->query($sql);
                $answer = [$result->affectedRows, $result->insertId];
            } catch (QueryException $e) {
                $answer = [$e->errno, $e->sqlState];
            }
            self::assertSame($passthrough && $isDirect && $answer[0] < 1000, $engine->stats()['direct'] > $before);
            $answers[] = [$answer, $engine->query('SELECT * FROM t ORDER BY id')->rows, $engine->query('SELECT LAST_INSERT_ID()')->rows];
        }

        self::assertSame($answers[1], $answers[0]);
    }

    public function testTheLastIdIsAnsweredAtOnce(): void
    {
        $engine = self::withUsers();
        $engine->query("INSERT INTO mdl_user (name) VALUES ('ana'), ('eva')");
        $engine->query("INSERT INTO mdl_user (name) VALUES ('luis')");
        foreach (['SELECT LAST_INSERT_ID()' => 'LAST_INSERT_ID()', 'select last_insert_id() AS `id`;' => 'id', 'SELECT LAST_INSERT_ID() id' => 'id'] as $sql => $name) {
            $result = $engine->query($sql);
            self::assertSame([[$name], [[3]]], [$result->columns, $result->rows]);
        }
        self::assertSame(['direct' => 2, 'translated' => 1, 'canned' => 3], $engine->stats());

        self::assertSame([[8]], $engine->query('SELECT LAST_INSERT_ID(8)')->rows);
        self::assertSame([[8]], $engine->query('SELECT LAST_INSERT_ID()')->rows);
    }

    /** @return iterable<string, array{string, string}> A question, and what changes its answer. */
    public static function descriptions(): iterable
    {
        yield 'a column is added' => ['SHOW COLUMNS FROM mdl_user', 'ALTER TABLE mdl_user ADD extra INT'];
        yield 'a column is renamed' => ['DESCRIBE mdl_user', 'ALTER TABLE mdl_user RENAME COLUMN note TO text'];
        yield 'an index' => ['SHOW INDEX FROM mdl_user', 'CREATE INDEX age ON mdl_user (age)'];
        yield 'a table is made' => ['SHOW TABLES', 'CREATE TABLE other (id INT)'];
        yield 'a table is dropped' => ["SHOW TABLES LIKE 'mdl_user'", 'DROP TABLE mdl_user'];
        yield 'a table is hidden' => ['SHOW COLUMNS FROM mdl_user', 'CREATE TEMPORARY TABLE mdl_user (only_one INT)'];
        yield 'information_schema' => [
            'SELECT COLUMN_NAME, UPPER(data_type) FROM information_schema.columns c WHERE table_schema = DATABASE() AND table_name IN (\'mdl_user\') ORDER BY 1',
            'ALTER TABLE mdl_user DROP COLUMN age',
        ];
        yield 'another database' => ['SHOW TABLES', 'USE information_schema'];
    }

    #[DataProvider('descriptions')]
    public function testWhatATableIsLikeIsRememberedUntilItChanges(string $question, string $change): void
    {
        $engine = self::withUsers();
        $answer = $engine->query($question);
        $translated = $engine->stats()['translated'];
        self::assertEquals($answer, $engine->query($question));
        $engine->query("INSERT INTO mdl_user (name) VALUES ('ana')");
        self::assertEquals($answer, $engine->query($question));
        self::assertSame([$translated, 2], [$engine->stats()['translated'], $engine->stats()['canned']]);

        $engine->query($change);

        self::assertNotEquals($answer->rows, $engine->query($question)->rows);
    }

    public function testShowTablesCanReadTheSavedSchemaBeforeLoadingTheTranslator(): void
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'shim');
        try {
            $reference = Engine::open($path, ['database' => 'My-books', 'passthrough' => false]);
            $reference->query('CREATE TABLE z (id INT)');
            $reference->query('CREATE TABLE a (id INT)');
            $db = Engine::open($path, ['database' => 'My-books', 'pragmas' => ['reverse_unordered_selects=ON']]);
            foreach (['SHOW TABLES;', ' show  full tables '] as $sql) {
                self::assertEquals($reference->query($sql), $db->query($sql));
                self::assertEquals($reference->query($sql), $db->query($sql));
            }
            $columns = "SELECT column_name FROM information_schema.columns WHERE table_name = 'z' AND table_schema = 'My-books' ORDER BY ordinal_position";
            self::assertSame([['id']], $db->query($columns)->rows);
            self::assertNull((fn () => $this->translator)->call($db));
            self::assertSame(['direct' => 3, 'translated' => 0, 'canned' => 2], $db->stats());
            $db->query('CREATE TEMPORARY TABLE local_table (id INT)');
            self::assertSame([['a'], ['z']], $db->query('SHOW TABLES')->rows);
            self::assertSame([[2]], $db->query('SELECT FOUND_ROWS()')->rows);
            self::assertSame([['z']], $db->query("SHOW TABLES LIKE 'z'")->rows);
            $db->query('DROP TABLE a');
            self::assertSame([['z', 'BASE TABLE']], $db->query('SHOW FULL TABLES')->rows);
        } finally {
            unlink($path);
        }
    }

    public function testOrderedColumnDescriptionsUseTheConfiguredDatabase(): void
    {
        $question = 'SELECT column_name, data_type, numeric_scale, column_default FROM information_schema.columns WHERE ';
        $order = ' ORDER BY ordinal_position;';
        $for = $question . "table_name = 'mdl_user' AND table_schema = 'Books'" . $order;
        $reference = self::withUsers(['database' => 'Books', 'passthrough' => false]);
        $expected = $reference->query($for);
        self::assertSame(['id', 'name', 'note', 'score', 'age'], array_column($expected->rows, 0));
        self::assertSame(0, $reference->stats()['direct']);

        $db = self::withUsers(['database' => 'Books']);
        self::assertEquals($expected, $db->query($for));
        self::assertEquals($expected, $db->query($for));
        self::assertEquals($expected, $db->query($question . "table_schema='Books' AND table_name='MDL_USER'" . $order));
        self::assertSame([2, 1], [$db->stats()['direct'], $db->stats()['canned']]);

        $db->query('ALTER TABLE mdl_user ADD bio TEXT');
        self::assertSame('bio', $db->query($for)->rows[5][0]);
        $reference->query('ALTER TABLE mdl_user ADD bio TEXT');
        $db->query('CREATE TEMPORARY TABLE mdl_user (hidden TEXT)');
        self::assertSame('bio', $db->query($for)->rows[5][0]);
        foreach ([
            str_replace('Books', 'books', $for),
            str_replace('column_name', 'table_schema', $for),
            str_replace('mdl_user', "mdl_user'' OR 1 = 1", $for),
            str_replace('mdl_user', 'mdl_user\\0x', $for),
            str_replace($order, ' ORDER BY ordinal_position DESC', $for),
            str_replace($order, " AND column_name = 'age'", $for),
        ] as $other) {
            self::assertEquals($reference->query($other), $db->query($other));
        }
        $db->query('USE information_schema');
        $db->query($for);
        self::assertSame(5, $db->stats()['direct']);
    }

    public function testConstraintNamesAndTypesUseTheSavedKeysOfOneTable(): void
    {
        $db = self::engine(['database' => 'Books']);
        $reference = self::engine(['database' => 'Books', 'passthrough' => false]);
        $query = 'SELECT CONSTRAINT_NAME as name, CONSTRAINT_TYPE as type FROM information_schema.table_constraints '
            . "WHERE table_schema = schema() AND table_name = 'items';";
        foreach ([$db, $reference] as $engine) {
            $engine->query('CREATE TABLE items (id INT PRIMARY KEY, code VARCHAR(8) UNIQUE, n INT, CONSTRAINT pos CHECK (n > 0))');
            $engine->query('CREATE TABLE other (id INT PRIMARY KEY)');
        }
        $expected = $reference->query($query);
        self::assertSame(['name', 'type'], $expected->columns);
        self::assertCount(3, $expected->rows);
        self::assertEquals($expected, $db->query($query));
        self::assertEquals($expected, $db->query($query));
        foreach ([$db, $reference] as $engine) {
            $engine->query('ALTER TABLE items ADD UNIQUE KEY by_n (n)');
            $engine->query('CREATE TEMPORARY TABLE items (x INT PRIMARY KEY)');
        }
        self::assertCount(4, $db->query($query)->rows);
        foreach ([
            $query,
            "select table_name, constraint_name from INFORMATION_SCHEMA.TABLE_CONSTRAINTS where table_name = 'ITEMS' and table_schema = 'Books'",
            str_replace('items', 'missing', $query),
            str_replace('schema()', 'DATABASE()', $query),
            str_replace('schema()', "'elsewhere'", $query),
            str_replace('CONSTRAINT_NAME', 'CONSTRAINT_SCHEMA', $query),
            str_replace(';', ' ORDER BY constraint_name DESC', $query),
            str_replace(';', " AND constraint_type = 'UNIQUE'", $query),
        ] as $sql) {
            self::assertEquals($reference->query($sql), $db->query($sql), $sql);
        }
        self::assertSame([5, 2], [$db->stats()['direct'], $db->stats()['canned']]);
    }

    public function testOrderedDescriptionsCanReferToTheCurrentDatabase(): void
    {
        $db = self::withUsers(['database' => 'Books']);
        $reference = self::withUsers(['database' => 'Books', 'passthrough' => false]);
        foreach ([
            "table_schema = DATABASE() AND table_name = 'mdl_user'",
            "table_name = 'MDL_USER' AND table_schema = schema( )",
            "table_name = 'missing' AND table_schema = DATABASE()",
        ] as $where) {
            $sql = "SELECT column_name, data_type, column_key FROM information_schema.columns WHERE $where ORDER BY ordinal_position";
            $expected = $reference->query($sql);
            self::assertEquals($expected, $db->query($sql));
            self::assertEquals($expected, $db->query($sql));
        }
        self::assertSame([3, 3], [$db->stats()['direct'], $db->stats()['canned']]);
    }

    public function testWhatATableIsLikeAfterARollback(): void
    {
        $engine = self::engine();
        $engine->query('START TRANSACTION');
        $engine->query('CREATE TEMPORARY TABLE t (id INT)');
        self::assertCount(1, $engine->query('SHOW COLUMNS FROM t')->rows);
        $engine->query('ROLLBACK');

        $this->expectException(QueryException::class);
        $engine->query('SHOW COLUMNS FROM t');
    }

    public function testTheNamesOfTheColumnsComeFromSqlite(): void
    {
        $rows = self::withUsers()->pdo()->query("SELECT id, name AS id, COUNT(*), 'it''s' FROM mdl_user");
        $result = Result::read(new \WP_MySQL_On_SQLite_Statement($rows, '', static fn (): array => throw new \LogicException('It asks two queries for each column.')));

        self::assertSame(['id', 'id', 'COUNT(*)', "it's"], $result->columns);
        self::assertSame([false, false, true, true], $result->computed);
        self::assertSame([[null, null, 0, "it's"]], $result->rows);
    }

    /** @return iterable<string, array{string, string}> Two statements that only differ in a value. */
    public static function alikeProvider(): iterable
    {
        yield 'a text' => ["SELECT id FROM p WHERE name = 'zoe' ORDER BY id", "SELECT id FROM p WHERE name = 'Ana' ORDER BY id"];
        yield 'a text with a NUL' => ["SELECT id FROM p WHERE name = 'zoe'", "SELECT id FROM p WHERE name = 'a\\0b'"];
        yield 'a pattern' => ["SELECT id FROM p WHERE name LIKE '7%'", "SELECT id FROM p WHERE name LIKE 'alv%'"];
        yield 'a date' => ["SELECT id FROM p WHERE name = 'x'", "SELECT id FROM p WHERE name = '2024-1-5'"];
        yield 'a number that is a date' => ['UPDATE p SET n = 5 WHERE day > n', 'UPDATE p SET n = 240104 WHERE day > n'];
        yield 'decimals' => ["UPDATE p SET n = '5' WHERE id = 1", "UPDATE p SET n = '2.5' WHERE id = 1"];
        yield 'a position' => ['SELECT id, name FROM p ORDER BY 1', 'SELECT id, name FROM p ORDER BY 2'];
        yield 'a name' => ['SELECT id FROM p WHERE `c (1` > 3', 'SELECT id FROM p WHERE `c (2` > 3'];
        yield 'a literal question mark' => ["SELECT id FROM p WHERE name <> '?' ORDER BY name", "SELECT id FROM p WHERE name <> 'x' ORDER BY name"];
        yield 'the sum of a double' => ['SELECT SUM(x) FROM p WHERE id < 9', 'SELECT SUM(x) FROM p WHERE id < 8'];
    }

    /** What is known of the first one must not change the answer to the second one. */
    #[DataProvider('alikeProvider')]
    public function testAStatementLikeTheOneBefore(string $first, string $second): void
    {
        $answers = [];
        foreach ([true, false] as $passthrough) {
            foreach ([[$second], [$first, $second], [$first, $first, $second]] as $statements) {
                $engine = self::engine(['passthrough' => $passthrough]);
                $engine->query('CREATE TABLE p (id INT PRIMARY KEY, name VARCHAR(20), day DATE, n INT, x DOUBLE, `c (1` INT, `c (2` TEXT)');
                $engine->query("INSERT INTO p VALUES (1, 'zoe', '2024-01-05', 1, 0.1, 5, '20'), (2, 'Álvaro', '2024-01-06', 2, 0.2, 1, '1'), (3, 'Ana', NULL, 3, NULL, 2, 'x'), (4, 'a\\0b', NULL, 4, NULL, NULL, NULL), (5, '2024-1-5', NULL, 5, NULL, NULL, NULL), (6, '2024-01-05', NULL, 6, NULL, NULL, NULL)");
                foreach ($statements as $sql) {
                    $answer = $engine->query($sql);
                }
                $answers[] = [$answer, $engine->query('SELECT id, n FROM p')->rows];
            }
        }

        self::assertEquals(array_fill(0, 6, $answers[0]), $answers);
    }

    public function testAnUnboundMarkerAndALiteralCannotShareACachedDecision(): void
    {
        foreach ([true, false] as $passthrough) {
            $engine = self::engine(['passthrough' => $passthrough]);
            $engine->query('CREATE TABLE p (id INT PRIMARY KEY, name VARCHAR(20))');
            $engine->query("INSERT INTO p VALUES (1, 'x'), (2, 'y')");
            for ($i = 0; $i < 2; ++$i) {
                try {
                    $engine->query('SELECT id FROM p WHERE name <> ? ORDER BY name');
                    self::fail('An unbound parameter was accepted');
                } catch (QueryException $e) {
                    self::assertSame(1064, $e->errno);
                }
                self::assertSame([[2]], $engine->query("SELECT id FROM p WHERE name <> 'x' ORDER BY name")->rows);
            }
        }
    }

    public function testRepeatedInsertsOnlyBindTextAndDiscardAFailedStatement(): void
    {
        $db = self::engine();
        $db->query('CREATE TABLE t (id INT AUTO_INCREMENT PRIMARY KEY, label VARCHAR(50) UNIQUE, detail TEXT, n INT, opt INT)');
        $schema = (fn () => $this->schema)->call($db);
        $sql = "insert into t (label, detail, n, opt) values ('%s', '%s', -1, null)";
        $first = $db->query(sprintf($sql, 'one', '003'));
        self::assertCount(1, $schema->prepared);
        $statement = current($schema->prepared);
        $second = $db->query(sprintf($sql, "O''Neil", 'a\\nb?'));
        self::assertSame($statement, current($schema->prepared));
        self::assertSame([1, 2, 1], [$first->insertId, $second->insertId, $second->affectedRows]);
        try {
            $db->query(sprintf($sql, 'one', 'duplicate'));
            self::fail('A duplicate was inserted');
        } catch (QueryException $error) {
            self::assertSame(1062, $error->errno);
        }
        self::assertSame([], $schema->prepared);
        $db->query(sprintf($sql, 'three', ''));
        self::assertNotSame($statement, current($schema->prepared));
        self::assertSame(
            [['one', '003', -1, null], ["O'Neil", "a\nb?", -1, null], ['three', '', -1, null]],
            $db->query('SELECT label, detail, n, opt FROM t ORDER BY id')->rows,
        );
        $db->query('ALTER TABLE t ADD flag INT');
        self::assertSame([], $schema->prepared);
    }

    public function testOnlySmallSingleRowsStayPrepared(): void
    {
        $db = self::engine();
        $db->query('CREATE TABLE t (s TEXT, n INT)');
        $schema = (fn () => $this->schema)->call($db);
        $db->query('INSERT INTO t (n) VALUES (9)');
        $db->query("INSERT INTO t (s) VALUES ('a'), ('b')");
        $db->query("INSERT INTO t (s) VALUES (UPPER('c'))");
        $one = "INSERT INTO t (s) VALUES ('%s');";
        $max = 4096 - strlen(sprintf($one, ''));
        $db->query(sprintf($one, str_repeat('x', $max + 1)));
        self::assertSame([], $schema->prepared);
        $db->query(sprintf($one, str_repeat('y', $max)));
        self::assertCount(1, $schema->prepared);
        for ($i = 1; $i <= 31; ++$i) {
            $db->query("INSERT INTO t (s, n) VALUES ('value', $i)");
        }
        self::assertCount(32, $schema->prepared);
        $db->query("INSERT INTO t (s, n) VALUES ('new', 32)");
        self::assertCount(1, $schema->prepared);
        self::assertSame([[38, 32]], $db->query('SELECT COUNT(*), MAX(n) FROM t')->rows);
    }

    public function testIntegerFiltersReuseTheStatementWithoutKeepingAnEarlierTypeOrValue(): void
    {
        $db = self::engine();
        $db->query('CREATE TABLE t (id INT PRIMARY KEY, label VARCHAR(32))');
        $db->query("INSERT INTO t VALUES (1, '01'), (2, '1'), (3, '0')");
        $schema = (fn () => $this->schema)->call($db);

        $read = 'SELECT label FROM t WHERE id = ';
        self::assertSame([['1']], $db->query($read . '2')->rows);
        $statement = $schema->prepared[$read . '?'];
        self::assertSame([['01']], $db->query($read . "'01'")->rows);
        self::assertSame([['0']], $db->query($read . '3')->rows);
        self::assertSame([['1']], $db->query($read . "'2'")->rows);
        self::assertSame($statement, $schema->prepared[$read . '?']);

        $byLabel = 'SELECT id FROM t WHERE label = ';
        self::assertSame([[1], [2]], $db->query($byLabel . '1 ORDER BY id')->rows);
        self::assertSame([[1]], $db->query($byLabel . "'01'")->rows);
        self::assertSame([[3]], $db->query($byLabel . '0')->rows);
        self::assertSame([[2]], $db->query($byLabel . "'1'")->rows);

        // A computed column has no affinity that could hide a parameter bound as a string.
        self::assertSame([[1]], $db->query('SELECT n FROM (SELECT 1 AS n) AS nums WHERE n = 1')->rows);
        self::assertSame(1, $db->query('DELETE FROM t WHERE id = 2')->affectedRows);
        $delete = $schema->prepared['DELETE FROM t WHERE id = ?'];
        self::assertSame(0, $db->query('DELETE FROM t WHERE id = -1')->affectedRows);
        self::assertSame(1, $db->query('DELETE FROM t WHERE id = 1')->affectedRows);
        self::assertSame($delete, $schema->prepared['DELETE FROM t WHERE id = ?']);
        self::assertSame([[3, '0']], $db->query('SELECT * FROM t')->rows);
    }

    public function testPreparedUpdatesCompareAndStoreTheCurrentValues(): void
    {
        $db = self::engine();
        $db->query('CREATE TABLE t (id INT PRIMARY KEY, label VARCHAR(32) UNIQUE, details TEXT, n INT)');
        $db->query("INSERT INTO t VALUES (1,'a',NULL,2), (2,'b',NULL,3), (-1,'z',NULL,4)");
        $schema = (fn () => $this->schema)->call($db);

        $first = "UPDATE t SET label = 'A', details = 'isn''t ?1', n = 3 WHERE id = 1";
        $second = "UPDATE t SET label = '01', details = 'second', n = 3 WHERE id = 2";
        self::assertSame(1, $db->query($first)->affectedRows);
        self::assertCount(1, $schema->prepared);
        $prepared = $schema->prepared;
        self::assertSame(0, $db->query($first)->affectedRows);
        self::assertSame(1, $db->query($second)->affectedRows);
        self::assertSame(0, $db->query($second)->affectedRows);
        self::assertSame(0, $db->query("UPDATE t SET label = 'C', details = 'none', n = 3 WHERE id = 0")->affectedRows);
        self::assertSame(1, $db->query("UPDATE t SET label = 'c', details = '3', n = 3 WHERE id = -1")->affectedRows);
        self::assertSame($prepared, $schema->prepared);
        self::assertSame([[-1, 'c', '3', 3], [1, 'A', "isn't ?1", 3], [2, '01', 'second', 3]], $db->query('SELECT * FROM t ORDER BY id')->rows);

        try {
            $db->query("UPDATE t SET label = 'c', details = 'bad', n = 3 WHERE id = 2");
            self::fail('Duplicate key');
        } catch (QueryException $e) {
            self::assertSame(1062, $e->errno);
        }
        self::assertSame([], $schema->prepared);
        self::assertSame(0, $db->query($second)->affectedRows);
        $db->query('ALTER TABLE t ADD COLUMN extra INT');
        self::assertSame([], $schema->prepared);
    }

    public function testPreparedUpdatesLeaveGuardedAndLargeWritesAlone(): void
    {
        foreach ([['found_rows' => true], ['mysql_collations' => true], []] as $options) {
            $db = self::engine($options);
            $db->query('CREATE TABLE t (id INT PRIMARY KEY, label TEXT, UNIQUE KEY label (label(10)))');
            $db->query("INSERT INTO t VALUES (1,'old')");
            $schema = (fn () => $this->schema)->call($db);
            $sql = "UPDATE t SET label = '%s' WHERE id = 1";
            $fitting = str_repeat('x', 4096 - strlen(sprintf($sql, '')));
            self::assertSame(1, $db->query(sprintf($sql, $fitting . 'x'))->affectedRows);
            self::assertSame([], $schema->prepared);
            self::assertSame(1, $db->query(sprintf($sql, $fitting))->affectedRows);
            self::assertSame((int) ($options['found_rows'] ?? false), $db->query(sprintf($sql, $fitting))->affectedRows);
            self::assertCount($options === [] ? 1 : 0, $schema->prepared);
        }
    }

    public function testOnlyBufferedReadsReuseThePreparedStatement(): void
    {
        $db = self::engine();
        $db->query('CREATE TABLE t (id INT PRIMARY KEY, label VARCHAR(32))');
        $db->query("INSERT INTO t VALUES (1, 'a'), (2, 'b'), (3, 'a')");
        $schema = (fn () => $this->schema)->call($db);
        $query = "SELECT * FROM t WHERE label = '%s' ORDER BY id";
        $a = sprintf($query, 'a');
        self::assertSame([[1, 'a'], [3, 'a']], $db->query($a)->rows);
        self::assertCount(1, $schema->prepared);
        $statement = current($schema->prepared);
        $cursor = $db->cursor($a);
        self::assertSame([1, 'a'], $cursor->fetch());
        self::assertSame([], $db->query(sprintf($query, 'missing'))->rows);
        self::assertSame([[2, 'b']], $db->query(sprintf($query, 'b'))->rows);
        self::assertSame($statement, current($schema->prepared));
        self::assertSame([3, 'a'], $cursor->fetch());
        $cursor->close();
        $db->query("UPDATE t SET label = 'a' WHERE id = 2");
        self::assertCount(3, $db->query($a)->rows);
        $db->query('ALTER TABLE t ADD flag INT NULL');
        self::assertSame([], $schema->prepared);
        self::assertSame(['id', 'label', 'flag'], $db->query($a)->columns);
        self::assertNotSame($statement, current($schema->prepared));
        $db->query('DROP TABLE t');
    }

    public function testASortedQueryOnlyReusesTheOrder(): void
    {
        foreach ([true, false] as $passthrough) {
            $engine = self::withUsers(['passthrough' => $passthrough]);
            $schema = (fn () => $this->schema)->call($engine);
            $engine->query("INSERT INTO mdl_user (name) VALUES ('Álvaro'), ('Zoe'), ('O''Neil')");
            $sql = "SELECT id FROM mdl_user WHERE name <> '%s' ORDER BY name LIMIT ";
            self::assertEquals([[1], [3]], $engine->query(sprintf($sql, 'Zoe') . '2')->rows);
            self::assertCount(1, $schema->orders);
            self::assertEquals([[1], [2]], $engine->query(sprintf($sql, "O''Neil") . '2')->rows);
            self::assertCount(1, $schema->orders);
            self::assertEquals([[3]], $engine->query(sprintf($sql, 'Álvaro') . '1')->rows);
            self::assertCount(2, $schema->orders);
            $engine->query('DROP TABLE mdl_user');
            self::assertSame([], $schema->orders);
        }
    }

    public function testOnlyOrdinaryStringsUseASavedOrder(): void
    {
        $engine = self::withUsers();
        $schema = (fn () => $this->schema)->call($engine);
        $sql = "SELECT id FROM mdl_user WHERE name = '%s' ORDER BY name";
        $key = SqlScanner::scan(sprintf($sql, 'x'))->skeleton;
        $schema->orders = [$key => 'SELECT 42'];
        foreach (['x' => true, '2020-1-2' => false, '3.50' => false] as $value => $ordinary) {
            $query = sprintf($sql, $value);
            $scan = SqlScanner::scan($query);
            self::assertSame($ordinary, Rewriter::rewrite($query, $scan, $schema) === 'SELECT 42');
            self::assertNotSame('SELECT 42', Rewriter::rewrite($query, $scan, $schema, true));
        }
        $schema->refresh();
        $schema->orders = array_fill(0, 31, '');
        $engine->query(sprintf($sql, 'x'));
        self::assertCount(32, $schema->orders);
        $engine->query(sprintf($sql, 'x') . ' DESC');
        self::assertCount(1, $schema->orders);
    }

    public function testAStatementIsLookedAtOnce(): void
    {
        $engine = self::withUsers();
        $schema = (fn () => $this->schema)->call($engine);
        $engine->query("INSERT INTO mdl_user (name, age) VALUES ('ana', 1), ('eva', 2)");
        self::assertSame([[1]], $engine->query("SELECT id FROM mdl_user WHERE name = 'ana'")->rows);
        self::assertSame(['1SELECT id FROM mdl_user WHERE name = ?' => ['SELECT', [], [], []]], array_slice($schema->plain, 1));

        // It goes where that says.
        $schema->plain = ['1SELECT id FROM mdl_user WHERE name = ?' => ['', [], [], []]];
        $before = $engine->stats();
        self::assertEquals([[2]], $engine->query("SELECT id FROM mdl_user WHERE name = 'eva'")->rows);
        self::assertSame([$before['direct'], $before['translated'] + 1], [$engine->stats()['direct'], $engine->stats()['translated']]);

        // A statement that is rewritten, or that Expressions reads, is not one of them.
        $schema->plain = [];
        $engine->query('SELECT id FROM mdl_user ORDER BY name');
        $engine->query('SELECT SUM(id) / 2 FROM mdl_user');
        $engine->query('SELECT id FROM mdl_user HAVING id > 5');
        $engine->query('SELECT name COLLATE utf8mb4_bin FROM mdl_user');
        $engine->query('SELECT id FROM mdl_user LIMIT 5, 18446744073709551615');
        self::assertSame([], $schema->plain);

        // Nor one that was looked at when the tables could not be read.
        $empty = self::engine();
        $empty->query('SELECT 1 AS name ORDER BY name');
        self::assertSame([], (fn () => $this->schema)->call($empty)->plain);

        $schema->plain = array_fill(0, 999, ['', [], [], []]);
        $engine->query('SELECT id FROM mdl_user');
        self::assertCount(1000, $schema->plain);
        $engine->query('SELECT age FROM mdl_user');
        self::assertSame(['0SELECT age FROM mdl_user' => ['SELECT', [], [], []]], $schema->plain);
    }

    /**
     * The scales of what a statement reads, and its doubles, are found once for all the statements with its shape: the
     * second one costs what a statement that reads no DECIMAL costs.
     *
     * @param array<string, mixed> $options
     */
    #[DataProvider('pathProvider')]
    public function testWhatAStatementReadsFromADecimalIsKeptWithItsShape(array $options): void
    {
        $engine = self::amounts($options);
        $schema = (fn () => $this->schema)->call($engine);
        $kind = ($options['passthrough'] ?? true) ? 'SELECT' : '';
        $shape = '0SELECT price, id, COALESCE(ratio, 0) FROM amounts WHERE id = 1';
        $schema->plain = [];
        self::assertSame([['1.00', 2, 2.0]], $engine->query('SELECT price, id, COALESCE(ratio, 0) FROM amounts WHERE id = 2')->rows);
        self::assertSame([$shape => [$kind, [false, false, true], [2, 0, -1], []]], $schema->plain);

        // Another value: the same shape, and nothing new.
        $again = $engine->query('SELECT price, id, COALESCE(ratio, 0) FROM amounts WHERE id = 3');
        self::assertSame([['-15.00', 3, 2.25]], $again->rows);
        self::assertSame([false, false, false], $again->computed);
        self::assertSame([['-15.00', 3, 2.25]], iterator_to_array($engine->cursor('SELECT price, id, COALESCE(ratio, 0) FROM amounts WHERE id = 3')));
        self::assertSame([$shape => [$kind, [false, false, true], [2, 0, -1], []]], $schema->plain);

        // It is what was kept that tells.
        $schema->plain = [$shape => [$kind, [], [null, 3, null], []]];
        $kept = $engine->query('SELECT price, id, COALESCE(ratio, 0) FROM amounts WHERE id = 3');
        self::assertSame([[-15.0, '3.000', 2.25]], $kept->rows);
        self::assertSame([false, false, true], $kept->computed);

        // All the columns of a table, and a number with decimals.
        $schema->plain = [];
        self::assertSame([[4, '0.10', '0.100000', '0.125', 6, 0.1, 'b']], $engine->query('SELECT * FROM amounts WHERE id = 4')->rows);
        self::assertSame([[2, '1.00', '1234.567891', '2.500', 4, 2.0, 'b']], $engine->query('SELECT * FROM amounts WHERE id = 2')->rows);
        self::assertSame([[3, '0.50']], $engine->query('SELECT units, 0.50 FROM amounts WHERE id = 1')->rows);
        self::assertSame([
            '0SELECT * FROM amounts WHERE id = 1' => [$kind, [], [0, 2, 6, 3, 0, -1, null], []],
            '0SELECT units, 0.50 FROM amounts WHERE id = 1' => [$kind, [false, false], [0, 2], []],
        ], $schema->plain);

        // Another scale for the column: what was kept is of the tables that were.
        $engine->query('ALTER TABLE amounts MODIFY price DECIMAL(12,4)');
        self::assertSame([[4, '0.1000', '0.100000', '0.125', 6, 0.1, 'b']], $engine->query('SELECT * FROM amounts WHERE id = 4')->rows);
    }

    /** The translator does not know them, or not all of them. */
    #[DataProvider('foreignTableProvider')]
    public function testATableThatSomebodyElseMade(string $change, bool $isBefore, string $table = 'raw'): void
    {
        $file = tempnam(sys_get_temp_dir(), 'shim');
        try {
            $engine = Engine::open($file, ['translator' => MYSQL_SHIM_TRANSLATOR]);
            $engine->query('CREATE TABLE p (id INT, name VARCHAR(20), day DATE)');
            $engine->query('CREATE TABLE q (id INT)');
            $engine->query("INSERT INTO p VALUES (1, 'zoe', '2024-01-05'), (2, 'Álvaro', '2024-01-06'), (3, 'Ana', '2024-01-07')");
            $engine->query('INSERT INTO q VALUES (1), (2), (3)');
            if ($isBefore) {
                (new \PDO('sqlite:' . $file))->exec($change);
            } else {
                $engine->pdo()->exec($change);
            }

            self::assertEquals([[2], [3], [1]], $engine->query("SELECT id FROM $table ORDER BY name")->rows);
            self::assertEquals([[2], [3], [1]], $engine->query("SELECT x.id FROM p JOIN $table x ON x.id = p.id ORDER BY x.name")->rows);
            self::assertEquals([[2]], $engine->query("SELECT id FROM $table WHERE day = '2024-1-6'")->rows);
            self::assertSame([], $engine->query("SELECT id FROM $table WHERE name > 5")->rows);
            if (!str_contains($change, 'VIEW')) {
                self::assertSame(0, $engine->query("DELETE FROM $table WHERE name > 5")->affectedRows);
            }
        } finally {
            unset($engine);
            gc_collect_cycles();
            unlink($file);
        }
    }

    /** @return iterable<string, array{0: string, 1: bool, 2?: string}> */
    public static function foreignTableProvider(): iterable
    {
        yield 'a copy, in the file' => ['CREATE TABLE raw AS SELECT * FROM p', true];
        yield 'a view, in the file' => ['CREATE VIEW Raw AS SELECT * FROM p', true];
        yield 'columns, in the file' => ["ALTER TABLE q ADD name TEXT; ALTER TABLE q ADD day TEXT; UPDATE q SET name = (SELECT name FROM p WHERE p.id = q.id), day = '2024-01-0' || (id + 4)", true, 'q'];
        yield 'a temporary copy' => ['CREATE TEMP TABLE raw AS SELECT * FROM p', false];
        yield 'a temporary view' => ['CREATE TEMP VIEW raw AS SELECT * FROM p', false];
        yield 'an attached copy' => ["ATTACH ':memory:' AS other; CREATE TABLE other.raw AS SELECT * FROM p", false];
    }

    public function testATableWithANumberForAName(): void
    {
        $engine = self::engine();
        $engine->query('CREATE TABLE `123` (id INT, name VARCHAR(20))');
        $engine->query("INSERT INTO `123` VALUES (1, 'zoe'), (2, 'Álvaro')");

        self::assertEquals([[2], [1]], $engine->query('SELECT id FROM `123` ORDER BY name')->rows);
    }

    /** @return iterable<array{string, bool}> Whether an ENUM may be a number in it. */
    public static function enumProvider(): iterable
    {
        foreach (["SELECT * FROM t WHERE kind = 'a'", 'SELECT t.id FROM t WHERE t.id = 5', "SELECT id FROM t WHERE t.`kind` <> 'a' AND id = 5", "SELECT id FROM t WHERE (kind IN ('a', 'b') OR kind LIKE 'c') AND id > 5", "SELECT id FROM t WHERE id = 5 AND NOT kind = 'a' LIMIT 5",
            'SELECT kind, COUNT(*) FROM t GROUP BY kind', 'SELECT DISTINCT kind FROM t WHERE kind IS NOT NULL', 'SELECT id, kind FROM t WHERE id IN (1, 2)', "DELETE FROM t WHERE kind = 'a'", "DELETE FROM u WHERE name = 'a'", "INSERT INTO u (name) VALUES ('a')", "INSERT INTO t (kind, id) VALUES ('a', 1)", 'INSERT INTO t VALUES (5, 1)', "UPDATE t SET kind = 'b' WHERE id = 5"] as $sql) {
            yield [$sql, false];
        }
        foreach (['SELECT id FROM t WHERE kind = 1', "SELECT id FROM t WHERE kind = 'a' + 1", "SELECT id FROM t WHERE 1 + kind = 'a'", 'SELECT id FROM t WHERE 1 = kind', 'SELECT id FROM t WHERE id = kind', "SELECT id FROM t WHERE kind IN ('a', 2)", 'SELECT id FROM t WHERE 5 IN (1, kind, 2)', 'SELECT id FROM t WHERE 5 in (1, kind, 2)',
            'SELECT kind AS k FROM t HAVING k = 1', 'SELECT kind k FROM t HAVING k = 1', 'SELECT kind + 0 FROM t', 'SELECT -kind FROM t', 'SELECT id FROM t WHERE kind BETWEEN id AND id', 'SELECT CASE kind WHEN 1 THEN 2 END FROM t', 'SELECT kind FROM t ORDER BY kind + 0', 'DELETE FROM t WHERE kind < 1', 'UPDATE t SET id = kind WHERE kind = 1'] as $sql) {
            yield [$sql, true];
        }
    }

    public function testAnEnumThatIsNotUtf8(): void
    {
        foreach ([true, false] as $passthrough) {
            $engine = self::engine(['passthrough' => $passthrough]);
            $engine->query("CREATE TABLE t (id INT, kind ENUM('s\xED','no'))");
            $engine->query("INSERT INTO t (id, kind) VALUES (1, 'no'), (2, 's\xED')");

            self::assertEquals([[2, "s\xED"]], $engine->query('SELECT id, kind FROM t WHERE kind = 1')->rows);
        }
    }

    /** To read a statement well takes much longer than to send it. */
    #[DataProvider('enumProvider')]
    public function testAnEnumIsOnlyLookedAtWhenItMayBeANumber(string $sql, bool $isLookedAt): void
    {
        $engine = self::engine();
        $engine->query("CREATE TABLE t (id INT, kind ENUM('a','b'))");
        $engine->query('CREATE TABLE u (id INT, name VARCHAR(9))');
        $engine->query('SELECT id FROM t');
        $schema = (fn () => $this->schema)->call($engine);

        self::assertSame($isLookedAt, Rewriter::hasExpressions(SqlScanner::scan($sql), $schema));
    }

    public function testAnEnumNextToANumberRunsDirectly(): void
    {
        $engine = self::engine();
        $engine->query("CREATE TABLE t (id INT, kind ENUM('b','a'))");
        $engine->query("INSERT INTO t VALUES (1, 'b'), (2, 'a')");
        $before = $engine->stats()['direct'];

        self::assertEquals([[2]], $engine->query('SELECT id FROM t WHERE kind > 1 AND id <> 5')->rows);
        self::assertSame($before + 1, $engine->stats()['direct']);
    }

    /** In ENUM('0','1') a 1 that was written without quotes is stored as '1', and has to be found by it. */
    public function testAnEnumOfNumbersIsItsText(): void
    {
        foreach ([true, false] as $passthrough) {
            $engine = self::engine(['passthrough' => $passthrough]);
            $engine->query("CREATE TABLE t (id INT, flag ENUM('0','1'))");
            $engine->query('INSERT INTO t VALUES (1, 1), (2, 0)');

            self::assertEquals([[1]], $engine->query('SELECT id FROM t WHERE flag = 1')->rows);
            self::assertEquals([[2]], $engine->query('SELECT id FROM t WHERE flag < 1')->rows);
            self::assertEquals([[1, 1], [2, 0]], $engine->query('SELECT id, flag + 0 FROM t ORDER BY id')->rows);
        }
    }

    /** A column of the same name has another type from then on. */
    #[DataProvider('retypingProvider')]
    public function testAStatementAfterItsTableChanges(string ...$changes): void
    {
        $engine = self::engine();
        $engine->query('CREATE TABLE t (id INT, a VARCHAR(20), b VARCHAR(20))');
        $engine->query("INSERT INTO t VALUES (1, '9', '10')");
        self::assertSame([], $engine->query('SELECT id FROM t WHERE a < b')->rows);
        foreach ($changes as $sql) {
            $engine->query($sql);
        }

        // As a time and a number.
        self::assertEquals([[1]], $engine->query('SELECT id FROM t WHERE a < b')->rows);
    }

    public static function retypingProvider(): iterable
    {
        yield 'a new table' => ['DROP TABLE t', 'CREATE TABLE t (id INT, a TIME, b INT)', "INSERT INTO t VALUES (1, '00:00:09', 10)"];
        yield 'a temporary one' => ['CREATE TEMPORARY TABLE t (id INT, a TIME, b INT)', "INSERT INTO t VALUES (1, '00:00:09', 10)"];
    }

    public function testWhatAnotherConnectionChangesIsNoticed(): void
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'shim');
        try {
            [$one, $other] = [Engine::open($path, ['translator' => MYSQL_SHIM_TRANSLATOR]), Engine::open($path, ['translator' => MYSQL_SHIM_TRANSLATOR])];
            $one->query('CREATE TABLE a (id INT, label VARCHAR(8))');
            self::assertSame([['a']], $one->query('SHOW TABLES')->rows);
            $other->query('CREATE TABLE b (id INT)');
            self::assertSame([['a'], ['b']], $one->query('SHOW TABLES')->rows);

            $query = "SELECT * FROM a WHERE label = 'one'";
            $schema = (fn () => $this->schema)->call($one);
            self::assertSame(['id', 'label'], $one->query($query)->columns);
            self::assertCount(1, $schema->prepared);
            $other->query('ALTER TABLE a RENAME COLUMN id TO n');
            self::assertSame(['n', 'label'], $one->query($query)->columns);
            self::assertCount(1, $schema->prepared);
            $one->pdo()->exec('PRAGMA busy_timeout = 1');
            $other->pdo()->exec('BEGIN EXCLUSIVE');
            try {
                self::assertFalse($schema->refresh());
                self::assertSame([], $schema->prepared);
            } finally {
                $other->pdo()->exec('ROLLBACK');
            }
        } finally {
            unlink($path);
        }
    }

    public function testTransactionsWithoutTheParser(): void
    {
        foreach ([true, false] as $passthrough) {
            $engine = self::withUsers(['passthrough' => $passthrough]);
            $names = static fn (): array => array_column($engine->query('SELECT name FROM mdl_user ORDER BY id')->rows, 0);
            foreach (['COMMIT', 'ROLLBACK;', 'begin', "INSERT INTO mdl_user (name) VALUES ('a')", 'SAVEPOINT s', "INSERT INTO mdl_user (name) VALUES ('b')",
                'ROLLBACK TO SAVEPOINT s', ' START  TRANSACTION', 'START TRANSACTION', "INSERT INTO mdl_user (name) VALUES ('c')"] as $sql) {
                $engine->query($sql);
            }
            self::assertTrue($engine->inTransaction());
            $engine->query('ROLLBACK');
            self::assertFalse($engine->inTransaction());
            self::assertSame(['a'], $names());

            $engine->query('BEGIN;');
            $engine->query("INSERT INTO mdl_user (name) VALUES ('d')");
            $result = $engine->query('commit /* now */');
            self::assertSame([false, 0, 0], [$result->hasRows, $result->affectedRows, $result->insertId]);
            self::assertFalse($engine->inTransaction());
            self::assertSame(['a', 'd'], $names());
        }
    }

    /** Like the server, a transaction that cannot be committed is undone. */
    public function testATransactionThatCannotBeCommitted(): void
    {
        $engine = self::engine();
        $engine->pdo()->exec('CREATE TABLE p (id INTEGER PRIMARY KEY); CREATE TABLE c (p INTEGER REFERENCES p (id) DEFERRABLE INITIALLY DEFERRED)');
        $engine->query('START TRANSACTION');
        $engine->pdo()->exec('INSERT INTO c VALUES (5)');
        try {
            $engine->query('COMMIT');
            self::fail('Nothing has the number 5.');
        } catch (QueryException $e) {
            self::assertSame(1452, $e->errno);
        }

        self::assertFalse($engine->inTransaction());
        self::assertSame(0, $engine->pdo()->query('SELECT COUNT(*) FROM c')->fetchColumn());
    }

    public function testPlainColumnTypesAreWrittenDirectly(): void
    {
        $engine = self::engine();
        $engine->query('CREATE TABLE t (id BIGINT NOT NULL auto_increment, a TINYINT, b SMALLINT, c MEDIUMINT, d INT, e BIGINT,'
            . ' f FLOAT, g DOUBLE, h DECIMAL(10,2), i CHAR(3), j VARCHAR(10), k TINYTEXT, l TEXT, m MEDIUMTEXT, n LONGTEXT,'
            . ' o JSON, PRIMARY KEY (id))');

        $engine->query("INSERT INTO t (a, j) VALUES (1, 'x')");

        self::assertSame(['direct' => 1, 'translated' => 1, 'canned' => 0], $engine->stats());
    }

    public function testListingTheAutoIncrementColumnGoesThroughTheTranslator(): void
    {
        $engine = self::withUsers();

        $result = $engine->query("INSERT INTO mdl_user (`ID`, name) VALUES (0, 'ana')");

        self::assertSame(1, $result->insertId);
        self::assertSame(['direct' => 0, 'translated' => 2, 'canned' => 0], $engine->stats());
    }

    public function testTheSameInsertChecksEachValueOfAnAutoIncrementColumn(): void
    {
        $engine = self::withUsers();
        $schema = (fn () => $this->schema)->call($engine);
        foreach ([8 => 8, 0 => 9, 20 => 20] as $given => $id) {
            self::assertSame($id, $engine->query("INSERT INTO mdl_user (id, name) VALUES ('$given', 'name$id')")->insertId);
        }

        self::assertSame(['direct' => 2, 'translated' => 2, 'canned' => 0], $engine->stats());
        self::assertSame(['INSERT', [], [], ['id' => 'auto_increment']], $schema->plain['2INSERT INTO mdl_user (id, name) VALUES (?, ?)']);
    }

    public function testAnInsertOfWholeSecondsStillChecksEveryTimestamp(): void
    {
        $engine = self::engine();
        $engine->query('CREATE TABLE t (label VARCHAR(20), stamp TIMESTAMP NULL)');
        $schema = (fn () => $this->schema)->call($engine);
        $insert = "INSERT INTO t (label, stamp) VALUES ('event', ";
        $engine->query($insert . "'2038-01-19 03:14:07')");
        self::assertSame(['INSERT', [], [], ['stamp' => 'timestamp']], $schema->plain['2INSERT INTO t (label, stamp) VALUES (?, ?)']);
        foreach (['2038-01-19 03:14:08', '1970-01-01 00:00:00', '2023-02-29 00:00:00'] as $invalid) {
            try {
                $engine->query($insert . "'$invalid')");
                self::fail($invalid);
            } catch (QueryException $e) {
                self::assertSame(1292, $e->errno);
            }
        }
        $engine->query($insert . "'2024-02-29 00:00:00')");
        self::assertSame(2, $engine->stats()['direct']);
        self::assertSame([['2024-02-29 00:00:00'], ['2038-01-19 03:14:07']], $engine->query('SELECT stamp FROM t ORDER BY stamp')->rows);
    }

    public function testAnAlterForgetsTheColumnsCheckedForWrites(): void
    {
        $engine = self::engine();
        $engine->query('CREATE TABLE t (v VARCHAR(10))');
        $engine->query("INSERT INTO t (v) VALUES ('1234')");
        $engine->query("UPDATE t SET v = '1235'");
        $engine->query('ALTER TABLE t MODIFY v TIME');
        $engine->query("INSERT INTO t (v) VALUES ('1236')");
        self::assertSame([['00:12:35'], ['00:12:36']], $engine->query('SELECT v FROM t ORDER BY v')->rows);
        self::assertSame(1, $engine->query("UPDATE t SET v = '1235'")->affectedRows);
        self::assertSame([['00:12:35'], ['00:12:35']], $engine->query('SELECT v FROM t')->rows);
    }

    public function testTemporaryTablesAreWrittenDirectly(): void
    {
        $engine = self::engine();
        $engine->query('CREATE TEMPORARY TABLE tmp (id BIGINT NOT NULL auto_increment, n VARCHAR(10), PRIMARY KEY (id))');

        $engine->query("INSERT INTO tmp (n) VALUES ('a')");

        self::assertSame([['a']], $engine->query('SELECT n FROM tmp')->rows);
        self::assertSame(['direct' => 2, 'translated' => 1, 'canned' => 0], $engine->stats());
    }

    public function testAUnionWithABinaryColumnTellsCaseApart(): void
    {
        $engine = self::engine();
        $engine->query('CREATE TABLE u (id INT, n INT, name VARCHAR(20)) COLLATE=utf8mb4_general_ci');
        $engine->query('CREATE TABLE m (id INT, n INT, name VARCHAR(20) COLLATE utf8mb4_bin) COLLATE=utf8mb4_general_ci');
        $engine->query("INSERT INTO u VALUES (1, 5, 'Ana'), (2, 6, 'ana'), (3, 7, 'bob')");
        $engine->query("INSERT INTO m VALUES (1, 50, 'ANA'), (2, 60, 'ana'), (3, 70, 'Bob')");
        $count = static fn (string $sql): int => count($engine->query($sql)->rows);

        foreach (['name', "CONCAT(name, '')"] as $a) {
            self::assertSame(2, $count("SELECT $a FROM u UNION SELECT $a FROM u"));
            foreach (['name', "CONCAT(name, '')"] as $b) {
                self::assertSame(5, $count("SELECT $a AS k FROM u UNION SELECT $b FROM m"), "$a, $b");
                self::assertSame(5, $count("SELECT $b AS k FROM m UNION SELECT $a FROM u ORDER BY 1"), "$b, $a");
                self::assertSame(
                    ['ANA', 'Ana', 'Bob', 'ana', 'bob'],
                    array_column($engine->query("SELECT $a AS k FROM u UNION SELECT $b FROM m ORDER BY k")->rows, 0),
                );
                self::assertSame(2, $count("(SELECT $a AS k FROM u) EXCEPT (SELECT $b FROM m)"), "$a, $b");
            }
        }
        self::assertSame(2, $count('SELECT DISTINCT q.* FROM (SELECT name FROM u) q'));
        // The second query gives "Eva" or "eva", but not both. SQLite 3.46 gives both with DISTINCT, which it ignores in a UNION.
        $engine->query("INSERT INTO u VALUES (4, 8, 'Eva'), (5, 9, 'eva')");
        foreach (['SELECT name AS k FROM u GROUP BY k', 'SELECT name FROM u GROUP BY 1'] as $second) {
            self::assertSame(6, $count("SELECT name FROM m UNION $second"), $second);
        }
        self::assertEquals([[3], [4]], $engine->query('SELECT u.id + 1 AS n FROM u JOIN m ON m.id = u.id GROUP BY u.id, m.n HAVING n > 50 ORDER BY 1')->rows);
    }

    public function testAColumnThatTwoTablesShareIsTheOneOfTheFirst(): void
    {
        $engine = self::engine();
        $engine->query('CREATE TABLE a (id INT, day DATE, name VARCHAR(20)) COLLATE=utf8mb4_general_ci');
        $engine->query('CREATE TABLE b (j INT, day VARCHAR(20), name VARCHAR(20) COLLATE utf8mb4_bin) COLLATE=utf8mb4_general_ci');
        $engine->query('CREATE TABLE c (k INT, z DATE, w VARCHAR(20))');
        $engine->query("INSERT INTO a VALUES (1, '2024-01-05', 'Ana'), (2, '2024-02-29', 'bob')");
        $engine->query("INSERT INTO b VALUES (1, '2024-01-05', 'Ana'), (2, '2024-02-29', 'bob')");
        $engine->query("INSERT INTO c VALUES (1, '2024-01-05', '-10'), (2, '2024-02-29', '10')");
        $rows = static fn (string $sql): array => $engine->query($sql)->rows;

        foreach (['JOIN b USING (day)', 'NATURAL JOIN b', "JOIN (b JOIN c ON j = k AND day <> 'x') USING (day)", "NATURAL JOIN (b JOIN c ON j = k AND day <> 'x')"] as $join) {
            self::assertEquals([[1]], $rows("SELECT id FROM a $join WHERE day = 20240105"), $join);
            self::assertEquals([[20240229]], $rows("SELECT day + 0 FROM a $join WHERE day > 20240106"), $join);
        }
        self::assertEquals([[1]], $rows("SELECT id FROM a JOIN b USING (name) WHERE name LIKE 'ANA'"));
        self::assertEquals([[1]], $rows("SELECT id FROM (SELECT 1 AS j) p JOIN (a JOIN b USING (day)) USING (j) WHERE day = 20240105 AND CONVERT(day USING utf8mb4) <> 'x'"));
        self::assertEquals([[2, 10]], $rows('WITH q (day, i, j, n, k, z, w) AS (SELECT * FROM (SELECT day, id FROM a) p JOIN (b JOIN c ON j = k) USING (day)) SELECT i, w FROM q WHERE w > 9'));
        self::assertEquals([['Ana'], ['bob']], $rows('SELECT q.name FROM (SELECT a.name FROM a UNION SELECT b.name FROM b) q ORDER BY 1'));
    }

    public function testTheColumnsOfAStarAreInTheOrderOfSqlite(): void
    {
        $engine = self::engine();
        $types = ['day' => ' DATE', 'k' => ' VARCHAR(9)', 'n' => ' INT', 'v' => ' INT', 'w' => ' INT', 'x' => ' INT', 'y' => ' INT'];
        $values = ['day' => "'2024-01-05'", 'k' => "'10'"];
        foreach (['a' => ['x', 'k', 'day'], 'b' => ['k', 'v'], 'c' => ['y', 'x'], 'd' => ['w', 'k', 'x', 'y'], 'e' => ['day', 'v', 'n']] as $table => $columns) {
            $engine->query("CREATE TABLE $table (" . implode(', ', array_map(static fn (string $column): string => $column . $types[$column], $columns)) . ')');
            $engine->query("INSERT INTO $table VALUES (" . implode(', ', array_map(static fn (string $column): string => $values[$column] ?? '5', $columns)) . ')');
        }
        foreach ([
            'a JOIN b USING (k)', 'a NATURAL JOIN d', 'b JOIN a USING (k) JOIN d USING (x, k)', '(a JOIN d USING (k)) JOIN c ON 1',
            'b JOIN (a JOIN d USING (k)) ON 1', 'b JOIN (a NATURAL JOIN d) USING (k)', 'b NATURAL JOIN (e JOIN c ON 1)',
            'b JOIN ((a JOIN d USING (k, x)) JOIN c USING (x)) ON 1', 'e JOIN (c JOIN (a NATURAL JOIN b) USING (x)) USING (day)',
            'b JOIN (e NATURAL JOIN a) ON 1', 'c NATURAL JOIN (a JOIN e USING (day) NATURAL JOIN d)', 'b JOIN (a) USING (k)',
            'b JOIN (c JOIN e ON 1 NATURAL JOIN a) ON 1', 'a NATURAL JOIN (e JOIN b USING (v) NATURAL JOIN d)',
            '(a JOIN d USING (k))', 'b JOIN (a JOIN c USING (x) JOIN d USING (x)) ON 1', 'd NATURAL JOIN (c JOIN e ON 1 NATURAL JOIN a)',
        ] as $from) {
            [$names, $conditions] = [[], []];
            foreach ($engine->query("SELECT * FROM $from")->columns as $i => $column) {
                $names[] = "c$i";
                $conditions[] = "c$i" . match (explode(':', $column)[0]) {
                    'day' => ' = 20240105',
                    'k' => ' > 9',
                    default => ' = 5',
                };
            }
            $sql = 'WITH w (' . implode(', ', $names) . ") AS (SELECT * FROM $from) SELECT 1 FROM w WHERE " . implode(' AND ', $conditions);
            self::assertEquals([[1]], $engine->query($sql)->rows, $sql);
        }
    }

    public function testANameWithADot(): void
    {
        $engine = self::engine();
        $engine->query('CREATE TABLE t (id INT, `the.day` DATE, `a``b` DATE)');
        $engine->query("INSERT INTO t VALUES (1, '2024-01-05', '2024-01-05'), (2, '2024-02-29', '2024-02-29')");
        foreach ([
            'SELECT id FROM t WHERE `the.day` = 20240105', 'SELECT id FROM t WHERE t.`the.day` < 20240106 AND `t`.`a``b` < 20240106',
            'SELECT id FROM (SELECT * FROM t) q WHERE q.`the.day` = 20240105 AND `a``b` = 20240105',
            'SELECT id FROM (SELECT t.id, MAX(t.`the.day`) FROM t GROUP BY t.id) q WHERE q.`MAX(t.``the.day``)` = 20240105',
            "WITH w (i, k) AS (SELECT * FROM (SELECT t.id, COUNT(t.id) FROM t GROUP BY t.id) q) SELECT i FROM w WHERE k > '0' AND i = 1",
            "SELECT 1 FROM (SELECT CONCAT(t.id, ''), CONCAT(id, 'a.b') FROM t) q WHERE q.`CONCAT(t.id, '')` < 2 AND `CONCAT(id, 'a.b')` = '1A.B'",
        ] as $sql) {
            self::assertEquals([[1]], $engine->query($sql)->rows, $sql);
        }
        foreach (['t.*', '*', 'day', '1', 'a`.`*'] as $alias) {
            $name = '`' . str_replace('`', '``', $alias) . '`';
            $sql = "SELECT id, `the.day` AS $name FROM t";
            self::assertEquals([[1]], $engine->query("SELECT id FROM ($sql) q WHERE $name = 20240105 AND q.$name < 20240106")->rows, $alias);
            self::assertEquals([[1]], $engine->query("WITH w (x, i, d) AS (SELECT '*', q.* FROM ($sql) q UNION SELECT 'q.*', 3, NULL) SELECT i FROM w WHERE d = 20240105")->rows, $alias);
        }
        // The alias is "x.id", and not "id".
        self::assertEquals([[1, '2024-01-05']], $engine->query("SELECT id, `the.day` AS 'x.id' FROM t HAVING id = 1 AND `x.id` = 20240105")->rows);
    }

    public function testAQueryThatSqliteCannotReadIsReportedAsSuch(): void
    {
        $engine = self::engine();
        $engine->query('CREATE TABLE u (id INT, title INT)');
        $this->expectException(QueryException::class);
        $engine->query('SELECT u.id FROM u JOIN LATERAL (SELECT id FROM u) USING (id) WHERE title > 5');
    }

    public function testDatesWithAndWithoutATime(): void
    {
        $engine = self::engine();
        $engine->query('CREATE TABLE u (id INT, day DATE, made DATETIME)');
        $engine->query("INSERT INTO u VALUES (1, '2024-01-05', '2024-01-05 10:20:30'), (2, NULL, '2024-01-05 00:00:00'), (3, '2024-02-29', NULL)");
        $ids = static fn (string $sql): array => array_map(intval(...), array_column($engine->query($sql)->rows, 0));
        $both = '(SELECT id, day AS k FROM u UNION ALL SELECT id + 10, made FROM u) q';

        self::assertSame([1, 12], $ids("SELECT id FROM $both WHERE k = 20240105 ORDER BY id"));
        self::assertSame([3, 11], $ids("SELECT id FROM $both WHERE k > '2024-01-05' ORDER BY id"));
        self::assertSame([1, 12], $ids("SELECT id FROM $both WHERE k IN (20240105, 5) ORDER BY id"));
        self::assertSame([20240105000000, 20240229000000], $ids("SELECT k + 0 FROM $both WHERE id < 10 AND k > 0 ORDER BY id"));
        self::assertSame([1, 2], $ids('SELECT id FROM u WHERE COALESCE(day, made) = 20240105 ORDER BY id'));
    }

    public function testTwoColumnsWithADate(): void
    {
        foreach ([true, false] as $passthrough) {
            $engine = self::engine(['passthrough' => $passthrough]);
            $engine->query('CREATE TABLE t (id INT, day DATE, made DATETIME, tm TIME, n BIGINT)');
            $engine->query("INSERT INTO t VALUES (1, '2024-01-05', '2024-01-05 10:20:30', '10:20:30', 20240105), (2, '2024-02-29', '2024-02-29 00:00:00', '00:00:05', 5), (3, NULL, NULL, NULL, NULL)");
            foreach ([
                'day = n' => [1], 'n = day' => [1], 't . day = `n`' => [1], 'day != n' => [2], 'NOT day = n' => [2], 'day = made' => [2], 'tm = n' => [2], 'tm = 5' => [2], 'tm IN (5)' => [2],
                'day IN (n)' => [1], 'day IN (5, n)' => [1], 'day IN (made, n)' => [1, 2], 'day NOT IN (n)' => [2], 'day NOT IN (n, made)' => [], 'day NOT IN (n, NULL)' => [], 'NOT day IN (n)' => [2], 'day IN (n) IS NULL' => [3], 'n IN (day, tm)' => [1, 2],
                't . day > 20240105' => [2], 't. day + 1 > 20240106' => [2], '`t` . `day` IN (n)' => [1],
            ] as $condition => $ids) {
                // The same by itself and with something else that is rewritten.
                foreach (["SELECT id FROM t WHERE $condition ORDER BY id", "SELECT id FROM t WHERE ($condition) AND 1 + 1 = 2 ORDER BY id", "SELECT id FROM t WHERE id IN (SELECT id FROM t WHERE $condition) ORDER BY id"] as $sql) {
                    self::assertEquals($ids, array_column($engine->query($sql)->rows, 0), $sql);
                }
            }
            self::assertEquals([[1, 1]], $engine->query('SELECT t.id, u.id FROM t JOIN t u ON t.day = u.n')->rows);
            // SQLite has a limit of 1000 levels in an expression.
            $many = implode(', ', range(1300, 3300));
            self::assertEquals([[1]], $engine->query("SELECT id FROM t WHERE day IN ($many, n)")->rows);
            self::assertEquals([[1]], $engine->query("SELECT id FROM t WHERE tm NOT IN ($many, n)")->rows);
            $engine->query('DELETE FROM t WHERE day = n');
            self::assertEquals([[2], [3]], $engine->query('SELECT id FROM t ORDER BY id')->rows);
        }
    }

    public function testAConstantInAListOfDates(): void
    {
        $engine = self::engine();
        $engine->query('CREATE TABLE t (id INT, day DATE, made DATETIME, `a``b` DATE, n BIGINT)');
        $engine->query("INSERT INTO t VALUES (1, '2024-02-10', '2024-02-10 12:00:00', '2024-01-05', 20240105)");
        foreach (['20240210 IN (day, made)', '20240210 IN (made, day)', "'2024-2-10' IN (day, made)", 'NOT 20240210 NOT IN (day, made)', '20240210120000 IN (day, made)', '`a``b` = n', 'n = t.`a``b`', 'n IN (`a``b`)'] as $condition) {
            self::assertEquals([[1]], $engine->query("SELECT id FROM t WHERE $condition")->rows, $condition);
        }
    }

    public function testATableMadeFromAQueryIsWrittenWithItsOwnTypes(): void
    {
        $engine = self::engine();
        $engine->query('CREATE TABLE x (price DECIMAL(8,1), day DATE)');
        $engine->query("INSERT INTO x VALUES (1.25, '2024-01-01')");
        $engine->query('CREATE TEMPORARY TABLE x SELECT 1.2645 AS price, 240105 AS day');
        self::assertEquals([[1.2645, 240105]], $engine->query('SELECT price, day FROM x')->rows);
    }

    public function testDateTimePrecisionOnWritesAndComparisons(): void
    {
        foreach ([true, false] as $passthrough) {
            $db = self::engine(['passthrough' => $passthrough]);
            $db->query('CREATE TABLE t (id INT PRIMARY KEY, made DATETIME(3), stamp TIMESTAMP(6) NULL, d DATETIME, INDEX (made))');
            $db->query("INSERT INTO t VALUES (1,20240105102030.75,'20240105102030.75',NULL), (2,'2024-01-05 10:20:30.75',NULL,NULL),"
                . " (3,'2024-02-29 23:59:59.9994995','2024-02-29 23:59:59.9999995','2024-02-29 23:59:59.5')");
            $db->query("INSERT INTO t (id,made) VALUES (4,'2024-01-05 10:20:30')");
            self::assertSame([
                ['2024-01-05 10:20:30.750', '2024-01-05 10:20:30.750000', null],
                ['2024-01-05 10:20:30.750', null, null],
                ['2024-03-01 00:00:00.000', '2024-03-01 00:00:00.000000', '2024-03-01 00:00:00'],
                ['2024-01-05 10:20:30.000', null, null],
            ], $db->query('SELECT made, stamp, d FROM t ORDER BY id')->rows);
            foreach ([
                "made='2024-01-05 10:20:30.75'" => [1, 2], 'made = 20240105102030.75' => [1, 2],
                "made<'2024-01-05 10:20:30.75001'" => [1, 2, 4], "made = '2024-01-05 10:20:30'" => [4],
                'stamp=made' => [1, 3], 'stamp=d' => [3], 'DATE(made)=made' => [3], 'made=stamp' => [1, 3],
                "stamp='2024-03-01'" => [3], 'made=DATE(stamp)' => [3], "made='2024-01-05 10:20:30.7501'" => [],
            ] as $condition => $ids) {
                self::assertSame($ids, array_column($db->query("SELECT id FROM t WHERE $condition ORDER BY id")->rows, 0), $condition);
            }
            self::assertSame(0, $db->query("UPDATE t SET made='2024-01-05 10:20:30.7495' WHERE id=1")->affectedRows);
            $db->query('CREATE TEMPORARY TABLE u (d DATETIME(2), ts TIMESTAMP(1) NULL)');
            $db->query('INSERT INTO u SELECT made, stamp FROM t WHERE id=1');
            self::assertSame([['2024-01-05 10:20:30.75', '2024-01-05 10:20:30.8']], $db->query("SELECT * FROM u WHERE ts='2024-01-05 10:20:30.80'")->rows);
            $db->query('INSERT INTO t (id, made, stamp) VALUES (10,NOW(3),CURRENT_TIMESTAMP(3))');
            self::assertSame([[1, 23, 26]], $db->query('SELECT made=stamp,LENGTH(made),LENGTH(stamp) FROM t WHERE id=10')->rows);
            $db->query("INSERT INTO t (id, made, d) VALUES (5,' 2024-01-05 10:20:30.12345 ', '2024-01-01 10:00:00.5')");
            self::assertSame([['2024-01-01 10:00:01']], $db->query("SELECT d FROM t WHERE MADE='2024-01-05 10:20:30.123'")->rows);
            $db->query("SET sql_mode='STRICT_TRANS_TABLES,TIME_TRUNCATE_FRACTIONAL'");
            $db->query("UPDATE t SET made='2024-12-31 23:59:59.9999',stamp='2024-01-01 00:00:00.1234569',d='2024-01-01 23:59:59.9' WHERE id=3");
            self::assertSame([['2024-12-31 23:59:59.999', '2024-01-01 00:00:00.123456', '2024-01-01 23:59:59']], $db->query('SELECT made,stamp,d FROM t WHERE id=3')->rows);
        }
    }

    public function testAutomaticTimestampsShareTheStatementClock(): void
    {
        foreach ([true, false] as $passthrough) {
            $db = self::engine(['passthrough' => $passthrough]);
            $db->query('CREATE TABLE moments (id INT PRIMARY KEY, n INT DEFAULT 0, made DATETIME(3) DEFAULT NOW(3),'
                . ' stamp TIMESTAMP(6) DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),'
                . ' edited DATETIME(6) DEFAULT NULL ON UPDATE NOW(6), x DATETIME(6))');
            $ddl = $db->query('SHOW CREATE TABLE moments')->rows[0][1];
            self::assertStringContainsString('datetime(3) DEFAULT CURRENT_TIMESTAMP(3)', $ddl);
            self::assertStringContainsString('timestamp(6) DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6)', $ddl);
            self::assertStringContainsString('datetime(6) DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP(6)', $ddl);
            self::assertSame([['CURRENT_TIMESTAMP(6)', 'DEFAULT_GENERATED on update CURRENT_TIMESTAMP(6)']], $db->query(
                "SELECT COLUMN_DEFAULT, EXTRA FROM information_schema.columns WHERE TABLE_NAME='moments' AND COLUMN_NAME='stamp'",
            )->rows);
            $db->query('INSERT INTO moments (id,x) VALUES (1,NOW(6)),(2,CURRENT_TIMESTAMP(6)),(3,UTC_TIMESTAMP(6))');
            $rows = $db->query('SELECT made,stamp,edited,x FROM moments ORDER BY id')->rows;
            $instant = $rows[0][3];
            self::assertMatchesRegularExpression('~^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d\.\d{6}$~D', $instant);
            self::assertSame(array_fill(0, 3, [substr($instant, 0, 23), $instant, null, $instant]), $rows);
            self::assertSame(0, $db->query('UPDATE moments SET n=n WHERE id=1')->affectedRows);
            self::assertSame(2, $db->query('UPDATE moments SET n=2,x=NOW(6) WHERE id>1')->affectedRows);
            self::assertSame([$rows[0]], $db->query('SELECT made,stamp,edited,x FROM moments WHERE id=1')->rows);
            self::assertSame([[1, 1, 1, 26]], $db->query('SELECT COUNT(DISTINCT stamp),MIN(stamp=x),MIN(edited=x),MIN(LENGTH(stamp)) FROM moments WHERE id>1')->rows);
            $db->query('INSERT INTO moments VALUES(4,0,DEFAULT,DEFAULT,DEFAULT,NOW(6))');
            $db->query('INSERT INTO moments (id,x) SELECT id+4,NOW(6) FROM moments');
            $db->query('REPLACE INTO moments SET id=9,x=NOW(6)');
            $db->query('UPDATE moments SET stamp=DEFAULT, x=CURRENT_TIMESTAMP(6) WHERE id=4');
            self::assertSame([[6, 6]], $db->query('SELECT COUNT(*),SUM(stamp=x) FROM moments WHERE id>=4')->rows);
            $db->query("UPDATE moments SET stamp='2024-01-05',n=9 WHERE id=1");
            self::assertSame([['2024-01-05 00:00:00.000000']], $db->query('SELECT stamp FROM moments WHERE id=1')->rows);
        }
    }

    public function testAutomaticTimestampsOnOmittedColumnsAndNativeWrites(): void
    {
        $db = self::engine();
        foreach (['DATETIME', 'TIMESTAMP'] as $type) {
            $db->query("CREATE TABLE t(id INT, d $type(6) DEFAULT CURRENT_TIMESTAMP(6))");
            $before = $db->stats()['direct'];
            $db->query('INSERT INTO t(id) VALUES (1),(2)');
            self::assertSame($before, $db->stats()['direct']);
            self::assertSame([[1, 26]], $db->query('SELECT COUNT(DISTINCT d),LENGTH(MIN(d)) FROM t')->rows);
            $db->query('ALTER TABLE t ADD c DATETIME(2) DEFAULT CURRENT_TIMESTAMP(2), ADD e TIMESTAMP(6) DEFAULT NOW(6)');
            self::assertSame([[1, 1, 26]], $db->query('SELECT COUNT(DISTINCT e),MIN(c=LEFT(e,22)),LENGTH(MIN(e)) FROM t')->rows);
            $db->pdo()->exec('INSERT INTO t(id) VALUES(3)');
            self::assertSame([[26, 22]], $db->query('SELECT DISTINCT LENGTH(d), LENGTH(c) FROM t')->rows);
            $db->query('DROP TABLE t');
        }
        $db->query("CREATE TABLE st (id INT, d DATETIME(3) DEFAULT '2025-01-01', e DATETIME DEFAULT CURRENT_TIMESTAMP(0), n DECIMAL(4,2) DEFAULT (1+2))");
        $before = $db->stats()['direct'];
        $db->query('INSERT INTO st(id) VALUES (1)');
        self::assertSame($before + 1, $db->stats()['direct']);
        self::assertSame([['2025-01-01 00:00:00.000', 19, '3.00']], $db->query('SELECT d,LENGTH(e),n FROM st')->rows);
    }

    public function testAutomaticTimestampPrecisionMustMatch(): void
    {
        $db = self::engine();
        $db->query('CREATE TABLE t(id INT)');
        foreach ([
            'TIME(3) DEFAULT NOW(3)' => [1067, '42000'],
            'DATE DEFAULT NOW()' => [1067, '42000'],
            'INT DEFAULT CURRENT_TIMESTAMP' => [1067, '42000'],
            'TIME(3) ON UPDATE CURRENT_TIMESTAMP(3)' => [1294, 'HY000'],
            'VARCHAR(24) ON UPDATE CURRENT_TIMESTAMP' => [1294, 'HY000'],
            'DATETIME(3) DEFAULT CURRENT_TIMESTAMP' => [1067, '42000'],
            'DATETIME DEFAULT NOW(3)' => [1067, '42000'],
            'TIMESTAMP(6) DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(6)' => [1067, '42000'],
            'DATETIME(3) ON UPDATE CURRENT_TIMESTAMP' => [1294, 'HY000'],
            'TIMESTAMP(3) DEFAULT NOW(3) ON UPDATE CURRENT_TIMESTAMP(6)' => [1294, 'HY000'],
        ] as $definition => $error) {
            try {
                $db->query("ALTER TABLE t ADD d $definition");
                self::fail($definition);
            } catch (QueryException $e) {
                self::assertSame($error, [$e->errno, $e->sqlState], $definition);
                self::assertStringContainsString("'d'", $e->getMessage());
            }
        }
    }

    public function testDateTimePrecisionAtTheLimits(): void
    {
        $db = self::engine();
        $db->query('CREATE TABLE t (id INT PRIMARY KEY, dt DATETIME(3) NOT NULL, ts TIMESTAMP(6) NOT NULL, whole TIMESTAMP NULL)');
        foreach (['CREATE TABLE invalid (d TIME(7))', 'ALTER TABLE t ADD d DATETIME(7)', 'ALTER TABLE t ADD d TIMESTAMP(7)'] as $sql) {
            try {
                $db->query($sql);
                self::fail($sql);
            } catch (QueryException $e) {
                self::assertSame([1426, '42000', "Too-big precision 7 specified for 'd'. Maximum is 6."], [$e->errno, $e->sqlState, $e->getMessage()]);
            }
        }
        foreach ([
            "'9999-12-31 23:59:59.9995','2024-01-01',NULL" => [1441, '22008'],
            "'2024-01-01','2038-01-19 03:14:08',NULL" => [1292, '22007'],
            "'2024-01-01','1970-01-01 00:00:00.99',NULL" => [1292, '22007'],
            "'2024-01-01','2024-01-01','1969-12-31 23:59:59'" => [1292, '22007'],
            "'0000-00-00','2024-01-01',NULL" => [1292, '22007'],
            "'2024-01-00','2024-01-01',NULL" => [1292, '22007'],
        ] as $row => $error) {
            try {
                $db->query("INSERT INTO t VALUES (1,'2024-01-01','2024-01-01',NULL),(2,$row)");
                self::fail($row);
            } catch (QueryException $e) {
                self::assertSame($error, [$e->errno, $e->sqlState], $row);
            }
        }
        $db->query("INSERT IGNORE INTO t VALUES (1,'9999-12-31 23:59:59.9995','2038-01-19 03:14:08',NULL),(2,NULL,NULL,NULL)");
        $db->query('INSERT IGNORE INTO t (id) VALUES (3)');
        $db->query("SET sql_mode='STRICT_TRANS_TABLES'");
        $db->query("INSERT INTO t VALUES (4,'2024-00-01 02:03:04.5678','0000-00-00',NULL),(5,0,'1970-01-01 00:00:01',NULL),"
            . " (6,'9999-12-31 23:59:59.99949','2038-01-19 03:14:07.999999',NULL)");
        $zero = ['0000-00-00 00:00:00.000', '0000-00-00 00:00:00.000000'];
        self::assertSame([
            $zero, $zero, $zero,
            ['2024-00-01 02:03:04.568', $zero[1]],
            [$zero[0], '1970-01-01 00:00:01.000000'],
            ['9999-12-31 23:59:59.999', '2038-01-19 03:14:07.999999'],
        ], $db->query('SELECT dt,ts FROM t ORDER BY id')->rows);

        $db->query('CREATE TABLE raw_dates (v VARCHAR(30))');
        $db->query("INSERT INTO raw_dates VALUES ('2024-02-29 23:59:59'),('2023-02-29 12:34:56'),('2024-12-31 24:00:00'),('2040-01-01 00:00:00')");
        $db->query('CREATE TABLE copied (d DATETIME, dt DATETIME(2), ts TIMESTAMP(1) NULL)');
        $db->query('INSERT IGNORE INTO copied SELECT v,v,v FROM raw_dates');
        $invalid = ['0000-00-00 00:00:00', '0000-00-00 00:00:00.00', '0000-00-00 00:00:00.0'];
        self::assertSame([
            $invalid, $invalid,
            ['2024-02-29 23:59:59', '2024-02-29 23:59:59.00', '2024-02-29 23:59:59.0'],
            ['2040-01-01 00:00:00', '2040-01-01 00:00:00.00', $invalid[2]],
        ], $db->query('SELECT * FROM copied ORDER BY d')->rows);
    }

    public function testADateWrittenWithDecimals(): void
    {
        $engine = self::engine();
        $engine->query('CREATE TABLE u (id INT, day DATE, made DATETIME)');
        $engine->query("INSERT INTO u VALUES (1, '1999-06-01', '1999-06-01 08:00:00'), (2, '2024-01-05', '2024-01-05 10:20:30'), (3, 20240229.0, 20240229.5)");
        foreach (['made >= 20240106.0', 'day > 240105.0', 'made > 2.0240106e7', "day = '2024-02-29'", "made = '2024-02-29'"] as $condition) {
            self::assertEquals([[3]], $engine->query("SELECT id FROM u WHERE $condition")->rows, $condition);
        }
    }

    public function testATemporaryTableIsForgottenWithItsTransaction(): void
    {
        $engine = self::engine();
        $engine->query('CREATE TABLE t (id INT, price DECIMAL(8,1), day DATE)');
        foreach (['ROLLBACK', 'ROLLBACK TO SAVEPOINT s'] as $i => $rollback) {
            $engine->query('START TRANSACTION');
            $engine->query('SAVEPOINT s');
            $engine->query('CREATE TEMPORARY TABLE t (id INT, price DECIMAL(8,3), day VARCHAR(9))');
            $engine->query("INSERT INTO t VALUES ($i, 1.2645, 20240105)");
            self::assertEquals([[$i, 1.265, '20240105']], $engine->query('SELECT * FROM t WHERE day > 5')->rows);
            $engine->query($rollback);

            $engine->query("INSERT INTO t (id, price, day) VALUES ($i, 1.2645, 20240105)");
            self::assertEquals([[$i, 1.3, '2024-01-05']], $engine->query("SELECT * FROM t WHERE id = $i AND day = 20240105")->rows);
        }
    }

    public function testSchemaChangesAreNoticed(): void
    {
        $engine = self::withUsers();
        $engine->query("INSERT INTO mdl_user (name) VALUES ('ana')");
        $engine->query('ALTER TABLE mdl_user MODIFY note LONGBLOB');
        $engine->query("INSERT INTO mdl_user (name, note) VALUES ('luis', 'x')");

        self::assertSame(['direct' => 1, 'translated' => 3, 'canned' => 0], $engine->stats());
    }

    /** @return iterable<string, array{string}> */
    public static function schemaStatementProvider(): iterable
    {
        yield 'create' => ['CREATE TABLE other (id INT)'];
        yield 'drop' => ['DROP TABLE IF EXISTS other'];
        yield 'truncate' => ['TRUNCATE TABLE mdl_user'];
        yield 'rename' => ['RENAME TABLE mdl_user TO mdl_user'];
        yield 'lowercase alter' => ['alter table mdl_user add extra INT'];
    }

    #[DataProvider('schemaStatementProvider')]
    public function testEverySchemaStatementForgetsWhatIsKnownAboutTables(string $statement): void
    {
        $engine = self::withUsers();
        $engine->query("INSERT INTO mdl_user (name) VALUES ('ana')");
        $engine->pdo()->exec("UPDATE _wp_sqlite_mysql_information_schema_columns SET data_type = 'blob' WHERE column_name = 'name'");
        $engine->query("INSERT INTO mdl_user (name) VALUES ('luis')");
        self::assertSame(2, $engine->stats()['direct'], 'Table facts are remembered between statements.');

        try {
            $engine->query($statement);
        } catch (QueryException) {
            // Renaming a table to itself fails, after the engine has seen it.
        }
        try {
            $engine->query("INSERT INTO mdl_user (name) VALUES ('eva')");
        } catch (QueryException) {
            // The translator writes bytes, and the column has text.
        }

        self::assertSame(2, $engine->stats()['direct']);
    }

    public function testADroppedTableFreesTheNamesOfItsConstraints(): void
    {
        $engine = self::engine();
        $engine->query('CREATE TABLE p (id INT NOT NULL, PRIMARY KEY (id)) ENGINE = InnoDB');
        $child = 'CREATE TABLE c (id INT NOT NULL, pid INT NOT NULL, PRIMARY KEY (id),'
            . ' CONSTRAINT c_pid FOREIGN KEY (pid) REFERENCES p (id) ON DELETE CASCADE, CONSTRAINT c_positive CHECK (id > 0)) ENGINE = InnoDB';
        $engine->query($child);
        $engine->query('CREATE TABLE keeper (id INT NOT NULL, pid INT NOT NULL, PRIMARY KEY (id),'
            . ' CONSTRAINT keeper_pid FOREIGN KEY (pid) REFERENCES p (id), CONSTRAINT keeper_positive CHECK (id > 0)) ENGINE = InnoDB');

        $engine->query('DROP TABLE c');
        $engine->query($child);

        $engine->query('INSERT INTO p (id) VALUES (1)');
        $engine->query('INSERT INTO c (id, pid) VALUES (5, 1)');
        self::assertSame([[5, 1]], $engine->query('SELECT id, pid FROM c')->rows);
        self::assertStringContainsString('CONSTRAINT `c_pid` FOREIGN KEY (`pid`) REFERENCES `p` (`id`) ON DELETE CASCADE', (string) $engine->query('SHOW CREATE TABLE c')->rows[0][1]);
        // The constraints of the other tables are still there.
        $keeper = (string) $engine->query('SHOW CREATE TABLE keeper')->rows[0][1];
        self::assertStringContainsString('CONSTRAINT `keeper_pid` FOREIGN KEY (`pid`) REFERENCES `p` (`id`)', $keeper);
        self::assertStringContainsString('CONSTRAINT `keeper_positive` CHECK', $keeper);
        self::assertStringContainsString('PRIMARY KEY (`id`)', $keeper);
    }

    public function testRenamingATableKeepsTheRowsThatReferenceIt(): void
    {
        foreach ([true, false] as $passthrough) {
            $engine = self::engine(['passthrough' => $passthrough]);
            $engine->query('CREATE TABLE p (id INT NOT NULL, boss INT DEFAULT NULL, PRIMARY KEY (id),'
                . ' CONSTRAINT p_boss FOREIGN KEY (boss) REFERENCES p (id) ON DELETE SET NULL) ENGINE = InnoDB');
            $engine->query('CREATE TABLE c (id INT NOT NULL, pid INT NOT NULL, alt INT DEFAULT NULL, PRIMARY KEY (id),'
                . ' CONSTRAINT c_pid FOREIGN KEY (pid) REFERENCES p (id) ON DELETE CASCADE,'
                . ' CONSTRAINT c_alt FOREIGN KEY (alt) REFERENCES p (id) ON DELETE SET NULL) ENGINE = InnoDB');
            $engine->query('CREATE TABLE other (id INT NOT NULL, cid INT NOT NULL, PRIMARY KEY (id),'
                . ' CONSTRAINT other_cid FOREIGN KEY (cid) REFERENCES c (id)) ENGINE = InnoDB');
            $engine->query('INSERT INTO p (id, boss) VALUES (1, NULL), (2, 1)');
            $engine->query('INSERT INTO c (id, pid, alt) VALUES (10, 1, NULL), (11, 1, NULL), (12, 2, 1)');
            $engine->query('INSERT INTO other (id, cid) VALUES (100, 12)');

            $engine->query('ALTER TABLE p RENAME TO p2');

            $side = $passthrough ? 'direct' : 'translated';
            self::assertSame([[10, 1], [11, 1], [12, 2]], $engine->query('SELECT id, pid FROM c ORDER BY id')->rows, $side);
            self::assertSame([[1, null], [2, 1]], $engine->query('SELECT id, boss FROM p2 ORDER BY id')->rows, $side);
            self::assertSame([[100, 12]], $engine->query('SELECT id, cid FROM other')->rows, $side);
            $definition = (string) $engine->query('SHOW CREATE TABLE c')->rows[0][1];
            self::assertStringContainsString('CONSTRAINT `c_pid` FOREIGN KEY (`pid`) REFERENCES `p2` (`id`) ON DELETE CASCADE', $definition, $side);
            self::assertStringContainsString('CONSTRAINT `c_alt` FOREIGN KEY (`alt`) REFERENCES `p2` (`id`) ON DELETE SET NULL', $definition, $side);
            self::assertStringContainsString(
                'CONSTRAINT `p_boss` FOREIGN KEY (`boss`) REFERENCES `p2` (`id`) ON DELETE SET NULL',
                (string) $engine->query('SHOW CREATE TABLE p2')->rows[0][1],
                $side,
            );
            self::assertStringContainsString('REFERENCES `c` (`id`)', (string) $engine->query('SHOW CREATE TABLE other')->rows[0][1], $side);

            // The constraints still work, and against the renamed table.
            self::assertSame(1, (int) $engine->pdo()->query('PRAGMA foreign_keys')->fetchColumn(), $side);
            try {
                $engine->query('INSERT INTO c (id, pid) VALUES (13, 99)');
                self::fail('A row without a parent must be refused: ' . $side);
            } catch (QueryException $e) {
                self::assertSame('23000', $e->sqlState, $side);
            }
            $engine->query('DELETE FROM p2 WHERE id = 1');
            self::assertSame([[12, 2, null]], $engine->query('SELECT id, pid, alt FROM c')->rows, $side);
            self::assertSame([[2, null]], $engine->query('SELECT id, boss FROM p2')->rows, $side);
        }
    }

    public function testATableThatDoesNotExistCannotBeRenamed(): void
    {
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage("Table 'mdl_nobody' doesn't exist");

        self::withUsers()->query('RENAME TABLE mdl_nobody TO mdl_person');
    }

    public function testARenameThatFailsLeavesTheForeignKeysOn(): void
    {
        $engine = self::withUsers();
        $engine->query('CREATE TABLE mdl_person (id INT NOT NULL, PRIMARY KEY (id)) ENGINE = InnoDB');

        try {
            $engine->query('RENAME TABLE mdl_user TO mdl_person');
            self::fail('The new name is taken.');
        } catch (QueryException) {
            self::assertSame(1, (int) $engine->pdo()->query('PRAGMA foreign_keys')->fetchColumn());
        }
        self::assertSame([[0]], $engine->query('SELECT COUNT(*) FROM mdl_user')->rows);
    }

    public function testTwoDashesWithoutASpaceAreNotAComment(): void
    {
        foreach ([true, false] as $passthrough) {
            $side = $passthrough ? 'direct' : 'translated';
            $engine = self::withUsers(['passthrough' => $passthrough]);
            $engine->query("INSERT INTO mdl_user (name, age) VALUES ('one', 30), ('two', 31), ('three', 40)");

            self::assertSame([[8]], $engine->query('SELECT 5--3')->rows, $side);
            self::assertSame([['three']], $engine->query('SELECT name FROM mdl_user WHERE age > id--35 ORDER BY id')->rows, $side);
            // Without the rest of the condition these would touch every row.
            self::assertSame(0, $engine->query('DELETE FROM mdl_user WHERE age > id--35 AND id = 1')->affectedRows, $side);
            self::assertSame(1, $engine->query('UPDATE mdl_user SET age = age--1 WHERE id = 3')->affectedRows, $side);
            self::assertSame([[30], [31], [41]], $engine->query('SELECT age FROM mdl_user ORDER BY id')->rows, $side);
        }
    }

    /** @return iterable<string, array{string, list<list<mixed>>}> */
    public static function patternProvider(): iterable
    {
        yield 'a call around the pattern' => [
            "SELECT name FROM mdl_user WHERE LOWER(name) LIKE LOWER('User|_1@Example.com') COLLATE utf8mb4_bin ESCAPE '|'",
            [['User_1@Example.com']],
        ];
        yield 'a pattern put together' => ["SELECT name FROM mdl_user WHERE name LIKE CONCAT('user|_', '%') ESCAPE '|'", [['User_1@Example.com']]];
        yield 'a pattern in a column' => ["SELECT name FROM mdl_user WHERE name LIKE note ESCAPE '|' ORDER BY id", [['User_1@Example.com']]];
        yield 'not like' => ["SELECT name FROM mdl_user WHERE name NOT LIKE LOWER('USER|_%') ESCAPE '|' ORDER BY id", [['UserX1@example.com'], ['50%']]];
        yield 'an escaped escape character' => ["SELECT name FROM mdl_user WHERE CONCAT(name, '|x') LIKE CONCAT('50|%', '||x') ESCAPE '|'", [['50%']]];
        yield 'a backslash that is not an escape' => ["SELECT name FROM mdl_user WHERE CONCAT('a\\\\', name) LIKE CONCAT('a\\\\', '50|%') ESCAPE '|'", [['50%']]];
    }

    /** @param list<list<mixed>> $expected */
    #[DataProvider('patternProvider')]
    public function testLikeWithAnEscapeCharacterAndAPatternThatIsNotALiteral(string $statement, array $expected): void
    {
        foreach ([true, false] as $passthrough) {
            $engine = self::withUsers(['passthrough' => $passthrough]);
            $engine->query("INSERT INTO mdl_user (name, note) VALUES ('User_1@Example.com', 'user|_1%'), ('UserX1@example.com', 'x'), ('50%', NULL)");

            self::assertSame($expected, $engine->query($statement)->rows, $passthrough ? 'direct' : 'translated');
        }
    }

    /** @return iterable<string, array{string}> */
    public static function renameProvider(): iterable
    {
        yield 'rename table' => ["  rename   table `mdl_user`\n TO mdl_person ;"];
        yield 'rename table unquoted' => ['RENAME TABLE mdl_user TO `mdl_person`'];
        yield 'alter table rename to' => ['ALTER TABLE mdl_user RENAME TO mdl_person'];
        yield 'alter table rename as' => ['alter table `mdl_user` rename as `mdl_person`;'];
        yield 'alter table rename' => ['ALTER TABLE mdl_user RENAME mdl_person'];
    }

    #[DataProvider('renameProvider')]
    public function testTablesCanBeRenamed(string $statement): void
    {
        $engine = self::withUsers();
        $engine->query("INSERT INTO mdl_user (name, age) VALUES ('ana', 30), ('luis', 41)");

        $result = $engine->query($statement);

        self::assertFalse($result->hasRows);
        self::assertSame([[1, 'ana', 30], [2, 'luis', 41]], $engine->query('SELECT id, name, age FROM mdl_person ORDER BY id')->rows);
        self::assertSame([['mdl_person']], $engine->query('SHOW TABLES')->rows);
        self::assertSame(3, $engine->query("INSERT INTO mdl_person (name) VALUES ('eva')")->insertId);
        try {
            $engine->query("INSERT INTO mdl_person (name) VALUES ('eva')");
            self::fail('The unique key must be renamed with the table.');
        } catch (QueryException $e) {
            self::assertSame('23000', $e->sqlState);
        }
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage("Table 'mdl_user' doesn't exist");
        $engine->query('SELECT name FROM mdl_user');
    }

    public function testRenamingAMissingTableFails(): void
    {
        $engine = self::withUsers();

        try {
            $engine->query('RENAME TABLE nope TO other');
            self::fail('A missing table cannot be renamed.');
        } catch (QueryException $e) {
            self::assertSame(1146, $e->errno);
        }
        self::assertSame([['mdl_user']], $engine->query('SHOW TABLES')->rows);
    }

    public function testAFailedRenameLeavesNoHalfMadeTable(): void
    {
        $engine = self::withUsers();
        $engine->query("INSERT INTO mdl_user (name) VALUES ('ana')");
        // Make the copy fail after the new table exists.
        $engine->pdo()->exec('CREATE TRIGGER block_copy BEFORE INSERT ON mdl_user BEGIN SELECT 1; END');
        $engine->pdo()->exec('DROP TABLE mdl_user');

        try {
            $engine->query('RENAME TABLE mdl_user TO mdl_person');
            self::fail('The copy must fail.');
        } catch (QueryException) {
        }

        self::assertSame([], $engine->pdo()->query("SELECT name FROM sqlite_master WHERE name = 'mdl_person'")->fetchAll());
    }

    public function testNonStrictModeWritesThroughTheTranslator(): void
    {
        $engine = self::withUsers();
        $engine->query("SET SESSION sql_mode = ''");
        $engine->query("INSERT INTO mdl_user (name) VALUES ('ana')");
        $engine->query('SELECT name FROM mdl_user');
        $engine->query("SET SESSION sql_mode = 'STRICT_ALL_TABLES'");
        $engine->query("INSERT INTO mdl_user (name) VALUES ('luis')");
        $engine->query("SET SESSION sql_mode = 'STRICT_TRANS_TABLES'");
        $engine->query("INSERT INTO mdl_user (name) VALUES ('eva')");

        self::assertSame(['direct' => 3, 'translated' => 5, 'canned' => 0], $engine->stats());
    }

    /** @return iterable<string, array{string, list<list<mixed>>, int}> */
    public static function initialLexicalModeProvider(): iterable
    {
        yield 'ansi quotes' => ['ANSI_QUOTES', [['3.5000']], 0];
        yield 'pipes that join strings' => ['STRICT_ALL_TABLES,PIPES_AS_CONCAT', [['3.5000']], 0];
        yield 'both, by the name of the two' => ['ansi', [['3.5000']], 0];
        yield 'a mode that reads the literals as always' => ['STRICT_ALL_TABLES', [['3.5000']], 1];
    }

    /**
     * @param list<list<mixed>> $rows
     */
    #[DataProvider('initialLexicalModeProvider')]
    public function testAModeThatChangesHowLiteralsAreReadCountsBeforeTheTranslatorIsLoaded(string $mode, array $rows, int $direct): void
    {
        $first = self::engine();
        $first->query('CREATE TABLE z (a INT, b INT)');
        $first->query('INSERT INTO z VALUES (7, 2)');
        $engine = new Engine($first->pdo(), static fn (\PDO $pdo): \WP_MySQL_On_SQLite => new \WP_MySQL_On_SQLite('mysql-on-sqlite:path=:memory:;dbname=moodle', null, null, ['sqlite_pdo' => $pdo]), ['sql_mode' => $mode]);

        self::assertSame($rows, $engine->query('SELECT a / b FROM z')->rows);
        self::assertSame($direct, $engine->stats()['direct']);
        $engine->query('SHOW TABLES');
        self::assertSame($rows, $engine->query('SELECT a / b FROM z')->rows);
    }

    /** @return iterable<string, array{string}> */
    public static function lexicalModeProvider(): iterable
    {
        yield 'ansi quotes' => ['ANSI_QUOTES'];
        yield 'pipes that join strings' => ['PIPES_AS_CONCAT'];
    }

    #[DataProvider('lexicalModeProvider')]
    public function testModesThatChangeHowLiteralsAreReadDisablePassthrough(string $mode): void
    {
        $engine = self::withUsers();
        $engine->query("SET SESSION sql_mode = 'STRICT_ALL_TABLES,$mode'");
        $engine->query('SELECT name FROM mdl_user');
        $engine->query("SET SESSION sql_mode = 'STRICT_ALL_TABLES'");
        $engine->query('SELECT name FROM mdl_user');

        self::assertSame(['direct' => 1, 'translated' => 4, 'canned' => 0], $engine->stats());
    }

    public function testAnsiModesOnlyLeaveAmbiguousSelectsToTheTranslator(): void
    {
        $db = self::engine();
        $db->query('CREATE TABLE ratios (n INT, d INT, label VARCHAR(8), price DECIMAL(8,2))');
        $db->query("INSERT INTO ratios VALUES (7, 2, 'Ana', 1.50)");
        $schema = (fn () => $this->schema)->call($db);
        foreach (['ANSI_QUOTES', 'PIPES_AS_CONCAT', 'ANSI'] as $mode) {
            $db->query("SET SESSION sql_mode = '$mode'");
            $db->query('SELECT label FROM ratios');
            self::assertSame([], $schema->plain);
            $sql = "  select n/d, n DIV d, CONCAT('val:',price), '||' FROM ratios";
            $expected = [['3.5000', 3, 'val:1.50', '||']];
            self::assertSame($expected, $db->query($sql)->rows);
            self::assertSame($expected, iterator_to_array($db->cursor($sql)));
            self::assertSame([[$mode === 'PIPES_AS_CONCAT' ? 'label' : 'Ana']], $db->query('SELECT "label" FROM ratios')->rows);
            self::assertSame([[$mode === 'ANSI_QUOTES' ? 1 : '10']], $db->query('SELECT 1 || 0')->rows);
        }
        $db->query("SET SESSION sql_mode = 'PIPES_AS_CONCAT'");
        self::assertSame([['text', '1.50']], $db->query('SELECT "text", price FROM ratios')->rows);
        $db->query("SET SESSION sql_mode = 'ANSI_QUOTES'");
        self::assertSame([['Ana']], $db->query('SELECT "label" FROM ratios')->rows);
        $db->query("SET SESSION sql_mode = ''");
        self::assertSame([['label']], $db->query('SELECT "label" FROM ratios')->rows);
    }

    public function testInitialSqlModeIsAppliedWhenTheTranslatorStarts(): void
    {
        $engine = self::withUsers(['sql_mode' => '']);
        $engine->query("INSERT INTO mdl_user (name) VALUES ('ana')");

        self::assertSame(0, $engine->stats()['direct']);
        self::assertSame([['']], $engine->query('SELECT @@sql_mode')->rows);
    }

    public function testLiteralsAreStoredTheSameOnBothPaths(): void
    {
        $values = ["it's", 'back\\slash', "line\nbreak", 'quote"double', 'tab' . "\t", 'ñandú €', '100%_done', ''];
        $direct = self::withUsers();
        $translated = self::withUsers(['passthrough' => false]);

        foreach ([$direct, $translated] as $engine) {
            foreach ($values as $i => $value) {
                $escaped = strtr($value, ['\\' => '\\\\', "'" => "\\'", "\n" => '\\n', "\t" => '\\t']);
                $engine->query("INSERT INTO mdl_user (name, note) VALUES ('n$i', '$escaped')");
            }
        }

        $expected = array_map(static fn (string $v): array => [$v], $values);
        self::assertSame($expected, $direct->query('SELECT note FROM mdl_user ORDER BY id')->rows);
        self::assertSame($expected, $translated->query('SELECT note FROM mdl_user ORDER BY id')->rows);
        self::assertSame(count($values) + 1, $direct->stats()['direct']);
    }

    /** @return iterable<string, array{string}> */
    public static function equivalenceProvider(): iterable
    {
        $statements = [
            "INSERT INTO mdl_user (name, note, score, age) VALUES ('ana', 'First', 1.5, 30)",
            "INSERT INTO mdl_user (name, note, score, age) VALUES ('Luis', NULL, '2.25', '41'), ('eva', 'x', 3, NULL)",
            'INSERT INTO mdl_user (name, age) VALUES (123, 7.9)',
            "INSERT INTO mdl_user (name) VALUES ('ana')",
            "UPDATE mdl_user SET age = age + 1, note = 'changed' WHERE name = 'ANA'",
            "UPDATE mdl_user SET score = '9.5' WHERE id IN (2, 3)",
            "UPDATE mdl_user SET name = 'eva' WHERE id = 1",
            'SELECT * FROM mdl_user ORDER BY id',
            "SELECT id, name FROM mdl_user WHERE name = 'luis'",
            "SELECT id FROM mdl_user WHERE name = 'luis' COLLATE utf8mb4_bin",
            "SELECT id FROM mdl_user WHERE name LIKE 'L%' ORDER BY id",
            "SELECT id FROM mdl_user WHERE note LIKE '%\\\\_%' ESCAPE '\\\\'",
            "SELECT id FROM mdl_user WHERE age = '31'",
            'SELECT id FROM mdl_user WHERE name = 123',
            'SELECT COUNT(*), SUM(age), MAX(score), MIN(name), AVG(age) FROM mdl_user',
            "SELECT COUNT('x') FROM mdl_user WHERE age IS NOT NULL",
            'SELECT age, COUNT(*) c FROM mdl_user GROUP BY age HAVING COUNT(*) >= 1 ORDER BY age',
            "SELECT COALESCE(note, 'none') n, LOWER(name) l, UPPER(name) u, LENGTH(name) len FROM mdl_user ORDER BY id",
            'SELECT u.id, v.name FROM mdl_user u JOIN mdl_user v ON v.id = u.id + 1 ORDER BY u.id',
            'SELECT id FROM mdl_user WHERE id IN (SELECT MAX(id) FROM mdl_user)',
            'SELECT DISTINCT age FROM mdl_user ORDER BY age DESC LIMIT 1, 2',
            'SELECT name FROM mdl_user ORDER BY name',
            'SELECT 7 / 2 a, 7 % 2 b, 1 + 1 c, 2.5 * 2 d',
            "SELECT 'a' = 'A' x, 'abc' < 'abd' y, NULL IS NULL z",
            "SELECT CASE WHEN age > 35 THEN 'old' ELSE 'young' END k FROM mdl_user ORDER BY id",
            "DELETE FROM mdl_user WHERE name = 'LUIS'",
            'DELETE FROM mdl_user WHERE id = 99',
            'SELECT id, name, note, score, age FROM mdl_user ORDER BY id',
            'DELETE FROM mdl_user',
            'SELECT COUNT(*) FROM mdl_user',
        ];
        foreach ($statements as $i => $statement) {
            yield sprintf('%02d %s', $i, substr($statement, 0, 50)) => [$statement];
        }
    }

    /**
     * Both engines replay the same history; the statement under test must then
     * give the same answer whether it goes straight to SQLite or is translated.
     */
    #[DataProvider('equivalenceProvider')]
    public function testDirectAndTranslatedAnswersAreIdentical(string $statement): void
    {
        $direct = self::withUsers();
        $translated = self::withUsers(['passthrough' => false]);
        $outcomes = [];

        foreach ([$direct, $translated] as $engine) {
            $outcome = null;
            foreach (self::equivalenceProvider() as [$previous]) {
                try {
                    $result = $engine->query($previous);
                    $outcome = [$result->columns, $result->rows, $result->affectedRows, $result->insertId, $result->hasRows];
                } catch (QueryException $e) {
                    $outcome = ['error', $e->sqlState, $e->errno, $e->getMessage()];
                }
                if ($previous === $statement) {
                    break;
                }
            }
            $outcomes[] = $outcome;
        }

        self::assertSame($outcomes[1], $outcomes[0]);
        self::assertGreaterThan(0, $direct->stats()['direct']);
    }

    /** @return iterable<string, array{string, list<list<mixed>>}> */
    public static function backslashEscapeProvider(): iterable
    {
        yield 'only clause' => ["SELECT name FROM mdl_user WHERE note LIKE '100\\\\%%' ESCAPE '\\\\' ORDER BY id", [['a'], ['c']]];
        yield 'lowercase' => ["SELECT name FROM mdl_user WHERE note like '%\\\\_x' escape  '\\\\'", [['b']]];
        yield 'two clauses' => ["SELECT name FROM mdl_user WHERE note LIKE '100\\\\%%' ESCAPE '\\\\' AND name LIKE 'c%' ESCAPE '\\\\'", [['c']]];
        yield 'with other literals' => ["SELECT CONCAT(name, 'it''s', '\\\\') FROM mdl_user WHERE note LIKE '100\\\\%%' ESCAPE '\\\\' AND name <> 'c'", [["ait's\\"]]];
        yield 'backslash that is not an escape clause' => ["SELECT name FROM mdl_user WHERE note = '\\\\' OR name = 'escape' OR note LIKE 'a\\\\_x'", [['b']]];
    }

    /** @param list<list<mixed>> $expected */
    #[DataProvider('backslashEscapeProvider')]
    public function testExplicitBackslashEscapeSurvivesTheTranslator(string $statement, array $expected): void
    {
        foreach ([true, false] as $passthrough) {
            $engine = self::withUsers(['passthrough' => $passthrough]);
            $engine->query("INSERT INTO mdl_user (name, note) VALUES ('a', '100% sure'), ('b', 'a_x'), ('c', '100%'), ('d', '1000')");

            self::assertSame($expected, $engine->query($statement)->rows, $passthrough ? 'direct' : 'translated');
        }
    }

    /** @return iterable<string, array{string, list<list<mixed>>}> */
    public static function mysqlOnlyProvider(): iterable
    {
        yield 'offset without limit' => ['SELECT name FROM mdl_user ORDER BY id LIMIT 2, 18446744073709551615', [['ÖNE'], ['Two']]];
        yield 'bitwise xor' => ['SELECT ((10) ^ (3)) AS res, age ^ 1, 4611686018427387904 ^ 1 FROM mdl_user WHERE id = 1', [[9, 31, 4611686018427387905]]];
        yield 'position' => ["SELECT POSITION(('ood') IN ('Moodle')), POSITION('x' IN name) FROM mdl_user WHERE id = 1", [[2, 0]]];
        yield 'group concat with separator' => [
            "SELECT GROUP_CONCAT(name ORDER BY id DESC SEPARATOR ' / ') FROM mdl_user WHERE id < 3",
            [['öne / one']],
        ];
        yield 'aggregate compared with a number in a string' => [
            "SELECT COUNT(*) FROM mdl_user GROUP BY note HAVING COUNT(*) > '3' AND COUNT(*) < '10' AND SUM(age) = '126'",
            [[4]],
        ];
        yield 'case compared with a number in a string' => [
            "SELECT name FROM mdl_user WHERE CASE WHEN age < 32 THEN 32 ELSE age END < '33' ORDER BY id",
            [['one'], ['öne'], ['ÖNE']],
        ];
        yield 'large numbers compared with a number in a string' => [
            "SELECT COUNT(*) FROM mdl_user WHERE (age + 9007199254740962) = '9007199254740993'",
            [[1]],
        ];
        yield 'arithmetic compared with a number in a string' => [
            "SELECT name FROM mdl_user WHERE age + id > '33' AND age * 2 < '66' AND 100 - age >= '68' AND id+age <> '0' ORDER BY id",
            [['ÖNE']],
        ];
        yield 'arithmetic on a call compared with a number in a string' => [
            "SELECT name FROM mdl_user WHERE LENGTH(name) * 10 + id = '34' OR 2 * (age - 30) = '4' ORDER BY id",
            [['ÖNE'], ['Two']],
        ];
        yield 'a negative value compared with a number in a string' => [
            "SELECT name FROM mdl_user WHERE -age < '-32' OR (- age > '-31')",
            [['one'], ['Two']],
        ];
        yield 'an alias in having compared with a number in a string' => [
            "SELECT note, COUNT(*) AS cnt FROM mdl_user GROUP BY note HAVING cnt > '3' AND `cnt` <= '4'",
            [[null, 4]],
        ];
        yield 'a column of a subquery compared with a number in a string' => [
            "SELECT x.cnt FROM (SELECT COUNT(*) AS cnt FROM mdl_user) x WHERE x.cnt > '3' AND x.`cnt` < '10'",
            [[4]],
        ];
        yield 'a column of a joined subquery compared with a number in a string' => [
            "SELECT u.name FROM mdl_user u JOIN (SELECT MAX(age) top FROM mdl_user) AS m ON m.top >= '33' WHERE u.age = m.top AND m.top < '100'",
            [['Two']],
        ];
        yield 'an alias of a subquery compared with a number in a string' => [
            "SELECT total FROM (SELECT age + id AS total, CASE WHEN age > 31 THEN 1 ELSE 0 END old FROM mdl_user) x WHERE total > '33' AND old = '1' AND total < '37'",
            [[35]],
        ];
        yield 'text expression compared with digits' => [
            "SELECT COUNT(*) FROM mdl_user WHERE COALESCE(note, '007') = '7' OR CONCAT(age, '') = '30'",
            [[1]],
        ];
        yield 'distinct group concat' => [
            "SELECT GROUP_CONCAT(DISTINCT LOWER(name) ORDER BY LOWER(name) DESC SEPARATOR '<,>') FROM mdl_user",
            [['öne<,>two<,>one']],
        ];
        yield 'group concat without order' => ["SELECT GROUP_CONCAT(age SEPARATOR '-') FROM mdl_user WHERE id = 1", [['30']]];
        yield 'case sensitive like' => ["SELECT name FROM mdl_user WHERE name LIKE '%n%' COLLATE utf8mb4_bin ESCAPE '\\\\' ORDER BY id", [['one'], ['öne']]];
        yield 'like with another escape character' => ["SELECT name FROM mdl_user WHERE name LIKE 'o|%n%' ESCAPE '|' OR name LIKE 'tw|o' ESCAPE '|'", [['Two']]];
        yield 'case sensitive like with another escape character' => [
            "SELECT name FROM mdl_user WHERE name LIKE '%|N%' COLLATE utf8mb4_bin ESCAPE '|'",
            [['ÖNE']],
        ];
        yield 'case insensitive like' => ["SELECT name FROM mdl_user WHERE name LIKE 't%' ESCAPE '\\\\'", [['Two']]];
        yield 'case sensitive not like' => ["SELECT name FROM mdl_user WHERE name NOT LIKE '%n%' COLLATE utf8mb4_bin ORDER BY id", [['ÖNE'], ['Two']]];
        yield 'case sensitive regexp' => ["SELECT name FROM mdl_user WHERE name COLLATE utf8mb4_bin REGEXP 'e$' ORDER BY id", [['one'], ['öne']]];
        yield 'case insensitive regexp' => ["SELECT name FROM mdl_user WHERE name REGEXP '^t'", [['Two']]];
        yield 'case sensitive not regexp' => ["SELECT name FROM mdl_user WHERE name COLLATE utf8mb4_bin NOT REGEXP 'e$' ORDER BY id", [['ÖNE'], ['Two']]];
        yield 'unicode lower' => ["SELECT name FROM mdl_user WHERE LOWER(name) COLLATE utf8mb4_bin = LOWER('ÖNE') ORDER BY id", [['öne'], ['ÖNE']]];
        yield 'unicode upper' => ['SELECT UPPER(name) FROM mdl_user WHERE id = 2', [['ÖNE']]];
    }

    /** @param list<list<mixed>> $expected */
    #[DataProvider('mysqlOnlyProvider')]
    public function testMysqlConstructsThatNeedHelp(string $statement, array $expected): void
    {
        foreach ([true, false] as $passthrough) {
            $engine = self::withUsers(['passthrough' => $passthrough]);
            $engine->query("INSERT INTO mdl_user (name, age) VALUES ('one', 30), ('öne', 31), ('ÖNE', 32), ('Two', 33)");

            self::assertSame($expected, $engine->query($statement)->rows, $passthrough ? 'direct' : 'translated');
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function brokenRowProvider(): iterable
    {
        yield 'malformed JSON' => ["SELECT id, JSON_EXTRACT(note, '$.a') FROM mdl_user ORDER BY id", 'malformed JSON'];
        yield 'integer overflow' => ['SELECT name, SUM(id) FROM mdl_user GROUP BY name ORDER BY name', 'integer overflow'];
    }

    /** Before PHP 8.5, PDO gives the rows it read until then and says nothing. */
    #[DataProvider('brokenRowProvider')]
    public function testAnErrorInTheMiddleOfTheRowsIsAnError(string $statement, string $message): void
    {
        foreach ([true, false] as $passthrough) {
            $engine = self::engine(['passthrough' => $passthrough]);
            $engine->query('CREATE TABLE mdl_user (id BIGINT, name VARCHAR(10), note LONGTEXT)');
            $engine->query("INSERT INTO mdl_user (id, name, note) VALUES (1, 'a', '{\"a\": 1}'), (9223372036854775807, 'b', 'bad'), (9223372036854775807, 'b', '{}')");

            try {
                $engine->query($statement);
                self::fail('The rows are not complete.');
            } catch (QueryException $e) {
                self::assertStringContainsString($message, $e->getMessage());
                self::assertSame('HY000', $e->sqlState);
            }
        }
    }

    public function testTotalsOfAGroupingAreRefused(): void
    {
        foreach ([true, false] as $passthrough) {
            $engine = self::withUsers(['passthrough' => $passthrough]);
            foreach (['WITH  ROLLUP', 'with rollup'] as $rollup) {
                try {
                    $engine->query("SELECT name, COUNT(*) FROM mdl_user WHERE note <> 'with rollup' GROUP BY name " . $rollup);
                    self::fail('Without the totals the answer is wrong.');
                } catch (QueryException $e) {
                    self::assertSame(1235, $e->errno);
                    self::assertSame('42000', $e->sqlState);
                    self::assertStringContainsString("'WITH ROLLUP'", $e->getMessage());
                }
            }
            self::assertSame([], $engine->query("SELECT name FROM mdl_user WHERE note = 'with rollup'")->rows);
        }
    }

    public function testPipesAreOrUnlessTheModeSaysOtherwise(): void
    {
        $engine = self::withUsers();

        self::assertSame([[1, 0, 1]], $engine->query("SELECT 1 || 0, 0||0, 1 && 'x' || 1")->rows);
        $engine->query("SET SESSION sql_mode = 'PIPES_AS_CONCAT'");
        self::assertSame([['10']], $engine->query('SELECT 1 || 0')->rows);
    }

    public function testAValueThatIsNotANumberIsStillRefused(): void
    {
        $engine = self::withUsers();
        $engine->query("INSERT INTO mdl_user (name, age) VALUES ('ana', 30)");

        foreach (["UPDATE mdl_user SET age = 'old'", "INSERT INTO mdl_user (name, age) VALUES ('eva', 'old')"] as $statement) {
            try {
                $engine->query($statement);
                self::fail('The column holds integers.');
            } catch (QueryException $e) {
                self::assertStringContainsString('INTEGER column', $e->getMessage());
            }
        }
        self::assertSame([['ana', 30]], $engine->query('SELECT name, age FROM mdl_user')->rows);
    }

    public function testFunctionsWhereMariadbIsNotTheReference(): void
    {
        foreach ([true, false] as $passthrough) {
            $engine = self::withUsers(['passthrough' => $passthrough]);
            $engine->query("INSERT INTO mdl_user (name) VALUES ('ana')");
            $engine->query("INSERT INTO mdl_user (name) VALUES ('eva')");

            self::assertSame(
                [['1970-01-01 00:00:00', 2, '100', 36]],
                $engine->query("SELECT FROM_UNIXTIME(0), LAST_INSERT_ID(), LEAST(20, '100'), LENGTH(UUID())")->rows,
            );
        }
    }

    public function testCurrentTimeWithPrecision(): void
    {
        foreach ([true, false] as $passthrough) {
            $db = self::engine(['passthrough' => $passthrough]);
            $db->query('CREATE TABLE moments (id INT PRIMARY KEY, label VARCHAR(30), tm TIME(3))');
            $db->query('INSERT INTO moments VALUES (1,NOW(6),CURTIME(3)),(2,CURRENT_TIMESTAMP(6),UTC_TIME(3))');
            $rows = $db->query('SELECT label, tm FROM moments ORDER BY id')->rows;
            self::assertSame($rows[0], $rows[1]);
            self::assertSame(substr($rows[0][0], 11, 12), $rows[0][1]);
            $result = $db->query('SELECT NOW(6), NOW(0), CURRENT_TIMESTAMP( 3 ), LOCALTIME(4), LOCALTIMESTAMP(6),'
                . " UTC_TIMESTAMP(6), CURRENT_TIME(1), CURTIME(02), UTC_TIME(6), SYSDATE(5), 'NOW(3)' AS literal FROM moments");
            self::assertSame('NOW(6)', $result->columns[0]);
            $now = $result->rows[0][0];
            self::assertMatchesRegularExpression('~^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d\.\d{6}$~D', $now);
            foreach ($result->rows as $row) {
                self::assertSame([
                    $now, substr($now, 0, 19), substr($now, 0, 23), substr($now, 0, 24), $now, $now,
                    substr($now, 11, 10), substr($now, 11, 11), substr($now, 11),
                ], array_slice($row, 0, 9));
                self::assertMatchesRegularExpression('~^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d\.\d{5}$~D', $row[9]);
                self::assertSame('NOW(3)', $row[10]);
            }
            foreach (['NOW' => 'now', 'CURRENT_TIMESTAMP' => 'now', 'CURRENT_TIME' => 'curtime', 'UTC_TIME' => 'utc_time', 'SYSDATE' => 'sysdate'] as $name => $function) {
                try {
                    $db->query("SELECT $name(7)");
                    self::fail($name);
                } catch (QueryException $e) {
                    self::assertSame([1426, '42000'], [$e->errno, $e->sqlState]);
                    self::assertSame("Too-big precision 7 specified for '$function'. Maximum is 6.", $e->getMessage());
                }
            }
        }
    }

    /** MySQL reads these words with and without parentheses. SQLite has three of them, and only without. */
    public function testTheTimeNowUnderEachOfItsNames(): void
    {
        $words = ['CURRENT_DATE', 'current_date()', 'UTC_DATE', 'UTC_DATE()', 'CURRENT_TIME', 'CURRENT_TIME()', 'CURTIME()', 'UTC_TIME', 'UTC_TIME()', 'UTC_TIMESTAMP', 'UTC_TIMESTAMP()', 'SYSDATE()'];
        foreach ([true, false] as $passthrough) {
            $engine = self::engine(['passthrough' => $passthrough]);
            // A column may be called like one of them, and then it has its quotes.
            $engine->query('CREATE TABLE t (id INT PRIMARY KEY, made DATE, at TIME, stamp DATETIME, `CURRENT_DATE` INT, `utc_date` INT)');
            $before = gmdate('Y-m-d H:i:s');
            $engine->query('INSERT INTO t (id, made, at, stamp, `CURRENT_DATE`, `utc_date`) VALUES (1, CURRENT_DATE, CURRENT_TIME, UTC_TIMESTAMP, 7, 8)');
            $engine->query('INSERT INTO t (id, made, at, stamp) SELECT 2, UTC_DATE, UTC_TIME, SYSDATE()');
            $engine->query("INSERT INTO t (id, made, at, stamp) VALUES (3, '2000-01-01', '00:00:00', '2000-01-01 00:00:00'), (4, '2000-01-01', '00:00:00', NULL)");
            $engine->query('UPDATE t SET `CURRENT_DATE` = 9, made = current_date, at = CURTIME(), stamp = UTC_TIMESTAMP() WHERE id < 4 AND made < CURRENT_DATE /* UTC_DATE */');
            $stored = $engine->query("SELECT id, made, at, stamp, `CURRENT_DATE`, `utc_date`, 'UTC_DATE' FROM t WHERE made = CURRENT_DATE AND made = UTC_DATE ORDER BY id")->rows;
            $now = $engine->query('SELECT ' . implode(', ', $words) . ' FROM t WHERE id = 4 AND made <> UTC_DATE');
            $after = gmdate('Y-m-d H:i:s');

            $path = $passthrough ? 'direct' : 'translated';
            self::assertSame([[1, 7, 8, 'UTC_DATE'], [2, null, null, 'UTC_DATE'], [3, 9, null, 'UTC_DATE']], array_map(static fn (array $row): array => [$row[0], ...array_slice($row, 4)], $stored), $path);
            self::assertSame($words, $now->columns, $path);
            [$day, $time, $stamp] = [$now->rows[0][0], $now->rows[0][4], $now->rows[0][9]];
            self::assertSame([$day, $day, $day, $day, $time, $time, $time, $time, $time, $stamp, $stamp, $stamp], $now->rows[0], $path);
            foreach ([...$stored, [0, $day, $time, $stamp]] as [$id, $made, $at, $written]) {
                self::assertTrue($before <= $written && $written <= $after, "$path $id: $written");
                self::assertTrue($before <= "$made $at" && "$made $at" <= $after, "$path $id: $made $at");
            }
        }
    }

    public function testTheTranslatorChoosesTheActivePartsOfAComment(): void
    {
        $engine = self::withUsers();

        self::assertSame([[3]], $engine->query('SELECT 1 /*!50000 + 2 */')->rows);
        self::assertSame([[1]], $engine->query('SELECT 1 /*!99999 / 0 */')->rows);
        $before = $engine->stats()['direct'];
        $result = $engine->query('SELECT 1 /*!50000 + 2 */, 7 /*!50000 / */ 2;');
        self::assertSame(['1  + 2', '7  /  2'], $result->columns);
        self::assertSame([[3, '3.5000']], $result->rows);
        self::assertSame($before, $engine->stats()['direct']);

        foreach ([50744, 80400] as $version) {
            $db = self::engine(['mysql_version' => $version]);
            $read = 'SELECT 1.50 AS a /*!80400 , 2.350 AS b */ /*!90000 , 3.4000 AS c */';
            $expected = $version === 80400 ? [['1.50', '2.350']] : [['1.50']];
            self::assertSame($expected, $db->query($read)->rows);
            self::assertSame($expected, iterator_to_array($db->cursor($read)));
            self::assertSame([['/*! , bogus */', '1.50', '4.20']], $db->query("SELECT '/*! , bogus */' AS label, 1.50 AS amount /*!50000 , '4.20' AS text_value */")->rows);
            self::assertSame([['1.5', 2]], $db->query('SELECT 1.5 /*!, 2 */')->rows);
            self::assertSame([['3.50']], $db->query("select 3.50 /*!99999 , 'wrong' */")->rows);
        }
    }

    public function testACommentCannotTurnAnIncompleteOrMultipleStatementIntoASingleRead(): void
    {
        $db = self::engine();
        $active = (fn (string $sql): string => $this->rewrite($sql, SqlScanner::scan($sql), false))->bindTo($db, Engine::class);
        foreach ([
            "SELECT 1.50 /*!50000 , 'unfinished */",
            'SELECT 1 /*!50000 , 2',
            'SELECT 1 /*!50000 + 2 */; SELECT 9',
            'SELECT 1 /*!50000 + 2 */;x',
            'SELECT 1 /*!50000 + 2; SELECT 9 */',
            'INSERT INTO t SELECT 1 /*!50000 , 2 */',
            'SELECT 1 /*+ NO_ICP(x) */',
            'SELECT 1 AS `/*!word` /* ordinary */',
        ] as $sql) {
            self::assertSame($sql, $active($sql));
        }
        self::assertSame('SELECT 1 + 2', $active('SELECT 1/*!50000 + 2 */'));
        self::assertSame('SELECT 1 + 2', $active('SELECT 1/*!50000+ 2 */'));
        self::assertSame('SELECT 1 AS n', $active('SELECT 1/*!99999 , 2 */AS n'));
        self::assertSame('SELECT  1 AS n', $active('SELECT  1  /*!99999 , 2 */  AS n'));
        self::assertSame("SELECT 1 \t  + 2 ;", $active("SELECT 1 \t/*!50000  + 2 */;  "));
    }

    public function testCorpusMostlyRunsDirectly(): void
    {
        $engine = self::withUsers();
        foreach (self::equivalenceProvider() as [$statement]) {
            try {
                $engine->query($statement);
            } catch (QueryException) {
                // The duplicate insert is part of the corpus.
            }
        }

        self::assertSame(['direct' => 26, 'translated' => 5, 'canned' => 0], $engine->stats());
    }

    /** The expected values were recorded on MySQL 8.4 and MariaDB 11.8. */
    public function testTheIdsOfAnUpsert(): void
    {
        foreach ([true, false] as $passthrough) {
            $engine = self::withUsers(['passthrough' => $passthrough]);
            $engine->query('CREATE TABLE a (id INT AUTO_INCREMENT PRIMARY KEY, v INT)');
            $engine->query('CREATE TABLE b (id INT AUTO_INCREMENT PRIMARY KEY, k VARCHAR(99) UNIQUE, n INT)');
            $last = static fn (): int => (int) $engine->query('SELECT LAST_INSERT_ID()')->rows[0][0];
            foreach ([
                // Statement, id for the driver, LAST_INSERT_ID().
                ["INSERT INTO b (k, n) VALUES ('1', 1), ('2', 2)", 1, 1],
                ['INSERT INTO a (v) VALUES (1), (2), (3)', 1, 1],
                ['INSERT INTO a (v) VALUES (4)', 4, 4],
                ["INSERT INTO b (k, n) VALUES ('1', 5) ON DUPLICATE KEY UPDATE n = 5", 1, 4],
                ["INSERT INTO b (k, n) VALUES ('1', 6), ('2', 6) on duplicate  key\nupdate n = VALUES(n); -- it's done", 2, 4],
                ["INSERT INTO b (id, k, n) VALUES (1, '1', 7) ON DUPLICATE KEY UPDATE n = 7", 1, 4],
                ["INSERT INTO b (k, n) VALUES ('2', 8) ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id), n = 8", 2, 2],
                ["INSERT INTO b (k, n) VALUES ('2', 8) ON DUPLICATE KEY UPDATE n = 9, `id` = last_insert_id(`id`)", 2, 2],
                ['UPDATE b SET n = LAST_INSERT_ID(n + 1) WHERE id = 1', 8, 8],
                ['UPDATE b SET n = 1 WHERE id = 1', 0, 8],
            ] as [$sql, $id, $function]) {
                self::assertSame([$id, $function], [$engine->query($sql)->insertId, $last()], $sql);
            }
            self::assertSame([[77]], $engine->query('SELECT LAST_INSERT_ID(77)')->rows);
            self::assertSame(77, $last());

            $text = "ON DUPLICATE KEY UPDATE it''s \\' \"";
            $new = $engine->query("INSERT INTO b (k, n) VALUES ('1', 50), ('$text', 60), ('2', 70) ON DUPLICATE KEY UPDATE n = VALUES(n)");
            $rows = $engine->query('SELECT id, k, n FROM b ORDER BY id')->rows;
            self::assertSame([[1, '1', 50], [2, '2', 70], [$new->insertId, "ON DUPLICATE KEY UPDATE it's ' \"", 60]], $rows);
            self::assertSame($new->insertId, $last());
        }
    }

    /**
     * Each statement runs on fresh tables. The expected values were recorded on MySQL 8.4.
     *
     * @return iterable<string, array{string, int, int}>
     */
    public static function upsertProvider(): iterable
    {
        yield 'several new rows' => ["INSERT INTO b (k, n) VALUES ('c', 1), ('d', 1), ('e', 1) ON DUPLICATE KEY UPDATE n = VALUES(n)", 3, 3];
        yield 'comments between the words' => ["INSERT INTO b (k, n) VALUES ('x', 5) ON /* c */ DUPLICATE/**/KEY UPDATE n = VALUES(n)", 1, 1];
        yield 'an empty comment before the words' => ["INSERT INTO b (k, n) VALUES ('x', 5)\n--\nON DUPLICATE KEY UPDATE n = VALUES(n)", 1, 1];
        yield 'an update that gives the id' => ["insert into b (k, n) values ('x', 5) on duplicate key update n = last_insert_id(42)", 42, 42];
        yield 'an id and a function that gives another' => ["INSERT INTO b (id, k, n) VALUES (50, 'w', LAST_INSERT_ID(77))", 77, 77];
        yield 'null in lower case' => ["insert into b (id, k, n) values (null, 'r', 1), (null, 's', 1)", 3, 3];
        yield 'a word like SELECT in a column' => ["INSERT INTO b (id, k) VALUES (60, 'a SELECT NULL')", 60, 1];
        yield 'an id that is given' => ["INSERT INTO b (id, k, n) VALUES (50, 'w', 5) ON DUPLICATE KEY UPDATE k = VALUES(k)", 50, 1];
        yield 'the key is assigned' => ["INSERT INTO b (k, n) VALUES ('x', 9) ON DUPLICATE KEY UPDATE n = 9, id = LAST_INSERT_ID(id)", 1, 1];
        yield 'a value of its own and a generated id' => ["INSERT INTO b (k, n) VALUES ('z', LAST_INSERT_ID(77))", 3, 3];
        yield 'a select without the id' => ["INSERT INTO b (id, k, n) SELECT NULL, CONCAT(k, '2'), n FROM b", 3, 3];
        yield 'a select in parentheses' => ["INSERT INTO b (SELECT NULL, CONCAT(k, '2'), n FROM b WHERE n > 0)", 3, 3];
        yield 'a quoted zero' => ["INSERT INTO b (k, id) VALUES ('zero', '0')", 3, 3];
        yield 'a signed zero' => ["REPLACE INTO b SET k = 'new', id = ' -00 '", 3, 3];
        yield 'a zero from a select' => ["INSERT INTO b (id, k) SELECT '0', 'new'", 3, 3];
        yield 'quoted ids after labels' => ["INSERT INTO b (k, `ID`) VALUES ('?(), 100', NULL), ('22','+007')", 3, 3];
        yield 'several numeric strings' => ["INSERT INTO b (k, id) VALUES ('0', '100'), ('4', '0'), ('5', '00900')", 101, 101];
        yield 'only quoted ids' => ["INSERT INTO b VALUES ('5', '0', 1), ('6', '1', 2)", 6, 1];
        yield 'named id after an expression' => ["insert into b (k, id) values (CONCAT('0', '1'), '60'), ('7', null)", 61, 61];
        yield 'an explicit id in a set' => ["INSERT INTO b SET k = '0', id = '50'", 50, 1];
    }

    #[DataProvider('upsertProvider')]
    public function testTheIdOfOneStatement(string $sql, int $id, int $function): void
    {
        foreach ([true, false] as $passthrough) {
            $engine = self::engine(['passthrough' => $passthrough]);
            $engine->query('CREATE TABLE b (id INT AUTO_INCREMENT PRIMARY KEY, k VARCHAR(99) UNIQUE, n INT)');
            $engine->query("INSERT INTO b (k, n) VALUES ('x', 1), ('y', 2)");
            self::assertSame($id, $engine->query($sql)->insertId);
            self::assertSame($function, (int) $engine->query('SELECT LAST_INSERT_ID()')->rows[0][0]);
        }
    }

    /** @param array<string, mixed> $options */
    #[DataProvider('pathProvider')]
    public function testZeroIsAGivenIdWhenTheModeSaysSo(array $options): void
    {
        $engine = self::engine($options);
        $engine->query("SET sql_mode = 'STRICT_ALL_TABLES,NO_AUTO_VALUE_ON_ZERO'");
        $engine->query('CREATE TABLE t (id INT AUTO_INCREMENT PRIMARY KEY, label VARCHAR(8))');
        $engine->query("INSERT INTO t (label) VALUES ('h')");
        $last = static fn (): int => (int) $engine->query('SELECT LAST_INSERT_ID()')->rows[0][0];
        foreach (['0', "'0'", 'DEFAULT'] as $zero) {
            self::assertSame(0, $engine->query("INSERT INTO t (label, id) VALUES ('z', $zero)")->insertId);
            self::assertSame(1, $last());
            self::assertSame(1, $engine->query('DELETE FROM t WHERE id = 0')->affectedRows);
        }
        self::assertSame(2, $engine->query('INSERT INTO t VALUES ()')->insertId);
        self::assertSame(2, $last());
        self::assertSame(3, $engine->query("INSERT INTO t VALUES (NULL, 'n'), ('0', 'z')")->insertId);
        self::assertSame(3, $last());
        self::assertSame([[0, 'z'], [1, 'h'], [2, null], [3, 'n']], $engine->query('SELECT * FROM t ORDER BY id')->rows);
        $engine->query("SET sql_mode = 'STRICT_ALL_TABLES'");
        self::assertSame(5, $engine->query("INSERT INTO t (label, id) VALUES ('g', '0')")->insertId);
        self::assertSame(5, $last());
    }

    public function testGeneratedIdsWithQuotedColumnNames(): void
    {
        $engine = self::engine();
        foreach (['1', 'a``b', '$id'] as $name) {
            $engine->query("CREATE TABLE t (`$name` INT AUTO_INCREMENT PRIMARY KEY, label VARCHAR(8) UNIQUE)");
            self::assertSame(62, $engine->query("INSERT INTO t VALUES ('61', 'x'), (NULL, 'm')")->insertId);
            self::assertSame(64, $engine->query("INSERT IGNORE INTO t (label) VALUES ('n'), ('m'), ('p')")->insertId);
            self::assertSame(80, $engine->query("INSERT INTO t SET `$name` = '80', label = 'q'")->insertId);
            self::assertSame(64, (int) $engine->query('SELECT LAST_INSERT_ID()')->rows[0][0]);
            $engine->query('DROP TABLE t');
        }
    }

    /** MySQL reports the id that the row is left with, also in a temporary table. The values were recorded on MySQL 8.4 and MariaDB 11.8. */
    public function testAnUpsertThatChangesTheIdOfItsRow(): void
    {
        $engine = self::engine();
        $engine->query('CREATE TABLE b (id INT AUTO_INCREMENT PRIMARY KEY, k VARCHAR(99) UNIQUE, n INT)');
        $engine->query('CREATE TEMPORARY TABLE c (id INT AUTO_INCREMENT PRIMARY KEY, k VARCHAR(99) UNIQUE, n INT)');
        foreach (['b', 'c'] as $table) {
            $engine->query("INSERT INTO $table (k, n) VALUES ('x', 1), ('y', 2)");
            foreach ([
                // Statement, affected rows, id.
                ["INSERT INTO $table (k, n) VALUES ('x', 9) ON DUPLICATE KEY UPDATE id = id + 100, n = 9", 2, 101],
                ["INSERT INTO $table (k, n) VALUES ('y', 2) ON DUPLICATE KEY UPDATE id = id", 0, 0],
                ["INSERT INTO $table (k, n) VALUES ('y', 3) ON DUPLICATE KEY UPDATE n = VALUES(n), id = id", 2, 2],
                ["INSERT INTO $table (k, n) VALUES ('y', 4) ON DUPLICATE KEY UPDATE n = 4", 2, 2],
                ["INSERT INTO $table (k, n) VALUES ('y', 4) ON DUPLICATE KEY UPDATE n = 4", 0, 0],
                ["INSERT INTO $table (k, n) VALUES ('y', 4) ON DUPLICATE KEY UPDATE n = 4, id = LAST_INSERT_ID(id)", 0, 2],
            ] as [$sql, $rows, $id]) {
                $result = $engine->query($sql);
                self::assertSame([$rows, $id], [$result->affectedRows, $result->insertId], $sql);
            }
            self::assertSame([[2, 'y', 4], [101, 'x', 9]], $engine->query("SELECT * FROM $table ORDER BY id")->rows);
        }
        // The new id uses the value that n has after its assignment.
        $result = $engine->query("INSERT INTO b (k, n) VALUES ('y', 3) ON DUPLICATE KEY UPDATE n = n + 2, id = id + n");
        self::assertSame([2, 8], [$result->affectedRows, $result->insertId]);
        self::assertSame([[8, 'y', 6], [101, 'x', 9]], $engine->query('SELECT * FROM b ORDER BY id')->rows);
    }

    public function testStatementsForLaterVersionsAreNotRun(): void
    {
        $engine = self::withUsers();
        $engine->query('/*!99999 DELETE */ /*!40000 SELECT */ 1');
        try {
            $engine->query("/*!99999 INSERT INTO mdl_user (name) VALUES ('a') */");
        } catch (QueryException) {
        }
        self::assertEquals([[0]], $engine->query('SELECT COUNT(*) FROM mdl_user')->rows);
        self::assertEquals([[7]], $engine->query('/*!40000 SELECT */ 7')->rows);
    }

    public function testSettingsInLowerCase(): void
    {
        $engine = self::withUsers();
        $engine->query('CREATE TABLE child (id INT PRIMARY KEY, parent INT, FOREIGN KEY (parent) REFERENCES mdl_user (id))');
        $engine->query("set foreign_key_checks = 'off'");
        self::assertSame(1, $engine->query('INSERT INTO child VALUES (1, 99)')->affectedRows);
        $engine->query("set autocommit = 'off'");
        $engine->query('DELETE FROM child');
        $engine->query('rollback');
        self::assertEquals([[1]], $engine->query('SELECT COUNT(*) FROM child')->rows);
    }

    /** The last id of the connection is the same as the new one. */
    public function testAnUpsertThatAddsARowWithTheIdOfAnotherTable(): void
    {
        $engine = self::engine();
        foreach (['a', 'b'] as $table) {
            $engine->query("CREATE TABLE $table (id INT AUTO_INCREMENT PRIMARY KEY, k INT UNIQUE)");
        }
        $engine->query('INSERT INTO a (k) VALUES (1)');
        foreach ([1, 1, 2] as $k) {
            $result = $engine->query("INSERT INTO b (k) VALUES ($k) ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)");
            self::assertSame([[$result->insertId]], $engine->query("SELECT id FROM b WHERE k = $k")->rows);
            self::assertSame([[$result->insertId]], $engine->query('SELECT LAST_INSERT_ID()')->rows);
        }
        self::assertSame([['a'], ['b']], $engine->query('SHOW TABLES')->rows);
    }

    #[DataProvider('pathProvider')]
    public function testFoundRowsCountsTheResultJustReturned(array $options): void
    {
        $db = self::engine($options);
        $db->query('CREATE TABLE t (id INT PRIMARY KEY)');
        $db->query('INSERT INTO t VALUES (1), (2), (3), (4)');
        $db->query('SELECT id FROM t ORDER BY id LIMIT 2');
        self::assertSame([[2, 3]], $db->query('SELECT FOUND_ROWS(), FOUND_ROWS() + 1')->rows);
        self::assertSame([[1]], $db->query('SELECT FOUND_ROWS()')->rows);
        self::assertSame([[3]], $db->query('SELECT SQL_CALC_FOUND_ROWS id FROM t ORDER BY id LIMIT 1 OFFSET 2')->rows);
        self::assertSame([[4]], $db->query('SELECT FOUND_ROWS()')->rows);
        $db->query('SELECT id FROM t ORDER BY id LIMIT 3');
        self::assertSame([[3, 1], [3, 2]], $db->query('SELECT FOUND_ROWS(), id FROM t ORDER BY id LIMIT 2')->rows);
        self::assertSame([[2]], $db->query('SELECT FOUND_ROWS()')->rows);
        $db->query('SELECT id FROM t WHERE id > 9');
        self::assertSame([[0]], $db->query('SELECT FOUND_ROWS()')->rows);
        $db->query('SELECT SQL_CALC_FOUND_ROWS id FROM t LIMIT 0');
        self::assertSame([[4]], $db->query('SELECT FOUND_ROWS()')->rows);
        $db->query("SELECT 'SQL_CALC_FOUND_ROWS' FROM t LIMIT 2");
        $db->query('INSERT INTO t VALUES (5)');
        try {
            $db->query('SELECT * FROM absent');
            self::fail('Missing table');
        } catch (QueryException $error) {
            self::assertSame(1146, $error->errno);
        }
        self::assertSame([[2]], $db->query('SELECT FOUND_ROWS()')->rows);
    }

    #[DataProvider('pathProvider')]
    public function testFoundRowsFollowsOnlyTheLatestCursor(array $options): void
    {
        $db = self::engine($options);
        $db->query('CREATE TABLE t (id INT PRIMARY KEY)');
        $db->query('INSERT INTO t VALUES (1), (2), (3), (4)');
        $cursor = $db->cursor('SELECT id FROM t ORDER BY id LIMIT 3');
        self::assertSame([[-1]], $db->query('SELECT ROW_COUNT()')->rows);
        $cursor = $db->cursor('SELECT id FROM t ORDER BY id LIMIT 3');
        $cursor->fetch();
        self::assertSame([[1]], $db->query('SELECT FOUND_ROWS()')->rows);
        self::assertSame([[2], [3]], iterator_to_array($cursor));
        self::assertSame([[1]], $db->query('SELECT FOUND_ROWS()')->rows);
        $cursor = $db->cursor('SELECT id FROM t');
        $cursor->fetch();
        $cursor->fetch();
        $reference = \WeakReference::create($cursor);
        unset($cursor);
        self::assertNull($reference->get());
        self::assertSame([[2]], $db->query('SELECT FOUND_ROWS()')->rows);
        self::assertSame([[1]], iterator_to_array($db->cursor('SELECT SQL_CALC_FOUND_ROWS id FROM t ORDER BY id LIMIT 1')));
        self::assertSame([[4]], $db->query('SELECT FOUND_ROWS()')->rows);
        iterator_to_array($db->cursor('SELECT id FROM t'));
        $db->select('SELECT LAST_INSERT_ID()');
        self::assertSame([[1]], $db->query('SELECT FOUND_ROWS()')->rows);
    }

    public function testFoundRowsAfterAnIndexHint(): void
    {
        $engine = self::withUsers();
        $engine->query("INSERT INTO mdl_user (name) VALUES ('a'), ('b'), ('c')");
        $engine->query('SELECT SQL_CALC_FOUND_ROWS id FROM mdl_user USE INDEX (PRIMARY) ORDER BY id LIMIT 1');
        self::assertEquals([[3]], $engine->query('SELECT FOUND_ROWS()')->rows);
    }

    /** The first attempt fails, because SQLite does not round. */
    public function testTheIdOfAnUpsertThatIsRounded(): void
    {
        $engine = self::engine();
        $engine->query('CREATE TABLE b (id INT AUTO_INCREMENT PRIMARY KEY, k INT UNIQUE, n INT)');
        $engine->query('INSERT INTO b (k, n) VALUES (1, 1), (2, 2)');
        $id = $engine->query('INSERT INTO b (k, n) VALUES (1, 5), (60, 1) ON DUPLICATE KEY UPDATE n = n / 3')->insertId;
        self::assertSame([[60]], $engine->query("SELECT k FROM b WHERE id = $id")->rows);
    }

    /** As mysqldump writes them. */
    public function testStatementsForSomeVersions(): void
    {
        $engine = self::withUsers();
        $engine->query('CREATE TABLE child (id INT PRIMARY KEY, parent INT, FOREIGN KEY (parent) REFERENCES mdl_user (id))');
        $engine->query("--\n-- it's a dump\n--\n/*!40014 SET FOREIGN_KEY_CHECKS=0 */;");
        self::assertSame(1, $engine->query('INSERT INTO child VALUES (1, 99)')->affectedRows);
        foreach (['/*!USE information_schema*/', '/*!50000 USE information_schema */', '/*!80400 USE information_schema */', "-- a\n\n/* b */ /*!50000 USE information_schema */;"] as $use) {
            $engine->query($use);
            try {
                $engine->query('DELETE FROM child');
                self::fail($use);
            } catch (QueryException) {
            }
            $engine->query('USE moodle');
            self::assertSame([[1]], $engine->query('SELECT COUNT(*) FROM child')->rows);
        }
    }

    /** SQLite skips an id for each row that it does not add, so only the row can tell. */
    #[DataProvider('bothPaths')]
    public function testARejectedInsertReservesItsGeneratedIds(bool $direct): void
    {
        $engine = self::engine(['passthrough' => $direct]);
        $fail = static function (string $sql, int $errno = 1062) use ($engine): void {
            try {
                $engine->query($sql);
                self::fail($sql);
            } catch (QueryException $e) {
                self::assertSame($errno, $e->errno, $sql);
            }
        };
        $last = static fn (): int => (int) $engine->query('SELECT LAST_INSERT_ID()')->rows[0][0];
        $engine->query('CREATE TABLE codes (id INT AUTO_INCREMENT PRIMARY KEY, code VARCHAR(8) UNIQUE)');
        $engine->query("INSERT INTO codes (code) VALUES ('a')");
        $engine->query('START TRANSACTION');
        $fail("  insert into CODES (code) values ('a')");
        self::assertSame(1, $last());
        self::assertTrue($engine->inTransaction());
        $fail("INSERT INTO codes VALUES (99, 'a')");
        $fail("INSERT INTO codes (code) VALUES ('too long!')", 1406);
        self::assertSame(3, $engine->query("INSERT INTO codes (code) VALUES ('b')")->insertId);
        $fail("INSERT INTO codes (code) VALUES ('c'), ('a'), ('d')");
        self::assertSame(4, $last());
        $fail("INSERT INTO codes (code) VALUES ('a'), ('c')");
        self::assertSame(4, $last());
        $fail("INSERT INTO codes (code) VALUES ('f'), ('too long!')", 1406);
        self::assertSame(9, $last());
        $fail("UPDATE codes SET code = 'a' WHERE code = 'b'");
        $engine->query('COMMIT');
        self::assertSame(11, $engine->query("INSERT INTO codes (code) VALUES ('e')")->insertId);
        self::assertEquals([[1], [3], [11]], $engine->query('SELECT id FROM codes ORDER BY id')->rows);

        $engine->query('CREATE TEMPORARY TABLE codes (id INT AUTO_INCREMENT PRIMARY KEY, code VARCHAR(8) UNIQUE)');
        $fail("INSERT INTO codes (code) VALUES ('x'), ('x')");
        self::assertSame(3, $engine->query("INSERT INTO codes VALUES (NULL, 'y')")->insertId);
        $fail("INSERT INTO codes VALUES (NULL, 'y')");
        self::assertSame(5, $engine->query("INSERT INTO codes (code) VALUES ('z')")->insertId);
        $engine->query('DROP TEMPORARY TABLE codes');
        self::assertSame(12, $engine->query("INSERT INTO codes (code) VALUES ('g')")->insertId);
    }

    public function testALotOfIgnoredAndUpdatedRowsOnlyLeavesGapsAtTheEnd(): void
    {
        $engine = self::engine();
        $engine->query('CREATE TABLE c (n INT AUTO_INCREMENT PRIMARY KEY, code VARCHAR(30) UNIQUE, v INT DEFAULT 0)');
        $engine->query("INSERT INTO c (code) VALUES ('a')");
        $ignored = $engine->query("insert ignore into c (code) values ('a'), ('b'), ('b'), ('c')");
        self::assertSame([2, 2], [$ignored->affectedRows, $ignored->insertId]);
        $upsert = $engine->query("INSERT INTO c (code, v) VALUES ('a', 1), ('d', 2), ('c', 0), ('e', 3) ON DUPLICATE KEY UPDATE v = VALUES(v)");
        self::assertSame([4, 6], [$upsert->affectedRows, $upsert->insertId]);
        self::assertSame(10, $engine->query("INSERT INTO c (code) VALUES ('f')")->insertId);
        self::assertEquals([[1, 'a', 1], [2, 'b', 0], [3, 'c', 0], [6, 'd', 2], [7, 'e', 3], [10, 'f', 0]], $engine->query('SELECT * FROM c ORDER BY n')->rows);
        $engine->query('START TRANSACTION');
        self::assertSame(11, $engine->query("INSERT IGNORE INTO c (code) VALUES ('a'), ('g')")->insertId);
        $engine->query('ROLLBACK');
        self::assertSame([], $engine->query("SELECT n FROM c WHERE code = 'g'")->rows);
    }

    public function testTriggersAndAssignmentsToTheKeyKeepTheOriginalInsert(): void
    {
        $engine = self::engine();
        $engine->query('CREATE TABLE t (id INT AUTO_INCREMENT PRIMARY KEY, `ignore` VARCHAR(10) UNIQUE)');
        $engine->query("INSERT INTO t (`ignore`) VALUES ('a')");
        try {
            $engine->query("INSERT INTO t (`ignore`) VALUES ('a'), ('b')");
            self::fail('A column called ignore does not suppress errors.');
        } catch (QueryException $error) {
            self::assertSame(1062, $error->errno);
        }
        self::assertSame(1, $engine->query("INSERT IGNORE INTO t (`ignore`, id) VALUES ('a', 22), ('c', 33)")->affectedRows);
        $engine->query("INSERT INTO t (`ignore`) VALUES ('a'), ('d') ON DUPLICATE KEY UPDATE id = 100");
        self::assertEquals([[33], [100], [101]], $engine->query('SELECT id FROM t ORDER BY id')->rows);
        $engine->pdo()->exec('CREATE TRIGGER listen AFTER INSERT ON t BEGIN SELECT 1; END');
        $engine->query("INSERT IGNORE INTO t (`ignore`) VALUES ('a'), ('e'), ('f')");
        self::assertEquals([[103], [104]], $engine->query("SELECT id FROM t WHERE `ignore` IN ('e','f') ORDER BY id")->rows);
    }

    public function testReadingTheTableInTheValuesKeepsTheOriginalStatement(): void
    {
        $engine = self::engine();
        $engine->query('CREATE TABLE tags (id INT AUTO_INCREMENT PRIMARY KEY, code VARCHAR(10) UNIQUE)');
        $engine->query("INSERT INTO tags (code) VALUES ('a')");
        $engine->query("INSERT IGNORE INTO tags (code) VALUES ('a'), ((select concat(code, code) from tags))");
        self::assertEquals([[1, 'a'], [3, 'aa']], $engine->query('SELECT * FROM tags ORDER BY id')->rows);
        $engine->query("INSERT IGNORE INTO tags VALUES (NULL, 'a'), (25, 'c')");
        self::assertSame(26, $engine->query("INSERT IGNORE INTO tags (code) VALUES ('c'), ('d')")->insertId);
        $engine->pdo()->exec('CREATE TEMP TRIGGER watch AFTER UPDATE ON tags BEGIN SELECT 1; END');
        self::assertSame(29, $engine->query("INSERT IGNORE INTO tags (code) VALUES ('a'), ('e')")->insertId);
    }

    public function testTheLastSignedIdCanOnlyBeUsedOnce(): void
    {
        $engine = self::engine();
        $engine->query('CREATE TABLE counters (id BIGINT AUTO_INCREMENT PRIMARY KEY, code VARCHAR(20) UNIQUE)');
        $engine->query("INSERT INTO counters (id, code) VALUES (9223372036854775806, 'a')");
        self::assertSame(PHP_INT_MAX, $engine->query("INSERT IGNORE INTO counters (code) VALUES ('a'), ('b')")->insertId);
        try {
            $engine->query("INSERT IGNORE INTO counters (code) VALUES ('c'), ('d')");
            self::fail('The sequence is full.');
        } catch (QueryException $error) {
            self::assertSame(1467, $error->errno);
        }
        self::assertSame(PHP_INT_MAX, $engine->pdo()->query("SELECT seq FROM sqlite_sequence WHERE name = 'counters'")->fetchColumn());
        self::assertEquals([['a'], ['b']], $engine->query('SELECT code FROM counters ORDER BY id')->rows);
    }

    #[DataProvider('bothPaths')]
    public function testExplicitRollbackKeepsTheIdsButNotTheRows(bool $direct): void
    {
        $db = self::engine(['passthrough' => $direct]);
        $db->query('CREATE TABLE t (id BIGINT AUTO_INCREMENT PRIMARY KEY, code INT)');
        $db->query('CREATE TEMPORARY TABLE work (id INT AUTO_INCREMENT PRIMARY KEY)');
        $db->query('INSERT INTO t (code) VALUES (10)');
        $db->query('START TRANSACTION');
        $db->query('INSERT INTO t (code) VALUES (20),(30)');
        $db->query('INSERT INTO work VALUES (NULL)');
        $db->query('SAVEPOINT one');
        $db->query('INSERT INTO work VALUES (40)');
        $db->query('ROLLBACK TO SAVEPOINT one');
        self::assertTrue($db->inTransaction());
        self::assertSame([[1]], $db->query('SELECT * FROM work')->rows);
        self::assertSame(41, $db->query('INSERT INTO work VALUES (NULL)')->insertId);

        $db->query('rollback;');
        self::assertFalse($db->inTransaction());
        self::assertSame([[41]], $db->query('SELECT LAST_INSERT_ID()')->rows);
        self::assertSame([[1, 10]], $db->query('SELECT * FROM t')->rows);
        self::assertSame([], $db->query('SELECT * FROM work')->rows);
        self::assertSame(4, $db->query('INSERT INTO t (code) VALUES (40)')->insertId);
        self::assertSame(42, $db->query('INSERT INTO work VALUES (NULL)')->insertId);

        $db->query('BEGIN');
        $db->query('CREATE TEMPORARY TABLE t (id INT AUTO_INCREMENT PRIMARY KEY)');
        $db->query('INSERT INTO t VALUES (500)');
        $db->query('ROLLBACK');
        self::assertSame(5, $db->query('INSERT INTO t (code) VALUES (50)')->insertId);
        self::assertSame([], $db->pdo()->query("SELECT seq FROM temp.sqlite_sequence WHERE name='t'")->fetchAll());
    }

    public function testDisconnectSurvivesAFailedRollback(): void
    {
        require_once MYSQL_SHIM_TRANSLATOR;
        $db = self::engine();
        $translator = $this->createMock(\WP_MySQL_On_SQLite::class);
        $translator->method('inTransaction')->willReturn(true);
        $translator->expects(self::once())->method('query')->with('ROLLBACK')->willThrowException(new \PDOException('disk I/O error'));
        (new \ReflectionProperty(Engine::class, 'translator'))->setValue($db, $translator);

        unset($db);
        gc_collect_cycles();
    }

    public function testDisconnectBeforeTheTranslatorHasStarted(): void
    {
        $db = self::engine();
        $connection = \WeakReference::create($db);
        self::assertSame([[0]], $db->query('SELECT LAST_INSERT_ID()')->rows);
        unset($db);
        gc_collect_cycles();

        self::assertNull($connection->get());
    }

    #[DataProvider('bothPaths')]
    public function testDisconnectKeepsTheCounterOfAnUncommittedInsert(bool $direct): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'reopen');
        try {
            $db = Engine::open($file, ['passthrough' => $direct]);
            $db->query('CREATE TABLE t (id INT AUTO_INCREMENT PRIMARY KEY, label VARCHAR(8))');
            $db->query("INSERT INTO t (label) VALUES ('kept')");
            $db->query('START TRANSACTION');
            $db->query("INSERT INTO t (label) VALUES ('first'),('second')");
            unset($db);
            gc_collect_cycles();

            $next = Engine::open($file, ['passthrough' => $direct]);
            self::assertSame([[0]], $next->query('SELECT LAST_INSERT_ID()')->rows);
            self::assertSame([[1, 'kept']], $next->query('SELECT * FROM t')->rows);
            self::assertSame(4, $next->query("INSERT INTO t (label) VALUES ('next')")->insertId);
        } finally {
            unlink($file);
        }
    }

    #[DataProvider('bothPaths')]
    public function testAnExposedConnectionCanCommitAfterTheEngineIsGone(bool $supplied): void
    {
        $db = self::engine();
        if ($supplied) {
            $pdo = $db->pdo();
            $db = new Engine($pdo, static function (\PDO $pdo): \WP_MySQL_On_SQLite {
                require_once MYSQL_SHIM_TRANSLATOR;

                return new \WP_MySQL_On_SQLite('mysql-on-sqlite:path=:memory:;dbname=moodle', null, null, ['sqlite_pdo' => $pdo]);
            });
        }
        $db->query('CREATE TABLE t (id INT AUTO_INCREMENT PRIMARY KEY)');
        $db->query('BEGIN');
        $db->query('INSERT INTO t VALUES (NULL)');
        $pdo ??= $db->pdo();
        unset($db);
        gc_collect_cycles();

        $pdo->exec('COMMIT');
        self::assertSame(1, $pdo->query('SELECT id FROM t')->fetchColumn());
    }

    public function testRollbackOnlyAdvancesChangedSequences(): void
    {
        $db = self::engine();
        $db->query('CREATE TEMPORARY TABLE work (id INT AUTO_INCREMENT PRIMARY KEY)');
        $db->query('BEGIN');
        $db->query('INSERT INTO work VALUES (NULL)');
        $db->query('ROLLBACK');
        self::assertSame(2, $db->query('INSERT INTO work VALUES (NULL)')->insertId);

        $db->query('BEGIN');
        $changes = static fn (): int => $db->pdo()->query('SELECT total_changes()')->fetchColumn();
        $before = $changes();
        $db->query('ROLLBACK');
        self::assertSame($before, $changes());
    }

    public function testRollbackDoesNotWaitForAReaderToRestoreAnId(): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'rollback');
        try {
            $db = Engine::open($file, ['pragmas' => ['journal_mode = DELETE', 'busy_timeout = 1500']]);
            $db->query('CREATE TABLE t (id INT AUTO_INCREMENT PRIMARY KEY)');
            $reader = new \PDO('sqlite:' . $file);
            $reader->beginTransaction();
            $reader->query('SELECT * FROM t');
            $db->query('BEGIN');
            $db->query('INSERT INTO t VALUES (NULL)');
            $start = hrtime(true);
            $db->query('ROLLBACK');
            self::assertLessThan(1e9, hrtime(true) - $start);
            self::assertFalse($db->inTransaction());
            self::assertSame(1500, $db->pdo()->query('PRAGMA busy_timeout')->fetchColumn());
            $reader->rollBack();
            self::assertSame([], $db->query('SELECT * FROM t')->rows);
            self::assertSame(1, $db->query('INSERT INTO t VALUES (NULL)')->affectedRows);
        } finally {
            unlink($file);
        }
    }

    public function testRolledBackIdsStayReservedOnDisk(): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'rollback');
        try {
            $db = Engine::open($file);
            $db->query('CREATE TABLE t (id INT AUTO_INCREMENT PRIMARY KEY)');
            $db->query("SET sql_mode = 'NO_AUTO_VALUE_ON_ZERO'");
            $db->query('BEGIN');
            $db->query('INSERT INTO t VALUES (0)');
            $db->query('ROLLBACK');
            self::assertSame([], $db->pdo()->query("SELECT seq FROM sqlite_sequence WHERE name='t'")->fetchAll());

            $db->query('BEGIN');
            $db->query('INSERT INTO t VALUES (NULL)');
            $db->query('ROLLBACK');
            $next = Engine::open($file);
            self::assertSame([], $next->query('SELECT * FROM t')->rows);
            self::assertSame(2, $next->query('INSERT INTO t VALUES (NULL)')->insertId);
        } finally {
            unlink($file);
        }
    }

    public function testTheFirstIdAfterAGap(): void
    {
        $engine = self::engine();
        $engine->query('CREATE TABLE b (id INT AUTO_INCREMENT PRIMARY KEY, k VARCHAR(99) UNIQUE, n INT)');
        $engine->query("INSERT INTO b (k, n) VALUES ('x', 1), ('y', 2)");
        foreach ([
            "INSERT INTO b (k, n) VALUES ('c', 1), ('x', 1), ('d', 1) ON DUPLICATE KEY UPDATE n = VALUES(n)" => 'c',
            "INSERT INTO b (k, n) VALUES ('x', 1), ('e', 1), ('y', 1), ('f', 1) ON DUPLICATE KEY UPDATE n = VALUES(n)" => 'e',
            "INSERT IGNORE INTO b (k, n) VALUES ('g', 1), ('x', 1), ('h', 1)" => 'g',
            "insert ignore into b (k, n) values ('i', 1), ('x', 1), ('j', 1)" => 'i',
        ] as $sql => $first) {
            $id = $engine->query($sql)->insertId;
            self::assertSame([[$first]], $engine->query("SELECT k FROM b WHERE id = $id")->rows, $sql);
        }
    }

    public function testTablesOfTheUserAreNotWrittenFromTheInformationSchema(): void
    {
        $engine = self::withUsers([]);
        $engine->query("INSERT INTO mdl_user (name) VALUES ('a')");
        $count = $engine->query('SELECT COUNT(*) FROM mdl_user')->rows;
        $engine->query('USE information_schema');
        foreach (['DELETE FROM mdl_user', "UPDATE mdl_user SET name = 'b'", "INSERT INTO mdl_user (name) VALUES ('c')"] as $sql) {
            try {
                $engine->query($sql);
                self::fail($sql);
            } catch (QueryException) {
            }
        }
        $engine->query('USE moodle');
        self::assertSame($count, $engine->query('SELECT COUNT(*) FROM mdl_user')->rows);
        self::assertGreaterThan(0, $engine->stats()['direct']);
    }

    /** FacturaScripts reads the next id this way. */
    public function testAutoIncrementIsAlsoTheNameOfAColumn(): void
    {
        $engine = self::withUsers();
        $engine->query("INSERT INTO mdl_user (id, name) VALUES (3, 'a')");

        self::assertEquals([[4]], $engine->query("SELECT AUTO_INCREMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mdl_user'")->rows);
        self::assertEquals([['mdl_user']], $engine->query('SELECT TABLE_NAME FROM information_schema.TABLES WHERE AUTO_INCREMENT > 1')->rows);
    }

    /** Not among the scripts of the reference: MariaDB gives other columns. The rows are the ones of both servers. */
    public function testAnIndexOfAnotherTableIsNotShown(): void
    {
        foreach ([true, false] as $passthrough) {
            $engine = self::engine(['passthrough' => $passthrough]);
            $engine->query('CREATE TABLE t (a INT, b INT, KEY ka (a), KEY kb (b))');
            $engine->query('CREATE TABLE u (a INT, c INT, KEY ka (a), KEY kc (c))');

            $rows = $engine->query("SHOW INDEX FROM t WHERE Key_name = 'ka' OR Key_name = 'kc'")->rows;

            self::assertSame([['t', 'ka', 'a']], array_map(static fn (array $row): array => [$row[0], $row[2], $row[4]], $rows));
        }
    }

    public function testSyntaxOfSqliteIsNotAccepted(): void
    {
        $engine = self::withUsers([]);
        $engine->query("INSERT INTO mdl_user (name) VALUES ('a')");
        $count = $engine->query('SELECT COUNT(*) FROM mdl_user')->rows;
        foreach (['DELETE FROM mdl_user RETURNING id', "SELECT id FROM mdl_user WHERE name GLOB '*'"] as $sql) {
            try {
                $engine->query($sql);
                self::fail($sql);
            } catch (QueryException) {
            }
        }
        self::assertSame($count, $engine->query('SELECT COUNT(*) FROM mdl_user')->rows);
    }

    public function testTheIdsOfAnInsert(): void
    {
        foreach ([true, false] as $passthrough) {
            $engine = self::withUsers(['passthrough' => $passthrough]);
            $engine->query('CREATE TABLE plain (id INT PRIMARY KEY, name VARCHAR(9))');
            $last = static fn (): int => (int) $engine->query('SELECT LAST_INSERT_ID()')->rows[0][0];
            self::assertSame(0, $last());
            foreach ([
                // Statement, id for the driver, LAST_INSERT_ID().
                ["INSERT INTO mdl_user (name) VALUES ('a'), ('b'), ('c')", 1, 1],
                ["INSERT IGNORE INTO mdl_user (name) VALUES ('a')", 0, 1],
                ["INSERT INTO plain VALUES (50, 'x')", 0, 1],
                ["INSERT INTO mdl_user (id, name) VALUES (90, 'z')", 90, 1],
                ["INSERT INTO mdl_user (name, `ID`) VALUES (CONCAT('n', 'o'), 92)", 92, 1],
                ["INSERT INTO mdl_user (name, id) VALUES (CONCAT('p', 'q'), NULL), ('r', NULL)", 93, 93],
                ["INSERT INTO mdl_user VALUES (NULL, 's', NULL, NULL, NULL)", 95, 95],
                ["INSERT INTO mdl_user VALUES (0, 't', NULL, NULL, NULL)", 96, 96],
                ["INSERT INTO `mdl_user` (name) SELECT CONCAT(name, '1') FROM mdl_user WHERE id < 3", 97, 97],
                ['INSERT INTO mdl_user (id, name) SELECT id + 1000, CONCAT(name, 2) FROM mdl_user WHERE id = 1', 1001, 97],
                ["UPDATE mdl_user SET name = 'q' WHERE id = 1", 0, 97],
                ["REPLACE INTO mdl_user (name) VALUES ('zz')", 1002, 1002],
                ["INSERT INTO mdl_user (name) VALUES ('new') ON DUPLICATE KEY UPDATE age = 1", 1003, 1003],
                ['DELETE FROM mdl_user WHERE id = 1', 0, 1003],
            ] as [$sql, $id, $function]) {
                self::assertSame([$id, $function], [$engine->query($sql)->insertId, $last()], ($passthrough ? '' : 'translated: ') . $sql);
            }
        }
    }

    public function testAutocommitWaitsForATable(): void
    {
        foreach ([true, false] as $passthrough) {
            $db = self::withUsers(['passthrough' => $passthrough]);
            $db->query('SET autocommit=0');
            foreach (['set autocommit=0', 'select @@autocommit', "SELECT 'FROM mdl_user'", 'SELECT 1 FROM DUAL', "SELECT EXTRACT(DAY FROM '2025-03-02')", 'SELECT * FROM (SELECT 2 AS n) s'] as $sql) {
                $db->query($sql);
                self::assertFalse($db->inTransaction(), $sql);
            }

            foreach ([
                'SELECT * FROM mdl_user',
                'SELECT (SELECT COUNT(*) FROM mdl_user)',
                'UPDATE mdl_user SET age = 3',
                "INSERT INTO mdl_user (name) SELECT 'a'",
            ] as $sql) {
                $db->query($sql);
                self::assertTrue($db->inTransaction(), $sql);
                $db->query('SELECT 1');
                self::assertTrue($db->inTransaction());
                $db->query('COMMIT');
                self::assertFalse($db->inTransaction());
            }
        }
    }

    public function testAutocommitCanBeTurnedOff(): void
    {
        foreach ([true, false] as $passthrough) {
            $engine = self::withUsers(['passthrough' => $passthrough]);
            $count = static fn (): int => (int) $engine->query('SELECT COUNT(*) FROM mdl_user')->rows[0][0];
            foreach (['SET autocommit=0', 'SET SESSION autocommit = OFF', 'SET @@autocommit = 0'] as $off) {
                $engine->query($off);
                $engine->query("INSERT INTO mdl_user (name) VALUES ('a')");
                self::assertSame(1, $count(), $off);
                $engine->query('ROLLBACK');
                self::assertSame(0, $count(), $off);
            }
            $engine->query("INSERT INTO mdl_user (name) VALUES ('a')");
            $engine->query('COMMIT');
            $engine->query("INSERT INTO mdl_user (name) VALUES ('b')");
            // Turning it on keeps what there was.
            $engine->query('SET autocommit = 1');
            $engine->query('ROLLBACK');
            self::assertSame(2, $count());
            $engine->query("INSERT INTO mdl_user (name) VALUES ('c')");
            $engine->query('ROLLBACK');
            self::assertSame(3, $count());
        }
    }

    public function testTimeColumnsKeepDurationsAndTheirDeclaredPrecision(): void
    {
        foreach ([true, false] as $passthrough) {
            $db = self::engine(['passthrough' => $passthrough]);
            $db->query('CREATE TABLE durations (id INT AUTO_INCREMENT PRIMARY KEY, tm TIME, t3 TIME(3) NOT NULL, t6 TIME(6) NOT NULL)');
            $db->query("INSERT INTO durations (tm,t3,t6) VALUES (140709,'25:22:05','1:2:3'),('-1 2:3:4','-1:02:03.5555','-1:02:03.0000005'),"
                . " ('23:59:59.5','00:59:59.9995',-15.15), ('-838:59:59','34 22:59:59','838:59:58.9999'),"
                . " (NULL,'2024-01-03 14:52:34.5555','20240103145234.1234')");
            self::assertSame([[null, '14:52:34.556', '14:52:34.123400']], $db->query('SELECT tm, t3, t6 FROM durations WHERE id=5')->rows);
            foreach (["'00:00:00.12345647'" => '00:00:00.123457', "'2024-01-03 14:52:34.12345647'" => '14:52:34.123456', '0.12345647' => '00:00:00.123456'] as $value => $stored) {
                $db->query("UPDATE durations SET t6=$value WHERE id=5");
                self::assertSame([[$stored]], $db->query('SELECT t6 FROM durations WHERE id=5')->rows);
            }
            $db->query("INSERT INTO durations (tm,t3,t6) SELECT '09:15','12:34:56.7894999','12:34:56.7891255'");
            $db->query("SET SESSION sql_mode='STRICT_TRANS_TABLES,TIME_TRUNCATE_FRACTIONAL'");
            $db->query("INSERT INTO durations (tm,t3,t6) VALUES ('12:34:56.500','12:34:56.7895','12:34:56.7891255')");
            $db->query("UPDATE durations SET tm='-00:00:00.5', t3='1 12', t6='-.5' WHERE id=5");
            $db->query('INSERT IGNORE INTO durations () VALUES ()');
            $db->query('INSERT IGNORE INTO durations (tm,t3,t6) VALUES (NULL,NULL,NULL)');
            self::assertSame([
                ['14:07:09', '25:22:05.000', '01:02:03.000000'],
                ['-26:03:04', '-01:02:03.556', '-01:02:03.000001'],
                ['24:00:00', '01:00:00.000', '-00:00:15.150000'],
                ['-838:59:59', '838:59:59.000', '838:59:58.999900'],
                ['00:00:00', '36:00:00.000', '-00:00:00.500000'],
                ['09:15:00', '12:34:56.790', '12:34:56.789126'],
                ['12:34:56', '12:34:56.789', '12:34:56.789125'],
                [null, '00:00:00.000', '00:00:00.000000'],
                [null, '00:00:00.000', '00:00:00.000000'],
            ], $db->query('SELECT tm, t3, t6 FROM durations ORDER BY id')->rows);
            $db->query('ALTER TABLE durations ADD COLUMN t4 TIME(4) NOT NULL');
            self::assertSame([['00:00:00.0000']], $db->query('SELECT DISTINCT t4 FROM durations')->rows);
        }
    }

    public function testInvalidTimesFailAtomicallyOrUseThePermissiveValue(): void
    {
        foreach ([true, false] as $passthrough) {
            $db = self::engine(['passthrough' => $passthrough]);
            $db->query('CREATE TABLE durations (id INT PRIMARY KEY, t TIME)');
            foreach (["'10:60:00'", "'00:00:60'", "'838:59:59.1'", "'-839:00:00'", "'35 00:00:00'", "'bad'", "'123x'", '126060', '8385960'] as $bad) {
                try {
                    $db->query("INSERT INTO durations VALUES (1,'10:00:00'),(2,$bad)");
                    self::fail($bad);
                } catch (QueryException $e) {
                    self::assertSame([1292, '22007', "Incorrect time value: '" . trim($bad, "'") . "'"], [$e->errno, $e->sqlState, $e->getMessage()]);
                }
            }
            self::assertSame([], $db->query('SELECT * FROM durations')->rows);
            $db->query("INSERT IGNORE INTO durations VALUES (1,'839:00:00'),(2,'-900:00:00'),(3,''),(4,'10:60:00'),(5,8385960),(6,'8385960'),(7,'123x')");
            $db->query("SET sql_mode=''");
            $db->query("INSERT INTO durations VALUES (8,-8385960),(9,'bad'),(10,'1234'),(11,'-00:00:00.499999'),(12,' 3:2:1  ')");
            self::assertSame([
                ['838:59:59'], ['-838:59:59'], ['00:00:00'], ['00:00:00'], ['838:59:59'], ['00:00:00'], ['00:01:23'],
                ['-838:59:59'], ['00:00:00'], ['00:12:34'], ['00:00:00'], ['03:02:01'],
            ], $db->query('SELECT t FROM durations ORDER BY id')->rows);
        }
    }

    public function testTimeKeepsMicrosecondPrecisionEvenAtZero(): void
    {
        $db = self::engine();
        $db->query('CREATE TABLE durations (id INT PRIMARY KEY, tm TIME(6))');
        $db->query("INSERT INTO durations VALUES (1,''), (2,'   ')");
        $db->query("INSERT IGNORE INTO durations VALUES (3,'bad'),(4,'x123'),(5,'-00:00:00.0000005'),(6,'12:34:56.0000009'),"
            . " (7,'1234.0000099'),(8,'10:10:60.341234'),(9,'2024-1-2 1:2')");
        self::assertSame([
            ['00:00:00.000000'], ['00:00:00.000000'], ['00:00:00.000000'], ['00:00:00.000000'],
            ['-00:00:00.000001'], ['12:34:56.000001'], ['00:12:34.000010'], ['00:00:00.000000'], ['01:02:00.000000'],
        ], $db->query('SELECT tm FROM durations ORDER BY id')->rows);
    }

    /** @param array<string, mixed> $options */
    #[DataProvider('pathProvider')]
    public function testADateExpressionIsEvaluatedOncePerRow(array $options): void
    {
        $engine = self::engine($options);
        $engine->query('CREATE TABLE d (id INT PRIMARY KEY, day DATE)');
        $engine->query('INSERT INTO d VALUES (1, NULL), (2, NULL)');
        $engine->query("UPDATE d SET day = IF(GET_LOCK('write', 0), '2020-03-19', '2020-03-20')");
        self::assertSame([[2]], $engine->query('SELECT RELEASE_ALL_LOCKS()')->rows);
        self::assertSame([['2020-03-19'], ['2020-03-19']], $engine->query('SELECT day FROM d')->rows);
        try {
            $engine->query("UPDATE d SET day = CONCAT('2024-02-', 28 + id)");
            self::fail('An impossible day must undo the entire UPDATE.');
        } catch (QueryException $error) {
            self::assertSame([1292, '22007', "Incorrect date value: '2024-02-30'"], [$error->errno, $error->sqlState, $error->getMessage()]);
        }
        self::assertSame([['2020-03-19'], ['2020-03-19']], $engine->query('SELECT day FROM d')->rows);
        $engine->query("UPDATE IGNORE d SET day = CONCAT('2024-02-', 28 + id)");
        self::assertSame([['2024-02-29'], ['0000-00-00']], $engine->query('SELECT day FROM d ORDER BY id')->rows);
    }

    /** @param array<string, mixed> $options */
    #[DataProvider('pathProvider')]
    public function testNumericAndCompactCalendarWrites(array $options): void
    {
        $engine = self::engine($options);
        $engine->query('CREATE TABLE d (id INT PRIMARY KEY, day DATE, dt DATETIME, ts TIMESTAMP(3) NULL)');
        foreach (['101' => '2000-01-01', '229' => '2000-02-29', '10101' => '2001-01-01', '11225' => '2001-12-25'] as $value => $date) {
            $engine->query("INSERT INTO d VALUES ($value, $value, $value, $value)");
            self::assertSame([[$date, "$date 00:00:00", "$date 00:00:00.000"]], $engine->query("SELECT day, dt, ts FROM d WHERE id = $value")->rows);
        }
        $engine->query("INSERT INTO d VALUES (1, '691231', '700101', '000101012345.5'), (2, '241231235959.8', '24-12-29', NULL)");
        $engine->query('INSERT INTO d (id, day, dt, ts) VALUES (3, 10101235959, 10101235959, 10101235959)');
        self::assertSame([
            ['2069-12-31', '1970-01-01 00:00:00', '2000-01-01 01:23:45.500'],
            ['2025-01-01', '2024-12-29 00:00:00', null],
            ['2001-01-01', '2001-01-01 23:59:59', '2001-01-01 23:59:59.000'],
        ], $engine->query('SELECT day, dt, ts FROM d WHERE id < 4 ORDER BY id')->rows);
        $engine->query('CREATE TABLE source_dates (n BIGINT)');
        $engine->query('INSERT INTO source_dates VALUES (20240229153000), (NULL)');
        $engine->query('INSERT INTO d SELECT IF(n IS NULL, 7, 6), n, n, n FROM source_dates');
        self::assertSame([
            ['2024-02-29', '2024-02-29 15:30:00', '2024-02-29 15:30:00.000'],
            [null, null, null],
        ], $engine->query('SELECT day, dt, ts FROM d WHERE id IN (6, 7) ORDER BY id')->rows);
        foreach (["'101'", "'10101'", "'240230'", '1', '230', '100', '0'] as $bad) {
            try {
                $engine->query("INSERT INTO d (id, day) VALUES (4, $bad)");
                self::fail($bad);
            } catch (QueryException $error) {
                self::assertSame([1292, '22007'], [$error->errno, $error->sqlState]);
            }
        }
        $engine->query("SET sql_mode = 'STRICT_ALL_TABLES'");
        $engine->query("INSERT INTO d VALUES (4, '000000', '000000000000', NULL), (5, '000010', '000100', NULL)");
        self::assertSame([['0000-00-00', '0000-00-00 00:00:00'], ['2000-00-10', '2000-01-00 00:00:00']], $engine->query('SELECT day, dt FROM d WHERE id IN (4, 5) ORDER BY id')->rows);
        $engine->query("INSERT INTO d VALUES (8, '00-00-00', '000000000000.000', NULL)");
        self::assertSame([['0000-00-00', '0000-00-00 00:00:00']], $engine->query('SELECT day, dt FROM d WHERE id = 8')->rows);
    }

    public function testADateRoundsBeforeDroppingTheTime(): void
    {
        $engine = self::engine();
        $engine->query('CREATE TABLE days (id INT, day DATE)');
        $engine->query("INSERT INTO days VALUES (1, '2024-02-29 23:59:59.499999'), (2, '2024-02-29 23:59:59.5')");
        $engine->query("SET sql_mode = 'STRICT_ALL_TABLES,TIME_TRUNCATE_FRACTIONAL'");
        $engine->query("INSERT INTO days VALUES (3, '2024-02-29 23:59:59.999999')");
        self::assertSame([['2024-02-29'], ['2024-03-01'], ['2024-02-29']], $engine->query('SELECT day FROM days ORDER BY id')->rows);
    }

    public function testADateThatDoesNotExist(): void
    {
        foreach ([true, false] as $passthrough) {
            $engine = self::engine(['passthrough' => $passthrough]);
            $engine->query('CREATE TABLE d (id INT, day DATE, moment DATETIME)');
            foreach ([
                "INSERT INTO d VALUES (1, '2024-02-30', NULL)" => "Incorrect date value: '2024-02-30' for column 'day' at row 1",
                "INSERT INTO d (moment) VALUES ('2023-02-29 10:00:00')" => "Incorrect datetime value: '2023-02-29 10:00:00' for column 'moment' at row 1",
            ] as $sql => $message) {
                try {
                    $engine->query($sql);
                    self::fail($sql);
                } catch (QueryException $e) {
                    self::assertSame([1292, '22007', $message], [$e->errno, $e->sqlState, $e->getMessage()]);
                }
            }
            $engine->query("SET SESSION sql_mode = ''");
            $engine->query("INSERT INTO d VALUES (1, '2024-02-30', '2023-02-29 10:00:00')");
            self::assertSame([['0000-00-00', '0000-00-00 00:00:00']], $engine->query('SELECT day, moment FROM d')->rows);
        }
    }

    public function testANamelessStringIsCalledLikeItsText(): void
    {
        foreach ([true, false] as $passthrough) {
            $engine = self::engine(['passthrough' => $passthrough]);
            self::assertSame(['abc', "it's", 'dq', 'x'], $engine->query("SELECT 'abc', 'it''s', \"dq\", 'abc' AS x")->columns);
        }
    }

    /** Written in both columns, the function would give two values. */
    public function testAColumnThatHasJustGotARandomValueIsNotRead(): void
    {
        $engine = Engine::open(':memory:', ['translator' => MYSQL_SHIM_TRANSLATOR]);
        $engine->query('CREATE TABLE t (id INT, a VARCHAR(40), b VARCHAR(40))');
        $engine->query('INSERT INTO t (id) VALUES (1), (2)');
        $engine->query('UPDATE t SET a = UUID(), b = id');
        self::assertSame([[2, '1', '2']], $engine->query('SELECT COUNT(DISTINCT a), MIN(b), MAX(b) FROM t')->rows);
        try {
            $engine->query('update t set a = uuid(), b = a');
            self::fail('It should be refused.');
        } catch (QueryException $e) {
            self::assertSame(1235, $e->errno);
        }
        self::assertSame([['1'], ['2']], $engine->query('SELECT b FROM t ORDER BY b')->rows);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    private const AMOUNTS = 'CREATE TABLE amounts (id INT AUTO_INCREMENT PRIMARY KEY, price DECIMAL(10,2), rate DECIMAL(15,6), qty DECIMAL(10,3), units INT, ratio DOUBLE, code VARCHAR(9))';
    private const PRICED = "INSERT INTO amounts (price, rate, qty, units, ratio, code) VALUES (1.5, 1, 1, 3, 1.5, 'a'), (1, 1234.567891, 2.5, 4, 2, 'b'), (-15, 7.5, 0, 5, 2.25, 'a'), (0.10, 0.1, 0.125, 6, 0.1, 'b'),"
        . " (53.97, 1, NULL, 7, NULL, 'c'), (NULL, NULL, NULL, NULL, NULL, 'c')";

    private static function amounts(array $options): Engine
    {
        $engine = self::engine($options);
        $engine->query(self::AMOUNTS);
        $engine->query(self::PRICED);

        return $engine;
    }

    /** @param array<string, list<list<mixed>>> $answers The rows of each statement, which a cursor gives too. */
    private static function assertAnswers(Engine $engine, array $answers): void
    {
        foreach ($answers as $sql => $rows) {
            self::assertSame($rows, $engine->query($sql)->rows, $sql);
            // A cursor is for a SELECT.
            self::assertSame($rows, str_starts_with($sql, 'WITH') ? $rows : iterator_to_array($engine->cursor($sql)), $sql);
        }
    }

    #[DataProvider('pathProvider')]
    public function testSelectComparesATextColumnWithANumber(array $options): void
    {
        foreach (['', ', KEY by_code (code)'] as $index) {
            $db = self::engine($options);
            $db->query("CREATE TABLE t (id INT PRIMARY KEY, code VARCHAR(20)$index)");
            $db->query("INSERT INTO t VALUES (1, 'abc'), (2, '05'), (3, ' 5'), (4, '5x'), (5, '5'), (6, NULL)");
            $five = [[2], [3], [4], [5]];
            self::assertAnswers($db, [
                "SELECT id FROM t WHERE code = '5'" => [[5]],
                'SELECT id FROM t WHERE code = 5 ORDER BY id' => $five,
                'SELECT id FROM t WHERE 5 = code ORDER BY id' => $five,
                'SELECT id FROM t WHERE code != 5' => [[1]],
                'SELECT id FROM t WHERE code <=> 0' => [[1]],
                'SELECT id FROM t WHERE code IN (5, 6) ORDER BY id' => $five,
                'SELECT id FROM t WHERE code IN (NULL, 5) ORDER BY id' => $five,
                'SELECT id FROM t WHERE code NOT IN (5, NULL)' => [],
                'SELECT id FROM t WHERE code NOT IN (5, 6)' => [[1]],
                "SELECT id FROM t WHERE code IN ('5', '7')" => [[5]],
                'SELECT code = 5, CASE code WHEN 0 THEN 1 ELSE 2 END, NULLIF(code, 5) FROM t ORDER BY id' => [
                    [0, 1, 'abc'], [1, 2, null], [1, 2, null], [1, 2, null], [1, 2, null], [null, 2, null],
                ],
            ]);
            self::assertSame(1, $db->query('DELETE FROM t WHERE code = 5')->affectedRows);
            self::assertSame([[2], [3], [4]], $db->query('SELECT id FROM t WHERE code = 5 ORDER BY id')->rows);
        }
    }

    #[DataProvider('pathProvider')]
    public function testSelectComparesNumericExpressionsWithThePrefixOfAString(array $options): void
    {
        $db = self::engine($options);
        self::assertAnswers($db, [
            "  select 12 = '12abc', 0 = 'abc', 'abc' = 0, '05' = 5, '5x' = 5, 'abc' = '0'" => [[1, 1, 1, 1, 1, 0]],
            "SELECT '+1.5e2 kg' = 150, 2.5 = '2.5 years', '12a' < 13, '12a' <=> 12, 12 <> '12abc', '5x' > '5'" => [[1, 1, 1, 1, 0, 1]],
            "SELECT 2 + 3 = '5x', LENGTH('abc') = '3xyz', '4x' BETWEEN 3 AND 6, 12 NOT BETWEEN '11x' AND '15x'" => [[1, 1, 1, 0]],
            "SELECT CASE 0 WHEN 'abc' THEN 3 ELSE 4 END, CASE ' 5kg' WHEN 5 THEN 6 ELSE 7 END, NULLIF('3x', 3), NULLIF(0, 'abc')" => [[3, 6, null, null]],
            "SELECT 5 IN ('5x', '6abc'), 0 IN ('abc', NULL), 4 NOT IN ('abc', NULL), '5x' IN (5, 6), 'abc' IN (0), NULL = 'abc'" => [[1, 1, null, 1, 1, null]],
            "SELECT 0 = '', '1e+' = 1, ' -2e-2x' = -0.02, 0 = '0x11', -0.001 = '-.001x', 'null' <=> NULL, 5 IN (' 5 ', NULL)" => [[1, 1, 1, 1, 1, 0, 1]],
        ]);
        $db->query('CREATE TABLE u (day DATE)');
        $db->query("INSERT INTO u VALUES ('2024-01-03')");
        self::assertAnswers($db, [
            "SELECT '2024-02-29' BETWEEN day AND 20240510, '2024-02-29' BETWEEN 2023 AND day, '20240106x' BETWEEN day AND 20240107, '2024-02-29' BETWEEN 1 AND 3000, 'abc' BETWEEN 1 AND day, '20240104' NOT BETWEEN 20240102 AND day FROM u" => [[0, 1, 1, 1, 0, 1]],
        ]);

        $db->query('CREATE TABLE t (n INT)');
        $db->query('INSERT INTO t VALUES (1)');
        foreach (["0 = 'abc'", "0 IN ('abc')", "'abc' IN (0)", "n IN (SELECT 1 WHERE 0 = 'abc')"] as $test) {
            self::assertSame(0, $db->query("DELETE FROM t WHERE $test")->affectedRows);
        }
    }

    /** Every text is what MySQL 8.4 and MariaDB 11.8 give: tests/differential/cases/writes.php has these statements. */
    #[DataProvider('pathProvider')]
    public function testADecimalColumnIsReadWithTheDigitsOfItsScale(array $options): void
    {
        $engine = self::amounts($options);
        self::assertAnswers($engine, [
            'SELECT price, rate, qty FROM amounts ORDER BY id' => [['1.50', '1.000000', '1.000'], ['1.00', '1234.567891', '2.500'], ['-15.00', '7.500000', '0.000'], ['0.10', '0.100000', '0.125'],
                ['53.97', '1.000000', null], [null, null, null]],
            'SELECT * FROM amounts WHERE id IN (2, 5, 6) ORDER BY id' => [[2, '1.00', '1234.567891', '2.500', 4, 2.0, 'b'], [5, '53.97', '1.000000', null, 7, null, 'c'], [6, null, null, null, null, null, 'c']],
            'SELECT a.price AS p, a.rate r, a.qty AS price FROM amounts a WHERE id < 3 ORDER BY id' => [['1.50', '1.000000', '1.000'], ['1.00', '1234.567891', '2.500']],
            'SELECT a.*, price AS again FROM amounts a WHERE id = 3' => [[3, '-15.00', '7.500000', '0.000', 5, 2.25, 'a', '-15.00']],
            'SELECT b.code, a.* FROM amounts a JOIN amounts b ON b.id = a.id WHERE a.id = 4' => [['b', 4, '0.10', '0.100000', '0.125', 6, 0.1, 'b']],
            'SELECT DISTINCT price FROM amounts ORDER BY price' => [[null], ['-15.00'], ['0.10'], ['1.00'], ['1.50'], ['53.97']],
            'SELECT price, COUNT(*) FROM amounts GROUP BY price ORDER BY price DESC LIMIT 2' => [['53.97', 1], ['1.50', 1]],
            "SELECT price FROM amounts WHERE price = 1.5 OR price = '0.1' OR price > 50 ORDER BY id" => [['1.50'], ['0.10'], ['53.97']],
            'SELECT id, price FROM amounts WHERE price BETWEEN 0.1 AND 1.5 ORDER BY price DESC, id' => [[1, '1.50'], [2, '1.00'], [4, '0.10']],
            // A DOUBLE and an integer are the numbers that they were.
            'SELECT ratio, units FROM amounts WHERE id < 3 ORDER BY id' => [[1.5, 3], [2.0, 4]],
        ]);

        // More digits than the column has are rounded when they are written, and a text is a number there.
        $engine->query("INSERT INTO amounts (price, rate) VALUES (1.005, 1.0000005), (2.675, 2.9999995), ('3.10', '4.50')");
        $engine->query('UPDATE amounts SET price = price * 1.21 WHERE id = 1');
        $engine->query('CREATE TEMPORARY TABLE drafts (id INT, price DECIMAL(8,3))');
        $engine->query('INSERT INTO drafts VALUES (1, 1.5), (2, 2)');
        self::assertAnswers($engine, [
            'SELECT price, rate FROM amounts WHERE id > 6 ORDER BY id' => [['1.01', '1.000001'], ['2.68', '3.000000'], ['3.10', '4.500000']],
            'SELECT price FROM amounts WHERE id = 1' => [['1.82']],
            'SELECT price FROM drafts ORDER BY id' => [['1.500'], ['2.000']],
            'SELECT * FROM drafts ORDER BY id' => [[1, '1.500'], [2, '2.000']],
        ]);

        // The scale is the one that the column has now.
        $engine->query('ALTER TABLE amounts MODIFY price DECIMAL(12,4)');
        self::assertAnswers($engine, [
            'SELECT price FROM amounts WHERE id < 3 ORDER BY id' => [['1.8200'], ['1.0000']],
            'SELECT * FROM amounts WHERE id = 2' => [[2, '1.0000', '1234.567891', '2.500', 4, 2.0, 'b']],
        ]);
    }

    /** The scale of a sum, a product and a quotient, as "Precision Math" of the MySQL manual tells it. */
    #[DataProvider('pathProvider')]
    public function testWhatIsComputedFromADecimalHasTheScaleThatMysqlGivesIt(array $options): void
    {
        self::assertAnswers(self::amounts($options), [
            'SELECT SUM(price), AVG(price), MIN(price), MAX(rate), SUM(price * qty), SUM(units * 0.5) FROM amounts' => [['41.57', '8.314000', '-15.00', '1234.567891', '4.01250', '12.5']],
            'SELECT code, SUM(price) AS total, MAX(qty) FROM amounts GROUP BY code HAVING total > -20 ORDER BY total DESC' => [['c', '53.97', null], ['b', '1.10', '2.500'], ['a', '-13.50', '1.000']],
            'SELECT MOD(price, 2), price MOD 2, MOD(qty, 0.5), MOD(price, 4), MOD(price, 0.125) + 1 FROM amounts WHERE id > 2 ORDER BY id' => [
                ['-1.00', '-1.00', '0.000', '-3.00', '1.000'], ['0.10', '0.10', '0.125', '0.10', '1.100'], ['1.97', '1.97', null, '1.97', '1.095'], [null, null, null, null, null],
            ],
            // Seventeen digits after the point, of numbers that are short ones.
            'SELECT price * rate * rate * 1.000 FROM amounts WHERE id IN (3, 5) ORDER BY id' => [['-843.75000000000000000'], ['53.97000000000000000']],
            // A window gives the value of another row, and LAG() and LEAD() the longest scale of the value and of what there is without one.
            'SELECT LAG(price) OVER (ORDER BY id), LEAD(price, 1) OVER (ORDER BY id), FIRST_VALUE(price) OVER w, LAST_VALUE(price) OVER w, NTH_VALUE(price, 2) OVER w FROM amounts WHERE id IN (1, 3, 5) WINDOW w AS (ORDER BY id) ORDER BY id' => [
                [null, '-15.00', '1.50', '1.50', null], ['1.50', '53.97', '1.50', '-15.00', '-15.00'], ['-15.00', null, '1.50', '53.97', '-15.00'],
            ],
            'SELECT LAG(price, 1, 0) OVER (ORDER BY id), LAG(price, 1, 0.125) OVER (ORDER BY id), LEAD(price, 1, rate) OVER (ORDER BY id), LAG(units, 1, 0.5) OVER (ORDER BY id), LAG(price, 1, NULL) OVER (ORDER BY id) FROM amounts WHERE id IN (1, 3) ORDER BY id' => [
                ['0.00', '0.125', '-15.000000', '0.5', null], ['1.50', '1.500', '7.500000', '3.0', '1.50'],
            ],
            'SELECT LAG(units) OVER (ORDER BY id), LAG(ratio) OVER (ORDER BY id), LAG(code) OVER (ORDER BY id), price - LAG(price) OVER (ORDER BY id), ROUND(LAG(price) OVER (ORDER BY id), 1) FROM amounts WHERE id IN (1, 3) ORDER BY id' => [
                [null, null, null, null, null], [3, 1.5, 'a', '-16.50', '1.5'],
            ],
            'SELECT price * 2, price / 3, price + rate, price - qty, price * rate, -price, price % 2, price + 1, price * units, units / 4, units * 1.10 FROM amounts WHERE id IN (2, 3, 4, 6) ORDER BY id' => [
                ['2.00', '0.333333', '1235.567891', '-1.500', '1234.56789100', '-1.00', '1.00', '2.00', '4.00', '1.0000', '4.40'],
                ['-30.00', '-5.000000', '-7.500000', '-15.000', '-112.50000000', '15.00', '-1.00', '-14.00', '-75.00', '1.2500', '5.50'],
                ['0.20', '0.033333', '0.200000', '-0.025', '0.01000000', '-0.10', '0.10', '1.10', '0.60', '1.5000', '6.60'],
                [null, null, null, null, null, null, null, null, null, null, null],
            ],
            // With a DOUBLE it is a DOUBLE.
            'SELECT price * ratio, price + ratio FROM amounts WHERE id < 3 ORDER BY id' => [[2.25, 3.0], [2.0, 3.0]],
            'SELECT ROUND(price * rate, 2), ROUND(price / 3, 2), ROUND(price, 1), ROUND(rate, 2), TRUNCATE(rate, 3), TRUNCATE(price, 1), ROUND(units / 4, 1) FROM amounts WHERE id IN (2, 3, 5) ORDER BY id' => [
                ['1234.57', '0.33', '1.0', '1234.57', '1234.567', '1.0', '1.0'],
                ['-112.50', '-5.00', '-15.0', '7.50', '7.500', '-15.0', '1.3'],
                ['53.97', '17.99', '54.0', '1.00', '1.000', '53.9', '1.8'],
            ],
            'SELECT ABS(price), COALESCE(qty, 0), COALESCE(qty, price), IFNULL(qty, 0), NULLIF(price, 1), GREATEST(price, 0), LEAST(price, rate) FROM amounts WHERE id IN (2, 3, 5) ORDER BY id' => [
                ['1.00', '2.500', '2.500', '2.500', null, '1.00', '1.000000'],
                ['15.00', '0.000', '0.000', '0.000', '-15.00', '0.00', '-15.000000'],
                ['53.97', '0.000', '53.970', '0.000', '53.97', '53.97', '1.000000'],
            ],
            "SELECT CAST(price AS DECIMAL(10,4)), CAST(units AS DECIMAL(10,2)), CAST('1.5' AS DECIMAL(10,3)), CAST(1.999 AS DECIMAL(10,2)), CAST(ratio AS DECIMAL(5,1)) FROM amounts WHERE id = 3" => [['-15.0000', '5.00', '1.500', '2.00', '2.3']],
            'SELECT SUM(price) - SUM(COALESCE(qty, 0)) AS balance, SUM(price - COALESCE(qty, 0)) AS net, SUM(price) * 1.21, ROUND(SUM(price) * 0.21, 2), SUM(price) / 3 FROM amounts' => [['37.945', '37.945', '50.2997', '8.73', '13.856667']],
            'SELECT (SELECT SUM(price) FROM amounts) AS total, (SELECT rate FROM amounts WHERE id = 2) AS one, t.s, t.m FROM (SELECT SUM(price) AS s, MAX(rate) AS m FROM amounts) t' => [['41.57', '1234.567891', '41.57', '1234.567891']],
            'SELECT * FROM (SELECT code, SUM(price) AS total, price * 2 AS twice FROM amounts GROUP BY code, price) t ORDER BY code, twice' => [['a', '-15.00', '-30.00'], ['a', '1.50', '3.00'], ['b', '0.10', '0.20'], ['b', '1.00', '2.00'],
                ['c', null, null], ['c', '53.97', '107.94']],
            // The name of another DECIMAL column does not give its scale.
            'SELECT t.* FROM (SELECT qty AS price, price * 2 AS twice FROM amounts WHERE id < 3) t ORDER BY twice' => [['2.500', '2.00'], ['1.000', '3.00']],
            'WITH w AS (SELECT price AS p, qty FROM amounts WHERE id < 4) SELECT p, qty * 2 FROM w ORDER BY p' => [['-15.00', '0.000'], ['1.00', '5.000'], ['1.50', '2.000']],
            'WITH w AS (SELECT price AS p, qty FROM amounts WHERE id < 4) SELECT * FROM w ORDER BY p' => [['-15.00', '0.000'], ['1.00', '2.500'], ['1.50', '1.000']],
            // A UNION has the longest scale of its queries.
            'SELECT price FROM amounts WHERE id = 1 UNION ALL SELECT qty FROM amounts WHERE id = 2' => [['1.500'], ['2.500']],
            'SELECT price FROM amounts WHERE id = 1 UNION ALL SELECT units FROM amounts WHERE id = 2' => [['1.50'], ['4.00']],
            'SELECT id, price, qty FROM amounts WHERE id = 1 UNION ALL SELECT id, qty, price FROM amounts WHERE id = 2' => [[1, '1.500', '1.000'], [2, '2.500', '1.000']],
            'SELECT * FROM amounts WHERE id = 1 UNION ALL SELECT id, qty, price, rate, units, ratio, code FROM amounts WHERE id = 2' => [[1, '1.500', '1.000000', '1.000000', 3, 1.5, 'a'], [2, '2.500', '1.000000', '1234.567891', 4, 2.0, 'b']],
            'SELECT 1.50, -0.50, 0.1 + 0.2, 10 / 4, 3 * 1.10, 2.5 * 2, 7 / 2 * 2, 1.5 + 1, 5.5 % 2, -(0.50), (0.50) / 3' => [['1.50', '-0.50', '0.3', '2.5000', '3.30', '5.0', '7.0000', '2.5', '1.5', '-0.50', '0.166667']],
            'SELECT 1.50' => [['1.50']],
            'SELECT price, .5 AS half FROM amounts WHERE id = 1' => [['1.50', '0.5']],
            // Half goes away from zero, and a zero has no sign.
            'SELECT ROUND(1.005, 2), ROUND(2.675, 2), ROUND(-1.25, 1), TRUNCATE(1.999, 2), ROUND(-0.001, 2), 0 * -1.5, CAST(-0.001 AS DECIMAL(5,2))' => [['1.01', '2.68', '-1.3', '1.99', '0.00', '0.0', '0.00']],
            // The ";" that ends a statement is not a piece of its last value.
            'SELECT 3 * 1.10;' => [['3.30']],
            'SELECT 3 * 1.10, 0.1e0 + 0.2e0 ;' => [['3.30', 0.30000000000000004]],
        ]);
    }

    /** Text conversions and the remaining differences in docs/known-differences.md. */
    #[DataProvider('pathProvider')]
    public function testDecimalTextConversionsAndRemainingDifferences(array $options): void
    {
        $engine = self::engine($options);
        self::assertSame([['2.5000']], $engine->query('SELECT CONCAT(5 / 2)')->rows);
        self::assertSame([[(string) PHP_INT_MAX]], $engine->query('SELECT SUM(' . PHP_INT_MAX . ')')->rows);
        $engine->query('CREATE TABLE amounts (id INT AUTO_INCREMENT PRIMARY KEY, price DECIMAL(10,2), rate DECIMAL(15,6), units INT, whole DECIMAL(10,0), big DECIMAL(30,10))');
        $engine->query('INSERT INTO amounts (price, rate, units, whole, big) VALUES (53.97, 1, 3, 7, 1.5), (-15, 7.5, 5, -9, 12345678901234567890.1234567891), (0.10, 0.1, 6, 0, 123456.5)');
        self::assertAnswers($engine, [
            "SELECT CONCAT(price, ' EUR'), CAST(price AS CHAR), LENGTH(price), CONCAT(price * 2, 'x'), CONCAT(ROUND(price, 1), 'x') FROM amounts WHERE id = 2" => [['-15.00 EUR', '-15.00', 6, '-30.00x', '-15.0x']],
            "SELECT CONCAT_WS(',', price, rate, units, whole), CAST(price AS CHAR(3)), CONVERT(price, CHAR), CHAR_LENGTH(price), OCTET_LENGTH(price) FROM amounts WHERE id = 2" => [['-15.00,7.500000,5,-9', '-15', '-15.00', 6, 6]],
            "SELECT CONCAT(0.100, 'x'), CONCAT(-0.00, 'x'), CONCAT(1.2e0, 'x'), CAST(10/4 AS CHAR), CONCAT(4000000000.00, 'x')" => [['0.100x', '0.00x', '1.2x', '2.5000', '4000000000.00x']],
            "SELECT id FROM amounts WHERE CONCAT(price, ' EUR') LIKE '%00 EUR'" => [[2]],
            'SELECT id FROM amounts WHERE LENGTH(price) IN (4)' => [[3]],
            'SELECT GROUP_CONCAT(price) FROM amounts' => [['53.97,-15.00,0.10']],
            'SELECT GROUP_CONCAT(DISTINCT price) FROM amounts WHERE id = 3' => [['0.10']],
            "SELECT GROUP_CONCAT(price ORDER BY price + 20 SEPARATOR ';') FROM amounts" => [['-15.00;0.10;53.97']],
            'SELECT CONCAT(SUM(price)), CAST(AVG(price) AS CHAR), LENGTH(MAX(price)) FROM amounts WHERE id = 0' => [[null, null, null]],
        ]);
        self::assertAnswers($engine, [
            'SELECT whole, ROUND(price), ROUND(price, -1), SUM(units), SUM(whole), TRUNCATE(price, 0) FROM amounts WHERE id = 1 GROUP BY id' => [['7', '54', '50', '3', '7', '53']],
            'SELECT MIN(whole), SUM(units), SUM(whole), COUNT(whole), MAX(units), AVG(units), SUM(units) + 1, SUM(units) * 2, SUM(1) FROM amounts' => [['-9', '14', '-2', 3, 6, '4.6667', '15', '28', '3']],
            'SELECT id, whole, whole * 2, id + whole, ABS(whole), ROUND(units), MOD(whole, 2) FROM amounts WHERE id = 1' => [[1, '7', '14', '8', '7', 3, '1']],
            'SELECT 1., ROUND(1.), 1.+1, 1.*3, 5./2, CAST(1 AS DECIMAL), CAST(1.50 AS DECIMAL(8,0)), CAST(1.50 AS SIGNED)' => [['1', '1', '2', '3', '2.5000', '1', '2', 2]],
            'SELECT SUM(DISTINCT id), AVG(id), COUNT(*), ROUND(1) FROM amounts' => [['6', '2.0000', 3, 1]],
            'SELECT 1 UNION ALL SELECT ROUND(1.5)' => [['1'], ['2']],
            'SELECT ROUND(1.5) UNION ALL SELECT 1' => [['2'], ['1']],
            'SELECT SUM(units), MIN(whole) FROM amounts WHERE id < 0' => [[null, null]],
            // MySQL: "12345678901234567890.1234567891" in the second row, which is more than the 15 digits of a REAL.
            'SELECT big FROM amounts ORDER BY id' => [['1.5000000000'], [1.2345678901234567e19], ['123456.5000000000']],
            'SELECT price * rate * rate * 1.000 FROM amounts WHERE id > 1 ORDER BY id' => [['-843.75000000000000000'], ['0.00100000000000000']],
            'SELECT 0.1 * 0.10000000 * 0.10000000, -0.01 * 0.10000000 * 0.10000000' => [['0.00100000000000000', '-0.000100000000000000']],
            "SELECT IFNULL(price, 'n/a'), IF(id = 1, price, 'x'), CASE WHEN id = 1 THEN price ELSE 'none' END FROM amounts ORDER BY id" => [
                ['53.97', '53.97', '53.97'], ['-15.00', 'x', 'none'], ['0.10', 'x', 'none'],
            ],
            "SELECT CASE id + 1 WHEN '2' THEN price WHEN '3' THEN rate ELSE '1.20' END, COALESCE(NULL, rate, price, 'n/a') FROM amounts ORDER BY id" => [
                ['53.97', '1.000000'], ['7.500000', '7.500000'], ['1.20', '0.100000'],
            ],
            "SELECT CONCAT('USD ', IFNULL(price, 'n/a')), IFNULL(price, '0') + 1, IF(id = 2, '0.01', rate), IF(id = 1, whole, 'x') FROM amounts WHERE id = 2" => [['USD -15.00', -14.0, '0.01', 'x']],
            "SELECT IFNULL(whole, 'x'), CASE id WHEN 1 THEN rate ELSE 'none' END FROM amounts WHERE id = 1" => [['7', '1.000000']],
            'SELECT price FROM amounts WHERE id = 2 UNION ALL SELECT NULL' => [['-15.00'], [null]],
            'SELECT NULL UNION ALL SELECT price FROM amounts WHERE id = 2' => [[null], ['-15.00']],
            'SELECT sub.p + 1 FROM (SELECT NULL AS p UNION ALL SELECT price FROM amounts WHERE id = 2) sub' => [[null], ['-14.00']],
            "SELECT price FROM amounts WHERE id = 2 UNION ALL SELECT 'x'" => [['-15.00'], ['x']],
            "SELECT price FROM amounts WHERE id = 2 UNION SELECT '-15.00'" => [['-15.00']],
            "SELECT '1.20' UNION ALL SELECT price FROM amounts WHERE id = 2" => [['1.20'], ['-15.00']],
            "SELECT 1.50 UNION ALL SELECT 'n/a' UNION ALL SELECT 2.350" => [['1.50'], ['n/a'], ['2.350']],
            "SELECT (SELECT price FROM amounts WHERE id = 2 UNION ALL SELECT 'none' LIMIT 1)" => [['-15.00']],
            "SELECT price, id FROM amounts WHERE id = 3 UNION ALL SELECT 'n/a', 4" => [['0.10', 3], ['n/a', 4]],
            'SELECT (SELECT MAX(price) FROM amounts) + 1, (SELECT rate FROM amounts WHERE id = 1) * 2' => [['54.97', '2.000000']],
            'SELECT (SELECT price FROM amounts WHERE id = 2 UNION ALL SELECT NULL LIMIT 1) / 3, (SELECT NULL) + 3.14' => [['-5.000000', null]],
            'SELECT a.id, (SELECT b.price FROM amounts b WHERE b.id = a.id) * a.rate FROM amounts a WHERE a.id < 3 ORDER BY a.id' => [[1, '53.97000000'], [2, '-112.50000000']],
            "SELECT CONCAT('USD ', (SELECT price FROM amounts WHERE id = 2)), COALESCE(NULL, (SELECT price FROM amounts WHERE id = 2), 0)" => [['USD -15.00', '-15.00']],
            // MySQL: "0", "7.500000" and "0" in the second row, "53.97" three times in the first one. MariaDB gives these.
            'SELECT IF(price > 0, price, 0), IF(price > 0, price, rate), CASE WHEN price > 0 THEN price ELSE 0 END FROM amounts WHERE id < 3 ORDER BY id' => [['53.97', '53.970000', '53.97'], ['0.00', '7.500000', '0.00']],
        ]);
        // These are the ones of MySQL, and MariaDB gives "53.9700", "53.9700" and "1.200".
        self::assertAnswers($engine, ['SELECT ROUND(price, 4), TRUNCATE(price, 4), ROUND(1.2, 3), ROUND(price, 2), ROUND(rate, 4) FROM amounts WHERE id = 1' => [['53.97', '53.97', '1.2', '53.97', '1.0000']]]);

        // A value that was written behind the engine with more digits is rounded wherever it is read.
        $engine->pdo()->exec('UPDATE amounts SET price = 1.239 WHERE id = 3');
        self::assertAnswers($engine, [
            'SELECT * FROM amounts WHERE id = 3' => [[3, '1.24', '0.100000', 6, '0', '123456.5000000000']],
            'SELECT price, id FROM amounts WHERE id = 3' => [['1.24', 3]],
        ]);

        // No name in these queries uses double quotes.
        $engine->query("SET SESSION sql_mode = 'ANSI_QUOTES'");
        self::assertAnswers($engine, [
            'SELECT price, price * 2 FROM amounts WHERE id = 1' => [['53.97', '107.94']],
            'SELECT * FROM amounts WHERE id = 1' => [[1, '53.97', '1.000000', 3, '7', '1.5000000000']],
        ]);
        $engine->query("SET SESSION sql_mode = ''");
        self::assertAnswers($engine, ['SELECT price, price * 2 FROM amounts WHERE id = 1' => [['53.97', '107.94']]]);
    }

    /**
     * A versioned index hint leaves each selected column's own scale intact, even under another name.
     *
     * @param array<string, mixed> $options
     */
    #[DataProvider('pathProvider')]
    public function testAScaleIsNeverTakenByTheNameOfAColumn(array $options): void
    {
        $engine = self::engine($options);
        $engine->query('CREATE TABLE items (id INT PRIMARY KEY, qty INT, price DECIMAL(10,2), cost DECIMAL(12,4), w DOUBLE, name VARCHAR(20))');
        $engine->query("INSERT INTO items VALUES (1, 3, 9.99, 0.1, 2.5, 'a'), (2, 4, -15, 1.5, 0.5, 'b')");
        self::assertAnswers($engine, [
            // As MySQL: an integer and a DOUBLE.
            'SELECT qty AS price, w AS cost FROM items /*!40100 FORCE INDEX (PRIMARY) */ ORDER BY 1' => [[3, 2.5], [4, 0.5]],
            'SELECT cost AS price FROM items /*!40100 FORCE INDEX (PRIMARY) */ ORDER BY 1' => [['0.1000'], ['1.5000']],
            'SELECT price / 3 AS q, SUM(price) AS s FROM items /*!40100 FORCE INDEX (PRIMARY) */' => [['3.330000', '-5.01']],
            'SELECT * FROM items /*!40100 FORCE INDEX (PRIMARY) */ WHERE id = 1' => [[1, 3, '9.99', '0.1000', 2.5, 'a']],
            'SELECT id /*!40100 , price */ /*!99999 , absent */ FROM items /*!40100 WHERE id = 2 */' => [[2, '-15.00']],
            'SELECT qty AS price, w AS cost FROM items ORDER BY 1' => [[3, 2.5], [4, 0.5]],
            'SELECT cost AS price, price AS cost FROM items ORDER BY 1' => [['0.1000', '9.99'], ['1.5000', '-15.00']],
            // A query in FROM gives a column the name of another one.
            'SELECT x.* FROM (SELECT qty AS price, cost AS qty, id FROM items) x ORDER BY id' => [[3, '0.1000', 1], [4, '1.5000', 2]],
            'SELECT * FROM (SELECT qty AS price, price AS cost FROM items WHERE id = 1) x' => [[3, '9.99']],
        ]);
    }

    /**
     * A column with more digits than a REAL holds shows the zeros of its scale when its number is a short one. The
     * answers of MySQL 8.4 and MariaDB 11.8: Omeka S keeps the numbers of NumericDataTypes in a NUMERIC(32,16).
     *
     * @param array<string, mixed> $options
     */
    #[DataProvider('pathProvider')]
    public function testAWideDecimalShowsTheZerosOfItsScale(array $options): void
    {
        $engine = self::engine($options);
        $engine->query('CREATE TABLE numeric_value (id INT PRIMARY KEY, value NUMERIC(32, 16), small DECIMAL(10, 2))');
        $engine->query('INSERT INTO numeric_value VALUES (1, 42, 1.5), (2, 9007199254740993, 2), (3, -0.5, 0), (4, 1234567890123456.1234567890123456, 99999999.99), (5, 1234567890.5, 1), (6, 0.1, 2)');
        self::assertAnswers($engine, [
            'SELECT id, value, small FROM numeric_value WHERE id IN (1, 3, 5, 6) ORDER BY id' => [[1, '42.0000000000000000', '1.50'], [3, '-0.5000000000000000', '0.00'], [5, '1234567890.5000000000000000', '1.00'],
                [6, '0.1000000000000000', '2.00']],
            'SELECT * FROM numeric_value WHERE id = 1' => [[1, '42.0000000000000000', '1.50']],
            'SELECT value * 2, value + small, value / 4, -value, ABS(value), ROUND(value, 2), COALESCE(value, 0) FROM numeric_value WHERE id IN (1, 3) ORDER BY id' => [
                ['84.0000000000000000', '43.5000000000000000', '10.50000000000000000000', '-42.0000000000000000', '42.0000000000000000', '42.00', '42.0000000000000000'],
                ['-1.0000000000000000', '-0.5000000000000000', '-0.12500000000000000000', '0.5000000000000000', '0.5000000000000000', '-0.50', '-0.5000000000000000'],
            ],
            'SELECT SUM(value), MAX(value), MIN(small) FROM numeric_value WHERE id IN (1, 3)' => [['41.5000000000000000', '42.0000000000000000', '0.00']],
            // More digits than a REAL holds: MySQL gives "9007199254740993.0000000000000000" and "1234567890123456.1234567890123456".
            'SELECT value FROM numeric_value WHERE id IN (2, 4) ORDER BY id' => [[9007199254740992.0], [1234567890123456.0]],
        ]);
        // SQLite rounds this one to a short number when it stores it, so it looks exact. MySQL gives "99999999999999.999999".
        $engine->query('CREATE TABLE near (price DECIMAL(20, 6))');
        $engine->query('INSERT INTO near VALUES (99999999999999.999999)');
        self::assertAnswers($engine, ['SELECT price FROM near' => [['100000000000000.000000']]]);
    }

    public static function pathProvider(): iterable
    {
        yield 'direct' => [[]];
        yield 'translated' => [['passthrough' => false]];
    }

    private const COUNTERS = 'CREATE TABLE c (id INT AUTO_INCREMENT PRIMARY KEY, k VARCHAR(20) NOT NULL UNIQUE, v INT NOT NULL DEFAULT 0, note VARCHAR(20), amount DECIMAL(10,2), made DATETIME, f DOUBLE)';
    private const COUNTED = "INSERT INTO c (k, v, note, amount, made, f) VALUES ('a', 1, 'x', 1.50, '2024-01-05 10:00:00', 0.5), ('b', 1, NULL, NULL, NULL, NULL), ('c', 2, 'X', 2.00, '2024-01-06 00:00:00', 1)";

    /**
     * The rows that each statement changes, as MySQL 8.4 and MariaDB 11.8 count them with their default flags.
     *
     * @param array<string, mixed> $options
     */
    #[DataProvider('pathProvider')]
    public function testUserVariablesCountOnlyTheRowsThatChange(array $options): void
    {
        $db = self::engine($options);
        $db->query('CREATE TABLE counters (id INT PRIMARY KEY, n INT, s VARCHAR(8))');
        $db->query("INSERT INTO counters VALUES (1, 1, 'A'), (2, 2, 'a'), (3, NULL, NULL)");
        foreach ([
            ["SET @One = 1, @tag = 'a'", 0],
            ['UPDATE counters SET n = @one WHERE id = 1', 0],
            ['UPDATE counters SET n = @ONE WHERE id = 2', 1],
            ['UPDATE counters SET n = @missing WHERE id = 3', 0],
            ['UPDATE counters SET s = @tag WHERE id < 3', 1],
            ['UPDATE counters AS c SET c.n = @one, c.s = @tag WHERE c.id < 3', 0],
            ['SET @one = 2', 0],
            ['UPDATE counters SET n = @one ORDER BY id LIMIT 2', 2],
            ['UPDATE counters SET n = @one ORDER BY id LIMIT 2', 0],
            ["INSERT INTO counters VALUES (1, 1, 'a') ON DUPLICATE KEY UPDATE n = @one", 0],
            ['SET @one = 3', 0],
            ["INSERT INTO counters VALUES (1, 1, 'a') ON DUPLICATE KEY UPDATE n = @one", 2],
        ] as [$sql, $expected]) {
            self::assertSame($expected, $db->query($sql)->affectedRows, $sql);
            self::assertSame([[$expected]], $db->query('SELECT ROW_COUNT()')->rows, $sql);
        }
        self::assertSame([[1, 3, 'a'], [2, 2, 'a'], [3, null, null]], $db->query('SELECT * FROM counters ORDER BY id')->rows);
    }

    /** @param array<string, mixed> $options */
    #[DataProvider('pathProvider')]
    public function testAnUpdateCountsTheRowsThatItChanges(array $options): void
    {
        $engine = self::engine($options);
        $engine->query(self::COUNTERS);
        $engine->query(self::COUNTED);
        foreach ([
            ["UPDATE c SET v = 1 WHERE k = 'a'", 0],
            ['UPDATE c SET v = 1', 1],
            ['UPDATE c SET v = v', 0],
            ['UPDATE c SET v = v + 0, note = note WHERE id < 3', 0],
            ["UPDATE c SET v = c.v, note = CONCAT(`c`.`note`, '')", 0],
            ['UPDATE c SET v = v + 1, amount = c.v + 0 WHERE id = 2', 1],
            ['UPDATE c SET v = c.v - 1, amount = NULL WHERE id = 2', 1],
            ["UPDATE c SET note = 'x' WHERE k = 'a'", 0],
            // Only the case changes: it is another text.
            ["UPDATE c SET note = 'X' WHERE k = 'a'", 1],
            ["UPDATE c SET note = 'X' WHERE k = 'a'", 0],
            ["UPDATE c SET note = NULL WHERE k = 'b'", 0],
            ["UPDATE c SET note = '' WHERE k = 'b'", 1],
            ["UPDATE c SET note = NULL WHERE k = 'b'", 1],
            // What the column makes of the value is what counts.
            ["UPDATE c SET amount = 1.5 WHERE k = 'a'", 0],
            ["UPDATE c SET amount = '1.50' WHERE k = 'a'", 0],
            ["UPDATE c SET amount = 1.504 WHERE k = 'a'", 0],
            ["UPDATE c SET amount = 1.505 WHERE k = 'a'", 1],
            ["UPDATE c SET made = '2024-01-05 10:00:00' WHERE k = 'a'", 0],
            ["UPDATE c SET made = '2024-01-05T10:00:00' WHERE k = 'a'", 0],
            ["UPDATE c SET f = 0.5 WHERE k = 'a'", 0],
            ["UPDATE c SET f = 1 WHERE k = 'c'", 0],
            ["UPDATE c SET v = '1' WHERE k = 'a'", 0],
            ["UPDATE c SET v = 1.2 WHERE k = 'a'", 0],
            ["UPDATE c SET v = v + 1 WHERE k = 'a'", 1],
            // One of the two has the note already, and both get another number.
            ["UPDATE c SET v = v + 1, note = 'X' WHERE k IN ('a', 'b')", 2],
            ["UPDATE c SET v = 3, note = 'X' WHERE k IN ('a', 'b')", 1],
            ["UPDATE c SET note = CONCAT(UPPER(note), '') WHERE k = 'a' OR k = 'c'", 0],
            ["UPDATE c SET k = 'A' WHERE k = 'a'", 1],
            ["UPDATE c SET k = 'A ' WHERE id = 1", 1],
            ['UPDATE c SET id = id WHERE id = 1', 0],
            ['UPDATE `c` SET `c`.`id` = 1 WHERE `id` = 1;', 0],
            ["UPDATE c SET v = 3 WHERE k = \"A \" -- It's the same.", 0],
            ["UPDATE c SET k = 'it''s' WHERE k = 'b'", 1],
            ["UPDATE c SET k = 'it\\'s' WHERE id = 2", 0],
        ] as [$sql, $rows]) {
            self::assertSame($rows, $engine->query($sql)->affectedRows, $sql);
        }
        self::assertSame(
            [[1, 'A ', 3, 'X', '1.51', '2024-01-05 10:00:00', 0.5], [2, "it's", 3, 'X', null, null, null], [3, 'c', 1, 'X', '2.00', '2024-01-06 00:00:00', 1.0]],
            $engine->query('SELECT id, k, v, note, amount, made, f FROM c ORDER BY id')->rows,
        );
    }

    /**
     * The rows that are left out are only the ones that would stay as they are: a text is not the number that it
     * reads as, and TRUE is 1. Every count and every row is what MySQL 8.4 and MariaDB 11.8 give.
     *
     * @param array<string, mixed> $options
     */
    #[DataProvider('pathProvider')]
    public function testAnUpdateWritesEveryRowThatItChanges(array $options): void
    {
        $engine = self::engine($options);
        $engine->query('CREATE TABLE f (id INT PRIMARY KEY, i INT, t VARCHAR(20), d DECIMAL(10,2), dt DATE, tb VARCHAR(20) COLLATE utf8mb4_bin, t2 VARCHAR(20), flag TINYINT, note VARCHAR(20))');
        $engine->query("INSERT INTO f VALUES (1, 5, '05', 5, '2024-01-05', '5 ', '5', 2, ''), (6, 10, '1e1', 10, '2024-01-05', '10', '10.0', 0, 'abc'), (7, 2, 'TRUE', 0.5, '2024-02-29', '2 ', '+2', NULL, NULL),"
            . " (8, 3, '3', 3, NULL, '3', '3', 1, '1')");
        foreach ([
            // A text column that is given a column of numbers: '05' and '1e1' are not what 5 and 10 are stored as.
            ['UPDATE f SET t = i', 3, 'SELECT id, t FROM f ORDER BY id', [[1, '5'], [6, '10'], [7, '2'], [8, '3']]],
            ['UPDATE f SET t = i', 0, 'SELECT COUNT(*) FROM f', [[4]]],
            ['UPDATE f SET t2 = (i) WHERE id > 1', 2, 'SELECT id, t2 FROM f ORDER BY id', [[1, '5'], [6, '10'], [7, '2'], [8, '3']]],
            ['UPDATE f SET tb = i', 2, 'SELECT id, tb FROM f ORDER BY id', [[1, '5'], [6, '10'], [7, '2'], [8, '3']]],
            ["UPDATE f SET t = '05' WHERE id = 1", 1, 'SELECT t FROM f WHERE id = 1', [['05']]],
            ['UPDATE f SET t = ROUND(i) WHERE id = 1', 1, 'SELECT t FROM f WHERE id = 1', [['5']]],
            ['UPDATE f SET t = ABS(i), t2 = i + 0, tb = COALESCE(i, 0)', 0, 'SELECT id, t, t2, tb FROM f WHERE id > 6 ORDER BY id', [[7, '2', '2', '2'], [8, '3', '3', '3']]],
            // A column of numbers that is given a text keeps the number that the text reads as.
            ["UPDATE f SET t = '5.0', t2 = ' 5', tb = '5e0' WHERE id = 1", 1, 'SELECT t, t2, tb FROM f WHERE id = 1', [['5.0', ' 5', '5e0']]],
            ['UPDATE f SET i = t WHERE id = 1', 0, 'SELECT i FROM f WHERE id = 1', [[5]]],
            ['UPDATE f SET i = t2 WHERE id = 1', 0, 'SELECT i FROM f WHERE id = 1', [[5]]],
            ["UPDATE f SET i = '5.0' WHERE id = 1", 0, 'SELECT i FROM f WHERE id = 1', [[5]]],
            ["UPDATE f SET i = ' 5' WHERE id = 1", 0, 'SELECT i FROM f WHERE id = 1', [[5]]],
            ["UPDATE f SET d = '5.00', dt = 20240105 WHERE id = 1", 0, 'SELECT d, dt FROM f WHERE id = 1', [['5.00', '2024-01-05']]],
            ['UPDATE f SET d = t WHERE id = 1', 0, 'SELECT d FROM f WHERE id = 1', [['5.00']]],
            ["UPDATE f SET dt = '2024-1-5' WHERE id = 1", 0, 'SELECT dt FROM f WHERE id = 1', [['2024-01-05']]],
            // Each value is the one that the row had: the second one does not see the first.
            ['UPDATE f SET t = tb, tb = t2 WHERE id = 1', 1, 'SELECT * FROM f WHERE id = 1', [[1, 5, '5e0', '5.00', '2024-01-05', ' 5', ' 5', 2, '']]],
            // Two collations: the letters are compared byte by byte.
            ["UPDATE f SET t = 'a', tb = 'A' WHERE id = 6", 1, 'SELECT t, tb FROM f WHERE id = 6', [['a', 'A']]],
            ['UPDATE f SET t = tb WHERE id = 6', 1, 'SELECT t, tb FROM f WHERE id = 6', [['A', 'A']]],
            ['UPDATE f SET t = tb WHERE id = 6', 0, 'SELECT t, tb FROM f WHERE id = 6', [['A', 'A']]],
            ['UPDATE f SET tb = LOWER(t) WHERE id = 6', 1, 'SELECT t, tb FROM f WHERE id = 6', [['A', 'a']]],
            // TRUE is the number 1, and 2 is not it.
            ['UPDATE f SET flag = TRUE', 3, 'SELECT id, flag FROM f ORDER BY id', [[1, 1], [6, 1], [7, 1], [8, 1]]],
            ['UPDATE f SET flag = TRUE', 0, 'SELECT COUNT(*) FROM f WHERE flag = 1', [[4]]],
            ['UPDATE f SET i = TRUE WHERE id <> 6', 3, 'SELECT id, i FROM f ORDER BY id', [[1, 1], [6, 10], [7, 1], [8, 1]]],
            ['UPDATE f SET note = FALSE, t2 = false', 4, 'SELECT id, note, t2 FROM f ORDER BY id', [[1, '0', '0'], [6, '0', '0'], [7, '0', '0'], [8, '0', '0']]],
            ['UPDATE f SET note = FALSE, flag = true', 0, 'SELECT COUNT(*) FROM f', [[4]]],
            ['UPDATE f SET flag = FALSE WHERE id > 6', 2, 'SELECT id, flag FROM f ORDER BY id', [[1, 1], [6, 1], [7, 0], [8, 0]]],
        ] as [$sql, $count, $read, $rows]) {
            self::assertSame($count, $engine->query($sql)->affectedRows, $sql);
            self::assertSame($rows, $engine->query($read)->rows, $sql);
        }

        // Compare the bytes that will actually be stored, including conversions to and from text.
        $engine->query('CREATE TABLE h (id INT PRIMARY KEY, i INT, t VARCHAR(20), bl BLOB)');
        $engine->query("INSERT INTO h VALUES (1, 5, '5', '5'), (2, 7, 'x', 'X')");
        foreach ([
            ['UPDATE h SET bl = t', 1, [[1, '5', '5'], [2, 'x', 'x']]],
            ["UPDATE h SET bl = '5' WHERE id = 1", 0, [[1, '5', '5'], [2, 'x', 'x']]],
            ['UPDATE h SET bl = i', 1, [[1, '5', '5'], [2, 'x', '7']]],
            ['UPDATE h SET t = bl', 1, [[1, '5', '5'], [2, '7', '7']]],
        ] as [$sql, $count, $rows]) {
            self::assertSame($count, $engine->query($sql)->affectedRows, $sql);
            self::assertSame($rows, $engine->query('SELECT id, t, bl FROM h ORDER BY id')->rows, $sql);
        }
    }

    /** @param array<string, mixed> $options */
    #[DataProvider('pathProvider')]
    public function testUpdateAndUpsertCompareTheValueAfterConversion(array $options): void
    {
        $engine = self::engine($options);
        $engine->query('CREATE TEMPORARY TABLE u (id INT PRIMARY KEY, tm TIME, y YEAR, b VARBINARY(2), dt DATETIME, s VARCHAR(3))');
        $engine->query("INSERT INTO u VALUES (1,'10:00:00',2024,'a','2024-01-01','abc'), (2,NULL,NULL,NULL,NULL,NULL)");
        foreach ([
            ["UPDATE u SET tm=100000, y=24, b='a', dt=dt WHERE id=1", 0],
            ["UPDATE u SET tm='10:00', y=24, b='a', dt='2024-01-01'", 1],
            ["UPDATE u SET tm='10:00', y=24, b='a', dt='2024-01-01'", 0],
            ["INSERT INTO u (id) VALUES (1) ON DUPLICATE KEY UPDATE tm=100000,y=24,b='a'", 0],
            ["UPDATE u SET s='abc  ' WHERE id=1", 0],
            ["SET sql_mode=''", 0],
            ["UPDATE u SET s='abcdef',b='a12' WHERE id=1", 1],
            ["UPDATE u SET s='abcdxx',b='a1b' WHERE id=1", 0],
        ] as [$sql, $count]) {
            self::assertSame($count, $engine->query($sql)->affectedRows, $sql);
            self::assertSame([[$count]], $engine->query('SELECT ROW_COUNT()')->rows, $sql);
        }
        self::assertSame([
            [1, '10:00:00', '2024', 'a1', '2024-01-01 00:00:00', 'abc'],
            [2, '10:00:00', '2024', 'a', '2024-01-01 00:00:00', null],
        ], $engine->query('SELECT * FROM u ORDER BY id')->rows);
    }

    /**
     * @param array<string, mixed> $options
     */
    #[DataProvider('pathProvider')]
    public function testAnUpdateWritesADateInTheFormOfItsType(array $options): void
    {
        $engine = self::engine($options);
        foreach ([
            'CREATE TABLE a (id INT PRIMARY KEY, x DATETIME)', "INSERT INTO a VALUES (1, '2026-01-05 10:20:30')", 'ALTER TABLE a MODIFY x DATE',
            'CREATE TABLE b (id INT PRIMARY KEY, x DATE)', "INSERT INTO b VALUES (1, '2026-01-05')", 'ALTER TABLE b MODIFY x DATETIME',
            'CREATE TABLE y (id INT PRIMARY KEY, x INT)', 'INSERT INTO y VALUES (1, 24)', 'ALTER TABLE y MODIFY x YEAR',
            'CREATE TABLE d (id INT PRIMARY KEY)', 'INSERT INTO d VALUES (1)', "ALTER TABLE d ADD tm TIME DEFAULT '10:00'", 'ALTER TABLE d ADD y YEAR DEFAULT 24',
            "ALTER TABLE d ADD ts TIMESTAMP NULL DEFAULT '2026-01-05'", "ALTER TABLE d ADD tm2 TIME DEFAULT '10:00'",
        ] as $sql) {
            $engine->query($sql);
        }
        foreach ([
            ['UPDATE a SET x = x', "SELECT x FROM a WHERE x = '2026-01-05'", [['2026-01-05']]],
            ['UPDATE b SET x = COALESCE(x, NULL)', "SELECT x FROM b WHERE x = '2026-01-05 00:00:00'", [['2026-01-05 00:00:00']]],
            ['UPDATE y SET x = y.x', 'SELECT x FROM y WHERE x = 2024', [['2024']]],
            ["UPDATE d SET tm = '10:00', y = 24", 'SELECT tm, y FROM d', [['10:00:00', '2024']]],
            ['UPDATE d SET ts = ts, tm2 = tm2', 'SELECT ts, tm2 FROM d', [['2026-01-05 00:00:00', '10:00:00']]],
        ] as [$sql, $read, $rows]) {
            self::assertSame($rows, $engine->query($read)->rows, $read);
            self::assertSame(0, $engine->query($sql)->affectedRows, $sql);
        }
        // A value that is written as the column keeps it is compared.
        foreach (["UPDATE a SET x = '2026-1-5'", "UPDATE b SET x = '2026-01-05'", 'UPDATE y SET x = 2024', "UPDATE d SET tm = '10:00:00', y = '2024', ts = '2026-01-05 00:00:00'"] as $sql) {
            self::assertSame(0, $engine->query($sql)->affectedRows, $sql);
        }
        // So is the date of zeros, where the mode takes it.
        $engine->query("SET sql_mode = ''");
        self::assertSame(1, $engine->query("UPDATE b SET x = '0000-00-00 00:00:00'")->affectedRows);
        self::assertSame(0, $engine->query("UPDATE b SET x = '0000-00-00'")->affectedRows);
        self::assertSame([['0000-00-00 00:00:00']], $engine->query('SELECT x FROM b')->rows);
    }

    /**
     * Counting the rows that change must not change what is written: after each of some hundreds of statements, an
     * engine that counts them stores what one that counts the rows it finds stores, and never counts more.
     *
     * @param array<string, mixed> $options
     */
    #[DataProvider('pathProvider')]
    public function testAnUpdateStoresTheSameRowsWhateverItCounts(array $options): void
    {
        $columns = ['i', 't', 'r', 'd', 'dt', 'b', 'c', 'tb', 'n', 't2', 'bl', 'tx', 'dm', 'tm', 'y'];
        $literals = ['0', '1', '2', '5', '10', '-1', '1.5', '0.5', '5.0', "'5'", "'05'", "'5.0'", "''", "'a'", "'A'", "'abc'", "'1e1'", "' 5'", "'5abc'", "'10'", 'NULL', 'TRUE', 'FALSE', 'true', 'false',
            "'x'", "'x '", "'2024-01-05'", '20240105', "'1.50'", "'2024-01-05 10:20:30'", "'10:00'", "'10:00:00'", '24', '2024'];
        mt_srand(12345);
        $pick = static fn (array $from): string => $from[mt_rand(0, count($from) - 1)];
        $value = static fn (): string => match (mt_rand(0, 12)) {
            0, 1, 2 => $pick($literals),
            3, 4, 5 => $pick($columns),
            6 => $pick($columns) . ' + ' . $pick(['0', '1', $pick($columns)]),
            7 => '-' . $pick($columns),
            8 => $pick(['ABS', 'LOWER', 'UPPER', 'TRIM', 'ROUND']) . '(' . $pick($columns) . ')',
            9 => $pick(['COALESCE', 'IFNULL', 'NULLIF', 'GREATEST', 'LEAST']) . '(' . $pick($columns) . ', ' . $pick([...$literals, ...$columns]) . ')',
            10 => 'CONCAT(' . $pick($columns) . ', ' . $pick(["''", $pick($columns), "'x'"]) . ')',
            11 => 'f.' . $pick($columns),
            default => '(' . $pick($columns) . ')',
        };
        // One in five gives a column to itself, which is not always what it already has.
        $assignment = static function () use ($columns, $pick, $value): string {
            $column = $pick($columns);

            return $column . ' = ' . (mt_rand(0, 4) === 0 ? $column : $value());
        };
        // The type that SQLite keeps and the value as it is. serialize() tells the sign of a zero, which hex(), quote() and "===" do not.
        $stored = 'SELECT id, ' . implode(', ', array_map(static fn (string $column): string => "typeof(`$column`), `$column`", $columns)) . ' FROM f ORDER BY id';
        $engines = [self::engine($options), self::engine($options + ['found_rows' => true])];
        foreach ($engines as $engine) {
            $engine->query('CREATE TABLE f (id INT PRIMARY KEY, i INT, t VARCHAR(20), r DOUBLE, d DECIMAL(10,2), dt DATE, b TINYINT, c CHAR(5), tb VARCHAR(20) COLLATE utf8mb4_bin, n BIGINT, t2 VARCHAR(20), bl BLOB, tx TEXT,'
                . ' dm DATETIME, tm TIME, y YEAR)');
            $engine->query("INSERT INTO f (id, i, t, r, d, dt, b, c, tb, n, t2, bl, tx) VALUES (1, 5, '05', 5, 5, '2024-01-05', 2, 'a', 'A', 5, '5', '5', '5.0'), (2, 0, '', 0, 0, NULL, 0, '', '', 0, '0', '', '0'),"
                . ' (3, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL),'
                . " (4, 1, '1.0', 1.5, 1.5, '2024-12-31', 1, 'A', 'a', 1, 'a', 'a', '1.50'), (5, -1, 'abc', -0.0, -1.5, '2000-01-01', -1, 'x ', 'x', 10, ' 5', ' 5', '5abc'),"
                . " (6, 10, '1e1', 10, 10, '2024-01-05', 10, '10', '10', 10, '10.0', '10', '20240105'), (7, 2, 'TRUE', 0.5, 0.5, '2024-02-29', 3, '+2', '2 ', 2, '+2', '2', '2024-02-29')");
            $engine->query("UPDATE f SET dm = '2024-01-05 10:20:30', tm = '10:00:00', y = 2024 WHERE id IN (1, 4, 6)");
            // Dates that are not in the form of their type, as ALTER TABLE leaves them.
            $engine->pdo()->exec("UPDATE f SET dt = '2024-01-05 10:20:30', dm = '2024-01-05', tm = '10:00', y = '24' WHERE id IN (2, 5, 6)");
        }
        $fewer = 0;
        $signs = [];
        for ($i = 0; $i <= 250; ++$i) {
            // The last one is a zero for a row that has -0.0.
            $sql = $i === 250 ? 'UPDATE f SET r = 0 WHERE id = 5' : 'UPDATE f SET ' . $assignment() . (mt_rand(0, 3) === 0 ? ', ' . $assignment() : '')
                . $pick(['', '', ' WHERE id > 0', ' WHERE id = 1 OR id = 4 OR id = 6', ' WHERE id <> 3']);
            $answers = [];
            foreach ($engines as $engine) {
                // Each statement starts from the same rows.
                $engine->query('START TRANSACTION');
                try {
                    $answers[] = [$engine->query($sql)->affectedRows, serialize($engine->pdo()->query($stored)->fetchAll(\PDO::FETCH_NUM))];
                } catch (QueryException $error) {
                    $answers[] = [$error->errno, ''];
                }
                $engine->query('ROLLBACK');
            }
            if ($answers[0][1] !== $answers[1][1]) {
                $signs[] = $sql;
                $answers[1][1] = str_replace('d:-0;', 'd:0;', $answers[1][1]);
                $answers[0][1] = str_replace('d:-0;', 'd:0;', $answers[0][1]);
            }
            self::assertSame($answers[1][1], $answers[0][1], $sql);
            self::assertLessThanOrEqual($answers[1][0], $answers[0][0], $sql);
            $fewer += (int) ($answers[0][0] < $answers[1][0]);
        }
        // 0 and -0.0 are the same number for the condition, as for MariaDB: see docs/known-differences.md.
        // SQLite 3.37 keeps no sign when it reads -0.0.
        $keepsTheSign = str_contains(serialize($engines[0]->pdo()->query('SELECT r FROM f WHERE id = 5')->fetchColumn()), '-');
        self::assertSame($keepsTheSign ? ['UPDATE f SET r = 0 WHERE id = 5'] : [], $signs);
        // And the statements that leave rows out are many of them.
        self::assertGreaterThan(80, $fewer);
    }

    /** @param array<string, mixed> $options */
    #[DataProvider('pathProvider')]
    public function testAnUpdateComparesTheFinalValuesOfTheSelectedRows(array $options): void
    {
        $engine = self::engine($options);
        $engine->query(self::COUNTERS);
        $engine->query(self::COUNTED);
        foreach ([
            "UPDATE c SET v = (SELECT 1) WHERE k = 'a'",
            "UPDATE c SET v = 1 WHERE k IN ('a', 'b', 'c') ORDER BY id LIMIT 2",
            'UPDATE c SET v = IF(v = 1, 1, v)',
            'UPDATE c SET v = CASE WHEN v <> 1 THEN v ELSE 1 END',
            'UPDATE IGNORE c SET v = v',
            'UPDATE c x SET x.v = x.v',
            'UPDATE LOW_PRIORITY IGNORE c AS x SET x.v = IF(x.v = 1, CAST(1 AS SIGNED), x.v)',
            'UPDATE c SET v = 2, V = 1 WHERE id = 1',
            "UPDATE c SET v = (SELECT 2) WHERE k = 'none'",
        ] as $sql) {
            self::assertSame(0, $engine->query($sql)->affectedRows, $sql);
        }
        // LIMIT counts matches, including unchanged rows. The third row is still 2.
        self::assertSame([[1], [1], [2]], $engine->query('SELECT v FROM c ORDER BY id')->rows);
        self::assertSame(1, $engine->query('UPDATE c SET v = 1 ORDER BY id DESC LIMIT 1')->affectedRows);
        self::assertSame([[1], [1], [1]], $engine->query('SELECT v FROM c ORDER BY id')->rows);
        // An expression with side effects still counts matches and runs just once per row.
        self::assertSame(3, $engine->query("UPDATE c SET v = IF(v = 1, GET_LOCK('x', 0), 0)")->affectedRows);
        self::assertSame([[3]], $engine->query('SELECT RELEASE_ALL_LOCKS()')->rows);
        // A value that changes with the time, or with each row, is worked out once for each row.
        $engine->query('UPDATE c SET note = LEFT(UUID(), 8)');
        self::assertSame([[3]], $engine->query('SELECT COUNT(DISTINCT note) FROM c')->rows);
    }

    /**
     * With the option that mirrors CLIENT_FOUND_ROWS, the rows that match count: the answers of MySQL 8.4 and MariaDB 11.8
     * with PDO::MYSQL_ATTR_FOUND_ROWS.
     *
     * @param array<string, mixed> $options
     */
    #[DataProvider('pathProvider')]
    public function testFoundRowsCountsTheRowsThatMatch(array $options): void
    {
        foreach ([true, 1, '1', 'true', 'On', 'yes'] as $on) {
            $engine = self::engine($options + ['found_rows' => $on]);
            $engine->query(self::COUNTERS);
            $engine->query(self::COUNTED);
            foreach ([
                ["UPDATE c SET v = 1 WHERE k = 'a'", 1, 0],
                ['UPDATE c SET v = v', 3, 0],
                ["UPDATE c SET v = 5 WHERE k = 'none'", 0, 0],
                // An upsert: a new row, one that changes, one that stays as it was, and the three at once.
                ["INSERT INTO c (k, v) VALUES ('d', 1) ON DUPLICATE KEY UPDATE v = VALUES(v)", 1, 4],
                ["INSERT INTO c (k, v) VALUES ('d', 2) ON DUPLICATE KEY UPDATE v = VALUES(v)", 2, 4],
                ["INSERT INTO c (k, v) VALUES ('d', 2) ON DUPLICATE KEY UPDATE v = VALUES(v)", 1, 0],
            ] as [$sql, $rows, $id]) {
                $result = $engine->query($sql);
                self::assertSame([$rows, $id], [$result->affectedRows, $result->insertId], $sql);
            }
            $three = $engine->query("INSERT INTO c (k, v) VALUES ('d', 2), ('a', 7), ('e', 1) ON DUPLICATE KEY UPDATE v = VALUES(v)");
            self::assertSame(4, $three->affectedRows);
            self::assertSame([[4]], $engine->query('SELECT ROW_COUNT()')->rows);
            // The upserts that added no row took ids, as they do in MySQL, so the number is not the next one.
            self::assertSame([['e', $three->insertId]], $engine->query('SELECT k, id FROM c WHERE id = LAST_INSERT_ID()')->rows);
            // A constant subquery leaves the row as it was.
            self::assertSame(1, $engine->query("INSERT INTO c (k, v) VALUES ('d', 2) ON DUPLICATE KEY UPDATE v = (SELECT 2)")->affectedRows);
        }
        foreach ([false, 0, '', null, '0', 'false', 'OFF', 'no'] as $off) {
            $engine = self::engine($options + ['found_rows' => $off]);
            $engine->query(self::COUNTERS);
            $engine->query(self::COUNTED);
            self::assertSame(0, $engine->query("UPDATE c SET v = 1 WHERE k = 'a'")->affectedRows);
        }
    }

    /**
     * ROW_COUNT() after each kind of statement, as MySQL 8.4 and MariaDB 11.8 give it.
     *
     * @param array<string, mixed> $options
     */
    #[DataProvider('pathProvider')]
    public function testRowCountIsWhatTheLastStatementChanged(array $options): void
    {
        $engine = self::engine($options);
        $count = static fn (): array => $engine->query('SELECT ROW_COUNT() AS n')->rows;
        self::assertSame([[0]], $count());
        $engine->query(self::COUNTERS);
        self::assertSame([[0]], $count());
        // After rows there is no count, and its own answer has rows.
        self::assertSame([[-1]], $count());
        foreach ([
            [self::COUNTED, 3],
            ["UPDATE c SET v = 1 WHERE k = 'a'", 0],
            ["UPDATE c SET v = 5 WHERE k <> 'c'", 2],
            ["DELETE FROM c WHERE k = 'none'", 0],
            ["DELETE FROM c WHERE k = 'c'", 1],
            ['START TRANSACTION', 0],
            ["INSERT INTO c (k, v) VALUES ('a', 6), ('z', 1) ON DUPLICATE KEY UPDATE v = VALUES(v)", 3],
            ['COMMIT', 0],
            ['SET @x = 1', 0],
            ['SELECT 1', -1],
            ['SHOW TABLES', -1],
            ["UPDATE IGNORE c SET k = 'b' WHERE id = 1", 0],
        ] as [$sql, $rows]) {
            $engine->query($sql);
            self::assertSame([[$rows]], $count(), $sql);
        }
        $engine->query("DELETE FROM c WHERE k = 'z'");
        self::assertSame([[1, 2, 'n']], $engine->query("SELECT ROW_COUNT(), row_count() + 1, CASE WHEN ROW_COUNT() = 1 THEN 'n' END")->rows);
        // After an error, of the direct path or of the translator, and after a cursor.
        foreach (["UPDATE c SET k = 'b' WHERE id = 1", 'SELECT nothing FROM nowhere', 'not a statement'] as $sql) {
            $engine->query("DELETE FROM c WHERE k = 'none'");
            try {
                $engine->query($sql);
                self::fail($sql);
            } catch (QueryException) {
            }
            self::assertSame([[-1]], $count(), $sql);
        }
        $engine->query("DELETE FROM c WHERE k = 'none'");
        iterator_to_array($engine->cursor('SELECT id FROM c'));
        self::assertSame([[-1]], $count());
        $engine->query("DELETE FROM c WHERE k = 'none'");
        try {
            $engine->select('SELECT nothing FROM nowhere');
            self::fail('The cursor should fail.');
        } catch (QueryException) {
        }
        self::assertSame([[-1]], $count());
    }

    /**
     * An upsert counts 1 for a row that it adds, 2 for one that it changes and none for one that it leaves as it was, and
     * its id is the first one that was generated or, when it adds no row, the one of the last row that it updated.
     * The values were recorded on MySQL 8.4 and MariaDB 11.8.
     *
     * @param array<string, mixed> $options
     */
    #[DataProvider('pathProvider')]
    public function testAnUpsertCountsTwoForARowThatItChangesAndNoneForOneThatItLeaves(array $options): void
    {
        $engine = self::engine($options);
        $engine->query('CREATE TABLE b (id INT AUTO_INCREMENT PRIMARY KEY, k VARCHAR(20) NOT NULL UNIQUE, v INT NOT NULL DEFAULT 0, made DATETIME, day DATE)');
        $engine->query('CREATE TABLE nk (code VARCHAR(10) PRIMARY KEY, v INT, w VARCHAR(10))');
        $engine->query("INSERT INTO b (k) VALUES ('a'), ('b'), ('c'), ('d')");
        $engine->query("INSERT INTO nk VALUES ('a', 1, 'x'), ('b', 1, 'x')");
        foreach ([
            // Statement, affected rows, id.
            ["INSERT INTO b (k, v) VALUES ('c', 6), ('a', 6) ON DUPLICATE KEY UPDATE v = VALUES(v)", 4, 1],
            ["INSERT INTO b (k, v) VALUES ('a', 7), ('c', 6) ON DUPLICATE KEY UPDATE v = VALUES(v)", 2, 3],
            ["INSERT INTO b (k, v) VALUES ('c', 6), ('a', 7) ON DUPLICATE KEY UPDATE v = VALUES(v)", 0, 0],
            ["INSERT INTO b (k, v) VALUES ('b', 6), ('d', 0) ON DUPLICATE KEY UPDATE v = VALUES(v)", 2, 4],
            ["INSERT INTO b (k, v) VALUES ('d', 0), ('b', 9) ON DUPLICATE KEY UPDATE v = VALUES(v)", 2, 2],
            ["INSERT INTO b (k, v) VALUES ('c', 1) ON DUPLICATE KEY UPDATE v = v + 1", 2, 3],
            ["INSERT INTO b (k, v) VALUES ('c', 1) ON DUPLICATE KEY UPDATE v = v", 0, 0],
            ["INSERT INTO b (k, v) VALUES ('c', 1) ON DUPLICATE KEY UPDATE k = 'C'", 2, 3],
            ["INSERT INTO b (k, v) VALUES ('c', 1) ON DUPLICATE KEY UPDATE k = 'C'", 0, 0],
            ["INSERT INTO b (k, v) VALUES ('C', 1) ON DUPLICATE KEY UPDATE v = '8'", 2, 3],
            ["INSERT INTO b (k, v) VALUES ('C', 1) ON DUPLICATE KEY UPDATE v = 8.2", 0, 0],
            ["INSERT INTO b (k, v) VALUES ('C', 1) ON DUPLICATE KEY UPDATE v = 8, id = LAST_INSERT_ID(id)", 0, 3],
            ["INSERT INTO b (k, v) VALUES ('C', 1) ON DUPLICATE KEY UPDATE v = 9, id = LAST_INSERT_ID(id)", 2, 3],
            ["INSERT INTO b (k, v) VALUES ('C', 1) ON DUPLICATE KEY UPDATE id = id, v = 10", 2, 3],
            ["INSERT INTO b (k, v) VALUES ('C', 1) ON DUPLICATE KEY UPDATE id = id, v = 10", 0, 0],
            ["INSERT INTO b (id, k, v) VALUES (2, 'q', 1) ON DUPLICATE KEY UPDATE v = 12", 2, 2],
            ["INSERT INTO b (id, k, v) VALUES (2, 'q', 1) ON DUPLICATE KEY UPDATE v = 12", 0, 0],
            ["INSERT INTO b SET k = 'C', v = 1 ON DUPLICATE KEY UPDATE v = 13", 2, 3],
            // The rows of a SELECT give no id when none is added.
            ['INSERT INTO b (k, v) SELECT k, 15 FROM b WHERE id < 3 ON DUPLICATE KEY UPDATE v = VALUES(v)', 4, 0],
            ['insert into b (k, v) select k, 14 from b where id < 3 on duplicate key update v = values(v)', 4, 0],
            ['INSERT INTO b (k, v) SELECT k, 14 FROM b WHERE id < 3 ON DUPLICATE KEY UPDATE v = VALUES(v)', 0, 0],
            // A query that is only one of the values is not the source of the rows.
            ["INSERT INTO b (k, v) VALUES ('C', (SELECT 13)) ON DUPLICATE KEY UPDATE v = v", 0, 0],
            ["INSERT INTO b (k, v) VALUES ('C', (SELECT 12)) ON DUPLICATE KEY UPDATE v = VALUES(v)", 2, 3],
            ["INSERT INTO b (k, v) VALUES ('C', (SELECT 13)) ON DUPLICATE KEY UPDATE v = VALUES(v)", 2, 3],
            // Only a date is assigned, and then a date and a number that is given twice.
            ["INSERT INTO b (k) VALUES ('a') ON DUPLICATE KEY UPDATE made = '2024-01-05 10:00:00'", 2, 1],
            ["INSERT INTO b (k) VALUES ('a') ON DUPLICATE KEY UPDATE made = '2024-01-05 10:00:00'", 0, 0],
            ["INSERT INTO b (k) VALUES ('a'), ('b') ON DUPLICATE KEY UPDATE made = '2024-01-05 10:00:00', day = '2024-01-05'", 4, 2],
            ["INSERT INTO b (k) VALUES ('a') ON DUPLICATE KEY UPDATE day = '2024-01-06', v = 3, v = 4, made = NULL", 2, 1],
            // A table without an id.
            ["INSERT INTO nk VALUES ('a', 2, 'x'), ('c', 2, 'x') ON DUPLICATE KEY UPDATE v = VALUES(v)", 3, 0],
            ["INSERT INTO nk VALUES ('a', 2, 'x'), ('c', 2, 'x') ON DUPLICATE KEY UPDATE v = VALUES(v)", 0, 0],
            ["INSERT INTO nk VALUES ('a', 2, 'X') ON DUPLICATE KEY UPDATE v = VALUES(v), w = VALUES(w)", 2, 0],
            ["INSERT INTO nk VALUES ('a', 2, NULL) ON DUPLICATE KEY UPDATE w = VALUES(w)", 2, 0],
            ["INSERT INTO nk VALUES ('a', 2, NULL) ON DUPLICATE KEY UPDATE w = VALUES(w)", 0, 0],
            ["INSERT INTO nk (code, v) VALUES ('a', 5) ON DUPLICATE KEY UPDATE v = v + VALUES(v), w = CONCAT('n', v)", 2, 0],
        ] as [$sql, $rows, $id]) {
            $result = $engine->query($sql);
            self::assertSame([$rows, $id], [$result->affectedRows, $result->insertId], $sql);
        }
        self::assertSame([[1, 'a', 4, null, '2024-01-06'], [2, 'b', 14, '2024-01-05 10:00:00', '2024-01-05'], [3, 'C', 13, null, null], [4, 'd', 0, null, null]], $engine->query('SELECT * FROM b ORDER BY id')->rows);
        self::assertSame([['a', 7, 'n7'], ['b', 1, 'x'], ['c', 2, 'x']], $engine->query('SELECT * FROM nk ORDER BY code')->rows);
        // It is one statement for SQLite, and the tracking leaves nothing behind.
        self::assertSame([['b'], ['nk']], $engine->query('SHOW TABLES')->rows);
    }

    /**
     * To count the rows that change, the translator adds a condition to what it has already translated. Written in the
     * statement, it would read every value twice, which took as long as the rest.
     */
    public function testTheTranslatorReadsEachValueOnce(): void
    {
        $engine = self::engine(['passthrough' => false]);
        $engine->query(self::COUNTERS);
        $engine->query(self::COUNTED);
        $translator = (fn (): \WP_MySQL_On_SQLite => $this->translator())->call($engine);
        foreach ([
            "UPDATE c SET v = 5, note = 'once', made = '2024-01-05 10:00:00' WHERE k = 'a'",
            "INSERT INTO c (k, v) VALUES ('a', 6) ON DUPLICATE KEY UPDATE v = VALUES(v), note = 'twice'",
        ] as $sql) {
            self::assertSame([$rows = str_starts_with($sql, 'UPDATE') ? 1 : 2, 0], [$engine->query($sql)->affectedRows, $engine->query($sql)->affectedRows], $sql);
            self::assertSame($sql, $translator->get_last_mysql_query());
            // SQLite works out the condition with the values of the statement.
            self::assertStringContainsString("`note` IS (+(mysql_store_text(CAST('" . ($rows === 1 ? 'once' : 'twice') . "' AS TEXT), 20, 'note', 'varchar', 0, NULL))) COLLATE `BINARY`", implode('', array_column($translator->get_last_sqlite_queries(), 'sql')));
        }
        // And only the statement that asks for it gets one.
        $translator->query('UPDATE c SET v = v');
        self::assertStringNotContainsString(' IS ', implode('', array_column($translator->get_last_sqlite_queries(), 'sql')));
    }

    /**
     * Where it is not known that a row stays as it was, it counts as changed.
     *
     * @param array<string, mixed> $options
     */
    #[DataProvider('pathProvider')]
    public function testAnUpsertThatCannotTellItsRowsApart(array $options): void
    {
        $engine = self::engine($options);
        $engine->query('CREATE TABLE b (id INT AUTO_INCREMENT PRIMARY KEY, k VARCHAR(20) NOT NULL UNIQUE, v INT NOT NULL DEFAULT 0)');
        $engine->query('CREATE TABLE days (day DATE PRIMARY KEY, seen DATETIME)');
        $engine->query("INSERT INTO b (k, v) VALUES ('a', 1)");
        $engine->query("INSERT INTO days VALUES ('2024-01-05', NULL)");
        // A constant subquery leaves the row unchanged.
        $same = $engine->query("INSERT INTO b (k, v) VALUES ('a', 1) ON DUPLICATE KEY UPDATE v = (SELECT 1)");
        self::assertSame([0, 0], [$same->affectedRows, $same->insertId]);
        $changed = $engine->query("INSERT INTO b (k, v) VALUES ('a', 1) ON DUPLICATE KEY UPDATE v = (SELECT GET_LOCK('once', 0))");
        self::assertSame([2, 1], [$changed->affectedRows, $changed->insertId]);
        self::assertSame([[1]], $engine->query('SELECT RELEASE_ALL_LOCKS()')->rows);
        // Nothing but dates.
        foreach (["('2024-01-05', NULL)" => 2, "('2024-01-05',  NULL)" => 0, "('2024-01-05', NULL), ('2024-01-06', NULL)" => 1] as $values => $rows) {
            self::assertSame($rows, $engine->query("INSERT INTO days VALUES $values ON DUPLICATE KEY UPDATE seen = '2024-01-05 10:00:00'")->affectedRows, $values);
        }
        // With ANSI_QUOTES a column to write in double quotes is not read. MySQL gives 0 and no id the second time.
        $engine->query("SET SESSION sql_mode = 'ANSI_QUOTES'");
        foreach ([1, 2] as $time) {
            $quoted = $engine->query('INSERT INTO b ("k", "v") VALUES (\'a\', 1) ON DUPLICATE KEY UPDATE "v" = 5');
            self::assertSame([2, 1], [$quoted->affectedRows, $quoted->insertId], "Time $time");
        }
        self::assertSame(1, $engine->query('UPDATE b SET "v" = 5')->affectedRows);
        // What is written there is read, and it is the column.
        self::assertSame(0, $engine->query('UPDATE b SET v = "v" WHERE "k" = \'a\'')->affectedRows);
        self::assertSame(0, $engine->query('INSERT INTO b (k, v) VALUES (\'a\', 1) ON DUPLICATE KEY UPDATE v = "v"')->affectedRows);
        self::assertSame(1, $engine->query('UPDATE b SET v = "id" WHERE "k" = \'a\'')->affectedRows);
        self::assertSame([[1, 'a', 1]], $engine->query('SELECT * FROM b')->rows);
        // Without the quotes it is read, in that mode too.
        $plain = $engine->query("INSERT INTO b (k, v) VALUES ('a', 1) ON DUPLICATE KEY UPDATE v = 6");
        self::assertSame([2, 1], [$plain->affectedRows, $plain->insertId]);
        self::assertSame(0, $engine->query('UPDATE b SET v = 6')->affectedRows);
        self::assertSame([[1, 'a', 6]], $engine->query('SELECT * FROM b')->rows);
    }

    /**
     * The id is the first one that the statement generated, also when some of its rows bring their own. The rows that
     * LAST_INSERT_ID() points at are the ones of MySQL 8.4 and MariaDB 11.8, where the numbers are higher: they take ids
     * that they do not use.
     *
     * @param array<string, mixed> $options
     */
    #[DataProvider('pathProvider')]
    public function testTheFirstGeneratedIdOfRowsOfWhichSomeBringTheirOwn(array $options): void
    {
        $engine = self::engine($options);
        $engine->query('CREATE TABLE a (id INT AUTO_INCREMENT PRIMARY KEY, k VARCHAR(10), v INT)');
        $engine->query("INSERT INTO a (id, k) VALUES (100, 'h')");
        $last = static fn (): array => $engine->query('SELECT id, k FROM a WHERE id = LAST_INSERT_ID()')->rows;
        self::assertSame([], $last());
        foreach ([
            // Statement, the id for the driver, and the row of LAST_INSERT_ID().
            ["INSERT INTO a (id, k) VALUES (NULL, 'i'), (200, 'j'), (NULL, 'l')", 101, 'i'],
            ["INSERT INTO a (id, k) VALUES (300, 'm'), (NULL, 'n'), (NULL, 'o')", 301, 'n'],
            ["INSERT INTO a (id, k) VALUES (0, 'p'), (400, 'q'), (0, 'r')", 304, 'p'],
            // No row gets one: the id of the last row, and the function keeps what it had.
            ["INSERT INTO a (id, k) VALUES (500, 's'), (501, 't')", 501, 'p'],
            ["INSERT INTO a (k, id) VALUES ('u', 600), ('v', NULL)", 601, 'v'],
            ["INSERT INTO a VALUES (NULL, 'w', 1), (700, 'x', 1), (null, 'y', 1)", 603, 'w'],
            // An id that is lower than the ones there are, and values with parentheses and commas.
            ["INSERT INTO a (id, k, v) VALUES (NULL, CONCAT('a', 'a'), (1)), (50, 'ab', ABS(-1)), (0, 'ac', 1)", 702, 'aa'],
            ["INSERT INTO a (`id`, k) VALUES (60, 'ad'), (NULL, 'ae');", 705, 'ae'],
            ["REPLACE INTO a (id, k) VALUES (NULL, 'af'), (60, 'ag'), (NULL, 'ah')", 707, 'af'],
            ["INSERT INTO a (id, k) VALUES (61, 'ai'), (62, 'aj'), (NULL, 'ak'), (63, 'al')", 710, 'ak'],
            // All of them get one, and only one row.
            ["INSERT INTO a (id, k) VALUES (NULL, 'am'), (0, 'an')", 714, 'am'],
            ["INSERT INTO a (k) VALUES ('ao'), ('ap')", 716, 'ao'],
            ["INSERT INTO a (id, k) VALUES (NULL, 'aq')", 718, 'aq'],
            ["INSERT INTO a (id, k) VALUES (64, 'ar')", 64, 'aq'],
            // An id below zero is one that the row brings too.
            ["INSERT INTO a (id, k) VALUES (NULL, 'as'), (-5, 'at')", 719, 'as'],
        ] as [$sql, $id, $k]) {
            self::assertSame([$id, $k], [$engine->query($sql)->insertId, $last()[0][1]], $sql);
        }
        self::assertSame([[719, 'as']], $last());
    }

    #[DataProvider('bothPaths')]
    public function testMixedInsertReservesTheRemainingRangeAfterAJump(bool $direct): void
    {
        $db = self::engine(['passthrough' => $direct]);
        $db->query('CREATE TABLE batches (id BIGINT AUTO_INCREMENT PRIMARY KEY)');
        $db->query('CREATE TEMPORARY TABLE batches (id BIGINT AUTO_INCREMENT PRIMARY KEY)');
        $changes = static fn (): int => $db->pdo()->query('SELECT total_changes()')->fetchColumn();

        $sql = 'INSERT INTO BATCHES (id) VALUES (10),(20),(NULL),(NULL),(40),(NULL),(NULL)';
        self::assertSame(21, $db->query($sql)->insertId);
        self::assertSame([[10], [20], [21], [22], [40], [41], [42]], $db->query('SELECT id FROM batches ORDER BY id')->rows);
        self::assertSame(45, $db->query('INSERT INTO batches VALUES (NULL)')->insertId);

        $before = $changes();
        self::assertSame(46, $db->query('INSERT INTO batches VALUES (NULL),(49),(NULL)')->insertId);
        self::assertSame(3, $changes() - $before);
        self::assertSame(51, $db->query('INSERT INTO batches VALUES (NULL)')->insertId);

        $db->query('DROP TEMPORARY TABLE batches');
        self::assertSame(1, $db->query('INSERT INTO batches VALUES (NULL)')->insertId);
        $db->query('INSERT INTO batches VALUES (10),(NULL),(13),(NULL),(NULL)');
        self::assertSame(16, $db->query('INSERT INTO batches VALUES (NULL)')->insertId);

        $db->pdo()->setAttribute(\PDO::ATTR_STRINGIFY_FETCHES, true);
        $db->query('INSERT INTO batches VALUES (9223372036854775805), (NULL), (2)');
        $db->pdo()->setAttribute(\PDO::ATTR_STRINGIFY_FETCHES, false);
        self::assertSame(PHP_INT_MAX, $db->pdo()->query("SELECT seq FROM main.sqlite_sequence WHERE name='batches'")->fetchColumn());
    }

    /**
     * @param array<string, mixed> $options
     */
    #[DataProvider('pathProvider')]
    public function testTheIdOfRowsWhoseIdsAreNotPlain(array $options): void
    {
        $engine = self::engine($options);
        $engine->query('CREATE TABLE a (id INT AUTO_INCREMENT PRIMARY KEY, k VARCHAR(10) UNIQUE)');
        $engine->query("INSERT INTO a (id, k) VALUES (100, 'h')");
        $last = static fn (): int => (int) $engine->query('SELECT LAST_INSERT_ID()')->rows[0][0];
        foreach ([
            // Statement, the id for the driver, LAST_INSERT_ID().
            ["INSERT INTO a (id, k) VALUES (200 + 1, 'i'), (NULL, 'j')", 202, 202],
            ["INSERT INTO a (id, k) VALUES ('301', 'l'), (NULL, 'm')", 302, 302],
            // Rows that are not added: the first of the ones that are, as in MySQL.
            ["INSERT IGNORE INTO a (id, k) VALUES (NULL, 'p'), (400, 'q'), (NULL, 'h'), (NULL, 'r')", 304, 304],
            ["INSERT IGNORE INTO a (id, k) VALUES (NULL, 's'), (100, 'again'), (NULL, 'u')", 403, 403],
        ] as [$sql, $id, $function]) {
            self::assertSame([$id, $function], [$engine->query($sql)->insertId, $last()], $sql);
        }
        self::assertSame([['s']], $engine->query('SELECT k FROM a WHERE id = LAST_INSERT_ID()')->rows);
    }

    public function testIgnoredIdsDoNotMoveTheRangeOrHideTheFirstGeneratedId(): void
    {
        $db = self::engine();
        $db->query('CREATE TABLE t (id BIGINT AUTO_INCREMENT PRIMARY KEY, code INT UNIQUE)');
        $db->query('INSERT INTO t VALUES (10,1)');
        $added = $db->query('INSERT IGNORE INTO t VALUES (NULL,1),(100,1),(NULL,2)');
        self::assertSame([1, 11], [$added->affectedRows, $added->insertId]);
        self::assertSame(14, $db->query('INSERT INTO t VALUES (NULL,3)')->insertId);

        $db->query('BEGIN');
        $added = $db->query('INSERT IGNORE INTO t VALUES (NULL,1),(5,4),(NULL,1)');
        self::assertSame([1, 15], [$added->affectedRows, $added->insertId]);
        self::assertSame([[14]], $db->query('SELECT LAST_INSERT_ID()')->rows);
        self::assertSame(18, $db->query('INSERT INTO t VALUES (NULL,5)')->insertId);
        $db->query('COMMIT');
        self::assertSame([[5], [10], [11], [14], [18]], $db->query('SELECT id FROM t ORDER BY id')->rows);

        $added = $db->query('INSERT IGNORE INTO t VALUES (NULL,1), (NULL,1)');
        self::assertSame([0, 0], [$added->affectedRows, $added->insertId]);
        self::assertSame(21, $db->query('INSERT INTO t VALUES (NULL,6)')->insertId);
        $db->query('INSERT INTO t VALUES (4294967296 + 1,7),(NULL,8)');
        self::assertSame([[4294967298]], $db->query('SELECT LAST_INSERT_ID()')->rows);
        self::assertSame(4294967300, $db->query('INSERT INTO t VALUES (NULL,9)')->insertId);
    }

    #[DataProvider('bothPaths')]
    public function testTheFirstGeneratedIdOfTheRowsThatWereActuallyAdded(bool $direct): void
    {
        $db = self::engine(['passthrough' => $direct]);
        $db->query('CREATE TABLE t (id INT AUTO_INCREMENT PRIMARY KEY, code VARCHAR(10) UNIQUE)');
        $db->query("INSERT INTO t (id, code) VALUES (10, 'h')");
        $added = $db->query("INSERT IGNORE INTO t (code, id) VALUES ('s', NULL), ('t', 5), ('h', NULL)");
        self::assertSame([2, 11], [$added->affectedRows, $added->insertId]);
        self::assertSame([['s']], $db->query('SELECT code FROM t WHERE id = LAST_INSERT_ID()')->rows);
        $db->query("INSERT INTO t VALUES (ABS(-50), 'a'), (NULL, 'b'), (60, 'c')");
        self::assertSame([[51]], $db->query('SELECT LAST_INSERT_ID()')->rows);
        self::assertSame(74, $db->query("INSERT INTO t VALUES (70 + 3, 'd'), (60 + 12, 'e'), (NULL, 'f')")->insertId);
    }
}
