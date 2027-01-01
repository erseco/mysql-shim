<?php

declare(strict_types=1);

namespace MysqlSqliteBridge\Tests;

use MysqlSqliteBridge\Accents;
use MysqlSqliteBridge\Collations;
use MysqlSqliteBridge\Engine;
use MysqlSqliteBridge\Functions;
use MysqlSqliteBridge\PassthroughPolicy;
use MysqlSqliteBridge\Rewriter;
use MysqlSqliteBridge\Schema;
use MysqlSqliteBridge\SqlScanner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** What the servers answer is in the script "texts with accents" of reference/scripts.php. */
final class AccentsTest extends TestCase
{
    public function testATextWithoutAccents(): void
    {
        // Another test may have built the table of letters.
        (new \ReflectionProperty(Accents::class, 'map'))->setValue(null, null);
        foreach (['Málaga' => 'malaga', 'ÑOÑO' => 'nono', 'Übergröße' => 'ubergroße', 'Çelik İ' => 'celik i', "Jose\u{301}" => "jose\u{301}", 'ΆΈΉ ΐ' => 'αεη ι', 'Ёлка й' => 'елка й',
            'Nguyễn' => 'nguyen', '日本語' => '日本語', 'a%_\\\\B' => 'a%_\\\\b', '' => '', "\xff\xfeA" => '??a'] as $text => $expected) {
            self::assertSame($expected, Accents::fold($text));
        }
        self::assertSame(str_repeat('arbol', 20), Accents::fold(str_repeat('ÁRBOL', 20)));
        foreach ([null, 5, 1.5] as $value) {
            self::assertSame($value, Accents::fold($value));
            self::assertSame($value, Collations::patternKey($value, 255));
        }
        self::assertSame('Łódź', Collations::patternKey('Łódź', 0));
        self::assertSame('％＿＼', Collations::patternKey('％＿＼', 255));
    }

    private static function engine(): Engine
    {
        $engine = Engine::open(':memory:', ['translator' => MYSQL_SHIM_TRANSLATOR]);
        $engine->query('CREATE TABLE p (id INT PRIMARY KEY, name VARCHAR(40), code VARCHAR(20) COLLATE utf8mb4_bin, n INT)');
        $engine->query('CREATE TABLE q (n VARCHAR(20), other INT)');
        $engine->query("INSERT INTO p VALUES (1, 'Zoe', 'b', 1), (2, 'Álvaro', 'A', 2), (3, 'alba', 'a', 10)");

        return $engine;
    }

    /** @return iterable<string, array{string, bool}> Whether it runs directly. */
    public static function statements(): iterable
    {
        yield 'a search' => ["SELECT id FROM p WHERE name LIKE '%alv%'", true];
        yield 'an order' => ['SELECT id FROM p ORDER BY name', true];
        yield 'both' => ["SELECT id FROM p WHERE name NOT LIKE 'z%' ORDER BY name DESC, id LIMIT 5", true];
    }

    #[DataProvider('statements')]
    public function testItDoesNotNeedTheTranslator(string $sql, bool $isDirect): void
    {
        $engine = self::engine();
        $before = $engine->stats()['direct'];
        $engine->query($sql);

        self::assertSame($isDirect, $engine->stats()['direct'] > $before);
    }

    public function testOrdersAndRangesReadThroughControlCharacters(): void
    {
        foreach ([true, false] as $passthrough) {
            $db = Engine::open(':memory:', ['passthrough' => $passthrough]);
            $db->query('CREATE TABLE labels (id INT PRIMARY KEY, title VARCHAR(40) COLLATE utf8mb4_0900_ai_ci, legacy VARCHAR(40) COLLATE utf8mb4_general_ci)');
            $insert = $db->pdo()->prepare('INSERT INTO labels VALUES (?, ?, ?)');
            foreach (["a\0d", "a\0b", 'aa', "a\x1dc", "a\1e", "a\0b", "a\x7fz"] as $i => $label) {
                $insert->execute([$i + 1, $label, $label]);
            }
            // MySQL 8.4 ignores these controls in 0900_ai_ci but gives each a weight in general_ci.
            foreach (['title' => [3, 2, 6, 4, 1, 5, 7], 'legacy' => [2, 6, 1, 5, 4, 3, 7]] as $column => $ids) {
                self::assertSame($ids, array_column($db->query("SELECT id FROM labels ORDER BY $column, id LIMIT 7")->rows, 0));
                self::assertSame($ids, array_column($db->query("SELECT DISTINCT id, $column AS value FROM labels ORDER BY 2, 1")->rows, 0));
            }
            self::assertSame([[2], [3], [6]], $db->query("SELECT id FROM labels WHERE title < 'ac' ORDER BY id")->rows);
            self::assertSame([['aa', "a\x7fz"]], $db->query('SELECT MIN(title), MAX(title) FROM labels')->rows);
        }
    }

    public function testPaddingSortsAfterControlsAndBeforeLetters(): void
    {
        // A space before a control and the control itself each take a two-byte weight below the final pad.
        self::assertSame("a\x1f \x1f \x1f\tb\x1f\x1f\x1f\0 ", Collations::sortKey("A  \tB\x1f\0", 45));
        foreach ([true, false] as $passthrough) {
            $db = Engine::open(':memory:', ['passthrough' => $passthrough]);
            $db->query('CREATE TABLE labels (id INT PRIMARY KEY, legacy VARCHAR(40) COLLATE utf8mb4_general_ci,'
                . ' title VARCHAR(40) COLLATE utf8mb4_unicode_ci, modern VARCHAR(40) COLLATE utf8mb4_0900_ai_ci)');
            $insert = $db->pdo()->prepare('INSERT INTO labels VALUES (?, ?, ?, ?)');
            foreach (['', ' ', "\0", 'A', 'a ', "a\0", "a \0", "a  \0", "a\x1f", "a\t", "a \t", "a  \t",
                'a  Z', 'a Z', 'ab', "Á \t", "a\x1f\0", "A \tZ", "a  \x1f", "a \x1f"] as $i => $label) {
                $insert->execute([$i + 1, $label, $label, $label]);
            }
            // MySQL 8.4 pads the shorter value in general_ci and unicode_ci, but not in 0900_ai_ci.
            foreach ([
                'legacy' => [3, 1, 2, 6, 10, 17, 9, 7, 11, 16, 18, 20, 8, 12, 19, 4, 5, 13, 14, 15],
                'title' => [1, 2, 3, 10, 11, 16, 18, 12, 4, 5, 6, 7, 8, 9, 17, 19, 20, 13, 14, 15],
                'modern' => [1, 3, 2, 4, 6, 9, 17, 10, 5, 7, 20, 11, 16, 18, 8, 19, 12, 13, 14, 15],
            ] as $column => $ids) {
                self::assertSame($ids, array_column($db->query("SELECT id FROM labels ORDER BY $column, id LIMIT 20")->rows, 0));
                self::assertSame($ids, array_column($db->query("SELECT id FROM labels ORDER BY $column, id")->rows, 0));
            }
            self::assertSame([4, 5, 13, 14], array_column($db->query("SELECT id FROM labels WHERE legacy BETWEEN 'a' AND 'a Z' ORDER BY id")->rows, 0));
            self::assertSame([["a\0", "a\t", 'A']], $db->query('SELECT MIN(legacy), MIN(title), MIN(modern) FROM labels WHERE id > 3')->rows);
        }
    }

    public function testSortingASimpleColumnFoldsOnlyWhatSqliteCannot(): void
    {
        $engine = self::engine();
        $pdo = $engine->pdo();
        $pdo->exec("INSERT INTO p (id, name) VALUES (4, NULL), (5, 'ZOE'), (6, 'z'), (7, 'a'||char(0)||'b'), (8, 'a'||char(0)||'a'),"
            . " (9, 'a'||char(1)), (10, 'a'||char(1)||char(1)), (11, 'a'), (12, 'A'), (13, 'a'||char(0)||'A'), (14, 'Ä'), (15, 'a'||char(0))");
        $schema = new Schema($pdo, static fn (): array => []);
        foreach (['name', '`name`'] as $name) {
            $sql = "select `id` from `p` order by mysql_fold($name) DESC, id LIMIT 12";
            self::assertStringContainsString("mysql_order($name)", PassthroughPolicy::ordered($sql, $schema));
            $unicode = "SELECT id FROM p ORDER BY mysql_fold($name, 255), id LIMIT 15";
            self::assertSame("SELECT id FROM p ORDER BY mysql_sort($name), id LIMIT 15", PassthroughPolicy::ordered($unicode, $schema));
            foreach (['', ' DESC'] as $order) {
                $sql = "SELECT id FROM p ORDER BY mysql_fold($name)$order, id LIMIT 15";
                $expected = $pdo->query($sql)->fetchAll(\PDO::FETCH_NUM);
                self::assertSame($expected, $pdo->query(PassthroughPolicy::ordered($sql, $schema))->fetchAll(\PDO::FETCH_NUM));
                $expected = $pdo->query("SELECT id FROM p ORDER BY mysql_fold(name, 255)$order, id")->fetchAll(\PDO::FETCH_NUM);
                $sql = "SELECT `id` FROM `p` ORDER BY $name$order, id LIMIT 15";
                $before = $engine->stats()['direct'];
                self::assertSame($expected, $engine->query($sql)->rows);
                self::assertSame($before + 1, $engine->stats()['direct']);
                self::assertSame($expected, iterator_to_array($engine->cursor($sql)));
            }
        }
        self::assertSame(['610101010262', null], $pdo->query("SELECT hex(mysql_order('Á'||char(0,1)||'B')), mysql_order(NULL)")->fetch(\PDO::FETCH_NUM));
        $folded = [];
        Functions::define($pdo, 'mysql_order', static function (?string $value) use (&$folded): ?string {
            $folded[] = $value;

            return Accents::fold($value);
        }, 1);
        $pdo->query(PassthroughPolicy::ordered('SELECT id FROM p ORDER BY mysql_fold(name) LIMIT 1', $schema));
        self::assertContains('Álvaro', $folded);
        self::assertNotContains('Zoe', $folded);
        $padded = 'SELECT id FROM p ORDER BY mysql_fold(name, 45) LIMIT 1';
        self::assertSame($padded, PassthroughPolicy::ordered($padded, $schema));
        $pdo->exec("CREATE TABLE old (name TEXT); INSERT INTO old VALUES (X'41'), ('Z')");
        $sql = 'SELECT name FROM old ORDER BY mysql_fold(name) LIMIT 2';
        self::assertSame(['A', 'Z'], $pdo->query(PassthroughPolicy::ordered($sql, $schema))->fetchAll(\PDO::FETCH_COLUMN));
        foreach (['SELECT id FROM p ORDER BY mysql_fold(name)', 'SELECT id FROM p ORDER BY mysql_fold(n) LIMIT 5', "SELECT 'ORDER BY mysql_fold(name)' FROM p",
            'SELECT id FROM p ORDER BY mysql_fold(name) + 1 LIMIT 3', 'SELECT id FROM p ORDER BY mysql_fold(lower(name)) LIMIT 6',
            'SELECT id FROM p WHERE id = 1 ORDER BY mysql_fold(name) LIMIT 5', 'SELECT id FROM (SELECT id, name FROM p) q ORDER BY mysql_fold(name) LIMIT 9'] as $sql) {
            self::assertSame($sql, PassthroughPolicy::ordered($sql, $schema));
        }
    }

    /** @return iterable<string, array{string, list<int>}> The order from MySQL 8.4. */
    public static function letterOrders(): iterable
    {
        yield 'utf8mb4_general_ci' => ['utf8mb4_general_ci', [2, 3, 4, 32, 20, 23, 24, 25, 29, 30, 28, 17, 19, 14, 16, 15, 11, 31, 12, 27, 13, 7, 6, 8, 9, 5, 1, 21, 10, 22, 18, 26]];
        yield 'utf8mb4_unicode_ci' => ['utf8mb4_unicode_ci', [2, 3, 1, 4, 32, 20, 22, 21, 23, 24, 25, 29, 30, 28, 17, 19, 18, 14, 16, 15, 11, 31, 12, 26, 27, 10, 13, 6, 7, 8, 9, 5]];
        yield 'utf8mb4_unicode_520_ci' => ['utf8mb4_unicode_520_ci', [1, 2, 3, 4, 32, 20, 21, 22, 23, 24, 25, 29, 30, 28, 17, 18, 19, 14, 16, 15, 10, 11, 31, 12, 26, 27, 13, 6, 7, 8, 9, 5]];
        yield 'utf8mb4_spanish_ci' => ['utf8mb4_spanish_ci', [2, 3, 1, 4, 32, 20, 22, 21, 23, 24, 25, 29, 30, 28, 17, 19, 18, 16, 15, 14, 11, 31, 12, 26, 27, 10, 13, 6, 7, 8, 9, 5]];
        yield 'utf8mb4_0900_ai_ci' => ['utf8mb4_0900_ai_ci', [1, 2, 3, 4, 32, 20, 21, 22, 23, 24, 25, 29, 30, 28, 17, 18, 19, 14, 16, 15, 10, 11, 31, 12, 26, 27, 13, 6, 7, 8, 9, 5]];
    }

    /** @param list<int> $expected */
    #[DataProvider('letterOrders')]
    public function testTheOrderOfLettersComesFromTheColumn(string $collation, array $expected): void
    {
        $labels = ['æ', 'ae', 'az', 'b', 'z', 'ss', 'ß', 'straßE', 'Strasse', 'ø', 'o', 'oA', 'p', 'ñ', 'nz', 'n', 'l', 'ł', 'lX', 'd', 'ð', 'đ', 'e', 'É', 'é', 'œ', 'oe', 'j', 'i', 'ı', 'o ', 'c'];
        foreach ([true, false] as $direct) {
            $db = Engine::open(':memory:', ['passthrough' => $direct]);
            $db->query("CREATE TABLE titles (id INT AUTO_INCREMENT PRIMARY KEY, title VARCHAR(40) COLLATE $collation)");
            $db->query("INSERT INTO titles (title) VALUES ('" . implode("'),('", $labels) . "')");
            $ids = static fn (string $sql): array => array_column($db->query($sql)->rows, 0);
            self::assertSame($expected, $ids('SELECT id FROM titles ORDER BY title, id'));
            self::assertSame(array_reverse($expected), $ids('SELECT id, title AS t FROM titles ORDER BY t DESC, id DESC'));
            self::assertSame(array_slice($expected, 2, 26), $ids('SELECT id FROM titles ORDER BY title, id LIMIT 26 OFFSET 2'));
            $pair = $collation === 'utf8mb4_0900_ai_ci' ? [11, 31] : [31, 11];
            self::assertSame($pair, $ids('SELECT id FROM titles WHERE id IN (11,31) ORDER BY title, id DESC'));
            self::assertSame($pair, array_values(array_intersect($ids('SELECT id FROM titles ORDER BY title, id DESC LIMIT 32'), $pair)));
            self::assertSame($expected, $ids('select id from titles order by titles.title, id'));
            self::assertSame([3, 1], $ids('SELECT id FROM titles WHERE id IN (1,3) ORDER BY title COLLATE UTF8MB4_UNICODE_CI'));
            self::assertSame([1, 3], $ids('SELECT id FROM titles WHERE id IN (1,3) ORDER BY title COLLATE utf8mb4_0900_ai_ci'));
        }
    }

    public function testLettersThatSortAfterEveryWordStartingWithTheirBase(): void
    {
        $db = self::engine();
        self::assertSame('ß', $db->pdo()->query("SELECT mysql_fold('ß', 0)")->fetchColumn());
        $db->query('CREATE TABLE letters (letter VARCHAR(10) COLLATE utf8mb4_spanish_ci)');
        $letters = explode(',', 'a,az,æ,b,d,dz,đ,ð,e,f,fz,ƒ,g,h,hz,ħ,i,iz,ı,j,l,lz,ł,m,n,nz,ñ,ŋ,o,oz,ø,p,t,tz,ŧ,u');
        $db->query("INSERT INTO letters VALUES ('" . implode("'),('", array_reverse($letters)) . "')");
        self::assertSame($letters, array_column($db->query('SELECT letter FROM letters ORDER BY letter')->rows, 0));
    }

    public function testTheIndexStaysInUseWhereThereAreNoLetters(): void
    {
        $engine = self::engine();
        $engine->query('CREATE TABLE c (path VARCHAR(50), KEY path (path))');
        self::assertSame([], $engine->query("SELECT path FROM c WHERE path LIKE '/1/23/%'")->rows);
        $plan = $engine->pdo()->query("EXPLAIN QUERY PLAN SELECT path FROM c WHERE path LIKE '/1/23/%'")->fetchAll(\PDO::FETCH_ASSOC);
        self::assertStringContainsString('SEARCH', $plan[0]['detail']);
    }

    public function testOnlyTheColumnsWithTextAreSortedWithoutAccents(): void
    {
        $engine = self::engine();
        $ids = static fn (string $order): array => array_column($engine->query('SELECT id FROM p ORDER BY ' . $order)->rows, 0);

        self::assertSame([3, 2, 1], $ids('name'));
        self::assertSame([3, 2, 1], $ids('name ASC, id DESC'));
        self::assertSame([3, 2, 1], $ids("p.name ASC , id, CONCAT(code, ',') LIMIT 5"));
        self::assertSame([3, 2, 1], $ids("CONCAT(name, 'x') ASC, id ASC"));
        self::assertSame([3, 2, 1], $ids("concat(name, 'x')"));
        self::assertSame([1, 2, 3], $ids('name DESC'));
        self::assertSame([2, 3, 1], $ids('code'), 'A binary collation.');
        // Another table has a text with that name: numbers stay in their order.
        self::assertSame([1, 2, 3], $ids('n'));
    }

    /** An expression of 8 KB used to be too long for the pattern that splits the list. */
    public function testALongOrder(): void
    {
        $case = implode(' ', array_map(static fn (int $i): string => "WHEN $i THEN " . (3000 - $i), range(1, 2000)));

        self::assertSame([[3], [2], [1]], self::engine()->query("SELECT id FROM p ORDER BY CASE id $case END, name")->rows);
    }

    /** The servers do not know which one it is. SQLite takes the first. */
    public function testTheFirstOfTwoItemsWithTheSameName(): void
    {
        $engine = self::engine();
        foreach (['k', 'K', '`k`'] as $name) {
            self::assertSame([1, 2, 3], array_column($engine->query("SELECT CONCAT(id, 'x') AS k, id, name AS k FROM p ORDER BY $name")->rows, 1), $name);
        }
    }

    public function testAnOrderOfAUnionStays(): void
    {
        $rows = self::engine()->query('select name from p where id > 1 union select name from p where id = 1 order by name')->rows;

        self::assertCount(3, $rows);
    }

    /** The name was in one table when the first query ran, and it is in two for the second one. */
    public function testAnotherConnectionAddsAColumn(): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'shim');
        try {
            [$one, $two] = [Engine::open($file, ['translator' => MYSQL_SHIM_TRANSLATOR]), Engine::open($file, ['translator' => MYSQL_SHIM_TRANSLATOR])];
            $one->query('CREATE TABLE a (id INT, name VARCHAR(20))');
            $one->query('CREATE TABLE b (id INT)');
            $one->query("INSERT INTO a VALUES (1, 'zeta'), (2, 'Álava')");
            $one->query('INSERT INTO b VALUES (1), (2)');
            $sql = 'SELECT a.* FROM a JOIN b ON a.id = b.id WHERE a.id > (0) ORDER BY name';
            self::assertSame([[2, 'Álava'], [1, 'zeta']], $one->query($sql)->rows);
            $two->query('ALTER TABLE b ADD COLUMN name VARCHAR(20)');
            self::assertSame([[2, 'Álava'], [1, 'zeta']], $one->query($sql)->rows);
        } finally {
            unset($one, $two);
            unlink($file);
        }
    }

    public function testABinaryColumnOnTheRight(): void
    {
        self::assertSame([[2]], self::engine()->query("SELECT id FROM p WHERE 'A' LIKE code")->rows);
    }

    /** Another table has a number with the name of a text: before PHP 8.4, a function gets one in 32 bits. */
    public function testATextWithTheNameOfANumber(): void
    {
        $engine = self::engine();
        $engine->query('CREATE TABLE r (name BIGINT, other VARCHAR(20))');
        $engine->query("INSERT INTO r VALUES (34600999999, 'Ñandú')");

        self::assertSame([[2]], $engine->query("SELECT id FROM p WHERE name LIKE CONCAT('alv', '%')")->rows);
        self::assertSame([['Ñandú']], $engine->query("SELECT other FROM r WHERE name LIKE CONCAT('%', '999')")->rows);
        self::assertSame([[1]], $engine->query("SELECT COUNT(*) FROM r WHERE other like 'nan%'")->rows);
    }

    /** Another table has a binary column with the name of the key. */
    public function testRowsAndTheirNumberAgree(): void
    {
        $engine = self::engine();
        $engine->query('CREATE TABLE api_key (id VARCHAR(32) COLLATE utf8mb4_bin PRIMARY KEY)');
        $rows = "SELECT id FROM p WHERE name LIKE '%alv%' GROUP BY id";

        self::assertSame([[2]], $engine->query($rows)->rows);
        self::assertSame([[1]], $engine->query("SELECT COUNT(*) FROM ($rows) d")->rows);
        self::assertSame([[1]], $engine->query("SELECT COUNT(*) AS k FROM (SELECT 1 AS x FROM p WHERE name LIKE '%alv%' GROUP BY id) d WHERE x > 0")->rows);
        // The name of another column may hide a binary one.
        self::assertSame([[3]], $engine->query("SELECT id FROM (SELECT id, code AS name FROM p) q WHERE name LIKE 'a'")->rows);
    }

    public function testTheNamesOfTheColumnsStay(): void
    {
        $result = self::engine()->query("SELECT name LIKE 'alv%', name FROM p WHERE name LIKE 'alv%' ORDER BY name");

        self::assertSame([["name LIKE 'alv%'", 'name'], [[1, 'Álvaro']]], [$result->columns, $result->rows]);
        self::assertSame([[1]], self::engine()->query("SELECT 'José' LIKE 'jose'")->rows);
    }

    /** Texts with accents, columns with bytes, and names that are a text in one table and a number, or a table, in another place. */
    private static function town(): Engine
    {
        $engine = Engine::open(':memory:', ['translator' => MYSQL_SHIM_TRANSLATOR]);
        $engine->query('CREATE TABLE p (id INT PRIMARY KEY, name VARCHAR(40), town VARCHAR(40), nickname VARCHAR(20) COLLATE utf8mb4_bin, note VARCHAR(20), n INT, data BLOB, `as` VARCHAR(20))');
        $engine->query('CREATE TABLE z (id INT, name VARCHAR(20), n INT, note INT)');
        $engine->query('CREATE TABLE town (id INT)');
        $engine->query('CREATE TABLE l (id INT, code VARCHAR(20)) DEFAULT CHARSET=latin1 COLLATE=latin1_bin');
        $engine->query("INSERT INTO p VALUES (1, 'Zoe', 'Úbeda', 'Zoé', 'x', 1, 'x', 'z'), (2, 'Álvaro', 'zamora', 'á', 'á', 2, 'xy', 'á'), (3, 'alba', 'Ávila', 'a', 'y', 10, '', 'a')");
        $engine->query("INSERT INTO z VALUES (1, 'uno', 3, 1), (2, 'Último', 2, 2), (3, 'dos', 1, 3)");
        $engine->query('INSERT INTO town VALUES (1), (2)');
        $engine->query("INSERT INTO l VALUES (1, 'á'), (2, 'A'), (3, 'a')");

        return $engine;
    }

    /**
     * What MySQL 8.4 and MariaDB 11.8 answer. By their names the rows are 3, 2, 1, and 3, 1, 2 where the accents count.
     *
     * @return iterable<string, array{string, list<list<mixed>>}>
     */
    public static function answers(): iterable
    {
        yield 'two queries in parentheses' => ["(SELECT id FROM p WHERE name LIKE 'alv%') UNION (SELECT id FROM p WHERE name LIKE 'ZÓ%') ORDER BY id", [[1], [2]]];
        yield 'a pattern after a group' => ["SELECT id FROM p WHERE id > 0 AND(name) LIKE 'a%' ORDER BY id", [[2], [3]]];
        yield 'a pattern on bytes' => ["SELECT id FROM p WHERE data LIKE 'X%'", []];
        yield 'a pattern on a text given the name of bytes' => ["SELECT id FROM (SELECT id, name AS data FROM p) q WHERE data LIKE 'alv%'", [[2]]];
        yield 'an order on a number given the name of a text' => ['SELECT id FROM (SELECT id, n AS name FROM p) q ORDER BY name', [[1], [2], [3]]];
        yield 'a separate letter of a language' => ["SELECT 'año' LIKE 'ano' COLLATE utf8mb4_spanish_ci", [[0]]];
        yield 'the pattern tells accents apart' => ["SELECT id FROM p WHERE name LIKE 'zóE' COLLATE utf8mb4_0900_as_ci", []];
        yield 'the column tells accents apart' => ["SELECT id FROM p WHERE name COLLATE UTF8MB4_0900_AS_CI LIKE 'ál%' ORDER BY id", [[2]]];
        yield 'a quoted collation of a pattern' => ["SELECT id FROM p WHERE name NOT LIKE 'ál%' COLLATE 'utf8mb4_0900_as_ci' ORDER BY id", [[1], [3]]];
        yield 'the letters also differ in case' => ["SELECT id FROM p WHERE name LIKE 'á%' COLLATE utf8mb4_0900_as_cs", []];
        yield 'a binary name in quotes' => ["SELECT id FROM p WHERE name LIKE 'zoe' COLLATE `UTF8MB4_BIN`", []];
        yield 'a name that overrides the binary column' => ["SELECT id FROM p WHERE nickname COLLATE utf8mb4_unicode_ci LIKE 'zoE'", [[1]]];
        yield 'a pattern in two pieces inside a call' => ["SELECT id FROM p WHERE name LIKE LOWER('ÁL' 'VA%')", [[2]]];
        yield 'a collation in capitals before the one of the column' => ["SELECT id FROM p WHERE nickname LIKE 'Á' COLLATE UTF8MB4_UNICODE_CI ORDER BY id", [[2], [3]]];
        // For a client in latin1. In utf8mb4 the servers do not take this collation.
        yield 'a collation of latin1 that minds the accents' => ["SELECT id FROM l WHERE code LIKE 'a' COLLATE latin1_general_ci ORDER BY id", [[2], [3]]];
        yield 'a text with the length of some bytes' => ["SELECT id FROM p WHERE CONCAT('José ', LENGTH(data)) LIKE 'jose 2'", [[2]]];

        yield 'a position, in small letters' => ['select id from p order by 1 desc', [[3], [2], [1]]];
        yield 'the position of a text, in small letters' => ['select id, name from p order by 2', [[3, 'alba'], [2, 'Álvaro'], [1, 'Zoe']]];
        yield 'a position without a space after SELECT' => ['SELECT`name` FROM p ORDER BY 1', [['alba'], ['Álvaro'], ['Zoe']]];
        yield 'a position without a space after the comma' => ['SELECT id,name FROM p ORDER BY 2', [[3, 'alba'], [2, 'Álvaro'], [1, 'Zoe']]];
        yield 'a position before a star' => ['SELECT p.name, z.* FROM p JOIN z ON p.id = z.id ORDER BY 1', [['alba', 3, 'dos', 1, 3], ['Álvaro', 2, 'Último', 2, 2], ['Zoe', 1, 'uno', 3, 1]]];
        yield 'an alias in capitals' => ["SELECT CONCAT(name, 'x') AS K FROM p ORDER BY k", [['albax'], ['Álvarox'], ['Zoex']]];
        yield 'an order in capitals' => ["SELECT CONCAT(name, 'x') AS k FROM p ORDER BY K", [['albax'], ['Álvarox'], ['Zoex']]];
        yield 'an alias in quotes' => ["SELECT CONCAT(name, 'x') AS `k` FROM p ORDER BY k", [['albax'], ['Álvarox'], ['Zoex']]];
        yield 'an alias after a small as' => ["SELECT CONCAT(name, 'x') as k FROM p ORDER BY k", [['albax'], ['Álvarox'], ['Zoex']]];
        yield 'an alias of two lines' => ["SELECT CONCAT(name,\n'x') AS k FROM p ORDER BY k", [['albax'], ['Álvarox'], ['Zoex']]];
        yield 'the name that an aggregate gives to its own ordered input' => ['SELECT GROUP_CONCAT(name ORDER BY name) AS name FROM p', [['alba,Álvaro,Zoe']]];
        yield 'a binary expression before a text order' => ['SELECT id, BINARY name FROM p ORDER BY name', [[3, 'alba'], [2, 'Álvaro'], [1, 'Zoe']]];
        yield 'a column after a word operator' => ['SELECT id, name REGEXP town FROM p ORDER BY town', [[3, 0], [1, 0], [2, 0]]];
        yield 'an operator in small letters before a name' => ['SELECT id, 1 or name FROM p ORDER BY name', [[3, 1], [2, 1], [1, 1]]];
        yield 'a column called like the word before an alias' => ['SELECT id AS k FROM p ORDER BY `as`', [[2], [3], [1]]];
        yield 'a table with an alias before a comma' => ['SELECT x.id FROM p AS x, z AS y WHERE x.id = y.id ORDER BY x.name', [[3], [2], [1]]];
        yield 'two tables with the name, in small letters' => ['select z.* from z join p on p.id = z.id order by name', [[3, 'dos', 1, 3], [2, 'Último', 2, 2], [1, 'uno', 3, 1]]];
        yield 'a number of one of two tables, twice' => ['SELECT p.n, p.n FROM p JOIN z ON p.id = z.id ORDER BY `N`', [[1, 1], [2, 2], [10, 10]]];
        yield 'the order of a list next to a query' => ['SELECT (SELECT y.name FROM p y WHERE y.id = 1), GROUP_CONCAT(name ORDER BY name) FROM p', [['Zoe', 'alba,Álvaro,Zoe']]];

        yield 'the last one of a group, in small letters' => ['SELECT id FROM p GROUP BY id ORDER BY max(name)', [[3], [2], [1]]];
        yield 'the last one of a group, with spaces' => ['SELECT id FROM p GROUP BY id ORDER BY MAX( name )', [[3], [2], [1]]];
        // The collation is the one of the comparison, and has to stay.
        yield 'a comparison with the last one of a group' => ["SELECT id FROM p GROUP BY id ORDER BY MAX(name) = 'alvaro' COLLATE utf8mb4_unicode_ci DESC, id", [[2], [1], [3]]];
        yield 'a comparison with a call' => ["SELECT id FROM p ORDER BY LOWER(name) = 'alvaro' COLLATE utf8mb4_unicode_ci DESC, id", [[2], [1], [3]]];
    }

    /** @param list<list<mixed>> $rows */
    #[DataProvider('answers')]
    public function testTheAnswerIsTheOneOfTheServers(string $sql, array $rows): void
    {
        self::assertSame($rows, self::town()->query($sql)->rows);
    }

    /** @return iterable<string, array{string, list<string>, list<mixed>}> */
    public static function names(): iterable
    {
        yield 'the original accented pattern' => ["SELECT name LIKE 'zóe' FROM p WHERE id = 1", ["name LIKE 'zóe'"], [1]];
        yield 'a search in small letters' => ["select max(name like 'alv%') from p", ["max(name like 'alv%')"], [1]];
        yield 'an order that starts like another one' => [
            "SELECT GROUP_CONCAT(id ORDER BY name SEPARATOR ';'), GROUP_CONCAT(id ORDER BY name, town SEPARATOR ';') FROM p",
            ["GROUP_CONCAT(id ORDER BY name SEPARATOR ';')", "GROUP_CONCAT(id ORDER BY name, town SEPARATOR ';')"],
            ['3;2;1', '3;2;1'],
        ];
        yield 'a column whose name ends like another one' => [
            "SELECT GROUP_CONCAT(nickname LIKE TRIM(name) SEPARATOR ';'), MAX(name LIKE TRIM(name)) FROM p",
            ["GROUP_CONCAT(nickname LIKE TRIM(name) SEPARATOR ';')", 'MAX(name LIKE TRIM(name))'],
            ['0;0;0', 1],
        ];
        yield 'a line that ends after the order' => [
            "SELECT POSITION('a' IN (SELECT name FROM p ORDER BY name\nLIMIT 1))",
            ["POSITION('a' IN (SELECT name FROM p ORDER BY name\nLIMIT 1))"],
            [1],
        ];
        yield 'a search in a list' => [
            "SELECT GROUP_CONCAT(name ORDER BY id SEPARATOR ';') LIKE 'zoe;alv%' FROM p",
            ["GROUP_CONCAT(name ORDER BY id SEPARATOR ';') LIKE 'zoe;alv%'"],
            [1],
        ];
    }

    /**
     * A column without an alias is called like the statement says, and not like what it becomes.
     *
     * @param list<string> $names
     * @param list<mixed>  $row
     */
    #[DataProvider('names')]
    public function testTheNameOfAColumnIsWhatTheStatementSays(string $sql, array $names, array $row): void
    {
        $result = self::town()->query($sql);

        self::assertSame([$names, [$row]], [$result->columns, $result->rows]);
    }

    /** @return iterable<string, array{string, string}> */
    public static function rewritten(): iterable
    {
        yield 'a pattern in a call is folded once, and not for each row' => ["SELECT id FROM p WHERE name LIKE lower('%ÁLV%')", "SELECT id FROM p WHERE mysql_pattern(name, 255) LIKE '%alv%'"];
        yield 'a number has no letters' => ["SELECT id FROM p WHERE id LIKE CONCAT('1', '%')", "SELECT id FROM p WHERE id LIKE mysql_fold(CONCAT('1', '%'))"];
        yield 'a number of a table that is called like a text' => ["SELECT town.id FROM town WHERE town.id LIKE CONCAT('1', '%')", "SELECT town.id FROM town WHERE town.id LIKE mysql_fold(CONCAT('1', '%'))"];
        // Only before PHP 8.4 a function gets a number in 32 bits, and what a function gives is a text in every PHP.
        yield 'a text with the name of a number' => ["SELECT id FROM p WHERE note LIKE 'Á%'", 'SELECT id FROM p WHERE mysql_pattern(' . (PHP_VERSION_ID < 80400 ? 'CAST(note AS CHAR)' : 'note') . ", 255) LIKE 'a%'"];
        yield 'a call with the name of a number' => ["SELECT id FROM p WHERE LOWER(note) LIKE 'Á%'", "SELECT id FROM p WHERE mysql_fold(LOWER(note)) LIKE 'a%'"];
        // What is selected needs a pass of Expressions, to keep its name, and that one also gives the order a collation.
        yield 'a search and an order that are not selected' => ["SELECT id FROM p WHERE name LIKE 'Á%' ORDER BY name", "SELECT id FROM p WHERE mysql_pattern(name, 255) LIKE 'a%' ORDER BY mysql_fold(name, 255)"];
        yield 'an order alone' => ['SELECT id FROM p ORDER BY name', 'SELECT id FROM p ORDER BY mysql_fold(name, 255)'];
        yield 'a search in another line' => ["SELECT id\nFROM p\nWHERE name LIKE 'Á%' ORDER BY name", "SELECT id\nFROM p\nWHERE mysql_pattern(name, 255) LIKE 'a%' ORDER BY mysql_fold(name, 255)"];
        yield 'a search after a query with a group' => ["SELECT id FROM p WHERE EXISTS (SELECT (1)) AND name LIKE 'Á%' ORDER BY name", "SELECT id FROM p WHERE EXISTS (SELECT (1)) AND mysql_pattern(name, 255) LIKE 'a%' ORDER BY mysql_fold(name, 255)"];
        yield 'a number of one of two tables' => ['SELECT p.n FROM p JOIN z ON p.id = z.id ORDER BY n', 'SELECT p.n FROM p JOIN z ON p.id = z.id ORDER BY n'];
    }

    /** The rows are the same either way: this is what each one costs. */
    #[DataProvider('rewritten')]
    public function testNothingIsDoneInVain(string $sql, string $expected): void
    {
        $schema = new Schema(self::town()->pdo(), static fn (string $table): array => []);

        self::assertSame($expected, Rewriter::rewrite($sql, SqlScanner::scan($sql), $schema));
    }
}
