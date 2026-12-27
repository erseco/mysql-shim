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

    /** Where the translator writes about the tables, and about the temporary ones once there is one. */
    private const SAVED = 'main._wp_sqlite_mysql_information_schema_';
    private const SAVED_TEMPORARY = 'temp._wp_sqlite_mysql_information_schema_tmp_';

    /** The columns of some tables there. All have the same schema, and without it SQLite does not use the index. */
    private const COLUMNS = '%1$scolumns WHERE table_schema = (SELECT table_schema FROM %1$scolumns LIMIT 1) AND table_name IN (%2$s)';

    /** The tables of information_schema that only change with the ones they describe. The others count rows. */
    private const DESCRIPTIONS = '(?:FROM|JOIN)\s+`?information_schema`?\s*\.\s*`?(?:COLUMNS|STATISTICS|KEY_COLUMN_USAGE|TABLE_CONSTRAINTS|REFERENTIAL_CONSTRAINTS)\b';

    /** @var array<string, array<string, string>> */
    private array $storage = [];
    /** @var array<string, array<string, array{type: string, scale: int|null, extra: string}>> */
    private array $columns = [];
    /** @var array<string, array<string, array{type: string, scale: int|null, extra: string}>> */
    private array $types = [];
    /** @var array<string, array<string, true>> */
    private array $binary = [];
    /** @var list<string> The constants above that there are tables for. */
    private array $saved = [];
    /** @var array<string, int>|null All the tables, by name in lower case. */
    private ?array $tables = null;
    /** @var array<string, int> What the statement may name and the translator does not know, or not all of it, by name in lower case. */
    private array $strangers = [];
    /** Whether others may make tables on this connection. */
    private bool $isShared = false;
    /** Whether has() could read what it needed for the last statement. */
    public bool $isKnown = true;
    /** @var array<string, array<string, array<string, true>>> The columns of a table by kind: see has(). */
    private array $kinds = [];
    /** The statement that has() is asked about. */
    private string $statement = '';
    /** @var array<string, array<string, true>>|null The columns of all its tables, by kind. */
    private ?array $names = null;
    /** @var array<string, string> What the engine knows of the statements that it does not have to rewrite: see Rewriter::shape(). */
    public array $plain = [];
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

    /**
     * The digits after the point of a column with exact numbers, -1 for a FLOAT or a DOUBLE, -2 for a DOUBLE(10,2), and
     * null for any other type.
     */
    public function scale(string $table, string $column): ?int
    {
        $definition = $this->described($table)[strtolower($column)] ?? ['type' => '', 'scale' => 0];

        return match ($definition['type']) {
            'decimal', 'tinyint', 'smallint', 'mediumint', 'int', 'bigint' => $definition['scale'],
            'float', 'double' => $definition['scale'] === null ? -1 : -2,
            default => null,
        };
    }

    /** @return array<string, array{type: string, scale: int|null, extra: string}> */
    private function described(string $table): array
    {
        return $this->types[$table] ??= ($this->isTemporary($table) ? null : $this->records(self::SAVED, $table))
            ?? $this->columns($table);
    }

    /** Which statement has() is asked about from now on. refresh() comes first, once for each statement. */
    public function about(string $skeleton): void
    {
        $this->statement = $skeleton;
        $this->names = null;
        $this->isKnown = true;
    }

    /** Somebody else has the connection from now on, and may make tables that the translator does not know. */
    public function share(): void
    {
        $this->isShared = true;
        $this->plain = [];
    }

    /**
     * Whether some table of the statement has a column of a kind with one of these names. True when it is not known.
     *
     * @param 'date'|'text'|'binary'|'number'|'bytes'|'double' $kind  A date or a time; what is not a number; what has a binary collation; a number; a BLOB; a DOUBLE.
     * @param list<string>                            $names In lower case.
     */
    public function has(string $kind, array $names): bool
    {
        try {
            $this->names ??= $this->named();
        } catch (\PDOException) {
            // The translator has not made its tables yet, or another connection does not let this one read them.
            $this->isKnown = false;

            return true;
        }

        return array_intersect_key(array_flip($names), $this->names[$kind] ?? []) !== [];
    }

    /**
     * The columns of the tables that the statement names, by kind. A database may have thousands of columns, and a
     * request only uses a few tables. When one of them was not made by the translator, or has a column that was not,
     * the columns of all the tables count: it is often a copy of one, or a view.
     *
     * @return array<string, array<string, true>>
     */
    private function named(): array
    {
        if ($this->tables === null) {
            $this->saved = [self::SAVED, ...($this->isTemporary(substr(self::SAVED_TEMPORARY, 5) . 'columns') ? [self::SAVED_TEMPORARY] : [])];
            $names = array_map(static fn (string $from): string => "SELECT LOWER(table_name) FROM {$from}tables", $this->saved);
            $tables = array_flip($this->pdo->query(implode(' UNION ', $names))->fetchAll(\PDO::FETCH_COLUMN));
            $all = $this->pdo->query("SELECT LOWER(name) FROM sqlite_master WHERE type IN ('table', 'view')")->fetchAll(\PDO::FETCH_COLUMN);
            [$this->tables, $this->strangers] = [$tables, array_diff_key(array_flip($all), $tables)];
        }
        // Any word may be a table.
        $words = array_flip(Rewriter::names($this->statement));
        $tables = array_intersect_key($words, $this->tables);
        $this->read($tables);
        if ($this->isShared || array_intersect_key($words, $this->strangers) !== []) {
            $tables = $this->tables;
            $this->read($tables);
        }

        $names = [];
        foreach (array_intersect_key($this->kinds, $tables) as $table) {
            foreach ($table as $kind => $columns) {
                $names[$kind] = ($names[$kind] ?? []) + $columns;
            }
        }

        return $names;
    }

    /** @param array<string, int> $tables Their names are the keys. */
    private function read(array $tables): void
    {
        $new = array_map(strval(...), array_keys(array_diff_key($tables, $this->kinds)));
        $kinds = array_fill_keys($new, []);
        foreach ($new === [] ? [] : $this->saved as $from) {
            $columns = $this->pdo->query("SELECT LOWER(table_name), LOWER(column_name), CASE WHEN data_type IN ('date', 'datetime', 'timestamp', 'time') THEN 'date'"
                . " WHEN data_type IN ('tinyint', 'smallint', 'mediumint', 'int', 'bigint', 'decimal', 'float', 'double') THEN 'number'"
                . " WHEN data_type IN ('binary', 'varbinary', 'tinyblob', 'blob', 'mediumblob', 'longblob')"
                . " OR data_type LIKE 'geom%' OR data_type LIKE '%point' OR data_type LIKE '%linestring' OR data_type LIKE '%polygon' THEN 'bytes' ELSE 'text' END,"
                . " collation_name LIKE '%\\_bin' ESCAPE '\\', data_type IN ('float', 'double') FROM " . sprintf(self::COLUMNS, $from, implode(', ', array_map($this->pdo->quote(...), $new))))->fetchAll(\PDO::FETCH_NUM);
            foreach ($columns as [$table, $name, $kind, $isBinary, $isDouble]) {
                foreach ([$kind, ...($isBinary ? ['binary'] : []), ...($isDouble ? ['double'] : [])] as $kind) {
                    $kinds[$table][$kind][$name] = true;
                }
            }
        }
        foreach ($this->isShared ? [] : $new as $table) {
            if (array_diff_key($this->stored($table), ...array_values($kinds[$table])) !== []) {
                $this->strangers[$table] = 0;
            }
        }
        $this->kinds += $kinds;
    }

    /**
     * What the translator wrote about the columns of a table.
     *
     * @return array<string, array{type: string, scale: int|null, extra: string}>|null Null when it has not made its tables yet.
     */
    private function records(string $from, string $table): ?array
    {
        try {
            return self::byName($this->pdo->query(
                'SELECT column_name, data_type, numeric_scale, extra FROM ' . sprintf(self::COLUMNS, $from, $this->pdo->quote($table)) . ' ORDER BY ordinal_position',
            )->fetchAll(\PDO::FETCH_NUM));
        } catch (\PDOException) {
            return null;
        }
    }

    /**
     * @param list<array{0: mixed, 1: mixed, 2: mixed, 3: mixed}> $columns
     *
     * @return array<string, array{type: string, scale: int|null, extra: string}>
     */
    private static function byName(array $columns): array
    {
        $byName = [];
        foreach ($columns as [$name, $type, $scale, $extra]) {
            $byName[strtolower((string) $name)] = [
                'type' => strtolower((string) $type),
                'scale' => $scale === null ? null : (int) $scale,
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
     * @return array<string, array{type: string, scale: int|null, extra: string}> Empty for a table that is unknown.
     */
    public function columns(string $table): array
    {
        // What describes a table does not know the temporary one that hides it.
        return $this->columns[$table] ??= $this->isTemporary($table)
            ? $this->records(self::SAVED_TEMPORARY, $table) ?? []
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
        $this->tables = null;
        $this->strangers = [];
        $this->kinds = [];
        $this->names = null;
        $this->plain = [];
        $this->answers = [];
    }
}
