<?php

declare(strict_types=1);

namespace MysqlSqliteBridge\Tests;

use MysqlSqliteBridge\Engine;
use MysqlSqliteBridge\Schema;
use MysqlSqliteBridge\SqlScanner;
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

    public function testWhetherATableHasAFullTextIndexOnSomeColumns(): void
    {
        $describe = static fn (string $table): array => throw new \LogicException('Not needed.');
        // Before the translator has made its tables, no table has an index.
        self::assertFalse((new Schema(mysql_shim_test_pdo(), $describe))->isIndexed('a', ['title']));

        $engine = Engine::open(':memory:', ['translator' => MYSQL_SHIM_TRANSLATOR]);
        $engine->query('CREATE TABLE a (id INT PRIMARY KEY, Title VARCHAR(50), body TEXT, note TEXT, FULLTEXT KEY a_ft (Title, body), FULLTEXT KEY a_note (note), FULLTEXT KEY a_more (note), KEY a_title (Title))');
        $engine->query('CREATE TABLE b (id INT PRIMARY KEY, body TEXT, title VARCHAR(50), FULLTEXT KEY b_ft (body, title))');
        $schema = new Schema($engine->pdo(), $describe);
        // Whatever the order of the columns, in the index and in the question, and the case of the table.
        self::assertTrue($schema->isIndexed('a', ['title', 'body']));
        self::assertTrue($schema->isIndexed('A', ['body', 'title']));
        self::assertTrue($schema->isIndexed('b', ['title', 'body']));
        // Each table has its own indexes, and two of them may have the same columns.
        self::assertTrue($schema->isIndexed('a', ['note']));
        self::assertFalse($schema->isIndexed('b', ['note']));
        self::assertFalse($schema->isIndexed('c', ['note']));
        // An index of another kind is not one, nor one with more columns or with fewer.
        self::assertFalse($schema->isIndexed('a', ['title']));
        self::assertFalse($schema->isIndexed('a', ['body']));
        self::assertFalse($schema->isIndexed('a', ['body', 'note', 'title']));

        $engine->query('CREATE FULLTEXT INDEX b_body ON b (body)');
        self::assertFalse($schema->isIndexed('b', ['body']));
        $schema->forget();
        self::assertTrue($schema->isIndexed('b', ['body']));
        self::assertTrue($schema->isIndexed('b', ['body', 'title']));

        // A temporary table hides the one with its name, with the indexes that it has itself.
        $engine->query('CREATE TEMPORARY TABLE b (id INT PRIMARY KEY, body TEXT, note TEXT, FULLTEXT KEY t_note (note)) ENGINE=MyISAM');
        $schema->forget();
        self::assertFalse($schema->isIndexed('b', ['body']));
        self::assertTrue($schema->isIndexed('b', ['note']));
        self::assertTrue($schema->isIndexed('a', ['note']));
        $engine->query('DROP TEMPORARY TABLE b');
        $schema->forget();
        self::assertTrue($schema->isIndexed('b', ['body']));
        self::assertFalse($schema->isIndexed('b', ['note']));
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
        $engine->query("CREATE TABLE v (id INT, raw VARBINARY(9), note VARCHAR(9) COMMENT 'no BLOB', body BLOB NOT NULL, place POINT)");
        $schema = new Schema($engine->pdo(), static fn () => null);

        self::assertSame([false, false, true, true], array_map(static fn (string $column): bool => $schema->isBinary('t', $column), ['id', 'a', 'B', 'c c']));
        self::assertSame([false, true, false], array_map(static fn (string $column): bool => $schema->isBinary('U', $column), ['id', 'a', 'b']));
        self::assertSame([false, true, false, true, true], array_map(static fn (string $column): bool => $schema->isBinary('v', $column), ['id', 'raw', 'note', 'body', 'place']));
        self::assertFalse($schema->isBinary('nope', 'a'));
        self::assertSame('NOCASE', $schema->comparison('t', 'A'));
        self::assertSame('BINARY', $schema->comparison('v', 'body'));
        self::assertNull($schema->comparison('t', 'id'));

        // The table that hides it.
        $engine->query('CREATE TEMPORARY TABLE t (a VARCHAR(9) COLLATE utf8mb4_bin, b VARCHAR(9))');
        self::assertTrue($schema->isBinary('t', 'b'));
        $schema->forget();
        self::assertFalse($schema->isBinary('t', 'b'));
        self::assertTrue($schema->isBinary('t', 'a'));
    }

    public function testOrderedDescriptionsFallBackBeforeTheTranslatorHasCreatedItsTables(): void
    {
        $scan = SqlScanner::scan("SELECT column_name FROM information_schema.columns WHERE table_name='t' AND table_schema='books' ORDER BY ordinal_position");
        $pdo = mysql_shim_test_pdo();
        $describe = static fn (): array => [];
        self::assertNull((new Schema($pdo, $describe))->description($scan));
        $schema = new Schema($pdo, $describe, null, static fn (): string => 'books');
        self::assertNull($schema->description($scan));
        self::assertNull($schema->description(SqlScanner::scan($scan->skeleton)));
    }

    public function testTheTypeOfAColumnIsReadWithoutTheTranslator(): void
    {
        $engine = Engine::open(':memory:', ['translator' => MYSQL_SHIM_TRANSLATOR]);
        $engine->query('CREATE TABLE T (Id INT AUTO_INCREMENT PRIMARY KEY, Day DATE, Price DECIMAL(8,3))');
        $schema = new Schema($engine->pdo(), static fn (string $table): array => throw new \LogicException('Not needed.'));
        self::assertSame([
            'id' => ['type' => 'int', 'scale' => 0, 'extra' => 'auto_increment'],
            'day' => ['type' => 'date', 'scale' => null, 'extra' => ''],
            'price' => ['type' => 'decimal', 'scale' => 3, 'extra' => ''],
        ], $schema->columns('t'));
        self::assertSame(3, $schema->scale('t', 'PRICE'));
        self::assertNull($schema->scale('t', 'missing'));
        self::assertSame(['date', 'int', null, null], [$schema->type('t', 'DAY'), $schema->type('T', 'id'), $schema->type('t', 'nope'), $schema->type('nope', 'id')]);

        // The table that hides it.
        $engine->query('CREATE TEMPORARY TABLE t (day VARCHAR(9))');
        self::assertSame('date', $schema->type('t', 'day'));
        $schema->forget();
        self::assertSame(['varchar', null], [$schema->type('t', 'day'), $schema->type('t', 'id')]);
    }

    public function testNumericScalesUseTheSameSavedDefinitionsAsWrites(): void
    {
        $engine = Engine::open(':memory:', ['translator' => MYSQL_SHIM_TRANSLATOR]);
        $engine->query('CREATE TABLE n (a TINYINT, b SMALLINT, c MEDIUMINT, d INT, e BIGINT, f FLOAT, g DOUBLE, h DOUBLE(9,3), i DATETIME(6), j VARCHAR(9))');
        $schema = new Schema($engine->pdo(), static fn (): array => throw new \LogicException('Not needed.'));
        self::assertSame([0, 0, 0, 0, 0, -1, -1, -2, null, null], array_map(static fn (string $name): ?int => $schema->scale('n', $name), range('a', 'j')));
        self::assertSame(6, $schema->datePrecision('n', 'I'));
        self::assertSame(0, $schema->datePrecision('n', 'missing'));
    }

    public function testTheListOfAnEnum(): void
    {
        $engine = Engine::open(':memory:', ['translator' => MYSQL_SHIM_TRANSLATOR]);
        $engine->query('CREATE TABLE plain (id INT)');
        $schema = new Schema($engine->pdo(), static fn (string $table): array => throw new \LogicException('Not needed.'));
        self::assertTrue($schema->hasLists(), 'It is not known yet.');
        self::assertFalse($schema->has('list', ['id']));
        self::assertFalse($schema->hasLists());

        $engine->query("CREATE TABLE T (id INT, Kind ENUM('it''s','a,b','') NOT NULL, bits SET('x','y'), name VARCHAR(9))");
        $schema->forget();
        self::assertSame(["enum('it''s','a,b','')", "set('x','y')", null, null], [$schema->list('T', 'kind'), $schema->list('t', 'BITS'), $schema->list('t', 'name'), $schema->list('t', 'nope')]);
        self::assertSame([true, true, false], [$schema->has('list', ['kind']), $schema->has('list', ['bits', 'x']), $schema->has('list', ['id', 'name'])]);
        self::assertTrue($schema->has('collated', ['name']));
        self::assertFalse($schema->has('collated', ['id', 'kind', 'bits']));
        self::assertTrue($schema->hasLists());

        // The table that hides it.
        $engine->query("CREATE TEMPORARY TABLE t (kind ENUM('other'))");
        self::assertSame("set('x','y')", $schema->list('t', 'BITS'));
        $schema->forget();
        self::assertSame(["enum('other')", null], [$schema->list('t', 'kind'), $schema->list('t', 'bits')]);
    }

    public function testTheNamesOfTheDates(): void
    {
        $schema = new Schema(mysql_shim_test_pdo(), static fn (string $table): array => throw new \LogicException('Not needed.'));
        self::assertTrue($schema->has('date', ['id']), 'The translator has not made its tables: it is not known.');

        $engine = Engine::open(':memory:', ['translator' => MYSQL_SHIM_TRANSLATOR]);
        $engine->query('CREATE TABLE t (id INT, Day DATE, made DATETIME, ts TIMESTAMP NULL, at TIME, y YEAR, name TEXT)');
        $schema = new Schema($engine->pdo(), static fn (string $table): array => throw new \LogicException('Not needed.'));
        $dates = static fn (): array => array_values(array_filter(['id', 'day', 'made', 'ts', 'at', 'y', 'name', 'other'], static fn (string $name): bool => $schema->has('date', ['x', $name])));
        self::assertSame(['day', 'made', 'ts', 'at'], $dates());
        self::assertFalse($schema->has('date', []));

        $engine->query('CREATE TEMPORARY TABLE u (other DATE)');
        self::assertSame(['day', 'made', 'ts', 'at'], $dates());
        $schema->forget();
        self::assertSame(['day', 'made', 'ts', 'at', 'other'], $dates());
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

    public function testTheColumnsThatAreADecimalAndTheTablesThatHaveOne(): void
    {
        $engine = Engine::open(':memory:', ['translator' => MYSQL_SHIM_TRANSLATOR]);
        $engine->query('CREATE TABLE Sold (id INT, Price DECIMAL(10,2), whole DECIMAL(9,0), d DOUBLE(8,2), n INT)');
        $engine->query('CREATE TABLE u (id INT, price INT, other VARCHAR(9))');
        $engine->query('CREATE TEMPORARY TABLE v (rate DECIMAL(8,3))');
        $schema = new Schema($engine->pdo(), static fn (string $table): array => []);

        self::assertTrue($schema->has('decimal', ['price']));
        self::assertTrue($schema->has('decimal', ['rate']));
        self::assertTrue($schema->has('priced', ['u', 'sold']));
        self::assertTrue($schema->has('priced', ['v']));
        // The name of a column of it is not the name of a table, and a table with that column as a number has none.
        self::assertFalse($schema->has('priced', ['u', 'price', 'whole', 'id', 'nope']));
        self::assertTrue($schema->has('decimal', ['id', 'whole']));
        self::assertFalse($schema->has('decimal', ['id', 'd', 'n', 'other']));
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

    public function testOnlyDescriptionsHaveAReusableAnswer(): void
    {
        self::assertTrue(Schema::describes('select column_name from INFORMATION_SCHEMA.columns'));
        self::assertFalse(Schema::describes('select column_name, @@autocommit from information_schema.columns'));
        self::assertFalse(Schema::describes('SELECT column_name FROM columns'));
        self::assertFalse(Schema::describes('SELECT * FROM information_schema.tables'));
    }

    public function testTheTypeOfAColumnBeforeTheTranslatorHasItsTables(): void
    {
        $schema = new Schema(mysql_shim_test_pdo(), static fn (string $table): array => [['Day', 'DATE', null, null]]);
        self::assertSame('date', $schema->type('t', 'day'));
    }
}
