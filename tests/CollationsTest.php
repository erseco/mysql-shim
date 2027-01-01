<?php

declare(strict_types=1);

namespace MysqlSqliteBridge\Tests;

use MysqlSqliteBridge\Collations;
use MysqlSqliteBridge\Engine;
use MysqlSqliteBridge\QueryException;
use MysqlSqliteBridge\SqlScanner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhp;
use PHPUnit\Framework\TestCase;

final class CollationsTest extends TestCase
{
    public function testColumnsWithoutAPreferredComparison(): void
    {
        self::assertNull(Collations::preferred('utf8mb4_general_ci', 'utf8mb4_unicode_ci'));
        self::assertNull(Collations::preferred('utf8mb4_0900_bin', 'utf8mb4_bin'));
        self::assertNull(Collations::preferred('latin1_bin', 'ascii_general_ci'));
        self::assertNull(Collations::preferred('utf8mb4_unicode_ci', 'utf16_general_ci'));
        self::assertNull(Collations::preferred('utf16_general_ci', 'utf8mb4_unicode_ci'));
    }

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

    /** The capital is on the right, and "cs" is Czech in one name and minds the case in the other. The servers say the same. */
    public function testTheCaseOfTheTextOnTheRight(): void
    {
        self::assertSame([[1, 1, 0]], Engine::open(':memory:', ['translator' => MYSQL_SHIM_TRANSLATOR])
            ->query("SELECT 'ñ' = 'Ñ' COLLATE utf8mb4_0900_as_ci, 'a' = 'Á' COLLATE utf8mb4_cs_0900_ai_ci, 'a' = 'A' COLLATE utf8mb4_cs_0900_as_cs")->rows);
    }

    public function testWhatTheNameOfACollationSays(): void
    {
        foreach ([
            'utf8mb4_unicode_ci' => [false, true],
            'UTF8MB4_GENERAL_CI' => [false, true],
            'utf8mb4_0900_as_ci' => [true, false],
            'LATIN1_GENERAL_CI' => [true, false],
            // The ñ is a letter of its own.
            'utf8mb4_spanish_ci' => [false, false],
            'utf8mb4_bin' => [false, false],
        ] as $name => $expected) {
            self::assertSame($expected, [Collations::mindsAccents($name), Collations::isFolded($name)], $name);
        }
    }

    /** An error that comes back after a collation is learned is an error, however its name is written. */
    public function testEachCollationIsLearnedOnce(): void
    {
        Collations::register($pdo = mysql_shim_test_pdo());
        $known = [];
        self::assertTrue(Collations::learn($pdo, 'no such collation sequence: UTF8MB4_DANISH_CI', $known));
        self::assertSame(['utf8mb4_danish_ci' => true], $known);
        self::assertFalse(Collations::learn($pdo, 'no such collation sequence: UTF8MB4_DANISH_CI', $known));

        // Of the names in a statement, only the ones of MySQL. What the application has for one of them stays.
        $equal = static fn (string $a, string $b): int => 0;
        method_exists($pdo, 'createCollation') ? $pdo->createCollation('utf8mb4_polish_ci', $equal) : $pdo->sqliteCreateCollation('utf8mb4_polish_ci', $equal);
        $known = [];
        Collations::learnNames($pdo, SqlScanner::scan('SELECT a COLLATE mysql_unknown_ci, b COLLATE extra_unicode_ci'), $known);
        self::assertFalse(Collations::areGiven($pdo));
        Collations::learnNames($pdo, SqlScanner::scan("SELECT a COLLATE NOCASE, a COLLATE mysql_unicode_ci, b COLLATE utf8mb4_klingon_ci, c COLLATE `utf8mb4_polish_ci`, d COLLATE 'UTF8MB4_CZECH_CI'"), $known);
        self::assertTrue(Collations::areGiven($pdo));
        self::assertSame(['utf8mb4_polish_ci' => true, 'utf8mb4_czech_ci' => true], $known);
        self::assertSame([1, 0, 1], $pdo->query("SELECT 'a' = 'b' COLLATE utf8mb4_polish_ci, 'a' = 'b' COLLATE utf8mb4_czech_ci, 'á' = 'A' COLLATE utf8mb4_czech_ci")->fetch(\PDO::FETCH_NUM));
    }

    /** One of "new PDO", whose method is another one. PHP 8.5 deprecates it. */
    #[RequiresPhp('< 8.5')]
    public function testAConnectionWithoutTheClassOfSqlite(): void
    {
        Collations::register($pdo = new \PDO('sqlite::memory:'));

        self::assertSame(1, $pdo->query("SELECT 'á' = 'A' COLLATE utf8mb4_unicode_ci")->fetchColumn());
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
        yield 'with accents, in capitals' => ['UTF8MB4_0900_AS_CI', 'ano Ano año ch cz llano luz ñu Nz nz oca'];
        yield 'with accents and case' => ['utf8mb4_0900_as_cs', 'ano Ano año ch cz llano luz ñu nz Nz oca'];
        yield 'with accents, and it does not say it' => ['latin1_general_ci', 'ano Ano año ch cz llano luz ñu Nz nz oca'];
        yield 'with case, and it does not say the accents' => ['latin2_czech_cs', 'ano Ano año ch cz llano luz ñu nz Nz oca'];
        yield 'bytes' => ['utf8mb4_bin', 'Ano Nz ano año ch cz llano luz nz oca ñu'];
    }

    public function testComparisonIsAThreeWayOrder(): void
    {
        self::assertSame(0, Collations::compareIgnoringCase('Éa', 'éA'));
        self::assertSame(0, Collations::compareIgnoringCase('éA', 'Éa'));
        self::assertLessThan(0, Collations::compareIgnoringCase('a', 'B'));
        self::assertGreaterThan(0, Collations::compareIgnoringCase('C', 'b'));
    }

    public function testAnUnknownCollationIsStillAnError(): void
    {
        $this->expectException(\MysqlSqliteBridge\QueryException::class);

        Engine::open(':memory:', ['translator' => MYSQL_SHIM_TRANSLATOR])->query("SELECT 'a' = 'A' COLLATE klingon_ci");
    }

    /**
     * The tables of src/collations/ give every code point, and the texts of the experiment, the key that the tables
     * made from WEIGHT_STRING() of MySQL 8.4 gave them: the digests are the ones of tests/unicode/digest.php, in
     * docs/experiments/unicode-comparison.md. They are the same in every PHP, so an index that one wrote is right for
     * another. This is the first test that reads the tables.
     */
    #[DataProvider('families')]
    public function testTheKeysOfATableAreTheOnesOfMySqlInEveryPhp(string $family, string $expected): void
    {
        require_once __DIR__ . '/unicode/lib.php';
        $key = Collations::keyOf($family);
        $digest = hash_init('sha256');
        for ($n = 0; $n <= 0x10FFFF; ++$n) {
            if ($n < 0xD800 || $n > 0xDFFF) {
                hash_update($digest, $key(mb_chr($n, 'UTF-8')) . "\0");
            }
        }
        foreach (Unicode\corpus() as $text) {
            hash_update($digest, $key($text) . "\0");
        }

        self::assertSame($expected, substr(hash_final($digest), 0, 16));
    }

    /** @return iterable<string, array{string, string}> */
    public static function families(): iterable
    {
        yield 'utf8mb4_unicode_ci' => ['unicode_ci', '4b6575131ee086f2'];
        yield 'utf8mb4_unicode_520_ci' => ['unicode_520_ci', '347995ffd85b16dd'];
        yield 'utf8mb4_general_ci' => ['general_ci', '411160ecec3def87'];
        yield 'utf8mb4_spanish_ci' => ['spanish_ci', 'ac61e07de23d6d16'];
        yield 'utf8mb4_0900_ai_ci' => ['0900_ai_ci', '60eeb496c2deb1b2'];
    }

    public function testGroupingKeysBelongToTheirOwnFamily(): void
    {
        $pdo = mysql_shim_test_pdo();
        Collations::register($pdo);
        $sql = "SELECT mysql_group_key(NULL, 224), mysql_group_key(7, 224), mysql_group_key('A ', 99),"
            . " mysql_group_key('A ', 255), mysql_group_key('A ', 224), mysql_group_key('ß', 224), mysql_group_key('ß', 45)";
        self::assertSame([null, 7, 'A ', 'a ', 'a', 'ss', 's'], $pdo->query($sql)->fetch(\PDO::FETCH_NUM));
    }

    public function testTheKeyOfAText(): void
    {
        $keys = static fn (string $family, string ...$texts): array => array_map(Collations::keyOf($family), $texts);

        self::assertSame(['jose', 'strasse', 'pena', 'ab', "\u{10000}", 'abc xyz'], $keys('unicode_ci', 'JOSÉ  ', 'Straße', 'Peña', "a\x01b", "\u{1F600}", 'ABC xyz'));
        self::assertSame(['strase', "a\x01b", "\u{FFFD}"], $keys('general_ci', 'Straße', "a\x01b", "\u{1F600}"));
        self::assertSame(['peÑa', 'peÑa', 'pena'], $keys('spanish_ci', 'Peña', 'PEÑA', 'Pena'));
        self::assertSame(["\u{1F600}", "\u{1F601}"], $keys('unicode_520_ci', "\u{1F600}", "\u{1F601}"));
        // It does not pad, and the key of a syllable of Hangul is its letters: the first, one in the middle, the last.
        self::assertSame(['a ', "\u{1100}\u{1161}", "\u{1100}\u{1161}\u{11A8}", "\u{1112}\u{1175}\u{11C2}"], $keys('0900_ai_ci', 'A ', "\u{AC00}", "\u{AC01}", "\u{D7A3}"));
        self::assertSame($keys('0900_ai_ci', "\u{1100}\u{1161}"), $keys('0900_ai_ci', "\u{AC00}"));
        self::assertSame(["\u{AC00}"], $keys('unicode_520_ci', "\u{AC00}"));
    }

    /** What the translator writes for a text column: see Collations::column() and Collations::mysql(). */
    public function testTheCollationOfAColumn(): void
    {
        [$release, $mysql] = [mysql_shim_test_pdo(), mysql_shim_test_pdo()];
        Collations::register($release);
        Collations::give($release);
        Collations::register($mysql, true);
        // Another one that asks does not make the first one forget.
        Collations::register($other = mysql_shim_test_pdo(), true);
        // What MySQL has for the columns of "old", which tells that the table is of the release, and of "dates".
        $declared = static fn (): array => ['id' => null, 'name' => 'utf8mb4_unicode_ci', 'code' => 'utf8mb4_bin', 'made' => null, 'old' => 'utf8mb3_unicode_ci', 'bytes' => 'utf8mb4_0900_bin'];
        $column = static fn (\PDO $pdo, string $collation, ?string $table = null, bool $temporary = false): string => Collations::column(Collations::mysql($pdo, $temporary, $table, $declared), $collation);

        foreach ([
            'utf8mb4_unicode_ci' => [' COLLATE NOCASE', ' COLLATE mysql_unicode_ci'],
            'utf8mb4_unicode_520_ci' => [' COLLATE NOCASE', ' COLLATE mysql_unicode_520_ci'],
            'utf8mb4_general_ci' => [' COLLATE NOCASE', ' COLLATE mysql_general_ci'],
            'utf8mb4_spanish_ci' => [' COLLATE NOCASE', ' COLLATE mysql_spanish_ci'],
            'utf8mb4_0900_ai_ci' => [' COLLATE NOCASE', ' COLLATE mysql_0900_ai_ci'],
            'utf8mb4_bin' => [' COLLATE BINARY', ' COLLATE RTRIM'],
            'latin1_bin' => [' COLLATE BINARY', ' COLLATE RTRIM'],
            // These do not pad, and these have no table.
            'utf8mb4_0900_bin' => [' COLLATE BINARY', ' COLLATE BINARY'],
            'utf8mb4_nopad_bin' => [' COLLATE BINARY', ' COLLATE BINARY'],
            'utf8mb4_0900_as_cs' => [' COLLATE NOCASE', ' COLLATE NOCASE'],
            'utf8mb3_unicode_ci' => [' COLLATE NOCASE', ' COLLATE NOCASE'],
            'utf8mb4_uca1400_ai_ci' => [' COLLATE NOCASE', ' COLLATE NOCASE'],
            'utf8mb4_binary_ci' => [' COLLATE NOCASE', ' COLLATE NOCASE'],
            "utf8mb4_bin\n" => [' COLLATE NOCASE', ' COLLATE NOCASE'],
            '' => [' COLLATE NOCASE', ' COLLATE NOCASE'],
        ] as $collation => $expected) {
            self::assertSame($expected, [$column($release, (string) $collation), $column($mysql, (string) $collation)], (string) $collation);
        }

        // A table that exists stays as it is, whoever writes it again.
        foreach ([$release, $mysql] as $pdo) {
            $pdo->exec("CREATE TABLE old (\n  `id` INTEGER,\n  `name` TEXT COLLATE NOCASE NOT NULL,\n  `code` TEXT COLLATE BINARY\n) STRICT");
            $pdo->exec("CREATE TABLE \"Mine\" (\n  `l` TEXT COLLATE NOCASE,\n  \"Code\" TEXT COLLATE RTRIM\n) STRICT");
            $pdo->exec("CREATE TABLE quoted (\n  `a``B` TEXT COLLATE mysql_general_ci,\n  \"c\"\"\" TEXT COLLATE NOCASE,\n  `d\"\"e` TEXT COLLATE BINARY,\n  `f` INTEGER, `g` TEXT COLLATE RTRIM\n) STRICT");
            $pdo->exec("CREATE TABLE numbers (\n  `id` INTEGER,\n  `note` TEXT\n) STRICT");
            $pdo->exec("CREATE TEMPORARY TABLE old (\n  `name` TEXT COLLATE mysql_general_ci\n) STRICT");
            self::assertSame([' COLLATE NOCASE', ' COLLATE BINARY'], [$column($pdo, 'utf8mb4_unicode_ci', 'OLD'), $column($pdo, 'utf8mb4_bin', 'old')]);
            self::assertSame([' COLLATE mysql_unicode_ci', ' COLLATE RTRIM'], [$column($pdo, 'utf8mb4_unicode_ci', 'mine'), $column($pdo, 'utf8mb4_bin', 'Mine')]);
            self::assertSame(' COLLATE mysql_unicode_ci', $column($pdo, 'utf8mb4_unicode_ci', 'old', true));
            self::assertSame([false, true, false, false, true, false], [
                Collations::isMysql($pdo, 'old'), Collations::isMysql($pdo, 'mine'), Collations::isMysql($pdo, 'numbers'), Collations::isMysql($pdo, 'none'),
                Collations::isMysql($pdo, 'old', true), Collations::isMysql($pdo, 'mine', true),
            ]);
            self::assertSame(['l' => 'NOCASE', 'Code' => 'RTRIM'], Collations::columns($pdo, 'MINE'));
            self::assertSame(['a`B' => 'mysql_general_ci', 'c"' => 'NOCASE', 'd""e' => 'BINARY'], Collations::columns($pdo, 'quoted'));
        }
        // One with no text column that tells, and one that is not there, are like a new one.
        self::assertSame([' COLLATE NOCASE', ' COLLATE mysql_unicode_ci'], [$column($release, 'utf8mb4_unicode_ci', 'numbers'), $column($mysql, 'utf8mb4_unicode_ci', 'numbers')]);
        self::assertSame([' COLLATE BINARY', ' COLLATE RTRIM'], [$column($release, 'utf8mb4_bin', 'none'), $column($mysql, 'utf8mb4_bin', 'none')]);
        self::assertSame(
            [false, true, true, false, true],
            [Collations::mysql($release, false), Collations::mysql($mysql, true), Collations::mysql($other, false), Collations::mysql($mysql, false, 'old', $declared), Collations::mysql($release, true, 'old')],
        );

        // A date, a text of a collation without a table and bytes that do not pad are written the same with the
        // option and without it: they tell nothing, and nor does a column that the table does not have yet.
        foreach ([$release, $mysql] as $pdo) {
            $pdo->exec("CREATE TABLE dates (\n  `made` TEXT COLLATE NOCASE,\n  `old` TEXT COLLATE NOCASE,\n  `bytes` TEXT COLLATE BINARY\n) STRICT");
            $pdo->exec("CREATE TABLE padded (\n  `code` TEXT COLLATE BINARY\n) STRICT");
        }
        self::assertSame([false, true], [Collations::mysql($release, false, 'dates', $declared), Collations::mysql($mysql, false, 'dates', $declared)]);
        // Bytes that pad are RTRIM with the option: BINARY tells that the table is of the release.
        self::assertSame([false, false], [Collations::mysql($release, false, 'padded', $declared), Collations::mysql($mysql, false, 'padded', $declared)]);
        // What the columns are in MySQL is only asked when the answer depends on it.
        $never = static fn (): array => throw new \LogicException('It was asked.');
        self::assertSame(
            [false, false, true, true, true, true, false],
            [
                Collations::mysql($release, false, 'old', $never), Collations::mysql($release, false, 'dates', $never),
                Collations::mysql($release, false, 'mine', $never), Collations::mysql($mysql, false, 'mine', $never),
                Collations::mysql($mysql, false, 'numbers', $never), Collations::mysql($mysql, false, 'none', $never),
                Collations::writing(false, static fn (): bool => Collations::mysql($mysql, false, 'dates', $never)),
            ],
        );
        // Without it, nothing tells that a table is of the release.
        self::assertTrue(Collations::mysql($mysql, false, 'old'));

        // While a table is written again one way.
        self::assertSame(' COLLATE mysql_unicode_ci', Collations::writing(true, static fn (): string => $column($release, 'utf8mb4_unicode_ci', 'old')));
        self::assertSame(' COLLATE BINARY', Collations::writing(false, static fn (): string => $column($mysql, 'utf8mb4_bin', 'mine')));
        self::assertSame(' COLLATE NOCASE', Collations::writing(false, static fn (): string => Collations::writing(null, static fn (): string => $column($mysql, 'utf8mb4_unicode_ci'))));
        self::assertSame(' COLLATE NOCASE', Collations::writing(false, static fn (): string => Collations::writing(true, static fn (): bool => true) ? $column($mysql, 'utf8mb4_unicode_ci') : ''));
        try {
            Collations::writing(true, static fn () => throw new \RuntimeException('It failed.'));
        } catch (\RuntimeException) {
        }
        self::assertSame(' COLLATE NOCASE', $column($release, 'utf8mb4_unicode_ci'));
        self::assertSame(' COLLATE mysql_unicode_ci', Collations::writing(null, static fn (): string => $column($mysql, 'utf8mb4_unicode_ci')));
    }

    /** Few files have a column with one of them: a connection without the option has them when SQLite asks for one. */
    public function testTheCollationsOfTheColumnsAreGivenWhenSqliteAsksForOne(): void
    {
        // As the engine does: see StatisticsTest.
        $connect = static fn (string $file): \PDO => method_exists(\PDO::class, 'connect') ? \PDO::connect('sqlite:' . $file) : new \PDO('sqlite:' . $file);
        $asked = static function (\PDO $pdo, string $name): string {
            try {
                $pdo->query("SELECT 'é ' = 'E' COLLATE $name");
            } catch (\PDOException $e) {
                return $e->getMessage();
            }

            return '';
        };
        $known = [];
        Collations::register($pdo = mysql_shim_test_pdo());
        self::assertFalse(Collations::areGiven($pdo));
        $error = $asked($pdo, 'mysql_general_ci');
        self::assertStringEndsWith('no such collation sequence: mysql_general_ci', $error);
        self::assertTrue(Collations::learn($pdo, $error, $known));
        self::assertTrue(Collations::areGiven($pdo));
        // The five of them, and there is no other one.
        self::assertSame(['', '', '', '', ''], array_map(static fn (string $family): string => $asked($pdo, 'mysql_' . $family), ['unicode_ci', 'unicode_520_ci', 'general_ci', 'spanish_ci', '0900_ai_ci']));
        self::assertFalse(Collations::learn($pdo, $error, $known));
        self::assertTrue(Collations::give($pdo));

        // The ones of a table, for a statement that cannot start again.
        $file = (string) tempnam(sys_get_temp_dir(), 'shim');
        try {
            Collations::register($pdo = $connect($file));
            $pdo->exec('CREATE TABLE a (x TEXT COLLATE NOCASE)');
            $known = [];
            Collations::learnAll($pdo, $known);
            self::assertFalse(Collations::areGiven($pdo));
            Collations::give($other = $connect($file));
            $other->exec('CREATE TABLE b (x TEXT COLLATE mysql_0900_ai_ci)');
            self::assertFalse(Collations::areGiven($pdo));
            Collations::learnAll($pdo, $known);
            self::assertTrue(Collations::areGiven($pdo));
        } finally {
            unlink($file);
        }

        // The option gives them at once, and to its connection.
        Collations::register($pdo = mysql_shim_test_pdo(), true);
        self::assertTrue(Collations::areGiven($pdo));
        self::assertFalse(Collations::areGiven(mysql_shim_test_pdo()));
    }

    public function testTheCollationsOfTheColumns(): void
    {
        Collations::give($pdo = mysql_shim_test_pdo());

        self::assertSame([1, 1, 0, 1, 0, 1, 0], $pdo->query(
            "SELECT 'Straße ' = 'STRASSE' COLLATE mysql_unicode_ci, 'Straße' = 'strasse' COLLATE mysql_unicode_520_ci, 'Straße' = 'strasse' COLLATE mysql_general_ci,"
            . " 'ñ' = 'Ñ ' COLLATE mysql_spanish_ci, 'ñ' = 'n' COLLATE mysql_spanish_ci, 'É' = 'e' COLLATE mysql_0900_ai_ci, 'e ' = 'e' COLLATE mysql_0900_ai_ci",
        )->fetch(\PDO::FETCH_NUM));
        self::assertSame([1, 0, 1, 1], $pdo->query(
            "SELECT 'same' = 'same' COLLATE mysql_unicode_ci, 'a' = 'b' COLLATE mysql_unicode_ci, ('a' < 'B' COLLATE mysql_unicode_ci) - ('a' > 'B' COLLATE mysql_unicode_ci),"
            . " ('é' > 'd' COLLATE mysql_unicode_ci) - ('é' > 'f' COLLATE mysql_unicode_ci)",
        )->fetch(\PDO::FETCH_NUM));
        // Two texts that are the same number for PHP are two texts.
        self::assertSame([0, 0], $pdo->query("SELECT '1e3' = '1000' COLLATE mysql_unicode_ci, '0' = '0.0' COLLATE mysql_general_ci")->fetch(\PDO::FETCH_NUM));
    }
}
