<?php

declare(strict_types=1);

namespace MysqlSqliteBridge;

/**
 * The outcome of one statement, fully read.
 */
final class Result
{
    /** A zero scale on a DECIMAL gives a string. An integer has scale 0 and stays an integer. */
    public const WHOLE_DECIMAL = '0';

    /**
     * @param list<string>      $columns
     * @param list<list<mixed>> $rows
     */
    private function __construct(
        public readonly bool $hasRows,
        public readonly array $columns,
        public readonly array $rows,
        public readonly int $affectedRows,
        public readonly int $insertId,
        public readonly array $computed = [],
    ) {}

    /**
     * @param list<string>      $columns
     * @param list<list<mixed>> $rows
     * @param list<bool>        $computed Which columns are not the ones of a table.
     */
    public static function rows(array $columns, array $rows, array $computed = []): self
    {
        return new self(true, $columns, $rows, 0, 0, $computed);
    }

    public static function done(int $affectedRows = 0, int $insertId = 0): self
    {
        return new self(false, [], [], $affectedRows, $insertId);
    }

    /**
     * Read all the rows of a statement that returns some.
     *
     * A DECIMAL comes as the text that MySQL gives, with the digits of its scale: SQLite keeps it as a REAL.
     *
     * @param list<bool>            $doubles Which columns are a DOUBLE, although they are computed: see Expressions::rewrite().
     * @param array<string, string> $names   What has to be called in another way: see PassthroughPolicy::concatenated().
     * @param list<int|string|null> $scales  The scale of each value that the statement selects: see Expressions::rewrite().
     */
    public static function read(\PDOStatement $statement, array $doubles = [], array $names = [], bool $stream = false, array $scales = []): self|Cursor
    {
        if ($statement instanceof \WP_MySQL_On_SQLite_Statement) {
            // Its own getColumnMeta() asks two queries for each column, to tell the type that MySQL would give. SQLite knows
            // the names, and the table.
            $statement = \Closure::bind(static fn (\WP_MySQL_On_SQLite_Statement $translated): \PDOStatement => $translated->statement, null, \WP_MySQL_On_SQLite_Statement::class)($statement);
        }
        $columns = $computed = $decimals = [];
        $count = $statement->columnCount();
        if ($scales !== []) {
            // The values that the statement selects are before its first star and after its last one. The columns of a star
            // that is not known are left as they are: their names may be the ones of other columns.
            $stars = array_keys($scales, '*', true);
            [$head, $tail] = $stars === [] ? [count($scales) === $count ? $count : 0, 0] : [$stars[0], count($scales) - 1 - end($stars)];
            if ($head + $tail > $count) {
                [$head, $tail] = [0, 0];
            }
            for ($i = 0; $i < $count; ++$i) {
                $scale = $i < $head ? $scales[$i] : ($i >= $count - $tail ? $scales[$i - $count + count($scales)] : null);
                if ($scale > 0 || $scale === self::WHOLE_DECIMAL) {
                    $decimals[$i] = (int) $scale;
                }
            }
        }
        for ($i = 0; $i < $count; ++$i) {
            $meta = $statement->getColumnMeta($i);
            // SQLite names a string without an alias as it is written. MySQL leaves out the quotes.
            $name = (string) $meta['name'];
            if (str_starts_with($name, "'") && preg_match('~^\'((?:[^\']|\'\')*)\'$~D', $name, $literal) === 1) {
                $name = str_replace("''", "'", $literal[1]);
            } elseif ($names !== []) {
                $name = strtr($name, $names);
            }
            $columns[] = $name;
            $computed[] = ($meta['table'] ?? '') === '' && !($doubles[$i] ?? false);
        }

        if ($stream) {
            return new Cursor($statement, $columns, $computed, $decimals);
        }

        // An error in the middle of the rows. Before PHP 8.5 it does not throw: fetchAll() returns the ones it had.
        try {
            $rows = $statement->fetchAll(\PDO::FETCH_NUM);
        } catch (\PDOException $e) {
            throw QueryException::from($e);
        }
        $error = $statement->errorInfo();
        if (($error[0] ?? '') !== '' && $error[0] !== \PDO::ERR_NONE) {
            throw new QueryException((string) ($error[2] ?? 'The rows could not be read'), (string) $error[0], (int) ($error[1] ?? 1105));
        }

        return self::rows($columns, $decimals === [] ? $rows : array_map(static fn (array $row): array => self::withDecimals($row, $decimals), $rows), $computed);
    }

    /**
     * @param list<mixed>     $row
     * @param array<int, int> $decimals The digits after the point of the columns that are a DECIMAL: see Numbers::decimal().
     *
     * @return list<mixed>
     */
    public static function withDecimals(array $row, array $decimals): array
    {
        foreach ($decimals as $i => $scale) {
            if ($scale === 0 && is_int($row[$i])) {
                // SUM of integers can be exact beyond the precision of a REAL.
                $row[$i] = (string) $row[$i];
            } elseif (is_float($row[$i]) || is_int($row[$i])) {
                $row[$i] = Numbers::decimal($row[$i], $scale) ?? $row[$i];
            }
        }

        return $row;
    }
}
