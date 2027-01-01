<?php

declare(strict_types=1);

namespace MysqlSqliteBridge;

/**
 * Rewrites the few MySQL constructs that neither SQLite nor the translator
 * accepts into an equivalent that the translator does accept, and leaves the
 * expressions to Expressions.
 *
 * It works on the skeleton, so it never looks inside string literals, and it
 * returns the statement untouched unless one of the constructs is present.
 */
final class Rewriter
{
    /** A cheap test for the constructs that this class rewrites by itself. */
    private const TRIGGER = '~18446744073709551615|\b(?:HIGH_PRIORITY|SQL_\w*(?:CACHE|RESULT))\b|\bGROUP_CONCAT\s*\(|\b(?:POSITION|EXTRACT)\s*\(|\bCOLLATE\b|\bESCAPE\b|\bAGAINST\s*\(~i';

    /** The statements that have expressions. Never a table definition: a schema must not depend on our functions. */
    private const STATEMENT = '~^\s*(?:\(|(SELECT|DELETE|WITH|(INSERT|REPLACE|UPDATE))\b)~i';

    /**
     * A cheap test for what Expressions may change: anything but plain columns compared
     * with literals or with each other. It may be wrong only by saying yes.
     *
     * They are apart because PCRE discards a short pattern at once, and tries a long list of
     * alternatives at every character: together they take six times longer in PHP-WASM.
     */
    private const EXPRESSIONS = [
        '~^\s*\(~', '~<=>~', '~\|\|~', '~&&~', '~!(?!=)~', '~[/%&|^+]~', '~<<~', '~>>~',
        '~\*(?!\s*(?:FROM\b|[,)]|$))~i', '~[\w`)?]\s*-~', '~-\s*[^\d\s.]~',
        '~\b(?:DIV|MOD|XOR|HAVING|WITH|UNION|EXCEPT|INTERSECT|CASE|NULLIF|STRAIGHT_JOIN)\b~i',
        // A subquery in FROM: its columns may be computed.
        '~(?:\b(?:FROM|JOIN)|,|\()\s*\(\s*SELECT\b~i',
        // The result of a call, a string or a number on the left.
        '~[)?]\s*(?:[<>=]|!=|(?:NOT\s+)?(?:IN|BETWEEN)\b)~i', '~(?<![\w`.])\d+(?:\.\d*)?\s*(?:[<>=]|!=|(?:NOT\s+)?(?:IN|BETWEEN)\b)~i',
        '~(?:\b(?:END|NULL|TRUE|FALSE)|_bin|_c[is](?:_ks)?)\s*(?:[<>=]|!=|(?:NOT\s+)?(?:IN|BETWEEN)\b)~i',
        // Something on the left of a call.
        '~(?:(?:[<>=]|\bBETWEEN(?:\s+\S+\s+AND)?)\s*(?:`?\w+`?\s*)?|\bIN\s*\([^()]*)\(~i',
        // A comparison in ORDER BY or GROUP BY, where a date may have an alias.
        '~\bBY\b[^;]*(?:[<>=]|\b(?:IN|BETWEEN)\b)~i',
        // Bytes, which are not compared like a text.
        '~\bBINARY\b~i', '~_bin\s+(?:NOT|LIKE|REGEXP|RLIKE)\b~i', '~\b(?:[xb]|_\w+)\s*\?~i', '~\b\d+\.?\d*[eE][+-]?\d~',
        '~\b(?:CAST|CONVERT|ROUND|FORMAT|CHAR(?:ACTER)?_LENGTH|SUBSTR(?:ING)?|MID|LEFT|RIGHT|LPAD|RPAD|REPEAT|SPACE|INSERT|FROM_DAYS|LOWER|UPPER|LCASE|UCASE|JSON_EXTRACT|GREATEST|LEAST|FIELD|STRCMP|FIND_IN_SET)\s*\(~i', '~\b(?:DATE|TIME|TIMESTAMP)\s*\?~i',
        '~\bCOUNT\s*\(\s*DISTINCT\b[^()]*,~i',
        // The time now as a word, which is a date like the call that gives one.
        '~\b(?:(?:CURRENT|UTC)_(?:DATE|TIME)|LOCALTIME|(?:NOW|CURTIME|SYSDATE)\s*\(\s*\d)~i',
    ];

    /** How many rows a query has: nothing uses its columns. */
    private const COUNTED = '~^\s*SELECT\s+COUNT\s*\(\s*\*\s*\)(?:\s+(?:AS\s+)?[\w`]+)?\s+FROM\s*(\((?:[^()]++|(?1))*+\))\s*(?:AS\s+)?[\w`]+\s*;?\s*$~iD';

    /** A number written with decimals or an aggregate that gives a DECIMAL for integer inputs. */
    private const FRACTION = '~(?<![\w.])(?:\d+\.(?![a-z_$])|\.\d)|\b(?:SUM|AVG)\s*\(~i';

    /** What a SELECT gives, up to its FROM: the subqueries that it has in parentheses are a part of it. */
    private const SELECTED = '~\bSELECT\b((?:(?!\bFROM\b)[^()]|(\((?:[^()]++|(?2))*+\)))*+)~i';

    /** All the columns, in a list of values. */
    private const STAR = '~\*\s*(?:,|FROM\b|$)~i';

    /** A number that a column may be compared with: it only matters if the column has text or dates. */
    private const WITH_NUMBER = '~(' . self::NAME . ')\s*(?:[<>]=?|(?:NOT\s+)?BETWEEN(?:\s+\S+\s+AND)?)[\s<>=]*[-\d.]~i';

    /** A column that is compared with texts, selected, written, or sorted by: where an ENUM is only its text. */
    private const ONLY_TEXT = [
        '~\bINTO\s+' . self::NAME . '\s*\([^()]*\)~i',
        '~(?<=\bWHERE|\bAND|\bOR|\bON|\bHAVING|\bNOT|\bSET|[(,])\s*' . self::NAME . '\s*(?:(?:<=>|<>|!=|[<>]=?|=|\bLIKE\b)\s*\?|(?:\bNOT\s+)?\bIN\s*\([\s?,]*\)|\bIS\s+(?:NOT\s+)?NULL\b)(?=\s*(?:$|[),;]|(?:AND|OR|WHERE|GROUP|ORDER|HAVING|LIMIT|UNION|FOR|THEN)\b))~i',
        '~(?<=\bSELECT|\bDISTINCT|\bBY|,)\s*' . self::NAME . '(?:\s+(?:ASC|DESC)\b)?(?=\s*(?:$|[,;]|(?:FROM|ORDER|HAVING|LIMIT|UNION)\b))~i',
    ];

    /** Two columns that may be dates, and a number that may be one. */
    private const WITH_DATE = ['~(?:[<>]=?|\bBETWEEN\b)\s*[A-Za-z_`]~i', '~\b0*(?:\d\d)?\d\d[01]\d[0-3]\d(?:\d{6})?\b~'];

    /** The names in a comparison. They only matter if one is a date: a search by a key has to stay cheap. */
    private const NAMES = '~' . self::NAME . '(?=\s*(?:!?=|(?:NOT\s+)?(?:IN|BETWEEN)\b))|=\s*' . self::NAME . '|\bIN\s*\([^()]*|\bAND\s+' . self::NAME . '~i';
    private const NAME = '(?:`(?:[^`]|``)*`|[\w$\x80-\xff]++)(?:\s*\.\s*(?:`(?:[^`]|``)*`|[\w$\x80-\xff]++))*';

    /** Where the rows are compared with each other, and a function that may give text: it needs a collation. */
    private const COMPARED = '~\b(?:BY|DISTINCT|MAX|MIN)\b~i';
    private const TEXT = '~\b(?!(?:COUNT|SUM|AVG|MIN|MAX|IN|VALUES|AND|OR|ON|WHERE|FROM|JOIN|NOT|EXISTS|AS|BY|SELECT|ABS|FLOOR|CEIL|ROUND|RAND|LENGTH|DISTINCT)\b)[A-Za-z_]\w*\s*\(~i';

    /** A string that may be a date. One that looks like a time is a date too where a date is stored. */
    private const DATE = '\d{4}-\d{1,2}-\d{1,2}|\d{8}(?:\d{6})?$|\d+:\d+(?::\d+(?:\.\d*)?)?$';

    /** A string with a number that may need rounding. */
    private const DECIMAL = '-?\d*(?:\.\d+(?:e[+-]?\d+)?|\.?e[+-]?\d+)$';

    /** A column list followed by the same tuple of quoted values at least twice. */
    private const QUOTED_BATCH = '~^\s*INSERT\s+INTO\s+`?([\w$]+)`?\s*\(([`\w$,\s]+)\)\s*VALUES\s*'
        . '(\(\s*\?(?:\s*,\s*\?)*+\s*\))(?:\s*,\s*\3)++\s*;?\s*$~i';

    /** A number that is only a value: no date has less than six digits. ORDER BY 2 and what is in a quoted name do not count. */
    private const VALUE = '~`[^`]*+`(*SKIP)(*FAIL)|(?:[=<>(]|\bLIMIT|\bOFFSET)\s*+\K[1-9]\d{0,4}(?![\w.$\x80-\xff])~i';

    /** The longest statement that has a shape. The others are a few long lists. */
    private const LONGEST = 2000;

    /** What a statement that writes has when a value may need rounding: decimals or an expression. */
    private const ROUNDED = '~\de[+-]?\d|\.\d|\bSELECT\b|[=,(]\s*(?!VALUES\b)[A-Za-z_]\w*\s*\(|=\s*\(~i';

    /** An assignment after another one, whose value may have a column that the first one changed. */
    private const ASSIGNED = '~,\s*' . self::NAME . '\s*=\s*+(?!NULL\b|\?|\d+\s*(?:,|WHERE\b|$))~i';

    /** A string literal in the numbered skeleton: NUL, its index, NUL. */
    private const LITERAL = '\x00\d+\x00';

    /** What trim() may take away: by default it takes the NUL of a literal too. */
    private const BLANKS = " \t\r\n";

    /** What can stand on either side of an operator: a group, a call, a name, a number or a literal. */
    private const OPERAND = '(?:(?:[A-Za-z_][A-Za-z0-9_$]*\s*)?(\((?:[^()]++|(?-1))*+\))|[A-Za-z0-9_$.`]+|\x00\d+\x00)';

    /**
     * @param Schema|null $schema        Tells the type of a column. Without it, only what the statement says is known.
     * @param bool        $roundIntegers See Expressions::rewrite().
     * @param list<bool>  $doubles       See Expressions::rewrite().
     * @param bool        $isPlain       Gets whether nothing was found to change, so that it is the same for all the statements with this shape(),
     *                                   and so are the doubles and the scales.
     * @param list<int|string|null> $scales See Expressions::rewrite().
     */
    public static function rewrite(string $sql, ScannedSql $scan, ?Schema $schema = null, bool $roundIntegers = false, array &$doubles = [], bool &$isPlain = false, array &$scales = []): string
    {
        $doubles = $scales = [];
        $skeleton = $scan->skeleton;
        if (isset($schema->orders[$skeleton]) && !$roundIntegers && self::shape($scan) !== null) {
            return self::spelled($schema->orders[$skeleton], $scan->literals);
        }
        $constructs = preg_match(self::TRIGGER, $skeleton) === 1;
        $expressions = self::hasExpressions($scan, $schema) || ($roundIntegers && !str_contains($skeleton, '/*!'));
        $isPlain = !$constructs && !$expressions;
        $decimals = !$expressions && self::hasDecimals($scan, $schema);
        $hasTexts = $schema !== null && preg_match('~\b(?:LIKE|ORDER\s+BY)\b~i', $skeleton) === 1 && preg_match(self::STATEMENT, $skeleton) === 1 && !str_contains($skeleton, '/*!');
        if ((!$constructs && !$expressions && !$decimals && !$hasTexts) || !$scan->terminated || str_contains($skeleton, "\0")) {
            return $sql;
        }
        $parts = explode('?', $skeleton);
        if (count($parts) !== count($scan->literals) + 1) {
            // A placeholder that is not a literal: the numbering would be wrong.
            return $sql;
        }

        $numbered = $parts[0];
        foreach ($scan->literals as $i => $literal) {
            $numbered .= "\0" . $i . "\0" . $parts[$i + 1];
        }

        $literals = $scan->literals;
        // What the constructs were, by what they have become: a column without an alias is called like that.
        $names = [];
        $rewritten = $constructs ? self::constructs($numbered, $literals, $names, $schema) : $numbered;
        if ($hasTexts) {
            $rewritten = Accents::ignore($rewritten, $literals, $schema, $names);
        }
        if ($expressions || $decimals || $names !== []) {
            $rewritten = Expressions::rewrite($rewritten, $literals, $schema, $roundIntegers, $names, $doubles, $scales);
        }
        if ($rewritten === $numbered) {
            return $sql;
        }
        // ORDER BY alone depends on column types, not on the strings. Keep numbers such as LIMIT in the key.
        if ($isPlain && !$decimals && $names === [] && $schema !== null && $schema->isKnown && self::shape($scan) !== null) {
            if (count($schema->orders) >= 32) {
                $schema->orders = [];
            }
            $schema->orders[$skeleton] = $rewritten;
        }
        $isPlain = false;

        return self::spelled($rewritten, $literals);
    }

    /**
     * What is alike in the statements that only differ in their values, for the ones where a value does not count.
     *
     * Null when it may: a date that needs rewriting, a decimal, a LIKE pattern or something SQLite cannot read.
     */
    public static function shape(ScannedSql $scan): ?string
    {
        if ($scan->sqlite === null || strlen($scan->skeleton) > self::LONGEST || stripos($scan->skeleton, 'LIKE') !== false
            || self::needsLiterals($scan, true)) {
            return null;
        }

        // A "?" that is not a literal is one more.
        return count($scan->literals) . preg_replace(self::VALUE, '1', $scan->skeleton);
    }

    /** A valid whole second among string literals needs no rewriting. Numbers can be short dates such as 101. */
    private static function needsLiterals(ScannedSql $scan, bool $decimals, ?Schema $schema = null): bool
    {
        $pattern = $decimals ? '~^(?:' . self::DATE . '|' . self::DECIMAL . ')~Di' : '~^(?:' . self::DATE . ')~D';
        if ($scan->literals === [] || ($special = preg_grep($pattern, $scan->literals)) === []) {
            return false;
        }
        // A batch of quoted coordinates needs no rounding. Matching the same tuple each time
        // lets the original literal index tell the column, also in the last row.
        if ($schema !== null && preg_match(self::QUOTED_BATCH, $scan->skeleton, $batch) === 1) {
            $columns = $schema->columns($batch[1]);
            $floating = [];
            foreach (explode(',', strtolower($batch[2])) as $name) {
                $type = $columns[trim(trim($name), '`')]['type'] ?? null;
                if (!in_array($type, ['int', 'bigint', 'varchar', 'text', 'float', 'double'], true)) {
                    return true;
                }
                $floating[] = $type === 'float' || $type === 'double';
            }
            $width = substr_count($batch[3], '?');
            if ($width !== count($floating) || count($scan->literals) !== substr_count($scan->skeleton, '?')) {
                return true;
            }
            foreach ($special as $index => $literal) {
                if (!$floating[$index % $width] || preg_match('~^' . self::DECIMAL . '~iD', $literal) !== 1) {
                    return true;
                }
            }

            return false;
        }
        if (preg_match('~^\s*INSERT\s+INTO\s+[`\w$]+\s*\([^()]+\)\s*VALUES\s*\(\s*\?(?:\s*,\s*\?)*+\s*\)\s*;?\s*$~i', $scan->skeleton) !== 1) {
            return true;
        }
        foreach ($special as $literal) {
            if (strlen($literal) !== 19 || !Dates::canonicalDate($literal)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether what a statement reads may show the digits of a scale, which only Expressions tells: a number that is
     * written with decimals, a DECIMAL column by its name, with another one or after a calculation, or all the columns
     * of a table that has one. A conversion to text can need the scale outside the SELECT list too.
     */
    public static function hasDecimals(ScannedSql $scan, ?Schema $schema = null): bool
    {
        // The same as in hasExpressions().
        $skeleton = $scan->skeleton;
        if (preg_match(self::STATEMENT, $skeleton) !== 1 || str_contains($skeleton, '/*!')) {
            return false;
        }
        if (stripos($skeleton, 'CONCAT') !== false || stripos($skeleton, 'LENGTH') !== false) {
            if ($schema?->has('double', self::names($skeleton))) {
                return true;
            }
            $selected = $skeleton;
        } else {
            $selected = preg_match_all(self::SELECTED, $skeleton, $lists) > 0 ? implode(',', $lists[1]) : '';
        }

        // The name of a column may be a DECIMAL in another table, so one of the tables of the statement has to have one.
        return preg_match(self::FRACTION, $selected) === 1 || ($schema !== null
            && (preg_match(self::STAR, $selected) === 1 || $schema->has('decimal', self::names($selected))) && $schema->has('priced', self::names($skeleton)));
    }

    /** Whether a statement may have something for Expressions to change. The schema tells the columns that are dates. */
    public static function hasExpressions(ScannedSql $scan, ?Schema $schema = null): bool
    {
        // What an executable comment holds is code or not depending on the version: leave it to the translator.
        $skeleton = $scan->skeleton;
        if (preg_match(self::STATEMENT, $skeleton, $statement) !== 1 || str_contains($skeleton, '/*!')) {
            return false;
        }
        if (stripos($skeleton, 'COLLATE') !== false && $schema !== null && strcasecmp($statement[1] ?? '', 'SELECT') === 0) {
            return true;
        }
        if (preg_match(self::COUNTED, $skeleton, $counted) === 1) {
            $skeleton = trim(substr($counted[1], 1, -1));
        }
        if (self::matches(self::EXPRESSIONS, $skeleton)
            || (preg_match(self::COMPARED, $skeleton) === 1 && preg_match(self::TEXT, $skeleton) === 1)) {
            return true;
        }
        $writes = isset($statement[2]);
        if ($writes && (preg_match(self::ROUNDED, $skeleton) === 1 || preg_match(self::ASSIGNED, $skeleton) === 1)) {
            return true;
        }
        if (self::needsLiterals($scan, $writes, $schema)) {
            return true;
        }
        // The rest depends on the columns, and a pass takes longer than most statements.
        if ($schema !== null && preg_match_all('~\b(?:SUM|AVG)\s*(\((?:[^()]++|(?1))*+\))~i', $skeleton, $added) > 0 && $schema->has('double', self::names(implode(' ', $added[1])))) {
            return true;
        }
        if (preg_match('~\b(?:LIKE|REGEXP|RLIKE)\b~i', $skeleton) === 1) {
            preg_match_all('~(\S+)\s+(?:NOT\s+)?(?:LIKE|REGEXP|RLIKE)\s+(?:\?[),;]*+(?!\S)|(\S+))~i', $skeleton, $sides);
            $sides = trim(implode(' ', [...$sides[1], ...$sides[2]]));
            // With something else than names, any of the columns may be in it.
            $isPlain = preg_match('~^(?:' . self::NAME . '\s*)+$~D', $sides) === 1;
            $compared = self::names($isPlain ? $sides : $skeleton);
            if ($schema === null || $schema->has('binary', $compared) || $schema->has('bytes', $compared) || preg_match('~\bCOLLATE\s+\w+_bin\b~i', $skeleton) === 1) {
                return true;
            }
        }
        $names = $schema === null ? [] : self::names($skeleton);
        if ($schema !== null && !$writes && preg_match('~(?:(?<!<)[<>]=?|\bBETWEEN\b)\s*\?|\b(?:MIN|MAX)\s*\(~i', $skeleton) === 1 && $schema->has('text', $names)) {
            return true;
        }
        if ($schema !== null && !$writes && ($groups = preg_match_all('~\b(?:GROUP\s+BY|DISTINCT(?:ROW)?)\b~i', $skeleton)) > 0 && $schema->has('collated', $names)) {
            // A qualified key cannot be a position or an alias of a computed value.
            if ($groups > 1 || preg_match('~\bGROUP\s+BY\s+\w+\s*\.\s*(\w+)(?=\s*(?:$|;|ORDER\b|LIMIT\b))~i', $skeleton, $key) !== 1
                || $schema->needsCollation($names, [strtolower($key[1])], false)) {
                return true;
            }
        }
        if ($schema !== null && !$writes && preg_match('~(?:=|<>)\s*[a-z_$`\x80-\xff]|\bIN\s*\(\s*SELECT\b~i', $skeleton) === 1
            && preg_match_all('~(' . self::NAME . ')\s*(?:!?=|<>|(?:NOT\s+)?IN\s*\(\s*SELECT\s+)\s*(' . self::NAME . ')~i', $skeleton, $columns) > 0
            && $schema->has('text', $left = self::names(implode(' ', $columns[1]))) && $schema->has('text', $right = self::names(implode(' ', $columns[2])))
            && $schema->needsCollation($names, [...$left, ...$right], true)) {
            return true;
        }
        if ($schema !== null && $writes && stripos($skeleton, 'SET') !== false && $schema->has('text', $names)
            && ($schema->has('decimal', $names) || $schema->has('double', $names))
            && preg_match('~\bSET\s+' . self::NAME . '\s*=\s*+(?!NULL\b|\?|\d+\s*(?:,|WHERE\b|;|$))~i', $skeleton) === 1) {
            return true;
        }
        if ($schema !== null && $schema->has('list', $names) && self::usesPositions($skeleton, $schema)) {
            return true;
        }
        if ($schema !== null && strcasecmp($statement[1] ?? '', 'SELECT') === 0 && $schema->has('collated', $names)
            && preg_match_all('~(' . self::NAME . ')\s*(?:!?=|(?:NOT\s+)?IN\s*\((?:\s*NULL\s*,)*)\s*[-\d.]~i', $skeleton, $columns) > 0
            && $schema->needsCollation($names, self::names(implode(' ', $columns[1])), false)) {
            return true;
        }
        $hasDate = $schema !== null && $schema->has('date', $names);
        if (self::matches(self::WITH_DATE, $skeleton) && ($writes || $schema === null || $hasDate || $schema->has('binary', $names))) {
            return true;
        }
        if ((strpbrk($skeleton, '<>') !== false || stripos($skeleton, 'BETWEEN') !== false) && preg_match_all(self::WITH_NUMBER, $skeleton, $compared) > 0) {
            $numbers = self::names(implode(' ', $compared[1]));
            if ($schema === null || $schema->has('text', $numbers) || $schema->has('date', $numbers)) {
                return true;
            }
        }

        $hasBytes = $schema !== null && $schema->has('bytes', $names);
        if ($hasBytes && strpbrk($skeleton, '<>') !== false) {
            return true;
        }
        if (($hasDate || $hasBytes) && preg_match_all(self::NAMES, $skeleton, $compared) > 0) {
            $names = self::names(implode(' ', $compared[0]));

            return $schema->has('date', $names) || $schema->has('bytes', $names);
        }

        return false;
    }

    /** Whether a statement may take an ENUM or a SET for a number. Most of them only compare it with texts, select it, write it or sort by it. */
    private static function usesPositions(string $skeleton, Schema $schema): bool
    {
        if (preg_match('~\bIN\s*\((?!\s*SELECT\b)(?![\s?,\d.+-]*\))~i', $skeleton) === 1) {
            return true;
        }

        return $schema->has('list', self::names(preg_replace(self::ONLY_TEXT, ' ', $skeleton) ?? $skeleton));
    }

    /** @param list<string> $patterns */
    private static function matches(array $patterns, string $text): bool
    {
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $text) === 1) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> The names in a piece of a statement, in lower case, and its other words. */
    public static function names(string $sql): array
    {
        preg_match_all('~(?|`((?:[^`]|``)+)`|([\w$\x80-\xff]+))~', strtolower($sql), $names);

        return str_replace('``', '`', $names[1]);
    }

    /** @param list<string> $literals Changed in place when a pattern is rewritten. */
    private static function constructs(string $sql, array &$literals, array &$names, ?Schema $schema): string
    {
        if ($schema?->parse !== null && preg_match('~\bAGAINST\s*\(~i', $sql) === 1) {
            // Before anything else changes: the parser of the translator reads it.
            $sql = Searches::rewrite($sql, $literals, $names, $schema);
        }

        // LIKE 'a|%' ESCAPE '|' becomes LIKE 'a\%': the backslash is the only escape the translator knows.
        $sql = (string) preg_replace_callback(
            '~\bLIKE\s+\x00(\d+)\x00(\s+COLLATE\s+[A-Za-z0-9_]+)?\s+ESCAPE\s*\x00(\d+)\x00~i',
            static function (array $m) use (&$literals): string {
                $escape = $literals[(int) $m[3]];
                if ($escape === '\\' || strlen($escape) !== 1) {
                    return $m[0];
                }
                $literals[(int) $m[1]] = Functions::likeEscape($literals[(int) $m[1]], $escape);

                return 'LIKE ' . "\0" . $m[1] . "\0" . $m[2];
            },
            $sql,
        );
        // A pattern that is only known when the statement runs is converted then.
        $sql = (string) preg_replace_callback(
            '~\bLIKE\s+(' . self::OPERAND . ')(\s+COLLATE\s+[A-Za-z0-9_]+)?\s+ESCAPE\s*(\x00(\d+)\x00)~i',
            static function (array $m) use ($literals): string {
                $escape = $literals[(int) $m[5]];
                if ($escape === '\\' || strlen($escape) !== 1) {
                    return $m[0];
                }

                return 'LIKE like_escape(' . $m[1] . ', ' . $m[4] . ')' . $m[3];
            },
            $sql,
        );

        // What a query asks of MySQL's cache and temporary tables means nothing here.
        do {
            $sql = (string) preg_replace(
                '~\bSELECT\s+(?:(?:ALL|DISTINCT|DISTINCTROW|SQL_CALC_FOUND_ROWS)\s+)*\K(?:HIGH_PRIORITY|SQL_(?:NO_)?CACHE|SQL_(?:SMALL|BIG|BUFFER)_RESULT)\s+~i',
                '',
                $sql,
                -1,
                $removed,
            );
        } while ($removed > 0);

        // MySQL's "no limit": more than SQLite's 64-bit integer can hold.
        $sql = (string) preg_replace('~(?<![0-9])18446744073709551615(?![0-9])~', '9223372036854775807', $sql);

        // The translator adds ESCAPE '\' to every LIKE; an explicit one would be a second clause.
        $sql = (string) preg_replace_callback(
            '~\bESCAPE\s*\x00(\d+)\x00~i',
            static fn (array $m): string => $literals[(int) $m[1]] === '\\' ? '' : $m[0],
            $sql,
        );

        // A binary collation on the pattern is how MySQL asks for a case-sensitive match.
        $sql = (string) preg_replace('~\bLIKE\s+(' . self::OPERAND . ')\s+COLLATE\s+\w+_bin\b~i', 'LIKE BINARY $1', $sql);

        if (preg_match(self::STATEMENT, $sql) !== 1 || str_contains($sql, '/*!')) {
            // Expressions does it for the others, and keeps the name of the column.
            $sql = (string) preg_replace_callback(
                '~\bCOLLATE\s+\w+_bin\s+(NOT\s+)?REGEXP\b~i',
                static fn (array $m): string => (isset($m[1]) ? 'NOT ' : '') . 'REGEXP BINARY',
                $sql,
            );
        }

        // POSITION(a IN b) is LOCATE(a, b).
        $sql = self::eachCall($sql, 'POSITION', static function (string $arguments): ?string {
            $in = self::topLevel($arguments, '~\bIN\b~i');

            return $in === null ? null : 'LOCATE(' . substr($arguments, 0, $in) . ',' . substr($arguments, $in + 2) . ')';
        }, $names);

        // EXTRACT(YEAR FROM x) is YEAR(x).
        $sql = self::eachCall($sql, 'EXTRACT', static function (string $arguments) use (&$literals): ?string {
            if (preg_match('~^\s*(\w+)\s+FROM\b(.*)$~Dis', $arguments, $match) !== 1) {
                return null;
            }
            $unit = strtoupper($match[1]);
            $value = ltrim($match[2], self::BLANKS);
            if (in_array($unit, ['YEAR', 'QUARTER', 'MONTH', 'WEEK', 'DAY', 'HOUR', 'MINUTE', 'SECOND'], true)) {
                return $match[1] . '(' . $value . ')';
            }
            if (!in_array($unit, ['YEAR_MONTH', 'DAY_HOUR', 'DAY_MINUTE', 'DAY_SECOND', 'HOUR_MINUTE', 'HOUR_SECOND', 'MINUTE_SECOND',
                'DAY_MICROSECOND', 'HOUR_MICROSECOND', 'MINUTE_MICROSECOND', 'SECOND_MICROSECOND', 'MICROSECOND'], true)) {
                return null;
            }
            $literals[] = $unit;

            return "EXTRACT_PART(\0" . array_key_last($literals) . "\0, $value)";
        }, $names);

        // GROUP_CONCAT(x ORDER BY y SEPARATOR s) is SQLite's GROUP_CONCAT(x, s ORDER BY y).
        $sql = self::eachCall($sql, 'GROUP_CONCAT', static function (string $arguments) use (&$literals): ?string {
            if (preg_match('~^\s*DISTINCT\s~i', $arguments) === 1) {
                return self::groupConcatDistinct($arguments, $literals);
            }
            $separator = self::topLevel($arguments, '~\s+SEPARATOR\s+~i', $length);
            $end = $separator ?? strlen($arguments);
            $order = self::topLevel(substr($arguments, 0, $end), '~\s+ORDER\s+BY\s~i');
            $value = substr($arguments, 0, $order ?? $end);
            $joined = self::joinValues($value);
            if ($separator === null && $joined === $value) {
                return null;
            }
            $ordering = $order === null ? '' : substr($arguments, $order, $end - $order);

            return 'GROUP_CONCAT(' . $joined . ', ' . ($separator === null ? "','" : substr($arguments, $separator + $length)) . $ordering . ')';
        }, $names);

        return $sql;
    }

    /** GROUP_CONCAT(a, b) joins the values of each row first. In SQLite the second one is the separator. */
    private static function joinValues(string $values): string
    {
        return self::topLevel($values, '~,~') === null ? $values : 'CONCAT(' . trim($values, self::BLANKS) . ')';
    }

    /**
     * A piece of the numbered statement as it was written: two copies of one expression number their literals differently.
     *
     * @param list<string> $literals
     */
    public static function spelled(string $sql, array $literals): string
    {
        return (string) preg_replace_callback(
            '~' . self::LITERAL . '~',
            static fn (array $m): string => SqlScanner::quote($literals[(int) substr($m[0], 1, -1)]),
            $sql,
        );
    }

    /**
     * SQLite's GROUP_CONCAT takes DISTINCT or a separator, not both: use our own aggregate.
     * It can only sort by the value itself, which is what DISTINCT allows in MySQL anyway.
     *
     * @param list<string> $literals Grows when a literal is added.
     */
    private static function groupConcatDistinct(string $arguments, array &$literals): ?string
    {
        $text = static fn (string $sql): string => self::spelled(trim($sql, self::BLANKS), $literals);

        $pattern = '~^\s*DISTINCT\s+(.+?)(?:\s+ORDER\s+BY\s+(.+?)(?:\s+(ASC|DESC))?)?(?:\s+SEPARATOR\s+(\x00\d+\x00))?\s*$~is';
        if (preg_match($pattern, $arguments, $m, PREG_UNMATCHED_AS_NULL) !== 1) {
            return null;
        }
        [, $value, $sort, $direction, $separator] = $m + [null, null, null, null, null];
        $joined = self::joinValues((string) $value);
        if ($sort !== null && $text($sort) !== $text($value)) {
            return null;
        }
        if ($sort === null && $separator === null && $joined === $value) {
            // SQLite does this one itself.
            return null;
        }
        $order = $sort === null ? '' : ", '" . strtoupper($direction ?? 'ASC') . "'";

        if (stripos(ltrim($joined), 'CONCAT(') !== 0) {
            // Before PHP 8.4, a function gets a number in 32 bits.
            $literals[] = 'integer';
            $joined = 'CASE TYPEOF(' . $joined . ") WHEN \0" . array_key_last($literals) . "\0 THEN CAST(" . $joined . ' AS CHAR) ELSE ' . $joined . ' END';
        }

        return 'group_concat_distinct(' . $joined . ', ' . ($separator ?? "','") . $order . ')';
    }

    /**
     * Replace every call of a function whose arguments the callback can rewrite.
     *
     * @param callable(string): ?string $replace Receives the text between the parentheses.
     */
    private static function eachCall(string $sql, string $name, callable $replace, array &$names): string
    {
        $offset = 0;
        while (preg_match('~\b' . $name . '\s*\(~i', $sql, $match, PREG_OFFSET_CAPTURE, $offset) === 1) {
            $start = $match[0][1];
            $open = $start + strlen($match[0][0]);
            $close = self::closing($sql, $open);
            $offset = $open;
            if ($close === null) {
                break;
            }
            $replacement = $replace(substr($sql, $open, $close - $open));
            if ($replacement !== null) {
                $names[$replacement] = substr($sql, $start, $close + 1 - $start);
                $sql = substr($sql, 0, $start) . $replacement . substr($sql, $close + 1);
                $offset = $start + strlen($replacement);
            }
        }

        return $sql;
    }

    /** The offset of the parenthesis that closes the one opened just before $from. */
    private static function closing(string $sql, int $from): ?int
    {
        $depth = 1;
        for ($i = $from, $length = strlen($sql); $i < $length; ++$i) {
            if ($sql[$i] === '(') {
                ++$depth;
            } elseif ($sql[$i] === ')' && --$depth === 0) {
                return $i;
            }
        }

        return null;
    }

    /** The offset of the first match that is not inside parentheses. */
    private static function topLevel(string $text, string $pattern, ?int &$length = null): ?int
    {
        $offset = 0;
        while (preg_match($pattern, $text, $match, PREG_OFFSET_CAPTURE, $offset) === 1) {
            [$found, $at] = $match[0];
            $before = substr($text, 0, $at);
            if (substr_count($before, '(') === substr_count($before, ')')) {
                $length = strlen($found);

                return $at;
            }
            $offset = $at + 1;
        }

        return null;
    }
}
