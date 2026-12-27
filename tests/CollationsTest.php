<?php

declare(strict_types=1);

namespace MysqlShim\Tests;

use MysqlShim\Collations;
use MysqlShim\Engine;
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

    /** The name is not in the statement that needs it, or it is a string. */
    public function testWhereverTheNameIs(): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'shim');
        try {
            $engine = Engine::open($file, ['translator' => MYSQL_SHIM_TRANSLATOR]);
            $engine->query("CREATE TABLE t (id INT AUTO_INCREMENT PRIMARY KEY, code VARCHAR(9), CHECK (code COLLATE utf8mb4_bin <> 'x'))");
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
        $this->expectException(\MysqlShim\QueryException::class);

        Engine::open(':memory:', ['translator' => MYSQL_SHIM_TRANSLATOR])->query("SELECT 'a' = 'A' COLLATE klingon_ci");
    }
}
