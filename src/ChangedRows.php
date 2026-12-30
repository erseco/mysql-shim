<?php

declare(strict_types=1);

namespace MysqlSqliteBridge;

/**
 * MySQL counts the rows that a statement changes, and SQLite the ones that it writes: an UPDATE that gives a row
 * the values it already has counts 1 there.
 *
 * So the statement gets a condition that leaves those rows alone, and an upsert tells its rows apart: see InsertIds.
 * That is only done when working out the new values twice gives the same ones: literals, columns of the table
 * and a few functions. Any other statement counts the rows that it matches.
 */
final class ChangedRows
{
    /** Functions that give the same for the same arguments, here and in the translator. VALUES() is the row of an upsert. */
    private const PURE = [
        'ABS' => true, 'COALESCE' => true, 'CONCAT' => true, 'GREATEST' => true, 'IFNULL' => true, 'LEAST' => true,
        'LOWER' => true, 'NULLIF' => true, 'ROUND' => true, 'TRIM' => true, 'UPPER' => true, 'VALUES' => true,
    ];

    /** The types whose value the translator writes more than once in the statement for SQLite: see cast_value_for_saving(). */
    private const WRITTEN_TWICE = ['date' => true, 'time' => true, 'datetime' => true, 'timestamp' => true, 'year' => true];

    /** Words that are a value. */
    private const CONSTANTS = ['NULL' => true, 'TRUE' => true, 'FALSE' => true];

    /** A name, with or without quotes. */
    private const NAME = '(?|`([^`]+)`|([\w$\x80-\xff]+))';

    /** One table, and no LIMIT, which counts the rows that match. */
    private const UPDATE = '~^(\s*UPDATE\s+' . self::NAME . '\s+SET\s)([^;]+?)(?:\sWHERE\s([^;]+?))?(;?\s*)$~iD';

    /** One assignment of a list: the column, and its value up to the next comma that is not in parentheses. */
    private const ASSIGNMENT = '~\G\s*(?:' . self::NAME . '\s*\.\s*)?' . self::NAME . '\s*=\s*((?:[^(),]++|(\((?:[^()]++|(?4))*+\)))+)(?:,|$)~D';

    /** What a value that can be worked out twice is made of: numbers, literals, names and the signs of arithmetic. */
    private const VALUE = '~^(?:[\s\d.+*/%(),-]|\x00\d+\x00|`[^`]+`|[A-Za-z_$\x80-\xff][\w$\x80-\xff]*)*+$~D';

    /**
     * Its names: one in quotes, or a word and the parenthesis that makes it a call. Not a literal, nor a number such as 1e3,
     * nor what is before a point, which can only be the table.
     */
    private const WORDS = '~(?:\x00\d+\x00|\d[\w$.]*|(?:`[^`]+`|[A-Za-z_$\x80-\xff][\w$\x80-\xff]*)\s*\.)(*SKIP)(*FAIL)|`([^`]+)`|([A-Za-z_$\x80-\xff][\w$\x80-\xff]*)(\s*\()?~';

    /**
     * An UPDATE that skips the rows that it would leave as they are.
     *
     * @param bool $forSqlite Whether SQLite runs it as it is. The translator reads MySQL.
     *
     * @return string|null Null when it is not known that the new values can be worked out twice.
     */
    public static function update(ScannedSql $scan, Schema $schema, bool $forSqlite): ?string
    {
        $numbered = self::numbered($scan);
        // "a--1" is a comment for SQLite.
        if ($numbered === null || str_contains($numbered, '--') || preg_match('~\b(?:LIMIT|ORDER\s+BY)\b~i', $numbered) === 1 || preg_match(self::UPDATE, $numbered, $match) !== 1) {
            return null;
        }
        $assignments = self::assignments($match[3]);
        $columns = $schema->columns($match[2]);
        foreach ($assignments ?? [] as [$column, $value]) {
            $type = $columns[strtolower($column)]['type'] ?? '';
            if (isset(self::WRITTEN_TWICE[$type]) && !self::isKept($type, $value, $scan->literals, $schema->zeroInDate)) {
                return null;
            }
        }
        $same = $assignments === null ? null : self::same($assignments, $columns, $forSqlite);
        if ($same === null) {
            return null;
        }
        $where = ($match[4] ?? '') === '' ? '' : '(' . $match[4] . ') AND ';

        return self::written($match[1] . $match[3] . ' WHERE ' . $where . 'NOT (' . $same . ')' . $match[5], $scan->literals, $forSqlite);
    }

    /**
     * An upsert that tells InsertIds, for each row that it updates, the id that the row is left with and whether it
     * stays as it was. The call goes before a value, which does not go through PHP: that would not give back every number.
     *
     * @param array<string, array{type: string}> $columns   The ones of the table, by name in lower case.
     * @param string|null                        $generated The AUTO_INCREMENT column.
     *
     * @return string|null Null when the list of assignments cannot be read, or has no place for the call.
     */
    public static function upsert(ScannedSql $scan, array $columns, ?string $generated): ?string
    {
        $numbered = self::numbered($scan);
        // What a comment for some versions holds may be a part of the list.
        if ($numbered === null || str_contains($numbered, '/*') || preg_match('~(.*\bON\s+DUPLICATE\s+KEY\s+UPDATE\s)([^;]+?)(;?\s*)$~isD', $numbered, $match) !== 1) {
            return null;
        }
        $assignments = self::assignments($match[2]);
        if ($assignments === null) {
            return null;
        }
        $id = $generated === null ? 'NULL' : '`' . $generated . '`';
        // The translator writes the value of a date several times, so the call cannot go with it. The last value that a
        // column is given is the one that SQLite works out.
        $carrier = null;
        foreach ($assignments as $i => [$column, $value]) {
            if ($generated !== null && strcasecmp($column, $generated) === 0) {
                // The id that the statement gives to the row, when it is known.
                $id = self::isPure($value, $columns) ? '(' . $value . ')' : 'NULL';
            }
            if (!isset(self::WRITTEN_TWICE[$columns[strtolower($column)]['type'] ?? ''])) {
                $carrier = $i;
            }
        }
        $call = 'CASE WHEN mysql_updated_id(' . $id . ', ' . (self::same($assignments, $columns, false, $generated) ?? '0') . ') THEN ';
        if ($carrier !== null) {
            $assignments[$carrier][1] = $call . $assignments[$carrier][1] . ' END';
        } else {
            // Only dates are assigned: a column that is not one keeps its value.
            $free = array_key_first(array_filter($columns, static fn (array $column): bool => !isset(self::WRITTEN_TWICE[$column['type']])));
            if ($free === null) {
                return null;
            }
            array_unshift($assignments, [(string) $free, $call . '`' . $free . '` END']);
        }
        $list = implode(', ', array_map(static fn (array $assignment): string => '`' . $assignment[0] . '` = ' . $assignment[1], $assignments));

        return self::written($match[1] . $list . $match[3], $scan->literals, false);
    }

    /**
     * The condition that a row already has what a list of assignments gives it.
     *
     * @param list<array{string, string}> $assignments See assignments().
     * @param array<string, mixed>        $columns     The ones of the table, by name in lower case.
     * @param string|null                 $identity    A column that stays as it is when it is given LAST_INSERT_ID() of itself.
     *
     * @return string|null Null when a value may not be the same if it is worked out twice.
     */
    private static function same(array $assignments, array $columns, bool $forSqlite, ?string $identity = null): ?string
    {
        $same = [];
        foreach ($assignments as [$column, $value]) {
            if ($identity !== null && strcasecmp($column, $identity) === 0 && preg_match('~^LAST_INSERT_ID\s*\(\s*`?' . preg_quote($identity, '~') . '`?\s*\)$~Di', $value) === 1) {
                // The row keeps its id.
                continue;
            }
            if (!self::isPure($value, $columns)) {
                return null;
            }
            // Byte by byte: a text that only changes its case is another one. And never NULL, which the translator has no
            // operator for. The sign makes it a value and not a column, so SQLite compares it as the type of the column
            // that it is written to, which is how it would be stored: next to a column of numbers it would read the
            // text '05' as 5. And with it TRUE is 1, and not the test of what is true.
            if (!$forSqlite && preg_match('~^(?:-?[\d.]+|\x00\d+\x00)$~D', $value) === 1) {
                // A number or a text is never NULL, and it is not a column. The translator takes long to read what
                // is not needed, and a call most of all: twice as long for the statement.
                $same[] = '`' . $column . '` IS NOT NULL AND `' . $column . '` = (' . $value . ') COLLATE `BINARY`';
                continue;
            }
            $value = '(+(' . $value . ')) COLLATE `BINARY`';
            $same[] = $forSqlite ? '`' . $column . '` IS ' . $value : 'COALESCE(`' . $column . '` = ' . $value . ', `' . $column . '` IS NULL AND ' . $value . ' IS NULL)';
        }

        return $same === [] ? '1' : implode(' AND ', $same);
    }

    /**
     * @param string $list With numbered literals: see numbered().
     *
     * @return non-empty-list<array{string, string}>|null Each column and its value. Null when the list is not only that.
     */
    private static function assignments(string $list): ?array
    {
        $found = preg_match_all(self::ASSIGNMENT, $list, $matches, PREG_SET_ORDER);
        if (!$found || strlen(implode('', array_column($matches, 0))) !== strlen($list)) {
            return null;
        }

        // Not the NUL of a literal, which trim() takes by default.
        return array_map(static fn (array $match): array => [$match[2], trim($match[3], " \t\r\n")], $matches);
    }

    /**
     * Whether a date, a time or a year is stored as it is written: NULL, or a literal in the form of its type. The
     * translator converts any other value, so a row that has it already is not left as it is: ALTER TABLE makes such rows.
     *
     * @param list<string> $literals
     * @param bool         $zeros    Whether the SQL mode takes a date of zeros.
     */
    private static function isKept(string $type, string $value, array $literals, bool $zeros): bool
    {
        if (strcasecmp($value, 'NULL') === 0) {
            return true;
        }
        $text = preg_match('~^\x00(\d+)\x00$~D', $value, $match) === 1 ? $literals[(int) $match[1]] : null;

        return match ($type) {
            'time' => preg_match('~^(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d$~D', (string) $text) === 1,
            'year' => preg_match('~^(?:19(?!00)|20)\d\d$~D', $text ?? $value) === 1,
            default => $text !== null
                && (Dates::toStore($type, $text) === $text || ($zeros && $text === ($type === 'date' ? '0000-00-00' : '0000-00-00 00:00:00'))),
        };
    }

    /** @param array<string, mixed> $columns */
    private static function isPure(string $value, array $columns): bool
    {
        if (preg_match(self::VALUE, $value) !== 1) {
            return false;
        }
        preg_match_all(self::WORDS, $value, $words, PREG_SET_ORDER);
        foreach ($words as $word) {
            $isKnown = match (true) {
                ($word[3] ?? '') !== '' => isset(self::PURE[strtoupper($word[2])]),
                $word[1] !== '' => isset($columns[strtolower($word[1])]),
                default => isset(self::CONSTANTS[strtoupper($word[2])]) || isset($columns[strtolower($word[2])]),
            };
            if (!$isKnown) {
                return false;
            }
        }

        return true;
    }

    /** @return string|null The skeleton with each literal as NUL, its index, NUL. Null when a "?" is not a literal. */
    private static function numbered(ScannedSql $scan): ?string
    {
        $parts = explode('?', $scan->skeleton);
        if (count($parts) !== count($scan->literals) + 1 || !$scan->terminated || str_contains($scan->skeleton, "\0")) {
            return null;
        }
        $numbered = $parts[0];
        foreach ($scan->literals as $i => $literal) {
            $numbered .= "\0" . $i . "\0" . $parts[$i + 1];
        }

        return $numbered;
    }

    /** @param list<string> $literals */
    private static function written(string $numbered, array $literals, bool $forSqlite): string
    {
        return (string) preg_replace_callback(
            '~\x00(\d+)\x00~',
            static fn (array $m): string => $forSqlite ? "'" . str_replace("'", "''", $literals[(int) $m[1]]) . "'" : SqlScanner::quote($literals[(int) $m[1]]),
            $numbered,
        );
    }
}
