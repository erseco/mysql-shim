<?php

declare(strict_types=1);

namespace MysqlShim\Tests;

use MysqlShim\Accents;
use MysqlShim\Engine;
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
        foreach ([null, 5, 1.5] as $value) {
            self::assertSame($value, Accents::fold($value));
        }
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

    /** It used to turn this off for a name that any table of the database has with a binary collation. */
    public function testATableThatIsNotInTheStatementDoesNotCount(): void
    {
        $engine = self::engine();
        $engine->query('CREATE TABLE other (id INT, name VARCHAR(20) COLLATE utf8mb4_bin)');

        self::assertSame([[3], [2], [1]], $engine->query('SELECT id FROM p ORDER BY name')->rows);
        self::assertSame([[2]], $engine->query("SELECT id FROM p WHERE name LIKE 'alv%'")->rows);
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
        self::assertSame([1, 2, 3], array_column(self::engine()->query("SELECT CONCAT(id, 'x') AS k, id, name AS k FROM p ORDER BY k")->rows, 1));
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
}
