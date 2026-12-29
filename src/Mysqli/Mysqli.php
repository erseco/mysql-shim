<?php

declare(strict_types=1);

namespace MysqlSqliteBridge\Mysqli;

use MysqlSqliteBridge\Engine;
use MysqlSqliteBridge\SqlScanner;

/**
 * What mysqli.php gives to a PHP without the extension as the global mysqli class.
 *
 * Every property and method that is not here belongs to the connection, which
 * works like mysqli with exceptions off.
 *
 * @mixin Connection
 */
final class Mysqli
{
    /** Longer INSERT statements are run in batches of about this many bytes. */
    private const BATCH_BYTES = 32768;

    private readonly Connection $connection;

    /** @var list<list<string>> The batches of each statement of a long script that has not run yet. */
    private array $pending = [];

    /**
     * @param string $hostname Path of the SQLite file: there is no server to name, nor to take the user.
     */
    public function __construct(
        string $hostname,
        string $username = '',
        string $password = '',
        string $database = '',
        int $port = 0,
    ) {
        $version = '8.4.0';
        $engine = Engine::open($hostname, [
            'database' => $database,
            'mysql_version' => 80400,
            'variables' => ['version' => $version],
        ]);
        $this->connection = new Connection($engine, $version . '-sqlite');
    }

    /**
     * Does nothing. FacturaScripts turns it off, and then opens and commits its own
     * transactions: without autocommit, every SELECT would open one as well.
     */
    public function autocommit(bool $enable): bool
    {
        return true;
    }

    /**
     * Seeds such as the cities are one INSERT with thousands of rows. Parsing it
     * whole takes a lot of memory, so it is run in batches.
     */
    public function multi_query(string $sql): bool
    {
        $this->pending = strlen($sql) > self::BATCH_BYTES
            ? array_map(self::batches(...), SqlScanner::split($sql))
            : [];

        return $this->pending === [] ? $this->connection->multi_query($sql) : $this->next_result();
    }

    public function more_results(): bool
    {
        return $this->pending !== [] || $this->connection->more_results();
    }

    public function next_result(): bool
    {
        if ($this->pending === []) {
            return $this->connection->next_result();
        }
        $batches = array_shift($this->pending);
        $done = count($batches) === 1 ? $this->connection->multi_query($batches[0]) : $this->runBatches($batches);
        if (!$done) {
            // Like the server, give up on the statements after the one that failed.
            $this->pending = [];
        }

        return $done;
    }

    /**
     * The batches are one statement for the caller: all of its rows go in, or none.
     *
     * @param non-empty-list<string> $batches
     */
    private function runBatches(array $batches): bool
    {
        $db = $this->connection;
        [$start, $undo, $end] = $db->engine()->inTransaction()
            ? ['SAVEPOINT bridge_batch', 'ROLLBACK TO SAVEPOINT bridge_batch', 'RELEASE SAVEPOINT bridge_batch']
            : ['START TRANSACTION', 'ROLLBACK', 'COMMIT'];
        $lastId = static fn (string $set = ''): int => (int) $db->query("SELECT LAST_INSERT_ID($set) AS id")->fetch_assoc()['id'];
        $previous = $lastId();
        $lastId('0');
        $rows = $id = $generated = 0;
        $db->query($start);
        foreach ($batches as $batch) {
            if ($db->query($batch) === false) {
                $failure = [$db->error, $db->errno, $db->sqlstate];
                $db->query($undo);
                $lastId((string) $previous);
                [$db->error, $db->errno, $db->sqlstate] = $failure;
                $db->affected_rows = -1;

                return false;
            }
            $rows += $db->affected_rows;
            $id = $id ?: $db->insert_id;
            $generated = $generated ?: $lastId();
        }
        // The first generated id, or the one there was when the rows bring their own.
        $lastId((string) ($generated ?: $previous));
        if ($db->query($end) === false) {
            return false;
        }
        $db->affected_rows = $rows;
        $db->insert_id = $id;

        return true;
    }

    /**
     * @return non-empty-list<string> The statement itself unless it is INSERT … VALUES with
     *                                plain rows and, after them, at most ON DUPLICATE KEY UPDATE.
     */
    private static function batches(string $sql): array
    {
        $string = "'(?:[^'\\\\]|\\\\.|'')*+'";
        $row = '~\G\s*+(\((?:[^()\'"`#/-]|-(?!-)|' . $string . ')*+\))\s*+(,|$|(?=ON\s+DUPLICATE\s+KEY\s+UPDATE\s))~si';
        if (
            strlen($sql) <= self::BATCH_BYTES
            || preg_match('~^INSERT\s+(?:IGNORE\s+)?INTO\s+[^\s(]+\s*(?:\([^()]*\)\s*)?VALUES~i', $sql, $head) !== 1
        ) {
            return [$sql];
        }

        $batches = [];
        $rows = '';
        $offset = strlen($head[0]);
        do {
            if (preg_match($row, $sql, $match, 0, $offset) !== 1) {
                // An expression, or something else after the rows: leave the statement alone.
                return [$sql];
            }
            $offset += strlen($match[0]);
            $rows .= ($rows === '' ? ' ' : ',') . $match[1];
            if ($match[2] === '' || strlen($rows) > self::BATCH_BYTES) {
                $batches[] = $head[0] . $rows;
                $rows = '';
            }
        } while ($match[2] !== '');
        $upsert = substr($sql, $offset);

        return $upsert === '' ? $batches : array_map(static fn (string $batch): string => "$batch $upsert", $batches);
    }

    /** Null and numbers are accepted, as the extension does. */
    public function escape_string(?string $string): string
    {
        return $this->connection->real_escape_string((string) $string);
    }

    public function real_escape_string(?string $string): string
    {
        return $this->escape_string($string);
    }

    public function __get(string $name): mixed
    {
        return $this->connection->$name;
    }

    public function __isset(string $name): bool
    {
        return isset($this->connection->$name);
    }

    public function __call(string $name, array $arguments): mixed
    {
        return $this->connection->$name(...$arguments);
    }
}
