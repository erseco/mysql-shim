<?php

declare(strict_types=1);

namespace MysqlShim\Tests;

use MysqlShim\Engine;
use MysqlShim\Schema;
use PHPUnit\Framework\TestCase;

final class SchemaTest extends TestCase
{
    public function testStorageComesFromSqliteAndIsRemembered(): void
    {
        $pdo = mysql_shim_test_pdo();
        $pdo->exec('CREATE TABLE "od""d" (Id INTEGER, Name TEXT)');
        $schema = new Schema($pdo, static fn (string $table): array => throw new \LogicException('Not needed.'));

        self::assertSame('INTEGER', $schema->storage('od"d', 'id'));
        self::assertSame('TEXT', $schema->storage('od"d', 'NAME'));
        self::assertNull($schema->storage('od"d', 'nope'));
        self::assertNull($schema->storage('nope', 'id'));

        $pdo->exec('ALTER TABLE "od""d" ADD COLUMN nope REAL');
        self::assertNull($schema->storage('od"d', 'nope'));
        $schema->forget();
        self::assertSame('REAL', $schema->storage('od"d', 'nope'));
    }

    public function testColumnsAreDescribedOnceInTheirOrder(): void
    {
        $asked = [];
        $schema = new Schema(mysql_shim_test_pdo(), static function (string $table) use (&$asked): array {
            $asked[] = $table;

            return $table === 't' ? [['Id', 'BIGINT', '0', 'AUTO_INCREMENT'], ['price', 'decimal', '5', null], ['note', 'text', null, '']] : [];
        });

        $expected = [
            'id' => ['type' => 'bigint', 'scale' => 0, 'extra' => 'auto_increment'],
            'price' => ['type' => 'decimal', 'scale' => 5, 'extra' => ''],
            'note' => ['type' => 'text', 'scale' => null, 'extra' => ''],
        ];
        self::assertSame($expected, $schema->columns('t'));
        self::assertSame($expected, $schema->columns('t'));
        self::assertSame([], $schema->columns('u'));
        self::assertSame([], $schema->columns('u'));
        self::assertSame(['t', 'u'], $asked);

        $schema->forget();
        $schema->columns('t');
        self::assertSame(['t', 'u', 't'], $asked);
    }

    public function testWhichColumnsAreBinary(): void
    {
        $engine = Engine::open(':memory:', ['translator' => MYSQL_SHIM_TRANSLATOR]);
        $engine->query('CREATE TABLE t (id INT, a VARCHAR(9), b VARCHAR(9) COLLATE utf8mb4_bin NOT NULL, `C c` TEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin)');
        $engine->query('CREATE TABLE u (id INT, a VARCHAR(9), b VARCHAR(9) COLLATE utf8mb4_general_ci) COLLATE utf8mb4_bin');
        $schema = new Schema($engine->pdo(), static fn () => null);

        self::assertSame([false, false, true, true], array_map(static fn (string $column): bool => $schema->isBinary('t', $column), ['id', 'a', 'B', 'c c']));
        self::assertSame([false, true, false], array_map(static fn (string $column): bool => $schema->isBinary('U', $column), ['id', 'a', 'b']));
        self::assertFalse($schema->isBinary('nope', 'a'));

        // The table that hides it.
        $engine->query('CREATE TEMPORARY TABLE t (a VARCHAR(9) COLLATE utf8mb4_bin, b VARCHAR(9))');
        self::assertTrue($schema->isBinary('t', 'b'));
        $schema->forget();
        self::assertFalse($schema->isBinary('t', 'b'));
        self::assertTrue($schema->isBinary('t', 'a'));
    }

    public function testTheTypeOfAColumnIsReadWithoutTheTranslator(): void
    {
        $engine = Engine::open(':memory:', ['translator' => MYSQL_SHIM_TRANSLATOR]);
        $engine->query('CREATE TABLE T (Id INT, Day DATE)');
        $schema = new Schema($engine->pdo(), static fn (string $table): array => throw new \LogicException('Not needed.'));
        self::assertSame(['date', 'int', null, null], [$schema->type('t', 'DAY'), $schema->type('T', 'id'), $schema->type('t', 'nope'), $schema->type('nope', 'id')]);

        // The table that hides it.
        $engine->query('CREATE TEMPORARY TABLE t (day VARCHAR(9))');
        self::assertSame('date', $schema->type('t', 'day'));
        $schema->forget();
        self::assertSame(['varchar', null], [$schema->type('t', 'day'), $schema->type('t', 'id')]);
    }

    public function testTheNamesOfTheDates(): void
    {
        $schema = new Schema(mysql_shim_test_pdo(), static fn (string $table): array => throw new \LogicException('Not needed.'));
        $schema->about('SELECT id FROM t');
        self::assertTrue($schema->has('date', ['id']), 'The translator has not made its tables: it is not known.');

        $engine = Engine::open(':memory:', ['translator' => MYSQL_SHIM_TRANSLATOR]);
        $engine->query('CREATE TABLE t (id INT, Day DATE, made DATETIME, ts TIMESTAMP NULL, at TIME, y YEAR, name TEXT)');
        $schema = new Schema($engine->pdo(), static fn (string $table): array => throw new \LogicException('Not needed.'));
        $dates = static fn (): array => array_values(array_filter(['id', 'day', 'made', 'ts', 'at', 'y', 'name', 'other'], static fn (string $name): bool => $schema->has('date', ['x', $name])));
        $schema->about('SELECT * FROM t, u');
        self::assertSame(['day', 'made', 'ts', 'at'], $dates());
        self::assertFalse($schema->has('date', []));

        $engine->query('CREATE TEMPORARY TABLE u (other DATE)');
        self::assertSame(['day', 'made', 'ts', 'at'], $dates());
        $schema->forget();
        self::assertSame(['day', 'made', 'ts', 'at', 'other'], $dates());
        $schema->about('SELECT * FROM U');
        self::assertSame(['other'], $dates());
    }

    /** The kinds of the column "c" that a statement may read. */
    public function testOnlyTheTablesOfTheStatementCount(): void
    {
        $engine = Engine::open(':memory:', ['translator' => MYSQL_SHIM_TRANSLATOR]);
        foreach (['Whole' => 'INT', 'dbl' => 'DOUBLE', '2024' => 'DATE', 'a``b' => 'VARCHAR(9) COLLATE utf8mb4_bin', 'bytes_1' => 'BLOB', 'one two' => 'TEXT'] as $table => $type) {
            $engine->query("CREATE TABLE `$table` (id INT, c $type)");
        }
        $schema = new Schema($engine->pdo(), static fn (string $table): array => throw new \LogicException('Not needed.'));
        foreach ([
            'SELECT c FROM whole' => ['number'],
            'UPDATE main.WHOLE SET c = 5' => ['number'],
            'SELECT c FROM (SELECT * FROM dbl) q' => ['number', 'double'],
            'SELECT c FROM `2024`' => ['date'],
            'SELECT c FROM `a``b`' => ['text', 'binary'],
            'SELECT c FROM bytes_1' => ['bytes'],
            'SELECT c FROM `one two`' => ['text'],
            'SELECT 1 FROM Whole, `one two` WHERE id IN (SELECT id FROM `2024`)' => ['date', 'text', 'number'],
            'SELECT c FROM one JOIN two JOIN wholes' => [],
        ] as $statement => $kinds) {
            $schema->about($statement);
            self::assertSame($kinds, array_values(array_filter(['date', 'text', 'binary', 'number', 'bytes', 'double'], static fn (string $kind): bool => $schema->has($kind, ['c']))), $statement);
        }
    }

    /** A request asks about the same tables again and again. */
    public function testATableIsReadOnce(): void
    {
        $engine = Engine::open(':memory:', ['translator' => MYSQL_SHIM_TRANSLATOR]);
        $engine->query('CREATE TABLE a (c DATE)');
        $engine->query('CREATE TABLE b (c DATE)');
        $schema = new Schema($engine->pdo(), static fn (string $table): array => throw new \LogicException('Not needed.'));
        $schema->about('SELECT c FROM a');
        self::assertTrue($schema->has('date', ['c']));
        $engine->pdo()->exec("UPDATE _wp_sqlite_mysql_information_schema_columns SET data_type = 'int'");

        $schema->about('SELECT c FROM b');
        self::assertFalse($schema->has('date', ['c']));
        $schema->about('SELECT b.c FROM a JOIN b');
        self::assertTrue($schema->has('date', ['c']));
        self::assertTrue($schema->has('number', ['c']));
        $schema->forget();
        self::assertFalse($schema->has('date', ['c']));
    }

    public function testWhatAnotherConnectionChanges(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'shim');
        [$here, $there] = [Engine::open($path, ['translator' => MYSQL_SHIM_TRANSLATOR]), Engine::open($path, ['translator' => MYSQL_SHIM_TRANSLATOR])];
        try {
            $here->query('CREATE TABLE one (id INT, fresh INT, n INT)');
            self::assertSame([], $here->query('SELECT id FROM one WHERE fresh = n')->rows);
            $there->query('CREATE TABLE two (id INT, fresh DATE, n INT)');
            $there->query("INSERT INTO two VALUES (1, '2024-01-05', 20240105)");
            self::assertEquals([[1]], $here->query('SELECT id FROM two WHERE fresh = n')->rows);
            self::assertSame([], $here->query('SELECT id FROM two WHERE fresh < 3000')->rows);
            $there->query('DROP TABLE two');
            $there->query('CREATE TABLE two (id INT, fresh VARCHAR(20), n INT)');
            $there->query("INSERT INTO two VALUES (1, '2024-01-05', 20240105)");
            self::assertEquals([[1]], $here->query('SELECT id FROM two WHERE fresh < 3000')->rows);
        } finally {
            unset($here, $there);
            array_map(unlink(...), glob($path . '*') ?: []);
        }
    }

    public function testTheColumnsOfATemporaryTable(): void
    {
        $engine = Engine::open(':memory:', ['translator' => MYSQL_SHIM_TRANSLATOR]);
        $engine->query('CREATE TABLE t (id INT)');
        $engine->query('CREATE TEMPORARY TABLE T (Id INT AUTO_INCREMENT PRIMARY KEY, price DECIMAL(8,3), day DATE)');
        $schema = new Schema($engine->pdo(), static fn (string $table): array => throw new \LogicException('Not needed.'));

        self::assertSame([
            'id' => ['type' => 'int', 'scale' => 0, 'extra' => 'auto_increment'],
            'price' => ['type' => 'decimal', 'scale' => 3, 'extra' => ''],
            'day' => ['type' => 'date', 'scale' => null, 'extra' => ''],
        ], $schema->columns('t'));
        self::assertSame(['id' => 'INTEGER', 'price' => 'REAL', 'day' => 'TEXT'], $schema->stored('t'));

        // One that the translator did not make.
        $engine->pdo()->exec('CREATE TEMPORARY TABLE own (id INTEGER)');
        self::assertSame([[], null], [$schema->columns('own'), $schema->type('own', 'id')]);
    }

    public function testTheTypeOfAColumnBeforeTheTranslatorHasItsTables(): void
    {
        $schema = new Schema(mysql_shim_test_pdo(), static fn (string $table): array => [['Day', 'DATE', null, null]]);
        self::assertSame('date', $schema->type('t', 'day'));
    }
}
