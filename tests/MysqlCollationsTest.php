<?php

declare(strict_types=1);

namespace MysqlSqliteBridge\Tests;

use MysqlSqliteBridge\Collations;
use MysqlSqliteBridge\Engine;
use MysqlSqliteBridge\QueryException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The option "mysql_collations" of Engine::open() and Engine::migrateCollations(): see
 * docs/adr/0006-give-text-columns-their-collation-on-request.md. What the servers answer to the same statements is
 * in tests/differential, where collations.json tells how the engine answers with the option.
 */
final class MysqlCollationsTest extends TestCase
{
    private const PEOPLE = 'CREATE TABLE people (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(40) NOT NULL, code VARCHAR(9) COLLATE utf8mb4_bin, n INT,'
        . ' UNIQUE KEY name_ux (name), UNIQUE KEY two (code, n)) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

    private const MYSQL = ['name' => 'mysql_unicode_ci', 'code' => 'RTRIM'];
    private const RELEASE = ['name' => 'NOCASE', 'code' => 'BINARY'];

    private string $file;

    protected function setUp(): void
    {
        $this->file = (string) tempnam(sys_get_temp_dir(), 'shim');
    }

    protected function tearDown(): void
    {
        gc_collect_cycles();
        array_map(unlink(...), array_filter([$this->file, $this->file . '-journal', $this->file . '-wal', $this->file . '-shm'], is_file(...)));
    }

    /** @return iterable<string, array{bool}> */
    public static function paths(): iterable
    {
        yield 'direct' => [true];
        yield 'translated' => [false];
    }

    private function open(bool $passthrough, bool $mysql, bool $inMemory = false): Engine
    {
        return Engine::open($inMemory ? ':memory:' : $this->file, ['translator' => MYSQL_SHIM_TRANSLATOR, 'database' => 'app', 'passthrough' => $passthrough, 'mysql_collations' => $mysql]);
    }

    /** @return list<list<mixed>> */
    private static function rows(Engine $engine, string $sql): array
    {
        return $engine->query($sql)->rows;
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

    #[DataProvider('paths')]
    public function testANewTableComparesItsTextsAsMySql(bool $passthrough): void
    {
        $engine = $this->open($passthrough, true, true);
        $engine->query(self::PEOPLE);
        self::assertSame(self::MYSQL, Collations::columns($engine->pdo(), 'people'));
        $engine->query("INSERT INTO people (name, code, n) VALUES ('José', 'Abc', 1), ('Peña', 'abc ', 2)");

        // A unique key takes them for the text that it has.
        foreach (["('jose', 'x', 1)", "('JOSÉ ', 'x', 1)", "('other', 'abc', 2)"] as $row) {
            self::assertSame(1062, self::refused($engine, 'INSERT INTO people (name, code, n) VALUES ' . $row)->errno, $row);
        }
        $engine->query("INSERT INTO people (name, code, n) VALUES ('other', 'ABC', 2)");

        self::assertSame([[1]], self::rows($engine, "SELECT id FROM people WHERE name = 'jose'"));
        self::assertSame([[1]], self::rows($engine, "SELECT id FROM people WHERE name = 'JOSE  '"));
        self::assertSame([[2], [6]], self::rows($engine, "SELECT id FROM people WHERE name <> 'JOSE' ORDER BY id"));
        self::assertSame([[1], [2]], self::rows($engine, "SELECT id FROM people WHERE name IN ('pena', 'josé') ORDER BY id"));
        self::assertSame([[2]], self::rows($engine, "SELECT id FROM people WHERE code = 'abc'"));
        self::assertSame([[6]], self::rows($engine, "SELECT id FROM people WHERE code = 'ABC  '"));
        // What is computed from a binary column is compared byte by byte too.
        self::assertSame([], self::rows($engine, "SELECT id FROM people WHERE CONCAT(code, '') = 'aBC'"));
        self::assertSame([[1, 1]], self::rows($engine, "SELECT COUNT(DISTINCT name), COUNT(*) FROM (SELECT name FROM people WHERE id = 1 UNION SELECT 'JOSE') u"));
        self::assertSame([[2, 'José']], self::rows($engine, "SELECT COUNT(*), MIN(a.name) FROM people a JOIN (SELECT 'JOSE' AS name UNION ALL SELECT 'josé ') b ON a.name = b.name GROUP BY a.name"));

        // MySQL is told what it declared.
        self::assertStringContainsString('`code` varchar(9) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL', self::rows($engine, 'SHOW CREATE TABLE people')[0][1]);
        self::assertSame(
            [['name', 'utf8mb4_unicode_ci'], ['code', 'utf8mb4_bin']],
            self::rows($engine, "SELECT COLUMN_NAME, COLLATION_NAME FROM information_schema.columns WHERE TABLE_NAME = 'people' AND COLLATION_NAME IS NOT NULL ORDER BY ORDINAL_POSITION"),
        );
    }

    #[DataProvider('paths')]
    public function testWithoutTheOptionATableIsTheOneOfTheRelease(bool $passthrough): void
    {
        $engine = $this->open($passthrough, false, true);
        $engine->query(self::PEOPLE);
        self::assertSame(self::RELEASE, Collations::columns($engine->pdo(), 'people'));
        $engine->query("INSERT INTO people (name, code, n) VALUES ('José', 'abc ', 1), ('jose', 'abc', 1)");

        self::assertSame([[2]], self::rows($engine, "SELECT id FROM people WHERE name = 'JOSE'"));
        self::assertSame([[2]], self::rows($engine, "SELECT id FROM people WHERE code = 'abc'"));
        // The comparison of such a column is there for a file that has one.
        self::assertSame([1, 0], $engine->pdo()->query("SELECT 'José ' = 'jose' COLLATE mysql_unicode_ci, 'a ' = 'a' COLLATE mysql_0900_ai_ci")->fetch(\PDO::FETCH_NUM));
    }

    #[DataProvider('paths')]
    public function testEachCollationThatHasATable(bool $passthrough): void
    {
        $engine = $this->open($passthrough, true, true);
        $engine->query('CREATE TABLE t (a VARCHAR(9) COLLATE utf8mb4_general_ci, b VARCHAR(9) COLLATE utf8mb4_unicode_520_ci, c VARCHAR(9) COLLATE utf8mb4_spanish_ci, d VARCHAR(9),'
            . " e VARCHAR(9) COLLATE utf8mb4_0900_bin, f VARCHAR(9) CHARACTER SET latin1, g VARCHAR(9) CHARACTER SET utf8mb3 COLLATE utf8mb3_bin, h ENUM('x', 'y'), i DATE, j BLOB)");

        self::assertSame(
            ['a' => 'mysql_general_ci', 'b' => 'mysql_unicode_520_ci', 'c' => 'mysql_spanish_ci', 'd' => 'mysql_0900_ai_ci', 'e' => 'BINARY', 'f' => 'NOCASE', 'g' => 'RTRIM', 'h' => 'mysql_0900_ai_ci', 'i' => 'NOCASE'],
            Collations::columns($engine->pdo(), 't'),
        );
        $engine->query("INSERT INTO t (a, b, c, d, e, g) VALUES ('Straße', 'Straße', 'Peña', 'a ', 'a ', 'a ')");
        self::assertSame([[1, 0, 1, 0, 0, 1, 0, 1, 0, 1]], self::rows(
            $engine,
            "SELECT a = 'STRASE', a = 'strasse', b = 'STRASSE', c = 'pena', c = 'PEÑA  ' AND c = 'pena', c = 'peña', d = 'a', d = 'A ', e = 'a', g = 'a' FROM t",
        ));
    }

    /** An application may read the option from an INI file, where everything is a text. */
    public function testTheValuesOfTheOption(): void
    {
        $collation = static function (array $options): string {
            $engine = Engine::open(':memory:', ['translator' => MYSQL_SHIM_TRANSLATOR] + $options);
            $engine->query('CREATE TABLE t (name VARCHAR(9) COLLATE utf8mb4_unicode_ci)');

            return Collations::columns($engine->pdo(), 't')['name'];
        };

        foreach ([true, 1, '1', 'on', 'yes', 'true', 'TRUE', ' 1 '] as $on) {
            self::assertSame('mysql_unicode_ci', $collation(['mysql_collations' => $on]), json_encode($on));
        }
        foreach ([false, 0, null, '', '0', 'off', 'no', 'false', '0.0', ' ', [0]] as $off) {
            self::assertSame('NOCASE', $collation(['mysql_collations' => $off]), json_encode($off));
        }
        // As any other option that does not exist.
        self::assertSame('NOCASE', $collation(['mysql_collation' => true]));
    }

    #[DataProvider('paths')]
    public function testLiteralsFollowChangesOfConnectionCollation(bool $passthrough): void
    {
        $db = $this->open($passthrough, false, true);
        $sql = " SELECT 'José' = 'jose', 'é' LIKE 'e', 'ß' = 'ss', 'z ' = 'z', STRCMP('José','jose'), FIELD('JOSÉ','x','jose')";
        self::assertSame([[1, 1, 0, 1, 0, 2]], self::rows($db, $sql));
        $db->query('set names utf8mb4 collate utf8mb4_0900_ai_ci');
        self::assertSame([[1, 1, 1, 0, 0, 2]], self::rows($db, $sql));
        $db->query('SET NAMES utf8mb4 COLLATE utf8mb4_bin');
        self::assertSame([[0, 0, 0, 1, -1, 0]], self::rows($db, $sql));
        self::assertSame([[0, 1, 1]], self::rows($db, "SELECT 'A' LIKE 'a', 'A' NOT LIKE 'a', 'ß' = 'ss' COLLATE utf8mb4_unicode_ci"));
        $db->query('SET NAMES utf8mb4 COLLATE utf8mb4_0900_bin');
        self::assertSame([[0, 0]], self::rows($db, "SELECT 'A' = 'a', 'z ' = 'z'"));
        self::assertSame([[1, 0]], self::rows($db, "SELECT FIELD('É' COLLATE utf8mb4_bin,'É ','é'), STRCMP('a' COLLATE utf8mb4_bin,'a ')"));
        self::refused($db, 'SELECT STRCMP()');
    }

    #[DataProvider('paths')]
    public function testDistinctCountsEachPartWithItsOwnComparison(bool $passthrough): void
    {
        foreach ([false, true] as $mysql) {
            $db = $this->open($passthrough, $mysql, true);
            $db->query('CREATE TABLE pairs (a VARCHAR(20) COLLATE utf8mb4_unicode_ci, b VARCHAR(20) COLLATE utf8mb4_bin, c VARCHAR(20) COLLATE utf8mb4_0900_bin, i INT)');
            $db->query("INSERT INTO pairs VALUES ('José','A','a',1),('Jose ', 'A ', 'a ',1), ('JOSE','a','A',1), ('Jose','a','A',2), ('q',NULL,'a',1), (NULL,'A','a',1)");
            $sql = 'SELECT COUNT(DISTINCT a,b), COUNT(DISTINCT a,c), COUNT(DISTINCT a,i), COUNT(DISTINCT a,b,i), COUNT(DISTINCT a COLLATE utf8mb4_bin, i) FROM pairs';
            self::assertSame([[2, 4, 3, 3, 5]], self::rows($db, $sql));
            self::assertSame([[2, 3, 3]], self::rows($db, 'SELECT COUNT(DISTINCT LOWER(a),b), COUNT(DISTINCT b,c), COUNT(DISTINCT i,b) FROM pairs'));
            $db->query('DELETE FROM pairs');
            $db->query("INSERT INTO pairs VALUES ('a,b','c','',1),('a','b,c','',1),('a','b\\0c','',1),('a','b\\0d','',1),('a','b\\0d ','',1),('a','B\\0d','',1),('a',NULL,'',1)");
            self::assertSame([[5, 5]], self::rows($db, 'SELECT COUNT(DISTINCT a,b), COUNT(DISTINCT b,c) FROM pairs'));
        }
    }

    #[DataProvider('paths')]
    public function testDistinctKeepsColumnNamesAndOrigins(bool $passthrough): void
    {
        foreach ([false, true] as $mysql) {
            $db = $this->open($passthrough, $mysql, true);
            $db->query('CREATE TEMPORARY TABLE names (id INT PRIMARY KEY, label VARCHAR(20) COLLATE utf8mb4_unicode_ci)');
            $db->query("INSERT INTO names VALUES (1,'José'),(2,'Jose'),(3,'Luz')");
            $sql = 'SELECT DISTINCT(label), label AS heading, LOWER(label) AS lowered FROM names ORDER BY heading';
            $result = $db->query($sql);
            self::assertSame(['label', 'heading', 'lowered'], $result->columns);
            self::assertSame([false, false, true], $result->computed);
            self::assertCount(2, $result->rows);
            $cursor = $db->select($sql);
            self::assertSame($result->computed, $cursor->computed);
            self::assertSame($result->columns, $cursor->columns);
            self::assertSame($result->rows, iterator_to_array($cursor));
            $result = $db->query('SELECT DISTINCT n.*, LOWER(label),label, UPPER(label),label FROM names n ORDER BY id');
            self::assertSame([false, false, true, false, true, false], $result->computed);
            self::assertSame([true], $db->query('SELECT DISTINCT n.x FROM (SELECT LOWER(label) AS x FROM names) n')->computed);

            self::assertSame([[0], [1]], self::rows($db, 'SELECT DISTINCT(id) DIV 2 AS n FROM names ORDER BY n'));
            $names = ['COUNT( DISTINCT(id))', 'COUNT(DISTINCT(label))', 'COUNT(DISTINCT (label))',
                'COUNT(DISTINCT(LOWER(label)))', 'COUNT(DISTINCT(id)) + 1'];
            $result = $db->query('SELECT ' . implode(', ', $names) . ' FROM names');
            self::assertSame($names, $result->columns);
            self::assertSame([[3, 2, 2, 2, 4]], $result->rows);
        }
    }

    #[DataProvider('paths')]
    public function testGroupingAndDistinctKeepTheComparisonOfTheText(bool $passthrough): void
    {
        foreach ([false, true] as $mysql) {
            $db = $this->open($passthrough, $mysql, true);
            $db->query('CREATE TABLE labels (id INT PRIMARY KEY, label VARCHAR(8), code VARCHAR(8) COLLATE utf8mb4_bin, KEY ix (label))'
                . ' DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
            $db->query("INSERT INTO labels VALUES (1,'José','jose'),(2,'jose ','jose '),(3,'JOSE','JOSE'),(4,'jose','José')");
            self::assertSame([[1, 3, 1]], self::rows($db, 'select count(distinct label), count(distinct code), count(distinct lower(label)) from labels'));
            self::assertTrue(Collations::areGiven(self::connection($db)));
            self::assertSame([[1]], self::rows($db, 'SELECT COUNT(*) FROM (SELECT DISTINCT l.label FROM labels l) d'));
            self::assertSame([[3]], self::rows($db, 'SELECT COUNT(*) FROM (SELECT DISTINCT label, code FROM labels) d'));
            self::assertSame([[2], [1], [1]], self::rows($db, 'SELECT COUNT(*) FROM labels GROUP BY code ORDER BY MIN(id)'));
            self::assertSame([2, 1, 1], array_column(self::rows($db, 'SELECT code, COUNT(*) FROM labels GROUP BY 1 ORDER BY MIN(id)'), 1));
            $direct = $db->stats()['direct'];
            self::assertSame([[4]], self::rows($db, 'SELECT COUNT(*) FROM labels GROUP BY label'));
            self::assertSame([[1]], iterator_to_array($db->cursor('SELECT COUNT(DISTINCT label) FROM labels')));
            self::assertSame($direct + ($passthrough ? 2 : 0), $db->stats()['direct']);
            foreach (['1', 'word', 'LOWER(label)'] as $group) {
                $sql = "SELECT LOWER(label) AS word, COUNT(*) AS many FROM labels group by $group";
                self::assertSame([4], array_column(self::rows($db, $sql), 1));
            }
            self::assertSame(['label'], $db->query('SELECT DISTINCT label FROM labels')->columns);
            self::assertSame('ok', $db->pdo()->query('PRAGMA integrity_check')->fetchColumn());
        }
    }

    #[DataProvider('paths')]
    public function testUnionTakesTheComparisonFromEitherSide(bool $passthrough): void
    {
        foreach ([false, true] as $mysql) {
            $db = $this->open($passthrough, $mysql, true);
            $db->query('CREATE TABLE people (id INT PRIMARY KEY, name VARCHAR(40), code VARCHAR(40) COLLATE utf8mb4_bin, old VARCHAR(40) CHARACTER SET latin1)'
                . ' DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
            $db->query("INSERT INTO people VALUES (1, 'José', 'jose', 'jose'), (2, 'jose ', 'jose ', 'José'), (3, 'JOSE', 'JOSE', 'JOSE'), (4, 'jose', 'José', 'x')");
            $count = static fn (string $union): int => $db->query("SELECT COUNT(*) FROM ($union) u")->rows[0][0];
            self::assertSame(1, $count("SELECT 'JOSE' AS n UNION SELECT name FROM people"));
            self::assertSame(1, $count("SELECT LOWER(name) AS n FROM people UNION SELECT 'JOSE'"));
            self::assertSame(1, $count("SELECT 'Jose' AS n UNION SELECT 'José' UNION SELECT 'jose '"));
            self::assertSame(2, $count('SELECT old FROM people UNION SELECT name FROM people'));
            self::assertSame(3, $count('SELECT name FROM people UNION SELECT code FROM people'));
            self::assertSame(3, $count('SELECT code FROM people UNION SELECT name FROM people'));
            self::assertSame(3, $count("SELECT name COLLATE utf8mb4_bin AS n FROM people UNION SELECT 'jose  '"));
            self::assertSame(3, $count("SELECT 'JOSE' AS n UNION SELECT name COLLATE utf8mb4_bin FROM people"));
            self::assertSame(4, $count("SELECT id, name FROM people UNION SELECT 2, 'JOSE'"));
            self::assertSame(5, $count("SELECT 'JOSE' AS n UNION ALL SELECT name FROM people"));
        }
    }

    #[DataProvider('paths')]
    public function testComparingTwoColumnsIsIndependentOfTheirOrder(bool $passthrough): void
    {
        foreach ([false, true] as $mysql) {
            $db = $this->open($passthrough, $mysql, true);
            $db->query('CREATE TABLE labels (id INT PRIMARY KEY, label VARCHAR(8), code VARCHAR(8) COLLATE utf8mb4_bin, legacy VARCHAR(8) CHARACTER SET latin1,'
                . ' exact_code VARCHAR(8) COLLATE utf8mb4_0900_bin) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
            $db->query("INSERT INTO labels VALUES (1,'José','jose','jose','jose'),(2,'jose ','jose','José','jose'),(3,'JOSE','JOSE','JOSE','JOSE'),(4,'jose','José','x','José')");
            $ids = static fn (string $where): array => array_column($db->query("SELECT id FROM labels WHERE $where ORDER BY id")->rows, 0);
            foreach (['label = code', 'code = label', 'labels.label = labels.code'] as $comparison) {
                self::assertSame([2, 3], $ids($comparison), $comparison);
            }
            self::assertSame([1, 4], $ids('code <> label'));
            self::assertSame([3], $ids('label = exact_code'));
            self::assertSame([1, 2, 3], $ids('label = legacy'));
            self::assertSame([1, 2, 3], $ids('legacy = label'));
            self::assertSame([3], $ids('label IN (SELECT code FROM labels WHERE id = 3)'));
            self::assertSame([[1, 4], [2, 1], [2, 2], [3, 3], [4, 1], [4, 2]], self::rows($db, 'select a.id, b.id from labels a join labels b on a.label = b.code order by a.id, b.id'));
            self::assertSame([1, 2, 3, 4], $ids('label = code COLLATE utf8mb4_unicode_ci'));
        }
    }

    #[DataProvider('paths')]
    public function testTextBoundsKeepOnlySignificantSpaces(bool $passthrough): void
    {
        $db = $this->open($passthrough, false, true);
        $db->query('CREATE TEMPORARY TABLE names (id INT PRIMARY KEY, label VARCHAR(8) COLLATE utf8mb4_unicode_ci, newer VARCHAR(8) COLLATE utf8mb4_0900_ai_ci)');
        $db->query("INSERT INTO names VALUES (1,'a ','a '),(2,'a','a'),(3,'Z','Z'),(4,'b','b')");
        self::assertSame([[0, 0, 1, 0, 1], [0, 0, 0, 1, 0], [1, 0, 1, 0, 0], [1, 0, 1, 0, 1]], self::rows(
            $db,
            "SELECT label > 'A', 'a ' > label, newer > 'A', 'a ' > newer, newer BETWEEN 'A ' AND 'b' FROM names ORDER BY id",
        ));
        self::assertSame([['a ', 'Z', 'a', 'Z']], self::rows($db, 'SELECT MIN(label), MAX(label), MIN(newer), MAX(newer) FROM names'));
    }

    #[DataProvider('paths')]
    public function testTextBoundsAndExtremesUseTheSameOrderAsAPage(bool $passthrough): void
    {
        foreach ([false, true] as $mysql) {
            $db = $this->open($passthrough, $mysql, true);
            $db->query('CREATE TABLE labels (id INT PRIMARY KEY, label VARCHAR(20) COLLATE utf8mb4_unicode_ci, KEY ix (label))');
            $db->query("INSERT INTO labels VALUES (1,'æ'),(2,'z'),(3,'nz'),(4,'ñu'),(5,'ø'),(6,'ł'),(7,'ñ'),(8,'o'),(9,'n'),(10,'p'),(11,NULL)");
            $ids = static fn (string $condition): array => array_column($db->query("SELECT id FROM labels WHERE $condition ORDER BY id")->rows, 0);
            self::assertSame([], $ids("label > 'z'"));
            self::assertSame([1, 3, 4, 6, 7, 9], $ids("label < 'o'"));
            self::assertSame([3, 4, 5, 7, 8, 9, 10], $ids("label BETWEEN 'n' AND 'p'"));
            self::assertSame([1, 2, 6], $ids("label NOT BETWEEN 'n' AND 'p'"));
            self::assertSame([5, 8, 10], $ids("'o' <= label AND label <= 'p'"));
            self::assertSame([1, 4, 5, 6, 7], $ids("label > 'z' COLLATE utf8mb4_bin"));
            self::assertSame([10, 11], $ids("id > '9'"));
            $extremes = $db->query('SELECT MIN(label), MAX(label), MIN(id) FROM labels');
            self::assertSame(['MIN(label)', 'MAX(label)', 'MIN(id)'], $extremes->columns);
            self::assertSame([['æ', 'z', 1]], $extremes->rows);
            self::assertSame([['æ']], iterator_to_array($db->cursor('SELECT MIN(label) FROM labels')));
            self::assertSame('ok', $db->pdo()->query('PRAGMA integrity_check')->fetchColumn());
        }
    }

    #[DataProvider('paths')]
    public function testFindInSetComparesWholeItemsIncludingTheirSpaces(bool $passthrough): void
    {
        $db = $this->open($passthrough, false, true);
        $item = "FIND_IN_SET('José','x,jose')";
        $result = $db->query("SELECT $item, FIND_IN_SET('ß','ss,s'), FIND_IN_SET('ß ','ss,ß,ß '), FIND_IN_SET('', 'x,'), FIND_IN_SET('', ''), FIND_IN_SET(NULL, 'jose')");
        self::assertSame([$item, "FIND_IN_SET('ß','ss,s')"], array_slice($result->columns, 0, 2));
        self::assertSame([[2, 2, 3, 2, 0, null]], $result->rows);
        $db->query('SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci');
        self::assertSame([[1, 2, 0, 0, 0, 2]], self::rows($db, "SELECT FIND_IN_SET('ß','ss,s'), FIND_IN_SET('x','x ,X'), FIND_IN_SET('josé', 'Jose'), FIND_IN_SET('a,b','a,b,c'), FIND_IN_SET('a','b，a'), FIND_IN_SET('x','X,x' COLLATE utf8mb4_bin)"));
        $db->query('SET NAMES utf8mb4 COLLATE utf8mb4_bin');
        self::assertSame([[3, 0, 1]], self::rows($db, "SELECT FIND_IN_SET('X','x,X ,X'), FIND_IN_SET('josé','x,Jose'), FIND_IN_SET('ß' COLLATE utf8mb4_unicode_ci,'ss')"));

        $db->query('CREATE TABLE labels (id INT PRIMARY KEY, label VARCHAR(20) COLLATE utf8mb4_unicode_ci, code VARCHAR(20) COLLATE utf8mb4_bin)');
        $db->query("INSERT INTO labels VALUES (1,'Straße','Abc'),(2,'josé ','abc'),(3,NULL,'x')");
        self::assertSame([[1, 1, 3, 1, 0], [2, 3, 2, 0, 0], [3, null, 0, null, 0]], self::rows(
            $db,
            "SELECT id, FIND_IN_SET(label, 'strasse,jose,josé '), FIND_IN_SET(code,'x ,abc,Abc'), FIND_IN_SET('strasse',label), FIND_IN_SET('ABC',code) FROM labels ORDER BY id",
        ));
    }

    #[DataProvider('paths')]
    public function testPatternsCompareOneCharacterAtATime(bool $passthrough): void
    {
        foreach ([false, true] as $mysql) {
            $db = $this->open($passthrough, $mysql, true);
            $db->query('CREATE TEMPORARY TABLE places (id INT PRIMARY KEY, city VARCHAR(32) COLLATE utf8mb4_0900_ai_ci,
                older VARCHAR(32) COLLATE utf8mb4_unicode_ci, spanish VARCHAR(32) COLLATE utf8mb4_spanish_ci)');
            $db->query("INSERT INTO places VALUES (1,'Łódź','Łódź','niño'), (2,'Øst','Øst','Niña'), (3,NULL,NULL,NULL)");
            self::assertSame([[1, 0, 0], [0, 0, 0], [null, null, null]], self::rows(
                $db,
                "SELECT city LIKE 'lodz', older LIKE 'lodz', spanish LIKE 'nin%' FROM places ORDER BY id",
            ));
            self::assertSame([[1], [0], [null]], self::rows($db, "SELECT city LIKE 'l%' FROM `places`"));
            self::assertSame([[2]], self::rows($db, "SELECT p.id FROM places AS p WHERE p.city LIKE 'os_' LIMIT 1"));
            self::assertSame([[1]], self::rows($db, "SELECT id FROM places p WHERE p.older COLLATE utf8mb4_unicode_520_ci LIKE 'l%'"));
            self::assertSame([[1], [2]], self::rows($db, "SELECT id FROM places WHERE spanish LIKE 'nin%' COLLATE utf8mb4_unicode_ci ORDER BY id"));
            $db->query('SET NAMES utf8mb4 COLLATE utf8mb4_general_ci');
            self::assertSame([[1, 1, 0]], self::rows($db, "SELECT 'ß' LIKE 's', '😀' LIKE '🙂', 'Ł' LIKE 'l'"));
            $db->query('SET NAMES utf8mb4 COLLATE utf8mb4_0900_ai_ci');
            self::assertSame([[0, 0, 1, 1, 0, 0, 0, 0, 0]], self::rows(
                $db,
                "SELECT 'ß' LIKE 'ss', '😀' LIKE '🙂', 'Ł' LIKE 'l', 'æ' LIKE '_', 'æ' LIKE 'ae',
                    'i\u{307}' LIKE 'i', 'abc' LIKE '％', 'a' LIKE '＿', 'Æ' NOT LIKE 'æ'",
            ));
        }
    }

    #[DataProvider('paths')]
    public function testTextChoicesUseOneComparisonForAllAlternatives(bool $passthrough): void
    {
        foreach ([false, true] as $mysql) {
            $db = $this->open($passthrough, $mysql, true);
            $db->query('CREATE TEMPORARY TABLE picks (id INT PRIMARY KEY, label VARCHAR(32) COLLATE utf8mb4_unicode_ci,
                code VARCHAR(32) COLLATE utf8mb4_bin, nopad VARCHAR(32) COLLATE utf8mb4_0900_ai_ci)');
            $db->query("INSERT INTO picks VALUES (1,'José','JOSE','José'), (2,'Jose ','Jose','Jose '),
                (3,'josé','josé','josé'), (4,NULL,NULL,NULL), (5,'01','1','01')");
            $a = "CASE label WHEN 'jose' THEN 1 ELSE 0 END";
            $b = "CASE 'jose' WHEN label THEN 1 ELSE 0 END";
            $c = "NULLIF(label,'JOSE')";
            $d = "NULLIF('JOSE',label)";
            $result = $db->query("SELECT $a, $b, $c, $d FROM picks ORDER BY id");
            self::assertSame([$a, $b, $c, $d], $result->columns);
            self::assertSame([[1, 1, null, null], [1, 1, null, null], [1, 1, null, null], [0, 0, null, 'JOSE'], [0, 0, '01', 'JOSE']], $result->rows);
            self::assertSame([[0, 0, 'José', 'JOSE'], [2, 1, null, null], [2, 1, null, null], [0, 0, null, null], [0, 0, '01', '1']], self::rows(
                $db,
                "SELECT CASE label WHEN 'jose' THEN 1 WHEN code THEN 2 ELSE 0 END,
                    CASE code WHEN label THEN 1 WHEN 'jose' THEN 2 ELSE 0 END, NULLIF(label,code), NULLIF(code,label) FROM picks ORDER BY id",
            ));
            self::assertSame([[0, null], [0, 'Jose '], [0, null], [0, null], [0, '01']], self::rows(
                $db,
                "SELECT CASE label WHEN 'jose' COLLATE utf8mb4_bin THEN 1 ELSE 0 END, NULLIF(nopad,'JOSE') FROM picks ORDER BY id",
            ));
            self::assertSame([[1, '01', 0]], self::rows($db, "SELECT CASE 'José' WHEN NULL THEN -1 WHEN 'jose' THEN 1 END, NULLIF('01','1'), CASE WHEN NULL THEN 1 ELSE 0 END"));
        }
    }

    #[DataProvider('paths')]
    public function testComputedTextInheritsItsColumnsCollation(bool $passthrough): void
    {
        foreach ([false, true] as $mysql) {
            $db = $this->open($passthrough, $mysql, true);
            $db->query('CREATE TEMPORARY TABLE names42 (id INT PRIMARY KEY, label VARCHAR(20) COLLATE utf8mb4_unicode_ci, code VARCHAR(20) COLLATE utf8mb4_bin)');
            $db->query("INSERT INTO names42 VALUES (1,'Straße', 'Abc'),(2,'josé ', 'abc'),(3,NULL, 'x')");
            $db->query('SET NAMES utf8mb4 COLLATE utf8mb4_bin');
            self::assertSame([[1, 1, 0, 0, 1, 0, 2], [2, 0, 1, 1, 0, 2, 0], [3, null, null, 0, null, 0, 1]], self::rows(
                $db,
                "SELECT id, CONCAT(label,'') = 'Strasse', TRIM(label) = 'jose', COALESCE(label, '') = 'jose', STRCMP(label,'jose'), FIELD(label,'x','José'), FIELD(code,'x  ','Abc ') FROM names42 ORDER BY id",
            ));
            self::assertSame([[1, 1, 0, 0, 2, 0, 1]], self::rows(
                $db,
                "SELECT CONCAT(label,label)='strassestrasse', 'strasse' BETWEEN 's' AND TRIM(label), FIELD('strasse',label), STRCMP('strasse',label),"
                . " FIELD(label,code,'strasse'), CONCAT(label,code)='strasseabc', CONCAT(label,LOWER(''))='strasse' FROM names42 WHERE id = 1",
            ));
            $item = "LOWER(TRIM(label)) = 'strasse'";
            $result = $db->query("SELECT $item FROM names42 WHERE id = 1");
            self::assertSame([$item], $result->columns);
            self::assertSame([[1]], $result->rows);
        }
    }

    /** A statement can name a collation independently of how the table was created. */
    #[DataProvider('paths')]
    public function testACollationThatAStatementNames(bool $passthrough): void
    {
        $sql = "SELECT 'ß' = 'ss' COLLATE utf8mb4_unicode_ci, 'a ' = 'a' COLLATE utf8mb4_bin, 'a ' = 'a' COLLATE utf8mb4_0900_bin, 'a' = 'a ' COLLATE latin2_bin,"
            . " 'a ' = 'a' COLLATE latin1_nopad_bin, 'ß' = 'ss' COLLATE utf8mb4_spanish_ci, 'ñ' = 'n' COLLATE utf8mb4_spanish_ci, 'a ' = 'a' COLLATE utf8mb4_0900_ai_ci,"
            . " 'É' = 'e' COLLATE UTF8MB4_GENERAL_CI, 'A' = 'a' COLLATE utf8mb4_bin";

        self::assertSame([[1, 1, 0, 1, 0, 1, 0, 0, 1, 0]], self::rows($this->open($passthrough, true, true), $sql));
        self::assertSame([[1, 1, 0, 1, 0, 1, 0, 0, 1, 0]], self::rows($this->open($passthrough, false, true), $sql));
    }

    #[DataProvider('paths')]
    public function testAnExplicitComparisonLeavesIndexesAndChecksAlone(bool $passthrough): void
    {
        $engine = $this->open($passthrough, false);
        $engine->query('CREATE TABLE t (id INT PRIMARY KEY, code VARCHAR(20) UNIQUE, CHECK (code COLLATE utf8mb4_unicode_ci <> \'x\'))');
        $engine->query("INSERT INTO t VALUES (1, 'Straße'), (2, 'Strasse'), (3, 'x ')");
        $sql = "SELECT id FROM t WHERE code COLLATE UTF8MB4_UNICODE_CI = 'strasse' ORDER BY id";
        self::assertEquals([[1], [2]], iterator_to_array($engine->cursor($sql)));
        self::assertEquals([[1], [2]], $engine->query($sql)->rows);
        self::assertEquals([[2]], $engine->query("SELECT id FROM t WHERE code = 'strasse'")->rows);
        self::assertSame(['code' => 'NOCASE'], Collations::columns($engine->pdo(), 't'));
        self::assertSame('ok', $engine->pdo()->query('PRAGMA integrity_check')->fetchColumn());
        foreach (['code COLLATE utf8mb4_unicode_ci', "code COLLATE 'UTF8MB4_UNICODE_CI'", 'code COLLATE `utf8mb4_unicode_ci`', "'ß' = 'ss' COLLATE utf8mb4_unicode_ci"] as $item) {
            self::assertSame([$item], $engine->query(" SELECT $item FROM t")->columns);
        }
        self::assertEquals([[1]], $engine->query(" SELECT 'ß' = 'ss' COLLATE 'UTF8MB4_UNICODE_CI'")->rows);
        self::assertEquals([[1]], $engine->query(" SELECT 'ß' = 'ss' COLLATE `utf8mb4_unicode_ci`")->rows);
        self::assertEquals([[0, 0, 1]], $engine->query("SELECT 'A' LIKE 'a' COLLATE UTF8MB4_BIN, 'A' REGEXP 'a' COLLATE `BINARY`, BINARY 'A' LIKE 'a' COLLATE utf8mb4_unicode_ci")->rows);
        self::assertStringContainsString('utf8mb4_unknown_bin', self::refused($engine, "SELECT 'x' = 'x' COLLATE utf8mb4_unknown_bin")->getMessage());
    }

    /** Only migrateCollations() changes how the texts of a table compare: not the option, and not a change of the table. */
    #[DataProvider('paths')]
    public function testATableThatExistsKeepsItsCollations(bool $passthrough): void
    {
        $release = $this->open($passthrough, false);
        $release->query(self::PEOPLE);
        $release->query("INSERT INTO people (name, code, n) VALUES ('José', 'a', 1), ('jose', 'a ', 1)");
        unset($release);

        $mysql = $this->open($passthrough, true);
        $mysql->query('CREATE TABLE tags (id INT PRIMARY KEY, name VARCHAR(40) COLLATE utf8mb4_unicode_ci, UNIQUE KEY (name))');
        $mysql->query("INSERT INTO tags VALUES (1, 'José')");
        $mysql->query('ALTER TABLE people ADD extra VARCHAR(9) COLLATE utf8mb4_general_ci');
        $mysql->query('OPTIMIZE TABLE people');
        self::assertSame(self::RELEASE + ['extra' => 'NOCASE'], Collations::columns($mysql->pdo(), 'people'));
        $mysql->query('RENAME TABLE people TO folks');
        self::assertSame(self::RELEASE + ['extra' => 'NOCASE'], Collations::columns($mysql->pdo(), 'folks'));
        self::assertSame([[2]], self::rows($mysql, "SELECT id FROM folks WHERE name = 'JOSE'"));
        // A new table is the one of the connection, also when it is made like another.
        $mysql->query('CREATE TABLE copy LIKE folks');
        self::assertSame(self::MYSQL + ['extra' => 'mysql_general_ci'], Collations::columns($mysql->pdo(), 'copy'));
        unset($mysql);

        $release = $this->open($passthrough, false);
        $release->query('ALTER TABLE tags ADD extra VARCHAR(9) COLLATE utf8mb4_bin');
        $release->query('ALTER TABLE tags RENAME TO labels');
        self::assertSame(['name' => 'mysql_unicode_ci', 'extra' => 'RTRIM'], Collations::columns($release->pdo(), 'labels'));
        self::assertSame([[1]], self::rows($release, "SELECT id FROM labels WHERE name = 'jose'"));
        self::assertSame(1062, self::refused($release, "INSERT INTO labels VALUES (2, 'JOSE', NULL)")->errno);
        $release->query('CREATE TABLE copy2 LIKE labels');
        self::assertSame(['name' => 'NOCASE', 'extra' => 'BINARY'], Collations::columns($release->pdo(), 'copy2'));
    }

    /** The PDO of an engine, without taking it: Engine::pdo() gives the comparators, for what the application runs there. */
    private static function connection(Engine $engine): \PDO
    {
        return (new \ReflectionProperty(Engine::class, 'pdo'))->getValue($engine);
    }

    public function testOnlyNonRepeatableTableOperationsLoadUnrelatedCollations(): void
    {
        $this->open(true, true)->query(self::PEOPLE);
        $db = $this->open(true, false);
        $db->query('CREATE TABLE notes (id INT PRIMARY KEY)');
        self::assertFalse(Collations::areGiven(self::connection($db)));
        $db->query('rename table notes to entries');
        self::assertTrue(Collations::areGiven(self::connection($db)));
        $other = $this->open(true, false);
        $other->query('CHECK TABLE entries');
        self::assertTrue(Collations::areGiven(self::connection($other)));
    }

    /** A point lookup, a numeric count and a binary grouping need none of the MySQL comparators. */
    #[DataProvider('paths')]
    public function testOldTablesGetTheComparatorsOnlyWhenNeeded(bool $passthrough): void
    {
        $engine = $this->open($passthrough, false);
        $engine->query(self::PEOPLE);
        foreach ([
            "INSERT INTO people (name, code, n) VALUES ('José', 'a', 1), ('ana', 'b', 2)", "UPDATE people SET n = 3 WHERE name = 'ANA'", "SELECT id FROM people WHERE name IN ('jose', 'ana') ORDER BY name",
            'SELECT COUNT(DISTINCT n) FROM people GROUP BY code', 'ALTER TABLE people ADD COLUMN extra VARCHAR(9) COLLATE utf8mb4_unicode_ci',
            'CREATE TABLE copy LIKE people', 'RENAME TABLE copy TO moved', 'OPTIMIZE TABLE people', 'CHECK TABLE people', "DELETE FROM people WHERE name = 'ana'",
        ] as $sql) {
            $engine->query($sql);
            self::assertFalse(Collations::areGiven(self::connection($engine)), $sql);
        }
        foreach ($engine->cursor('SELECT name FROM people ORDER BY name') as $row) {
            self::assertSame(['José'], $row);
        }
        self::assertFalse(Collations::areGiven(self::connection($engine)));

        self::assertEquals([[1]], $engine->query("SELECT id FROM people WHERE name COLLATE utf8mb4_unicode_ci = 'jose'")->rows);
        self::assertTrue(Collations::areGiven(self::connection($engine)));
        self::assertTrue(Collations::areGiven($engine->pdo()));
        $mysql = $this->open($passthrough, true);
        self::assertTrue(Collations::areGiven(self::connection($mysql)));
    }

    /** @return iterable<string, array{bool, string}> */
    public static function statements(): iterable
    {
        foreach (self::paths() as $path => [$passthrough]) {
            foreach ([
                "SELECT id FROM t WHERE u = 'JOSE' ORDER BY id", 'SELECT id, u FROM t ORDER BY u, id', 'SELECT COUNT(*) FROM t', 'SELECT u, COUNT(*) FROM t GROUP BY u ORDER BY 2, 1', 'SHOW CREATE TABLE t',
                'SHOW TABLE STATUS', "SELECT TABLE_NAME, TABLE_ROWS FROM information_schema.tables WHERE TABLE_SCHEMA = 'app' ORDER BY 1", 'SELECT t.id, kid.id FROM t JOIN kid USING (u)', 'SELECT u FROM t UNION SELECT u FROM kid',
                "WITH s AS (SELECT u FROM t) SELECT COUNT(*) FROM s WHERE u = 'jose'", "UPDATE t SET b = 'q' WHERE b = 'a'", 'DELETE FROM kid ORDER BY u LIMIT 1',
                "INSERT INTO t (u, b, n) VALUES ('nuevo', 'x', 5)", "INSERT INTO t (u, b, n) VALUES ('ANA', 'x', 5)", "INSERT IGNORE INTO t (u, b, n) VALUES ('ANA', 'x', 5), ('b', 'b', 6)",
                "REPLACE INTO t (u, b, n) VALUES ('ANA', 'x', 5)", "INSERT INTO t (u, n) VALUES ('ANA', 5) ON DUPLICATE KEY UPDATE n = 50", 'INSERT INTO t (u, n) SELECT CONCAT(u, id), n FROM t',
                "UPDATE t SET n = 9 WHERE u = 'jose'", "UPDATE t SET u = 'otro' WHERE id = 1", 'UPDATE t SET u = CONCAT(u, id)', 'UPDATE t JOIN kid ON kid.u = t.u SET t.n = 7', "DELETE FROM t WHERE u = 'zzz'",
                'DELETE t FROM t JOIN kid ON kid.u = t.u', 'DELETE FROM t',
                // What compares is in another table: a cascade to an index, a parent key, a trigger, and a subquery.
                'DELETE FROM numbers WHERE id = 1', "INSERT INTO child VALUES (9, 'JOSE')", "INSERT INTO child VALUES (9, 'nobody')", "UPDATE parent SET u = 'Rosé' WHERE u = 'jose'", "DELETE FROM parent WHERE u = 'jose'",
                'UPDATE plain SET n = 5', "DELETE FROM plain WHERE id IN (SELECT n FROM t WHERE u = 'jose')",
                'ALTER TABLE t ADD COLUMN x INT NOT NULL', 'ALTER TABLE t MODIFY n BIGINT', 'ALTER TABLE t DROP COLUMN n', 'ALTER TABLE t ADD KEY n_ix (n), ADD COLUMN y VARCHAR(5) COLLATE utf8mb4_unicode_ci', 'ALTER TABLE t DROP KEY u_ux',
                'ALTER TABLE t RENAME COLUMN u TO v', 'ALTER TABLE t RENAME TO t9', 'ALTER TABLE lone ADD COLUMN x INT', 'ALTER TABLE lone ADD UNIQUE KEY u_ux (u)', 'ALTER TABLE lone MODIFY u VARCHAR(2) COLLATE utf8mb4_unicode_ci',
                'ALTER TABLE lone ADD CONSTRAINT f FOREIGN KEY (u) REFERENCES parent (u)', 'ALTER TABLE child DROP FOREIGN KEY named',
                'CREATE INDEX n_ix ON t (n)', 'CREATE UNIQUE INDEX u_ux ON lone (u)', 'DROP INDEX u_ux ON t', 'RENAME TABLE lone TO away, t TO t9', 'RENAME TABLE parent TO elders',
                'CREATE TABLE c LIKE t', 'CREATE TABLE c SELECT * FROM t', 'CREATE TABLE c (u VARCHAR(30) COLLATE utf8mb4_unicode_ci PRIMARY KEY) SELECT DISTINCT u FROM t', "CREATE TEMPORARY TABLE c SELECT u FROM t WHERE u = 'jose'",
                'TRUNCATE TABLE t', 'DROP TABLE t', 'DROP TABLE child, parent', 'OPTIMIZE TABLE t', 'OPTIMIZE TABLE plain, t', 'CHECK TABLE t', 'REPAIR TABLE t', 'ANALYZE TABLE t', 'ANALYZE TABLE plain, t',
                'migrate to the release', 'migrate to MySQL', 'cursor',
            ] as $sql) {
                yield $sql . ', ' . $path => [$passthrough, $sql];
            }
        }
    }

    /**
     * SQLite asks for a comparator when it reads a statement, and the engine runs it again: a connection without the
     * option answers and leaves the file as one that has had them from the beginning, in a transaction too.
     */
    #[DataProvider('statements')]
    public function testAStatementThatAsksForTheComparatorsIsTheSameAsWithThem(bool $passthrough, string $sql): void
    {
        $text = 'VARCHAR(30) COLLATE utf8mb4_unicode_ci';
        $engine = $this->open(true, true);
        foreach ([
            "CREATE TABLE t (id INT AUTO_INCREMENT PRIMARY KEY, u $text, b VARCHAR(30) COLLATE utf8mb4_bin, n INT, UNIQUE KEY u_ux (u))", "CREATE TABLE lone (id INT PRIMARY KEY, u $text)",
            'CREATE TABLE numbers (id INT PRIMARY KEY)', "CREATE TABLE kid (id INT PRIMARY KEY, number INT, u $text, KEY u_ix (u), CONSTRAINT counted FOREIGN KEY (number) REFERENCES numbers (id) ON DELETE CASCADE)",
            "CREATE TABLE parent (u $text PRIMARY KEY)", "CREATE TABLE child (id INT PRIMARY KEY, u $text, CONSTRAINT named FOREIGN KEY (u) REFERENCES parent (u) ON DELETE CASCADE ON UPDATE CASCADE)",
            'CREATE TABLE plain (id INT PRIMARY KEY, n INT)', "INSERT INTO t (u, b, n) VALUES ('José', 'a', 1), ('ana', 'b ', 2), ('x', 'c', 3)", "INSERT INTO lone VALUES (1, 'José'), (2, 'ana')",
            'INSERT INTO numbers VALUES (1), (2)', "INSERT INTO kid VALUES (1, 1, 'JOSE'), (2, 1, 'y'), (3, 2, 'z')", "INSERT INTO parent VALUES ('José'), ('ana')", "INSERT INTO child VALUES (1, 'jose'), (2, 'ANA')", 'INSERT INTO plain VALUES (1, 1), (2, 2)',
        ] as $statement) {
            $engine->query($statement);
        }
        $engine->pdo()->exec("CREATE TRIGGER touched AFTER UPDATE ON plain BEGIN UPDATE t SET n = 0 WHERE u = 'JOSE'; END");
        unset($engine);
        gc_collect_cycles();
        $template = file_get_contents($this->file);

        foreach ([false, true] as $transaction) {
            $seen = [];
            foreach ([false, true] as $before) {
                file_put_contents($this->file, $template);
                $engine = $this->open($passthrough, false);
                if ($before) {
                    $engine->pdo();
                }
                self::assertSame($before, Collations::areGiven(self::connection($engine)));
                if ($transaction && !str_starts_with($sql, 'migrate')) {
                    $engine->query('START TRANSACTION');
                    $engine->query('INSERT INTO numbers VALUES (7)');
                }
                try {
                    $answer = match ($sql) {
                        'migrate to the release' => $engine->migrateCollations(false),
                        'migrate to MySQL' => $engine->migrateCollations(),
                        'cursor' => iterator_to_array($engine->cursor("SELECT id FROM t WHERE u <> 'JOSE' ORDER BY u")),
                        default => ($result = $engine->query($sql)) ? [$result->columns, $result->rows, $result->affectedRows, $result->insertId] : null,
                    };
                } catch (QueryException $e) {
                    $answer = [preg_replace('~_tmp_(\w+?)_[0-9a-f]{13}~', '_tmp_$1', $e->getMessage()), $e->errno];
                }
                $inside = $engine->inTransaction();
                $engine->query('COMMIT');
                unset($engine);
                $other = $this->open(true, true);
                $objects = array_map(static fn (array $object): array => [$object[1], preg_replace('~DEFAULT CURRENT.*~', '', (string) $object[3])], self::schema($other->pdo()));
                $rows = [];
                foreach (array_column(self::rows($other, 'SHOW TABLES'), 0) as $table) {
                    $rows[$table] = $other->pdo()->query('SELECT * FROM `' . $table . '` NOT INDEXED ORDER BY rowid')->fetchAll(\PDO::FETCH_NUM);
                }
                $seen[] = [$answer, $inside, $objects, $rows, $other->pdo()->query('PRAGMA integrity_check')->fetchAll(\PDO::FETCH_COLUMN), $other->pdo()->query('PRAGMA foreign_key_check')->fetchAll(\PDO::FETCH_NUM)];
                unset($other);
            }
            self::assertSame($seen[1], $seen[0], $transaction ? 'in a transaction' : 'alone');
            self::assertSame(['ok'], $seen[0][4]);
        }
    }

    /** SQLite takes a new comparator while another statement is open. */
    #[DataProvider('paths')]
    public function testTheComparatorsAreGivenWhileACursorIsOpen(bool $passthrough): void
    {
        $engine = $this->open($passthrough, true);
        $engine->query(self::PEOPLE);
        $engine->query("INSERT INTO people (name) VALUES ('José'), ('ana'), ('eva')");
        $engine = $this->open($passthrough, false);
        $cursor = $engine->cursor('SELECT id FROM people ORDER BY id');
        self::assertSame([1], $cursor->fetch());
        $given = Collations::areGiven(self::connection($engine));

        self::assertSame(1, $engine->query("UPDATE people SET n = 5 WHERE name = 'JOSE'")->affectedRows);
        // The translator reads and runs a cursor in one call, so all of them are learned before it.
        self::assertSame([!$passthrough, true], [$given, Collations::areGiven(self::connection($engine))]);
        self::assertSame([[2], [3]], iterator_to_array($cursor));
        self::assertSame([[1]], self::rows($engine, "SELECT id FROM people WHERE name = 'jose' AND n = 5"));
    }

    /** @return iterable<string, array{bool, string}> */
    public static function tablesThatTellNothing(): iterable
    {
        foreach (self::paths() as $path => [$passthrough]) {
            foreach ([
                'a date' => 'made DATETIME',
                'JSON' => 'doc JSON',
                'dates and numbers' => 'd DATE, t TIME, y YEAR, s TIMESTAMP NULL, m DECIMAL(10,2)',
                'bytes that do not pad' => 'code VARCHAR(9) COLLATE utf8mb4_0900_bin',
                'a collation without a table' => 'old VARCHAR(9) CHARACTER SET utf8mb3',
                'integers' => 'n INT',
            ] as $name => $columns) {
                yield $name . ', ' . $path => [$passthrough, $columns];
            }
        }
    }

    /**
     * Only a column that the option writes in another way tells which kind a table is. A date is "TEXT COLLATE NOCASE"
     * with the option and without it, so a table of dates tells nothing, and the connection decides as for a new one.
     */
    #[DataProvider('tablesThatTellNothing')]
    public function testATableWhoseColumnsTellNothingFollowsTheConnection(bool $passthrough, string $columns): void
    {
        $mysql = $this->open($passthrough, true);
        $mysql->query('CREATE TABLE quiet (id INT AUTO_INCREMENT PRIMARY KEY, ' . $columns . ')');
        $before = Collations::columns($mysql->pdo(), 'quiet');
        $mysql->query('ALTER TABLE quiet ADD COLUMN name VARCHAR(50) COLLATE utf8mb4_unicode_ci, ADD UNIQUE KEY name_ux (name)');
        self::assertSame($before + ['name' => 'mysql_unicode_ci'], Collations::columns($mysql->pdo(), 'quiet'));
        self::assertSame(1062, self::refused($mysql, "INSERT INTO quiet (name) VALUES ('José'), ('jose')")->errno);

        // A connection without the option gives the next column what the release gives.
        $mysql->query('ALTER TABLE quiet DROP COLUMN name');
        $release = $this->open($passthrough, false);
        $release->query('ALTER TABLE quiet ADD COLUMN name VARCHAR(50) COLLATE utf8mb4_unicode_ci, ADD UNIQUE KEY name_ux (name)');
        self::assertSame($before + ['name' => 'NOCASE'], Collations::columns($release->pdo(), 'quiet'));
        self::assertSame(2, $release->query("INSERT INTO quiet (name) VALUES ('José'), ('jose')")->affectedRows);
    }

    /** What the columns were when the statement began is what tells: the statement may change the one that told. */
    #[DataProvider('paths')]
    public function testAnAlterTableKeepsTheKindThatTheTableHadBeforeIt(bool $passthrough): void
    {
        $release = $this->open($passthrough, false);
        $release->query('CREATE TABLE old (id INT PRIMARY KEY, name VARCHAR(9) COLLATE utf8mb4_unicode_ci, made DATETIME)');
        $release->query('CREATE TABLE dates (id INT PRIMARY KEY, made DATETIME)');
        $mysql = $this->open($passthrough, true);
        $mysql->query('CREATE TABLE quiet (id INT PRIMARY KEY, made DATETIME)');
        $mysql->query('CREATE TEMPORARY TABLE passing (id INT PRIMARY KEY, made DATETIME)');
        // A table of this name that is not temporary, and is of the release.
        $release->query('CREATE TABLE passing (id INT PRIMARY KEY, name VARCHAR(9) COLLATE utf8mb4_unicode_ci)');

        // A date becomes a text. Nothing told what the table was, whoever created it, so the connection decides.
        $mysql->query('ALTER TABLE quiet MODIFY made VARCHAR(30) COLLATE utf8mb4_unicode_ci');
        self::assertSame(['made' => 'mysql_unicode_ci'], Collations::columns($mysql->pdo(), 'quiet'));
        $mysql->query('ALTER TABLE dates CHANGE made born VARCHAR(30) COLLATE utf8mb4_general_ci');
        self::assertSame(['born' => 'mysql_general_ci'], Collations::columns($mysql->pdo(), 'dates'));
        $mysql->query('ALTER TABLE passing MODIFY made VARCHAR(30) COLLATE utf8mb4_bin');
        self::assertSame(['made' => 'RTRIM'], Collations::columns($mysql->pdo(), 'passing', true));
        self::assertSame(['name' => 'NOCASE'], Collations::columns($mysql->pdo(), 'passing'));

        // The only column that told is no longer one of those, in the statement that adds another one.
        $mysql->query('ALTER TABLE old MODIFY name VARCHAR(9) CHARACTER SET utf8mb3, ADD COLUMN other VARCHAR(9) COLLATE utf8mb4_unicode_ci');
        self::assertSame(['name' => 'NOCASE', 'made' => 'NOCASE', 'other' => 'NOCASE'], Collations::columns($mysql->pdo(), 'old'));

        // A connection without the option looks at nothing but what the table has.
        $release->query('ALTER TABLE quiet ADD COLUMN more VARCHAR(9) COLLATE utf8mb4_unicode_ci');
        $release->query('ALTER TABLE old ADD COLUMN more VARCHAR(9) COLLATE utf8mb4_unicode_ci');
        self::assertSame(['made' => 'mysql_unicode_ci', 'more' => 'mysql_unicode_ci'], Collations::columns($mysql->pdo(), 'quiet'));
        self::assertSame('NOCASE', Collations::columns($mysql->pdo(), 'old')['more']);
    }

    #[DataProvider('paths')]
    public function testATemporaryTableKeepsItsCollationsWhenItIsRenamed(bool $passthrough): void
    {
        $engine = $this->open($passthrough, true, true);
        $engine->query('CREATE TEMPORARY TABLE one (name VARCHAR(9) COLLATE utf8mb4_unicode_ci)');
        // Another one with its name, that is not temporary and is as the release writes it.
        Collations::writing(false, static fn () => $engine->query('CREATE TABLE two (name VARCHAR(9) COLLATE utf8mb4_unicode_ci)'));
        Collations::writing(false, static fn () => $engine->query('ALTER TABLE one RENAME TO two'));

        self::assertSame(['name' => 'mysql_unicode_ci'], Collations::columns($engine->pdo(), 'two', true));
        self::assertSame(['name' => 'NOCASE'], Collations::columns($engine->pdo(), 'two'));
        self::assertTrue(Collations::isMysql($engine->pdo(), 'two', true));
        self::assertFalse(Collations::isMysql($engine->pdo(), 'two'));
    }

    #[DataProvider('paths')]
    public function testOpeningADatabaseChangesNothing(bool $passthrough): void
    {
        $release = $this->open($passthrough, false);
        $release->query(self::PEOPLE);
        $release->query("INSERT INTO people (name, code, n) VALUES ('José', 'a', 1), ('jose', 'a ', 1)");
        unset($release);
        gc_collect_cycles();
        $before = sha1_file($this->file);

        $mysql = $this->open($passthrough, true);
        self::assertSame([[2]], self::rows($mysql, "SELECT id FROM people WHERE name = 'JOSE'"));
        self::assertSame([[1], [2]], self::rows($mysql, 'SELECT id FROM people ORDER BY name, id'));
        unset($mysql);
        gc_collect_cycles();

        self::assertSame($before, sha1_file($this->file));
    }

    #[DataProvider('paths')]
    public function testMigratingGivesTheTablesTheCollationsOfMySqlAndBack(bool $passthrough): void
    {
        $engine = $this->open($passthrough, false);
        $engine->query(self::PEOPLE);
        $engine->query('CREATE TABLE pets (id INT PRIMARY KEY, owner INT NOT NULL, born DATE, CONSTRAINT owned FOREIGN KEY (owner) REFERENCES people (id))');
        $engine->query('CREATE TABLE toys (id INT PRIMARY KEY, name VARCHAR(40) COLLATE utf8mb4_unicode_ci, CONSTRAINT named FOREIGN KEY (name) REFERENCES people (name) ON DELETE CASCADE ON UPDATE CASCADE)');
        $engine->query("INSERT INTO people (name, code, n) VALUES ('José', 'a', 1), ('Peña', 'a ', 2), ('gone', NULL, 1), ('last', NULL, 1)");
        $engine->query("INSERT INTO pets VALUES (1, 2, '2020-01-02')");
        $engine->query("INSERT INTO toys VALUES (1, 'José'), (2, 'Gone')");
        $engine->query('DELETE FROM people WHERE id = 4');
        $indexes = static fn (): array => $engine->pdo()->query("SELECT name, sql FROM sqlite_master WHERE type = 'index' AND tbl_name = 'people' ORDER BY name")->fetchAll(\PDO::FETCH_KEY_PAIR);
        $before = $indexes();
        self::assertSame(['people__name_ux', 'people__two'], array_keys($before));
        // Names with the quote that is written around them.
        $engine->query('CREATE TABLE `the``odd` (`na``me` VARCHAR(9), UNIQUE KEY `k``1` (`na``me`)) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci');
        $engine->query("INSERT INTO `the``odd` VALUES ('Straße'), ('strasse')");

        // A table with no column that changes stays.
        self::assertSame(['people', 'the`odd', 'toys'], $engine->migrateCollations());
        self::assertSame([], $engine->migrateCollations());
        self::assertSame(self::MYSQL, Collations::columns($engine->pdo(), 'people'));
        self::assertSame(['na`me' => 'mysql_general_ci'], Collations::columns($engine->pdo(), 'the`odd'));
        self::assertSame(1062, self::refused($engine, "INSERT INTO `the``odd` VALUES ('STRASE')")->errno);
        self::assertSame([[1, 'José', 'a', 1], [2, 'Peña', 'a ', 2], [3, 'gone', null, 1]], self::rows($engine, 'SELECT * FROM people ORDER BY id'));
        self::assertSame([[1], [2]], self::rows($engine, "SELECT id FROM people WHERE name IN ('jose', 'PENA') ORDER BY id"));
        self::assertSame([[2]], self::rows($engine, "SELECT id FROM people WHERE code = 'a' AND n = 2"));
        self::assertSame(1062, self::refused($engine, "INSERT INTO people (name) VALUES ('JOSE')")->errno);
        // The indexes and foreign keys survive the migration. The refused insert took id 5.
        self::assertSame($before, $indexes());
        self::assertSame(1452, self::refused($engine, "INSERT INTO pets VALUES (2, 9, '2020-01-02')")->errno);
        self::assertSame(1451, self::refused($engine, 'DELETE FROM people WHERE id = 2')->errno);
        // A text references what is the same text for MySQL now, and a CASCADE reaches it.
        self::assertSame(1452, self::refused($engine, "INSERT INTO toys VALUES (3, 'nobody')")->errno);
        $engine->query("INSERT INTO toys VALUES (3, 'GONE ')");
        $engine->query("UPDATE people SET name = 'Rosé' WHERE id = 3");
        self::assertSame([[1, 'José'], [2, 'Rosé'], [3, 'Rosé']], self::rows($engine, 'SELECT * FROM toys ORDER BY id'));
        $engine->query("DELETE FROM people WHERE name = 'ROSE'");
        self::assertSame([[1, 'José']], self::rows($engine, 'SELECT * FROM toys'));
        self::assertSame(6, $engine->query("INSERT INTO people (name) VALUES ('new')")->insertId);

        // Release 0.3.0 can read it again.
        self::assertSame(['people', 'the`odd', 'toys'], $engine->migrateCollations(false));
        self::assertSame($before, $indexes());
        self::assertSame([], $engine->migrateCollations(false));
        self::assertSame(self::RELEASE, Collations::columns($engine->pdo(), 'people'));
        self::assertSame([], self::rows($engine, "SELECT id FROM people WHERE name = 'jose'"));
        self::assertSame(7, $engine->query("INSERT INTO people (name, code, n) VALUES ('JOSE', 'a', 2)")->insertId);
        self::assertCount(4, self::rows($engine, 'SELECT id FROM people'));
        self::assertSame(1452, self::refused($engine, "INSERT INTO toys VALUES (4, 'pena')")->errno);
    }

    /** The rows are looked for before any table changes, in every key that would refuse one of them. */
    #[DataProvider('paths')]
    public function testMigratingStopsAtTwoRowsThatBecomeOneText(bool $passthrough): void
    {
        $engine = $this->open($passthrough, false);
        $engine->query('CREATE TABLE a_first (id INT PRIMARY KEY, name VARCHAR(40))');
        $engine->query(self::PEOPLE);
        $engine->query('CREATE TABLE codes (Code VARCHAR(9) COLLATE utf8mb4_bin PRIMARY KEY, n INT, UNIQUE KEY (n))');
        // A key with a NULL refuses nothing, nor does the same text with another number.
        $engine->query("INSERT INTO people (name, code, n) VALUES ('José', 'a', 1), ('Peña', 'a ', 2), ('jose', NULL, 1), ('x', NULL, 1), ('y', 'a ', NULL), ('z', 'a', NULL), ('v', 'a', 2)");
        $engine->query("INSERT INTO codes VALUES ('k', 1), ('k ', 2)");
        $end = '. Change one of the two rows and migrate again. No table has changed.';

        foreach ([
            "Duplicate entry 'k' for key 'codes.PRIMARY': with the collations of MySQL it is the same text as 'k '" => 'DELETE FROM codes WHERE n = 2',
            "Duplicate entry 'José' for key 'people.name_ux': with the collations of MySQL it is the same text as 'jose'" => "UPDATE people SET name = 'w' WHERE id = 3",
            "Duplicate entry 'a -2' for key 'people.two': with the collations of MySQL it is the same text as 'a-2'" => 'UPDATE people SET n = 3 WHERE id = 7',
        ] as $message => $fix) {
            try {
                $engine->migrateCollations();
                self::fail($message);
            } catch (QueryException $e) {
                self::assertSame([$message . $end, 1062, '23000'], [$e->getMessage(), $e->errno, $e->sqlState]);
            }
            self::assertSame(['name' => 'NOCASE'], Collations::columns($engine->pdo(), 'a_first'));
            self::assertSame(self::RELEASE, Collations::columns($engine->pdo(), 'people'));
            self::assertSame(['Code' => 'BINARY'], Collations::columns($engine->pdo(), 'codes'));
            self::assertCount(7, self::rows($engine, 'SELECT id FROM people'));
            // Whoever owns the rows decides which one stays.
            $engine->query($fix);
        }

        self::assertSame(['a_first', 'codes', 'people'], $engine->migrateCollations());
        self::assertSame(self::MYSQL, Collations::columns($engine->pdo(), 'people'));
        self::assertSame([['k', 1]], self::rows($engine, "SELECT * FROM codes WHERE code = 'k  '"));
    }

    /** A table is written again in a transaction of its own: the ones before it stay changed, and it stays as it was. */
    #[DataProvider('paths')]
    public function testATableThatCannotBeWrittenAgainStaysAsItWas(bool $passthrough): void
    {
        $engine = $this->open($passthrough, false);
        $engine->query('CREATE TABLE a_first (id INT PRIMARY KEY, name VARCHAR(40) COLLATE utf8mb4_unicode_ci)');
        // No key refuses the row, and this does once "José" is "jose".
        $engine->query("CREATE TABLE people (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(40) COLLATE utf8mb4_unicode_ci NOT NULL, CONSTRAINT not_jose CHECK (name <> 'jose'))");
        $engine->query("INSERT INTO people (name) VALUES ('José'), ('x')");
        $definition = $engine->pdo()->query("SELECT sql FROM sqlite_master WHERE name = 'people'")->fetchColumn();
        $engine->query("INSERT INTO a_first VALUES (1, 'kept')");

        try {
            $engine->migrateCollations();
            self::fail('The check does not hold.');
        } catch (QueryException $e) {
            self::assertStringStartsWith("Table 'people' is as it was, with its collations: ", $e->getMessage());
            self::assertStringEndsWith('CHECK constraint failed: not_jose', $e->getMessage());
        }
        self::assertSame($definition, $engine->pdo()->query("SELECT sql FROM sqlite_master WHERE name = 'people'")->fetchColumn());
        self::assertSame([[1, 'José'], [2, 'x']], self::rows($engine, 'SELECT * FROM people'));
        self::assertSame(['name' => 'mysql_unicode_ci'], Collations::columns($engine->pdo(), 'a_first'));
        // Its own transaction is over, and SQLite checks the foreign keys again.
        self::assertFalse($engine->inTransaction());
        self::assertSame('1', (string) $engine->pdo()->query('PRAGMA foreign_keys')->fetchColumn());
        self::assertSame([[1, 'kept']], self::rows($engine, 'SELECT * FROM a_first'));
        // Nothing is left of the way the tables were being written.
        $engine->query('CREATE TABLE later (name VARCHAR(9) COLLATE utf8mb4_unicode_ci)');
        self::assertSame(['name' => 'NOCASE'], Collations::columns($engine->pdo(), 'later'));
        // Calling again goes on with the tables that are left.
        $engine->query('DELETE FROM people WHERE id = 1');
        self::assertSame(['later', 'people'], $engine->migrateCollations());
        self::assertSame(['name' => 'mysql_unicode_ci'], Collations::columns($engine->pdo(), 'people'));
    }

    #[DataProvider('paths')]
    public function testAtomicMigrationRollsBackEarlierTablesAndCanBeRetried(bool $passthrough): void
    {
        $engine = $this->open($passthrough, false);
        $engine->query(self::PEOPLE);
        $engine->query("INSERT INTO people (name) VALUES ('José')");
        $engine->query('CREATE TABLE toys (name VARCHAR(40) COLLATE utf8mb4_unicode_ci)');
        $pdo = $engine->pdo();
        $pdo->exec('CREATE INDEX raw_ix ON toys (name)');
        $before = self::schema($pdo);
        try {
            $engine->migrateCollations(atomic: true);
            self::fail('Migration would drop a custom index.');
        } catch (QueryException $e) {
            self::assertStringContainsString('index raw_ix', $e->getMessage());
        }
        self::assertSame($before, self::schema($pdo));
        self::assertFalse($engine->inTransaction());
        self::assertSame(1, (int) $pdo->query('PRAGMA foreign_keys')->fetchColumn());
        // The next query must leave a new transaction alone, even after a failed migration.
        $pdo->beginTransaction();
        self::assertSame([], self::rows($engine, "SELECT name FROM people WHERE name = 'jose'"));
        self::assertTrue($pdo->rollBack());

        $pdo->exec('DROP INDEX raw_ix');
        self::assertSame(['people', 'toys'], $engine->migrateCollations(atomic: true));
        self::assertSame([], $engine->migrateCollations(atomic: true));
        self::assertSame([['José']], self::rows($engine, "SELECT name FROM people WHERE name = 'jose'"));
        self::assertSame(['people', 'toys'], $engine->migrateCollations(false, true));
        self::assertSame(self::RELEASE, Collations::columns($pdo, 'people'));
    }

    /** @return list<list<mixed>> Every table, index and trigger of the file, as SQLite keeps it. */
    private static function schema(\PDO $pdo): array
    {
        return $pdo->query('SELECT type, name, tbl_name, sql FROM sqlite_master ORDER BY type, name')->fetchAll(\PDO::FETCH_NUM);
    }

    /** @return iterable<string, array{bool, string, list<string>, string, string}> */
    public static function whatMySqlDidNotMake(): iterable
    {
        $name = '"name" TEXT COLLATE NOCASE';
        $trigger = 'CREATE TRIGGER counted AFTER INSERT ON pets BEGIN DELETE FROM pets WHERE id > 99; END';
        foreach (self::paths() as $path => [$passthrough]) {
            foreach ([
                // Each one: the definition, what else is made, what would be lost, and what takes it away.
                'a trigger' => [$name, [$trigger], 'trigger counted', 'DROP TRIGGER counted'],
                'an index' => [$name, ['CREATE INDEX raw_ix ON pets (name COLLATE NOCASE, id)'], 'index raw_ix', 'DROP INDEX raw_ix'],
                'both' => [$name, [$trigger, 'CREATE UNIQUE INDEX raw_ix ON PETS (id) WHERE id > 1'], 'index raw_ix, trigger counted', 'DROP TRIGGER counted; DROP INDEX raw_ix'],
                'a check' => [$name . " NOT NULL CHECK (name <> '')", [], 'CHECK', ''],
                'two checks and a foreign key' => [$name . ' REFERENCES "a_first" ("name") CHECK (name <> \'CHECK\'), check (id > 0)', [], 'REFERENCES, CHECK', ''],
            ] as $what => [$column, $more, $lost, $undo]) {
                yield $what . ', ' . $path => [$passthrough, $column, $more, $lost, $undo];
            }
        }
    }

    /**
     * The translator writes a table again from what it knows of it. What was made through the PDO, or by another
     * program, would go without a word: a table that has it stays as it was, and the call says what it is.
     *
     * @param list<string> $more
     */
    #[DataProvider('whatMySqlDidNotMake')]
    public function testMigratingStopsAtATableThatWouldLoseSomething(bool $passthrough, string $column, array $more, string $lost, string $undo): void
    {
        $outside = new \PDO('sqlite:' . $this->file);
        $outside->exec('CREATE TABLE "a_first" (' . "\n" . '"id" INTEGER PRIMARY KEY,' . "\n" . '"check" INT, -- it has no CHECK' . "\n" . '"name" TEXT COLLATE NOCASE UNIQUE' . "\n)");
        $outside->exec('CREATE TABLE "pets" (' . "\n" . '"id" INTEGER PRIMARY KEY,' . "\n" . $column . "\n)");
        $outside->exec("INSERT INTO a_first VALUES (1, 0, 'José'); INSERT INTO pets VALUES (5, 'José'), (9, 'x')");
        unset($outside);
        $engine = $this->open($passthrough, false);
        // Now the translator knows the two tables.
        self::assertSame([['a_first'], ['pets']], self::rows($engine, 'SHOW TABLES'));
        array_map($engine->pdo()->exec(...), $more);
        $pets = static fn (): array => array_values(array_filter(self::schema($engine->pdo()), static fn (array $object): bool => strcasecmp($object[2], 'pets') === 0));
        $before = $pets();

        try {
            $engine->migrateCollations();
            self::fail('Something was lost.');
        } catch (QueryException $e) {
            self::assertSame(
                ["Table 'pets' is as it was, with its collations: it has something that no statement of MySQL made here, and would lose it: " . $lost, 1105, 'HY000'],
                [$e->getMessage(), $e->errno, $e->sqlState],
            );
        }
        self::assertSame($before, $pets());
        self::assertSame([[5, 'José'], [9, 'x']], self::rows($engine, 'SELECT * FROM pets'));
        self::assertFalse($engine->inTransaction());
        self::assertSame('1', (string) $engine->pdo()->query('PRAGMA foreign_keys')->fetchColumn());
        // The table before it was written again: the unique key inside its definition has a name now, and is not lost.
        self::assertSame(['name' => 'mysql_0900_ai_ci'], Collations::columns($engine->pdo(), 'a_first'));
        self::assertSame(1062, self::refused($engine, "INSERT INTO a_first VALUES (2, 0, 'JOSE')")->errno);

        if ($undo !== '') {
            $engine->pdo()->exec($undo);
            self::assertSame(['pets'], $engine->migrateCollations());
            self::assertSame([[5]], self::rows($engine, "SELECT id FROM pets WHERE name = 'jose'"));
        }
    }

    #[DataProvider('paths')]
    public function testANewLengthLimitCannotReplaceAnExistingCheck(bool $passthrough): void
    {
        $engine = $this->open($passthrough, false);
        $engine->query('CREATE TABLE pets (name VARCHAR(9) COLLATE utf8mb4_unicode_ci)');
        // A program using SQLite replaced the table, leaving its MySQL metadata in place.
        $pdo = $engine->pdo();
        foreach (["length(trim(name)) > 0 AND name <> 'a)b'", "length('name') <= 9", 'length([name]) <= 8'] as $check) {
            $pdo->exec("DROP TABLE pets; CREATE TABLE pets (\n`name` TEXT COLLATE NOCASE CHECK /* ) */ ($check)\n)");
            $pdo->exec("INSERT INTO pets VALUES ('José')");
            $before = self::schema($pdo);
            try {
                $engine->migrateCollations();
                self::fail('A different CHECK replaced the original one.');
            } catch (QueryException $e) {
                self::assertStringEndsWith('would lose it: CHECK', $e->getMessage());
            }
            self::assertSame($before, self::schema($pdo));
            self::assertSame([['José']], self::rows($engine, 'SELECT name FROM pets'));
        }
    }

    public function testTheLengthCheckOfARenamedColumnSurvivesMigration(): void
    {
        $engine = $this->open(true, false);
        $engine->query('CREATE TABLE pets (name VARCHAR(9) COLLATE utf8mb4_unicode_ci)');
        $engine->query('ALTER TABLE pets RENAME COLUMN name TO `new ("name" ``alias``)`');
        self::assertSame(['pets'], $engine->migrateCollations());
        self::assertSame(1406, self::refused($engine, "INSERT INTO pets VALUES ('0123456789')")->errno);
    }

    /** What the engine made is written again, whatever it is called, and so is what the application had turned off. */
    #[DataProvider('paths')]
    public function testMigratingLosesNothingThatAStatementOfMySqlMade(bool $passthrough): void
    {
        $engine = $this->open($passthrough, false);
        $engine->query('CREATE TABLE `2024` (`references` VARCHAR(9) COLLATE utf8mb4_unicode_ci PRIMARY KEY, n INT, KEY `check` (n))');
        $engine->query("CREATE TABLE pets (id INT AUTO_INCREMENT PRIMARY KEY, `check` VARCHAR(9) COLLATE utf8mb4_unicode_ci DEFAULT 'CHECK (1)', other VARCHAR(9) COLLATE utf8mb4_bin,"
            . " KEY one (other(3)), UNIQUE KEY two (`check`, other), CONSTRAINT positive CHECK (id > 0), CONSTRAINT not_x CHECK (`check` COLLATE utf8mb4_czech_ci <> 'x'),"
            . ' CONSTRAINT owned FOREIGN KEY (`check`) REFERENCES `2024` (`references`) ON DELETE CASCADE)');
        $engine->query("INSERT INTO `2024` VALUES ('José', 1)");
        $engine->query("INSERT INTO pets (`check`, other) VALUES ('José', 'a')");
        // Only the names of the collations change, and what is around the name of a table that was given one.
        $objects = static fn (Engine $engine): array => preg_replace(['~COLLATE (?:mysql_unicode_ci|NOCASE|RTRIM|BINARY)\b~', '~^CREATE TABLE .(\w+).~'], ['COLLATE', '$1'], array_column(self::schema($engine->pdo()), 3));
        $before = $objects($engine);
        unset($engine);

        // A connection that has not met the collation that the check names.
        $engine = $this->open($passthrough, false);
        $engine->query('SET foreign_key_checks = 0');
        foreach ([true, false] as $mysql) {
            self::assertSame(['2024', 'pets'], $engine->migrateCollations($mysql));
            self::assertSame(['check' => $mysql ? 'mysql_unicode_ci' : 'NOCASE', 'other' => $mysql ? 'RTRIM' : 'BINARY'], Collations::columns($engine->pdo(), 'pets'));
            self::assertSame($before, $objects($engine));
            self::assertSame('0', (string) $engine->pdo()->query('PRAGMA foreign_keys')->fetchColumn());
        }
        self::assertSame([[1, 'José', 'a']], self::rows($engine, 'SELECT * FROM pets'));
    }

    /**
     * A foreign key compares with the collation of the table that it points at. "jose" references "José" with the
     * collations of MySQL, and nothing with the ones of the release: a CASCADE would not reach it any more.
     */
    #[DataProvider('paths')]
    public function testGoingBackStopsAtARowThatWouldReferenceNothing(bool $passthrough): void
    {
        $engine = $this->open($passthrough, true);
        $engine->query('CREATE TABLE Owners (name VARCHAR(30) COLLATE utf8mb4_unicode_ci, n INT, boss VARCHAR(30) COLLATE utf8mb4_unicode_ci, PRIMARY KEY (name, n), UNIQUE KEY (name),'
            . ' CONSTRAINT led FOREIGN KEY (boss) REFERENCES owners (name))');
        $engine->query('CREATE TABLE pets (id INT AUTO_INCREMENT PRIMARY KEY, owner VARCHAR(30) COLLATE utf8mb4_unicode_ci, n INT, vet VARCHAR(30) COLLATE utf8mb4_unicode_ci,'
            . ' CONSTRAINT owned FOREIGN KEY (owner, n) REFERENCES owners (name, n) ON DELETE CASCADE, CONSTRAINT cured FOREIGN KEY (vet) REFERENCES owners (name))');
        // No row references itself: SQLite 3.37 compares the bytes there, with any collation.
        $engine->query("INSERT INTO owners VALUES ('José', 1, NULL), ('ana', 1, 'José')");
        // Rows that reference nothing already are not for this call to find.
        $engine->query('SET foreign_key_checks = 0');
        $engine->query("INSERT INTO pets (owner, n, vet) VALUES ('nobody', 1, NULL), ('ana', 1, 'nobody')");
        $engine->query('SET foreign_key_checks = 1');
        $engine->query("INSERT INTO pets (owner, n, vet) VALUES ('Ana', 1, 'ANA'), (NULL, 1, NULL)");
        $definition = $engine->pdo()->query("SELECT sql FROM sqlite_master WHERE name = 'Owners'")->fetchColumn();

        foreach ([
            // This row already references nobody with another key.
            ["UPDATE pets SET owner = 'jose' WHERE id = 2", "the row of 'pets' with rowid 2 would not find what it references in 'owners' with (owner, n)", "UPDATE pets SET owner = 'José' WHERE id = 2"],
            ["UPDATE owners SET boss = 'JOSE' WHERE name = 'ana'", "the row of 'Owners' with rowid 2 would not find what it references in 'owners' with (boss)", "UPDATE owners SET boss = 'José' WHERE name = 'ana'"],
        ] as [$change, $row, $fix]) {
            $engine->query($change);
            try {
                $engine->migrateCollations(false);
                self::fail($row);
            } catch (QueryException $e) {
                self::assertSame(
                    ["Table 'Owners' is as it was, with its collations: " . $row . '. Write the text as it is there and migrate again.', 1452, '23000'],
                    [$e->getMessage(), $e->errno, $e->sqlState],
                );
            }
            self::assertSame($definition, $engine->pdo()->query("SELECT sql FROM sqlite_master WHERE name = 'Owners'")->fetchColumn());
            self::assertFalse($engine->inTransaction());
            $engine->query($fix);
        }

        // "Ana" and "ANA" are "ana" for the release too.
        self::assertSame(['Owners', 'pets'], $engine->migrateCollations(false));
        self::assertSame(['name' => 'NOCASE', 'boss' => 'NOCASE'], Collations::columns($engine->pdo(), 'owners'));
        $engine->query('UPDATE owners SET boss = NULL');
        $engine->query('UPDATE pets SET vet = NULL');
        self::assertSame(1, $engine->query("DELETE FROM owners WHERE name = 'José'")->affectedRows);
        self::assertSame([[1], [3], [4]], self::rows($engine, 'SELECT id FROM pets ORDER BY id'));
    }

    /** A row may reference with two keys that begin with the same column, or that have the same columns and another table. */
    #[DataProvider('paths')]
    public function testGoingBackTellsTheKeysOfARowApart(bool $passthrough): void
    {
        $engine = $this->open($passthrough, true);
        $text = 'VARCHAR(30) COLLATE utf8mb4_unicode_ci';
        $engine->query("CREATE TABLE owners (a INT, b $text, d $text, UNIQUE KEY ab (a, b), UNIQUE KEY ad (a, d))");
        $engine->query("CREATE TABLE vets (a INT, d $text, UNIQUE KEY ad (a, d))");
        $engine->query("CREATE TABLE pets (id INT PRIMARY KEY, a INT, b $text, d $text, CONSTRAINT f1 FOREIGN KEY (a, b) REFERENCES owners (a, b), CONSTRAINT f2 FOREIGN KEY (a, d) REFERENCES owners (a, d),"
            . ' CONSTRAINT f3 FOREIGN KEY (a, d) REFERENCES vets (a, d))');
        $engine->query("INSERT INTO owners VALUES (1, 'José', 'José')");
        $engine->query("INSERT INTO vets VALUES (1, 'José')");
        // The first key of the row references nothing already.
        $engine->query('SET foreign_key_checks = 0');
        $engine->query("INSERT INTO pets VALUES (7, 1, 'nobody', 'jose')");

        foreach (['owners' => "UPDATE owners SET d = 'jose'", 'vets' => "UPDATE vets SET d = 'jose'"] as $table => $fix) {
            try {
                $engine->migrateCollations(false);
                self::fail('The row lost ' . $table);
            } catch (QueryException $e) {
                self::assertSame("Table '$table' is as it was, with its collations: the row of 'pets' with rowid 1 would not find what it references in '$table' with (a, d). Write the text as it is there and migrate again.", $e->getMessage());
            }
            $engine->query($fix);
        }
        self::assertSame(['vets'], $engine->migrateCollations(false));
        self::assertSame([['pets', 1, 'owners', 2]], $engine->pdo()->query('PRAGMA foreign_key_check')->fetchAll(\PDO::FETCH_NUM));
    }

    /**
     * MariaDB takes a foreign key whose parent key is not unique, and so does the engine. SQLite cannot use it: every
     * write to its table is this error while the foreign keys are on. There is nothing to break.
     */
    #[DataProvider('paths')]
    public function testMigratingGoesOnAtAForeignKeyThatSqliteCannotCheck(bool $passthrough): void
    {
        $engine = $this->open($passthrough, false);
        $text = 'VARCHAR(30) COLLATE utf8mb4_unicode_ci';
        $engine->query("CREATE TABLE a_first (x $text)");
        $engine->query("CREATE TABLE owners (id INT PRIMARY KEY, name $text, KEY name_ix (name))");
        $engine->query("CREATE TABLE pets (id INT PRIMARY KEY, owner $text, CONSTRAINT owned FOREIGN KEY (owner) REFERENCES owners (name))");
        $engine->query("CREATE TABLE vets (x $text)");
        $engine->query('SET foreign_key_checks = 0');
        $engine->query("INSERT INTO pets VALUES (1, 'jose')");
        $engine->query("INSERT INTO owners VALUES (1, 'José')");
        $engine->query('SET foreign_key_checks = 1');
        self::assertStringStartsWith('foreign key mismatch', self::refused($engine, "INSERT INTO pets VALUES (2, 'jose')")->getMessage());

        foreach ([true, false] as $mysql) {
            self::assertSame(['a_first', 'owners', 'pets', 'vets'], $engine->migrateCollations($mysql));
            self::assertSame(['owner' => $mysql ? 'mysql_unicode_ci' : 'NOCASE'], Collations::columns($engine->pdo(), 'pets'));
        }
    }

    /** NOCASE reads a text up to a NUL, so there it takes for one text what the collations of MySQL take for two. */
    #[DataProvider('paths')]
    public function testATextWithANulStopsTheMigrationWhereItIsAnotherText(bool $passthrough): void
    {
        $engine = $this->open($passthrough, false);
        $engine->query('CREATE TABLE owners (name VARCHAR(30) COLLATE utf8mb4_unicode_ci PRIMARY KEY)');
        $engine->query('CREATE TABLE pets (id INT AUTO_INCREMENT PRIMARY KEY, owner VARCHAR(30) COLLATE utf8mb4_unicode_ci, CONSTRAINT owned FOREIGN KEY (owner) REFERENCES owners (name))');
        $engine->query("INSERT INTO owners VALUES ('a\\0b')");
        $engine->query("INSERT INTO pets (owner) VALUES ('a\\0c')");

        try {
            $engine->migrateCollations();
            self::fail('The row references nothing.');
        } catch (QueryException $e) {
            self::assertStringStartsWith("Table 'owners' is as it was, with its collations: the row of 'pets' with rowid 1 would not find what it references in 'owners' with (owner).", $e->getMessage());
        }
        $engine->query("UPDATE pets SET owner = 'a\\0b'");
        self::assertSame(['owners', 'pets'], $engine->migrateCollations());

        // Two texts for the unique key now, and one for the one of the release.
        $engine->query("INSERT INTO owners VALUES ('a\\0c')");
        try {
            $engine->migrateCollations(false);
            self::fail('The two are one text.');
        } catch (QueryException $e) {
            self::assertSame(1105, $e->errno);
            self::assertStringStartsWith("Table 'owners' is as it was, with its collations: ", $e->getMessage());
            self::assertStringEndsWith('UNIQUE constraint failed: owners.name', (string) preg_replace('~_wp_sqlite_tmp_owners_\w+~', 'owners', $e->getMessage()));
        }
        self::assertSame([[2]], self::rows($engine, 'SELECT COUNT(*) FROM owners'));
        self::assertSame(['name' => 'mysql_unicode_ci'], Collations::columns($engine->pdo(), 'owners'));
    }

    /** It is of the file, whatever database the statements are looking at. */
    #[DataProvider('paths')]
    public function testMigratingAfterUse(bool $passthrough): void
    {
        $engine = $this->open($passthrough, false);
        $engine->query(self::PEOPLE);
        $engine->query('CREATE TABLE pets (id INT PRIMARY KEY, owner VARCHAR(40) COLLATE utf8mb4_unicode_ci, CONSTRAINT owned FOREIGN KEY (owner) REFERENCES people (name))');
        $engine->query("INSERT INTO people (name, code, n) VALUES ('José', 'a', 1), ('Jose', 'a ', 1)");
        $engine->query('USE information_schema');

        try {
            $engine->migrateCollations();
            self::fail('There are two rows for one text.');
        } catch (QueryException $e) {
            self::assertSame(1062, $e->errno);
        }
        $engine->query('DELETE FROM app.people WHERE id = 2');
        self::assertSame(['people', 'pets'], $engine->migrateCollations());
        self::assertSame(self::MYSQL, Collations::columns($engine->pdo(), 'people'));
        // It is still the one in use.
        self::assertSame([['information_schema']], self::rows($engine, 'SELECT DATABASE()'));
        self::assertSame(['people', 'pets'], $engine->migrateCollations(false));

        $engine->query('USE app');
        self::assertSame(self::RELEASE, Collations::columns($engine->pdo(), 'people'));
        self::assertSame([[1, 'José', 'a', 1]], self::rows($engine, 'SELECT * FROM people'));
    }

    /** A statement finds the temporary table and not the one behind it, so its rows would be the ones looked at and written. */
    #[DataProvider('paths')]
    public function testMigratingDoesNotStartWhileATemporaryTableHidesOne(bool $passthrough): void
    {
        $engine = $this->open($passthrough, false);
        $engine->query('CREATE TABLE a_first (id INT PRIMARY KEY, name VARCHAR(9) COLLATE utf8mb4_unicode_ci)');
        $engine->query('CREATE TABLE numbers (id INT PRIMARY KEY)');
        $engine->query(self::PEOPLE);
        $engine->query("INSERT INTO people (name) VALUES ('José'), ('jose')");
        // This one hides a table that has no text, and stays as it is.
        $engine->query('CREATE TEMPORARY TABLE numbers (name VARCHAR(9) COLLATE utf8mb4_unicode_ci)');
        $engine->query('CREATE TEMPORARY TABLE People (id INT, name VARCHAR(9) COLLATE utf8mb4_unicode_ci, UNIQUE KEY (name))');
        $engine->query("INSERT INTO people VALUES (1, 'x')");

        foreach ([1, 2] as $time) {
            try {
                $engine->migrateCollations();
                self::fail('It started.');
            } catch (QueryException $e) {
                self::assertSame(
                    ["A temporary table hides the table 'people': drop it, or migrate from another connection. No table has changed.", 1105, 'HY000'],
                    [$e->getMessage(), $e->errno, $e->sqlState],
                    (string) $time,
                );
            }
            self::assertSame(['name' => 'NOCASE'], Collations::columns($engine->pdo(), 'a_first'));
            self::assertSame(self::RELEASE, Collations::columns($engine->pdo(), 'people'));
            self::assertSame(['name' => 'NOCASE'], Collations::columns($engine->pdo(), 'People', true));
        }

        $engine->query('DROP TEMPORARY TABLE people');
        try {
            $engine->migrateCollations();
            self::fail('There are two rows for one text.');
        } catch (QueryException $e) {
            self::assertSame(1062, $e->errno);
        }
        $engine->query('DELETE FROM people WHERE id = 2');
        self::assertSame(['a_first', 'people'], $engine->migrateCollations());
        self::assertSame(['name' => 'NOCASE'], Collations::columns($engine->pdo(), 'numbers', true));
    }

    /** @return iterable<string, array{bool, \Closure(Engine): mixed, \Closure(Engine): mixed}> */
    public static function transactions(): iterable
    {
        $ways = [
            'START TRANSACTION' => [
                static fn (Engine $engine) => $engine->query('START TRANSACTION'),
                static fn (Engine $engine) => $engine->query('ROLLBACK'),
            ],
            'autocommit off' => [
                static fn (Engine $engine) => [$engine->query('SET autocommit = 0'), $engine->query('DELETE FROM people WHERE id = 9')],
                static fn (Engine $engine) => [$engine->query('ROLLBACK'), $engine->query('SET autocommit = 1')],
            ],
            'beginTransaction() of PDO' => [
                static fn (Engine $engine) => $engine->pdo()->beginTransaction(),
                static fn (Engine $engine) => $engine->pdo()->rollBack(),
            ],
            'BEGIN in SQLite' => [
                static fn (Engine $engine) => $engine->pdo()->exec('BEGIN'),
                static fn (Engine $engine) => $engine->pdo()->exec('ROLLBACK'),
            ],
            'SAVEPOINT in SQLite' => [
                static fn (Engine $engine) => $engine->pdo()->exec('SAVEPOINT mine'),
                static fn (Engine $engine) => $engine->pdo()->exec('ROLLBACK TO mine; RELEASE mine'),
            ],
        ];
        foreach (self::paths() as $path => [$passthrough]) {
            foreach ($ways as $name => [$begin, $rollBack]) {
                yield $name . ', ' . $path => [$passthrough, $begin, $rollBack];
            }
        }
    }

    /**
     * Each table is written again in a transaction of its own, so there is no way to do it inside another one, and
     * ending the one of the application is not for this call to do.
     *
     * @param \Closure(Engine): mixed $begin
     * @param \Closure(Engine): mixed $rollBack
     */
    #[DataProvider('transactions')]
    public function testMigratingDoesNotStartInsideATransaction(bool $passthrough, \Closure $begin, \Closure $rollBack): void
    {
        $engine = $this->open($passthrough, false);
        $engine->query(self::PEOPLE);
        $engine->query("INSERT INTO people (name) VALUES ('José')");

        foreach ([true, false] as $mysql) {
            $kind = $mysql ? self::RELEASE : self::MYSQL;
            $begin($engine);
            // Not through the engine: before PHP 8.4 the translator does not know of a transaction of the PDO either.
            $engine->pdo()->exec("INSERT INTO people (name) VALUES ('open')");
            try {
                $engine->migrateCollations($mysql);
                self::fail('It ran inside a transaction.');
            } catch (QueryException $e) {
                self::assertSame(
                    ['migrateCollations() does not run inside a transaction: commit it or roll it back first. No table has changed.', 1192, 'HY000'],
                    [$e->getMessage(), $e->errno, $e->sqlState],
                );
            }
            self::assertSame($kind, Collations::columns($engine->pdo(), 'people'));
            // The transaction is the one that was open, with what it had written and not committed.
            self::assertSame(2, (int) $engine->pdo()->query('SELECT COUNT(*) FROM people')->fetchColumn());
            $rollBack($engine);
            self::assertSame([[1]], self::rows($engine, 'SELECT COUNT(*) FROM people'));
            self::assertFalse($engine->inTransaction());

            self::assertSame(['people'], $engine->migrateCollations($mysql));
            self::assertSame($mysql ? self::MYSQL : self::RELEASE, Collations::columns($engine->pdo(), 'people'));
        }
    }

    #[DataProvider('paths')]
    public function testMigratingWhileAnotherConnectionWritesIsAnErrorOfMySql(bool $passthrough): void
    {
        $engine = $this->open($passthrough, false);
        $engine->query(self::PEOPLE);
        $engine->pdo()->exec('PRAGMA busy_timeout = 0');
        $other = new \PDO('sqlite:' . $this->file);

        // Reading is not possible, and then it is, but not writing.
        foreach (['BEGIN EXCLUSIVE', 'BEGIN IMMEDIATE'] as $begin) {
            $other->exec($begin);
            try {
                $engine->migrateCollations();
                self::fail($begin);
            } catch (QueryException $e) {
                self::assertSame(['database is locked', 1205], [$e->getMessage(), $e->errno]);
            }
            $other->exec('ROLLBACK');
            self::assertSame(self::RELEASE, Collations::columns($engine->pdo(), 'people'));
            self::assertSame('1', (string) $engine->pdo()->query('PRAGMA foreign_keys')->fetchColumn());
        }
        self::assertSame(['people'], $engine->migrateCollations());
    }

    /** With autocommit off, a transaction starts with the next statement: the call is not one, and leaves none open. */
    #[DataProvider('paths')]
    public function testMigratingWithAutocommitOffLeavesNoTransactionOpen(bool $passthrough): void
    {
        $engine = $this->open($passthrough, false);
        $engine->query(self::PEOPLE);
        $engine->query('SET autocommit = 0');
        $engine->query("INSERT INTO people (name) VALUES ('José')");
        $engine->query('COMMIT');

        self::assertSame(['people'], $engine->migrateCollations());
        self::assertFalse($engine->inTransaction());
        self::assertSame([], $engine->migrateCollations());
        self::assertFalse($engine->inTransaction());
        // Nothing is waiting for a COMMIT: another connection sees the table.
        self::assertSame(self::MYSQL, Collations::columns($this->open($passthrough, false)->pdo(), 'people'));
        self::assertSame([[1, 'José']], self::rows($this->open($passthrough, false), "SELECT id, name FROM people WHERE name = 'jose'"));
    }

    /**
     * PDO without the library does not have the collation. What compares a text fails and says so, and what does not
     * compare one works. Release 0.3.0 is another matter, and is not tried here: its ALTER TABLE takes the collation
     * away without a word. See "Going back to an older release" in docs/how-it-works.md.
     */
    public function testPdoAloneCannotCompareATextButCanWriteOneThatHasNoIndex(): void
    {
        $engine = $this->open(true, true);
        $engine->query(self::PEOPLE);
        $engine->query("INSERT INTO people (name, code, n) VALUES ('José', 'a', 1)");
        $engine->query('CREATE TABLE notes (id INT PRIMARY KEY, body VARCHAR(40) COLLATE utf8mb4_unicode_ci)');
        $engine->query("INSERT INTO notes VALUES (1, 'x')");
        unset($engine);
        gc_collect_cycles();

        $plain = new \PDO('sqlite:' . $this->file);
        $plain->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        self::assertSame([[1, 'José']], $plain->query('SELECT id, name FROM people WHERE id = 1')->fetchAll(\PDO::FETCH_NUM));
        // Counting reads the index of the names, which is the smallest.
        foreach (["SELECT id FROM people WHERE name = 'José'", 'SELECT id FROM people ORDER BY name', "INSERT INTO people (name) VALUES ('x')", "UPDATE people SET name = 'x'", 'SELECT COUNT(*) FROM people', 'PRAGMA integrity_check', "SELECT id FROM notes WHERE body = 'x'", "DELETE FROM notes WHERE body = 'x'"] as $sql) {
            try {
                $plain->query($sql);
                self::fail($sql);
            } catch (\PDOException $e) {
                self::assertStringEndsWith('no such collation sequence: mysql_unicode_ci', $e->getMessage(), $sql);
            }
        }
        // A column with RTRIM is of SQLite.
        self::assertSame([[1]], $plain->query("SELECT id FROM people WHERE code = 'a  '")->fetchAll(\PDO::FETCH_NUM));

        // No index has to know where these texts go, so they are written, and written right.
        $plain->exec("INSERT INTO notes VALUES (2, 'José')");
        $plain->exec("UPDATE notes SET body = 'Peña' WHERE id = 1");
        self::assertSame([[1], [2]], self::rows($this->open(true, true), "SELECT id FROM notes WHERE body IN ('jose', 'pena') ORDER BY id"));
    }
}
