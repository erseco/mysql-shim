<?php

declare(strict_types=1);

// An isolated request without the portable implementation installed.
try {
    mysql_sqlite_bridge_open('sqlite::memory:', 3);
    throw new RuntimeException('Unexpected registration without the PHP callbacks');
} catch (Error $error) {
    if (!str_contains($error->getMessage(), 'Missing bridge callback')) {
        throw $error;
    }
}

final class FailingCallbacks
{
    public static function fold(string $value): string
    {
        throw new DomainException('Callback failed');
    }

    public static function lower(string $value): string
    {
        throw new DomainException('Callback failed');
    }

    public static function upper(string $value): string
    {
        throw new DomainException('Callback failed');
    }

    public static function soundex(string $value): string
    {
        throw new DomainException('Callback failed');
    }
}

class_alias(FailingCallbacks::class, MysqlShim\Accents::class);
class_alias(FailingCallbacks::class, MysqlShim\Functions::class);
$pdo = mysql_sqlite_bridge_open('sqlite::memory:', 3);
$pdo->exec('CREATE TABLE t(value TEXT)');
foreach (["INSERT INTO t SELECT lower('é')", "SELECT 'é' = 'e' COLLATE mysql_fold"] as $sql) {
    try {
        $pdo->query($sql);
        throw new RuntimeException('Callback exception lost');
    } catch (DomainException $error) {
        if ($error->getMessage() !== 'Callback failed') {
            throw $error;
        }
    }
    if ($pdo->query('SELECT COUNT(*) FROM t')->fetchColumn() !== 0) {
        throw new RuntimeException('A failed callback changed the table');
    }
}
if (mysql_sqlite_bridge_stats()['connections'] !== 1) {
    throw new RuntimeException('Failed initialization changed the next connection');
}
