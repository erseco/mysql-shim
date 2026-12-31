<?php

declare(strict_types=1);

namespace MysqlSqliteBridge;

/**
 * A statement failed. Carries what a MySQL client would see.
 */
final class QueryException extends \RuntimeException
{
    private const CONSTRAINTS = [
        'UNIQUE constraint failed' => 1062,
        'PRIMARY KEY constraint failed' => 1062,
        'NOT NULL constraint failed' => 1048,
        'FOREIGN KEY constraint failed' => 1451,
    ];

    /** Other messages of SQLite and of the translator, with the MySQL number and state. */
    private const MESSAGES = [
        'no such column' => [1054, '42S22'],
        'Unknown column' => [1054, '42S22'],
        'ambiguous column name' => [1052, '23000'],
        'no such function' => [1305, '42000'],
        'no such index' => [1091, '42000'],
        "Column count doesn't match" => [1136, '21S01'],
        'number of result columns' => [1222, '21000'],
        'sub-select returns' => [1241, '21000'],
        'misuse of aggregate' => [1111, 'HY000'],
        'syntax error' => [1064, '42000'],
        'unrecognized token' => [1064, '42000'],
        'Failed to parse the MySQL query' => [1064, '42000'],
        'cannot store' => [1366, 'HY000'],
        'database or disk is full' => [1114, 'HY000'],
        'database is locked' => [1205, 'HY000'],
        "Can't initialize the collation" => [2019, 'HY000'],
        'Invalid GIS data' => [3037, '22023'],
        'Unknown GIS error' => [3035, 'HY000'],
        'geometries of different srids' => [3033, 'HY000'],
        'SRID value is out of range' => [1690, '22003'],
        'contains a geometry with longitude' => [3731, '22S02'],
        'contains a geometry with latitude' => [3732, '22S03'],
        'Incorrect arguments to' => [1210, 'HY000'],
        "doesn't yet support" => [1235, '42000'],
        'wrong number of arguments' => [1582, '42000'],
        'readonly database' => [1290, 'HY000'],
        'Incorrect date value' => [1292, '22007'],
        'Incorrect datetime value' => [1292, '22007'],
        'Incorrect timestamp value' => [1292, '22007'],
        'Incorrect time value' => [1292, '22007'],
        // What ColumnLimits::refused() says.
        'Data too long for column' => [1406, '22001'],
        'Out of range value for column' => [1264, '22003'],
    ];

    public function __construct(
        string $message,
        public readonly string $sqlState = 'HY000',
        public readonly int $errno = 1105,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    /**
     * @param string $verb The first word of the statement. SQLite does not say which side of a
     *                     foreign key is wrong: deleting breaks the parent's, and writing the child's.
     */
    public static function from(\PDOException $e, string $verb = 'DELETE'): self
    {
        for ($cause = $e->getPrevious(); $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof self) {
                // A function of the engine threw it while the translator ran the statement, and the translator wrapped it.
                return $cause;
            }
        }
        $info = $e->errorInfo;
        $message = isset($info[2]) ? (string) $info[2] : $e->getMessage();
        $message = ColumnLimits::refused($message) ?? $message;
        $errno = isset($info[1]) ? (int) $info[1] : 1105;

        // SQLite reports every broken constraint as error 19. Give the MySQL number,
        // which is what database layers use to tell the cases apart.
        if ($errno === 19 && str_starts_with($message, 'CHECK constraint failed: ')) {
            $name = substr($message, strlen('CHECK constraint failed: '));

            return new self("Check constraint '$name' is violated.", 'HY000', 3819, $e);
        }
        foreach (self::CONSTRAINTS as $text => $mysql) {
            if ($errno === 19 && str_contains($message, $text)) {
                $errno = $mysql === 1451 && $verb !== 'DELETE' ? 1452 : $mysql;
            }
        }

        foreach (self::MESSAGES as $text => [$mysql, $sqlState]) {
            if (str_contains($message, $text)) {
                return new self($message, $sqlState, $mysql, $e);
            }
        }

        return new self($message, isset($info[0]) ? (string) $info[0] : 'HY000', $errno, $e);
    }
}
