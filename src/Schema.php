<?php

declare(strict_types=1);

namespace MysqlShim;

/**
 * What the rewriter and the engine need to know about the columns of a table.
 *
 * There are two sources. SQLite knows how a column is stored, and answers at once. The
 * MySQL type is in the translator's own tables, so asking for it loads the translator.
 */
final class Schema
{
    /** How many answers to keep. An installation asks for the same few again and again. */
    private const ANSWERS = 32;

    /** The tables of information_schema that only change with the ones they describe. The others count rows. */
    private const DESCRIPTIONS = '(?:FROM|JOIN)\s+`?information_schema`?\s*\.\s*`?(?:COLUMNS|STATISTICS|KEY_COLUMN_USAGE|TABLE_CONSTRAINTS|REFERENTIAL_CONSTRAINTS)\b';

    /** @var array<string, array<string, string>> */
    private array $storage = [];
    /** @var array<string, array<string, array{type: string, scale: int, extra: string}>> */
    private array $columns = [];
    /** @var array<string, array<string, array{type: string, scale: int, extra: string}>> */
    private array $types = [];
    /** @var array<string, array<string, true>> */
    private array $binary = [];
    /** @var array{date: array<string, true>, text: array<string, true>, binary: array<string, true>, number: array<string, true>, bytes: array<string, true>}|null */
    private ?array $names = null;
    /** @var array<string, Result> The last answers about the tables, the oldest first. */
    private array $answers = [];
    private int $version = -1;
    private ?\PDOStatement $askVersion = null;
    /** Whether a value that does not fit its column is an error. The engine keeps it up to date. */
    public bool $strict = true;
    /** Whether a date may have a month or a day that is zero. The engine keeps it up to date too. */
    public bool $zeroInDate = false;

    /**
     * @param \Closure(string): list<array{0: mixed, 1: mixed, 2: mixed, 3: mixed}> $describe
     *        Gives the name, MySQL type, scale and extra attributes of each column of a table.
     */
    public function __construct(private readonly \PDO $pdo, private readonly \Closure $describe) {}

    /** How SQLite stores a column: TEXT, INTEGER, REAL or BLOB. Null when there is no such column. */
    public function storage(string $table, string $column): ?string
    {
        return $this->stored($table)[strtolower($column)] ?? null;
    }

    /** @return array<string, string> The same for all the columns of a table, in their order. */
    public function stored(string $table): array
    {
        if (!isset($this->storage[$table])) {
            $types = $this->pdo->query('PRAGMA table_info("' . str_replace('"', '""', $table) . '")')->fetchAll(\PDO::FETCH_NUM);
            $this->storage[$table] = array_change_key_case(array_column($types, 2, 1));
        }

        return $this->storage[$table];
    }

    /**
     * The MySQL type of a column, in lower case, also of a temporary table. Null when there is no such column.
     *
     * It reads the translator's own tables without loading it, because a comparison may need it.
     */
    public function type(string $table, string $column): ?string
    {
        return $this->described($table)[strtolower($column)]['type'] ?? null;
    }

    /** The digits after the point of a column with exact numbers, -1 for a FLOAT or a DOUBLE, and null for any other type. */
    public function scale(string $table, string $column): ?int
    {
        $definition = $this->described($table)[strtolower($column)] ?? ['type' => '', 'scale' => 0];

        return match ($definition['type']) {
            'decimal', 'tinyint', 'smallint', 'mediumint', 'int', 'bigint' => $definition['scale'],
            'float', 'double' => -1,
            default => null,
        };
    }

    /** @return array<string, array{type: string, scale: int, extra: string}> */
    private function described(string $table): array
    {
        return $this->types[$table] ??= ($this->isTemporary($table) ? null : $this->records('main._wp_sqlite_mysql_information_schema_columns', $table))
            ?? $this->columns($table);
    }

    /**
     * Whether some table has a column of a kind with one of these names. True when it is not known.
     *
     * @param 'date'|'text'|'binary'|'number'|'bytes'|'double'|'fixed' $kind  A date or a time; what is not a number; what has a binary collation; a number; a BLOB; a DOUBLE; one with a number of decimals.
     * @param list<string>                            $names In lower case.
     */
    public function has(string $kind, array $names): bool
    {
        $this->refresh();
        if ($this->names === null) {
            $found = ['date' => [], 'text' => [], 'binary' => [], 'number' => [], 'bytes' => [], 'double' => [], 'fixed' => []];
            foreach (['main._wp_sqlite_mysql_information_schema_columns', 'temp._wp_sqlite_mysql_information_schema_tmp_columns'] as $i => $from) {
                try {
                    $columns = $this->pdo->query("SELECT DISTINCT LOWER(column_name), CASE WHEN data_type IN ('date', 'datetime', 'timestamp', 'time') THEN 'date'"
                        . " WHEN data_type IN ('tinyint', 'smallint', 'mediumint', 'int', 'bigint', 'decimal', 'float', 'double') THEN 'number'"
                        . " WHEN data_type IN ('binary', 'varbinary', 'tinyblob', 'blob', 'mediumblob', 'longblob')"
                        . " OR data_type LIKE 'geom%' OR data_type LIKE '%point' OR data_type LIKE '%linestring' OR data_type LIKE '%polygon' THEN 'bytes' ELSE 'text' END,"
                        . " collation_name LIKE '%\\_bin' ESCAPE '\\', data_type IN ('float', 'double'), numeric_scale IS NOT NULL FROM $from")->fetchAll(\PDO::FETCH_NUM);
                } catch (\PDOException) {
                    if ($i === 0) {
                        // The translator has not made its tables yet.
                        return true;
                    }
                    continue;
                }
                foreach ($columns as [$name, $type, $isBinary, $isDouble, $isFixed]) {
                    $found[$type][$name] = true;
                    if ($isDouble) {
                        $found['double'][$name] = true;
                    }
                    if ($isDouble && $isFixed) {
                        $found['fixed'][$name] = true;
                    }
                    if ($isBinary) {
                        $found['binary'][$name] = true;
                    }
                }
            }
            $this->names = $found;
        }

        return array_intersect_key(array_flip($names), $this->names[$kind]) !== [];
    }

    /**
     * What the translator wrote about the columns of a table.
     *
     * @return array<string, array{type: string, scale: int, extra: string}>|null Null when it has not made its tables yet.
     */
    private function records(string $from, string $table): ?array
    {
        try {
            return self::byName($this->pdo->query(
                "SELECT column_name, data_type, numeric_scale, extra FROM $from WHERE table_name = " . $this->pdo->quote($table) . ' COLLATE NOCASE ORDER BY ordinal_position',
            )->fetchAll(\PDO::FETCH_NUM));
        } catch (\PDOException) {
            return null;
        }
    }

    /**
     * @param list<array{0: mixed, 1: mixed, 2: mixed, 3: mixed}> $columns
     *
     * @return array<string, array{type: string, scale: int, extra: string}>
     */
    private static function byName(array $columns): array
    {
        $byName = [];
        foreach ($columns as [$name, $type, $scale, $extra]) {
            $byName[strtolower((string) $name)] = [
                'type' => strtolower((string) $type),
                'scale' => (int) $scale,
                'extra' => strtolower((string) $extra),
            ];
        }

        return $byName;
    }

    /**
     * Whether a text column was declared with a binary collation, which tells "a" from "A".
     * It is in the definition that SQLite keeps.
     */
    public function isBinary(string $table, string $column): bool
    {
        if (!isset($this->binary[$table])) {
            $definition = $this->pdo->query(
                'SELECT sql FROM (SELECT sql, name, type, 0 AS n FROM sqlite_temp_master UNION ALL SELECT sql, name, type, 1 FROM sqlite_master)'
                . " WHERE type = 'table' AND name = " . $this->pdo->quote($table) . ' COLLATE NOCASE ORDER BY n LIMIT 1',
            )->fetchColumn();
            preg_match_all('~^\s*[`"]([^`"]+)[`"]\s+TEXT\b[^\n]*?\sCOLLATE\s+BINARY\b~mi', (string) $definition, $columns);
            $this->binary[$table] = array_change_key_case(array_fill_keys($columns[1], true));
        }

        return isset($this->binary[$table][strtolower($column)]);
    }

    /**
     * The columns of a table in their order, by name in lower case.
     *
     * @return array<string, array{type: string, scale: int, extra: string}> Empty for a table that is unknown.
     */
    public function columns(string $table): array
    {
        // What describes a table does not know the temporary one that hides it.
        return $this->columns[$table] ??= $this->isTemporary($table)
            ? $this->records('temp._wp_sqlite_mysql_information_schema_tmp_columns', $table) ?? []
            : self::byName(($this->describe)($table));
    }

    private function isTemporary(string $table): bool
    {
        return $this->pdo->query("SELECT 1 FROM sqlite_temp_master WHERE type = 'table' AND name = " . $this->pdo->quote($table) . ' COLLATE NOCASE')->fetchColumn() !== false;
    }

    /** Whether a statement asks what the tables are like, and for nothing else. */
    public static function describes(string $skeleton): bool
    {
        if (preg_match('~^\s*(?:SHOW\s+(?:FULL\s+)?(?:COLUMNS|FIELDS|INDEX|INDEXES|KEYS|TABLES)|DESC|DESCRIBE)\b~i', $skeleton) === 1) {
            return true;
        }

        return preg_match('~^\s*SELECT\b(?>[^@(]|\((?!\s*SELECT\b)|(?<=IN)\()*+$~i', $skeleton) === 1
            && ($sources = preg_match_all('~\b' . self::DESCRIPTIONS . '~i', $skeleton)) > 0
            && $sources === preg_match_all('~\b(?:FROM|JOIN)\b~i', $skeleton)
            // Another table after a comma, or a function whose value changes.
            && preg_match('~\bFROM\b(?:(?!\b(?:WHERE|GROUP|HAVING|ORDER|LIMIT)\b)[^,])*+,|\b(?!(?:IN|AND|OR|NOT|WHERE|ON|DATABASE|SCHEMA|COUNT|MIN|MAX|LOWER|UPPER|CONCAT|GROUP_CONCAT|IF|IFNULL|COALESCE)\b)\w+\s*\(~i', $skeleton) !== 1;
    }

    /**
     * The answer to a statement that describes tables, which stays the same until one of them changes.
     *
     * @param \Closure(): Result $ask
     */
    public function remember(string $sql, \Closure $ask): Result
    {
        $answer = $this->refresh() ? $this->answers[$sql] ?? null : null;
        unset($this->answers[$sql]);
        $answer ??= $ask();
        if (count($this->answers) >= self::ANSWERS) {
            unset($this->answers[array_key_first($this->answers)]);
        }

        return $this->answers[$sql] = $answer;
    }

    /**
     * Forget everything if another connection has changed a table.
     *
     * @return bool False when it cannot be known.
     */
    public function refresh(): bool
    {
        try {
            $this->askVersion ??= $this->pdo->prepare('PRAGMA main.schema_version');
            $this->askVersion->execute();
            $version = (int) $this->askVersion->fetchColumn();
            // An open statement does not let SQLite drop a table.
            $this->askVersion->closeCursor();
        } catch (\PDOException) {
            // The database is locked: the statement itself will say so.
            return false;
        }
        if ($version !== $this->version) {
            $this->forget();
            $this->version = $version;
        }

        return true;
    }

    /** Forget everything: a statement may have changed a table. */
    public function forget(): void
    {
        $this->storage = [];
        $this->columns = [];
        $this->types = [];
        $this->binary = [];
        $this->names = null;
        $this->answers = [];
    }
}
