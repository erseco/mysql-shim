<?php

declare(strict_types=1);

namespace MysqlSqliteBridge;

/**
 * What fits a column. MySQL refuses a text that is longer than its column and a number that is out of the
 * range of its type, or cuts them when the mode is not strict. SQLite keeps whatever it is given.
 *
 * SQLite enforces CHECK constraints on the direct path. Translated writes also measure what follows
 * a NUL in a string. ALTER TABLE measures the existing rows when a column changes type.
 */
final class ColumnLimits
{
    /** The smallest and the largest number of each type, and the largest one when it is unsigned. SQLite has no more than 63 bits. */
    private const RANGES = [
        'tinyint' => ['-128', '127', '255'],
        'smallint' => ['-32768', '32767', '65535'],
        'mediumint' => ['-8388608', '8388607', '16777215'],
        'int' => ['-2147483648', '2147483647', '4294967295'],
        'bigint' => [null, null, '9223372036854775807'],
    ];

    /** What MySQL cuts in strict mode: the spaces after the length of a column, and with IGNORE all that is after it. */
    public const SPACES = 'spaces';
    public const EVERYTHING = 'everything';

    /** Which of the two, while the translator writes a statement with IGNORE, or one that a column refused. */
    public static ?string $forgiven = null;

    /**
     * A column with the DEFAULT that MySQL keeps, for the table that the translator writes for SQLite. MySQL
     * refuses a DEFAULT that is longer than its column, and of a text it cuts the spaces at its end that are
     * too many.
     *
     * @param array<string, mixed> $column What the translator wrote about the column.
     *
     * @return array<string, mixed>
     */
    public static function defined(array $column): array
    {
        [$length, $default, $kept] = [(int) $column['CHARACTER_MAXIMUM_LENGTH'], (string) $column['COLUMN_DEFAULT'], []];
        $fits = match ($column['DATA_TYPE']) {
            'char', 'varchar' => preg_match('~^(.{0,' . $length . '}) *\z~su', $default, $kept) === 1,
            'binary', 'varbinary' => strlen(\WP_SQLite_Information_Schema_Builder::get_binary_default_bytes($default)) <= $length,
            default => true,
        };
        if (!$fits) {
            throw \WP_SQLite_Information_Schema_Exception::invalid_default_value($column['COLUMN_NAME']);
        }

        return ['COLUMN_DEFAULT' => $kept[1] ?? $default] + $column;
    }

    /**
     * What the translator adds to a column when it writes its table for SQLite: the CHECK constraint that
     * refuses a value outside its range. It has no name, so that SQLite tells its text when a row
     * breaks it, where an ALTER TABLE ... RENAME COLUMN writes the new name of the column.
     *
     * @param array<string, mixed> $column What the translator wrote about the column.
     */
    public static function check(array $column): string
    {
        $precision = $column['DATETIME_PRECISION'] ?? null;
        if ($precision > 6) {
            throw new QueryException("Too-big precision $precision specified for '{$column['COLUMN_NAME']}'. Maximum is 6.", '42000', 1426);
        }
        $limit = self::text($column['DATA_TYPE'], (int) $column['CHARACTER_MAXIMUM_LENGTH']) ?? self::number($column);

        return $limit === null ? '' : ' CHECK (' . sprintf($limit[0], self::quote($column['COLUMN_NAME'])) . ')';
    }

    /** What MySQL says when a row breaks one of these constraints, from what SQLite says. */
    public static function refused(string $message): ?string
    {
        // SQLite puts the new name of a column between double quotes.
        if (preg_match('~CHECK constraint failed: length\((?:CAST\()?([`"])(.+?)\1(?: AS BLOB\))?\) <= \d+$~', $message, $match) === 1) {
            $reason = 'Data too long';
        } elseif (preg_match('~CHECK constraint failed: \+([`"])(.+?)\1 BETWEEN -?[\d.]+ AND [\d.]+$~', $message, $match) === 1) {
            $reason = 'Out of range value';
        } else {
            return null;
        }

        return "$reason for column '" . str_replace($match[1] . $match[1], $match[1], $match[2]) . "'";
    }

    /**
     * The columns of a table that do not take everything, in their order. For each one, what tells that a
     * value fits and what makes it fit, both with %s for the value, its type, and the smallest and the largest
     * that it takes: of a text, its length. A DECIMAL also has its scale.
     *
     * @param-out list<array<string, mixed>> $columns The same metadata also tells whether MySQL would copy the rows.
     *
     * @return array<array-key, array{0: string, 1: string, 2: string, 3: float, 4: float, 5?: int}>
     */
    public static function of(\PDO $pdo, bool $temporary, string $table, ?array &$columns = null): array
    {
        $limits = [];
        $columns = self::columns($pdo, $temporary, $table);
        foreach ($columns as $column) {
            $limit = self::text($column['DATA_TYPE'], (int) $column['CHARACTER_MAXIMUM_LENGTH']);
            $limit ??= self::number($column, true);
            if ($limit !== null) {
                $limits[$column['COLUMN_NAME']] = $limit;
            }
        }

        return $limits;
    }

    /**
     * InnoDB can widen a VARCHAR in place while its length still fits in the same one or two bytes.
     * Changing the display width of an integer also leaves its storage alone.
     *
     * @param list<array<string, mixed>> $before
     * @param list<array<string, mixed>> $after
     * @param array<string, string> $renamed
     */
    public static function copiesRows(array $before, array $after, array $renamed): bool
    {
        $old = array_change_key_case(array_column($before, null, 'COLUMN_NAME'));
        foreach ($after as $column) {
            $name = strtolower($column['COLUMN_NAME']);
            $previous = $old[$renamed[$name] ?? $name] ?? null;
            if ($previous === null) {
                continue;
            }
            $type = $column['DATA_TYPE'];
            if ($type !== $previous['DATA_TYPE'] || $column['CHARACTER_SET_NAME'] !== $previous['CHARACTER_SET_NAME']
                || ($previous['IS_INDEXED'] && $column['COLLATION_NAME'] !== $previous['COLLATION_NAME'])) {
                return true;
            }
            if ($column['COLUMN_TYPE'] === $previous['COLUMN_TYPE']) {
                continue;
            }
            if ($type === 'varchar' || $type === 'varbinary') {
                $from = $previous['CHARACTER_OCTET_LENGTH'];
                $to = $column['CHARACTER_OCTET_LENGTH'];
                if ($to >= $from && ($from <= 255) === ($to <= 255)) {
                    continue;
                }
            } elseif (($type === 'enum' || $type === 'set')
                && str_starts_with($column['COLUMN_TYPE'], substr($previous['COLUMN_TYPE'], 0, -1) . ',')
                && Functions::listBytes($previous['COLUMN_TYPE']) === Functions::listBytes($column['COLUMN_TYPE'])) {
                continue;
            } elseif (isset(self::RANGES[$type]) && str_contains($column['COLUMN_TYPE'], 'unsigned') === str_contains($previous['COLUMN_TYPE'], 'unsigned')) {
                continue;
            }

            return true;
        }

        return false;
    }

    /**
     * The columns that an ALTER TABLE made smaller: the ones whose type does not hold all that the one they
     * had did. One that only has another name, or a longer or a wider type, is not among them, and so its rows
     * are not looked at. For each one, what tells that a value fits, what makes it fit and what MySQL says of
     * a row that does not: a text is truncated when the type is the same with less length, and too long for a
     * type that is another one.
     *
     * @param array<array-key, array{0: string, 1: string, 2: string, 3: float, 4: float, 5?: int}> $before  What of() gave before, by the names in lower case.
     * @param array<array-key, array{0: string, 1: string, 2: string, 3: float, 4: float, 5?: int}> $after   What of() gives now.
     * @param array<string, string>                                                   $renamed The name that a column had, by the one that it has now, both in lower case.
     *
     * @return array<array-key, array{0: string, 1: string, 2: array{0: string, 1: string, 2: int}, 3: int|null}>
     */
    public static function smaller(array $before, array $after, array $renamed): array
    {
        $smaller = [];
        foreach ($after as $column => [$test, $cut, $type, $low, $high]) {
            $name = strtolower((string) $column);
            $old = $before[$renamed[$name] ?? $name] ?? null;
            $scale = $after[$column][5] ?? null;
            // A wider integer part can hide the loss of fractional digits.
            $round = $scale !== null && ($old[5] ?? 0) > $scale;
            if (!$round && $old !== null && self::counts($old[2]) === self::counts($type) && $low <= $old[3] && $high >= $old[4]) {
                continue;
            }
            $smaller[$column] = [$test, $cut, match (true) {
                self::counts($type) === 'a number' => ['Out of range value', '22003', 1264],
                $type === ($old[2] ?? null) => ['Data truncated', '01000', 1265],
                default => ['Data too long', '22001', 1406],
            }, $round ? $scale : null];
        }

        return $smaller;
    }

    /**
     * Sees that the rows of a table fit the columns that an ALTER TABLE has just made smaller. MySQL cuts
     * what they have when the mode is not strict. In strict mode the first row that does not fit is an error,
     * which the caller answers by undoing the change.
     *
     * @param string                                                                              $from   The table, with its schema.
     * @param array<array-key, array{0: string, 1: string, 2: array{0: string, 1: string, 2: int}, 3: int|null}> $limits The columns: see smaller().
     */
    public static function fit(\PDO $pdo, string $from, array $limits, bool $strict): void
    {
        if ($limits === []) {
            return;
        }
        $tests = $assignments = [];
        $roundAll = false;
        foreach ($limits as $column => [$test, $cut, , $scale]) {
            $name = self::quote((string) $column);
            $outside = $tests[$column] = 'NOT (' . sprintf($test, $name) . ')';
            if ($scale !== null) {
                $roundAll = true;
                $rounded = Calls::sql('ROUND', [$name, (string) $scale]);
                $assignments[] = "$name = " . ($strict ? $rounded : sprintf($cut, $rounded));
            } elseif (!$strict) {
                $short = sprintf($cut, $name);
                // A different column can need the cut. In particular substr() would lose text after a NUL.
                $assignments[] = "$name = " . (count($limits) === 1 ? $short : "CASE WHEN $outside THEN $short ELSE $name END");
            }
        }
        $where = implode(' OR ', $tests);
        if (!$strict) {
            // A CHECK involving several columns must see all their final values together.
            $pdo->exec("UPDATE $from SET " . implode(', ', $assignments) . ($roundAll ? '' : " WHERE $where"));

            return;
        }

        // MySQL reports the first row that does not fit.
        $row = $pdo->query(sprintf(
            'SELECT (SELECT COUNT(*) FROM %1$s AS earlier WHERE earlier.rowid <= copied.rowid), %2$s FROM %1$s AS copied WHERE %3$s ORDER BY copied.rowid LIMIT 1',
            $from,
            implode(', ', $tests),
            $where,
        ))->fetch(\PDO::FETCH_NUM);
        if ($row !== false) {
            $column = array_keys($tests)[array_search(1, array_slice($row, 1))];
            [$message, $state, $number] = $limits[$column][2];
            throw new QueryException("$message for column '$column' at row $row[0]", $state, $number);
        }

        if ($assignments !== []) {
            $pdo->exec("UPDATE $from SET " . implode(', ', $assignments));
        }
    }

    /**
     * Convert temporal columns during the copy, before checking unique keys and application constraints.
     * Leave unrelated columns alone. They might have been written under a more permissive SQL mode.
     *
     * @param array<string, mixed> $column
     * @param \Closure(string, string, ?string, int): string $cast
     */
    public static function convertTime(string $value, string $before, array $column, \Closure $cast): string
    {
        $type = $column['DATA_TYPE'];
        if ($before === $column['COLUMN_TYPE'] || !in_array($type, ['date', 'datetime', 'timestamp', 'time', 'year'], true)) {
            return $value;
        }
        $from = explode('(', $before)[0];
        if ($type === 'year') {
            // YEAR takes the numeric form of a temporal value. Only a text zero of four digits means 0000.
            $value = match ($from) {
                'date', 'datetime', 'timestamp' => "REPLACE(SUBSTR($value, 1, 10), '-', '')",
                'time' => "REPLACE($value, ':', '')",
                'char', 'varchar', 'tinytext', 'text', 'mediumtext', 'longtext' => "CASE WHEN $value NOT IN ('', '0000') AND TRIM($value, '0') = '' THEN 2000 ELSE $value END",
                default => $value,
            };
        } elseif ($type === 'time' && $from === 'date') {
            $value .= " || ' 00:00:00'";
        } elseif ($from === 'time' && $type !== 'time') {
            $value = "mysql_timestamp(CURRENT_DATE, $value)";
        }
        return $cast($type, $value, null, (int) $column['DATETIME_PRECISION']);
    }

    /**
     * Times keep their precision and a binary column needs bytes, even for an empty default.
     *
     * @param array<string, mixed> $column
     */
    public static function implicit(array $column, string $quoted): string
    {
        return match ($column['DATA_TYPE']) {
            'time' => sprintf("mysql_store_time('00:00:00', %d, 0, 0)", $column['DATETIME_PRECISION']),
            'datetime', 'timestamp' => sprintf("mysql_store_datetime('0000-00-00', %d, 0, 0, 0, 0, 'datetime', 0)", $column['DATETIME_PRECISION']),
            'binary' => sprintf('zeroblob(%d)', $column['CHARACTER_MAXIMUM_LENGTH']),
            'varbinary', 'tinyblob', 'blob', 'mediumblob', 'longblob' => "X''",
            default => $quoted,
        };
    }

    /** SQLite's length() and substr() stop at NUL. Keep the original value whenever it fits. */
    public static function characters(?string $value, int $length, string $column, int $truncate): ?string
    {
        if ($value === null || strlen($value) <= $length || mb_strlen($value, 'UTF-8') <= $length) {
            return $value;
        }
        if (!$truncate && mb_strlen(rtrim($value, ' '), 'UTF-8') > $length) {
            if (str_contains($value, "\0")) {
                throw new QueryException("Data too long for column '$column'", '22001', 1406);
            }

            // Preserve the CHECK semantics of older files that have no length constraint.
            return $value;
        }

        return mb_substr($value, 0, $length, 'UTF-8');
    }

    /**
     * What the translator writes into a column: the value, cut to the length of the column when MySQL would
     * cut it. That is always when the mode is not strict. In strict mode the column refuses it, and the engine
     * says in $forgiven what MySQL cuts even so.
     *
     * @param array<string, mixed> $column What the translator knows about the column.
     */
    public static function cut(string $value, array $column, bool $strict, ?string $target = null): string
    {
        $forgiven = $strict ? self::$forgiven : self::EVERYTHING;
        if (self::counts($column['DATA_TYPE']) === 'characters') {
            $name = str_replace("'", "''", $column['COLUMN_NAME']);
            $length = (int) $column['CHARACTER_MAXIMUM_LENGTH'];
            $truncate = (int) ($forgiven === self::EVERYTHING);

            return "mysql_store_chars($value, $length, '$name', $truncate)";
        }
        $limit = $forgiven === null ? null : self::text($column['DATA_TYPE'], (int) $column['CHARACTER_MAXIMUM_LENGTH']);
        if ($limit === null && $forgiven === self::EVERYTHING && ($number = self::number($column)) !== null) {
            // In strict mode IGNORE can still supply a quoted number. MIN and MAX sort text after numbers.
            return sprintf($number[1], $strict ? "CAST($value AS NUMERIC)" : $value);
        }
        // Spaces in binary strings are bytes like the others.
        if ($limit === null || ($forgiven === self::SPACES && self::counts($column['DATA_TYPE']) === 'bytes')) {
            return $value;
        }
        [$test, $cut] = $limit;
        $kept = sprintf($test, 'value') . ($forgiven === self::SPACES ? ' OR NOT (' . sprintf($test, 'rtrim(value)') . ')' : '');

        // Correlate an UPDATE to its row. Otherwise SQLite computes even UUID() only once per statement.
        $outer = $target === null ? '' : ", $target IS NULL";
        // What fits is written as it is: SQLite cuts a text at its first NUL character.
        return "(SELECT CASE WHEN $kept THEN value ELSE " . sprintf($cut, 'value') . " END FROM (SELECT $value AS value$outer))";
    }

    /**
     * What the translator has about the columns of a table, in their order.
     *
     * @return list<array<string, mixed>>
     */
    private static function columns(\PDO $pdo, bool $temporary, string $table): array
    {
        $records = $temporary ? 'temp._wp_sqlite_mysql_information_schema_tmp_' : 'main._wp_sqlite_mysql_information_schema_';
        $name = $pdo->quote($table);
        try {
            // COLUMN_KEY leaves out the later columns of a composite index.
            return $pdo->query('SELECT COLUMN_NAME, DATA_TYPE, COLUMN_TYPE, CHARACTER_MAXIMUM_LENGTH, CHARACTER_OCTET_LENGTH,'
                . ' NUMERIC_PRECISION, NUMERIC_SCALE, CHARACTER_SET_NAME, COLLATION_NAME,'
                . " COLUMN_NAME IN (SELECT COLUMN_NAME FROM {$records}statistics WHERE table_name = $name) AS IS_INDEXED"
                . " FROM {$records}columns WHERE table_name = $name ORDER BY ordinal_position")->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\PDOException) {
            // A temporary table that the translator did not make: it writes about them once it has made one.
            return [];
        }
    }

    /** What the limit of a type counts. The one of a type does not say what fits another one that counts something else. */
    private static function counts(string $type): string
    {
        return match ($type) {
            'char', 'varchar' => 'characters',
            // SQLite cannot store a value as large as the limit of LONGTEXT or LONGBLOB.
            'tinytext', 'text', 'mediumtext' => 'text bytes',
            'binary', 'varbinary', 'tinyblob', 'blob', 'mediumblob' => 'bytes',
            default => 'a number',
        };
    }

    /**
     * A TEXT counts bytes but can only be cut between characters.
     *
     * @return array{0: string, 1: string, 2: string, 3: float, 4: float}|null
     */
    private static function text(string $type, int $length): ?array
    {
        return match (self::counts($type)) {
            'characters' => ["length(%s) <= $length", "substr(%s, 1, $length)", $type, 0.0, (float) $length],
            'text bytes' => ["length(CAST(%s AS BLOB)) <= $length", "mysql_cut_text(%s, $length)", $type, 0.0, (float) $length],
            'bytes' => ["length(CAST(%s AS BLOB)) <= $length", "substr(CAST(%s AS BLOB), 1, $length)", $type, 0.0, (float) $length],
            default => null,
        };
    }

    /**
     * An integer has the range of its type, and a DECIMAL the one of its digits once it is rounded to its scale.
     *
     * @param array<string, mixed> $column What the translator knows about the column.
     *
     * @return array{0: string, 1: string, 2: string, 3: float, 4: float, 5?: int}|null
     */
    private static function number(array $column, bool $alter = false): ?array
    {
        $type = $column['DATA_TYPE'];
        $unsigned = str_contains($column['COLUMN_TYPE'] ?? '', 'unsigned');
        // Identify the range checks in SQLite errors without naming a constraint after a column that can be renamed.
        $value = $alter ? '%s' : '+%s';
        if ($type === 'decimal') {
            $scale = (int) $column['NUMERIC_SCALE'];
            $precision = (int) $column['NUMERIC_PRECISION'];
            $name = $column['COLUMN_NAME'];
            if ($scale > 30) {
                throw new QueryException("Too big scale $scale specified for column '$name'. Maximum is 30.", '42000', 1425);
            }
            if ($precision > 65) {
                throw new QueryException("Too-big precision $precision specified for '$name'. Maximum is 65.", '42000', 1426);
            }
            if ($precision < $scale) {
                throw new QueryException("For float(M,D), double(M,D) or decimal(M,D), M must be >= D (column '$name').", '42000', 1427);
            }
            $high = str_repeat('9', ($precision ?: 10) - $scale) . '.' . str_repeat('9', $scale);
            $low = '-' . $high;
            // Writes are rounded before storage. Keep PHP functions out of the persistent schema.
            if ($alter) {
                $value = Calls::sql('ROUND', ['%s', (string) $scale]);
            }
        } else {
            [$low, $high, $doubled] = self::RANGES[$type] ?? [null, null, null];
            $high = $unsigned ? $doubled : $high;
        }
        if ($high === null) {
            return null;
        }
        $low = $unsigned ? '0' : $low;

        $limit = ["$value BETWEEN $low AND $high", "MAX($low, MIN($high, %s))", $type, (float) $low, (float) $high];
        if ($type === 'decimal') {
            $limit[] = $scale;
        }

        return $limit;
    }

    private static function quote(string $name): string
    {
        return '`' . str_replace('`', '``', $name) . '`';
    }
}
