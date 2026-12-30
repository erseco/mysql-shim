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
    private const TRIGGER = '~18446744073709551615|\b(?:HIGH_PRIORITY|SQL_\w*(?:CACHE|RESULT))\b|\bGROUP_CONCAT\s*\(|\b(?:POSITION|EXTRACT)\s*\(|\bCOLLATE\b|\bESCAPE\b|\bAGAINST\b~i';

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
        '~\b(?:DIV|MOD|HAVING|WITH|UNION|EXCEPT|INTERSECT|CASE|NULLIF|STRAIGHT_JOIN)\b~i',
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
        '~\b(?:CAST|CONVERT|ROUND|FORMAT|LOWER|UPPER|LCASE|UCASE|JSON_EXTRACT|GREATEST|LEAST|FIELD|STRCMP)\s*\(~i', '~\b(?:DATE|TIME|TIMESTAMP)\s*\?~i',
        '~\bCOUNT\s*\(\s*DISTINCT\b[^()]*,~i',
    ];

    /** How many rows a query has: nothing uses its columns. */
    private const COUNTED = '~^\s*SELECT\s+COUNT\s*\(\s*\*\s*\)(?:\s+(?:AS\s+)?[\w`]+)?\s+FROM\s*(\((?:[^()]++|(?1))*+\))\s*(?:AS\s+)?[\w`]+\s*;?\s*$~iD';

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

    /** A string that may be a date. */
    private const DATE = '~^(?:\d{4}-\d{1,2}-\d{1,2}|\d{8}(?:\d{6})?$)~D';

    /** A string with a number that may need rounding. */
    private const DECIMAL = '~^-?\d*(?:\.\d+(?:e[+-]?\d+)?|\.?e[+-]?\d+)$~Di';

    /** A number that is only a value: no date has less than six digits. ORDER BY 2 and what is in a quoted name do not count. */
    private const VALUE = '~`[^`]*+`(*SKIP)(*FAIL)|(?:[=<>(]|\bLIMIT|\bOFFSET)\s*+\K[1-9]\d{0,4}(?![\w.$\x80-\xff])~i';

    /** The longest statement that has a shape. The others are a few long lists. */
    private const LONGEST = 2000;

    /** What a statement that writes has when a value may need rounding: decimals or an expression. */
    private const ROUNDED = '~\d\.\d|\.\d|\bSELECT\b|[=,(]\s*(?!VALUES\b)[A-Za-z_]\w*\s*\(|=\s*\(~i';

    /** An assignment after another one, whose value may have a column that the first one changed. */
    private const ASSIGNED = '~,\s*' . self::NAME . '\s*=\s*+(?!NULL\b|\?|\d+\s*(?:,|WHERE\b|$))~i';

    /** A string literal in the numbered skeleton: NUL, its index, NUL. */
    private const LITERAL = '\x00\d+\x00';

    /** What makes a SELECT give the rows of a search in another order than best first: see bestFirst(). */
    private const UNSORTED = '~\b(?:ORDER\s+BY|GROUP\s+BY|HAVING|DISTINCT(?:ROW)?|OVER|(?:STRAIGHT_)?JOIN|EXCEPT|INTERSECT'
        . '|(?:COUNT|SUM|AVG|MIN|MAX|GROUP_CONCAT|JSON_ARRAYAGG|JSON_OBJECTAGG|BIT_AND|BIT_OR|BIT_XOR|STD\w*|VAR\w*)\s*\()~i';

    /** The statements with a full-text search that have been rewritten: see fulltext(). */
    private static int $runs = 0;

    /** What trim() may take away: by default it takes the NUL of a literal too. */
    private const BLANKS = " \t\r\n";

    /** What can stand on either side of an operator: a group, a call, a name, a number or a literal. */
    private const OPERAND = '(?:(?:[A-Za-z_][A-Za-z0-9_$]*\s*)?(\((?:[^()]++|(?-1))*+\))|[A-Za-z0-9_$.`]+|\x00\d+\x00)';

    /**
     * @param Schema|null $schema        Tells the type of a column. Without it, only what the statement says is known.
     * @param bool        $roundIntegers See Expressions::rewrite().
     * @param list<bool>  $doubles       See Expressions::rewrite().
     * @param bool        $isPlain       Gets whether nothing was found to change, so that it is the same for all the statements with this shape().
     */
    public static function rewrite(string $sql, ScannedSql $scan, ?Schema $schema = null, bool $roundIntegers = false, array &$doubles = [], bool &$isPlain = false): string
    {
        $doubles = [];
        $skeleton = $scan->skeleton;
        $constructs = preg_match(self::TRIGGER, $skeleton) === 1;
        $expressions = self::hasExpressions($scan, $schema) || ($roundIntegers && !str_contains($skeleton, '/*!'));
        $isPlain = !$constructs && !$expressions;
        $hasTexts = $schema !== null && preg_match('~\b(?:LIKE|ORDER\s+BY)\b~i', $skeleton) === 1 && preg_match(self::STATEMENT, $skeleton) === 1 && !str_contains($skeleton, '/*!');
        if ((!$constructs && !$expressions && !$hasTexts) || !$scan->terminated || str_contains($skeleton, "\0")) {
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
        if ($expressions || $names !== []) {
            $rewritten = Expressions::rewrite($rewritten, $literals, $schema, $roundIntegers, $names, $doubles);
        }
        if ($rewritten === $numbered) {
            return $sql;
        }
        $isPlain = false;

        return (string) preg_replace_callback(
            '~' . self::LITERAL . '~',
            static fn (array $m): string => SqlScanner::quote($literals[(int) substr($m[0], 1, -1)]),
            $rewritten,
        );
    }

    /**
     * What is alike in the statements that only differ in their values, for the ones where a value does not count.
     *
     * Null when it may: a date, a number with decimals, a pattern of LIKE, or something that SQLite cannot read.
     */
    public static function shape(ScannedSql $scan): ?string
    {
        if ($scan->sqlite === null || strlen($scan->skeleton) > self::LONGEST || stripos($scan->skeleton, 'LIKE') !== false
            || preg_grep(self::DATE, $scan->literals) !== [] || preg_grep(self::DECIMAL, $scan->literals) !== []) {
            return null;
        }

        // A "?" that is not a literal is one more.
        return count($scan->literals) . preg_replace(self::VALUE, '1', $scan->skeleton);
    }

    /** Whether a statement may have something for Expressions to change. The schema tells the columns that are dates. */
    public static function hasExpressions(ScannedSql $scan, ?Schema $schema = null): bool
    {
        // What an executable comment holds is code or not depending on the version: leave it to the translator.
        $skeleton = $scan->skeleton;
        if (preg_match(self::STATEMENT, $skeleton, $statement) !== 1 || str_contains($skeleton, '/*!')) {
            return false;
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
        if (preg_grep(self::DATE, $scan->literals) !== [] || ($writes && preg_grep(self::DECIMAL, $scan->literals) !== [])) {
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
        if ($schema !== null && $schema->has('list', $names) && self::usesPositions($skeleton, $schema)) {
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

        $sql = self::fulltext($sql, $literals, $names, $schema);

        // POSITION(a IN b) is LOCATE(a, b).
        $sql = self::eachCall($sql, 'POSITION', static function (string $arguments): ?string {
            $in = self::topLevel($arguments, '~\bIN\b~i');

            return $in === null ? null : 'LOCATE(' . substr($arguments, 0, $in) . ',' . substr($arguments, $in + 2) . ')';
        }, $names);

        // EXTRACT(YEAR FROM x) is YEAR(x).
        $sql = self::eachCall($sql, 'EXTRACT', static fn (string $arguments): ?string => preg_match(
            '~^\s*(YEAR|QUARTER|MONTH|WEEK|DAY|HOUR|MINUTE|SECOND)\s+FROM\b(.*)$~Dis',
            $arguments,
            $match,
        ) === 1 ? $match[1] . '(' . ltrim($match[2], self::BLANKS) . ')' : null, $names);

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
     * MATCH (a, b) AGAINST (words [IN BOOLEAN MODE]) becomes a call to our fulltext_match(), which also gets the number of
     * the search in the statement and how to read the rows of the table: see FullText.
     *
     * @param list<string>          $literals Grows when a literal is added.
     * @param array<string, string> $names
     */
    private static function fulltext(string $sql, array &$literals, array &$names, ?Schema $schema): string
    {
        $offset = 0;
        $searches = [];
        $run = null;
        while (preg_match('~\bMATCH\s*\(~i', $outline = self::outline($sql), $match, PREG_OFFSET_CAPTURE, $offset) === 1) {
            $start = $match[0][1];
            $open = $start + strlen($match[0][0]);
            $offset = $open;
            $close = self::closing($outline, $open);
            if ($close === null || preg_match('~\G\s*AGAINST\s*\(~i', $outline, $against, 0, $close + 1) !== 1) {
                continue;
            }
            $from = $close + 1 + strlen($against[0]);
            $end = self::closing($outline, $from);
            if ($end === null) {
                continue;
            }
            $query = substr($sql, $from, $end - $from);
            $mode = 'NATURAL';
            $modifier = self::topLevel($query, '~\s+(?:IN\s+(?:BOOLEAN|NATURAL\s+LANGUAGE)\s+MODE|WITH\s+QUERY\s+EXPANSION)\b~i');
            if ($modifier !== null) {
                if (preg_match('~\bEXPANSION\b~i', substr($query, $modifier)) === 1) {
                    // It searches again for the words of the rows it found: answering without them would be another search.
                    throw new QueryException("This version of MySQL on SQLite doesn't yet support 'WITH QUERY EXPANSION'", '42000', 1235);
                }
                $mode = preg_match('~\bBOOLEAN\b~i', substr($query, $modifier)) === 1 ? 'BOOLEAN' : 'NATURAL';
                $query = substr($query, 0, $modifier);
            }
            $columns = substr($sql, $open, $close - $open);
            $corpus = 'NULL';
            if ($schema !== null) {
                [$table, $indexed] = self::searched($sql, $outline, $start, $columns, $schema);
                $mode .= $schema->isBinary($table, $indexed[0]) ? ' EXACT' : '';
                $literals[] = $read = 'SELECT `' . implode('`, `', $indexed) . '` FROM `' . str_replace('`', '``', $table) . '`';
                $corpus = "\0" . array_key_last($literals) . "\0";
            }
            $words = preg_match('~^\s*\x00(\d+)\x00\s*$~D', $query, $literal) === 1 ? $literals[(int) $literal[1]] : null;
            if ($words !== null) {
                // The servers tell a mistake in the words even when no row is searched.
                FullText::parse($words, $mode);
            }
            // What a statement finds is its own, each time it runs: the cursor of another one may be read meanwhile.
            $run ??= ++self::$runs;
            // The same search twice, as in a column and in the ORDER BY, is one: the table is read once for both.
            $search = ($searches[strtolower((string) preg_replace('~\s+~', '', $columns)) . $mode . self::spelled(trim($query, self::BLANKS), $literals)] ??= count($searches)) . ' ' . $run;
            if (isset($read)) {
                // The engine reads the rows before a statement that writes: see FullText::read().
                $schema->searches[$search] = [$mode, $read, $words];
            }
            $replacement = 'fulltext_match(' . $query . ", '" . $mode . "', '" . $search . "', " . $corpus . ', ' . $columns . ')';
            $names[$replacement] = substr($sql, $start, $end + 1 - $start);
            $sql = substr($sql, 0, $start) . $replacement . substr($sql, $end + 1);
            $offset = $start + strlen($replacement);
        }

        return $run === null ? $sql : self::bestFirst($sql);
    }

    /**
     * Without an ORDER BY, the servers give the rows of a search best first: they read them from its index. It is so
     * for a SELECT of one table whose WHERE has the search, alone or greater than a number, as one of the conditions
     * that AND joins. The first such search is the one that sorts.
     */
    private static function bestFirst(string $sql): string
    {
        preg_match_all('~\bfulltext_match\(~', $sql, $calls, PREG_OFFSET_CAPTURE);
        foreach (array_reverse($calls[0]) as [, $at]) {
            $outline = self::outline($sql);
            [$from, $to] = self::block($outline, $at);
            $flat = self::flat(substr($outline, $from, $to - $from));
            if (preg_match(self::UNSORTED, $flat) === 1
                || preg_match('~\bUNION\s*$~i', substr($outline, 0, $from)) === 1
                || preg_match('~\G\s*UNION\b~i', $outline, $union, 0, $to) === 1
                || preg_match('~\bSELECT\b.*?\bFROM\b[^,(]*?\bWHERE\b(.*?)(?=\b(?:LIMIT|FOR\s+(?:UPDATE|SHARE)|LOCK\s+IN|INTO|ON\s+DUPLICATE)\b|$)~is', $flat, $where, PREG_OFFSET_CAPTURE) !== 1
            ) {
                continue;
            }
            $start = $from + $where[1][1];
            $end = $start + strlen(rtrim($where[1][0], self::BLANKS . ';'));
            $search = self::sorting($outline, $start, $end);
            if ($search !== null) {
                $sql = substr($sql, 0, $end) . ' ORDER BY ' . substr($sql, $search[0], $search[1] - $search[0]) . ' DESC' . substr($sql, $end);
            }
        }

        return $sql;
    }

    /**
     * The search that sorts the rows of a WHERE, or of a group of its conditions.
     *
     * @return array{int, int}|null Where its call starts and ends.
     */
    private static function sorting(string $outline, int $from, int $to): ?array
    {
        $flat = self::flat(substr($outline, $from, $to - $from));
        if (preg_match('~\b(?:OR|XOR|CASE)\b|\|\|~i', $flat) === 1) {
            return null;
        }
        // The AND of a BETWEEN joins no conditions.
        $flat = (string) preg_replace_callback('~\bBETWEEN\b.*?\bAND\b~is', static fn (array $m): string => substr($m[0], 0, -3) . '   ', $flat);
        foreach (preg_split('~\bAND\b~i', $flat) ?: [] as $part) {
            [$start, $end] = [$from + strlen($part) - strlen(ltrim($part, self::BLANKS)), $from + strlen(rtrim($part, self::BLANKS))];
            $from += strlen($part) + 3;
            $part = trim($part, self::BLANKS);
            if (preg_match('~^\( *\)$~D', $part) === 1) {
                $search = self::sorting($outline, $start + 1, $end - 1);
            } elseif (preg_match('~^(?:([\d.]+)\s*<(=?)\s*)?(fulltext_match\( *\))(?:\s*>(=?)\s*([\d.]+))?$~D', $part, $call, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) === 1
                // "Not less than nothing" is every row, and no search.
                && ($call[2][0] !== '=' || (float) $call[1][0] > 0) && ($call[4][0] !== '=' || (float) $call[5][0] > 0)
            ) {
                $search = [$start + $call[3][1], $start + $call[3][1] + strlen($call[3][0])];
            } else {
                continue;
            }
            if ($search !== null) {
                return $search;
            }
        }

        return null;
    }

    /** A statement with its quoted names blanked: one may look like a search, or have a parenthesis. */
    private static function outline(string $sql): string
    {
        return (string) preg_replace_callback('~`[^`]*`~', static fn (array $m): string => '`' . str_repeat('_', strlen($m[0]) - 2) . '`', $sql);
    }

    /**
     * The table that a MATCH searches: the one that its query block reads and that has a FULLTEXT index on its columns,
     * as in the servers. A table that is only named somewhere else in the statement is not asked.
     *
     * @return array{string, list<string>} The table, and the columns as MATCH names them, without the table.
     */
    private static function searched(string $sql, string $outline, int $at, string $columns, Schema $schema): array
    {
        $indexed = $owners = [];
        foreach (explode(',', $columns) as $column) {
            $parts = array_map(static fn (string $part): string => trim($part, self::BLANKS . '`'), explode('.', $column));
            $indexed[] = (string) array_pop($parts);
            $owners[(string) array_pop($parts)] = true;
        }
        unset($owners['']);
        if (count($owners) > 1) {
            throw new QueryException('Incorrect arguments to MATCH', 'HY000', 1210);
        }
        $owner = strtolower((string) array_key_first($owners));
        $names = array_map(strtolower(...), $indexed);
        [$from, $to, $around] = self::block($outline, $at);
        $tables = self::searchable($sql, $outline, $from, $to, $owner, $names, $schema);
        if (count($tables) > 1) {
            throw new QueryException("This version of MySQL on SQLite doesn't yet support 'MATCH on columns that several tables index, without the name of one'", '42000', 1235);
        }
        if ($tables !== []) {
            return [$tables[0], $indexed];
        }
        // A column of a table of this block, which has no index on it: no query around it is asked.
        $isHere = $owner === '' && array_filter(self::sources($sql, $outline, $from, $to), static fn (string|array $source): bool => is_array($source) || isset($schema->columns($source)[$names[0]])) !== [];
        while (!$isHere && $around !== null) {
            [$from, $to, $around] = self::block($outline, $around);
            if (self::searchable($sql, $outline, $from, $to, $owner, $names, $schema) !== []) {
                // MySQL does not search the table of a query around the one of the MATCH. MariaDB does.
                throw new QueryException('Incorrect arguments to MATCH', 'HY000', 1210);
            }
        }

        throw new QueryException("Can't find FULLTEXT index matching the column list", 'HY000', 1191);
    }

    /**
     * Where the query block around a place starts and ends: the SELECT in the nearest parentheses, or the statement,
     * and of a UNION only the part with the place. The third is where its parentheses open, null for the statement.
     *
     * @return array{int, int, int|null}
     */
    private static function block(string $outline, int $at): array
    {
        [$from, $to, $around] = [0, strlen($outline), null];
        for ($i = $at - 1, $depth = 0; $i >= 0; --$i) {
            if ($outline[$i] === ')') {
                ++$depth;
            } elseif ($outline[$i] === '(' && --$depth < 0) {
                if (preg_match('~\G\s*SELECT\b~i', $outline, $select, 0, $i + 1) === 1) {
                    [$from, $to, $around] = [$i + 1, self::closing($outline, $i + 1) ?? $to, $i];
                    break;
                }
                $depth = 0;
            }
        }
        preg_match_all('~\bUNION\b~i', self::flat(substr($outline, $from, $to - $from)), $unions, PREG_OFFSET_CAPTURE);
        foreach (array_reverse($unions[0]) as [$union, $offset]) {
            if ($from + $offset > $at) {
                $to = $from + $offset;
            } else {
                return [$from + $offset + strlen($union), $to, $around];
            }
        }

        return [$from, $to, $around];
    }

    /** A piece of a statement with what is inside its parentheses blanked. */
    private static function flat(string $sql): string
    {
        return (string) preg_replace_callback('~\((?:[^()]++|(?R))*+\)~', static fn (array $m): string => '(' . str_repeat(' ', strlen($m[0]) - 2) . ')', $sql);
    }

    /**
     * The tables that a query block reads, by the name that each one has in it, in lower case: a table, or where the
     * subquery starts and ends.
     *
     * @return array<string, string|array{int, int}>
     */
    private static function sources(string $sql, string $outline, int $from, int $to, bool $isList = false): array
    {
        $flat = self::flat(substr($outline, $from, $to - $from));
        if (!$isList) {
            if (preg_match('~\b(?:FROM|UPDATE(?:\s+(?:LOW_PRIORITY|IGNORE))*)\b(.*?)(?:\b(?:WHERE|GROUP\s+BY|HAVING|ORDER\s+BY|LIMIT|WINDOW|SET|INTO|FOR\s+(?:UPDATE|SHARE)|LOCK\s+IN)\b|$)~is', $flat, $clause, PREG_OFFSET_CAPTURE) !== 1) {
                return [];
            }
            [$flat, $from] = [$clause[1][0], $from + $clause[1][1]];
        }
        $name = '(?:`[^`]*`|[\w$]+)';
        $spelled = static fn (array $found): string => strtolower(trim(substr($sql, $from + $found[1], strlen($found[0])), '`'));
        preg_match_all(
            '~(?:^|,|\b(?:STRAIGHT_)?JOIN\b)\s*(?:(\()\s*\)|(?:' . $name . '\s*\.\s*)?(' . $name . '))'
            . '(?:\s*(?:\bAS\s+)?(?!(?:ON|USING|JOIN|INNER|CROSS|LEFT|RIGHT|NATURAL|STRAIGHT_JOIN|USE|FORCE|IGNORE|PARTITION|FOR|LOCK)\b)(' . $name . '))?~i',
            $flat,
            $found,
            PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL,
        );
        $sources = [];
        foreach ($found as $source) {
            $alias = isset($source[3][0]) ? $spelled($source[3]) : null;
            if (isset($source[2][0])) {
                $sources[$alias ?? $spelled($source[2])] = $spelled($source[2]);
                continue;
            }
            $open = $from + $source[1][1] + 1;
            $inside = [$open, (int) self::closing($outline, $open)];
            if (preg_match('~\G\s*SELECT\b~i', $outline, $select, 0, $open) === 1) {
                $sources[(string) $alias] = $inside;
            } else {
                // Joins in parentheses.
                $sources += self::sources($sql, $outline, $inside[0], $inside[1], true);
            }
        }

        return $sources;
    }

    /**
     * The tables with a FULLTEXT index on some columns among the ones that a query block reads, under one name or
     * under any. A subquery that is read gives the table that its columns are of.
     *
     * @param list<string> $columns In lower case.
     *
     * @return list<string>
     */
    private static function searchable(string $sql, string $outline, int $from, int $to, string $owner, array $columns, Schema $schema): array
    {
        $tables = [];
        foreach (self::sources($sql, $outline, $from, $to) as $name => $source) {
            if ($owner !== '' && $name !== $owner) {
                continue;
            }
            if (is_string($source) && !$schema->isIndexed($source, $columns) && preg_match('~(?<![\w`.])`?' . preg_quote($source, '~') . '`?\s+AS\s*\((?=\s*SELECT\b)~i', $sql, $with, PREG_OFFSET_CAPTURE) === 1) {
                $open = $with[0][1] + strlen($with[0][0]);
                $close = (int) self::closing($outline, $open);
                // A name that WITH gives to a subquery, before the query that reads it.
                $source = $close < $to ? [$open, $close] : $source;
            }
            if (is_string($source)) {
                if ($schema->isIndexed($source, $columns)) {
                    $tables[] = $source;
                }
                continue;
            }
            [$open, $close] = $source;
            $subquery = substr($sql, $open, $close - $open);
            $given = substr($subquery, 0, self::topLevel($subquery, '~\bFROM\b~i') ?? 0);
            if (preg_match('~\b(?:UNION|DISTINCT|GROUP\s+BY|HAVING|LIMIT)\b~i', self::flat(substr($outline, $open, $close - $open))) === 1
                || preg_match('~\*|(?<![\w`])`?' . preg_quote($columns[0], '~') . '`?(?![\w`])~i', $given) !== 1) {
                // The servers search the rows of a subquery when they are the rows of its tables, and it gives the column.
                continue;
            }
            $isNamed = static fn (string $alias): bool => preg_match('~(?<![\w`.])`?' . preg_quote($alias, '~') . '`?\s*\.\s*`?' . preg_quote($columns[0], '~') . '`?(?![\w`])~i', $subquery) === 1;
            $aliases = array_map(strval(...), array_keys(self::sources($sql, $outline, $open, $close)));
            // Its columns are the ones of the table that it names before them, when it names one.
            foreach (array_filter($aliases, $isNamed) ?: $aliases as $alias) {
                array_push($tables, ...self::searchable($sql, $outline, $open, $close, $alias, $columns, $schema));
            }
        }

        return $tables;
    }

    /**
     * A piece of the numbered statement as it was written: two copies of one expression number their literals differently.
     *
     * @param list<string> $literals
     */
    private static function spelled(string $sql, array $literals): string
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
