<?php

declare(strict_types=1);

namespace MysqlSqliteBridge;

/**
 * Decides whether a MySQL statement means the same thing to SQLite as it is.
 *
 * The answer is conservative: a statement is only sent straight to SQLite when
 * everything in it is known to be read the same way by both, and by the
 * translator. Anything unknown goes to the translator. A wrong "no" costs
 * time; a wrong "yes" would return different data.
 */
final class PassthroughPolicy
{
    public const SELECT = 'SELECT';
    public const INSERT = 'INSERT';
    public const REPLACE = 'REPLACE';
    public const UPDATE = 'UPDATE';
    public const UPSERT = 'UPSERT';
    public const DELETE = 'DELETE';

    /**
     * Constructs that SQLite rejects, reads differently from MySQL, or that the
     * translator rewrites. Matched against the skeleton, so never against data.
     */
    private const RISKY = [
        // SQLite reads :name, @name and even MySQL column names like $fee as parameters.
        '~\|\|~', '~&&~', '~<=>~', '~[:@$]~', '~\^~', '~\{~', '~;\s*\S~', '~==~', '~\[~',
        '~\bLIMIT\s+-~i', '~\b(?:RETURNING|CONFLICT|GLOB|NULLS)\b~i',
        // SQLite calls the key of any table ROWID, OID and _ROWID_, and an UPDATE would change it.
        '~\b(?:ROWID|OID|_ROWID_|XOR|DIV|MOD|REGEXP|RLIKE|BINARY|CAST|CONVERT|INTERVAL|DUAL|IGNORE|DUPLICATE|STRAIGHT_JOIN|PARTITION)\b~i',
        '~\bSQL_[A-Z_]+\b~i', '~\bFOR\s+UPDATE\b~i', '~\bLOCK\s+IN\b~i', '~\b(?:USE|FORCE)\s+(?:INDEX|KEY)\b~i',
        '~\bINTO\s+(?:OUTFILE|DUMPFILE)\b~i', '~\b0x[0-9a-f]+\b~i', '~\b0b[01]+\b~i',
        '~\b[xbn]\?~i', '~\b_[a-z0-9]+\s*\?~i', '~\?\s*\?~', '~\b(?:DATE|TIME|TIMESTAMP)\s*\?~i',
        '~\b(?:INFORMATION_SCHEMA|PERFORMANCE_SCHEMA|MYSQL)\s*\.~i', '~\b_wp_sqlite_~i', '~\bsqlite_~i',
        // The time now, in words that SQLite does not have: it would read a column of that name.
        '~\b(?:UTC_(?:DATE|TIME|TIMESTAMP)|LOCALTIME(?:STAMP)?)\b~i',
    ];

    /**
     * Words that may be followed by "(": SQL keywords, and the functions that
     * SQLite implements natively with the result the translator would give.
     */
    private const CALLABLE = [
        'ALL' => true, 'AND' => true, 'AS' => true, 'BY' => true, 'DISTINCT' => true, 'ELSE' => true,
        'EXISTS' => true, 'FROM' => true, 'HAVING' => true, 'IN' => true, 'JOIN' => true, 'NOT' => true,
        'ON' => true, 'OR' => true, 'SELECT' => true, 'THEN' => true, 'UNION' => true, 'USING' => true,
        'VALUES' => true, 'WHEN' => true, 'WHERE' => true,
        'ABS' => true, 'AVG' => true, 'COALESCE' => true, 'CONCAT' => true, 'COUNT' => true, 'IFNULL' => true,
        'LOWER' => true, 'LTRIM' => true, 'MAX' => true, 'MIN' => true, 'MYSQL_AVG_DOUBLE' => true, 'MYSQL_COMPARE' => true, 'MYSQL_DECIMAL_TEXT' => true, 'MYSQL_DOUBLE_TEXT' => true, 'MYSQL_EXACT' => true, 'MYSQL_FOLD' => true, 'MYSQL_PATTERN' => true, 'MYSQL_POSITION' => true, 'MYSQL_SUM_DOUBLE' => true, 'NULLIF' => true,
        'MYSQL_CHAR_LENGTH' => true, 'MYSQL_RIGHT_BYTES' => true, 'MYSQL_SUBSTRING' => true, 'MYSQL_SUBSTRING_BYTES' => true,
        'QUOTE' => true, 'REPLACE' => true, 'RTRIM' => true, 'SUBSTR' => true, 'SUBSTRING' => true,
        'SUM' => true, 'TRIM' => true, 'UPPER' => true,
    ];

    private const IDENTIFIER = '`?([A-Za-z0-9_$]+)`?';

    /** In the statement for SQLite: a string or a quoted name, and a group that may have them inside. */
    private const QUOTED = '\'[^\']*+(?:\'\'[^\']*+)*+\'|`[^`]*+`';
    private const GROUP = '(\((?:[^()\'`]++|' . self::QUOTED . '|(?1))*+\))';

    /** Both verbs store a new row and have the same column and value checks. */
    public static function isInsert(string $kind): bool
    {
        return $kind === self::INSERT || $kind === self::REPLACE;
    }

    /**
     * The statement kind when the statement may run on SQLite unchanged, or null.
     */
    public static function directKind(ScannedSql $scan): ?string
    {
        if ($scan->sqlite === null) {
            return null;
        }

        $skeleton = $scan->skeleton;
        $start = strspn($skeleton, " \t\r\n(");
        $kind = strtoupper(substr($skeleton, $start, strcspn($skeleton, " \t\r\n(", $start)));
        if ($kind !== self::SELECT && self::writeTarget($kind, $skeleton) === null) {
            return null;
        }
        if (self::isInsert($kind) && preg_match('~\bDEFAULT\b|\(\s*\)~i', $skeleton) === 1) {
            return null;
        }
        // One by one: see Rewriter::EXPRESSIONS.
        foreach (self::RISKY as $pattern) {
            if (preg_match($pattern, $skeleton) === 1) {
                return null;
            }
        }
        if (!self::callsAreKnown($kind, $skeleton) || !self::likeIsSafe($scan) || self::hasDateLiteral($scan)) {
            return null;
        }

        return $kind;
    }

    /** Bind only strings. An integer bound as text could change what SQLite stores or compares. */
    public static function bindsStrings(string $kind, ScannedSql $scan): bool
    {
        $sql = $scan->skeleton;
        if ($scan->literals === [] || substr_count($sql, '?') !== count($scan->literals)) {
            return false;
        }
        if ($kind === self::INSERT) {
            return preg_match('~\bVALUES\s*\(\s*(?:\?|NULL|-?\d+)(?:\s*,\s*(?:\?|NULL|-?\d+))*+\s*\)\s*;?\s*$~iD', $sql) === 1;
        }

        // A placeholder in the projection changes column names. A digit after it changes its index.
        return $kind === self::SELECT && !str_contains($sql, '--') && preg_match('~\?\d~', $sql) === 0
            && preg_match('~^\s*SELECT\s+(?:[\w*.,]++|\s++|`[^`]*`)+?\s+FROM\s+' . self::IDENTIFIER . '\s+WHERE\s~i', $sql) === 1;
    }

    /** @return array{string, int}|null A filter that can use one integer parameter, including on 32-bit PHP. */
    public static function integerFilter(string $kind, ScannedSql $scan): ?array
    {
        if (($kind !== self::SELECT && $kind !== self::DELETE) || $scan->sqlite !== $scan->skeleton || str_contains($scan->skeleton, '?')) {
            return null;
        }
        // Only a whole comparison at the end. Nothing in the result list can change its name.
        if (preg_match('~\bWHERE\s+(?:\w+\.)?\w+\s*=\s*(-?\d{1,9})(?:\s+ORDER\s+BY\s+[\w.,\s]++)?\s*;?\s*$~iD', $scan->skeleton, $matches, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }
        [$number, $offset] = $matches[1];

        return [substr_replace($scan->skeleton, '?', $offset, strlen($number)), (int) $number];
    }

    /** For a page of results, let SQLite sort ASCII only where each control byte has a weight. */
    public static function ordered(string $sqlite, Schema $schema): string
    {
        $pattern = '~^\s*SELECT\s+(?:[\w*.,]++|\s++|`[^`]*`)+?\s+FROM\s+' . self::IDENTIFIER
            . '\s+ORDER\s+BY\s+\Kmysql_fold\((`?\w+`?)(, (?:45|255))?\)(?=\s*(?:(?:ASC|DESC)\s*)?(?:,\s*`?\w+`?\s*(?:(?:ASC|DESC)\s*)?)*LIMIT\s+\d)~i';
        if (preg_match($pattern, $sqlite, $match, PREG_OFFSET_CAPTURE) !== 1) {
            return $sqlite;
        }
        $column = $match[2][0];
        if ($schema->storage($match[1][0], trim($column, '`')) !== 'TEXT') {
            return $sqlite;
        }

        $order = $match[3][0] ?? '';
        // For the default Unicode collation only the text needs to cross into PHP for each row.
        if ($order === ', 255') {
            return substr_replace($sqlite, "mysql_sort($column)", $match[0][1], strlen($match[0][0]));
        }
        // Every text is below the empty BLOB. A NUL stops LENGTH and NOCASE, so escape it and its escape byte.
        $ascii = $order === '' ? $column : "rtrim($column)";
        $key = "CASE WHEN $column < X'' AND length($column) = length(CAST($column AS BLOB)) AND instr($column, char(1)) = 0"
            . " THEN $ascii ELSE mysql_order($column$order) END COLLATE NOCASE";

        return substr_replace($sqlite, $key, $match[0][1], strlen($match[0][0]));
    }

    /**
     * CONCAT() as the translator writes it, see Calls. SQLite has a function with that name since 3.44, and there NULL
     * is an empty text.
     *
     * @param array<string, string> $names What each call was, by what it is now: a column without an alias has it for a name.
     *
     * @return string|null Null for what has to go to the translator: an argument that is missing, which is an error, only
     *                     one, which stays the number that it is, or two calls that would have the same name.
     */
    public static function concatenated(string $sqlite, array &$names = []): ?string
    {
        if (stripos($sqlite, 'CONCAT') === false) {
            return $sqlite;
        }
        $isKnown = true;
        $written = preg_replace_callback('~' . self::QUOTED . '|\bCONCAT\s*' . self::GROUP . '~i', static function (array $m) use (&$names, &$isKnown): string {
            if (!isset($m[1])) {
                return $m[0];
            }
            preg_match_all('~(?:^|,)((?:' . self::QUOTED . '|(\((?:[^()\'`]++|' . self::QUOTED . '|(?2))*+\))|[^()\'`,])*+)~', substr($m[1], 1, -1), $found);
            $arguments = array_map(static fn (string $argument): ?string => trim($argument) === '' ? null : self::concatenated($argument), $found[1]);
            $isKnown = $isKnown && count($arguments) > 1 && !in_array(null, $arguments, true);
            $written = '((' . implode(') || (', $arguments) . '))';
            // Two that are not written in the same way, as concat(a, b) and CONCAT(a, b), have two names.
            $isKnown = $isKnown && ($names[$written] ??= $m[0]) === $m[0];

            return $written;
        }, $sqlite);

        return $isKnown ? $written : null;
    }

    /**
     * The table a simple write targets, and the columns an INSERT or REPLACE lists.
     *
     * @return array{table: string, columns: list<string>}|null Null when the statement is not
     *                                                          a single-table write in its plain form.
     */
    public static function writeTarget(string $kind, string $skeleton): ?array
    {
        $pattern = match ($kind) {
            self::INSERT, self::REPLACE => '~^\s*' . $kind . '\s+INTO\s+' . self::IDENTIFIER . '\s*\(([^()]*)\)\s*VALUES\s*\(~i',
            self::UPDATE => '~^\s*UPDATE\s+' . self::IDENTIFIER . '\s+SET\s~i',
            self::DELETE => '~^\s*DELETE\s+FROM\s+' . self::IDENTIFIER . '\s*(?:WHERE\s[^;]*)?;?\s*$~i',
            default => null,
        };
        if ($pattern === null || preg_match($pattern, $skeleton, $match) !== 1) {
            return null;
        }
        // UPDATE and DELETE take ORDER BY and LIMIT in MySQL; SQLite is not built with them.
        if (!self::isInsert($kind) && preg_match('~\b(?:ORDER\s+BY|LIMIT)\b~i', $skeleton) === 1) {
            return null;
        }

        $columns = [];
        if (self::isInsert($kind)) {
            foreach (explode(',', $match[2]) as $column) {
                $columns[] = strtolower(trim($column, " \t\r\n`"));
            }
        }

        return ['table' => $match[1], 'columns' => $columns];
    }

    /**
     * Whether the translator would store what the statement gives to some columns just as it is written.
     *
     * @param array<string, string> $types The type of each of those columns, or "auto_increment", by name.
     */
    public static function storesAsWritten(string $kind, ScannedSql $scan, array $types): bool
    {
        // With parentheses inside a value, it is not a plain list.
        $pattern = self::isInsert($kind) ? '~\)\s*VALUES\s*((?:\([^()]*\)\s*(?:,\s*(?=\()|;?\s*$))+)$~iD' : '~\bSET\s+([^()]*?)\s*(?:\bWHERE\b.*)?;?\s*$~isD';
        if (preg_match($pattern, $scan->skeleton, $match) !== 1) {
            return false;
        }
        $names = self::writeTarget($kind, $scan->skeleton)['columns'] ?? [];
        $literal = 0;
        foreach (self::isInsert($kind) ? explode(')', rtrim($match[1], "; \t\r\n")) : [$match[1]] as $row) {
            foreach (explode(',', ltrim($row, " \t\r\n,(")) as $i => $value) {
                if ($kind === self::UPDATE) {
                    [$name, $value] = explode('=', $value, 2) + [1 => ''];
                    $names[$i] = strtolower(trim((string) preg_replace('~^.*\.~s', '', $name), " \t\r\n`"));
                }
                $value = trim($value);
                $type = $types[$names[$i] ?? ''] ?? null;
                if ($type !== null && strcasecmp($value, 'NULL') !== 0 && $value !== '') {
                    $text = $value === '?' ? $scan->literals[$literal] : null;
                    $isKept = match ($type) {
                        'char', 'varchar' => $text !== null ? $type === 'varchar' || !str_ends_with($text, ' ')
                            : is_numeric($value) || strcasecmp(trim($value, '`'), $names[$i]) === 0,
                        'auto_increment' => preg_match('~^[1-9]\d{0,17}$~D', $text ?? $value) === 1,
                        default => $text !== null && Dates::toStore($type, $text) === $text && ($type !== 'timestamp' || Dates::inTimestampRange($text)),
                    };
                    if (!$isKept) {
                        return false;
                    }
                }
                $literal += substr_count($value, '?');
            }
        }

        return true;
    }

    private static function callsAreKnown(string $kind, string $skeleton): bool
    {
        if (self::isInsert($kind)) {
            // "INSERT INTO name (" is a column list, not a call.
            $skeleton = (string) preg_replace('~^\s*' . $kind . '\s+INTO\s+' . self::IDENTIFIER . '~i', '', $skeleton);
        }
        preg_match_all('~([A-Za-z_][A-Za-z0-9_$]*)\s*\(~', $skeleton, $matches);
        $substrings = false;
        foreach ($matches[1] as $name) {
            $name = strtoupper($name);
            if (!isset(self::CALLABLE[$name])) {
                return false;
            }
            $substrings = $substrings || $name === 'SUBSTR' || $name === 'SUBSTRING';
        }

        return !$substrings || self::substringsAreSafe($skeleton);
    }

    /** SQLite reads a position of 0, and negative positions and lengths, in another way. */
    private static function substringsAreSafe(string $skeleton): bool
    {
        preg_match_all('~\bSUBSTR(?:ING)?\s*(?=(\((?:[^()]++|(?1))*+\)))~i', $skeleton, $calls);
        foreach ($calls[1] as $call) {
            $arguments = array_map('trim', explode(',', (string) preg_replace('~(\((?:[^()]++|(?1))*+\))~', '', substr($call, 1, -1))));
            if (preg_match('~^[1-9]\d*$~D', $arguments[1] ?? '') !== 1 || preg_match('~^\d+$~D', $arguments[2] ?? '0') !== 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * MySQL escapes LIKE wildcards with a backslash by default; SQLite has no default.
     */
    private static function likeIsSafe(ScannedSql $scan): bool
    {
        $likes = preg_match_all('~\bLIKE\b~i', $scan->skeleton);
        if ($likes === 0) {
            return true;
        }
        if ($likes === preg_match_all('~\bESCAPE\b~i', $scan->skeleton)) {
            return true;
        }

        return !$scan->hasBackslash && $likes === preg_match_all('~\bLIKE\s*\?~i', $scan->skeleton);
    }

    private static function hasDateLiteral(ScannedSql $scan): bool
    {
        foreach ($scan->literals as $literal) {
            if (self::changesAsDate($literal)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the translator would change a string because it looks like a date: it adds
     * the zeros that are missing, turns ISO 8601 into MySQL's format, and replaces a
     * datetime that does not exist with zeros.
     */
    public static function changesAsDate(string $literal): bool
    {
        // No "D" modifier: the translator's own test accepts a final line break too.
        if (preg_match('~^\d{4}-\d{1,2}-\d{1,2}(?:([ T])\d{1,2}:\d{1,2}:\d{1,2}(Z)?)?$~', $literal, $match) !== 1) {
            return false;
        }
        [$separator, $zone] = [$match[1] ?? '', $match[2] ?? ''];
        if (($separator === 'T' && $zone === 'Z') || preg_match('~^\d{4}-\d\d-\d\d(?:[ T]\d\d:\d\d:\d\dZ?)?$~D', $literal) !== 1) {
            return true;
        }

        return $separator === ' ' && $zone === '' && $literal !== '0000-00-00 00:00:00' && strtotime($literal) === false;
    }
}
