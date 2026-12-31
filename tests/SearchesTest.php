<?php

declare(strict_types=1);

namespace MysqlSqliteBridge\Tests;

use MysqlSqliteBridge\Engine;
use MysqlSqliteBridge\QueryException;
use MysqlSqliteBridge\Rewriter;
use MysqlSqliteBridge\Schema;
use MysqlSqliteBridge\SqlScanner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** What a statement with a MATCH … AGAINST becomes. FullTextTest has what it answers. */
final class SearchesTest extends TestCase
{
    /** The searches that <A> and <B> are in the statements without an ORDER BY. */
    private const A = "MATCH (t) AGAINST ('a')";
    private const B = "MATCH (t) AGAINST ('b' IN BOOLEAN MODE)";

    private static ?Engine $engine = null;

    public static function tearDownAfterClass(): void
    {
        self::$engine = null;
    }

    private static function schema(): Schema
    {
        if (self::$engine === null) {
            self::$engine = Engine::open(':memory:', ['translator' => MYSQL_SHIM_TRANSLATOR]);
            self::$engine->query('CREATE TABLE f (id INT PRIMARY KEY, n INT, t TEXT, title VARCHAR(100), body TEXT, label VARCHAR(100) COLLATE utf8mb4_bin, FULLTEXT KEY (t), FULLTEXT KEY (title), FULLTEXT KEY (title, body), FULLTEXT KEY (label))');
            self::$engine->query('CREATE TABLE g (id INT PRIMARY KEY, n INT)');
            self::$engine->query("SET @w = 'a word'");
        }

        return (new \ReflectionProperty(Engine::class, 'schema'))->getValue(self::$engine);
    }

    /** Each statement has a number of its own, which the calls have after the one of the search: here it is "#". */
    private static function rewrite(string $sql): string
    {
        self::schema()->searches = [];

        return (string) preg_replace("~'(\\d+) \\d+', '~", "'$1 #', '", Rewriter::rewrite($sql, SqlScanner::scan($sql), self::schema()));
    }

    #[DataProvider('searches')]
    public function testMakesACallOfEachSearch(string $sql, string $expected): void
    {
        self::assertSame($expected, self::rewrite($sql));
    }

    /** @return iterable<string, array{string, string}> */
    public static function searches(): iterable
    {
        $both = "'SELECT `title`, `body` FROM `f`'";
        yield 'twice the same search' => [
            "SELECT id FROM f WHERE MATCH (f.title, f.body) AGAINST ('whales') > 0 ORDER BY MATCH(F.Title,  f.body) AGAINST ( 'whales' IN NATURAL LANGUAGE MODE) DESC",
            "SELECT id FROM f WHERE fulltext_match('whales', 'NATURAL', '0 #', $both, f.title, f.body) > 0 ORDER BY fulltext_match('whales', 'NATURAL', '0 #', $both, F.Title,  f.body) DESC",
        ];
        yield 'searches that differ in their mode, their words or their columns' => [
            "SELECT match (title) against ('+a -b' in boolean mode), MATCH (title) AGAINST ('+a -b'), MATCH (title) AGAINST ('+a  -b' IN BOOLEAN MODE), MATCH (t) AGAINST ('+a -b' IN BOOLEAN MODE) FROM f",
            "SELECT fulltext_match('+a -b', 'BOOLEAN', '0 #', 'SELECT `title` FROM `f`', title) AS `match (title) against ('+a -b' in boolean mode)`, "
                . "fulltext_match('+a -b', 'NATURAL', '1 #', 'SELECT `title` FROM `f`', title) AS `MATCH (title) AGAINST ('+a -b')`, "
                . "fulltext_match('+a  -b', 'BOOLEAN', '2 #', 'SELECT `title` FROM `f`', title) AS `MATCH (title) AGAINST ('+a  -b' IN BOOLEAN MODE)`, "
                . "fulltext_match('+a -b', 'BOOLEAN', '3 #', 'SELECT `t` FROM `f`', t) AS `MATCH (t) AGAINST ('+a -b' IN BOOLEAN MODE)` FROM f",
        ];
        yield 'two searches that only differ in how they are written keep their names' => [
            "SELECT MATCH (title) AGAINST ('a'), MATCH (title) AGAINST ('a' IN NATURAL LANGUAGE MODE) FROM f",
            "SELECT fulltext_match('a', 'NATURAL', '0 #', 'SELECT `title` FROM `f`', title) AS `MATCH (title) AGAINST ('a')`, "
                . "fulltext_match('a', 'NATURAL', '0 #', 'SELECT `title` FROM `f`', title) AS `MATCH (title) AGAINST ('a' IN NATURAL LANGUAGE MODE)` FROM f",
        ];
        yield 'words that are not a literal, and boolean mode read from what follows them' => [
            "SELECT 'it''s', MATCH (t) AGAINST (CONCAT(@w, ' in boolean mode')) AS s FROM f",
            "SELECT 'it''s', fulltext_match('a word in boolean mode', 'NATURAL', '0 #', 'SELECT `t` FROM `f`', t) AS s FROM f",
        ];
        yield 'no words' => [
            'SELECT MATCH (t) AGAINST (NULL) AS s FROM f',
            "SELECT fulltext_match(NULL, 'NATURAL', '0 #', 'SELECT `t` FROM `f`', t) AS s FROM f",
        ];
        yield 'a column that tells the case, and no parentheses' => [
            "SELECT MATCH f.label AGAINST ('it''s' IN BOOLEAN MODE) AS s FROM f",
            "SELECT fulltext_match('it''s', 'BOOLEAN EXACT', '0 #', 'SELECT `label` FROM `f`', f.label) AS s FROM f",
        ];
        yield 'the names of the table, and not the ones of the query' => [
            "SELECT x.i FROM (SELECT id AS i, Title AS Heading, body FROM F) X WHERE x.i = 1 AND MATCH (x.body, x.heading) AGAINST ('a') < 1",
            "SELECT x.i FROM (SELECT id AS i, Title AS Heading, body FROM F) X WHERE x.i = 1 AND fulltext_match('a', 'NATURAL', '0 #', 'SELECT `body`, `title` FROM `F`', x.body, x.heading) < 1",
        ];
        yield 'the table of a database, which WITH does not hide' => [
            "WITH f AS (SELECT id, n AS t FROM g) SELECT id FROM moodle.f WHERE id = 1 OR MATCH (moodle.f.t) AGAINST ('a')",
            "WITH f AS (SELECT id, n AS t FROM g) SELECT id FROM moodle.f WHERE id = 1 OR fulltext_match('a', 'NATURAL', '0 #', 'SELECT `t` FROM `f`', moodle.f.t)",
        ];
        yield 'a binary number, whose literal has a number that is not binary' => [
            "SELECT MATCH (t) AGAINST ('a') AS s, 'b' AS b, 'c' AS c FROM f WHERE n = b'11'",
            "SELECT fulltext_match('a', 'NATURAL', '0 #', 'SELECT `t` FROM `f`', t) AS s, 'b' AS b, 'c' AS c FROM f WHERE n = b'11'",
        ];
        yield 'a name that is not there, which the database tells' => [
            "SELECT id FROM f WHERE id = 1 OR MATCH (nope) AGAINST ('+' IN BOOLEAN MODE)",
            "SELECT id FROM f WHERE id = 1 OR fulltext_match(NULL, 'BOOLEAN', '', NULL, nope)",
        ];
    }

    public function testAStatementThatWritesHasItsRowsReadBefore(): void
    {
        $searches = static function (string $sql): array {
            self::rewrite($sql);

            return array_values(self::schema()->searches);
        };
        $read = ['NATURAL', 'SELECT `t` FROM `f`', 'a word'];
        self::assertSame([$read], $searches('UPDATE f SET n = 1 WHERE MATCH (t) AGAINST (@w)'));
        self::assertSame([$read], $searches("DELETE FROM f WHERE MATCH (t) AGAINST ('a word')"));
        self::assertSame([$read, ['BOOLEAN', 'SELECT `title` FROM `f`', 'b']], $searches("INSERT INTO g SELECT id, 1 FROM f WHERE MATCH (t) AGAINST (@w) AND MATCH (title) AGAINST ('b' IN BOOLEAN MODE)"));
        self::assertSame([$read], $searches('WITH c AS (SELECT id FROM f WHERE MATCH (t) AGAINST (@w)) DELETE FROM g WHERE id IN (SELECT id FROM c)'));
        // Nothing to look for.
        self::assertSame([null], $searches('DELETE FROM f WHERE MATCH (t) AGAINST (NULL)'));
        // These write nothing, whatever the first word is.
        self::assertSame([null], $searches('SELECT id FROM f WHERE MATCH (t) AGAINST (@w)'));
        self::assertSame([null], $searches('(SELECT id FROM f WHERE MATCH (t) AGAINST (@w))'));
        self::assertSame([null], $searches('WITH c AS (SELECT id FROM f WHERE MATCH (t) AGAINST (@w)) SELECT id FROM c'));
        self::assertSame([], $searches('DELETE FROM f WHERE id = 1'));
    }

    #[DataProvider('leftAlone')]
    public function testLeavesWhatIsNoSearch(string $sql): void
    {
        self::assertSame($sql, self::rewrite($sql));
        self::assertSame([], self::schema()->searches);
    }

    /** @return iterable<array{string}> */
    public static function leftAlone(): iterable
    {
        yield ['SELECT id AS against FROM f WHERE id = 1'];
        yield ["SELECT id AS `MATCH (t) AGAINST ('a')` FROM f"];
        // What the parser does not read is for the translator to refuse.
        yield ['SELECT MATCH (t) FROM f WHERE against = 1'];
        yield ["SELECT MATCH (t AGAINST ('x')"];
        yield ["SELECT MATCH (t) AGAINST ('x'"];
        yield ["SELECT MATCH (t), MATCH (t AGAINST, MATCH (t) AGAINST ('x') FROM f"];
    }

    public function testWithoutTheParserNoSearchIsRewritten(): void
    {
        $sql = "SELECT id FROM f WHERE MATCH (t) AGAINST ('a')";
        self::assertSame($sql, Rewriter::rewrite($sql, SqlScanner::scan($sql)));
        self::assertSame($sql, Rewriter::rewrite($sql, SqlScanner::scan($sql), new Schema(mysql_shim_test_pdo(), static fn (string $table): array => [])));
    }

    #[DataProvider('refused')]
    public function testRefusesWhatItCannotSearch(string $sql, int $errno, string $state, string $message): void
    {
        try {
            self::rewrite($sql);
            self::fail('The statement was taken.');
        } catch (QueryException $error) {
            self::assertSame([$errno, $state, $message], [$error->errno, $error->sqlState, $error->getMessage()]);
        }
    }

    /** @return iterable<string, array{string, int, string, string}> */
    public static function refused(): iterable
    {
        $expansion = "This version of MySQL on SQLite doesn't yet support 'WITH QUERY EXPANSION'";
        yield 'query expansion' => ["SELECT MATCH (t) AGAINST ('x' WITH QUERY EXPANSION) FROM f", 1235, '42000', $expansion];
        yield 'query expansion after the mode' => ["SELECT MATCH (t) AGAINST (CONCAT('a', 'b') in natural language mode with query expansion) FROM f", 1235, '42000', $expansion];
        yield 'a mistake in the words' => ["SELECT MATCH (t) AGAINST ('+' IN BOOLEAN MODE) FROM f", 1064, '42000', 'syntax error, unexpected $end'];
        yield 'a mistake in words between spaces' => ["SELECT MATCH (t) AGAINST (\n '(a' IN BOOLEAN MODE ) FROM f", 1064, '42000', 'syntax error, unexpected $end'];
        yield 'a mistake in words that are asked' => ["SELECT MATCH (t) AGAINST (CONCAT('+', '') IN BOOLEAN MODE) FROM f", 1064, '42000', 'syntax error, unexpected $end'];
        yield 'a distance' => ["SELECT MATCH (t) AGAINST ('\"a b\"@2' IN BOOLEAN MODE) FROM f", 1235, '42000', "This version of MySQL on SQLite doesn't yet support 'a distance after a phrase of MATCH'"];
        // The words are the same for every row, also where only one is read.
        $words = 'Incorrect arguments to AGAINST';
        yield 'a column in the words' => ['SELECT id FROM f WHERE id = 1 AND MATCH (t) AGAINST (title)', 1210, 'HY000', $words];
        yield 'a column in an expression' => ["SELECT id FROM f x WHERE MATCH (t) AGAINST (CONCAT('a', x.title))", 1210, 'HY000', $words];
        yield 'a column of the query around' => ['SELECT id FROM g WHERE EXISTS (SELECT 1 FROM f WHERE MATCH (t) AGAINST (g.n))', 1210, 'HY000', $words];
        yield 'a column in a subquery' => ['SELECT id FROM f WHERE MATCH (t) AGAINST ((SELECT n FROM g WHERE g.id = f.id))', 1210, 'HY000', $words];
        yield 'a column in a statement that writes' => ['UPDATE f SET n = 1 WHERE MATCH (t) AGAINST (title)', 1210, 'HY000', $words];
        yield 'words that are never the same' => ['SELECT id FROM f WHERE MATCH (t) AGAINST (RAND ())', 1210, 'HY000', $words];
        yield 'and an identifier' => ['SELECT id FROM f WHERE MATCH (t) AGAINST (LOWER(uuid()))', 1210, 'HY000', $words];
    }

    private static function assertOrder(string $expected, string $sql): void
    {
        $calls = [
            "fulltext_match('a', 'NATURAL', '0 #', 'SELECT `t` FROM `f`', t)" => '<A>',
            "fulltext_match('b', 'BOOLEAN', '1 #', 'SELECT `t` FROM `f`', t)" => '<B>',
            "fulltext_match('b', 'BOOLEAN', '0 #', 'SELECT `t` FROM `f`', t)" => '<B>',
        ];
        self::assertSame($expected, strtr(self::rewrite(str_replace(['<A>', '<B>'], [self::A, self::B], $sql)), $calls));
    }

    #[DataProvider('sorted')]
    public function testSortsTheRowsOfASearchWhenTheServersDo(string $sql, string $expected): void
    {
        self::assertOrder($expected, $sql);
    }

    /** @return iterable<string, array{string, string}> */
    public static function sorted(): iterable
    {
        foreach ([
            'SELECT id FROM f WHERE <A>' => 'SELECT id FROM f WHERE <A> ORDER BY <A> DESC',
            'SELECT id FROM f WHERE <A> LIMIT 1, 2' => 'SELECT id FROM f WHERE <A> ORDER BY <A> DESC LIMIT 1, 2',
            'SELECT id FROM f x WHERE <A> > 0 AND id > 1 FOR UPDATE' => 'SELECT id FROM f x WHERE <A> > 0 AND id > 1 ORDER BY <A> DESC FOR UPDATE',
            'SELECT id FROM f WHERE id BETWEEN 4 AND 9 AND <A>' => 'SELECT id FROM f WHERE id BETWEEN 4 AND 9 AND <A> ORDER BY <A> DESC',
            'SELECT id FROM f WHERE (id > 1 AND (<A>)) AND n = 1 LOCK IN SHARE MODE' => 'SELECT id FROM f WHERE (id > 1 AND (<A>)) AND n = 1 ORDER BY <A> DESC LOCK IN SHARE MODE',
            'SELECT id FROM f WHERE 0.5 <= <A>' => 'SELECT id FROM f WHERE 0.5 <= <A> ORDER BY <A> DESC',
            'SELECT id FROM f WHERE <A> >= 0.5' => 'SELECT id FROM f WHERE <A> >= 0.5 ORDER BY <A> DESC',
            'SELECT id FROM f WHERE 0 < <A>' => 'SELECT id FROM f WHERE 0 < <A> ORDER BY <A> DESC',
            'SELECT id FROM f WHERE (<A>) > (0)' => 'SELECT id FROM f WHERE (<A>) > (0) ORDER BY <A> DESC',
            'SELECT id FROM f WHERE n IS NULL AND <A> AND n IS NOT TRUE' => 'SELECT id FROM f WHERE n IS NULL AND <A> AND n IS NOT TRUE ORDER BY <A> DESC',
            'SELECT id FROM f WHERE n = 1 && <A>' => 'SELECT id FROM f WHERE n = 1 AND <A> ORDER BY <A> DESC',
            'SELECT id FROM f WHERE <A> > 1e-3' => 'SELECT id FROM f WHERE <A> > 1e-3 ORDER BY <A> DESC',
            'SELECT SQL_CALC_FOUND_ROWS id FROM f WHERE <A> LIMIT 1' => 'SELECT SQL_CALC_FOUND_ROWS id FROM f WHERE <A> ORDER BY <A> DESC LIMIT 1',
            'SELECT id FROM (f) WHERE <A>' => 'SELECT id FROM (f) WHERE <A> ORDER BY <A> DESC',
            // The first search that is a condition is the one that sorts.
            'SELECT id FROM f WHERE <A> AND <B>' => 'SELECT id FROM f WHERE <A> AND <B> ORDER BY <A> DESC',
            'SELECT id FROM f WHERE NOT <A> AND <B>' => 'SELECT id FROM f WHERE NOT <A> AND <B> ORDER BY <B> DESC',
            'SELECT id FROM f WHERE <A> IS NOT NULL AND <B>' => 'SELECT id FROM f WHERE <A> IS NOT NULL AND <B> ORDER BY <B> DESC',
            'SELECT id FROM f WHERE <A> IS TRUE AND <B>' => 'SELECT id FROM f WHERE <A> IS TRUE AND <B> ORDER BY <B> DESC',
            'SELECT id FROM f WHERE (<A> OR n = 1) AND <B>' => 'SELECT id FROM f WHERE (<A> OR n = 1) AND <B> ORDER BY <B> DESC',
            'SELECT id FROM f WHERE CASE WHEN n = 1 AND id > 0 THEN 1 ELSE 0 END AND <A>' => 'SELECT id FROM f WHERE CASE WHEN n = 1 AND id > 0 THEN 1 ELSE 0 END AND <A> ORDER BY <A> DESC',
            // Each query has its own rows.
            'SELECT * FROM (SELECT id FROM f WHERE <A> LIMIT 3) x' => 'SELECT * FROM (SELECT id FROM f WHERE <A> ORDER BY <A> DESC LIMIT 3) x',
            '(SELECT id FROM f WHERE <A> LIMIT 2) UNION ALL (SELECT id FROM f WHERE <B> LIMIT 2)' => 'SELECT * FROM (SELECT id FROM f WHERE <A> ORDER BY <A> DESC LIMIT 2) AS _q1 UNION ALL SELECT * FROM (SELECT id FROM f WHERE <B> ORDER BY <B> DESC LIMIT 2) AS _q2',
            '(SELECT id FROM f WHERE <A> LIMIT 2) ORDER BY id' => 'SELECT * FROM (SELECT id FROM f WHERE <A> ORDER BY <A> DESC LIMIT 2) AS _q1 ORDER BY id',
            'SELECT id FROM f WHERE id IN (SELECT id FROM g WHERE n = 1 ORDER BY n) AND <A>' => 'SELECT id FROM f WHERE id IN (SELECT id FROM g WHERE n = 1 ORDER BY n) AND <A> ORDER BY <A> DESC',
            'SELECT id, (SELECT COUNT(*) FROM g) c FROM f WHERE <A>' => 'SELECT id, (SELECT COUNT(*) FROM g) c FROM f WHERE <A> ORDER BY <A> DESC',
            'INSERT INTO g SELECT id FROM f WHERE <A> LIMIT 2' => 'INSERT INTO g SELECT id FROM f WHERE <A> ORDER BY <A> DESC LIMIT 2',
            'INSERT INTO g (id) SELECT id FROM f WHERE <A> ON DUPLICATE KEY UPDATE n = 1' => 'INSERT INTO g (id) SELECT id FROM f WHERE <A> ORDER BY <A> DESC ON DUPLICATE KEY UPDATE n = 1',
            'WITH c AS (SELECT 1) SELECT id FROM f WHERE <A> INTO @x' => 'WITH c AS (SELECT 1) SELECT id FROM f WHERE <A> ORDER BY <A> DESC INTO @x',
            // A name in quotes is not a word of the statement.
            'SELECT id AS `order by`, n AS `a)b` FROM f WHERE <A>' => 'SELECT id AS `order by`, n AS `a)b` FROM f WHERE <A> ORDER BY <A> DESC',
        ] as $sql => $expected) {
            yield $sql => [$sql, $expected];
        }
    }

    #[DataProvider('unsorted')]
    public function testAddsNoOrderWhereTheServersReadTheTableAsItIs(string $sql, ?string $expected = null): void
    {
        self::assertOrder($expected ?? $sql, $sql);
    }

    /** @return iterable<string, array{0: string, 1?: string}> */
    public static function unsorted(): iterable
    {
        foreach ([
            // Not a search that the servers read from the index: every row, or the rows without the words.
            'SELECT id FROM f WHERE <A> >= 0',
            'SELECT id FROM f WHERE 0 <= <A>',
            'SELECT id FROM f WHERE <A> > -1',
            'SELECT id FROM f WHERE NOT <A>',
            'SELECT id FROM f WHERE <A> < 1',
            'SELECT id FROM f WHERE 1 > <A>',
            'SELECT id FROM f WHERE <A> > n',
            'SELECT id FROM f WHERE <A> = 1',
            'SELECT id FROM f WHERE <A> + 0',
            // Not one of the conditions that AND joins.
            'SELECT id FROM f WHERE <A> OR id = 3',
            'SELECT id FROM f WHERE id = 3 OR n = 1 AND <A>',
            'SELECT id FROM f WHERE <A> AND n = 1 OR id = 3',
            'SELECT id FROM f WHERE CASE WHEN n AND <A> AND id THEN 1 END',
            'SELECT id FROM f WHERE n BETWEEN 1 AND <A>',
            'SELECT id FROM f WHERE (id > 1 OR (<A>)) AND n = 1',
            // Another order is asked, or the rows are groups.
            'SELECT id FROM f WHERE <A> ORDER BY id',
            'SELECT id FROM f WHERE <A> AND n = 1 ORDER BY id',
            'SELECT n FROM f WHERE <A> AND n = 1 GROUP BY n',
            'SELECT COUNT(*) FROM f WHERE <A>',
            'SELECT id FROM f USE INDEX (PRIMARY) WHERE <A>',
            'SELECT id FROM f IGNORE KEY (PRIMARY) WHERE <A>',
            'UPDATE f SET n = 1 WHERE <A> LIMIT 2',
            'DELETE FROM f WHERE <A> LIMIT 2',
        ] as $sql) {
            yield $sql => [$sql];
        }
        yield 'with ||' => ['SELECT id FROM f WHERE id = 3 || n = 1 AND <A>', 'SELECT id FROM f WHERE id = 3 OR n = 1 AND <A>'];
        yield 'in the select list' => ['SELECT <A> FROM f WHERE id > 1', "SELECT <A> AS `MATCH (t) AGAINST ('a')` FROM f WHERE id > 1"];
    }

    /** The limits of the engine, which the known differences tell: the servers do sort these when they start at the index of the search. */
    #[DataProvider('unsortedHere')]
    public function testLeavesTheRowsAsSqliteReadsThemWhereTheServersMaySort(string $sql, ?string $expected = null): void
    {
        self::assertOrder($expected ?? $sql, $sql);
    }

    /** @return iterable<string, array{0: string, 1?: string}> */
    public static function unsortedHere(): iterable
    {
        foreach ([
            'SELECT DISTINCT n FROM f WHERE <A>',
            'SELECT group_concat(id) FROM f WHERE <A>',
            'SELECT id FROM f WHERE <A> AND n = 1 HAVING id > 1',
            'SELECT id, SUM(n) OVER w FROM f WHERE <A> AND n = 1 WINDOW w AS (ORDER BY id)',
            'SELECT id, ROW_NUMBER() OVER () FROM f WHERE <A>',
            'SELECT f.id FROM f JOIN g ON g.id = f.id WHERE <A>',
            'SELECT f.id FROM f, g WHERE <A>',
            'SELECT id FROM (SELECT * FROM f) x WHERE <A>',
            'SELECT id FROM f WHERE <A> UNION SELECT 0',
            'SELECT 0 UNION ALL SELECT id FROM f WHERE <A>',
            'SELECT id FROM f WHERE <A> AND n = 1 EXCEPT SELECT 0',
            'SELECT id FROM f WHERE <A> AND n = 1 INTERSECT SELECT 0',
            'SELECT id FROM f WHERE NOT (NOT <A>)',
            "SELECT id FROM f WHERE <A> > 'x'",
        ] as $sql) {
            yield $sql => [$sql];
        }
        yield 'logical xor' => ['SELECT id FROM f WHERE id = 3 XOR n = 1 AND <A>', 'SELECT id FROM f WHERE ((NOT (id = 3)) <> (NOT (n = 1 AND <A>)))'];
        yield 'a straight join' => ['SELECT f.id FROM g STRAIGHT_JOIN f ON g.id = f.id WHERE <A>', 'SELECT f.id FROM g JOIN f ON g.id = f.id WHERE <A>'];
    }
}
