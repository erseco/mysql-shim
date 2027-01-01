<?php

declare(strict_types=1);

namespace MysqlSqliteBridge;

/**
 * What the rewriter and the engine need to know about the columns of a table.
 *
 * SQLite knows the storage type. Read the MySQL definition from the translator's
 * saved metadata, falling back to the translator before those tables exist.
 */
final class Schema
{
    /** Check the verb without loading SchemaChanges on ordinary requests. */
    public const CHANGES = [
        'CREATE' => true, 'ALTER' => true, 'DROP' => true, 'TRUNCATE' => true, 'RENAME' => true,
        'OPTIMIZE' => true, 'REPAIR' => true, 'ANALYZE' => true, 'CHECK' => true,
    ];

    /** How many answers to keep. An installation asks for the same few again and again. */
    private const ANSWERS = 32;

    /** Where the translator writes about the tables, and about the temporary ones once there is one. */
    private const SAVED = 'main._wp_sqlite_mysql_information_schema_';
    private const SAVED_TEMPORARY = 'temp._wp_sqlite_mysql_information_schema_tmp_';

    /** All tables have the same schema, and without it SQLite does not use the index. */
    private const FOR_SCHEMA = '%1$s WHERE table_schema = (SELECT table_schema FROM %1$s LIMIT 1)';
    private const FOR_TABLE = self::FOR_SCHEMA . ' AND table_name = %2$s';

    /** Fields stored as they appear in information_schema. TABLE_SCHEMA is a placeholder for the connection's database. */
    private const FIELD = '(?:table_catalog|table_name|column_name|ordinal_position|column_default|is_nullable|data_type|character_maximum_length|character_octet_length|numeric_precision|numeric_scale|datetime_precision|character_set_name|collation_name|column_type|column_key|extra|privileges|column_comment|generation_expression|srs_id)';

    public ?string $database = null;

    /** The kinds of has(). The others are texts. */
    private const KINDS = [
        'date' => 'date', 'datetime' => 'date', 'timestamp' => 'date', 'time' => 'date',
        'tinyint' => 'number', 'smallint' => 'number', 'mediumint' => 'number', 'int' => 'number', 'bigint' => 'number', 'decimal' => 'number', 'float' => 'number', 'double' => 'number',
        'binary' => 'bytes', 'varbinary' => 'bytes', 'tinyblob' => 'bytes', 'blob' => 'bytes', 'mediumblob' => 'bytes', 'longblob' => 'bytes',
        'geometry' => 'bytes', 'point' => 'bytes', 'linestring' => 'bytes', 'polygon' => 'bytes', 'multipoint' => 'bytes', 'multilinestring' => 'bytes', 'multipolygon' => 'bytes',
        'geomcollection' => 'bytes', 'geometrycollection' => 'bytes',
    ];

    /** The tables of information_schema that only change with the ones they describe. The others count rows. */
    private const DESCRIPTIONS = '(?:FROM|JOIN)\s+`?information_schema`?\s*\.\s*`?(?:COLUMNS|STATISTICS|KEY_COLUMN_USAGE|TABLE_CONSTRAINTS|REFERENTIAL_CONSTRAINTS)\b';

    /** @var array<string, array<string, string>> */
    private array $storage = [];
    /** @var array<string, array<string, array{type: string, scale: int|null, extra: string, length?: int, collation?: string}>> */
    private array $columns = [];
    /** @var array<string, array<string, string>> */
    private array $comparisons = [];
    /** @var array<string, array<string, string>> Empty for a column that is neither an ENUM nor a SET. */
    private array $lists = [];
    /** @var array<string, array<string, true>>|null The columns of all the tables, by kind: see has(). */
    private ?array $names = null;
    /** @var array<string, array<string, true>> The columns of each FULLTEXT index of a table: see isIndexed(). */
    private array $fulltext = [];
    /** @var array<string, array{string, string, string}|null> The searches of the statement that runs: see Searches. For one that writes, the mode, the SELECT of the rows and the words: see FullText::read(). */
    public array $searches = [];
    /** Whether has() could read them for the last statement. */
    public bool $isKnown = true;
    /**
     * Statements that need no rewrite, by Rewriter::shape(): where each goes, its doubles and scales,
     * and which columns still depend on the values being written.
     *
     * @var array<string, array{string, list<bool>, list<int|string|null>, array<string, string>}>
     */
    public array $plain = [];
    /** @var array<string, \PDOStatement> Prepared statements keyed by the exact SQL with placeholders. */
    public array $prepared = [];
    /** @var array<string, string> A numbered ORDER BY rewrite by exact skeleton. */
    public array $orders = [];
    /** Whether translated cursors already know the collations used in this schema. */
    public bool $collationsKnown = false;
    /** @var array<string, Result> The last answers about the tables, the oldest first. */
    private array $answers = [];
    private int $version = -1;
    private ?\PDOStatement $askVersion = null;
    /** Whether a value that does not fit its column is an error. The engine keeps it up to date. */
    public bool $strict = true;
    /** Whether a date may have a month or a day that is zero. The engine keeps it up to date too. */
    public bool $zeroInDate = false;
    public ?string $connectionCollation = null;
    /** Whether zero in the AUTO_INCREMENT column is an explicit id (NO_AUTO_VALUE_ON_ZERO). */
    public bool $zeroIsId = false;
    /** The instant already used by an explicit NOW(p) in this statement. */
    public ?string $now = null;

    /**
     * @param \Closure(string): list<array{0: mixed, 1: mixed, 2: mixed, 3: mixed}> $describe
     *        Gives the name, MySQL type, scale and extra attributes of each column of a table.
     * @param (\Closure(string): ?\WP_Parser_Node)|null $parse Gives the tree of a statement. Without it no MATCH is rewritten: see Searches.
     * @param (\Closure(string): mixed)|null             $ask   Gives the value of a SELECT that has one.
     */
    public function __construct(
        private readonly \PDO $pdo,
        private readonly \Closure $describe,
        public readonly ?\Closure $parse = null,
        public readonly ?\Closure $ask = null,
    ) {}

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
        return $this->columns($table)[strtolower($column)]['type'] ?? null;
    }

    public function datePrecision(string $table, string $column): int
    {
        return min(6, $this->columns($table)[strtolower($column)]['scale'] ?? 0);
    }

    /**
     * The digits after the point of a column with exact numbers, -1 for a FLOAT or a DOUBLE, -2 for a DOUBLE(10,2), and
     * null for any other type.
     */
    public function scale(string $table, string $column): ?int
    {
        $definition = $this->columns($table)[strtolower($column)] ?? null;

        return match ($definition['type'] ?? null) {
            'decimal', 'tinyint', 'smallint', 'mediumint', 'int', 'bigint' => $definition['scale'],
            'float', 'double' => $definition['scale'] === null ? -1 : -2,
            default => null,
        };
    }

    /** Whether some table may have an ENUM or a SET. Most databases have none. */
    public function hasLists(): bool
    {
        return ($this->names['list'] ?? null) !== [];
    }

    /** An ENUM or a SET as it was written, such as enum('a','b'). Null for any other column. */
    public function list(string $table, string $column): ?string
    {
        return ($this->lists[$table][$column] ??= $this->written($table, $column)) ?: null;
    }

    private function written(string $table, string $column): string
    {
        if (!in_array($this->type($table, $column), ['enum', 'set'], true)) {
            return '';
        }
        $from = $this->isTemporary($table) ? self::SAVED_TEMPORARY : self::SAVED;

        return (string) $this->pdo->query('SELECT column_type FROM ' . sprintf(self::FOR_TABLE, $from . 'columns', $this->pdo->quote($table)) . ' AND column_name = ' . $this->pdo->quote($column))->fetchColumn();
    }

    /**
     * Whether some table has a column of a kind with one of these names. True when it is not known.
     *
     * It is all the tables, and not the ones of the statement: a view, or a table that others made, is often a copy of one.
     * refresh() comes first, once for each statement.
     *
     * @param 'date'|'text'|'binary'|'number'|'bytes'|'double'|'decimal'|'list'|'priced'|'collated' $kind A date or a time; what is not a number; what has a binary collation; a number; a BLOB; a DOUBLE;
     *                                                                                           a DECIMAL; an ENUM or a SET; a table with a DECIMAL; a text outside a list.
     * @param list<string>                                                      $names In lower case.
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

        return array_intersect_key(array_flip($names), $this->names[$kind]) !== [];
    }

    /**
     * A common name like id can be a text key in an unrelated table. For joins only a binary
     * column or a change of character set can give one side priority.
     *
     * @param list<string> $tables
     * @param list<string> $keys
     */
    public function needsCollation(array $tables, array $keys, bool $join): bool
    {
        if ($this->names === null) {
            return true;
        }
        $prefix = $join ? 'mixed:' : 'group:';
        foreach ($keys as $key) {
            $possible = $this->names[$prefix . $key] ?? [];
            if ($possible !== [] && array_intersect_key($possible, array_flip($tables)) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * There may be thousands of columns, and each request reads them. LOWER() and LIKE are functions in PHP, which take
     * most of the time when SQLite calls them for each one, so the work is done here. Many tables have the same
     * columns, and each one is looked at once; only DECIMAL and text columns need the table name.
     *
     * @return array<string, array<string, true>>
     */
    private function named(): array
    {
        $found = ['date' => [], 'text' => [], 'binary' => [], 'number' => [], 'bytes' => [], 'double' => [], 'decimal' => [], 'list' => [], 'priced' => [], 'collated' => []];
        foreach ([self::SAVED, ...($this->isTemporary(substr(self::SAVED_TEMPORARY, 5) . 'columns') ? [self::SAVED_TEMPORARY] : [])] as $from) {
            // One text for each column: SQLite gives it to PHP in less time than four values, and the equal ones are one key.
            $columns = $this->pdo->query("SELECT data_type || '\x01' || COALESCE(collation_name, '') || '\x01' || CASE WHEN data_type = 'decimal' OR collation_name IS NOT NULL THEN table_name ELSE '' END || '\x01' || column_name FROM {$from}columns");
            foreach (array_flip($columns->fetchAll(\PDO::FETCH_COLUMN)) as $column => $_) {
                [$type, $collation, $table, $name] = explode("\x01", strtolower($column), 4);
                $found[self::KINDS[$type] ?? 'text'][$name] = true;
                if ($type === 'double' || $type === 'float') {
                    $found['double'][$name] = true;
                }
                if ($type === 'decimal') {
                    $found['decimal'][$name] = $found['priced'][$table] = true;
                }
                if ($type === 'enum' || $type === 'set') {
                    $found['list'][$name] = true;
                } elseif ($collation !== '') {
                    $found['collated'][$name] = $found['group:' . $name][$table] = true;
                }
                if (str_ends_with($collation, '_bin')) {
                    $found['binary'][$name] = true;
                    $found['mixed:' . $name][$table] = true;
                } elseif ($collation !== '' && !str_starts_with($collation, 'utf8mb4_')) {
                    $found['mixed:' . $name][$table] = true;
                }
            }
        }

        return $found;
    }

    /**
     * What the translator wrote about the columns of a table.
     *
     * @return array<string, array{type: string, scale: int|null, extra: string, length?: int, collation?: string}>|null Null when it has not made its tables yet.
     */
    private function records(string $from, string $table): ?array
    {
        try {
            return self::byName($this->pdo->query(
                'SELECT column_name, data_type, COALESCE(numeric_scale, datetime_precision), extra, character_maximum_length, collation_name FROM ' . sprintf(self::FOR_TABLE, $from . 'columns', $this->pdo->quote($table)) . ' ORDER BY ordinal_position',
            )->fetchAll(\PDO::FETCH_NUM));
        } catch (\PDOException) {
            return null;
        }
    }

    /**
     * @param list<array{0: mixed, 1: mixed, 2: mixed, 3: mixed, 4?: mixed, 5?: mixed}> $columns
     *
     * @return array<string, array{type: string, scale: int|null, extra: string, length?: int, collation?: string}>
     */
    private static function byName(array $columns): array
    {
        $byName = [];
        foreach ($columns as $column) {
            [$name, $type, $scale, $extra] = $column;
            $name = strtolower((string) $name);
            $byName[$name] = [
                'type' => strtolower((string) $type),
                'scale' => $scale === null ? null : (int) $scale,
                'extra' => strtolower((string) $extra),
            ];
            if (isset($column[4]) && ($type === 'varchar' || $type === 'char')) {
                $byName[$name]['length'] = (int) $column[4];
            }
            if (isset($column[5])) {
                $byName[$name]['collation'] = (string) $column[5];
            }
        }

        return $byName;
    }

    /**
     * Whether a table has a FULLTEXT index on exactly these columns, in any order.
     *
     * @param list<string> $columns In lower case.
     */
    public function isIndexed(string $table, array $columns): bool
    {
        $table = strtolower($table);
        if (!isset($this->fulltext[$table])) {
            $this->fulltext[$table] = $indexes = [];
            try {
                // A temporary table hides the one with its name, and has its indexes apart.
                $parts = $this->pdo->query(
                    'SELECT index_name, column_name FROM ' . ($this->isTemporary($table) ? self::SAVED_TEMPORARY : self::SAVED)
                    . "statistics WHERE index_type = 'FULLTEXT' AND table_name = " . $this->pdo->quote($table) . ' COLLATE NOCASE',
                )->fetchAll(\PDO::FETCH_NUM);
            } catch (\PDOException) {
                // The translator has not made its tables yet: there is no index.
                $parts = [];
            }
            foreach ($parts as [$index, $column]) {
                $indexes[$index][] = strtolower($column);
            }
            foreach ($indexes as $indexed) {
                sort($indexed);
                $this->fulltext[$table][implode("\0", $indexed)] = true;
            }
        }
        sort($columns);

        return isset($this->fulltext[$table][implode("\0", $columns)]);
    }

    /**
     * Whether a column tells "a" from "A": one with bytes, or a text that was declared with a binary collation,
     * which is BINARY, or RTRIM when the table has the collations of MySQL.
     * It is in the definition that SQLite keeps.
     */
    public function isBinary(string $table, string $column): bool
    {
        return in_array($this->comparison($table, $column), ['BINARY', 'RTRIM'], true);
    }

    /** The comparison of a stored column and its indexes, which may differ from the one declared in MySQL. */
    public function comparison(string $table, string $column): ?string
    {
        if (!isset($this->comparisons[$table])) {
            $definition = $this->pdo->query(
                'SELECT sql FROM (SELECT sql, name, type, 0 AS n FROM sqlite_temp_master UNION ALL SELECT sql, name, type, 1 FROM sqlite_master)'
                . " WHERE type = 'table' AND name = " . $this->pdo->quote($table) . ' COLLATE NOCASE ORDER BY n LIMIT 1',
            )->fetchColumn();
            preg_match_all('~^\s*[`"]([^`"]+)[`"]\s+(?:BLOB\b|TEXT\b[^\n]*?\sCOLLATE\s+(\w+))~mi', (string) $definition, $columns, PREG_SET_ORDER);
            $this->comparisons[$table] = [];
            foreach ($columns as $match) {
                $this->comparisons[$table][strtolower($match[1])] = strtoupper($match[2] ?? 'BINARY');
            }
        }

        return $this->comparisons[$table][strtolower($column)] ?? null;
    }

    /**
     * The columns of a table in their order, by name in lower case.
     *
     * @return array<string, array{type: string, scale: int|null, extra: string, length?: int, collation?: string}> Empty for a table that is unknown.
     */
    public function columns(string $table): array
    {
        // What describes a table does not know the temporary one that hides it.
        return $this->columns[$table] ??= $this->isTemporary($table)
            ? $this->records(self::SAVED_TEMPORARY, $table) ?? []
            : $this->records(self::SAVED, $table) ?? self::byName(($this->describe)($table));
    }

    public function isTemporary(string $table): bool
    {
        return $this->pdo->query("SELECT 1 FROM sqlite_temp_master WHERE type = 'table' AND name = " . $this->pdo->quote($table) . ' COLLATE NOCASE')->fetchColumn() !== false;
    }

    /** Whether a statement asks what the tables are like, and for nothing else. */
    public static function describes(string $skeleton): bool
    {
        if (preg_match('~^\s*(?:SHOW\s+(?:FULL\s+)?(?:COLUMNS|FIELDS|INDEX|INDEXES|KEYS|TABLES)|DESC|DESCRIBE)\b~i', $skeleton) === 1) {
            return true;
        }

        if (stripos($skeleton, 'information_schema') === false) {
            return false;
        }

        return preg_match('~^\s*SELECT\b(?>[^@(]|\((?!\s*SELECT\b)|(?<=IN)\()*+$~i', $skeleton) === 1
            && ($sources = preg_match_all('~\b' . self::DESCRIPTIONS . '~i', $skeleton)) > 0
            && $sources === preg_match_all('~\b(?:FROM|JOIN)\b~i', $skeleton)
            // Another table after a comma, or a function whose value changes.
            && preg_match('~\bFROM\b(?:(?!\b(?:WHERE|GROUP|HAVING|ORDER|LIMIT)\b)[^,])*+,|\b(?!(?:IN|AND|OR|NOT|WHERE|ON|DATABASE|SCHEMA|COUNT|MIN|MAX|LOWER|UPPER|CONCAT|GROUP_CONCAT|IF|IFNULL|COALESCE)\b)\w+\s*\(~i', $skeleton) !== 1;
    }

    /** Read permanent table names, columns and constraints with the same index as records(). */
    public function description(ScannedSql $scan): ?Result
    {
        if ($this->database !== null && preg_match('~^\s*SHOW\s+(FULL\s+)?TABLES\s*;?\s*$~iD', $scan->sqlite ?? '', $match) === 1) {
            $fields = 'table_name AS ' . $this->pdo->quote('Tables_in_' . $this->database) . (isset($match[1]) ? ', table_type AS Table_type' : '');

            return $this->savedDescription('SELECT ' . $fields . ' FROM ' . sprintf(self::FOR_SCHEMA, self::SAVED . 'tables') . ' ORDER BY table_name');
        }

        $constraints = stripos($scan->skeleton, 'table_constraints') !== false;
        $source = $constraints ? 'table_constraints' : 'columns';
        $field = $constraints ? '(?:constraint_name|constraint_type|table_name)(?:\s+AS\s+[a-z_]\w*)?' : self::FIELD;
        $order = $constraints ? '' : ' ORDER BY ordinal_position';
        $current = count($scan->literals) === 1;
        $database = 'table_schema\s*=\s*' . ($current ? '(?:DATABASE|SCHEMA)\(\s*\)' : '\?');
        if ((!$current && count($scan->literals) !== 2) || $scan->sqlite === null || preg_match(
            '~^\s*SELECT\s+(' . $field . '(?:\s*,\s*' . $field . ')*)\s+FROM\s+information_schema\.' . $source . '\s+WHERE\s+'
            . '(?:(table_name)\s*=\s*\?\s+AND\s+' . $database . '|' . $database . '\s+AND\s+table_name\s*=\s*\?)'
            . ($constraints ? '' : '\s+ORDER\s+BY\s+ordinal_position') . '\s*;?\s*$~iD',
            $scan->skeleton,
            $match,
        ) !== 1) {
            return null;
        }
        $table = $scan->literals[0];
        if (!$current) {
            [$table, $name] = isset($match[2]) ? $scan->literals : array_reverse($scan->literals);
            if ($name !== ($this->database ??= $this->ask?->__invoke('SELECT DATABASE()'))) {
                return null;
            }
        }
        return $this->savedDescription('SELECT ' . $match[1] . ' FROM ' . sprintf(self::FOR_TABLE, self::SAVED . $source, $this->pdo->quote($table)) . $order);
    }

    private function savedDescription(string $query): ?Result
    {
        try {
            return Result::read($this->pdo->query($query));
        } catch (\PDOException) {
            return null;
        }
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
        $this->isKnown = true;
        try {
            $this->askVersion ??= $this->pdo->prepare('PRAGMA main.schema_version');
            $this->askVersion->execute();
            $version = (int) $this->askVersion->fetchColumn();
            // An open statement does not let SQLite drop a table.
            $this->askVersion->closeCursor();
        } catch (\PDOException) {
            // A prepared SELECT can retain old column names if the schema changed while locked.
            $this->prepared = [];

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
        $this->comparisons = [];
        $this->lists = [];
        $this->names = null;
        $this->fulltext = [];
        $this->plain = [];
        $this->prepared = [];
        $this->orders = [];
        $this->collationsKnown = false;
        $this->answers = [];
    }
}
