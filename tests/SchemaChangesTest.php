<?php

declare(strict_types=1);

namespace MysqlSqliteBridge\Tests;

use MysqlSqliteBridge\Engine;
use MysqlSqliteBridge\QueryException;
use MysqlSqliteBridge\SchemaChanges;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SchemaChangesTest extends TestCase
{
    /** A table that three others reference, each with another rule. */
    private static function family(): Engine
    {
        $engine = Engine::open(':memory:', ['translator' => MYSQL_SHIM_TRANSLATOR]);
        foreach ([
            'CREATE TABLE p (id INT NOT NULL AUTO_INCREMENT, n VARCHAR(20) NOT NULL DEFAULT \'x\', up INT DEFAULT NULL, PRIMARY KEY (id),'
                . ' CONSTRAINT p_up FOREIGN KEY (up) REFERENCES p (id)) ENGINE = InnoDB',
            'CREATE TABLE c (id INT NOT NULL, pid INT NOT NULL, PRIMARY KEY (id), CONSTRAINT c_pid FOREIGN KEY (pid) REFERENCES p (id) ON DELETE CASCADE)',
            'CREATE TABLE s (id INT NOT NULL, pid INT DEFAULT NULL, PRIMARY KEY (id), CONSTRAINT s_pid FOREIGN KEY (pid) REFERENCES p (id) ON DELETE SET NULL)',
            'CREATE TABLE r (id INT NOT NULL, pid INT NOT NULL, PRIMARY KEY (id), CONSTRAINT r_pid FOREIGN KEY (pid) REFERENCES p (id))',
            'CREATE TABLE lone (id INT NOT NULL, pid INT DEFAULT NULL, PRIMARY KEY (id))',
            "INSERT INTO p (n) VALUES ('a'), ('b')",
            'UPDATE p SET up = 1 WHERE id = 2',
            'INSERT INTO c VALUES (1, 1), (2, 2)',
            'INSERT INTO s VALUES (1, 1), (2, 2)',
            'INSERT INTO r VALUES (1, 1), (2, 2)',
            'INSERT INTO lone VALUES (1, 1), (2, 99)',
        ] as $sql) {
            $engine->query($sql);
        }

        return $engine;
    }

    /** @return list<list<mixed>> */
    private static function rows(Engine $engine, string $sql): array
    {
        return $engine->query($sql)->rows;
    }

    private static function assertFamilyIsWhole(Engine $engine): void
    {
        foreach (['c', 's', 'r'] as $table) {
            self::assertSame([[1, 1], [2, 2]], self::rows($engine, "SELECT id, pid FROM $table ORDER BY id"), $table);
        }
        self::assertSame([[1, null], [2, 1]], self::rows($engine, 'SELECT id, up FROM p ORDER BY id'));
        self::assertForeignKeysWork($engine);
    }

    private static function assertForeignKeysWork(Engine $engine): void
    {
        try {
            $engine->query('INSERT INTO c VALUES (50, 50)');
            self::fail('A row without a parent must be refused.');
        } catch (QueryException $e) {
            self::assertSame('23000', $e->sqlState);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function rebuilds(): iterable
    {
        yield 'add a column' => ['ALTER TABLE p ADD COLUMN extra INT DEFAULT NULL'];
        yield 'add a column that is never null' => ['ALTER TABLE p ADD COLUMN extra INT NOT NULL AFTER id'];
        yield 'change a type' => ['ALTER TABLE p CHANGE n n VARCHAR(190) NOT NULL'];
        yield 'add an index' => ['ALTER TABLE p ADD INDEX n_idx (n)'];
        yield 'convert the character set' => ['ALTER TABLE p CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'];
        yield 'optimize' => ['OPTIMIZE TABLE p'];
        yield 'repair' => ['REPAIR TABLE p'];
    }

    #[DataProvider('rebuilds')]
    public function testRebuildingATableKeepsTheRowsThatReferenceIt(string $sql): void
    {
        $engine = self::family();

        $engine->query($sql);

        self::assertFamilyIsWhole($engine);
    }

    #[DataProvider('rebuilds')]
    public function testItCommitsTheOpenTransactionFirst(string $sql): void
    {
        $engine = self::family();
        $engine->query('START TRANSACTION');
        $engine->query("INSERT INTO p (n) VALUES ('c')");
        self::assertTrue($engine->inTransaction());

        $engine->query($sql);

        self::assertFalse($engine->inTransaction());
        $engine->query('ROLLBACK');
        self::assertSame([['a'], ['b'], ['c']], self::rows($engine, 'SELECT n FROM p ORDER BY id'));
        self::assertSame([[2, 2, 2]], self::rows($engine, 'SELECT (SELECT COUNT(pid) FROM c), (SELECT COUNT(pid) FROM s), (SELECT COUNT(pid) FROM r)'));
        self::assertForeignKeysWork($engine);
    }

    public function testCreatingAndDroppingCommitTooUnlessTheTableIsTemporary(): void
    {
        foreach ([
            'CREATE TABLE other (id INT)' => 3,
            'DROP TABLE lone' => 3,
            'TRUNCATE lone' => 3,
            'CREATE TEMPORARY TABLE other (id INT)' => 2,
            'create temporary table other as select id from p' => 2,
        ] as $sql => $rows) {
            $engine = self::family();
            $engine->query('START TRANSACTION');
            $engine->query("INSERT INTO p (n) VALUES ('c')");
            $engine->query($sql);
            $engine->query('ROLLBACK');

            self::assertSame([[$rows]], self::rows($engine, 'SELECT COUNT(*) FROM p'), $sql);
        }
        // Nor does the one that is filled undo it.
        $engine->query('START TRANSACTION');
        $engine->query("INSERT INTO p (n) VALUES ('c')");
        $engine->query('CREATE TEMPORARY TABLE another AS SELECT id FROM p');
        $engine->query('COMMIT');
        self::assertSame([[3, 3]], self::rows($engine, 'SELECT (SELECT COUNT(*) FROM p), (SELECT COUNT(*) FROM another)'));
    }

    public function testAppendingANullableColumnKeepsRowsIndexesAndTriggers(): void
    {
        $engine = Engine::open(':memory:');
        $engine->query('CREATE TABLE t(id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, name VARCHAR(9), code VARCHAR(3) DEFAULT (1+2), KEY name_ix (name))');
        $engine->query("INSERT INTO t(name) VALUES ('keep'),('skip')");
        $engine->query('DELETE FROM t WHERE id=2');
        $pdo = $engine->pdo();
        $pdo->exec('CREATE TABLE audit(n INT); CREATE TRIGGER ins AFTER INSERT ON t BEGIN INSERT INTO audit VALUES(new.id); END');
        $pages = static fn (): array => $pdo->query("SELECT name, rootpage FROM sqlite_master WHERE tbl_name='t' ORDER BY name")->fetchAll(\PDO::FETCH_KEY_PAIR);
        $before = $pages();
        foreach (['Qty TINYINT UNSIGNED NULL', 'price DECIMAL(4,2) DEFAULT NULL', '`a``b` VARBINARY(2)', '`7` BIGINT'] as $column) {
            self::assertSame(0, $engine->query("ALTER TABLE T ADD COLUMN $column")->affectedRows);
            self::assertSame($before, $pages());
        }
        self::assertSame([[1, 'keep', '3', null, null, null, null]], self::rows($engine, 'SELECT * FROM t'));
        self::assertSame(['id', 'name', 'code', 'Qty', 'price', 'a`b', '7'], array_column(self::rows($engine, 'SHOW COLUMNS FROM t'), 0));
        self::assertSame(3, $engine->query("INSERT INTO t(name,qty,price,`a``b`) VALUES ('new',255,99.99,'xy')")->insertId);
        self::assertSame([3], $pdo->query('SELECT n FROM audit')->fetchAll(\PDO::FETCH_COLUMN));
        foreach (['qty=256' => 1264, 'price=100' => 1264, "`a``b`='xyz'" => 1406] as $set => $errno) {
            try {
                $engine->query("UPDATE t SET $set WHERE id=1");
                self::fail($set);
            } catch (QueryException $e) {
                self::assertSame($errno, $e->errno);
            }
        }
        self::assertSame('ok', $pdo->query('PRAGMA integrity_check')->fetchColumn());
    }

    public function testAppendingToATemporaryTableAndRebuildingAnOldOne(): void
    {
        $engine = Engine::open(':memory:');
        $pdo = $engine->pdo();
        $engine->query("CREATE TABLE t(label VARCHAR(2), memo VARCHAR(64) DEFAULT ' CHECK (length(`label`) <= 2)')");
        $engine->query('CREATE TEMPORARY TABLE t(id INT)');
        $engine->query('INSERT INTO t VALUES (1)');
        $engine->query('ALTER TABLE t ADD x INT');
        self::assertSame([[1, null]], self::rows($engine, 'SELECT * FROM t'));
        $engine->query('DROP TEMPORARY TABLE t');
        self::assertSame(['label', 'memo'], array_column($pdo->query('PRAGMA table_info(t)')->fetchAll(), 'name'));

        // A literal in an older definition must not stand in for the missing column limit.
        $pdo->exec("DROP TABLE t; CREATE TABLE t(label TEXT COLLATE NOCASE, memo TEXT COLLATE NOCASE DEFAULT ' CHECK (length(`label`) <= 2)' CHECK (length(`memo`) <= 64))");
        $pdo->exec("INSERT INTO t(label) VALUES ('overlong')");
        $engine->query('ALTER TABLE t ADD x INT');
        self::assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE name='t' AND sql LIKE '%TEXT COLLATE NOCASE CHECK%'")->fetchColumn());
        $engine->query('ALTER TABLE t ADD y INT');
        self::assertSame([['overlong', null, null]], self::rows($engine, 'SELECT label,x,y FROM t'));
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage("Data too long for column 'label'");
        $engine->query("INSERT INTO t(label) VALUES ('also long')");
    }

    public function testANewColumnThatIsNeverNullHasNoDefaultForTheNextRow(): void
    {
        $engine = self::family();
        $engine->query("ALTER TABLE lone ADD flag TINYINT(1) NOT NULL AFTER id, ADD kind ENUM('it''s','b') NOT NULL");

        self::assertSame([[1, 0, "it's"], [2, 0, "it's"]], self::rows($engine, 'SELECT id, flag, kind FROM lone ORDER BY id'));
        self::assertSame([['flag', 'NO', null], ['kind', 'NO', null]], array_map(
            static fn (array $column): array => [$column[0], $column[2], $column[4]],
            self::rows($engine, "SHOW COLUMNS FROM lone WHERE Field IN ('flag', 'kind')"),
        ));
        try {
            $engine->query('INSERT INTO lone (id) VALUES (3)');
            self::fail('A row without a value for the column must be refused.');
        } catch (QueryException $e) {
            // Like a column that was there from the start.
            self::assertSame('NOT NULL constraint failed: lone.flag', $e->getMessage());
        }
    }

    /** @return iterable<string, array{string, int}> */
    public static function impossibleColumns(): iterable
    {
        yield 'a unique one, in two rows' => ['ALTER TABLE lone ADD extra INT NOT NULL UNIQUE', 1062];
        yield 'a date, which cannot be zero' => ['ALTER TABLE lone ADD n INT NOT NULL, ADD extra DATE NOT NULL', 1292];
        yield 'a geometry, which has no default' => ['ALTER TABLE lone ADD extra POINT NOT NULL', 1048];
        yield 'a parent that does not exist' => ['ALTER TABLE lone ADD extra INT NOT NULL, ADD CONSTRAINT f FOREIGN KEY (extra) REFERENCES p (id)', 1452];
    }

    #[DataProvider('impossibleColumns')]
    public function testANewColumnThatTheRowsCannotHaveChangesNothing(string $alter, int $errno): void
    {
        $engine = self::family();
        try {
            $engine->query($alter);
            self::fail('The rows cannot have the new column.');
        } catch (QueryException $e) {
            self::assertSame($errno, $e->errno);
        }

        self::assertSame([[1, 1], [2, 99]], self::rows($engine, 'SELECT * FROM lone ORDER BY id'));
        $engine->query('ALTER TABLE lone ADD extra INT NOT NULL');
        self::assertSame([[1, 0], [2, 0]], self::rows($engine, 'SELECT id, extra FROM lone ORDER BY id'));
        self::assertFamilyIsWhole($engine);
    }

    public function testATemporaryTableGetsANewColumnThatIsNeverNull(): void
    {
        $engine = self::family();
        $engine->query('CREATE TEMPORARY TABLE lone (id INT)');
        $engine->query('INSERT INTO lone VALUES (7)');
        $engine->query('ALTER TABLE lone ADD extra VARCHAR(5) NOT NULL');

        self::assertSame([[7, '']], self::rows($engine, 'SELECT id, extra FROM lone'));
    }

    public function testFirstAndAfterOrderTheColumnsAndKeepTheirValues(): void
    {
        foreach ([true, false] as $passthrough) {
            $db = Engine::open(':memory:', ['passthrough' => $passthrough, 'translator' => MYSQL_SHIM_TRANSLATOR]);
            $db->query('CREATE TABLE t (id INT PRIMARY KEY, label VARCHAR(8), n INT)');
            $db->query("INSERT INTO t VALUES (1, 'first', 2)");
            $db->query('ALTER TABLE t ADD a INT AFTER ID, ADD b INT DEFAULT 3 AFTER id, ADD c INT AFTER a, ADD d INT NOT NULL FIRST');
            $rows = $db->query('SELECT * FROM t');
            self::assertSame(['d', 'id', 'b', 'a', 'c', 'label', 'n'], $rows->columns);
            self::assertSame([[0, 1, 3, null, null, 'first', 2]], $rows->rows);
            $db->query('ALTER TABLE t CHANGE b bb INT FIRST, MODIFY n INT AFTER id');
            $db->query("INSERT INTO t VALUES (4, 5, 6, 7, 8, 9, 'last')");
            $rows = $db->query('SELECT * FROM t ORDER BY id');
            self::assertSame(['bb', 'd', 'id', 'n', 'a', 'c', 'label'], $rows->columns);
            self::assertSame([[3, 0, 1, 2, null, null, 'first'], [4, 5, 6, 7, 8, 9, 'last']], $rows->rows);
            self::assertSame($rows->columns, array_column(self::rows($db, 'SHOW COLUMNS FROM t'), 0));
            $db->query('ALTER TABLE t DROP COLUMN a, DROP COLUMN id');
            self::assertSame([['bb', 1], ['d', 2], ['n', 3], ['c', 4], ['label', 5]], self::rows(
                $db,
                "SELECT COLUMN_NAME, ORDINAL_POSITION FROM information_schema.columns WHERE TABLE_NAME = 't' ORDER BY ORDINAL_POSITION",
            ));
            $db->query('CREATE TEMPORARY TABLE t (`1` INT, Code INT)');
            $db->query('ALTER TABLE t ADD (E INT, f INT), ADD G INT AFTER e, ADD h INT AFTER `1`, ADD I INT, ADD j INT AFTER i');
            self::assertSame(['1', 'h', 'Code', 'E', 'G', 'f', 'I', 'j'], $db->query('SELECT * FROM t')->columns);
            $db->query('ALTER TABLE t MODIFY Code INT AFTER g, MODIFY `1` TINYINT FIRST');
            self::assertSame(['1', 'h', 'E', 'G', 'Code', 'f', 'I', 'j'], $db->query('SELECT * FROM t')->columns);
            $db->query('DROP TEMPORARY TABLE t');
            self::assertSame(['bb', 'd', 'n', 'c', 'label'], $db->query('SELECT * FROM t')->columns);
        }
    }

    public function testAnUnknownColumnDoesNotMoveAnyColumn(): void
    {
        $db = self::family();
        foreach ([
            'ADD a INT AFTER missing' => 'missing',
            'ADD a INT AFTER a' => 'a',
            'ADD a INT AFTER b, ADD b INT FIRST' => 'b',
            'ADD a INT AFTER pid, DROP pid' => 'pid',
            'MODIFY pid INT AFTER pid' => 'pid',
            'MODIFY missing INT FIRST' => 'missing',
            'CHANGE missing z INT AFTER id' => 'missing',
        ] as $clause => $name) {
            try {
                $db->query("ALTER TABLE lone $clause");
                self::fail($clause);
            } catch (QueryException $e) {
                self::assertSame(["Unknown column '$name' in 'lone'", 1054, '42S22'], [$e->getMessage(), $e->errno, $e->sqlState], $clause);
            }
            self::assertSame([[1, 1], [2, 99]], self::rows($db, 'SELECT * FROM lone ORDER BY id'));
        }
    }

    public function testMissingDropTargetsLeaveTheWholeTableAlone(): void
    {
        $db = self::family();
        $db->query('CREATE TABLE taxes (id INT PRIMARY KEY, label VARCHAR(8), KEY labels (label), CONSTRAINT positive CHECK (id > 0))');
        $db->query("INSERT INTO taxes VALUES (1, 'general')");
        $definition = self::rows($db, 'SHOW CREATE TABLE taxes');
        foreach ([
            'DROP COLUMN `no such`' => 'no such',
            'DROP label, DROP COLUMN LABEL' => 'LABEL',
            'DROP INDEX missing' => 'missing',
            'DROP COLUMN label, DROP KEY missing' => 'missing',
            'DROP INDEX labels, DROP KEY LABELS' => 'LABELS',
            'DROP FOREIGN KEY labels' => 'labels',
            'DROP FOREIGN KEY positive' => 'positive',
            'DROP FOREIGN KEY c_pid' => 'c_pid',
            'DROP PRIMARY KEY, DROP PRIMARY KEY' => 'PRIMARY',
            'ADD extra INT, DROP COLUMN extra' => 'extra',
        ] as $clause => $name) {
            try {
                $db->query("ALTER TABLE taxes $clause");
                self::fail($clause);
            } catch (QueryException $e) {
                self::assertSame(["Can't DROP '$name'; check that column/key exists", 1091, '42000'], [$e->getMessage(), $e->errno, $e->sqlState], $clause);
            }
            self::assertSame($definition, self::rows($db, 'SHOW CREATE TABLE taxes'));
            self::assertSame([[1, 'general']], self::rows($db, 'SELECT * FROM taxes'));
        }
        try {
            $db->query('ALTER TABLE taxes DROP CHECK labels');
            self::fail('An index is not a check.');
        } catch (QueryException $e) {
            self::assertSame(["Check constraint 'labels' is not found in the table.", 3821, 'HY000'], [$e->getMessage(), $e->errno, $e->sqlState]);
        }
        $db->query('ALTER TABLE taxes DROP COLUMN LaBel, DROP KEY LABELS');
        $db->query('ALTER TABLE taxes DROP CHECK positive, DROP PRIMARY KEY');
        self::assertSame([[1]], self::rows($db, 'SELECT * FROM taxes'));
        self::assertFamilyIsWhole($db);
    }

    public function testDropUsesTheRightTableAndKindOfKey(): void
    {
        $db = self::family();
        $db->query('CREATE TABLE items (id INT PRIMARY KEY, pid INT, INDEX pid(pid), CONSTRAINT pid FOREIGN KEY (pid) REFERENCES p(id))');
        $db->query('INSERT INTO items VALUES (2,1)');
        $db->query('ALTER TABLE items DROP FOREIGN KEY pid, DROP INDEX pid');
        self::assertSame([[2, 1]], self::rows($db, 'SELECT * FROM items'));
        $db->query('CREATE TEMPORARY TABLE items (id INT, n INT, INDEX by_n (n))');
        foreach (['DROP pid', 'DROP PRIMARY KEY'] as $clause) {
            try {
                $db->query("ALTER TABLE items $clause");
                self::fail($clause);
            } catch (QueryException $e) {
                self::assertSame(1091, $e->errno);
            }
        }
        $db->query('ALTER TABLE items DROP KEY by_n, DROP COLUMN n');
        self::assertSame(['id'], $db->query('SELECT * FROM items')->columns);
        $db->query('ALTER TABLE lone ADD CONSTRAINT positive CHECK (id > 0)');
        $db->query('ALTER TABLE lone DROP CONSTRAINT positive');
    }

    public function testAChangeThatFailsLeavesTheForeignKeysOn(): void
    {
        $engine = self::family();

        try {
            $engine->query('ALTER TABLE p ADD COLUMN n INT');
            self::fail('There is one already.');
        } catch (QueryException) {
            self::assertFamilyIsWhole($engine);
        }
    }

    public function testAReferencedTableIsNeitherDroppedNorEmptied(): void
    {
        foreach ([
            'DROP TABLE p' => ["Cannot drop table 'p' referenced by a foreign key constraint 'c_pid' on table 'c'.", 3730, 'HY000'],
            'DROP TABLE IF EXISTS lone, `p`, c, S;' => ["Cannot drop table 'p' referenced by a foreign key constraint 'r_pid' on table 'r'.", 3730, 'HY000'],
            'TRUNCATE TABLE p' => ['Cannot truncate a table referenced in a foreign key constraint (`c`, CONSTRAINT `c_pid`)', 1701, '42000'],
            'truncate `moodle`.`p`' => ['Cannot truncate a table referenced in a foreign key constraint (`c`, CONSTRAINT `c_pid`)', 1701, '42000'],
        ] as $sql => [$message, $errno, $sqlState]) {
            $engine = self::family();
            try {
                $engine->query($sql);
                self::fail($sql);
            } catch (QueryException $e) {
                self::assertSame([$message, $errno, $sqlState], [$e->getMessage(), $e->errno, $e->sqlState]);
            }
            self::assertFamilyIsWhole($engine);
            self::assertSame([[2]], self::rows($engine, 'SELECT COUNT(*) FROM lone'));
        }
    }

    public function testAFamilyCanBeDroppedTogether(): void
    {
        $engine = self::family();
        $engine->query('DROP TABLE P, c, s, r');
        self::assertSame([['lone']], self::rows($engine, 'SHOW TABLES'));

        // One that only references itself can be emptied.
        $engine->query('CREATE TABLE p (id INT NOT NULL, up INT, PRIMARY KEY (id), CONSTRAINT p_up FOREIGN KEY (up) REFERENCES p (id))');
        $engine->query('INSERT INTO p VALUES (1, NULL), (2, 1)');
        $engine->query('TRUNCATE p');
        self::assertSame([[0]], self::rows($engine, 'SELECT COUNT(*) FROM p'));
    }

    public function testForeignKeysCanBeTurnedOff(): void
    {
        foreach (['0' => '1', 'OFF' => 'ON', "'0'" => 'DEFAULT', '@@foreign_key_checks - 1' => '1'] as $off => $on) {
            $engine = self::family();
            $engine->query('SET FOREIGN_KEY_CHECKS = 1');
            $engine->query('SET SESSION foreign_key_checks = ' . $off);

            $engine->query('INSERT INTO c VALUES (3, 77)');
            $engine->query('DROP TABLE p');
            self::assertSame([[1, 1], [2, 2], [3, 77]], self::rows($engine, 'SELECT id, pid FROM c ORDER BY id'), (string) $off);
            self::assertSame([[1, 1], [2, 2]], self::rows($engine, 'SELECT id, pid FROM s ORDER BY id'), (string) $off);
            $engine->query('CREATE TABLE p (id INT NOT NULL, PRIMARY KEY (id))');
            $engine->query('TRUNCATE p');
            self::assertSame([[3]], self::rows($engine, 'SELECT COUNT(*) FROM c'), (string) $off);

            $engine->query('SET foreign_key_checks = ' . $on);
            self::assertForeignKeysWork($engine);
        }
    }

    public function testADumpCanSaveAndRestoreTheSetting(): void
    {
        $engine = self::family();
        $engine->query('SET @OLD_CHECKS = @@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS = 0');
        $engine->query('INSERT INTO c VALUES (3, 77)');
        $engine->query('SET FOREIGN_KEY_CHECKS = @OLD_CHECKS');

        self::assertForeignKeysWork($engine);
    }

    public function testTurningThemOffInsideATransactionWaitsForItsEnd(): void
    {
        $engine = self::family();
        $engine->query('START TRANSACTION');
        $engine->query('SET foreign_key_checks = 0');
        $engine->query('ALTER TABLE p ADD COLUMN extra INT');
        $engine->query('INSERT INTO c VALUES (3, 77)');
        $engine->query('START TRANSACTION');
        $engine->query('SET foreign_key_checks = 1');
        $engine->query('COMMIT');

        self::assertSame([[3]], self::rows($engine, 'SELECT COUNT(*) FROM c'));
        self::assertForeignKeysWork($engine);

        // A statement that ends the transaction already finds them off.
        $engine->query('START TRANSACTION');
        $engine->query('SET foreign_key_checks = 0');
        $engine->query('DROP TABLE p');
        self::assertSame([[3]], self::rows($engine, 'SELECT COUNT(*) FROM c'));
    }

    public function testMissingParentsUndoTheWholeChangeUnlessChecksAreOff(): void
    {
        $engine = self::family();
        $create = 'create table if not exists notes (id INT PRIMARY KEY, ref INT, CONSTRAINT notes_ref FOREIGN KEY (ref) references `not yet` (id))';
        $add = 'ALTER TABLE lone ADD ref INT, ADD CONSTRAINT lone_ref FOREIGN KEY (ref) REFERENCES `not yet` (id)';
        $pdo = $engine->pdo();
        $engine->query('CREATE TEMPORARY TABLE `not yet` (id INT PRIMARY KEY)');
        foreach ([$create, $add] as $sql) {
            try {
                $engine->query($sql);
                self::fail('A temporary table cannot be the parent.');
            } catch (QueryException $e) {
                self::assertSame(['HY000', 1824, "Failed to open the referenced table 'not yet'"], [$e->sqlState, $e->errno, $e->getMessage()]);
            }
            self::assertFalse($engine->inTransaction());
            self::assertSame(1, $pdo->query('PRAGMA foreign_keys')->fetchColumn());
        }
        self::assertSame([], self::rows($engine, "SHOW TABLES LIKE 'notes'"));
        self::assertSame(['id', 'pid'], $engine->query('SELECT * FROM lone')->columns);
        self::assertFamilyIsWhole($engine);
        $engine->query('SET foreign_key_checks = 0');
        $engine->query($create);
        $engine->query($add);
        $engine->query('SET foreign_key_checks = 1');
        $engine->query($create);
        $engine->query('ALTER TABLE notes ADD pid INT, ADD CONSTRAINT notes_p FOREIGN KEY (pid) REFERENCES p (id)');
        try {
            $engine->query('ALTER TABLE notes ADD more INT, ADD CONSTRAINT notes_more FOREIGN KEY (more) REFERENCES `not yet` (id)');
            self::fail('A second key to the same missing parent needs checking too.');
        } catch (QueryException $e) {
            self::assertSame(1824, $e->errno);
        }
        self::assertSame(['id', 'ref', 'pid'], $engine->query('SELECT * FROM notes')->columns);
        $engine->query('DROP TEMPORARY TABLE `not yet`');
        $engine->query('CREATE TABLE `not yet` (id INT PRIMARY KEY)');
        $engine->query('INSERT INTO `not yet` VALUES (5)');
        $engine->query('INSERT INTO notes VALUES (1, 5, 1)');
        self::assertSame([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
    }

    public function testAForeignKeyIsAddedOnlyIfTheRowsRespectIt(): void
    {
        $engine = self::family();
        $add = 'ALTER TABLE lone ADD CONSTRAINT lone_pid FOREIGN KEY (pid) REFERENCES p (id) ON DELETE CASCADE';
        try {
            $engine->query($add);
            self::fail('One row has no parent.');
        } catch (QueryException $e) {
            self::assertSame(['23000', 1452], [$e->sqlState, $e->errno]);
        }
        self::assertStringNotContainsString('lone_pid', (string) self::rows($engine, 'SHOW CREATE TABLE lone')[0][1]);
        self::assertFalse($engine->inTransaction());
        self::assertFamilyIsWhole($engine);

        $engine->query('SET foreign_key_checks = 0');
        $engine->query($add);
        $engine->query('SET foreign_key_checks = 1');
        // The row that was let in does not stop the changes that come later.
        $engine->query('ALTER TABLE lone ADD COLUMN boss INT DEFAULT NULL');
        $engine->query('ALTER TABLE `lone` ADD CONSTRAINT lone_boss FOREIGN KEY (boss) REFERENCES p (id)');
        self::assertSame([[1, 1, null], [2, 99, null]], self::rows($engine, 'SELECT * FROM lone ORDER BY id'));

        $engine->query('DELETE FROM r');
        $engine->query('UPDATE p SET up = NULL');
        $engine->query('DELETE FROM p WHERE id = 1');
        self::assertSame([[2, 99, null]], self::rows($engine, 'SELECT * FROM lone'));
    }

    public function testATableIsCreatedLikeAnother(): void
    {
        $engine = self::family();
        $engine->query('CREATE TABLE p2 LIKE p');
        $engine->query('CREATE TABLE IF NOT EXISTS moodle.p2 (LIKE lone)');
        $engine->query('CREATE TEMPORARY TABLE IF NOT EXISTS lone (LIKE `moodle`.`p`)');

        $definition = (string) self::rows($engine, 'SHOW CREATE TABLE p2')[0][1];
        self::assertStringStartsWith("CREATE TABLE `p2` (\n  `id` int NOT NULL AUTO_INCREMENT,\n  `n` varchar(20) NOT NULL DEFAULT 'x',", $definition);
        self::assertStringNotContainsString('FOREIGN KEY', $definition);
        self::assertStringNotContainsString('AUTO_INCREMENT=', $definition);
        self::assertSame([], self::rows($engine, 'SELECT * FROM p2'));
        self::assertSame(1, $engine->query('INSERT INTO p2 (up) VALUES (99)')->insertId);
        self::assertSame([[1, 'x', 99]], self::rows($engine, 'SELECT * FROM p2'));
        self::assertSame([], self::rows($engine, 'SELECT n FROM lone'));

        foreach (['CREATE TABLE p2 LIKE lone' => [1050, "Table 'p2' already exists"], 'CREATE TABLE p3 LIKE nobody' => [1146, "Table 'moodle.nobody' doesn't exist"]] as $sql => $error) {
            try {
                $engine->query($sql);
                self::fail($sql);
            } catch (QueryException $e) {
                self::assertSame($error, [$e->errno, $e->getMessage()], $sql);
            }
        }
    }

    public function testATableIsFilledFromAQuery(): void
    {
        $engine = self::family();

        self::assertSame(2, $engine->query('CREATE TEMPORARY TABLE t1 (`id` INT, PRIMARY KEY (`id`)) AS SELECT MIN(id) AS id FROM p GROUP BY n')->affectedRows);
        self::assertSame([[1], [2]], self::rows($engine, 'SELECT id FROM t1 ORDER BY id'));

        self::assertSame(2, $engine->query("CREATE TABLE t2 (z INT, INDEX i (id)) ENGINE = InnoDB SELECT id, n, id * 1.5 AS f, 'q' AS q, NULL AS e, id + 1 FROM p;")->affectedRows);
        self::assertSame([[null, 1, 'a', 1.5, 'q', null, 2], [null, 2, 'b', 3.0, 'q', null, 3]], self::rows($engine, 'SELECT * FROM t2 ORDER BY id'));
        $definition = (string) self::rows($engine, 'SHOW CREATE TABLE t2')[0][1];
        foreach (['`z` int', '`id` int', '`n` varchar(20)', '`f` double', '`q` longtext', '`e` longtext', '`id + 1` bigint', 'KEY `i` (`id`)'] as $part) {
            self::assertStringContainsString($part, $definition);
        }

        self::assertSame(1, $engine->query('CREATE TABLE t3 AS ((SELECT * FROM lone WHERE pid > 1))')->affectedRows);
        self::assertSame([[2, 99]], self::rows($engine, 'SELECT * FROM t3'));
        // All the columns are listed already.
        $engine->query('CREATE TABLE t4 (id BIGINT, pid BIGINT) AS SELECT pid, id FROM lone WHERE id = 2');
        self::assertSame([[2, 99]], self::rows($engine, 'SELECT id, pid FROM t4'));
        // It is there: nothing happens.
        self::assertSame(0, $engine->query('CREATE TABLE IF NOT EXISTS T3 AS SELECT id FROM p')->affectedRows);
        self::assertSame([[2, 99]], self::rows($engine, 'SELECT * FROM t3'));
    }

    public function testTheCopiedColumnsKeepTheirCollation(): void
    {
        $engine = self::family();
        $engine->query('CREATE TABLE w (word VARCHAR(9) COLLATE utf8mb4_bin, `odd``name` INT)');
        $engine->query("INSERT INTO w VALUES ('a', 1), ('A', 2)");
        $engine->query('CREATE TABLE w2 AS SELECT * FROM w');

        self::assertSame([[1]], self::rows($engine, "SELECT `odd``name` FROM w2 WHERE word = 'a'"));
    }

    public function testRepeatedKeysInACopy(): void
    {
        $select = ' AS SELECT 1 AS id, 5 AS v UNION ALL SELECT 1, 6';
        $engine = self::family();
        try {
            $engine->query('CREATE TABLE k (id INT PRIMARY KEY, v INT)' . $select);
            self::fail('The key is repeated.');
        } catch (QueryException $e) {
            self::assertSame(1062, $e->errno);
        }
        try {
            $engine->query('CREATE TEMPORARY TABLE k (id INT PRIMARY KEY, v INT)' . $select);
            self::fail('The key is repeated.');
        } catch (QueryException $e) {
            self::assertSame(1062, $e->errno);
        }
        // Neither of them left a table behind.
        $engine->query('CREATE TABLE k (id INT PRIMARY KEY, v INT) IGNORE' . $select);
        self::assertSame([[1, 5]], self::rows($engine, 'SELECT * FROM k'));
        $engine->query('DROP TABLE k');
        $engine->query('CREATE TABLE k (id INT PRIMARY KEY, v INT) REPLACE' . $select);
        self::assertSame([[1, 6]], self::rows($engine, 'SELECT * FROM k'));

        try {
            $engine->query('CREATE TABLE k2 AS SELECT id, id FROM p');
            self::fail('The name is repeated.');
        } catch (QueryException $e) {
            self::assertSame([1060, '42S21', "Duplicate column name 'id'"], [$e->errno, $e->sqlState, $e->getMessage()]);
        }
    }

    public function testAColumnMayBeCalledLikeAKeyword(): void
    {
        $engine = self::family();
        $engine->query("CREATE TABLE words (`select` INT, `like` VARCHAR(9) DEFAULT 'a', CHECK (`like` LIKE 'a%'))");
        $engine->query('INSERT INTO words (`select`) VALUES (1)');

        self::assertSame([[1, 'a']], self::rows($engine, 'SELECT * FROM words'));
    }

    public function testSeveralTablesSwapTheirNames(): void
    {
        $engine = self::family();
        $engine->query('CREATE TABLE lone_new LIKE lone');
        $engine->query('INSERT INTO lone_new VALUES (7, 7)');

        $engine->query('RENAME TABLE `lone` TO `lone_old`, moodle.lone_new TO lone, p TO q;');

        self::assertSame([[7, 7]], self::rows($engine, 'SELECT * FROM lone'));
        self::assertSame([[1, 1], [2, 99]], self::rows($engine, 'SELECT * FROM lone_old'));
        self::assertSame([[1, null], [2, 1]], self::rows($engine, 'SELECT id, up FROM q ORDER BY id'));
        self::assertSame([[2]], self::rows($engine, 'SELECT COUNT(*) FROM c'));
        self::assertForeignKeysWork($engine);
    }

    public function testRenamingIsAllOrNothing(): void
    {
        foreach ([
            'RENAME TABLE lone TO z, nobody TO y' => ["Table 'nobody' doesn't exist", 1146, '42S02'],
            'RENAME TABLE lone TO z, r TO C' => ["Table 'C' already exists", 1050, '42S01'],
        ] as $sql => [$message, $errno, $sqlState]) {
            $engine = self::family();
            try {
                $engine->query($sql);
                self::fail($sql);
            } catch (QueryException $e) {
                self::assertSame([$message, $errno, $sqlState], [$e->getMessage(), $e->errno, $e->sqlState]);
            }
            self::assertSame([[2]], self::rows($engine, 'SELECT COUNT(*) FROM lone'));
        }
    }

    public function testATemporaryTableIsRenamed(): void
    {
        // The index of suggestions of Omeka's AdvancedSearch module does this.
        $engine = self::family();
        $engine->query('CREATE TEMPORARY TABLE merged (id INT PRIMARY KEY AUTO_INCREMENT, word VARCHAR(9), UNIQUE (word))');
        $engine->query("INSERT INTO merged (word) VALUES ('a'), ('b')");
        $engine->query('CREATE TEMPORARY TABLE other (id INT)');

        // A table with the same name that is not temporary does not matter: the temporary one hides it.
        $engine->query('ALTER TABLE merged RENAME TO p');
        $engine->query("INSERT INTO p (word) VALUES ('c')");
        self::assertSame([[1, 'a'], [2, 'b'], [3, 'c']], self::rows($engine, 'SELECT id, word FROM p ORDER BY id'));
        foreach ([
            "INSERT INTO p (word) VALUES ('c')" => 1062,
            'SELECT 1 FROM merged' => 1146,
            'ALTER TABLE p RENAME TO Other' => 1050,
        ] as $sql => $errno) {
            try {
                $engine->query($sql);
                self::fail($sql);
            } catch (QueryException $e) {
                self::assertSame($errno, $e->errno, $sql);
            }
        }

        try {
            $engine->query('ALTER TABLE p RENAME TO other');
            self::fail('There is another one with that name.');
        } catch (QueryException $e) {
            self::assertSame("Table 'other' already exists", $e->getMessage());
        }

        // The next one finds the table that was there.
        $engine->query('ALTER TABLE p RENAME AS words');
        self::assertSame([[1, null], [2, 1]], self::rows($engine, 'SELECT id, up FROM p ORDER BY id'));
        self::assertSame([[3]], self::rows($engine, 'SELECT COUNT(*) FROM words'));
        self::assertForeignKeysWork($engine);
    }

    public function testARenameAmongOtherChangesIsRefused(): void
    {
        $engine = self::family();
        foreach (['ALTER TABLE lone ADD COLUMN x INT, RENAME TO alone', 'alter table lone add column x int, rename to alone'] as $sql) {
            try {
                $engine->query($sql);
                self::fail('The name would not change.');
            } catch (QueryException $e) {
                self::assertSame([1235, '42000'], [$e->errno, $e->sqlState]);
                self::assertStringContainsString('RENAME TO', $e->getMessage());
            }
        }
        self::assertSame([[1, 1], [2, 99]], self::rows($engine, 'SELECT * FROM lone'));
        $engine->query('ALTER TABLE lone RENAME INDEX nothing TO something');
    }

    public function testAColumnIsRenamed(): void
    {
        $engine = Engine::open(':memory:', ['translator' => MYSQL_SHIM_TRANSLATOR]);
        $engine->query("CREATE TABLE t (id INT AUTO_INCREMENT PRIMARY KEY, nom VARCHAR(20) NOT NULL DEFAULT 'a, b' COMMENT 'x', q INT, UNIQUE KEY k (nom), KEY two (q, nom))");
        $engine->query("INSERT INTO t (nom, q) VALUES ('uno', 1), ('dos', 2)");

        // FacturaScripts sends it like this when a plugin renames a column.
        $engine->query('ALTER TABLE t RENAME COLUMN nom TO nombre;');
        $engine->query('alter table `t` rename column `ID` to `the key`');
        $engine->query('ALTER TABLE t RENAME COLUMN q TO Q');
        $engine->query('INSERT INTO t (Q) VALUES (3)');

        $result = $engine->query('SELECT * FROM t ORDER BY 1');
        self::assertSame(['the key', 'nombre', 'Q'], $result->columns);
        self::assertSame([[1, 'uno', 1], [2, 'dos', 2], [3, 'a, b', 3]], $result->rows);
        // What MySQL 8.4 shows, except for the spaces in KEY.
        self::assertStringStartsWith(
            "CREATE TABLE `t` (\n  `the key` int NOT NULL AUTO_INCREMENT,\n  `nombre` varchar(20) NOT NULL DEFAULT 'a, b' COMMENT 'x',\n"
            . "  `Q` int DEFAULT NULL,\n  PRIMARY KEY (`the key`),\n  UNIQUE KEY `k` (`nombre`),\n  KEY `two` (`Q`, `nombre`)\n)",
            self::rows($engine, 'SHOW CREATE TABLE t')[0][1],
        );
    }

    public function testARenamedColumnKeepsWhatTheTableHad(): void
    {
        $engine = Engine::open(':memory:', ['translator' => MYSQL_SHIM_TRANSLATOR]);
        $engine->query("CREATE TABLE t (id INT PRIMARY KEY, a VARCHAR(5) COLLATE utf8mb4_bin, e ENUM('c\\\\d', 'z'), at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, UNIQUE KEY k (a))");
        $engine->query("INSERT INTO t VALUES (1, 'x', 'z', '2020-01-01'), (2, 'X', 'c\\\\d', '2020-01-01')");
        $types = 'SELECT COLUMN_TYPE, COLUMN_DEFAULT, EXTRA FROM information_schema.COLUMNS WHERE TABLE_NAME = \'t\' ORDER BY ORDINAL_POSITION';
        $before = self::rows($engine, $types);
        foreach (['a TO n', 'e TO f', 'at TO moment'] as $change) {
            $engine->query('ALTER TABLE t RENAME COLUMN ' . $change);
        }
        self::assertSame($before, self::rows($engine, $types));

        self::assertSame([[1]], self::rows($engine, "SELECT id FROM t WHERE n = 'x'"));
        self::assertSame([['n', 'utf8mb4_bin', 'UNI'], ['f', 'utf8mb4_0900_ai_ci', ''], ['moment', null, '']], self::rows(
            $engine,
            "SELECT COLUMN_NAME, COLLATION_NAME, COLUMN_KEY FROM information_schema.COLUMNS WHERE TABLE_NAME = 't' AND COLUMN_NAME <> 'id' ORDER BY ORDINAL_POSITION",
        ));
        $engine->query("UPDATE t SET f = 'z' WHERE id = 2");
        self::assertSame([[1]], self::rows($engine, "SELECT id FROM t WHERE moment = '2020-01-01 00:00:00'"));

        // The translator copies the table for this one, from its own records.
        $engine->query('ALTER TABLE t MODIFY COLUMN id BIGINT');
        self::assertSame([[1, 'x', 'z'], [2, 'X', 'z']], self::rows($engine, 'SELECT id, n, f FROM t ORDER BY id'));
        self::assertSame(['id', 'n', 'f', 'moment'], $engine->query('SELECT * FROM t')->columns);
    }

    public function testAColumnInAForeignKeyIsRenamed(): void
    {
        $engine = self::family();
        $engine->query('ALTER TABLE p RENAME COLUMN id TO pk');
        $engine->query('ALTER TABLE c RENAME COLUMN pid TO parent');

        self::assertStringContainsString(
            'CONSTRAINT `c_pid` FOREIGN KEY (`parent`) REFERENCES `p` (`pk`) ON DELETE CASCADE',
            self::rows($engine, 'SHOW CREATE TABLE c')[0][1],
        );
        self::assertStringContainsString('FOREIGN KEY (`up`) REFERENCES `p` (`pk`)', self::rows($engine, 'SHOW CREATE TABLE p')[0][1]);
        $engine->query('ALTER TABLE c MODIFY COLUMN id BIGINT NOT NULL');
        self::assertSame([[1, 1], [2, 2]], self::rows($engine, 'SELECT id, parent FROM c ORDER BY id'));
        self::assertForeignKeysWork($engine);
        $engine->query('DELETE FROM r');
        $engine->query('DELETE FROM p WHERE pk = 2');
        self::assertSame([[1, 1]], self::rows($engine, 'SELECT id, parent FROM c'));
    }

    public function testAColumnOfATemporaryTableIsRenamed(): void
    {
        $engine = self::family();
        $engine->query('CREATE TEMPORARY TABLE p (id INT PRIMARY KEY, word VARCHAR(9))');
        $engine->query("INSERT INTO p VALUES (7, 'a')");
        $engine->query('ALTER TABLE p RENAME COLUMN id TO num');
        self::assertSame(['num', 'word'], $engine->query('SELECT * FROM p')->columns);
        self::assertStringContainsString('`num` int', self::rows($engine, 'SHOW CREATE TABLE p')[0][1]);

        // The table that it hid is as it was.
        $engine->query('DROP TEMPORARY TABLE p');
        self::assertFamilyIsWhole($engine);
    }

    #[DataProvider('columnsThatAreNotRenamed')]
    public function testAColumnIsNotRenamed(string $sql, int $errno, string $message): void
    {
        $engine = self::family();
        $engine->query('CREATE TABLE checked (total INT, n INT, CONSTRAINT positive CHECK (total > 0), CONSTRAINT minimum CHECK (n > 0) NOT ENFORCED)');
        $engine->query('CREATE TABLE upper (Total INT, CONSTRAINT more CHECK (Total > 0))');
        $tables = static fn (): array => array_map(
            static fn (string $table): array => self::rows($engine, 'SHOW CREATE TABLE ' . $table),
            ['p', 'checked', 'upper'],
        );
        $before = $tables();
        try {
            $engine->query($sql);
            self::fail($sql);
        } catch (QueryException $e) {
            self::assertSame([$errno, $message], [$e->errno, $e->getMessage()]);
        }
        self::assertSame($before, $tables());
        self::assertFamilyIsWhole($engine);
    }

    /** @return iterable<string, array{string, int, string}> The errors are the ones of MySQL 8.4. */
    public static function columnsThatAreNotRenamed(): iterable
    {
        yield 'it does not exist' => ['ALTER TABLE p RENAME COLUMN nope TO x', 1054, "Unknown column 'nope' in 'p'"];
        yield 'the new name exists' => ['ALTER TABLE p RENAME COLUMN n TO UP', 1060, "Duplicate column name 'UP'"];
        yield 'the table does not exist' => ['ALTER TABLE nope RENAME COLUMN n TO x', 1146, "Table 'moodle.nope' doesn't exist"];
        yield 'the table is of the translator' => ['ALTER TABLE _wp_sqlite_mysql_information_schema_columns RENAME COLUMN COLUMN_COMMENT TO x', 1146, "Table 'moodle._wp_sqlite_mysql_information_schema_columns' doesn't exist"];
        yield 'the table is in another database' => ['ALTER TABLE `other`.p RENAME COLUMN n TO x', 1049, "Unknown database 'other'"];
        // MySQL takes this name.
        yield 'SQLite reserves the name' => ['ALTER TABLE lone RENAME COLUMN pid TO rowid', 1235, "A column cannot be renamed to 'rowid' in SQLite"];
        yield 'SQLite reserves the name, in another case' => ['ALTER TABLE lone RENAME COLUMN pid TO ROWID', 1235, "A column cannot be renamed to 'ROWID' in SQLite"];
        yield 'a disabled CHECK still uses it' => ['ALTER TABLE checked RENAME COLUMN n TO x', 3959, "Check constraint 'minimum' uses column 'n', hence column cannot be dropped or renamed."];
        yield 'a CHECK uses it' => ['ALTER TABLE checked RENAME COLUMN total TO x', 3959, "Check constraint 'positive' uses column 'total', hence column cannot be dropped or renamed."];
        yield 'a CHECK uses it, in quotes and another case' => ['ALTER TABLE checked RENAME COLUMN `TOTAL` TO x', 3959, "Check constraint 'positive' uses column 'TOTAL', hence column cannot be dropped or renamed."];
        yield 'a CHECK uses it, and writes it in another case' => ['ALTER TABLE upper RENAME COLUMN total TO x', 3959, "Check constraint 'more' uses column 'total', hence column cannot be dropped or renamed."];
    }

    public function testAColumnIsNotRenamedAfterUseInformationSchema(): void
    {
        $engine = self::family();
        $engine->query('USE information_schema');
        try {
            $engine->query('ALTER TABLE lone RENAME COLUMN pid TO x');
            self::fail('It is not a table of that database.');
        } catch (QueryException $e) {
            self::assertSame([1044, '42000'], [$e->errno, $e->sqlState]);
        }
    }

    /** @param list<string> $columns */
    #[DataProvider('columnsThatAreRenamed')]
    public function testAColumnThatNoCheckUsesIsRenamed(string $create, string $rename, array $columns): void
    {
        $engine = Engine::open(':memory:', ['translator' => MYSQL_SHIM_TRANSLATOR]);
        $engine->query('CREATE TABLE another (a INT, CONSTRAINT k CHECK (a > 0))');
        $engine->query('CREATE TABLE t ' . $create);
        $engine->query('ALTER TABLE ' . self::rows($engine, 'SELECT DATABASE()')[0][0] . '.t RENAME COLUMN ' . $rename);
        self::assertSame($columns, $engine->query('SELECT * FROM t')->columns);
        self::assertSame($columns, array_column(self::rows($engine, 'SHOW COLUMNS FROM t'), 0));
    }

    /** @return iterable<string, array{string, string, list<string>}> */
    public static function columnsThatAreRenamed(): iterable
    {
        yield 'part of a word' => ['(tot INT, total INT, CHECK (total > 0))', 'tot TO x', ['x', 'total']];
        yield 'part of a quoted name' => ['(a INT, `x a` INT, CHECK (`x a` > 0))', 'a TO n', ['n', 'x a']];
        yield 'in a string' => ["(a INT, b VARCHAR(9), CHECK (b <> 'it\\'s a \"b\"'))", 'a TO n', ['n', 'b']];
        yield 'a function' => ['(length INT, b VARCHAR(9), CHECK (LENGTH(b) > 1))', 'length TO n', ['n', 'b']];
        yield 'the CHECK of another table has the name of its key' => ['(a INT, UNIQUE KEY k (a))', 'a TO n', ['n']];
        yield 'only the case changes' => ['(a INT, CHECK (a > 0))', 'a TO A', ['A']];
        yield 'a backquote' => ['(`x``y` INT, b INT)', '`x``y` TO `z``w`', ['z`w', 'b']];
    }

    public function testTheVerbsItHandles(): void
    {
        foreach (['CREATE', 'ALTER', 'DROP', 'TRUNCATE', 'RENAME', 'OPTIMIZE', 'REPAIR', 'ANALYZE', 'CHECK'] as $verb) {
            self::assertTrue(SchemaChanges::handles($verb), $verb);
        }
        self::assertFalse(SchemaChanges::handles('INSERT'));
        self::assertFalse(SchemaChanges::handles('SHOW'));
    }

    public function testAGeneratedColumnIsRefused(): void
    {
        $engine = self::family();
        foreach ([
            'CREATE TABLE g (a INT, b INT GENERATED ALWAYS AS (a * 2) STORED)', 'CREATE TABLE g (a INT, b INT AS (a + 1))',
            'create table g (a int, b int as (a + 1))',
            'ALTER TABLE parent ADD COLUMN g INT AS (id + 1) VIRTUAL',
        ] as $sql) {
            try {
                $engine->query($sql);
                self::fail($sql);
            } catch (QueryException $e) {
                self::assertSame([1235, '42000'], [$e->errno, $e->sqlState], $sql);
            }
        }
        // AS and a parenthesis, and nothing generated.
        $engine->query('CREATE TABLE g AS (SELECT 1 AS a)');
        self::assertSame([['1']], array_map(static fn (array $row): array => array_map(strval(...), $row), self::rows($engine, 'SELECT a FROM g')));
    }

    public function testTheColumnsOfATableTakeItsCollation(): void
    {
        $engine = Engine::open(':memory:', ['translator' => MYSQL_SHIM_TRANSLATOR]);
        $engine->query('CREATE TABLE c (a VARCHAR(9), b VARCHAR(9) COLLATE utf8mb4_unicode_ci, d VARCHAR(9) CHARACTER SET utf8mb4) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
        $engine->query('ALTER TABLE c ADD COLUMN e VARCHAR(9)');
        $engine->query("INSERT INTO c VALUES ('x', 'x', 'x', 'x')");
        // The one of the first column is not the one of the table.
        $engine->query('CREATE TABLE d (a VARCHAR(9) COLLATE utf8mb4_bin, b VARCHAR(9))');
        $engine->query("INSERT INTO d VALUES ('x', 'x')");

        self::assertSame([[0, 1, 1, 0]], self::rows($engine, "SELECT a = 'X', b = 'X', d = 'X', e = 'X' FROM c"));
        self::assertSame([[0, 1]], self::rows($engine, "SELECT a = 'X', b = 'X' FROM d"));
        $collations = self::rows($engine, "SELECT COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_NAME = 'c' ORDER BY ORDINAL_POSITION");
        self::assertSame(['utf8mb4_bin', 'utf8mb4_unicode_ci', 'utf8mb4_bin'], [$collations[0][0], $collations[1][0], $collations[3][0]]);
    }
}
