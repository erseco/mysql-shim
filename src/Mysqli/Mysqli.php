<?php

declare(strict_types=1);

namespace MysqlSqliteBridge\Mysqli;

use MysqlSqliteBridge\Engine;
use MysqlSqliteBridge\QueryException;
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

    /**
     * @var array{translator?: string, pragmas?: list<string>, mysql_collations?: bool, passthrough?: bool, sql_mode?: string|null}
     *      More options of Engine::open() for every connection. The application writes "new mysqli(…)", so the host
     *      sets them before, where it loads mysqli.php. The ones that this class sets stay as they are.
     */
    public static array $options = [];

    /** The version that MySQL writes as 8.4.0. */
    public int $server_version = 80400;
    public int $connect_errno = 0;
    public ?string $connect_error = null;

    private Connection $connection;

    /** @var list<list<string>> The batches of each statement of a long script that has not run yet. */
    private array $pending = [];

    /**
     * @param string|null $hostname Path of the SQLite file: there is no server to name, nor to take the user.
     */
    public function __construct(
        ?string $hostname = null,
        ?string $username = null,
        ?string $password = null,
        ?string $database = null,
        ?int $port = null,
        ?string $socket = null,
    ) {
        $version = '8.4.0';
        try {
            $engine = Engine::open((string) $hostname, [
                'database' => (string) $database === '' ? 'app' : $database,
                'mysql_version' => $this->server_version,
                'variables' => ['version' => $version],
            ] + self::$options);
        } catch (\PDOException|QueryException $e) {
            // What the extension says of a server that does not answer. Like there, the object is of no use.
            $this->connect_errno = $e instanceof QueryException ? $e->errno : 2002;
            $this->connect_error = $e->getMessage();

            return;
        }
        $this->connection = new Connection($engine, $version . '-sqlite');
    }

    /**
     * Does nothing: a statement that is not in a transaction is always committed. FacturaScripts turns it
     * off, but opens and commits its own transactions. Without autocommit, every SELECT would open one as
     * well, and keep the other processes from writing.
     */
    public function autocommit(bool $enable): bool
    {
        return true;
    }

    public function query(string $sql, int $mode = Connection::STORE_RESULT): Result|bool
    {
        $this->pending = [];

        return $this->connection->query($sql, $mode);
    }

    public function close(): bool
    {
        $this->pending = [];

        return $this->connection->close();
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
        // A table-free SELECT leaves the transaction closed even after SET autocommit = 0.
        if (!$db->engine()->inTransaction()) {
            $mode = $db->query('SELECT @@autocommit');
            if (!$mode || ($mode->fetch_column() === '0' && !$db->query('START TRANSACTION'))) {
                return false;
            }
        }
        [$start, $undo, $end] = $db->engine()->inTransaction()
            ? ['SAVEPOINT bridge_batch', 'ROLLBACK TO SAVEPOINT bridge_batch', 'RELEASE SAVEPOINT bridge_batch']
            : ['START TRANSACTION', 'ROLLBACK', 'COMMIT'];
        $lastId = static fn (string $set = ''): int => (int) $db->query("SELECT LAST_INSERT_ID($set) AS id")->fetch_assoc()['id'];
        $previous = $lastId();
        // Another process may be writing.
        if ($db->query($start) === false) {
            return false;
        }
        $lastId('0');
        $rows = $id = $generated = 0;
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
            // The first one that was generated, or the last one of the rows.
            if ($generated === 0) {
                $id = $db->insert_id;
                $generated = $lastId();
            }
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
        if (in_array(strtolower($name), ['real_query', 'begin_transaction', 'commit', 'rollback'], true)) {
            $this->pending = [];
        }

        return $this->connection->$name(...$arguments);
    }
}
