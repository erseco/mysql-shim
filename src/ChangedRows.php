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
        'ABS' => true, 'CAST' => true, 'COALESCE' => true, 'CONCAT' => true, 'GREATEST' => true, 'IF' => true, 'IFNULL' => true, 'LEAST' => true,
        'LOWER' => true, 'MYSQL_DECIMAL_TEXT' => true, 'MYSQL_DOUBLE_TEXT' => true, 'MYSQL_STORE_TEXT' => true, 'NULLIF' => true,
        'ROUND' => true, 'TRIM' => true, 'UPPER' => true, 'VALUES' => true,
    ];

    /** The types whose value the translator converts to store it: see cast_value_for_saving(). */
    private const CONVERTED = ['date' => true, 'time' => true, 'datetime' => true, 'timestamp' => true, 'year' => true];

    /** Constants and keywords in conditional expressions and integer casts. */
    private const WORDS_IN_VALUES = [
        'NULL' => true, 'TRUE' => true, 'FALSE' => true, 'CASE' => true, 'WHEN' => true, 'THEN' => true, 'ELSE' => true, 'END' => true,
        'AS' => true, 'CHAR' => true, 'SIGNED' => true, 'UNSIGNED' => true,
    ];

    /** A name, with or without quotes. */
    private const NAME = '(?|`([^`]+)`|([\w$\x80-\xff]+))';

    /** One table with an optional alias. The translator applies ORDER BY and LIMIT in a rowid subquery. */
    private const UPDATE = '~^(\s*UPDATE\s+(?:LOW_PRIORITY\s+)?(?:IGNORE\s+)?' . self::NAME . '(?:\s+(?:AS\s+)?' . self::NAME
        . ')?\s+SET\s)([^;]+?)(?:\s(?:WHERE|ORDER\s+BY|LIMIT)\s([^;]+?))?(;?\s*)$~iD';

    /** One assignment of a list: the column, and its value up to the next comma that is not in parentheses. */
    private const ASSIGNMENT = '~\G\s*(?:' . self::NAME . '\s*\.\s*)?' . self::NAME . '\s*=\s*((?:[^(),]++|(\((?:[^()]++|(?4))*+\)))+)(?:,|$)~D';

    /** Numbers, literals, names and the signs of arithmetic and comparisons. */
    private const VALUE = '~^(?:[\s\d.+*/%(),=<>-]|!=|\x00\d+\x00|`[^`]+`|[A-Za-z_$\x80-\xff][\w$\x80-\xff]*)*+$~D';

    /**
     * Its names: one in quotes, or a word and the parenthesis that makes it a call. Not a literal, nor a number such as 1e3,
     * nor what is before a point, which can only be the table.
     */
    private const WORDS = '~(?:\x00\d+\x00|\d[\w$.]*|(?:`[^`]+`|[A-Za-z_$\x80-\xff][\w$\x80-\xff]*)\s*\.)(*SKIP)(*FAIL)|`([^`]+)`|([A-Za-z_$\x80-\xff][\w$\x80-\xff]*)(\s*\()?~';

    /**
     * An UPDATE for SQLite that skips the rows that it would leave as they are.
     *
     * @return string|array{string, int}|null SQL, optionally with an integer filter before the string parameters.
     */
    public static function update(ScannedSql $scan, Schema $schema, bool $prepare = false): string|array|null
    {
        $read = self::read($scan, $schema);
        if ($read === null) {
            return null;
        }
        [$match, $assignments] = $read;
        $where = $match[5] ?? '';
        if ($prepare && preg_match('~^\s*((?:`\w+`|\w+)\s*=\s*)(-?\d{1,9})\s*$~D', $where, $key) === 1
            && preg_match('~^\s*(?:' . self::NAME . '\s*=\s*(?:-?\d+|NULL|\x00\d+\x00)\s*(?:,\s*|$))+$~iD', $match[4]) === 1) {
            $filter = (int) $key[2];
            $where = $key[1] . '?1';
        }
        $sql = $match[1] . $match[4] . ' WHERE ' . ($where === '' ? '' : "($where) AND ") . 'NOT (' . self::same($assignments) . ')' . $match[6];
        // Reuse each value in SET and in the test for an unchanged row.
        $sqlite = (string) preg_replace_callback('~\x00(\d+)\x00~', isset($filter)
            ? static fn (array $m): string => '?' . ((int) $m[1] + 2)
            : static fn (array $m): string => "'" . str_replace("'", "''", $scan->literals[(int) $m[1]]) . "'", $sql);

        return isset($filter) ? [$sqlite, $filter] : $sqlite;
    }

    /**
     * What the translator adds to the WHERE of an UPDATE, to do the same. It has the values in SQLite's words.
     *
     * @return (\Closure(list<array{string, string}>): string)|null Null when it is not known that the new values can be worked out twice.
     */
    public static function condition(ScannedSql $scan, Schema $schema): ?\Closure
    {
        return self::read($scan, $schema, true) === null ? null : static fn (array $assigned): string => 'NOT (' . self::same($assigned) . ')';
    }

    /** A single row of literals, with every column supplied and no id or default to generate. */
    public static function literalUpsert(ScannedSql $scan, Schema $schema): ?string
    {
        $pattern = '~^\s*INSERT\s+INTO\s+([a-z_]\w*)\s*\(([\w,\s]+)\)\s*VALUES\s*\(([-?\d,\s]+)\)'
            . '\s+ON\s+DUPLICATE\s+KEY\s+UPDATE\s+([-\w?,=\s]*[-\w?])\s*;?\s*$~iD';
        if (preg_match($pattern, $scan->skeleton, $match) !== 1 || substr_count($scan->skeleton, '?') !== count($scan->literals)) {
            return null;
        }
        $names = array_map('trim', explode(',', strtolower($match[2])));
        $values = array_map('trim', explode(',', $match[3]));
        $set = self::assignments(strtolower($match[4]));
        if ($set === null || count($values) !== count($names) || count(array_unique($names)) !== count($names)) {
            return null;
        }
        $columns = $schema->columns($match[1]);
        if (count($columns) !== count($names)) {
            return null;
        }
        $parameter = 0;
        $insert = $updates = $assigned = [];
        foreach (array_merge(array_map(null, $names, $values), $set) as $index => [$column, $value]) {
            if (!isset($columns[$column]) || $columns[$column]['extra'] !== '') {
                return null;
            }
            $type = $columns[$column]['type'];
            if ($value === '?') {
                $bind = '?' . ++$parameter;
                $value = match ($type) {
                    'varchar', 'text', 'longtext' => $bind,
                    'blob', 'longblob' => 'CAST(' . $bind . ' AS BLOB)',
                    default => null,
                };
                if ($value === null) {
                    return null;
                }
            } elseif ($type !== 'int' || preg_match('~^-?\d{1,10}$~D', $value) !== 1) {
                return null;
            }
            if ($index < count($names)) {
                $insert[] = $value;
            } else {
                $updates[] = $column . ' = ' . $value;
                $assigned[] = [$column, $value];
            }
        }

        return "INSERT INTO $match[1] ($match[2]) VALUES (" . implode(', ', $insert) . ') ON CONFLICT DO UPDATE SET '
            . implode(', ', $updates) . ' WHERE mysql_updated_id(NULL, ' . self::same($assigned) . ')';
    }

    /**
     * What the translator puts in the WHERE of the DO UPDATE of an upsert: it is always true, and tells InsertIds, for each
     * row that is updated, the id that the row is left with and whether it stays as it was.
     *
     * @param array<string, array{type: string}> $columns   The ones of the table, by name in lower case.
     * @param string|null                        $generated The AUTO_INCREMENT column.
     *
     * @return \Closure(list<array{string, string}>): string
     */
    public static function upsert(ScannedSql $scan, array $columns, ?string $generated): \Closure
    {
        $isList = preg_match('~\bON\s+DUPLICATE\s+KEY\s+UPDATE\s([^;]+?);?\s*$~iD', (string) self::numbered($scan), $match) === 1;
        $isPure = [];
        $kept = null;
        foreach (($isList ? self::assignments($match[1]) : null) ?? [] as $i => [$column, $value]) {
            $isPure[$i] = self::isPure($value, $columns, true);
            if (strcasecmp($column, (string) $generated) === 0 && preg_match('~^LAST_INSERT_ID\s*\(\s*`?' . preg_quote($column, '~') . '`?\s*\)$~Di', $value) === 1) {
                $kept = $i;
            }
        }

        return static function (array $assigned) use ($generated, $isPure, $kept): string {
            $id = $generated === null ? 'NULL' : '`' . $generated . '`';
            $isKnown = true;
            foreach ($assigned as $i => [$column, $value]) {
                $isPureValue = $isPure[$i] ?? false;
                if (strcasecmp($column, (string) $generated) === 0) {
                    // The id that the statement gives to the row, when it is known.
                    $id = $isPureValue ? '(' . $value . ')' : 'NULL';
                }
                if ($i === $kept) {
                    // The row keeps its id.
                    unset($assigned[$i]);
                } elseif (!$isPureValue) {
                    $isKnown = false;
                }
            }

            return 'mysql_updated_id(' . $id . ', ' . ($isKnown ? self::same($assigned) : '0') . ')';
        };
    }

    /**
     * The pieces of an UPDATE and its assignments, with numbered literals: see numbered().
     *
     * @return array{array<int, string>, non-empty-list<array{string, string}>}|null Null when it is not known that the new values can be worked out twice.
     */
    private static function read(ScannedSql $scan, Schema $schema, bool $translated = false): ?array
    {
        $numbered = self::numbered($scan);
        // "a--1" is a comment for SQLite.
        if ($numbered === null || str_contains($numbered, '--') || (!$translated && preg_match('~\b(?:LIMIT|ORDER\s+BY)\b~i', $numbered) === 1) || preg_match(self::UPDATE, $numbered, $match) !== 1) {
            return null;
        }
        $assignments = self::assignments($match[4]);
        $columns = $schema->columns($match[2]);
        foreach ($assignments ?? [] as [$column, $value]) {
            $definition = $columns[strtolower($column)] ?? null;
            if (strcasecmp($value, 'DEFAULT') === 0) {
                // Only the translator knows the literal. An expression such as UUID() must run once.
                if (!$translated || $definition === null || str_contains($definition['extra'], 'default_generated')) {
                    return null;
                }
                continue;
            }
            $type = $definition['type'] ?? '';
            if (!self::isPure($value, $columns, $translated) || (!$translated && isset(self::CONVERTED[$type]) && !self::isKept($type, $value, $scan->literals, $schema->zeroInDate))) {
                return null;
            }
        }

        return $assignments === null ? null : [$match, $assignments];
    }

    /**
     * The condition that a row already has what it is given.
     *
     * Byte by byte: a text that only changes its case is another one. The sign makes it a value and not a column, so SQLite
     * compares it as the type of the column that it is written to, which is how it would be stored: next to a column of
     * numbers it would read the text '05' as 5. And with it TRUE is 1, and not the test of what is true.
     *
     * @param array<array{string, string}> $assigned Each column and its value.
     */
    private static function same(array $assigned): string
    {
        // Only the last assignment to each column determines the stored row.
        $conditions = [];
        foreach ($assigned as [$column, $value]) {
            $conditions[strtolower($column)] = "`$column` IS (+($value)) COLLATE `BINARY`";
        }

        return implode(' AND ', $conditions) ?: '1';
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
     * translator converts other values before it checks whether they would change a row.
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
    private static function isPure(string $value, array $columns, bool $translated): bool
    {
        // The translator replaces a read of a user variable with its literal value.
        if (str_starts_with($value, '@')) {
            return $translated && preg_match('~^@[\w$.]+$~D', $value) === 1;
        }
        if (str_starts_with($value, '(') && preg_match('~^\(\s*SELECT\s+(?:[+-]?\d+|\x00\d+\x00|NULL)\s*\)$~iD', $value) === 1) {
            return true;
        }
        if (preg_match(self::VALUE, $value) !== 1) {
            return false;
        }
        preg_match_all(self::WORDS, $value, $words, PREG_SET_ORDER);
        foreach ($words as $word) {
            $isKnown = match (true) {
                ($word[3] ?? '') !== '' => isset(self::PURE[strtoupper($word[2])]),
                $word[1] !== '' => isset($columns[strtolower($word[1])]),
                default => isset(self::WORDS_IN_VALUES[strtoupper($word[2])]) || isset($columns[strtolower($word[2])]),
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
}
