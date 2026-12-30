<?php

declare(strict_types=1);

namespace MysqlSqliteBridge;

/**
 * What fits a column. MySQL refuses a text that is longer than its column and a number that is out of the
 * range of its type, or cuts them when the mode is not strict. SQLite keeps whatever it is given.
 *
 * A text that is written is measured by a CHECK constraint of its column, which SQLite looks at by itself:
 * nothing is asked about the table when a row is written, and no PHP runs for it. The rows that are already
 * there are measured when an ALTER TABLE changes the type of their column, and so are the numbers.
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
     * What the translator adds to a column when it writes its table for SQLite: the CHECK constraint that
     * refuses a text that is longer than the column. It has no name, so that SQLite tells its text when a row
     * breaks it, where an ALTER TABLE ... RENAME COLUMN writes the new name of the column.
     *
     * @param array<string, mixed> $column What the translator wrote about the column.
     */
    public static function check(array $column): string
    {
        $limit = self::text($column['DATA_TYPE'], (int) $column['CHARACTER_MAXIMUM_LENGTH']);

        return $limit === null ? '' : ' CHECK (' . sprintf($limit[0], self::quote($column['COLUMN_NAME'])) . ')';
    }

    /** What MySQL says when a row breaks one of these constraints, from what SQLite says. */
    public static function refused(string $message): ?string
    {
        // SQLite puts the new name of a column between double quotes.
        if (preg_match('~CHECK constraint failed: length\((?:CAST\()?([`"])(.+?)\1(?: AS BLOB\))?\) <= \d+$~', $message, $match) !== 1) {
            return null;
        }

        return "Data too long for column '" . str_replace($match[1] . $match[1], $match[1], $match[2]) . "'";
    }

    /**
     * The columns of a table that do not take everything, in their order. For each one, what tells that a
     * value fits and what makes it fit, both with %s for the value, and whether it is a number.
     *
     * @return array<string, array{0: string, 1: string, 2: bool}>
     */
    public static function of(\PDO $pdo, bool $temporary, string $table): array
    {
        $limits = [];
        foreach (self::columns($pdo, $temporary, $table) as $column) {
            $limit = self::text($column['DATA_TYPE'], (int) $column['CHARACTER_MAXIMUM_LENGTH']);
            $limit ??= self::number($column['DATA_TYPE'], $column['COLUMN_TYPE'], (int) $column['NUMERIC_PRECISION'], (int) $column['NUMERIC_SCALE']);
            if ($limit !== null) {
                $limits[$column['COLUMN_NAME']] = $limit;
            }
        }

        return $limits;
    }

    /**
     * Sees that the rows of a table fit the columns whose type an ALTER TABLE has just changed. MySQL cuts
     * what they have when the mode is not strict. In strict mode the first row that does not fit is an error,
     * which the caller answers by undoing the change.
     *
     * @param string                                              $from   The table, with its schema.
     * @param array<string, array{0: string, 1: string, 2: bool}> $limits The columns that changed: see of().
     */
    public static function fit(\PDO $pdo, string $from, array $limits, bool $strict): void
    {
        $tests = [];
        foreach ($limits as $column => [$test, $cut]) {
            $name = self::quote($column);
            $tests[$column] = 'NOT (' . sprintf($test, $name) . ')';
            if (!$strict) {
                $pdo->exec(sprintf('UPDATE %s SET %s = %s WHERE %s', $from, $name, sprintf($cut, $name), $tests[$column]));
            }
        }
        if ($tests === []) {
            return;
        }
        // MySQL copies the rows in the order of the key, and stops at the first one that does not fit. None is left when they were cut.
        $row = $pdo->query(sprintf(
            'SELECT (SELECT COUNT(*) FROM %1$s AS earlier WHERE earlier.rowid <= copied.rowid), %2$s FROM %1$s AS copied WHERE %3$s ORDER BY copied.rowid LIMIT 1',
            $from,
            implode(', ', $tests),
            implode(' OR ', $tests),
        ))->fetch(\PDO::FETCH_NUM);
        if ($row === false) {
            return;
        }
        $column = array_keys($tests)[array_search(1, array_slice($row, 1))];
        if ($limits[$column][2]) {
            throw new QueryException("Out of range value for column '$column' at row $row[0]", '22003', 1264);
        }
        throw new QueryException("Data truncated for column '$column' at row $row[0]", '01000', 1265);
    }

    /**
     * What the translator writes into a column: the value, cut to the length of the column when MySQL would
     * cut it. That is always when the mode is not strict. In strict mode the column refuses it, and the engine
     * says in $forgiven what MySQL cuts even so.
     *
     * @param array<string, mixed> $column What the translator knows about the column.
     */
    public static function cut(string $value, array $column, bool $strict): string
    {
        $forgiven = $strict ? self::$forgiven : self::EVERYTHING;
        $limit = $forgiven === null ? null : self::text($column['DATA_TYPE'], (int) $column['CHARACTER_MAXIMUM_LENGTH']);
        if ($limit === null) {
            return $value;
        }
        [$test, $cut] = $limit;
        if ($forgiven === self::EVERYTHING) {
            return sprintf($cut, $value);
        }

        // The spaces of a BINARY are bytes like the others.
        return str_contains($column['DATA_TYPE'], 'char') ? 'CASE WHEN ' . sprintf($test, "rtrim($value)") . ' THEN ' . sprintf($cut, $value) . " ELSE $value END" : $value;
    }

    /**
     * What the translator has about the columns of a table, in their order.
     *
     * @return list<array<string, mixed>>
     */
    private static function columns(\PDO $pdo, bool $temporary, string $table): array
    {
        $records = $temporary ? 'temp._wp_sqlite_mysql_information_schema_tmp_columns' : 'main._wp_sqlite_mysql_information_schema_columns';
        try {
            return $pdo->query("SELECT * FROM $records WHERE table_name = " . $pdo->quote($table) . ' ORDER BY ordinal_position')->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\PDOException) {
            // A temporary table that the translator did not make: it writes about them once it has made one.
            return [];
        }
    }

    /**
     * A CHAR or a VARCHAR counts characters, and a BINARY or a VARBINARY bytes.
     *
     * @return array{0: string, 1: string, 2: bool}|null
     */
    private static function text(string $type, int $length): ?array
    {
        return match ($type) {
            'char', 'varchar' => ["length(%s) <= $length", "substr(%s, 1, $length)", false],
            'binary', 'varbinary' => ["length(CAST(%s AS BLOB)) <= $length", "substr(CAST(%s AS BLOB), 1, $length)", false],
            default => null,
        };
    }

    /**
     * An integer has the range of its type, and a DECIMAL the one of its digits once it is rounded to its scale.
     *
     * @param string $written The type as MySQL shows it, which is where it says UNSIGNED.
     *
     * @return array{0: string, 1: string, 2: bool}|null
     */
    private static function number(string $type, string $written, int $precision, int $scale): ?array
    {
        $unsigned = str_contains($written, 'unsigned');
        $value = '%s';
        if ($type === 'decimal') {
            $high = str_repeat('9', $precision - $scale) . '.' . str_repeat('9', $scale);
            [$low, $value] = ['-' . $high, "ROUND(%s, $scale)"];
        } else {
            [$low, $high, $doubled] = self::RANGES[$type] ?? [null, null, null];
            $high = $unsigned ? $doubled : $high;
        }
        if ($high === null) {
            return null;
        }
        $low = $unsigned ? '0' : $low;

        return ["$value BETWEEN $low AND $high", "MAX($low, MIN($high, %s))", true];
    }

    private static function quote(string $name): string
    {
        return '`' . str_replace('`', '``', $name) . '`';
    }
}
