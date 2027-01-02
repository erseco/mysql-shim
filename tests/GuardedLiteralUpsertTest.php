<?php

declare(strict_types=1);

namespace MysqlSqliteBridge\Tests;

use MysqlSqliteBridge\Engine;
use MysqlSqliteBridge\QueryException;
use PHPUnit\Framework\TestCase;

final class GuardedLiteralUpsertTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        $this->path = (string) tempnam(sys_get_temp_dir(), 'guarded-upsert');
        $db = $this->fresh();
        $db->query('CREATE TABLE labels (k VARCHAR(24) COLLATE utf8mb4_unicode_ci PRIMARY KEY, label VARCHAR(8), n INT, payload LONGBLOB NOT NULL)');
        $db->query("INSERT INTO labels (k, label, n, payload) VALUES ('CAFÉ', 'One', 1, 'a')");
    }

    protected function tearDown(): void
    {
        unlink($this->path);
    }

    private function fresh(array $options = []): Engine
    {
        return Engine::open($this->path, $options + ['mysql_collations' => true]);
    }

    private function sql(string $key, string $label): string
    {
        return "INSERT INTO labels (k, label, n, payload) VALUES ('$key', '$label', 2, 'b') ON DUPLICATE KEY UPDATE label='$label', n=2, payload='b'";
    }

    public function testEquivalentKeysAndRowsWithAndWithoutFoundRows(): void
    {
        foreach ([false, true] as $i => $found) {
            $db = $this->fresh(['found_rows' => $found]);
            $value = $found ? 'two' : 'Two';
            $changed = $db->query($this->sql('cafe ', $value));
            self::assertSame([2, 0], [$changed->affectedRows, $changed->insertId]);
            self::assertSame((int) $found, $db->query($this->sql('Café', $value))->affectedRows);
            self::assertSame(1, $db->query($this->sql('New' . $i, $value))->affectedRows);
            self::assertSame([['CAFÉ', $value, 2, 'b']], $db->query("SELECT k, label, n, payload FROM labels WHERE k='CAFE'")->rows);
            self::assertSame(['direct' => 4, 'translated' => 0, 'canned' => 0], $db->stats());
            self::assertFalse($db->inTransaction());
        }
    }

    public function testReopenWithoutTheOptionLearnsTheStoredCollation(): void
    {
        $db = $this->fresh(['mysql_collations' => false]);
        self::assertSame(2, $db->query($this->sql('Cafe', 'New'))->affectedRows);
        self::assertSame([['CAFÉ', 'New']], $db->query('SELECT k, label FROM labels')->rows);
        self::assertSame(2, $db->stats()['direct']);
    }

    public function testFailedUpdatePreservesTheRowAndError(): void
    {
        $db = $this->fresh();
        try {
            $db->query($this->sql('cafe', 'much too long'));
            self::fail('Oversized update was accepted.');
        } catch (QueryException $error) {
            self::assertSame([1406, '22001'], [$error->errno, $error->sqlState]);
        }
        self::assertSame([['CAFÉ', 'One']], $db->query('SELECT k, label FROM labels')->rows);
        self::assertFalse($db->inTransaction());
    }

    public function testComparatorFailureRollsBackBeforeReturning(): void
    {
        $db = $this->fresh();
        // Keep the connection private, as Engine::pdo() switches off the direct upsert.
        $pdo = (fn () => $this->pdo)->call($db);
        $guarded = false;
        $fail = static function () use (&$guarded, $db): int {
            $guarded = (fn () => $this->writing)->call($db);
            throw new \RuntimeException('comparison interrupted');
        };
        $pdo instanceof \Pdo\Sqlite ? $pdo->createCollation('mysql_unicode_ci', $fail) : $pdo->sqliteCreateCollation('mysql_unicode_ci', $fail);
        $failed = false;
        try {
            $db->query($this->sql('cafe', 'Changed'));
        } catch (\Throwable) {
            $failed = true;
        }
        self::assertTrue($guarded);
        self::assertTrue($failed);
        self::assertFalse($db->inTransaction());
        $other = $this->fresh();
        self::assertSame([['CAFÉ', 'One', 1, 'a']], $other->query('SELECT k, label, n, payload FROM labels')->rows);
        self::assertSame('ok', $other->pdo()->query('PRAGMA integrity_check')->fetchColumn());
    }

    public function testFallbackStillHonoursExplicitSqlModeAndExposedPdo(): void
    {
        foreach ([['sql_mode' => ''], ['passthrough' => false], []] as $options) {
            $db = $this->fresh($options);
            if ($options === []) {
                $db->pdo();
            }
            $db->query($this->sql('cafe', 'Changed'));
            self::assertSame(1, $db->stats()['translated']);
        }
    }
}
