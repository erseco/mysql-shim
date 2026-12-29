<?php

declare(strict_types=1);

namespace MysqlSqliteBridge\Tests;

use MysqlSqliteBridge\Collations;
use MysqlSqliteBridge\Engine;
use MysqlSqliteBridge\QueryException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CollationsTest extends TestCase
{
    /** What the servers answer is in the script "collations by their name" of reference/scripts.php. */
    #[DataProvider('orders')]
    public function testOrders(string $name, string $expected): void
    {
        $engine = Engine::open(':memory:', ['translator' => MYSQL_SHIM_TRANSLATOR]);
        $engine->query('CREATE TABLE t (id INT PRIMARY KEY, name VARCHAR(20))');
        $engine->query("INSERT INTO t VALUES (1, 'oca'), (2, 'ñu'), (3, 'Nz'), (4, 'nz'), (5, 'llano'), (6, 'luz'), (7, 'año'), (8, 'ano'), (9, 'Ano'), (10, 'cz'), (11, 'ch')");

        self::assertSame($expected, implode(' ', array_column($engine->query("SELECT name FROM t ORDER BY name COLLATE $name, id")->rows, 0)));
    }

    /** An error may have a text of the user inside. It was tried again without end. */
    public function testATextThatLooksLikeTheError(): void
    {
        $engine = Engine::open(':memory:', ['translator' => MYSQL_SHIM_TRANSLATOR]);
        $engine->query('CREATE TABLE t (d DATE)');
        foreach (["SELECT 'a' = 'A' COLLATE utf8mb4_nonsense", "SELECT 'a' = 'A' COLLATE utf8mb4_nonsense_ci", "SELECT 'a' = 'A' COLLATE utf8mb4_general_cs", "SELECT 'a' = 'A' COLLATE utf8mb4_ci", "SELECT 'a' = 'A' COLLATE utf8mb4_bi", "SELECT 'a' = 'á' COLLATE utf8mb4_unicode_c", "INSERT INTO t (d) VALUES ('no such collation sequence: utf8_x')", 'SELECT d FROM t ORDER BY `no such collation sequence: utf8_x`', "SELECT 'a' = 'A' COLLATE utf8mb4_uca1400_ai_cs"] as $sql) {
            try {
                $engine->query($sql);
                self::fail($sql);
            } catch (QueryException $e) {
                self::assertNotSame(0, $e->errno);
            }
        }
    }

    /** The copy of a child needs a collation that this connection has not seen, when its parent has its new name. */
    #[DataProvider('renames')]
    public function testTheParentOfATableWithACollationIsRenamed(string $rename): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'shim');
        try {
            $engine = Engine::open($file, ['translator' => MYSQL_SHIM_TRANSLATOR]);
            $engine->query('CREATE TABLE a (id INT PRIMARY KEY)');
            $engine->query("CREATE TABLE k (a_id INT, code VARCHAR(9), CONSTRAINT f FOREIGN KEY (a_id) REFERENCES a (id), CHECK (code COLLATE utf8mb4_0900_bin <> 'x'))");
            $engine->query('INSERT INTO a VALUES (1)');
            $engine->query("INSERT INTO k VALUES (1, 'y')");
            unset($engine);
            $engine = Engine::open($file, ['translator' => MYSQL_SHIM_TRANSLATOR]);
            $engine->query($rename);
            self::assertSame([[1, 'y']], $engine->query('SELECT b.id, k.code FROM b JOIN k ON k.a_id = b.id')->rows);
        } finally {
            unset($engine);
            unlink($file);
        }
    }

    /** @return iterable<array{string}> */
    public static function renames(): iterable
    {
        yield ['RENAME TABLE a TO b'];
        yield ['ALTER TABLE a RENAME TO b'];
    }

    public function testTheCommonOnesAreThereFromTheStart(): void
    {
        $engine = Engine::open(':memory:', ['translator' => MYSQL_SHIM_TRANSLATOR]);

        self::assertSame([0, 1], $engine->pdo()->query("SELECT 'a' = 'A' COLLATE utf8mb4_bin, 'á' = 'A' COLLATE utf8mb4_unicode_ci")->fetch(\PDO::FETCH_NUM));
        // Any other one is learned without the translator.
        $before = $engine->stats();
        self::assertSame([[1]], $engine->query("SELECT 'á' = 'A' COLLATE utf8mb4_spanish_ci")->rows);
        self::assertSame(['direct' => $before['direct'] + 1] + $before, $engine->stats());
    }

    /** The error is in the answer, and nothing is thrown. */
    #[DataProvider('careOfTables')]
    public function testTheCareOfATableWithACollation(string $verb): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'shim');
        try {
            $engine = Engine::open($file, ['translator' => MYSQL_SHIM_TRANSLATOR]);
            $engine->query("CREATE TABLE k (code VARCHAR(9), CHECK (code COLLATE utf8mb4_0900_as_cs <> 'x'))");
            $engine->query("INSERT INTO k VALUES ('y')");
            unset($engine);
            $engine = Engine::open($file, ['translator' => MYSQL_SHIM_TRANSLATOR]);
            self::assertSame([['status', 'OK']], array_map(static fn (array $row): array => array_slice($row, 2), $engine->query($verb . ' TABLE k')->rows));
        } finally {
            unset($engine);
            unlink($file);
        }
    }

    /** @return iterable<array{string}> */
    public static function careOfTables(): iterable
    {
        yield ['CHECK'];
        yield ['OPTIMIZE'];
        yield ['REPAIR'];
    }

    public function testTheNameOfACollationInCapitals(): void
    {
        $engine = Engine::open(':memory:', ['translator' => MYSQL_SHIM_TRANSLATOR]);
        self::assertSame([[1, 0, 1, 0]], $engine->query("SELECT 'á' = 'A' COLLATE UTF8MB4_SPANISH_CI, 'ñ' = 'n' COLLATE UTF8MB4_SPANISH_CI, 'Ñ' = 'ñ' COLLATE utf8mb4_0900_as_ci, 'Ñ' = 'ñ' COLLATE utf8mb4_0900_as_cs")->rows);
        $engine->query('CREATE TABLE t (name VARCHAR(9))');
        $engine->query("INSERT INTO t VALUES ('nz'), ('ñu'), ('na'), ('Ná')");
        self::assertSame([['ñu'], ['nz'], ['na'], ['Ná']], $engine->query('SELECT name FROM t ORDER BY name collate UTF8MB4_SPANISH_CI DESC, name COLLATE utf8mb4_0900_as_ci')->rows);
    }

    /** More texts than a collation remembers, and some that are too long. */
    public function testManyTexts(): void
    {
        $engine = Engine::open(':memory:', ['translator' => MYSQL_SHIM_TRANSLATOR]);
        $engine->query('CREATE TABLE t (n INT, name TEXT)');
        $engine->query("INSERT INTO t WITH RECURSIVE s AS (SELECT 1 AS n UNION ALL SELECT n + 1 FROM s WHERE n < 10500) SELECT n, CONCAT('ñ', LPAD(n, 5, '0'), IF(n % 100 = 0, REPEAT('á', 200), '')) FROM s");
        self::assertSame(range(1, 10500), array_column($engine->query('SELECT n FROM t ORDER BY name COLLATE utf8mb4_spanish_ci')->rows, 0));
    }

    /** The names of latin1 are not valid for a text in utf8mb4 on a server: MySQL says this of a text in latin1. */
    public function testLatin1(): void
    {
        self::assertSame(
            [[0, 0, 1, 0, 1]],
            Engine::open(':memory:', ['translator' => MYSQL_SHIM_TRANSLATOR])->query("SELECT 'a' = 'á' COLLATE latin1_general_ci, 'a' = 'ä' COLLATE latin1_swedish_ci, 'a' = 'á' COLLATE latin1_swedish_ci, 'a' = 'A' COLLATE utf8mb4_ja_0900_as_cs_ks, 'a' = 'A' COLLATE latin1_general_ci")->rows,
        );
    }

    /** The name is not in the statement that needs it, or it is a string. */
    public function testWhereverTheNameIs(): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'shim');
        try {
            $engine = Engine::open($file, ['translator' => MYSQL_SHIM_TRANSLATOR]);
            $engine->query("CREATE TABLE t (id INT AUTO_INCREMENT PRIMARY KEY, code VARCHAR(9), CHECK (code COLLATE utf8mb4_0900_bin <> 'x'))");
            unset($engine);
            $engine = Engine::open($file, ['translator' => MYSQL_SHIM_TRANSLATOR]);
            self::assertSame([1, 1], [($result = $engine->query("INSERT INTO t (code) VALUES ('X')"))->affectedRows, $result->insertId]);
            self::assertSame([[0, 1]], $engine->query("SELECT code = 'x' COLLATE 'utf8mb4_bin', code = 'x' COLLATE \"utf8mb4_unicode_ci\" FROM t")->rows);
        } finally {
            unset($engine);
            unlink($file);
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function orders(): iterable
    {
        yield 'without accents' => ['utf8mb4_unicode_ci', 'año ano Ano ch cz llano luz ñu Nz nz oca'];
        yield 'Spanish' => ['utf8mb4_es_0900_ai_ci', 'ano Ano año ch cz llano luz Nz nz ñu oca'];
        yield 'traditional Spanish' => ['utf8mb4_spanish2_ci', 'ano Ano año cz ch luz llano Nz nz ñu oca'];
        yield 'with accents' => ['utf8mb4_0900_as_ci', 'ano Ano año ch cz llano luz ñu Nz nz oca'];
        yield 'with accents and case' => ['utf8mb4_0900_as_cs', 'ano Ano año ch cz llano luz ñu nz Nz oca'];
        yield 'with accents, and it does not say it' => ['latin1_general_ci', 'ano Ano año ch cz llano luz ñu Nz nz oca'];
        yield 'with case, and it does not say the accents' => ['latin2_czech_cs', 'ano Ano año ch cz llano luz ñu nz Nz oca'];
        yield 'bytes' => ['utf8mb4_bin', 'Ano Nz ano año ch cz llano luz nz oca ñu'];
    }

    public function testComparisonIsAThreeWayOrder(): void
    {
        self::assertSame(0, Collations::compareIgnoringCase('Éa', 'éA'));
        self::assertLessThan(0, Collations::compareIgnoringCase('a', 'B'));
        self::assertGreaterThan(0, Collations::compareIgnoringCase('C', 'b'));
    }

    public function testAnUnknownCollationIsStillAnError(): void
    {
        $this->expectException(\MysqlSqliteBridge\QueryException::class);

        Engine::open(':memory:', ['translator' => MYSQL_SHIM_TRANSLATOR])->query("SELECT 'a' = 'A' COLLATE klingon_ci");
    }
}
