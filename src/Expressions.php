<?php

declare(strict_types=1);

namespace MysqlSqliteBridge;

/**
 * Rewrites the expressions of a statement so that SQLite evaluates them like MySQL.
 *
 * MySQL turns '5' into a number when the other side of a comparison is a number. SQLite
 * does that for a column, but not for a computed value such as COUNT(*), CASE or a + b:
 * there it ranks every number below every string. Applications that send all their
 * parameters as strings depend on MySQL's rule. The division of integers, a few
 * operators, the parentheses around the queries of a UNION, and what is stored in a
 * column that does not fit the value also differ.
 *
 * SQLite takes "A" and "a" as the same text only when a column is involved, and MySQL also
 * for the result of an expression: here such an expression gets a collation. Dates are text
 * for SQLite, so the ones a column meets are written like the ones it holds.
 *
 * This is a single pass over the tokens of the statement. It knows expressions and the
 * order of the clauses, and nothing else: it is not a parser, and it returns the
 * statement as it is when the parentheses do not match. The result is still MySQL,
 * because the translator may have to read it.
 *
 * It works on the numbered skeleton of the Rewriter, where a string literal is its index
 * between two NUL bytes.
 */
final class Expressions
{
    /** What an expression is, as far as its type can be told from the statement. */
    private const LITERAL = 1;
    private const NUMBER = 2;
    private const NAME = 3;
    private const NUMERIC = 4;
    private const TEXT = 5;
    private const UNKNOWN = 6;
    /** Text for MySQL, but SQLite keeps each value as it was: COALESCE(number, 'none'). */
    private const MIXED = 7;
    private const NULL = 8;
    private const ROW = 9;

    /** What comes before "*" or "t.*" in the name of an item that is a star, and not a text or an alias like that. */
    private const STAR = "\0";

    /** What sources() gives for a column that is in no table of the schema. */
    private const NOBODY_KNOWS = [['kind' => self::NAME]];

    private const TOKENS = '~\s+(*MARK:space)'
        . '|\x00\d+\x00(*MARK:literal)'
        . '|(?:\d+(?:\.\d*)?|\.\d+)(?:[eE][+-]?\d+)?(?![\w$\x80-\xff])(*MARK:number)'
        . '|@{0,2}(?:`(?:[^`]|``)*`|[\w$\x80-\xff]+)(?:\.(?:`(?:[^`]|``)*`|[\w$\x80-\xff]+|\*)|\s*\.\s*(?:`(?:[^`]|``)*`|[A-Za-z_$\x80-\xff][\w$\x80-\xff]*|\*))*(*MARK:word)'
        . '|(?:<=>|<>|!=|<=|>=|(?<![<>])=|<(?!<)|>(?!>))(*MARK:comparator)'
        . '|(?:<<|>>|\|\||&&|:=|.)(*MARK:sign)~s';

    /** Words that start another part of a query. */
    private const CLAUSES = [
        'SELECT' => true, 'FROM' => true, 'WHERE' => true, 'HAVING' => true, 'ON' => true, 'USING' => true, 'SET' => true,
        'GROUP' => true, 'ORDER' => true, 'LIMIT' => true, 'UNION' => true, 'EXCEPT' => true, 'INTERSECT' => true,
        'VALUES' => true, 'INTO' => true, 'UPDATE' => true, 'DELETE' => true, 'INSERT' => true, 'REPLACE' => true, 'WITH' => true,
        'JOIN' => true, 'INNER' => true, 'LEFT' => true, 'RIGHT' => true, 'OUTER' => true, 'CROSS' => true, 'NATURAL' => true,
        'STRAIGHT_JOIN' => true, 'FOR' => true, 'LOCK' => true, 'WINDOW' => true,
    ];

    /** Words that are part of an expression but are not a value. */
    private const CONNECTORS = [
        'AND' => true, 'OR' => true, 'XOR' => true, 'NOT' => true, 'IS' => true, 'LIKE' => true, 'REGEXP' => true, 'RLIKE' => true,
        'IN' => true, 'BETWEEN' => true, 'EXISTS' => true, 'ALL' => true, 'ANY' => true, 'SOME' => true, 'DISTINCT' => true,
        'ESCAPE' => true, 'INTERVAL' => true, 'BY' => true, 'ASC' => true, 'DESC' => true, 'SEPARATOR' => true, 'DEFAULT' => true,
        'PARTITION' => true, 'USE' => true, 'FORCE' => true, 'IGNORE' => true, 'KEY' => true, 'INDEX' => true, 'COLLATE' => true,
        'DIV' => true, 'MOD' => true, 'AS' => true, 'CASE' => true, 'WHEN' => true, 'THEN' => true, 'ELSE' => true, 'END' => true,
        'BINARY' => true, 'AGAINST' => true, 'DUPLICATE' => true, 'LEADING' => true, 'TRAILING' => true, 'BOTH' => true,
    ];

    /** Functions whose name is one of the words above. */
    private const FUNCTIONS = ['LEFT' => true, 'RIGHT' => true, 'REPLACE' => true, 'INSERT' => true, 'MOD' => true];

    private const NUMERIC_FUNCTIONS = [
        'COUNT' => true, 'SUM' => true, 'AVG' => true, 'STD' => true, 'STDDEV' => true, 'VARIANCE' => true, 'ABS' => true,
        'ROUND' => true, 'FLOOR' => true, 'CEIL' => true, 'CEILING' => true, 'TRUNCATE' => true, 'SIGN' => true, 'MOD' => true,
        'POW' => true, 'POWER' => true, 'SQRT' => true, 'EXP' => true, 'LN' => true, 'LOG' => true, 'LOG2' => true, 'LOG10' => true,
        'RAND' => true, 'LENGTH' => true, 'CHAR_LENGTH' => true, 'CHARACTER_LENGTH' => true, 'OCTET_LENGTH' => true, 'BIT_LENGTH' => true,
        'INSTR' => true, 'LOCATE' => true, 'STRCMP' => true, 'FIELD' => true, 'FIND_IN_SET' => true, 'ASCII' => true, 'ORD' => true,
        'CRC32' => true, 'ISNULL' => true, 'INET_ATON' => true, 'YEAR' => true, 'QUARTER' => true, 'MONTH' => true, 'WEEK' => true,
        'WEEKOFYEAR' => true, 'DAY' => true, 'DAYOFMONTH' => true, 'DAYOFWEEK' => true, 'DAYOFYEAR' => true, 'WEEKDAY' => true,
        'HOUR' => true, 'MINUTE' => true, 'SECOND' => true, 'EXTRACT_PART' => true, 'DATEDIFF' => true, 'TIMESTAMPDIFF' => true, 'UNIX_TIMESTAMP' => true,
        'TO_DAYS' => true, 'TO_SECONDS' => true, 'LAST_INSERT_ID' => true, 'FOUND_ROWS' => true, 'ROW_COUNT' => true, 'ROW_NUMBER' => true, 'RANK' => true,
        'ST_DISTANCE' => true, 'ST_DISTANCE_SPHERE' => true,
        'ST_LENGTH' => true, 'ST_AREA' => true, 'ST_INTERSECTS' => true, 'ST_DISJOINT' => true, 'ST_CONTAINS' => true, 'ST_WITHIN' => true,
        'MBRINTERSECTS' => true, 'MBRDISJOINT' => true, 'MBRCONTAINS' => true, 'MBRWITHIN' => true,
        'DENSE_RANK' => true, 'NTILE' => true, 'FULLTEXT_MATCH' => true, 'MYSQL_COMPARE' => true, 'MYSQL_EXACT' => true, 'REGEXP_LIKE' => true, 'REGEXP_INSTR' => true,
    ];

    private const TEXT_FUNCTIONS = [
        'CONCAT' => true, 'CONCAT_WS' => true, 'GROUP_CONCAT' => true, 'GROUP_CONCAT_DISTINCT' => true, 'SUBSTR' => true, 'SUBSTRING' => true, 'MID' => true,
        'SUBSTRING_INDEX' => true, 'LEFT' => true, 'RIGHT' => true, 'LOWER' => true, 'UPPER' => true, 'LCASE' => true, 'UCASE' => true,
        'TRIM' => true, 'LTRIM' => true, 'RTRIM' => true, 'REPLACE' => true, 'INSERT' => true, 'LPAD' => true, 'RPAD' => true, 'REPEAT' => true,
        'REVERSE' => true, 'SPACE' => true, 'HEX' => true, 'UNHEX' => true, 'MD5' => true, 'SHA' => true, 'SHA1' => true, 'SHA2' => true,
        'UUID' => true, 'TO_BASE64' => true, 'FROM_BASE64' => true, 'QUOTE' => true, 'CHAR' => true, 'FORMAT' => true, 'DATE_FORMAT' => true,
        'REGEXP_REPLACE' => true, 'REGEXP_SUBSTR' => true, 'INET_NTOA' => true, 'DATABASE' => true, 'VERSION' => true, 'ST_ASGEOJSON' => true,
    ];

    /** Functions that write a text of their own, without the collation of the argument. */
    private const DIGESTS = ['HEX' => true, 'MD5' => true, 'SHA' => true, 'SHA1' => true, 'SHA2' => true, 'TO_BASE64' => true, 'ST_ASTEXT' => true, 'ST_ASWKT' => true, 'ST_ASGEOJSON' => true, 'ST_GEOMETRYTYPE' => true, 'ST_SRID' => true, 'ST_X' => true, 'ST_Y' => true];

    /** Functions that return one of their arguments, and how many come before those. */
    private const CHOOSERS = [
        'COALESCE' => 0, 'IFNULL' => 0, 'NULLIF' => 0, 'GREATEST' => 0, 'LEAST' => 0, 'IF' => 1, 'ELT' => 1,
        'MAX' => 0, 'MIN' => 0, 'ANY_VALUE' => 0,
    ];

    /** Functions that give a date, and the type of column it would be stored in. */
    private const DATE_FUNCTIONS = [
        'DATE' => 'date', 'LAST_DAY' => 'date', 'FROM_DAYS' => 'date', 'CURDATE' => 'date', 'CURRENT_DATE' => 'date', 'NOW' => 'datetime',
        'CURRENT_TIMESTAMP' => 'datetime', 'LOCALTIME' => 'datetime', 'LOCALTIMESTAMP' => 'datetime', 'TIME' => 'time',
        'UTC_DATE' => 'date', 'CURRENT_TIME' => 'time', 'CURTIME' => 'time', 'UTC_TIME' => 'time', 'UTC_TIMESTAMP' => 'datetime', 'SYSDATE' => 'datetime',
    ];

    /** The ones that MySQL reads without parentheses too. It reserves these words: a column of that name has its quotes. */
    private const NOW = ['CURRENT_DATE', 'CURRENT_TIME', 'CURRENT_TIMESTAMP', 'LOCALTIME', 'LOCALTIMESTAMP', 'UTC_DATE', 'UTC_TIME', 'UTC_TIMESTAMP'];

    private const CLOCK = [
        'NOW' => 'now', 'CURRENT_TIMESTAMP' => 'now', 'LOCALTIMESTAMP' => 'now', 'LOCALTIME' => 'now',
        'CURTIME' => 'curtime', 'CURRENT_TIME' => 'curtime', 'UTC_TIME' => 'utc_time',
        'UTC_TIMESTAMP' => 'utc_timestamp', 'SYSDATE' => 'sysdate',
    ];

    private ?string $now = null;

    /** The collation of a binary column. The parser of the translator needs the quotes: BINARY is a word of MySQL. */
    private const BYTES = ' COLLATE `BINARY`';

    /** Functions that compare their arguments: see Calls. */
    private const COMPARING = ['GREATEST' => true, 'LEAST' => true, 'FIELD' => true, 'STRCMP' => true];

    /** Functions that may have DISTINCT before their argument. */
    private const AGGREGATES = ['COUNT' => true, 'SUM' => true, 'AVG' => true, 'MIN' => true, 'MAX' => true, 'ST_COLLECT' => true];

    /** Words between SELECT and the first value. */
    private const MODIFIERS = '~^(?:ALL|DISTINCT|DISTINCTROW|HIGH_PRIORITY|SQL_\w+)$~D';

    /** The arithmetic operators, from the last that MySQL works out to the first. For SQLite the first four are equal. */
    private const PRECEDENCE = [
        '|' => 1, '&' => 2, '<<' => 3, '>>' => 3, '+' => 4, '-' => 4, '*' => 5, '/' => 5, '%' => 5, 'DIV' => 5, 'MOD' => 5, '^' => 6,
    ];
    private const LAST_BITWISE = 3;

    private const DATE_TYPES = ['date' => true, 'datetime' => true, 'timestamp' => true, 'time' => true, 'year' => true];
    /** What a date has between its digits. Without it, it is the number that MySQL reads. */
    private const SEPARATORS = ['date' => ['-'], 'datetime' => ['-', ':', ' '], 'time' => [':']];
    private const INTEGER_TYPES = [
        'tinyint' => true, 'smallint' => true, 'mediumint' => true, 'int' => true, 'integer' => true, 'bigint' => true,
    ];

    /** The same comparison with its sides swapped. */
    private const MIRROR = ['<' => '>', '>' => '<', '<=' => '>=', '>=' => '<='];

    /** @var list<string> */
    private array $tokens;
    /** @var list<string> */
    private array $types;
    /** @var array<int, int> The parenthesis that closes each one. */
    private array $closing = [];
    private int $at = 0;
    private int $count;

    /** The part of the query being read. */
    private string $clause = '';
    /**
     * Each query by the position of its SELECT; 0 is the rest of the statement. "from" has the tables and the
     * subqueries it reads, by the name it uses for them, and the columns that each one shares with the ones before
     * it, by USING or NATURAL ("*"). "joins" has their names again, with the same columns, and a list like this one
     * for the ones in parentheses. "items" has the names and the values that it selects, and "aliases" is what
     * aliases() says of the clause of the outer one where it is. They stay for the next pass.
     *
     * @var array<int, array{outer: int|null, aliases: string, items: array<int, array{string, array}>, from: array<string, array{table?: string, query?: int, shared: list<string>}>, joins?: list<array{string|array, list<string>}>}>
     */
    private array $scopes = [0 => ['outer' => null, 'aliases' => '', 'items' => [], 'from' => []]];
    /** Whether there is a subquery where the names that the outer query gives can be used. */
    private bool $isInAliases = false;
    /** The query being read. */
    private int $scope = 0;
    /**
     * The subqueries of FROM and WITH, by their position: the SELECTs that each one has, and the names that WITH gives
     * to its columns.
     *
     * @var array<int, array{selects: list<int>, names: list<string>}>
     */
    private array $queries = [];
    /** @var array<string, int> The ones that WITH gives a name to, where they can be used. */
    private array $with = [];
    /** @var array<int, true> The queries whose columns are being looked up. WITH RECURSIVE reads from itself. */
    private array $following = [];
    /** @var array<int, true> The ones that were found again meanwhile: what depends on them is not complete. */
    private array $repeated = [];
    /** @var array<int|string, list<array>> What was found for each query, and for each name. */
    private array $found = [];
    /** @var array<int, list<array{string|array, list<string>}>> The "joins" of each SELECT up to now, or the ones of the parentheses that are open. */
    private array $joins = [];
    /** @var array<int, true> The SELECTs that have parentheses open in FROM. */
    private array $open = [];
    /** @var array<int, true> The SELECTs, by position, where NATURAL comes before the next name. */
    private array $natural = [];
    /** The table an INSERT writes to, and its columns. */
    private string $target = '';
    /** @var list<string>|null */
    private ?array $targetColumns = null;
    /** @var array<string, array> What the statement has already given to the columns of its only table. */
    private array $assigned = [];
    /** Whether the rows of the query being read are compared with each other: DISTINCT or UNION. */
    private bool $unique = false;
    /** Where the UNION starts, whose queries are in $queries, or null outside one. */
    private ?int $union = null;
    /** @var array<int, string> The collations that the values it selects need. */
    private array $selected = [];
    /** @var array<string, array> The expressions it gives a name to, by that name. */
    private array $named = [];
    /** @var array<int, true> The places of the values that it selects, up to now. */
    private array $items = [];
    /** @var list<bool> A DOUBLE or a column whose source COLLATE hides, up to the first unknown star. */
    private array $doubles = [];
    /** @var list<int|string|null> The scale() of each column that the statement gives, and "*" for a star whose columns are not known. */
    private array $scales = [];

    /** Whether a name was used before the FROM that explains it. */
    private bool $early = false;
    private int $wrapped = 0;
    private readonly bool $hasUnion;
    private readonly bool $isSelect;
    /** Whether a column may be an ENUM or a SET. */
    private readonly bool $hasLists;

    /**
     * @param list<string>          $literals Grows when a literal is added.
     * @param array<string, string> $names    What some parts were before the rewriter changed them.
     */
    private function __construct(
        string $sql,
        private array &$literals,
        private readonly ?Schema $schema,
        private readonly bool $roundIntegers,
        private readonly array $names,
    ) {
        preg_match_all(self::TOKENS, $sql, $matches);
        $this->tokens = $matches[0];
        $this->types = $matches['MARK'] ?? [];
        $this->count = count($this->tokens);
        $this->isSelect = preg_match('~^\s*SELECT\b~i', $sql) === 1;
        $this->hasUnion = preg_match('~\b(?:UNION|EXCEPT|INTERSECT)\b~i', $sql) === 1;
        $this->hasLists = $schema !== null && $schema->hasLists();
    }

    /**
     * @param list<string> $literals      The string literals, by index.
     * @param bool         $roundIntegers Round what is assigned to an integer column. MySQL always does;
     *                                    SQLite only complains when the value has decimals.
     * @param list<bool>   $doubles       Marks a DOUBLE or a column whose source COLLATE hides, up to the first unknown star.
     * @param list<int|string|null> $scales Gets the digits after the point of each column that the statement gives when MySQL
     *                                    works it out as a DECIMAL, "0" for a whole DECIMAL, 0 for an integer, null when
     *                                    it is not known, and "*" for a star whose columns are not known.
     */
    public static function rewrite(string $sql, array &$literals, ?Schema $schema = null, bool $roundIntegers = false, array $names = [], array &$doubles = [], array &$scales = []): string
    {
        // A string next to a word needs a space if it becomes a number: WHERE'5' < n. Not in _utf8mb4'a' or x'ff'.
        // So does a parenthesis that may become a call: AND(a)^(b).
        $spaced = (string) preg_replace([
            '~(\x00\d+\x00)(?=\w)~',
            '~\b(?!_|[nxb]\x00)([a-z]\w*)(?=\x00)~i',
            '~(?<![\w`.])(AND|OR|XOR|NOT|WHERE|ON|HAVING|SELECT|CASE|WHEN|THEN|ELSE|BY|BETWEEN)(?=\()~i',
        ], '$1 ', $sql);
        $pass = new self($spaced, $literals, $schema, $roundIntegers, $names);
        if (!$pass->matchParentheses()) {
            return $sql;
        }
        // A name may be used before the FROM that explains it, and that may be a subquery with names of its own.
        for ($i = 0; $i < 9; ++$i) {
            $known = [$pass->scopes, $pass->queries];
            $rewritten = $pass->statement();
            if ($rewritten === null || !$pass->early || [$pass->scopes, $pass->queries] === $known) {
                break;
            }
        }

        $doubles = $pass->doubles;
        // A statement that was not read to its end may have more values.
        $scales = $rewritten === null ? [] : $pass->scales;

        return $rewritten ?? $sql;
    }

    private function matchParentheses(): bool
    {
        $open = [];
        foreach ($this->tokens as $i => $token) {
            if ($token === '(') {
                $open[] = $i;
            } elseif ($token === ')') {
                if ($open === []) {
                    return false;
                }
                $this->closing[array_pop($open)] = $i;
            }
        }

        return $open === [];
    }

    private function statement(): ?string
    {
        [$this->at, $this->clause, $this->wrapped, $this->target, $this->targetColumns, $this->joins, $this->assigned, $this->doubles, $this->scales] = [0, '', 0, '', null, [], [], [], []];
        $level = $this->level(true);
        foreach ($this->columns(['selects' => $level['selects'], 'names' => []]) as $index => [$name, $values]) {
            // COLLATE hides the source column. Its position is known after expanding the preceding stars.
            if (isset($values[0]['keptColumn']) && !in_array('*', $this->scales, true) && $this->kind($values[0]) === self::NAME) {
                $this->doubles = array_pad($this->doubles, $index, false);
                $this->doubles[$index] = true;
            }
            // In a UNION it is the longest one. A star whose columns are not known hides how many there are.
            $this->scales[] = str_starts_with($name, self::STAR) ? '*' : $this->valueScale($values);
        }
        if (count($level['selects']) > 1 && in_array('*', $this->scales, true)) {
            // And in a UNION, also which of them go together.
            $this->scales = [];
        }

        return $this->at === $this->count ? $level['text'] : null;
    }

    // ---------------------------------------------------------------- Tokens

    private function space(): string
    {
        return $this->at < $this->count && $this->types[$this->at] === 'space' ? $this->tokens[$this->at++] : '';
    }

    /** The next token that is not white space, without moving to it. */
    private function next(int $after = 0): int
    {
        $i = $this->at + $after;

        return $i < $this->count && $this->types[$i] === 'space' ? $i + 1 : $i;
    }

    private function token(int $i): string
    {
        return $this->tokens[$i] ?? '';
    }

    /** The word at a position in upper case; empty when there is something else. */
    private function word(int $i): string
    {
        return ($this->types[$i] ?? '') === 'word' ? strtoupper($this->tokens[$i]) : '';
    }

    /** Whether a query starts at a position, maybe inside more parentheses. */
    private function startsQuery(int $i): bool
    {
        while ($this->token($i) === '(' || ($this->types[$i] ?? '') === 'space') {
            ++$i;
        }
        $word = $this->word($i);

        return $word === 'SELECT' || $word === 'WITH';
    }

    // --------------------------------------------------------------- Clauses

    /**
     * Everything up to the parenthesis that closes this one, or to the end.
     *
     * @param bool $union  True for a UNION that removes duplicates, false for UNION ALL, null for a new level.
     * @param bool $writes Whether an INSERT writes the rows of this query.
     * @param bool $window Whether it is what follows OVER.
     *
     * @return array{text: string, kinds: list<int>, items: list<array|null>, selects: list<int>, query: bool, tail: bool, binary: bool}
     *         "items" are the values it lists, null for one that is not a plain value; "selects" are the queries of a UNION, or the only one;
     *         "tail" says that the query cannot be a part of a UNION as it is; "binary" says that some value is compared byte by byte.
     */
    private function level(bool $top = false, ?bool $union = null, bool $writes = false, bool $window = false, ?string $clause = null, bool $asText = false, bool $substring = false): array
    {
        $clause ??= $this->clause;
        $outer = [$this->clause, $this->target, $this->targetColumns, $this->unique, $this->selected, $this->named, $this->items, $this->scope, $this->with, $this->union];
        $query = false;
        $tail = false;
        $binary = false;
        $start = $this->at;
        if ($union === null) {
            $union = $this->unionDistinct();
            $this->union = $union === null ? null : $start;
        }
        $kinds = [];
        $items = [];
        $selects = [];
        $item = 0;
        $text = $this->space();
        $from = false;
        // Only at the start of a level, or after UNION, can a parenthesis hold a whole query of a UNION.
        $operand = true;

        while ($this->at < $this->count && $this->tokens[$this->at] !== ')') {
            $token = $this->tokens[$this->at];
            if (($operand || $this->clause === 'INTO') && $token === '(' && $this->startsQuery($this->at) && $this->isOperand($top)) {
                $part = $this->unionOperand($this->clause === 'INTO' || $writes, $clause);
                [$query, $tail, $operand] = [true, true, false];
                $selects = [...$selects, ...$part['selects']];
                $text .= $part['text'] . $this->space();
                continue;
            }
            $operand = false;
            $word = $this->word($this->at);
            if ($window && ($word === 'PARTITION' || $word === 'ORDER') && $this->word($this->at + 2) === 'BY') {
                // The names that the query gives are not known here.
                $text .= $this->clause('GROUP') . $this->space();
                continue;
            }
            if (isset(self::CLAUSES[$word]) && !$this->isCall($word)) {
                if ($word === 'SELECT' || $word === 'WITH') {
                    if (!$query && !$top && !$writes) {
                        // A subquery is not what an INSERT writes.
                        $this->target = '';
                    }
                    if (!$query) {
                        $this->selected = [];
                    }
                    $query = true;
                }
                if (!$query && !$top) {
                    // SUBSTRING(text FROM start FOR length) has the same arguments as the comma form.
                    if ($substring && (($word === 'FROM' && $item === 0) || ($word === 'FOR' && $from && $item === 1))) {
                        $from = true;
                        ++$item;
                    }
                    // EXTRACT(YEAR FROM x), CONVERT(x USING y): not a clause.
                    // GROUP_CONCAT orders by the number, not by its text.
                    $asText = false;
                    $text .= $token;
                    ++$this->at;
                    $text .= $this->space();
                    continue;
                }
                $item = 0;
                if ($word === 'UNION' || $word === 'EXCEPT' || $word === 'INTERSECT') {
                    $operand = $tail = true;
                    $this->scope = $outer[7];
                } elseif ($word === 'ORDER' || $word === 'LIMIT') {
                    $tail = true;
                    if ($selects !== [] && $selects !== [$this->scope]) {
                        // What a UNION gives, and not the tables of its last query.
                        $this->scope = $this->at;
                        $this->keep($this->queries[$this->at], ['selects' => $selects, 'names' => []]);
                        $this->scopes[$this->at] ??= ['outer' => $outer[7], 'aliases' => self::aliases($clause), 'items' => [], 'from' => ['' => ['query' => $this->at, 'shared' => []]]];
                    }
                }
                $text .= $this->clause($word);
                if ($word === 'SELECT') {
                    [$this->unique, $this->named, $this->items] = [$union ?? false, [], []];
                    $selects[] = $this->scope = $this->at;
                    $this->joins[$this->scope] = [];
                    $this->scopes[$this->scope] ??= ['outer' => $outer[7], 'aliases' => self::aliases($clause), 'items' => [], 'from' => []];
                    $this->isInAliases = $this->isInAliases || self::aliases($clause) !== '';
                    $text .= $this->modifiers();
                }
                if ($operand && in_array($this->word($this->next()), ['ALL', 'DISTINCT'], true)) {
                    $text .= $this->space() . $this->tokens[$this->at++];
                }
                $text .= $this->space();
                continue;
            }
            if ($token === ',') {
                if ($from) {
                    $items[0] = null; // A mix of both forms is for the parser to reject.
                }
                ++$item;
                $text .= $token;
                ++$this->at;
                if ($this->clause === 'ON' || $this->clause === 'USING') {
                    $this->clause = 'FROM';
                }
                $text .= $this->space();
                continue;
            }

            $before = $this->at;
            if ($query || $top || ($window && $this->clause === 'BY')) {
                [$piece, $value] = $this->item($item);
            } else {
                $value = $this->expression();
                $piece = $value['text'];
                if ($asText && isset($value['operand'])) {
                    $piece = $this->decimalText($value['operand'], formatFloat: true) ?? $piece;
                }
            }
            if ($this->at === $before) {
                // Nothing this pass knows.
                $piece = $this->tokens[$this->at++];
                $value = ['kind' => self::UNKNOWN, 'operand' => null];
            }
            $binary = $binary || (!$query && $this->isBinary($value['operand'] ?? $value));
            if ($this->clause === 'SELECT' || !$query) {
                $kinds[$item] = isset($kinds[$item]) ? self::UNKNOWN : $this->resolved($value);
                $items[$item] = isset($items[$item]) ? null : $value['operand'] ?? null;
            }
            $text .= $piece . $this->space();
        }
        if ($this->union === $start) {
            $this->keep($this->queries[$start], ['selects' => $selects, 'names' => []]);
        }
        [$this->clause, $this->target, $this->targetColumns, $this->unique, $this->selected, $this->named, $this->items, $this->scope, $this->with, $this->union] = $outer;
        if (!$query && count($items) === 1) {
            // A query in more parentheses.
            $selects = $items[0]['selects'] ?? [];
        }

        return [
            'text' => $text, 'kinds' => array_values($kinds), 'items' => array_values($items), 'selects' => $selects,
            'query' => $query, 'tail' => $tail, 'binary' => $binary,
        ];
    }

    /** Does this UNION remove repeated rows? Null outside a UNION. */
    private function unionDistinct(): ?bool
    {
        $distinct = null;
        for ($i = $this->at; $this->hasUnion && $i < $this->count && $this->tokens[$i] !== ')'; ++$i) {
            $i = $this->closing[$i] ?? $i;
            $word = $this->word($i);
            if ($word === 'EXCEPT' || $word === 'INTERSECT' || ($word === 'UNION' && $this->word($i + 2) !== 'ALL')) {
                return true;
            }
            if ($word === 'UNION') {
                $distinct = false;
            }
        }

        return $distinct;
    }

    /** DISTINCT and the other words that go before what a query selects. */
    private function modifiers(): string
    {
        $text = '';
        while (preg_match(self::MODIFIERS, $word = $this->word($i = $this->next())) === 1) {
            $this->unique = $this->unique || str_starts_with($word, 'DISTINCT');
            while ($this->at <= $i) {
                $text .= $this->tokens[$this->at++];
            }
        }

        // A parenthesis can turn into a function call. Keep the original tokens for column labels.
        return $text !== '' && $this->token($this->at) === '(' ? $text . ' ' : $text;
    }

    /** Reads the word that starts a clause, and what else belongs to it. */
    private function clause(string $word): string
    {
        $text = $this->tokens[$this->at++];
        switch ($word) {
            case 'GROUP':
            case 'ORDER':
                $this->clause = $word === 'ORDER' ? 'ORDER BY' : 'BY';
                if ($this->word($this->next()) === 'BY') {
                    $text .= $this->space() . $this->tokens[$this->at++];
                }
                break;
            case 'NATURAL':
                $this->natural[$this->scope] = true;
                break;
            case 'USING':
                $this->clause = 'USING';
                $columns = [];
                for ($i = $this->next(), $close = $this->closing[$i] ?? 0; $i < $close; ++$i) {
                    if ($this->types[$i] === 'word') {
                        $columns[] = strtolower(self::lastPart($this->tokens[$i]));
                    }
                }
                $joins = $this->joins[$this->scope] ?? [];
                if ($columns !== [] && $joins !== []) {
                    [$name] = array_pop($joins);
                    $this->join($joins, $name, $columns);
                }
                break;
            case 'JOIN':
                $this->clause = 'FROM';
                break;
            case 'STRAIGHT_JOIN':
                // An order for the optimizer of MySQL. After SELECT it is a word of its own.
                $text = $this->clause === 'SELECT' ? '' : 'JOIN';
                $this->clause = $this->clause === 'SELECT' ? 'SELECT' : 'FROM';
                break;
            case 'ON':
                $this->clause = 'ON';
                if ($this->word($this->next()) === 'DUPLICATE') {
                    // ON DUPLICATE KEY UPDATE column = value.
                    while ($this->at < $this->count && $this->word($this->at) !== 'UPDATE') {
                        $text .= $this->tokens[$this->at++];
                    }
                    $text .= $this->at < $this->count ? $this->tokens[$this->at++] : '';
                    $this->clause = 'SET';
                    // What INSERT ... SET gave to the new row. Now a name is a column of the row that is there.
                    $this->assigned = [];
                }
                break;
            case 'UNION':
            case 'EXCEPT':
            case 'INTERSECT':
                $this->clause = '';
                break;
            default:
                $this->clause = $word;
        }

        return $text;
    }

    /**
     * One of the things a clause lists.
     *
     * @return array{0: string, 1: array{kind: int, operand?: array|null}}
     */
    private function item(int $index): array
    {
        $other = ['kind' => self::UNKNOWN, 'operand' => null];
        switch ($this->clause) {
            case 'FROM':
            case 'UPDATE':
                return [$this->table(), $other];
            case 'INTO':
                return [$this->insertTarget(), $other];
            case 'WITH':
                return [$this->commonTable(), $other];
            case 'SET':
                return [$this->assignment(), $other];
            case 'VALUES':
                return [$this->row(), $other];
            case 'SELECT':
                if ($this->token($this->at) === ';') {
                    // The end of the statement is not a piece of its last value.
                    return ['', $other];
                }
                $start = $this->at;
                $value = $this->expression();
                $written = strtr(implode('', array_slice($this->tokens, $start, $this->at - $start)), $this->names);
                if ($this->union !== null && isset($value['operand']) && !str_ends_with($written, '*')) {
                    $value['text'] = $this->unionText($value['operand'], $index) ?? $value['text'];
                }
                $comparison = $this->unique ? $this->unionCollation($value['operand'], $index) : null;
                $this->selected[$index] ??= $comparison !== null ? '' : $this->collation($value['operand']);
                $text = $comparison !== null ? $value['text'] . $comparison : ($this->unique ? $this->collate($value) : $value['text']);
                // MySQL calls it what the statement says, and not what it has become. A column has its own name, also in parentheses.
                $isStar = str_ends_with($written, '*');
                $isColumn = isset($value['operand']['name']) && !$isStar;
                if (($this->scopes[$this->scope]['outer'] ?? null) === 0 && count($this->doubles) >= $index && !$isStar) {
                    // Every query of a UNION has to give one. A DOUBLE(10,2) has two decimals, and in MariaDB ROUND(x, 2) too.
                    $this->doubles[$index] = $value['operand'] !== null && $this->scale($value['operand']) === -1 && ($this->doubles[$index] ?? true);
                }
                if ($isColumn && $text !== $value['text']) {
                    $value['operand']['keptColumn'] = true;
                }
                $name = $isColumn ? self::lastPart($value['operand']['name']) : $this->nameOf($written);
                $alias = $this->alias($value, $index, $isStar ? self::STAR . $written : $name);
                if ($this->target !== '') {
                    return [$this->store(['text' => $text] + $value, $this->target, $this->targetColumn($index)) . $alias, $value];
                }
                $isRenamed = $text !== $written || ($isColumn && str_starts_with($written, '('));
                if ($alias === '' && $isRenamed) {
                    // The translator accepts a non-ASCII alias as a string, but not as a quoted identifier.
                    $alias = ' AS ' . (preg_match('~[\x00\x80-\xff]~', $name) === 0 ? self::quoted($name) : $this->add($name));
                }

                return [$text . $alias, $value];
            case 'BY':
            case 'ORDER BY':
                $value = $this->expression();
                if (preg_match('~^\d+$~D', $value['text']) === 1) {
                    // The position of a value that is selected.
                    $at = (int) $value['text'] - 1;
                    $comparison = $this->clause === 'BY' ? $this->textCollation([$this->scopes[$this->scope]['items'][$at][1] ?? null]) : null;

                    return [$value['text'] . ($comparison ?? $this->selected[$at] ?? ''), $value];
                }
                if ($value['operand'] !== null) {
                    if (isset($value['operand']['name']) && $this->clause === 'ORDER BY') {
                        $value['operand']['aliases'] = 'first';
                    } elseif (isset($value['operand']['name'])) {
                        // HAVING reads the column of GROUP BY.
                        $this->giveName(self::lastPart($value['operand']['name']), $value);
                    }
                    $value['operand'] = $this->plain($value['operand']);
                    $value['text'] = $value['operand']['text'];
                }

                $key = $this->clause === 'BY' ? $this->groupKey($value['operand']) : null;

                return [$key ?? $this->collate($value), $value];
            default:
                $value = $this->expression();

                return [$value['text'], $value];
        }
    }

    /** A table or a subquery in FROM, with its alias. */
    private function table(): string
    {
        $start = $this->at;
        $token = $this->token($start);
        $name = null;
        if ($token === '(' && $this->isJoin($start)) {
            // Tables that are joined first.
            ++$this->at;
            $shared = $this->natural();
            [$joins, $isOpen] = [$this->joins[$this->scope] ?? [], isset($this->open[$this->scope])];
            [$this->joins[$this->scope], $this->open[$this->scope]] = [[], true];
            $text = $token . $this->level(true)['text'] . $this->tokens[$this->at++];
            if (!$isOpen) {
                unset($this->open[$this->scope]);
            }
            $group = $this->joins[$this->scope];
            // SQLite does not see the parentheses at the start, or around one table.
            if ($joins !== []) {
                $this->join($joins, count($group) === 1 ? $group[0][0] : $group, $shared);
            } elseif ($group !== []) {
                [$name, $shared] = array_pop($group);
                $this->join($group, $name, $shared);
            }

            return $text;
        }
        if ($token === '(') {
            $group = $this->group();
            $text = $group['text'];
            $from = ['query' => $start];
            $this->keep($this->queries[$start], ['selects' => $group['selects'], 'names' => []]);
        } elseif ($this->types[$start] === 'word' && !isset(self::CONNECTORS[strtoupper($token)])) {
            if ($this->token($this->next(1)) === '(') {
                return $this->expression()['text'];
            }
            ++$this->at;
            $text = $token;
            $name = self::lastPart($token);
            $query = $this->with[strtolower($name)] ?? null;
            $from = $query === null ? ['table' => $name] : ['query' => $query];
        } elseif (strcasecmp($token, 'PARTITION') !== 0 && !in_array($this->word($this->next(1)), ['INDEX', 'KEY'], true)) {
            return '';
        } else {
            // USE INDEX (name), PARTITION (name): they are not tables.
            for ($open = $start; $open < $this->count && $this->tokens[$open] !== '('; ++$open);
            for ($text = ''; $this->at <= ($this->closing[$open] ?? -1);) {
                $text .= $this->tokens[$this->at++];
            }

            return $text;
        }

        $i = $this->next();
        $as = $this->word($i) === 'AS';
        if ($as) {
            $i = $this->next($i - $this->at + 1);
        }
        $word = $this->word($i);
        $alias = $name;
        if ($word !== '' && !isset(self::CLAUSES[$word]) && !isset(self::CONNECTORS[$word])) {
            $alias = self::lastPart($this->tokens[$i]);
            while ($this->at <= $i) {
                $text .= $this->tokens[$this->at++];
            }
        }
        $alias = strtolower($alias ?? '');
        $shared = $this->natural();
        $this->keep($this->scopes[$this->scope]['from'][$alias], $from + ['shared' => []]);
        $this->join($this->joins[$this->scope] ?? [], $alias, $shared);

        return $text;
    }

    /** @return list<string> What the next table shares with the ones before it: all, after NATURAL. */
    private function natural(): array
    {
        $shared = isset($this->natural[$this->scope]) ? ['*'] : [];
        unset($this->natural[$this->scope]);

        return $shared;
    }

    /**
     * Joins a table, or a list of them, with the ones before.
     *
     * @param list<string> $shared
     */
    private function join(array $before, string|array $name, array $shared): void
    {
        $joins = $this->joins[$this->scope] = [...$before, [$name, $shared]];
        foreach ($shared === [] ? [] : self::names($name) as $alias) {
            $from = &$this->scopes[$this->scope]['from'][$alias]['shared'];
            $this->keep($from, array_values(array_unique([...$from, ...$shared])));
            unset($from);
        }
        // In the next passes it only has the first ones for a while.
        if (!isset($this->open[$this->scope]) && array_slice($this->scopes[$this->scope]['joins'] ?? [], 0, count($joins)) !== $joins) {
            $this->keep($this->scopes[$this->scope]['joins'], $joins);
        }
    }

    /** @return list<string> */
    private static function names(string|array $name): array
    {
        return is_array($name) ? array_merge(...array_map(static fn (array $join): array => self::names($join[0]), $name)) : [$name];
    }

    /** Whether a parenthesis in FROM has tables, and not a query: (a JOIN b), ((SELECT ...) a JOIN b). */
    private function isJoin(int $open): bool
    {
        $i = $open + ($this->types[$open + 1] === 'space' ? 2 : 1);
        if ($this->token($i) !== '(') {
            return !$this->startsQuery($i);
        }
        $after = $this->closing[$i] + 1;
        $after += ($this->types[$after] ?? '') === 'space' ? 1 : 0;

        return $this->isJoin($i) || !($after === $this->closing[$open] || in_array($this->word($after), ['UNION', 'EXCEPT', 'INTERSECT', 'ORDER', 'LIMIT'], true));
    }

    /** The name of a value that is given none: what the statement says, where the literals had a number. */
    private function nameOf(string $written): string
    {
        if (preg_match('~^\x00(\d+)\x00$~D', $written, $literal) === 1) {
            return $this->literals[(int) $literal[1]];
        }

        return (string) preg_replace_callback(
            '~\x00(\d+)\x00~',
            fn (array $m): string => SqlScanner::quote($this->literals[(int) $m[1]]),
            $written,
        );
    }

    /** The table and the columns after INSERT INTO. */
    private function insertTarget(): string
    {
        if ($this->token($this->at) === '(') {
            if ($this->startsQuery($this->at)) {
                return $this->group()['text'];
            }
            $close = $this->closing[$this->at];
            $text = '';
            $this->targetColumns = [];
            for (; $this->at <= $close; ++$this->at) {
                $text .= $this->tokens[$this->at];
                if ($this->types[$this->at] === 'word') {
                    $this->targetColumns[] = strtolower(self::lastPart($this->tokens[$this->at]));
                }
            }

            return $text;
        }
        if ($this->types[$this->at] !== 'word') {
            return '';
        }
        $this->target = self::lastPart($this->tokens[$this->at]);
        $this->keep($this->scopes[$this->scope]['from'][strtolower($this->target)], ['table' => $this->target, 'shared' => []]);

        return $this->tokens[$this->at++];
    }

    /** name [(columns)] AS (query), in WITH. */
    private function commonTable(): string
    {
        if ($this->types[$this->at] !== 'word' || $this->word($this->at) === 'RECURSIVE') {
            return '';
        }
        $key = $this->with[strtolower(self::lastPart($this->tokens[$this->at]))] = $this->at;
        $this->queries[$key] ??= ['selects' => [], 'names' => []];
        $text = $this->tokens[$this->at++] . $this->space();
        $columns = [];
        if ($this->token($this->at) === '(' && !$this->startsQuery($this->at)) {
            for ($close = $this->closing[$this->at]; $this->at <= $close; ++$this->at) {
                $text .= $this->tokens[$this->at];
                if ($this->types[$this->at] === 'word') {
                    $columns[] = strtolower(self::lastPart($this->tokens[$this->at]));
                }
            }
            $text .= $this->space();
        }
        if ($this->word($this->at) !== 'AS') {
            return $text;
        }
        $text .= $this->tokens[$this->at++] . $this->space();
        if ($this->token($this->at) !== '(') {
            return $text;
        }
        $doubles = $this->doubles;
        $query = $this->group();
        $this->doubles = $doubles;
        $this->keep($this->queries[$key], ['selects' => $query['selects'], 'names' => $columns]);

        return $text . $query['text'];
    }

    /** column = value, in SET. */
    private function assignment(): string
    {
        $i = $this->next(1);
        if ($this->types[$this->at] !== 'word' || !in_array($this->token($i), ['=', ':='], true)) {
            return $this->expression()['text'];
        }
        $column = $this->tokens[$this->at];
        $text = '';
        while ($this->at <= $i) {
            $text .= $this->tokens[$this->at++];
        }
        $text .= $this->space();
        $value = $this->expression();
        $table = $this->target !== '' ? $this->target : $this->sources($this->column($column))[0]['table'] ?? '';
        $name = strtolower(self::lastPart($column));
        $stored = $this->store($value, $table, $name);
        unset($this->assigned[$name]);
        if (($this->target !== '' || count($this->scopes[0]['from']) === 1) && strcasecmp($stored, 'DEFAULT') !== 0) {
            $isList = $this->position($value['operand'] ?? $value) !== null;
            $definition = $this->schema?->columns($table)[$name] ?? null;
            // An integer column gives the next ones what it holds, and not what it was given.
            $this->assigned[$name] = match (true) {
                // An ENUM is its position in a number, and its text in any other column.
                $isList && in_array($this->schema?->storage($table, $name), ['INTEGER', 'REAL'], true) => self::value('(' . $stored . ')', self::NUMERIC),
                $isList => self::value('(' . $stored . ')', self::TEXT) + ['binary' => $this->schema?->isBinary($table, $name) ?? false],
                isset($definition['length']) => self::value('MYSQL_STORE_TEXT(CAST(' . $stored . ' AS CHAR), ' . $definition['length'] . ', '
                    . $this->add($name) . ', ' . $this->add($definition['type']) . ', 1, NULL)', self::TEXT),
                isset(self::INTEGER_TYPES[$definition['type'] ?? '']) && !$this->isInteger($value) && preg_match('~^-?\d+$~D', $stored) !== 1 => self::value('CAST(ROUND(' . $value['text'] . ', 0) AS SIGNED)', self::NUMERIC),
                default => ['text' => '(' . $stored . ')'] + ($value['operand'] ?? $value),
            };
        }

        return $text . $stored;
    }

    /** One group of values, in VALUES. */
    private function row(): string
    {
        if ($this->token($this->at) !== '(') {
            return $this->expression()['text'];
        }
        $close = $this->closing[$this->at];
        $text = $this->tokens[$this->at++] . $this->space();
        $clause = $this->clause;
        $this->clause = '';
        for ($index = 0; $this->at < $close;) {
            if ($this->tokens[$this->at] === ',') {
                ++$index;
                $text .= $this->tokens[$this->at++] . $this->space();
                continue;
            }
            $before = $this->at;
            $value = $this->expression();
            $text .= $this->store($value, $this->target, $this->targetColumn($index));
            if ($this->at === $before) {
                $text .= $this->tokens[$this->at++];
            }
            $text .= $this->space();
        }
        $this->clause = $clause;

        return $text . $this->tokens[$this->at++];
    }

    /**
     * The name given to an item of a SELECT. Remembers what it stands for.
     *
     * @param string $own Its name when it is given no other.
     */
    private function alias(array $value, int $index, string $own): string
    {
        $i = $this->next();
        if ($this->word($i) === 'AS') {
            $i = $this->next($i - $this->at + 1);
        }
        $type = $this->types[$i] ?? '';
        $word = $this->word($i);
        if (($type !== 'word' && $type !== 'literal') || ($type === 'word' && $i === $this->next() && (isset(self::CLAUSES[$word]) || isset(self::CONNECTORS[$word])))) {
            $this->select($index, $own, $value);

            return '';
        }
        $text = '';
        while ($this->at <= $i) {
            $text .= $this->tokens[$this->at++];
        }
        $name = $type === 'word' ? self::lastPart($this->tokens[$i]) : $this->literals[self::index($this->tokens[$i])];
        $this->select($index, $name, $value);
        $this->giveName($name, $value);

        return $text;
    }

    /** What HAVING reads with a name, unless it is a column with just that name. */
    private function giveName(string $name, array $value): void
    {
        $name = strtolower($name);
        unset($this->named[$name]);
        if (strtolower($value['operand']['name'] ?? '') !== $name) {
            $this->named[$name] = $value;
        }
    }

    /** Remembers one of the values that a query selects. */
    private function select(int $index, string $name, array $value): void
    {
        // Two pieces in one place are a value that this class does not know.
        $value = isset($this->items[$index]) ? ['kind' => self::UNKNOWN] : $value['operand'] ?? ['kind' => $value['kind']];
        if ($value['kind'] === self::NUMBER) {
            $value['scale'] = $this->scale($value);
        }
        $this->items[$index] = true;
        $this->keep($this->scopes[$this->scope]['items'][$index], [strtolower($name), array_diff_key($value, ['text' => true, 'plain' => true, 'literal' => true])]);
    }

    /** Keeps something that names depend on. If it is new, what they stand for has to be worked out again. */
    private function keep(mixed &$place, mixed $value): void
    {
        if ($place !== $value) {
            $place = $value;
            $this->found = [];
        }
    }

    /** Next to text, each branch shows its own scale before UNION compares the rows. */
    private function unionText(array $value, int $index): ?string
    {
        if (!isset($this->queries[$this->union])) {
            $this->early = true;

            return null;
        }
        $text = $this->decimalText($value);
        if ($text === null) {
            return null;
        }
        $values = $this->columnsOf($this->union)[count($this->items($this->scope, $index))][1] ?? [];

        return self::common(array_map($this->resolved(...), $values)) === self::MIXED ? $text : null;
    }

    /** SQLite takes the comparison of the first query, even when only a later query reads a column. */
    private function unionCollation(?array $value, int $index): ?string
    {
        if ($this->union === null || $value === null || str_ends_with($value['name'] ?? '', '*') || self::isNumber($this->resolved($value))) {
            return null;
        }
        if (!isset($this->queries[$this->union])) {
            // The other queries come later.
            $this->early = true;

            return null;
        }
        if ($this->queries[$this->union]['selects'][0] !== $this->scope || isset($value['named'])) {
            return null;
        }
        $values = $this->choosesRows() ? [] : ($this->columnsOf($this->union)[count($this->items($this->scope, $index))][1] ?? []);
        $explicit = array_column($values, 'named');
        if ($explicit !== []) {
            return self::comparisonName($explicit[0]);
        }
        if ($values !== [] && ($comparison = $this->textCollation($values)) !== null) {
            return $comparison;
        }
        if ($this->isBinary($value)) {
            // SQLite knows it of a column, and not of what is computed from one.
            return isset($value['name']) ? null : self::BYTES;
        }

        return array_filter($values, $this->isBinary(...)) !== [] ? self::BYTES : null;
    }

    /**
     * Whether this query compares the values that it selects before the UNION does, with their own collation.
     *
     * Such a query, if it is the first one, leaves the UNION with its collation: it would have to go into a subquery.
     */
    private function choosesRows(): bool
    {
        for ($i = $this->scope; $i < $this->count && $this->tokens[$i] !== ')'; ++$i) {
            $i = $this->closing[$i] ?? $i;
            $word = $this->word($i);
            if (in_array($word, ['DISTINCT', 'DISTINCTROW', 'GROUP', 'HAVING', 'LIMIT'], true)) {
                return true;
            }
            if (in_array($word, ['UNION', 'EXCEPT', 'INTERSECT'], true)) {
                break;
            }
        }

        return false;
    }

    /** Whether the parenthesis here is a query of a UNION, or a whole statement. */
    private function isOperand(bool $top): bool
    {
        $after = $this->next($this->closing[$this->at] - $this->at + 1);
        if ($this->clause === '' && $this->at > 0) {
            for ($i = $this->at - 1; $i > 0 && $this->types[$i] === 'space'; --$i);
            if (in_array($this->word($i), ['UNION', 'EXCEPT', 'INTERSECT', 'ALL', 'DISTINCT'], true)) {
                return true;
            }
        }

        return in_array($this->word($after), ['UNION', 'EXCEPT', 'INTERSECT', 'ORDER', 'LIMIT'], true)
            || ($top && ($after >= $this->count || $this->tokens[$after] === ';'));
    }

    /**
     * SQLite takes no parentheses around the queries of a UNION.
     *
     * @return array{text: string, selects: list<int>}
     */
    private function unionOperand(bool $writes, string $clause): array
    {
        $before = ($this->types[$this->at - 1] ?? '') === 'word' ? ' ' : '';
        ++$this->at;
        // What it is joined with comes after its parenthesis, or before.
        $outer = $this->at--;
        $isUnion = $this->unique ? true : $this->unionDistinct();
        $this->at = $outer;
        $query = $this->level(false, $isUnion, $writes, clause: $clause);
        ++$this->at;
        $after = ($this->types[$this->at] ?? '') === 'word' ? ' ' : '';

        $text = $query['tail'] ? 'SELECT * FROM (' . $query['text'] . ') AS _q' . ++$this->wrapped : $query['text'];

        return ['text' => $before . $text . $after, 'selects' => $query['selects']];
    }

    // ----------------------------------------------------------- Expressions

    /** Read one literal in VALUES, SET or an argument list, leaving the delimiter to the caller. */
    private function listedValue(): ?array
    {
        if (in_array($this->tokens[$this->at + 1] ?? '', [',', ')'], true)
            && (in_array($this->types[$this->at], ['literal', 'number'], true) || $this->word($this->at) === 'NULL')) {
            return $this->primary();
        }

        return null;
    }

    /**
     * Values joined by AND, LIKE and so on, up to a comma, a clause, or a name for the expression.
     *
     * @return array{text: string, kind: int, operand: array|null} "operand" is set when it is a single value.
     */
    private function expression(bool $andOnly = false): array
    {
        $value = $this->listedValue();
        if ($value !== null) {
            return ['text' => $value['text'], 'kind' => $value['kind'], 'operand' => $value];
        }

        $text = '';
        $start = 0;
        $operands = 0;
        $last = null;
        $isValue = false;
        $isPattern = false;

        while (($i = $this->next()) < $this->count) {
            $token = $this->tokens[$i];
            $word = $this->word($i);
            if ($andOnly && ($word === 'XOR' || $word === 'OR' || $token === '||')) {
                break;
            }
            if ($token === ')' || $token === ',' || $token === ';' || $word === 'AS'
                || (isset(self::CLAUSES[$word]) && !$this->isCall($word, $i))
                || $word === 'WHEN' || $word === 'THEN' || $word === 'ELSE' || $word === 'END'
                || ($isValue && ($word === 'ASC' || $word === 'DESC'))) {
                break;
            }
            if ($isValue && in_array($this->types[$i], ['word', 'literal', 'number'], true) && !isset(self::CONNECTORS[$word])) {
                // Two values in a row: the second one is a name for the first.
                break;
            }
            $gap = $this->space();
            $value = $isValue ? null : $this->comparison();
            if ($value !== null) {
                $i = $this->next();
                if ($this->word($this->word($i) === 'NOT' ? $i + 2 : $i) === 'LIKE' && $this->isBytes($value)) {
                    // In some systems, such as Debian, SQLite never finds bytes with LIKE.
                    $value = ['text' => 'CAST(' . $value['text'] . ' AS CHAR)'] + $value;
                }
                // SQLite looks at the collation of the column for "=", and not here. The one that the pattern says comes first.
                if ($isPattern && ($this->isBinary($value) || (!($value['named'] ?? false) && $this->isBinary($last)))) {
                    $text = preg_replace('~RLIKE$~Di', 'REGEXP', $text) . ' BINARY';
                }
                $text .= $gap . $value['text'];
                $isPattern = false;
                ++$operands;
                $last = $value;
                $isValue = true;
                continue;
            }
            ++$this->at;
            if ($word === 'XOR') {
                // AND binds more tightly than XOR, and OR less. NOT keeps NULL and evaluates each side once.
                $this->space();
                $left = substr($text, $start);
                $right = $this->expression(true)['text'];
                $text = substr($text, 0, $start) . "((NOT ($left)) <> (NOT ($right)))";
                ++$operands;
                $isValue = true;
                continue;
            }
            $isValue = false;
            if ($token === '||' || $token === '&&') {
                // OR and AND in MySQL. SQLite joins strings with the first, and does not know the second.
                $text .= ($gap === '' ? ' ' : $gap) . ($token === '||' ? 'OR' : 'AND') . (($this->types[$this->at] ?? '') === 'space' ? '' : ' ');
            } else {
                $text .= $gap . $token;
                $isPattern = in_array($word, ['LIKE', 'REGEXP', 'RLIKE'], true) && $this->word($this->next()) !== 'BINARY';
            }
            if ($word === 'OR' || $token === '||' || $word === 'DISTINCT' || $word === 'ALL') {
                $text .= $this->space();
                $start = strlen($text);
            }
            if ($word === 'NOT' || $word === '' || isset(self::CONNECTORS[$word])) {
                $operands += $word === 'DISTINCT' || $word === 'ALL' ? 0 : 2;
            }
        }
        if ($operands === 1 && $last !== null && $text === $last['text']) {
            return ['text' => $text, 'kind' => $last['kind'], 'operand' => $last];
        }

        return ['text' => $text, 'kind' => $operands > 1 ? self::NUMERIC : self::UNKNOWN, 'operand' => null];
    }

    /** A value, compared or not with others. */
    private function comparison(): ?array
    {
        $left = $this->operand();
        while ($left !== null) {
            $start = $this->at;
            $gap = $this->space();
            if (($this->types[$this->at] ?? '') === 'comparator') {
                $operator = $this->tokens[$this->at++];
                $sign = $gap . $operator . $this->space();
                $right = $this->operand();
                if ($right === null) {
                    // "= ALL (query)", or an error.
                    $this->at = $start;

                    return $left;
                }
                $left = self::value($this->compare($left, $sign, $operator, $right), self::NUMERIC);
                continue;
            }
            $not = '';
            if ($this->word($this->at) === 'NOT') {
                $not = $this->tokens[$this->at++] . $this->space();
            }
            $word = $this->word($this->at);
            $result = null;
            if ($word === 'IN' && $this->token($this->next(1)) === '(') {
                $result = $this->in($left, $gap, $not);
            } elseif ($word === 'BETWEEN') {
                $result = $this->between($left, $gap, $not);
            }
            if ($result === null) {
                $this->at = $start;

                return $left;
            }
            $left = self::value($result, self::NUMERIC);
        }

        return null;
    }

    /**
     * Terms joined by arithmetic.
     *
     * @param int $lowest The operators to read, by their precedence.
     */
    private function operand(int $lowest = 1): ?array
    {
        $left = $this->term();
        while ($left !== null) {
            $start = $this->at;
            $gap = $this->space();
            $operator = strtoupper($this->token($this->at));
            $precedence = self::PRECEDENCE[$operator] ?? 0;
            if ($precedence < $lowest) {
                $this->at = $start;
                break;
            }
            ++$this->at;
            $after = $this->space();
            $moved = $this->interval($left, $gap . $operator . $after);
            if ($moved !== null) {
                $left = $moved;
                continue;
            }
            $right = $this->operand($precedence + 1);
            if ($right === null) {
                // An interval, or an error.
                $this->at = $start;
                break;
            }
            $scales = [$this->scale($left), $this->scale($right)];
            $result = self::value($this->arithmetic($left, $gap, $operator, $after, $right), self::NUMERIC) + ['precedence' => $precedence, 'scale' => match ($operator) {
                '+', '-', '%', 'MOD' => self::commonScale($scales),
                '*' => ($scale = self::commonScale($scales)) !== null && $scale > 0 ? array_sum($scales) : $scale,
                '/' => ($scale = self::commonScale($scales)) === null || $scale < 0 ? $scale : $scales[0] + Numbers::DIVISION,
                default => null,
            }];
            if ($operator === '/' && $left['kind'] === self::NUMBER && $right['kind'] === self::NUMBER && min($scales) >= 0) {
                $result['quotient'] = [$left['text'], $right['text'], ...$scales];
            }
            $left = $result;
        }

        return $left;
    }

    /** A date + INTERVAL n unit. */
    private function interval(array $date, string $operator): ?array
    {
        if ($this->word($this->at) !== 'INTERVAL') {
            return null;
        }
        $text = $this->tokens[$this->at++] . $this->space() . ($this->operand()['text'] ?? '');
        if ($this->word($this->next()) !== '') {
            $text .= $this->space() . $this->tokens[$this->at++];
        }
        $type = $this->movedDate('DATE_ADD', $date, $text);
        $moved = $this->dateType($date) === 'time' ? $this->movedTime($date, $type, fn (string $from): string => $from . $operator . $text) : $date['text'] . $operator . $text;

        return self::value($moved, $type === null ? self::UNKNOWN : self::TEXT)
            + ['collated' => true] + ($type === null ? [] : ['date' => $type]);
    }

    private function arithmetic(array $left, string $gap, string $operator, string $after, array $right): string
    {
        [$a, $b] = [$this->asNumber($left)['text'], $this->asNumber($right)['text']];
        if (self::PRECEDENCE[$operator] <= self::LAST_BITWISE && ($right['precedence'] ?? self::LAST_BITWISE + 1) <= self::LAST_BITWISE) {
            $b = '(' . $b . ')';
        }
        if ($operator === 'DIV') {
            return 'mysql_div(' . $a . ', ' . $b . ')';
        }
        if ($operator === '^') {
            // SQLite has no such operator. As text both ways: before PHP 8.4, a function gets a number in 32 bits.
            return 'CAST(bitxor(CAST(' . $a . ' AS CHAR), CAST(' . $b . ' AS CHAR)) AS SIGNED)';
        }
        if ($operator === 'MOD') {
            $operator = '%';
        }
        if ($operator === '%' && (($this->scale($left) ?? 0) !== 0 || ($this->scale($right) ?? 0) !== 0)) {
            // The one of SQLite is for whole numbers.
            return 'MOD(' . $a . ', ' . $b . ')';
        }
        // SQLite divides integers without decimals.
        $isDecimal = $left['kind'] === self::NUMBER && str_contains($a, '.');

        return $a . ($operator === '/' && !$isDecimal ? ' * 1.0' : '') . $gap . $operator . $after . $b;
    }

    /** A value with its sign. */
    private function term(): ?array
    {
        $start = $this->at;
        $token = $this->token($start);
        if (in_array($token, ['-', '+', '~', '!'], true) || $this->word($start) === 'BINARY') {
            ++$this->at;
            $gap = $this->space();
            $term = $this->term();
            if ($term === null) {
                $this->at = $start;

                return null;
            }
            if ($token === '!') {
                return self::value('(NOT ' . $term['text'] . ')', self::NUMERIC);
            }
            if ($term['kind'] === self::NUMBER && ($token === '-' || $token === '+')) {
                return self::value($token . $gap . $term['text'], self::NUMBER);
            }

            if ($token === '+' && $this->position($term) !== null) {
                // It does nothing, and the text of an ENUM stays a text.
                return $term;
            }
            if ($token === '-' || $token === '+' || $token === '~') {
                return self::value($token . $gap . $this->asNumber($term)['text'], self::NUMERIC) + ['scale' => $token === '~' ? null : $this->scale($term)];
            }

            return self::value($token . $gap . $term['text'], self::TEXT) + ['collated' => true, 'binary' => true, 'binaryCast' => true];
        }
        $term = $this->primary();
        while ($term !== null && $this->word($this->next()) === 'COLLATE') {
            // A collation is for strings.
            $text = $term['text'] . $this->space() . $this->tokens[$this->at++] . $this->space();
            $name = $this->at < $this->count ? $this->tokens[$this->at++] : '';
            // Equality keys can put letters such as ñ out of order. Writes keep any comparator supplied by the caller.
            $given = str_starts_with($name, "\0") ? $this->literals[self::index($name)] : trim($name, '`');
            $comparison = $this->clause !== 'ORDER BY' && $this->readsText()
                ? Collations::expression($given) : null;
            $term = self::value($text . ($comparison ?? $name), self::TEXT) + ['collated' => true, 'named' => $given, 'binary' => Collations::caseSensitive($given)];
        }

        return $term;
    }

    private function primary(): ?array
    {
        $token = $this->token($this->at);
        switch ($this->types[$this->at] ?? '') {
            case 'number':
                ++$this->at;

                return self::value($token, self::NUMBER);
            case 'literal':
                ++$this->at;
                if (($this->types[$this->next()] ?? '') !== 'literal') {
                    return ['text' => $token, 'kind' => self::LITERAL, 'literal' => self::index($token)];
                }
                // 'a' 'b' is one string.
                while (($this->types[$this->next()] ?? '') === 'literal') {
                    $token .= $this->space() . $this->tokens[$this->at++];
                }

                return self::value($token, self::TEXT);
            case 'word':
                return $this->named($token);
            default:
                return $token === '(' ? $this->parenthesis() : null;
        }
    }

    /** A column, a constant, a CASE or a call. */
    private function named(string $token): ?array
    {
        $word = strtoupper($token);
        if ($word === 'CASE') {
            return $this->case();
        }
        if ($word === 'NULL') {
            ++$this->at;

            return self::value($token, self::NULL);
        }
        if ($word === 'TRUE' || $word === 'FALSE') {
            ++$this->at;

            return self::value($token, self::NUMBER) + ['scale' => 0];
        }
        if ($this->token($this->next(1)) === '(') {
            return (isset(self::CLAUSES[$word]) || isset(self::CONNECTORS[$word])) && !$this->isCall($word) ? null : $this->call($word);
        }
        if (isset(self::CLAUSES[$word]) || isset(self::CONNECTORS[$word])) {
            return null;
        }
        ++$this->at;
        if (($this->types[$this->at] ?? '') === 'literal' && preg_match('~^(?:_\w+|[nxb])$~Di', $token) === 1) {
            // _utf8mb4'text', N'text', x'ff'.
            $isBinary = in_array($word, ['X', 'B', '_BINARY'], true);

            return self::value($token . $this->tokens[$this->at++], self::TEXT) + ['collated' => $isBinary, 'binary' => $isBinary] + ($isBinary ? ['bytes' => true] : []);
        }
        if (in_array($word, ['DATE', 'TIME', 'TIMESTAMP'], true) && ($this->types[$this->next()] ?? '') === 'literal') {
            // DATE '2024-01-05'.
            $this->space();
            $literal = $this->tokens[$this->at++];

            return $this->castToDate($word === 'TIMESTAMP' ? 'datetime' : strtolower($word), self::value($literal, self::LITERAL) + ['literal' => self::index($literal)], null);
        }
        if (in_array($word, self::NOW, true)) {
            return self::value($token, self::TEXT) + ['date' => self::DATE_FUNCTIONS[$word], 'collated' => true];
        }

        $column = $this->column($token);
        [$table, $name] = self::parts(strtolower($token));
        if ($this->clause === 'HAVING' && $table === null && isset($this->named[$name]) && $this->sources(['aliases' => ''] + $column) !== self::NOBODY_KNOWS) {
            // The name of a value and of a column too: SQLite would read the column.
            $value = $this->named[$name];

            return ['text' => '(' . $value['text'] . ')'] + ($value['operand'] ?? $value);
        }
        if ($this->clause === 'SET' && isset($this->assigned[$name]) && ($this->target === '' || $table === null || $table === strtolower($this->target))) {
            // MySQL assigns from left to right, and SQLite reads the row as it was.
            if (preg_match('~\b(?:RAND|UUID|RANDOM_BYTES)\s*\(~i', $this->assigned[$name]['text']) === 1) {
                // Written twice it would give two values.
                throw new QueryException("This version of MySQL on SQLite doesn't yet support 'READING A COLUMN THAT HAS JUST GOT A RANDOM VALUE'", '42000', 1235);
            }

            return $this->assigned[$name];
        }

        return $column;
    }

    /** Whether a clause may use the names that its query gives. */
    private static function aliases(string $clause): string
    {
        return in_array($clause, ['HAVING', 'BY', 'ORDER BY'], true) ? 'last' : '';
    }

    /** A name, with what is needed to find later what it stands for: see sources(). */
    private function column(string $name): array
    {
        return [
            'text' => $name, 'kind' => self::NAME, 'name' => $name, 'scope' => $this->scope,
            // Whether the names that the query gives count too, after the columns that it reads ("last") or "first".
            'aliases' => self::aliases($this->clause),
        ];
    }

    private function isCall(string $word, ?int $at = null): bool
    {
        if (!isset(self::FUNCTIONS[$word]) && !($word === 'VALUES' && $this->clause === 'SET')) {
            return false;
        }
        $i = ($at ?? $this->at) + 1;

        return $this->token(($this->types[$i] ?? '') === 'space' ? $i + 1 : $i) === '(';
    }

    private function call(string $word): array
    {
        $name = $this->tokens[$this->at++];
        $text = $name . $this->space() . $this->tokens[$this->at++];
        if ($word === 'CAST' || $word === 'CONVERT') {
            return $this->cast($text);
        }
        $isDistinct = isset(self::AGGREGATES[$word]) && $this->word($this->next()) === 'DISTINCT';
        if ($isDistinct || ($word === 'GROUP_CONCAT' && $this->word($this->next()) === 'DISTINCT')) {
            $text .= $this->space() . $this->tokens[$this->at++] . ($this->space() ?: ' ');
            if ($word === 'ST_COLLECT') {
                // The MySQL parser only accepts DISTINCT in the aggregates it knows.
                $text = 'MYSQL_COLLECT_DISTINCT(';
            }
        }
        $opening = $text;
        [$named, $assigned] = [$this->named, $this->assigned];
        if ($word === 'VALUES' || $word === 'FULLTEXT_MATCH') {
            // The row that an INSERT could not add, and the row as the index of a search has it: the servers do not
            // index what a statement assigns before it ends.
            $this->assigned = [];
        }
        if (isset(self::AGGREGATES[$word]) || $word === 'GROUP_CONCAT') {
            // It reads the rows of the tables, and not what the query gives.
            $this->named = [];
        }
        $substring = in_array($word, ['SUBSTR', 'SUBSTRING', 'MID'], true);
        $arguments = $this->level(
            asText: in_array($word, ['CONCAT', 'CONCAT_WS', 'GROUP_CONCAT', 'LENGTH', 'OCTET_LENGTH', 'BIT_LENGTH', 'CHAR_LENGTH', 'CHARACTER_LENGTH'], true),
            substring: $substring,
        );
        [$this->named, $this->assigned] = [$named, $assigned];
        $inner = $arguments['text'];
        $only = count($arguments['items']) === 1 ? $arguments['items'][0] : null;
        $extreme = $word === 'MIN' || $word === 'MAX';
        $binaryString = false;
        if (($word === 'CHAR_LENGTH' || $word === 'CHARACTER_LENGTH') && $only !== null) {
            // SQLite LENGTH stops at a NUL in text. A binary string counts every byte.
            if (isset($only['coalesced'])) {
                $text = 'COALESCE(';
                [$inner] = $this->coalesced($only['coalesced'], $word, []);
            } elseif ($only['binaryCast'] ?? false) {
                $text = 'OCTET_LENGTH(';
            } elseif (!isset($only['bytes']) && self::isText($arguments['kinds'][0])) {
                $text = 'mysql_char_length(';
                if ($arguments['kinds'][0] === self::MIXED) {
                    $inner = 'CAST(' . $inner . ' AS CHAR)';
                }
            }
        } elseif ($isDistinct && $word === 'COUNT' && ($key = $this->groupKey($only)) !== null) {
            $inner = $key;
        } elseif (($isDistinct || $extreme) && ($compare = ($extreme ? $this->textOrder([$only]) : $this->textCollation([$only])) ?? $this->collation($only)) !== '') {
            $inner = rtrim($inner, " \t\r\n") . $compare;
        } elseif ($isDistinct && $word === 'COUNT' && count($arguments['items']) > 1 && !in_array(null, $arguments['items'], true)) {
            // SQLite only counts one value: the rows where none is NULL, joined.
            $values = array_column($arguments['items'], 'text');
            $inner = 'CASE WHEN ' . implode(' IS NOT NULL AND ', $values) . ' IS NOT NULL THEN CONCAT('
                . implode(", ',', ", array_map($this->distinctPart(...), $arguments['items'])) . ') END COLLATE NOCASE';
        } elseif (in_array($word, ['LOWER', 'UPPER', 'LCASE', 'UCASE'], true) && $only !== null && $this->binaryString($only)) {
            $binaryString = true;
            // Bytes are not letters: the servers do not change them.
            $text = 'CAST(';
            $inner .= ' AS CHAR';
        } elseif (in_array($word, ['LOWER', 'UPPER', 'LCASE', 'UCASE'], true) && $only !== null && !$this->isTextOrUnknown($only)) {
            // Before PHP 8.4, a function gets a number in 32 bits.
            $inner = 'CAST(' . $inner . ' AS CHAR)';
        }
        // A decimal argument rounds away from zero at a tie, a DOUBLE to even. Strings are truncated.
        $slice = $substring || $word === 'LEFT' || $word === 'RIGHT';
        if (($slice || in_array($word, ['LPAD', 'RPAD', 'REPEAT', 'SPACE', 'INSERT', 'FROM_DAYS'], true)) && !in_array(null, $arguments['items'], true)) {
            $values = array_column($arguments['items'], 'text');
            foreach (match ($word) {
                'SPACE', 'FROM_DAYS' => [0],
                'INSERT', 'SUBSTR', 'SUBSTRING', 'MID' => [1, 2],
                default => [1],
            } as $index) {
                $scale = $this->scale($arguments['items'][$index] ?? null);
                if ($scale) {
                    $values[$index] = ($scale < 0 ? 'MYSQL_ROUND_DOUBLE(' : 'ROUND(') . $values[$index] . ')';
                    $inner = implode(', ', $values);
                } elseif ($slice && isset($values[$index]) && self::isText($arguments['kinds'][$index])) {
                    $values[$index] = 'mysql_signed(quote(' . $values[$index] . '))';
                    $inner = implode(', ', $values);
                }
                // Older PDO versions pass only 32 bits of an integer to a callback.
                if ($slice && $scale !== null && (strlen($values[$index]) > 9 || !ctype_digit($values[$index]))) {
                    $values[$index] = '(' . $values[$index] . ') * 1.0';
                }
            }
            if ($slice && isset($values[1]) && count($values) <= ($substring ? 3 : 2)) {
                $first = $arguments['items'][0];
                $binaryString = $this->binaryString($first);
                // A fallback such as IFNULL(blob, 123456789012) can still produce an integer.
                if (!isset($first['name']) && in_array($arguments['kinds'][0], [self::UNKNOWN, self::MIXED], true)) {
                    $values[0] = 'CAST(' . $values[0] . ' AS CHAR)';
                }
                if (isset($first['coalesced']) && array_diff(array_slice($arguments['kinds'], 1), [self::NUMBER, self::LITERAL]) === []) {
                    $text = 'COALESCE(';
                    [$inner, $slices] = $this->coalesced($first['coalesced'], $word, array_slice($values, 1));
                } elseif ($word === 'RIGHT' && $binaryString) {
                    $text = 'mysql_right_bytes(';
                    $inner = implode(', ', $values);
                } elseif ($word !== 'RIGHT' && ($binaryString || self::isText($arguments['kinds'][0]))) {
                    // SQLite SUBSTR stops at the first NUL in a text.
                    $text = $binaryString ? 'mysql_substring_bytes(' : 'mysql_substring(';
                    $inner = $word === 'LEFT' ? $values[0] . ', 1, ' . $values[1] : implode(', ', $values);
                }
            }
        }
        if (isset(self::COMPARING[$word]) && $arguments['items'] !== [] && !in_array(null, $arguments['items'], true)) {
            $comparison = match ($word) {
                // Keep MariaDB's byte comparison for a literal searched in binary columns.
                'FIELD' => $arguments['binary'] && $arguments['items'][0]['kind'] === self::LITERAL
                    ? null : $this->textCollation([$arguments['items'][0]]),
                'STRCMP' => $this->textCollation($arguments['items']),
                default => null,
            };
            if ($comparison !== null || $arguments['binary']) {
                $values = array_column($arguments['items'], 'text');
                if (!isset($arguments['items'][0]['named'])) {
                    $values[0] .= $comparison ?? self::BYTES;
                }
                $inner = implode(', ', $values);
            }
        }
        if (in_array($word, ['IF', 'IFNULL', 'COALESCE'], true) && self::common(self::chosen($word, $arguments['kinds'])) === self::MIXED && !in_array(null, $arguments['items'], true)) {
            $values = $original = array_column($arguments['items'], 'text');
            foreach (self::chosen($word, $arguments['items']) as $i => $value) {
                $values[$i + self::CHOOSERS[$word]] = $this->decimalText($value) ?? $value['text'];
            }
            if ($values !== $original) {
                $inner = implode(', ', $values);
            }
        }
        $text .= $inner . $this->tokens[$this->at++];
        if ($word === 'FIND_IN_SET' && count($arguments['items']) === 2 && !in_array(null, $arguments['items'], true)) {
            $items = $arguments['items'];
            $name = $items[0]['named'] ?? $items[1]['named'] ?? $this->textName($items);
            if ($name !== null) {
                $call = 'MYSQL_FIND_IN_SET(CAST(' . $items[0]['text'] . ' AS CHAR), CAST(' . $items[1]['text'] . ' AS CHAR), ' . $this->add($name) . ')';

                return self::value('CAST(' . $call . ' AS SIGNED)', self::NUMERIC);
            }
        }
        if (isset(self::CLOCK[$word]) && ctype_digit($digits = trim($inner, " \t\r\n"))) {
            $precision = (int) $digits;
            if ($precision > 6) {
                throw new QueryException("Too-big precision $precision specified for '" . self::CLOCK[$word] . "'. Maximum is 6.", '42000', 1426);
            }
            // NOW and its aliases share one instant across rows. SYSDATE reads the clock at each call.
            $length = $precision === 0 ? 19 : 20 + $precision;
            if ($word === 'SYSDATE') {
                $text = "mysql_sysdate($length)";
            } else {
                $stamp = substr($this->now ??= Dates::now(), 0, $length);
                if ($this->schema !== null) {
                    $this->schema->now = $this->now;
                }
                $text = $this->add(self::DATE_FUNCTIONS[$word] === 'time' ? substr($stamp, 11) : $stamp);
            }
        }
        $kinds = $arguments['kinds'];
        if ($this->word($this->next()) === 'OVER') {
            $text .= $this->space() . $this->tokens[$this->at++] . $this->space();
            $text .= $this->token($this->at) === '(' ? $this->group(true)['text'] : $this->token($this->at++);
        }
        if ($word === 'NULLIF' && isset($arguments['items'][0], $arguments['items'][1])) {
            // A function never converts what it gets; the comparison does.
            [$a, $b] = $arguments['items'];
            $collation = $this->textCollation([$a, $b]);
            if ($collation !== null) {
                $text = 'NULLIF(' . $a['text'] . $collation . ', ' . $b['text'] . ')';
            } else {
                $comparison = $this->compare($a, ' = ', '=', $b);
                if (self::common($kinds) !== $this->resolved($a) || $comparison !== $a['text'] . ' = ' . $b['text']) {
                    $text = 'CASE WHEN ' . $comparison . ' THEN NULL ELSE ' . $a['text'] . ' END';
                }
            }
        }

        $kind = match (true) {
            isset(self::NUMERIC_FUNCTIONS[$word]) => self::NUMERIC,
            isset(self::TEXT_FUNCTIONS[$word]) => self::TEXT,
            isset(self::CHOOSERS[$word]) => self::common(self::chosen($word, $kinds)),
            isset(self::DATE_FUNCTIONS[$word]) => self::TEXT,
            default => self::UNKNOWN,
        };
        $value = self::value($text, $kind);
        if ($word === 'UNHEX' || $word === 'FROM_BASE64') {
            return $value + ['binary' => true, 'binaryCast' => true, 'coercible' => true];
        }
        if ($arguments['binary']) {
            if (isset($slices)) {
                $value['coalesced'] = $slices;
            } elseif ($word === 'COALESCE' && !in_array(null, $arguments['items'], true)) {
                $value['coalesced'] = [];
                foreach ($arguments['items'] as $item) {
                    array_push($value['coalesced'], ...($item['coalesced'] ?? [$item]));
                }
            }
            $binaryString = match ($word) {
                'CONCAT', 'CONCAT_WS', 'TRIM', 'LTRIM', 'RTRIM' => $this->binaryResult($arguments['items']),
                'IF', 'IFNULL', 'COALESCE', 'NULLIF' => $this->binaryResult(self::chosen($word, $arguments['items'])),
                'REPLACE' => isset($arguments['items'][0]) && $this->binaryString($arguments['items'][0]),
                default => $binaryString,
            };
        }
        if ($binaryString) {
            return $value + ['binary' => true, 'binaryCast' => true];
        }
        if ($slice && $this->schema !== null) {
            $value['comparison'] = $this->inherited([$arguments['items'][0] ?? null], $this->schema);
        }
        if ($word === 'MYSQL_FOLD' && $this->clause === 'ORDER BY') {
            // The sort key already folds case. NOCASE would stop comparing at a NUL.
            return $value + ['collated' => true];
        }
        $scale = $this->scaleOf($word, $arguments['items']);
        if ($scale !== null && $scale < 0 && ($word === 'SUM' || $word === 'AVG') && !$isDistinct && $text === $opening . $inner . ')') {
            // The servers add in order. A window needs the function of SQLite.
            // Before PHP 8.4, a function gets an integer in 32 bits.
            $value = self::value('MYSQL_' . $word . '_DOUBLE(' . ($only !== null && $this->storages($only) === ['REAL'] ? $inner : '(' . $inner . ') * 1.0') . ')', $kind);
        }
        if ($scale !== null) {
            return ($this->rounded($word, $arguments['items']) ?? $value) + ['scale' => $scale];
        }
        if ($word === 'JSON_EXTRACT' && count($arguments['items']) === 2) {
            // What it gives is JSON, but it is compared by the value in it.
            return $value + ['plain' => 'mysql_json_value(' . $arguments['text'] . ')', 'collated' => true];
        }
        $first = $arguments['items'][0] ?? null;
        $moved = $this->movedDate($word, $first, $arguments['text']);
        if ($first !== null && ($moved !== null || $word === 'DATE') && $this->dateType($first) === 'time') {
            $call = static fn (string $from): string => $opening . $from . substr($inner, (int) strpos($inner, $first['text']) + strlen($first['text'])) . ')';
            $value['text'] = $moved === null ? $call($this->today($first)) : $this->movedTime($first, $moved, $call);
        }
        $date = self::DATE_FUNCTIONS[$word] ?? $moved
            // ELT() gives text.
            ?? ($word === 'ELT' ? null : $this->commonDate(self::chosen($word, $arguments['items'])));
        if ($date !== null) {
            return $value + ['date' => $date, 'collated' => true, 'precision' => $precision ?? 0];
        }

        if ($word === 'POINT' || preg_match('~^ST_\w*(?:FROMTE?XT|ASBINARY|ASWKB|BUFFER|EXTERIORRING|ENVELOPE|CONVEXHULL|CENTROID|COLLECT)$~D', $word) === 1 || ($word === 'ST_SRID' && count($arguments['items']) === 2)) {
            // Bytes: see Calls.
            return $value + ['collated' => true, 'binary' => true, 'bytes' => true];
        }

        if ($this->schema !== null && in_array($word, ['CONCAT', 'CONCAT_WS', 'TRIM', 'LTRIM', 'RTRIM', 'COALESCE', 'IFNULL', 'LOWER', 'LCASE', 'UPPER', 'UCASE'], true)) {
            $value['comparison'] = $this->inherited($arguments['items'], $this->schema);
        }

        return $value + ['binary' => $arguments['binary'] && $kind !== self::NUMERIC && !isset(self::DIGESTS[$word])];
    }

    /** The values, or their kinds, that a function gives back as they are. */
    private static function chosen(string $function, array $values): array
    {
        return isset(self::CHOOSERS[$function]) ? array_slice($values, self::CHOOSERS[$function], $function === 'NULLIF' ? 1 : null) : [];
    }

    /** The type of date of one of these values, when all of them have the same. */
    private function commonDate(array $values): ?string
    {
        $type = null;
        foreach ($values as $value) {
            if ($value !== null && $value['kind'] === self::NULL) {
                continue;
            }
            $date = $value === null ? null : $this->dateType($value);
            if ($date === null || ($type !== null && $date !== $type && ($date === 'time' || $type === 'time'))) {
                return null;
            }
            // DATE and DATETIME: only some have a time.
            $type = $type === null || $date === $type ? $date : 'mixed';
        }

        return $type;
    }

    /** The type of what DATE_ADD() and the like give. A date without a time only gets one from hours, minutes or seconds. */
    private function movedDate(string $function, ?array $date, string $arguments): ?string
    {
        if ($date === null || !in_array($function, ['DATE_ADD', 'DATE_SUB', 'ADDDATE', 'SUBDATE'], true)) {
            return null;
        }
        $type = isset($date['literal'])
            ? (preg_match('~^\d{4}-\d{1,2}-\d{1,2}$~D', $this->literals[$date['literal']]) === 1 ? 'date' : null)
            : $this->dateType($date);

        // The INTERVAL of the date itself, as in ADDDATE(DATE_ADD(d, INTERVAL 1 DAY), hours), does not count.
        $arguments = (string) preg_replace('~\((?:[^()]++|(?R))*+\)~', '', (string) preg_replace('~^\s*\((.*)\)\s*$~s', '$1', $arguments));
        $movesTime = preg_match('~\bINTERVAL\b.*(?:HOUR|MINUTE|SECOND)\w*\s*$~is', $arguments) === 1;

        return match ($type) {
            'date', 'mixed' => $movesTime ? 'datetime' : $type,
            'time' => $movesTime ? 'time' : 'datetime',
            default => $type,
        };
    }

    /**
     * A time and an INTERVAL. SQLite has no times: it moves a date, which is the one of today when the INTERVAL has
     * days, and any other one when what is left is a time again.
     *
     * @param \Closure(string): string $move Writes the date that it gets, and the INTERVAL.
     */
    private function movedTime(array $time, ?string $type, \Closure $move): string
    {
        if ($type !== 'time') {
            return $move($this->today($time));
        }
        $day = $this->add('2000-01-01 00:00:00');

        return 'TIMEDIFF(' . $move('TIMESTAMP(' . $day . ', ' . $time['text'] . ')') . ', ' . $day . ')';
    }

    /** A time as the date that it is for MySQL, which is one of today. For SQLite it is one of the first day of 2000. */
    private function today(array $time): string
    {
        return 'TIMESTAMP(CURRENT_DATE(), ' . $time['text'] . ')';
    }

    /**
     * CAST(value AS type) and CONVERT(value, type), with what SQLite does not do: to round, to
     * keep only a part of a date, and to cut a text. CONVERT(value USING charset) stays as it is.
     *
     * @param string $text The function and its parenthesis.
     */
    private function cast(string $text): array
    {
        $gap = $this->space();
        $value = $this->expression();
        $start = $this->at;
        $close = $start;
        while ($this->tokens[$close] !== ')') {
            $close = ($this->closing[$close] ?? $close) + 1;
        }
        $rest = implode('', array_slice($this->tokens, $start, $close - $start));
        $this->at = $close + 1;
        $asWritten = $text . $gap . $value['text'] . $rest . ')';
        if (preg_match('~^\s*(?:AS\b|,)\s*([a-z]+)\s*(?:\(\s*(\d+)\s*(?:,\s*(\d+)\s*)?\))?\s*(?:INTEGER\s*|INT\s*)?$~Di', $rest, $type) !== 1) {
            return self::value($asWritten, self::TEXT) + (preg_match('~^\s*USING\s+binary\s*$~iD', $rest) === 1 ? ['binary' => true, 'binaryCast' => true] : ['textCast' => true]);
        }
        $source = $this->plain($value['operand'] ?? self::value('(' . $value['text'] . ')', $value['kind']));
        $kind = $this->resolved($source);
        [$source, $date] = $this->dated($source);
        $isNumber = self::isNumber($kind);
        [$name, $length] = [strtoupper($type[1]), $type[2] ?? ''];

        switch ($name) {
            case 'SIGNED':
            case 'UNSIGNED':
                if ($date !== null || $this->position($source) !== null) {
                    return self::value('CAST(' . $this->asNumber($source)['text'] . ' AS SIGNED)', self::NUMERIC);
                }
                if ($isNumber && !$this->isInteger($source)) {
                    return self::value('CAST(' . (($this->scale($source) ?? 0) < 0 ? 'MYSQL_ROUND_DOUBLE(' : 'ROUND(') . $source['text'] . ') AS SIGNED)', self::NUMERIC);
                }
                if ($kind === self::UNKNOWN || $kind === self::MIXED) {
                    return self::value('CAST(mysql_signed(quote(' . $source['text'] . ')) AS SIGNED)', self::NUMERIC);
                }

                return self::value(isset($source['name']) || $isNumber || $kind === self::NAME ? $asWritten : 'CAST(' . $source['text'] . ' AS SIGNED)', self::NUMERIC);
            case 'DEC':
            case 'DECIMAL':
            case 'NUMERIC':
                return self::value('ROUND(' . $this->asNumber($source)['text'] . ', ' . ($type[3] ?? '0') . ')', self::NUMERIC) + ['scale' => (int) ($type[3] ?? 0) ?: Result::WHOLE_DECIMAL];
            case 'DOUBLE':
            case 'FLOAT':
            case 'REAL':
                return self::value($asWritten, self::NUMERIC) + ['scale' => -1];
            case 'DATE':
            case 'DATETIME':
            case 'TIME':
                return $this->castToDate(strtolower($name), $source, $date);
            case 'CHAR':
            case 'NCHAR':
                $decimal = $this->decimalText($source, formatFloat: true);
                $result = $decimal ?? $asWritten;
                if ($length !== '') {
                    $result = 'mysql_substring(' . ($decimal ?? 'CAST(' . $value['text'] . ' AS CHAR)') . ', 1, ' . $length . ')';
                }
                return self::value($result, self::TEXT) + ['textCast' => true];
            default:
                return self::value($asWritten, self::TEXT) + ['collated' => true, 'binary' => true, 'binaryCast' => $name === 'BINARY'];
        }
    }

    /** @param string|null $from The type of the value, when it is a date already. */
    private function castToDate(string $type, array $value, ?string $from): array
    {
        $text = isset($value['literal']) ? $this->literals[$value['literal']] : ($value['kind'] === self::NUMBER ? $value['text'] : null);
        if ($text !== null && $type !== 'time' && ($date = Dates::toStore($type, $text)) !== null) {
            return self::value($date === false ? 'NULL' : $this->add($date), self::TEXT) + ['date' => $type, 'collated' => true];
        }
        if ($from === 'time' && $type !== 'time') {
            $value['text'] = $this->today($value);
        }
        $sql = match (true) {
            $from === $type || ($type === 'datetime' && $from === 'timestamp') => $value['text'],
            $type === 'date' => 'DATE(' . $value['text'] . ')',
            $type === 'time' => 'TIME(' . $value['text'] . ')',
            default => 'DATE_FORMAT(' . $value['text'] . ', ' . $this->add('%Y-%m-%d %H:%i:%s') . ')',
        };

        return self::value($sql, self::TEXT) + ['date' => $type, 'collated' => true];
    }

    /** Whether a number has no decimals for sure. */
    private function isInteger(array $value): bool
    {
        if ($value['kind'] === self::NUMBER) {
            return preg_match('~^[+-]?\s*\w+$~D', $value['text']) === 1 && stripos($value['text'], 'e') === false;
        }

        return isset($value['name']) && $this->kind($value) === self::NAME && $this->storages($value) === ['INTEGER'];
    }

    private function isTextOrUnknown(array $value): bool
    {
        // The name of a column that nobody knows is left alone.
        return in_array($this->resolved($value), [self::TEXT, self::LITERAL, self::NAME, self::NULL], true);
    }

    /**
     * What an expression that gives one of several values is.
     *
     * @param list<int> $kinds
     */
    private static function common(array $kinds): int
    {
        $numbers = $strings = 0;
        foreach ($kinds as $kind) {
            if ($kind === self::MIXED) {
                ++$numbers;
                ++$strings;
            } elseif ($kind === self::NUMBER || $kind === self::NUMERIC) {
                ++$numbers;
            } elseif ($kind === self::LITERAL || $kind === self::TEXT) {
                ++$strings;
            } elseif ($kind !== self::NULL) {
                return self::UNKNOWN;
            }
        }

        return match (true) {
            $numbers > 0 && $strings === 0 => self::NUMERIC,
            $strings > 0 && $numbers === 0 => self::TEXT,
            $strings > 0 => self::MIXED,
            default => self::UNKNOWN,
        };
    }

    /**
     * CASE compares its subject by the same rules as "=". When those need a rewrite, each
     * WHEN becomes a comparison of its own.
     */
    private function case(): ?array
    {
        $start = $this->at;
        $prefix = $searched = $this->tokens[$this->at++];
        $simple = '';
        $tested = [];
        $gap = $this->space();
        $subject = null;
        $differs = false;
        $binary = false;
        $kinds = $chosen = $parts = [];
        $word = '';
        while (true) {
            $value = $this->expression();
            $text = $value['text'];
            if ($word === '') {
                $subject = $text === '' ? null : $value['operand'] ?? self::value('(' . $text . ')', $value['kind']);
                $prefix .= $text === '' ? '' : $gap . $text;
            } elseif ($word === 'WHEN' && $subject !== null) {
                $tested[] = $test = $value['operand'] ?? self::value('(' . $text . ')', $value['kind']);
                $comparison = $this->compare($subject, ' = ', '=', $test);
                $differs = $differs || $comparison !== $subject['text'] . ' = ' . $text;
                $simple .= $text;
                $searched .= $comparison;
            } elseif ($word === 'WHEN') {
                $simple .= $text;
                $searched .= $text;
            } else {
                $kinds[] = $this->resolved($value);
                $chosen[] = $value['operand'];
                $binary = $binary || $this->isBinary($value['operand']);
                // Only the last alternative may tell us that a decimal needs to be text.
                $parts[] = [$simple, $searched, $text];
                $simple = $searched = '';
            }

            $gap = $word === '' && $text === '' ? $gap : $this->space();
            $word = $this->word($this->at);
            if ($word !== 'WHEN' && $word !== 'THEN' && $word !== 'ELSE' && $word !== 'END') {
                $this->at = $start;

                return null;
            }
            $gap .= $this->tokens[$this->at++];
            if ($word !== 'END') {
                $gap .= $this->space();
            }
            $simple .= $gap;
            $searched .= $gap;
            if ($word === 'END') {
                $date = $this->commonDate($chosen);
                $kind = self::common($kinds);
                // All WHEN values share one collation. Keep a simple CASE to evaluate its subject once.
                $collation = $subject === null ? null : $this->textCollation([$subject, ...$tested]);
                $differs = $differs && $collation === null;
                $case = $differs ? '' : $prefix . $collation;
                foreach ($parts as $i => [$plain, $comparison, $result]) {
                    if ($kind === self::MIXED && isset($chosen[$i])) {
                        $result = $this->decimalText($chosen[$i]) ?? $result;
                    }
                    $case .= ($differs ? $comparison : $plain) . $result;
                }

                if ($binary && $this->binaryResult($chosen)) {
                    return self::value($case . $simple, $kind) + ['binary' => true, 'binaryCast' => true];
                }

                return self::value($case . $simple, $kind) + ($date === null ? ['binary' => $binary, 'scale' => $this->scaleOf('COALESCE', $chosen)] : ['date' => $date, 'collated' => true]);
            }
        }
    }

    /** @return array{text: string, kinds: list<int>, items: list<array|null>, selects: list<int>, query: bool, tail: bool, binary: bool} See level(). */
    private function group(bool $window = false): array
    {
        $open = $this->tokens[$this->at++];
        $level = $this->level(window: $window);
        $level['text'] = $open . $level['text'] . $this->tokens[$this->at++];

        return $level;
    }

    private function parenthesis(): array
    {
        $group = $this->group();
        if ($group['query']) {
            // The column of a subquery behaves like a column, but its type is not known here.
            $kind = count($group['kinds']) === 1 ? $group['kinds'][0] : self::UNKNOWN;

            // The values that each query of a UNION gives.
            $columns = count($group['kinds']) === 1 ? $this->columns(['selects' => $group['selects'], 'names' => []]) : [];
            $values = count($columns) === 1 ? $columns[0][1] : [];
            $date = $this->commonDate($values);

            return self::value($group['text'], self::common([$kind])) + ['selects' => $group['selects'], 'scale' => $this->valueScale($values)] + ($date !== null
                ? ['date' => $date, 'collated' => true]
                : ['collated' => count($group['kinds']) !== 1, 'binary' => array_filter($values, $this->isBinary(...)) !== []]);
        }
        if (count($group['kinds']) !== 1) {
            return self::value($group['text'], self::ROW);
        }

        $value = ['text' => $group['text']] + ($group['items'][0] ?? ['kind' => $group['kinds'][0]]);
        unset($value['precedence']);

        return $value;
    }

    // ----------------------------------------------------------- Comparisons

    private function compare(array $left, string $sign, string $operator, array $right): string
    {
        $isRange = isset(self::MIRROR[$operator]);
        [$left, $right] = $this->matchScales(...$this->matchDates($this->plain($left), $this->plain($right)));
        [$a, $b] = [$left['text'], $right['text']];
        [$leftNumber, $rightNumber] = [$this->number($left), $this->number($right)];
        $text = null;
        if ($leftNumber !== null && $rightNumber !== null) {
            // Two strings compare as strings.
        } elseif ($rightNumber !== null) {
            $text = $this->compareWithNumber($left, $sign, $operator, $right, $rightNumber, false);
        } elseif ($leftNumber !== null) {
            $text = $this->compareWithNumber($right, $sign, $operator, $left, $leftNumber, true);
        } else {
            [$leftKind, $rightKind] = [$this->kind($left), $this->kind($right)];
            if (self::isNumber($rightKind) && $this->isString($left, $leftKind, $isRange || $rightKind === self::NUMERIC)) {
                $a .= ' + 0';
            } elseif (self::isNumber($leftKind) && $this->isString($right, $rightKind, $isRange || $leftKind === self::NUMERIC)) {
                $b .= ' + 0';
            } else {
                // Two strings, but one of them may be a number for SQLite.
                [$a, $b] = [
                    $leftKind === self::MIXED && self::isText($this->resolved($right)) ? 'CAST(' . $a . ' AS CHAR)' : $this->protect($left, $right),
                    $rightKind === self::MIXED && self::isText($this->resolved($left)) ? 'CAST(' . $b . ' AS CHAR)' : $this->protect($right, $left),
                ];
                $order = $isRange ? $this->textOrder([$left, $right]) : null;
                $a .= $order ?? $this->collationFor($left, $right);
            }
        }
        if ($operator !== '<=>') {
            return $text ?? $a . $sign . $b;
        }

        // NULL <=> NULL is true, and SQLite has no operator that the translator can read.
        return 'COALESCE(' . ($text ?? $a . ' = ' . $b) . ', ' . $a . ' IS NULL AND ' . $b . ' IS NULL)';
    }

    /**
     * A value compared with a number written as a string.
     *
     * @param array  $literal  The string.
     * @param string $number   The number it holds.
     * @param bool   $mirrored Whether the string is on the left.
     */
    private function compareWithNumber(array $value, string $sign, string $operator, array $literal, string $number, bool $mirrored): ?string
    {
        if ($operator === '<=>') {
            [$sign, $operator] = [' = ', '='];
        }
        $kind = $this->kind($value);
        if (self::isNumber($kind)) {
            return $mirrored ? $number . $sign . $value['text'] : $value['text'] . $sign . $number;
        }
        if ($kind !== self::UNKNOWN && $kind !== self::MIXED) {
            // SQLite converts it for a column, and two strings compare as strings.
            return null;
        }
        if (!isset(self::MIRROR[$operator])) {
            // A number equals the number, and a string the string.
            return $value['text'] . ($operator === '=' ? ' IN (' : ' NOT IN (') . $literal['text'] . ', ' . $number . ')';
        }
        if ($kind === self::MIXED) {
            $text = 'CAST(' . $value['text'] . ' AS CHAR)';

            return $mirrored ? $literal['text'] . $sign . $text : $text . $sign . $literal['text'];
        }

        return 'mysql_compare(quote(' . $value['text'] . '), ' . $literal['text'] . ') ' . ($mirrored ? self::MIRROR[$operator] : $operator) . ' 0';
    }

    private function in(array $left, string $gap, string $not): string
    {
        $in = $this->tokens[$this->at++] . $this->space();
        $start = $this->at;
        $operator = $gap . $not . $in;
        $left = $this->plain($left);
        if ($this->startsQuery($start + 1)) {
            $query = $this->group();

            return $left['text'] . $this->collationFor($left, $query['items'][0] ?? null) . $operator . $query['text'];
        }

        // The items one by one, to change some.
        [$left, $type] = $this->dated($left);
        $close = $this->closing[$start];
        ++$this->at;
        $kind = $this->kind($left);
        $number = $this->number($left);
        $list = $this->tokens[$start];
        $written = $others = [];
        $isMixed = $isBinary = false;
        $numericList = $this->isSelect && $kind === self::NAME && $type === null;
        while ($this->at < $close) {
            if ($this->tokens[$this->at] === ',') {
                $list .= $this->tokens[$this->at++];
                continue;
            }
            $list .= $this->space();
            if ($this->at >= $close) {
                break;
            }
            $value = $this->expression();
            if ($value['text'] === '') {
                $list .= $this->tokens[$this->at++];
                continue;
            }
            if ($value['operand'] !== null) {
                [$column, $item] = $this->matchDates($left, $value['operand']);
                $isPosition = isset($column['position']);
                $value = match (true) {
                    $column === $left => ['text' => $item['text'], 'kind' => $item['kind'], 'operand' => $item],
                    // Nothing is equal to it: the number is compared in the other list.
                    $isPosition => ['text' => 'x' . $this->add(''), 'kind' => self::TEXT, 'operand' => null],
                    default => $value,
                };
                if ($column !== $left && ($isPosition || $type === 'time' || ($item['kind'] !== self::NUMBER && !isset($item['literal'])))) {
                    // The date is written in another way for this item, which goes in a list of its own. A constant is
                    // not a date if it gets here, but 5 may be a time.
                    $form = isset($column['literal']) ? $this->literals[$column['literal']] : $column['kind'];
                    $written[$form] = $column['text'];
                    $others[$form][] = $this->number($item) ?? $item['text'];
                }
            }
            $isBinary = $isBinary || $this->isBinary($value['operand']);
            $itemNumber = $this->number($value['operand']);
            $itemKind = $value['operand'] === null ? $value['kind'] : $this->kind($value['operand']);
            $isMixed = $isMixed || ($itemKind !== self::TEXT && $itemKind !== self::LITERAL);
            $numericList = $numericList && (self::isNumber($itemKind) || $itemKind === self::NULL);
            if ($this->isSelect && $kind === self::LITERAL && self::isNumber($itemKind)) {
                $number ??= '(' . $left['text'] . ' + 0)';
            }
            if ($itemNumber !== null && self::isNumber($kind)) {
                $list .= $itemNumber;
            } elseif ($this->isSelect && $itemKind === self::LITERAL && self::isNumber($kind)) {
                $list .= $value['text'] . ' + 0';
            } elseif ($itemNumber !== null && ($kind === self::UNKNOWN || $kind === self::MIXED)) {
                $list .= $value['text'] . ', ' . $itemNumber;
            } elseif ($itemKind === self::NUMBER && in_array($kind, [self::UNKNOWN, self::MIXED, self::TEXT], true) && preg_match('~^-?\d+(?:\.\d+)?$~D', $value['text']) === 1) {
                $list .= $value['text'] . ', ' . $this->add($value['text']);
            } else {
                $list .= $value['operand'] === null ? $value['text'] : $this->protect($value['operand'], $left);
            }
        }
        $list .= $this->tokens[$this->at++];
        if ($numericList && $this->resolved($left) === self::TEXT) {
            return $left['text'] . ' + 0' . $operator . $list;
        }
        if ($number === null || !$isMixed) {
            // SQLite does not look at the collations of a list.
            $collation = $number === null ? $this->collationFor($left, ['kind' => self::LITERAL, 'binary' => $isBinary]) : '';

            $text = $left['text'] . $collation . $operator . $list;
            foreach ($others as $form => $items) {
                $text .= ($not === '' ? ' OR ' : ' AND ') . $written[$form] . $operator . '(' . implode(', ', $items) . ')';
            }

            return $others === [] ? $text : '(' . $text . ')';
        }

        // SQLite converts neither side for a list: the string is looked up as such, and as a number.
        return '(' . $left['text'] . $operator . $list . ($not === '' ? ' OR ' : ' AND ') . $number . $operator . $list . ')';
    }

    private function between(array $value, string $gap, string $not): ?string
    {
        $between = $gap . $not . $this->tokens[$this->at++] . $this->space();
        $low = $this->operand();
        $and = $this->space();
        if ($low === null || $this->word($this->at) !== 'AND') {
            return null;
        }
        $and .= $this->tokens[$this->at++] . $this->space();
        $high = $this->operand();
        if ($high === null) {
            return null;
        }

        [$column, $low, $high] = [$this->plain($value), $this->plain($low), $this->plain($high)];
        if (($column['kind'] === self::NUMBER || isset($column['literal'])) && !$this->isInteger($low) && !$this->isInteger($high)) {
            // One bound that is a date makes dates of the value and of the other bound.
            if ($this->dateType($low) !== null) {
                [$column, $high] = [$this->matchDates($low, $column)[1], $this->matchDates($low, $high)[1]];
            } elseif ($this->dateType($high) !== null) {
                [$column, $low] = [$this->matchDates($high, $column)[1], $this->matchDates($high, $low)[1]];
            }
        } elseif ($this->isSelect && isset($column['literal']) && ($this->dateType($low) !== null || $this->dateType($high) !== null)) {
            // With a date and an integer bound, MySQL compares all three as numbers, including YYYYMMDD for a DATE.
            return $column['text'] . ' + 0' . $between . $this->asNumber($low)['text'] . $and . $this->asNumber($high)['text'];
        }
        if ($this->hasLists && (self::isNumber($this->resolved($low)) || self::isNumber($this->resolved($high)))) {
            // With one number, all three are, also a text that has none: it is 0.
            $position = $this->position($column);
            if ($position !== null) {
                $column = $position;
                [$low, $high] = array_map(fn (array $bound): array => isset($bound['literal']) ? self::value($this->number($bound) ?? (string) max(-1.0e308, min(1.0e308, (float) $this->literals[$bound['literal']])), self::NUMBER) : $bound, [$low, $high]);
            }
        }
        [$value, $first] = $this->matchDates($column, $low);
        [$other, $last] = $this->matchDates($column, $high);
        if ($value['text'] !== $other['text']) {
            // It is not the same for both: a date for one, and a number or a date with a time for the other.
            return ($not === '' ? '((' : '(NOT (') . $this->compare($column, ' >= ', '>=', $low) . ' AND ' . $this->compare($column, ' <= ', '<=', $high) . '))';
        }
        [$low, $high] = [$first, $last];
        $kind = $this->kind($value);
        [$lowNumber, $highNumber] = [$this->number($low), $this->number($high)];
        $isNumeric = self::isNumber($kind);
        $hasNumber = self::isNumber($this->kind($low)) || self::isNumber($this->kind($high));
        [$a, $b, $text] = [$low['text'], $high['text'], $value['text']];
        if ($kind === self::UNKNOWN && $lowNumber !== null && $highNumber !== null) {
            return 'mysql_compare(quote(' . $text . '), ' . $a . ', ' . $b . ')' . ($not === '' ? ' = 0' : ' <> 0');
        }
        if ($kind === self::MIXED && !$hasNumber) {
            return 'CAST(' . $text . ' AS CHAR)' . $this->collationFor($value, $low, $high) . $between . $a . $and . $b;
        }
        $number = $this->number($value);
        if ($isNumeric || ($hasNumber && ($number !== null || $this->isString($value, $kind, true)))) {
            // All three are compared as numbers.
            $text = $number ?? $text . ($isNumeric ? '' : ' + 0');
            $a = $lowNumber ?? $a . ($this->isString($low, $this->kind($low), true) ? ' + 0' : '');
            $b = $highNumber ?? $b . ($this->isString($high, $this->kind($high), true) ? ' + 0' : '');
        } else {
            [$a, $b] = [$this->protect($low, $value), $this->protect($high, $value)];
            $text .= $this->textOrder([$value, $low, $high]) ?? $this->collationFor($value, $low, $high);
        }

        return $text . $between . $a . $and . $b;
    }

    /** The value to compare, for one that is not written like that: see JSON_EXTRACT in call(). */
    private function plain(array $value): array
    {
        return isset($value['plain']) ? ['text' => $value['plain'], 'kind' => self::UNKNOWN, 'collated' => true] : $value;
    }

    /**
     * MySQL compares a date with anything as dates. A string is written like the ones that the
     * column holds, and so is a number that can be a date; with another number, it is the date
     * that becomes one. So does an ENUM or a SET: see position().
     *
     * @return array{array, array} Both values, in the same order.
     */
    private function matchDates(array $left, array $right): array
    {
        if ($this->schema === null) {
            return [$left, $right];
        }
        if ($this->isBytes($left) !== $this->isBytes($right)) {
            return $this->isBytes($left) ? $this->matchBytes($left, $right) : array_reverse($this->matchBytes($right, $left));
        }
        // Most comparisons end here, without asking for the type of any column.
        if ($this->dateIn($right) === null && $this->dateIn($left) === null
            && !(isset($left['name']) && isset($right['name'])) && !isset($left['date']) && !isset($right['date'])
            && !self::isNumber($this->kind($left)) && !self::isNumber($this->kind($right))) {
            return [$left, $right];
        }
        if ($this->hasLists && self::isNumber($this->resolved($right)) && ($position = $this->position($left)) !== null) {
            return [$position, $right];
        }
        if ($this->hasLists && self::isNumber($this->resolved($left)) && ($position = $this->position($right)) !== null) {
            return [$left, $position];
        }
        [[$left, $leftType], [$right, $rightType]] = [$this->dated($left), $this->dated($right)];
        if ($leftType !== null && $rightType !== null) {
            $a = $this->datePrecision($left, $leftType);
            $b = $this->datePrecision($right, $rightType);

            return [self::withTime($left, $leftType, $rightType, $a, $b), self::withTime($right, $rightType, $leftType, $b, $a)];
        }
        if ($leftType !== null) {
            return $this->matchDate($left, $leftType, $right);
        }
        if ($rightType !== null) {
            return array_reverse($this->matchDate($right, $rightType, $left));
        }

        return [$left, $right];
    }

    /** COALESCE returns the selected string in its own character set. Only distribute literal offsets. */
    private function coalesced(array $items, string $word, array $positions): array
    {
        if ($word === 'LEFT') {
            array_unshift($positions, '1');
        }
        $suffix = $positions === [] ? '' : ', ' . implode(', ', $positions);
        $parts = [];
        foreach ($items as $item) {
            $binary = $this->binaryString($item);
            $call = match ($word) {
                'CHAR_LENGTH', 'CHARACTER_LENGTH' => $binary ? 'OCTET_LENGTH' : 'mysql_char_length',
                'RIGHT' => $binary ? 'mysql_right_bytes' : 'mysql_right',
                default => $binary ? 'mysql_substring_bytes' : 'mysql_substring',
            };
            $source = $this->decimalText($item, formatFloat: true) ?? 'CAST(' . $item['text'] . ' AS CHAR)';
            $parts[] = self::value($call . '(' . $source . $suffix . ')', self::TEXT) + ['binaryCast' => $binary];
        }

        return [implode(', ', array_column($parts, 'text')), $parts];
    }

    /** A binary column or cast wins over text, but a binary literal yields to a text column. */
    private function binaryResult(array $items): bool
    {
        $binary = $text = false;
        foreach ($items as $item) {
            if ($item === null) {
                continue;
            }
            if ($this->binaryString($item)) {
                if (!isset($item['bytes']) && !isset($item['coercible'])) {
                    return true;
                }
                $binary = true;
            } elseif (isset($item['textCast']) || ($item['comparison'] ?? '') !== '' || (isset($item['name']) && $this->resolved($item) === self::TEXT)) {
                $text = true;
            }
        }

        return $binary && !$text;
    }

    /** A binary string in MySQL can still have SQLite storage class TEXT. */
    private function binaryString(array $value): bool
    {
        return ($value['binaryCast'] ?? false) || $this->isBytes($value);
    }

    /** Whether SQLite has a value as a BLOB, which is never equal to a text for it. */
    private function isBytes(array $value): bool
    {
        return isset($value['name']) ? $this->storages($value) === ['BLOB'] : isset($value['bytes']);
    }

    /** @return array{array, array} */
    private function matchBytes(array $bytes, array $other): array
    {
        if (isset($other['literal'])) {
            // So that an index can still be used.
            return [$bytes, ['text' => 'x' . $this->add(bin2hex($this->literals[$other['literal']])), 'kind' => self::TEXT, 'collated' => true, 'binary' => true, 'bytes' => true]];
        }

        if (!self::isText($this->resolved($other))) {
            return [$bytes, $other];
        }
        // x'41' is compared like the column on the other side, and a column of bytes byte by byte.
        $isColumn = isset($bytes['name']);

        return [['text' => 'CAST(' . $bytes['text'] . ' AS CHAR)' . ($isColumn ? self::BYTES : ''), 'kind' => self::TEXT, 'collated' => true, 'binary' => $isColumn], $other];
    }

    /** @return array{array, array} */
    private function matchDate(array $date, string $type, array $other): array
    {
        $read = $this->dateIn($other);
        $text = $read === null ? null : Dates::compared($type, $read);
        if ($text !== null) {
            $precision = $this->datePrecision($date, $type);
            if ($precision > 0) {
                // Pad the literal so an index can still be used. Extra nonzero digits matter.
                $text = str_pad(strlen($text) === 19 ? $text . '.' : $text, 20 + $precision, '0');
            }
            $literal = $this->add($text);

            return [$date, ['text' => $literal, 'kind' => self::LITERAL, 'literal' => self::index($literal)]];
        }

        if (!self::isNumber($this->kind($other)) && !$this->isInteger($other)) {
            return [$date, $other];
        }

        return [$this->asNumber($date), $other];
    }

    /**
     * The date that a literal says.
     *
     * @return array{date: string, time: string}|null
     */
    private function dateIn(array $value): ?array
    {
        $zeros = $this->schema !== null && $this->schema->zeroInDate;
        $date = match (true) {
            isset($value['literal']) => Dates::read($this->literals[$value['literal']], $zeros),
            $value['kind'] === self::NUMBER => Dates::fromNumber($value['text'], $zeros),
            default => null,
        };

        return is_array($date) ? $date : null;
    }

    private function datePrecision(array $value, string $type): int
    {
        if ($type !== 'datetime') {
            return 0;
        }
        $source = $this->sources($value)[0];

        return isset($source['table']) ? $this->schema->datePrecision($source['table'], $source['column']) : ($source['precision'] ?? 0);
    }

    /** A DATE next to a DATETIME is its midnight, with as many fractional digits as the other column. */
    private static function withTime(array $value, string $type, string $other, int $precision, int $target): array
    {
        $suffix = $type === 'date' && ($other === 'datetime' || $other === 'timestamp') ? ' 00:00:00' : '';
        if ($type !== 'time' && $precision < $target) {
            $suffix .= ($precision === 0 ? '.' : '') . str_repeat('0', $target - $precision);
        }

        return $suffix === '' ? $value : self::value('CONCAT(' . $value['text'] . ", '$suffix')", self::TEXT) + ['collated' => true];
    }

    /**
     * A value and the type of its date. MySQL makes a DATETIME of a DATE that comes together with others,
     * and SQLite leaves it without a time.
     *
     * @return array{array, string|null}
     */
    private function dated(array $value): array
    {
        $type = $this->dateType($value);
        if ($type !== 'mixed') {
            return [$value, $type];
        }
        $text = $value['text'];

        return [self::value("CONCAT($text, SUBSTRING(' 00:00:00', LENGTH($text) - 9))", self::TEXT) + ['collated' => true, 'date' => 'datetime'], 'datetime'];
    }

    /** The type of a date, for a column of a table or a function that gives one: "mixed" is a DATE or a DATETIME. */
    private function dateType(array $value): ?string
    {
        if (isset($value['date'])) {
            return $value['date'];
        }
        if (isset($value['table'])) {
            $type = $this->schema?->storage($value['table'], $value['column']) === 'TEXT' ? $this->schema->type($value['table'], $value['column']) : null;

            $type = $type === 'timestamp' ? 'datetime' : $type ?? '';

            return isset(self::SEPARATORS[$type]) ? $type : null;
        }

        return isset($value['name']) && $this->schema !== null ? $this->commonDate($this->sources($value)) : null;
    }

    /**
     * What an ENUM or a SET is for MySQL next to a number. Null for anything else, and for what stays a text: a column of a
     * UNION, and a list like '0','1', where a 1 that was written without quotes would be another value.
     */
    private function position(array $value): ?array
    {
        if (!$this->hasLists || !isset($value['name'])) {
            return null;
        }
        $sources = $this->sources($value);
        if (count($sources) !== 1 || !isset($sources[0]['table']) || isset($sources[0]['union'])) {
            return null;
        }
        $list = $this->schema?->list($sources[0]['table'], $sources[0]['column']);

        // As text: before PHP 8.4, a function gives a number in 32 bits.
        return $list === null || Functions::isAmbiguous($list) ? null : self::value('(mysql_position(' . $value['text'] . ', ' . $this->add($list) . ') + 0)', self::NUMERIC) + ['position' => true];
    }

    /** A value in an operation with numbers. */
    private function asNumber(array $value): array
    {
        $position = $this->position($value);
        if ($position !== null) {
            return $position;
        }
        [$value, $type] = $this->dated($this->plain($value));
        $digits = $value['text'];
        foreach (self::SEPARATORS[$type ?? ''] ?? [] as $separator) {
            $digits = 'REPLACE(' . $digits . ', ' . $this->add($separator) . ', ' . $this->add('') . ')';
        }

        return $digits === $value['text'] ? $value : self::value('(' . $digits . ' + 0)', self::NUMERIC);
    }

    /**
     * What to add to the left side of a comparison, so that SQLite compares as MySQL: byte by
     * byte if any side comes from a binary column, and without telling "a" from "A" otherwise.
     * By itself, SQLite takes the collation of the first column there is, and bytes without one.
     */
    private function collationFor(array $left, ?array ...$others): string
    {
        $names = [];
        $isBinary = false;
        $computed = false;
        foreach ([$left, ...$others] as $value) {
            if ($value === null) {
                continue;
            }
            if ($this->isCollated($value) || ($value !== $left && self::isNumber($this->kind($value)))) {
                return '';
            }
            $isBinary = $isBinary || $this->isBinary($value);
            $computed = $computed || isset($value['comparison']);
            if (isset($value['name'])) {
                $names[] = $value;
            }
        }
        if (($names === [] || $computed) && ($comparison = $this->textCollation([$left, ...$others])) !== null) {
            return $comparison;
        }
        if (count($names) === 2 && ($a = $this->textName([$names[0]])) !== null && ($b = $this->textName([$names[1]])) !== null && $a !== $b) {
            $comparison = self::comparisonName(Collations::preferred($a, $b));
            if ($comparison !== null) {
                return $comparison;
            }
        }
        if ($isBinary) {
            return $names !== [] && !$this->isBinary($names[0]) ? self::BYTES : $this->collation($names[0] ?? null);
        }

        // What a subquery computes has no collation of its own.
        return !in_array(self::NAME, array_map($this->kind(...), $names), true) ? $this->collation($left) : '';
    }

    /** A column outweighs literals. An empty name means only literals, null an unknown or mixed collation. */
    private function inherited(array $items, Schema $schema): ?string
    {
        $name = '';
        foreach ($items as $item) {
            if ($item === null) {
                return null;
            }
            foreach ($this->sources($item) as $source) {
                if ($source['kind'] === self::LITERAL || $source['kind'] === self::NULL) {
                    continue;
                }
                $next = isset($source['table'])
                    ? $schema->columns($source['table'])[$source['column']]['collation'] ?? null
                    : ($source['comparison'] ?? null);
                if ($next !== null && $name !== '' && $next !== '' && $name !== $next) {
                    $next = Collations::preferred($name, $next);
                }
                if ($next === null) {
                    return null;
                }
                if ($next !== '') {
                    $name = $next;
                }
            }
        }

        return $name;
    }

    /** @phpstan-assert-if-true Schema $this->schema */
    private function readsText(): bool
    {
        return $this->schema !== null && $this->word($this->types[0] === 'space' ? 1 : 0) === 'SELECT';
    }

    private function textName(array $items): ?string
    {
        if (!$this->readsText()) {
            return null;
        }
        $name = $this->inherited($items, $this->schema);

        return $name === '' ? $this->schema->connectionCollation : $name;
    }

    /** Hex keeps embedded zeros, separators and binary case intact in a multi-column distinct count. */
    private function distinctPart(array $value): string
    {
        $text = $value['text'];
        $name = $value['named'] ?? $this->textName([$value]);
        $id = Collations::orderId($name);
        if ($id !== null) {
            return 'hex(mysql_group_key(' . $text . ', ' . $id . '))';
        }
        if ($name !== null && Collations::expression($name) === 'RTRIM') {
            return 'hex(RTRIM(' . $text . '))';
        }

        return $this->isBinary($value) ? 'hex(' . $text . ')' : 'quote(' . $text . ')';
    }

    /** Use an existing index when it already compares with the column's MySQL collation. */
    private function groupKey(?array $value): ?string
    {
        if (!isset($value['name']) || ($id = Collations::orderId($this->textName([$value]))) === null) {
            return null;
        }
        $sources = $this->sources($value);
        if (count($sources) !== 1 || !isset($sources[0]['table']) || $this->schema?->comparison($sources[0]['table'], $sources[0]['column']) !== 'NOCASE') {
            return null;
        }

        return 'mysql_group_key(' . $value['text'] . ', ' . $id . ')';
    }

    private function textOrder(array $items): ?string
    {
        $id = Collations::orderId($this->textName($items));

        return $id === null ? null : ' COLLATE mysql_order_' . $id;
    }

    private function textCollation(array $items): ?string
    {
        return self::comparisonName($this->textName($items));
    }

    private static function comparisonName(?string $name): ?string
    {
        $collation = $name === null ? null : Collations::expression($name);

        return $collation !== null ? ' COLLATE ' . $collation : ($name === 'utf8mb4_0900_bin' ? self::BYTES : null);
    }

    /** @param array{text: string, operand: array|null} $value */
    private function collate(array $value): string
    {
        $group = $this->clause === 'BY' || ($this->clause === 'SELECT' && $this->union === null);

        return $value['text'] . (($group ? $this->textCollation([$value['operand']]) : null) ?? $this->collation($value['operand']));
    }

    /** What to add to a value so that SQLite compares it as MySQL: only a text needs it, and not all of them. */
    private function collation(?array $value): string
    {
        if ($value === null || $this->isCollated($value)) {
            return '';
        }
        if ($this->isBinary($value)) {
            // A column of a UNION has the collation of its first query, which may not be the binary one.
            return isset($value['name']) && array_filter($this->sources($value), fn (array $source): bool => !$this->isBinary($source)) !== [] ? self::BYTES : '';
        }

        return in_array($this->kind($value), [self::TEXT, self::LITERAL, self::MIXED, self::UNKNOWN], true) ? ' COLLATE NOCASE' : '';
    }

    /** Whether nothing has to be added to a value: the statement says its collation, or it is a date. */
    private function isCollated(array $value): bool
    {
        if (!isset($value['name'])) {
            return $value['collated'] ?? false;
        }

        return $this->kind($value) !== self::NAME && array_filter($this->sources($value), static fn (array $source): bool => !($source['collated'] ?? false)) === [];
    }

    /** Whether a value is compared byte by byte: a column with a binary collation, or what is computed from one. */
    private function isBinary(?array $value): bool
    {
        if (isset($value['table'])) {
            return $this->schema !== null && $this->schema->isBinary($value['table'], $value['column']);
        }

        return isset($value['name']) ? array_filter($this->sources($value), $this->isBinary(...)) !== [] : $value['binary'] ?? false;
    }

    /** What a value is where it is used: a name may stand for a computed value. */
    private function kind(array $value): int
    {
        if (!isset($value['name'])) {
            return $value['kind'];
        }
        if ($this->queries === [] && !$this->isInAliases && $value['aliases'] === '') {
            // Every name is a column of a table.
            $this->early = $this->early || ($value['scope'] > 0 && $this->scopes[$value['scope']]['from'] === []);

            return self::NAME;
        }
        $kind = $this->resolved($value);
        $computed = array_filter($this->sources($value), static fn (array $source): bool => $source['kind'] !== self::NAME);

        return $computed === [] && $kind !== self::MIXED ? self::NAME : $kind;
    }

    /** The same, with the type of the column when the schema has it: TEXT or NUMERIC, UNKNOWN for bytes, and NAME when nobody knows it. */
    private function resolved(array $value): int
    {
        $operand = $value['operand'] ?? $value;
        if (!isset($operand['name'])) {
            return $operand['kind'];
        }
        $kinds = array_map(fn (array $source): int => match (isset($source['table']) ? $this->schema?->storage($source['table'], $source['column']) : null) {
            null => $source['kind'],
            'TEXT' => self::TEXT,
            'BLOB' => self::UNKNOWN,
            default => self::NUMERIC,
        }, $this->sources($operand));

        // The queries of a UNION may give numbers and strings.
        return array_unique($kinds) === [self::NAME] ? self::NAME : self::common($kinds);
    }

    /** @return list<string|null> The ways in which SQLite may store a column. */
    private function storages(array $value): array
    {
        return array_values(array_unique(array_map(
            fn (array $source): ?string => isset($source['table']) ? $this->schema?->storage($source['table'], $source['column']) : null,
            $this->sources($value),
        )));
    }

    /**
     * Where a value comes from: the column of a table, or a value that is computed. A name is looked up in the query
     * where it is written, and then in the ones around it. A UNION may give several.
     *
     * @return list<array{kind: int, table?: string, column?: string, date?: string, collated?: bool, binary?: bool, union?: bool}>
     */
    private function sources(array $value): array
    {
        if (!isset($value['name'])) {
            return [$value];
        }
        $first = null;
        $isUnion = false;
        $sources = $seen = [];
        $pending = [$value];
        while (($next = array_pop($pending)) !== null) {
            $isUnion = $isUnion || isset($next['union']);
            if (!isset($next['name'])) {
                // The queries of a UNION may read the same.
                $sources[serialize($next)] = $next;
                continue;
            }
            $key = $next['scope'] . ' ' . $next['aliases'] . ' ' . strtolower($next['name']);
            $first ??= $key;
            // Each name once: WITH RECURSIVE reads from itself.
            $found = $this->found[$key] ?? (isset($seen[$key]) ? [] : $this->lookUp($next));
            $seen[$key] = true;
            $pending = [...$pending, ...array_reverse($found)];
        }

        $sources = $sources === [] ? self::NOBODY_KNOWS : array_values($sources);

        return $this->found[$first] = $isUnion ? array_map(static fn (array $source): array => $source + ['union' => true], $sources) : $sources;
    }

    /** @return list<array> What a name stands for where it is used: columns of tables, and values of the queries it is read from. */
    private function lookUp(array $value): array
    {
        $name = strtolower($value['name']);
        [$table, $column] = self::parts($name);
        $alias = $table === null ? null : self::lastPart($table);
        $aliases = $value['aliases'];
        $found = $alias === null && $aliases === 'first' ? $this->selected($value['scope'], $column) : [];
        // A star is many columns.
        for ($i = str_ends_with($name, '*') || $column === self::STAR . '*' ? null : $value['scope']; $i !== null && $found === []; $i = $scope['outer']) {
            $scope = $this->scopes[$i];
            // The FROM may come later.
            $this->early = $this->early || ($i > 0 && $scope['from'] === []);
            $isKnown = true;
            foreach ($scope['from'] as $name => $from) {
                if ($alias === null ? $found !== [] && array_intersect(['*', $column], $from['shared']) !== [] : $alias !== (string) $name) {
                    // Of a column that they share, SQLite reads the first one.
                    continue;
                }
                if (isset($from['table'])) {
                    if ($this->schema?->storage($from['table'], $column) !== null) {
                        $found[] = ['kind' => self::NAME, 'table' => $from['table'], 'column' => $column];
                    }
                    continue;
                }
                $columns = $this->columnsOf($from['query']);
                $isUnion = count($this->queries[$from['query']]['selects']) > 1;
                foreach ($columns as [$selected, $values]) {
                    if ($selected === $column) {
                        $found = [...$found, ...($isUnion ? array_map(static fn (array $value): array => $value + ['union' => true], $values) : $values)];
                    }
                }
                if ($found === [] && $alias !== null) {
                    return [['kind' => self::UNKNOWN]];
                }
                $isKnown = $isKnown && !in_array(self::STAR . '*', array_column($columns, 0), true);
            }
            if ($found === [] && $alias === null && $aliases !== '') {
                $found = $this->selected($i, $column);
            }
            if (!$isKnown || isset($scope['from'][$alias ?? ''])) {
                // It has to be one of these.
                break;
            }
            $aliases = $scope['aliases'];
        }

        return $found === [] ? self::NOBODY_KNOWS : $found;
    }

    /** @return list<array> The values that a query gives a name to. */
    private function selected(int $select, string $name): array
    {
        return array_values(array_column(array_filter($this->scopes[$select]['items'], static fn (array $item): bool => $item[0] === $name), 1));
    }

    /** @return list<array{string, list<array>}> The columns of a subquery: see columns(). */
    private function columnsOf(int $query): array
    {
        // It is being read when WITH RECURSIVE reads from itself.
        $this->early = $this->early || $this->queries[$query]['selects'] === [];

        if (isset($this->found[$query])) {
            return $this->found[$query];
        }
        if (isset($this->following[$query])) {
            $this->repeated[$query] = true;

            return [];
        }
        $this->following[$query] = true;
        $columns = $this->columns($this->queries[$query]);
        unset($this->following[$query], $this->repeated[$query]);
        if ($this->repeated === []) {
            $this->found[$query] = $columns;
        }

        return $columns;
    }

    /**
     * The columns that a query gives: the name of each one, and the value that every SELECT of a UNION has there.
     *
     * @param array{selects: list<int>, names: list<string>} $query
     *
     * @return list<array{string, list<array>}> The name is STAR and "*" for columns that are not known.
     */
    private function columns(array $query): array
    {
        $columns = [];
        foreach ($query['selects'] as $select) {
            foreach ($this->items($select) as $i => [$name, $value]) {
                $columns[$i] ??= [$query['names'][$i] ?? $name, []];
                $columns[$i][1][] = $value;
            }
        }

        return $columns;
    }

    /** @return list<array{string, array}> What a query selects, up to a place, with the columns that each star stands for. */
    private function items(int $select, ?int $end = null): array
    {
        $items = [];
        foreach (array_slice($this->scopes[$select]['items'], 0, $end) as [$name, $value]) {
            if (!str_starts_with($name, self::STAR)) {
                $items[] = [$name, $value];
                continue;
            }
            $columns = [];
            foreach ($this->scopes[$select]['from'] as $alias => $from) {
                $names = array_keys(isset($from['table']) ? $this->schema?->stored($from['table']) ?? [] : array_column($this->columnsOf($from['query']), 1, 0));
                $columns[$alias] = array_map(static fn (int|string $column): array => [(string) $alias, (string) $column], $names === [] ? [self::STAR . '*'] : $names);
            }
            foreach ($name === self::STAR . '*' ? self::star($this->scopes[$select]['joins'] ?? [], $columns) : $columns[self::lastPart(substr($name, 1, -2))] ?? [] as [$alias, $column]) {
                $items[] = [$column, ['kind' => self::NAME, 'name' => self::quoted($alias) . '.' . self::quoted($column), 'scope' => $select, 'aliases' => '']];
            }
        }

        return $items;
    }

    /**
     * The columns that a star stands for, in the order of SQLite. The ones that two tables share are listed with the
     * first one, but in parentheses they go before the other columns of the table on their left, and only once.
     *
     * @param list<array{string|array, list<string>}> $joins
     * @param array<list<array{string, string}>> $columns The columns of each table, with its name.
     *
     * @return list<array{string, string}>
     */
    private static function star(array $joins, array $columns, bool $isInside = false): array
    {
        $own = $shared = $left = $all = $listed = [];
        foreach ($joins as $i => [$name, $using]) {
            $own[$i] = is_array($name) ? self::star($name, $columns, true) : $columns[$name] ?? [];
            $names = array_column($own[$i], 1);
            $shared[$i] = $using === ['*'] ? array_unique(array_intersect($names, array_keys($left))) : $using;
            $left += array_combine($names, $own[$i]);
        }
        foreach ($own as $i => $list) {
            foreach ($isInside ? array_diff($shared[$i + 1] ?? [], $listed) : [] as $column) {
                $all[] = $left[$column] ?? ['', $column];
                $listed[] = $column;
            }
            $skipped = $isInside ? $listed : $shared[$i];
            foreach ($list as $item) {
                $at = array_search($item[1], $skipped, true);
                if ($at === false) {
                    $all[] = $item;
                } else {
                    unset($skipped[$at]);
                }
            }
        }

        return $all;
    }

    private static function isNumber(int $kind): bool
    {
        return $kind === self::NUMBER || $kind === self::NUMERIC;
    }

    private static function isText(int $kind): bool
    {
        return $kind === self::TEXT || $kind === self::MIXED || $kind === self::LITERAL;
    }

    /**
     * Whether SQLite would compare a value as a string with a number: a computed value that
     * may be one, or a text column. In writes, keep the index for equality with a plain number.
     */
    private function isString(array $value, int $kind, bool $columnsToo): bool
    {
        if ($kind === self::NAME) {
            return $columnsToo ? in_array($this->resolved($value), [self::TEXT, self::UNKNOWN, self::MIXED], true)
                : $this->isSelect && $this->resolved($value) === self::TEXT;
        }

        // In a SELECT a string starts with a number or converts to zero. A strict write can reject it instead.
        return $kind === self::TEXT || $kind === self::UNKNOWN || $kind === self::MIXED || ($kind === self::LITERAL && $this->isSelect);
    }

    /** The number that a string literal holds, or null. */
    private function number(?array $value): ?string
    {
        if (!isset($value['literal'])) {
            return null;
        }
        $text = $this->literals[$value['literal']];

        return preg_match('~^-?\d+(?:\.\d+)?$~D', $text) === 1 ? $text : null;
    }

    // --------------------------------------------------------------- Columns

    /**
     * The translator rewrites every string that looks like a date, whatever it is for. One
     * that meets a column of another type is split, so that it stays as it was written.
     */
    private function protect(array $literal, array $column): string
    {
        if (!isset($literal['literal']) || $this->schema === null || !PassthroughPolicy::changesAsDate($this->literals[$literal['literal']])) {
            return $literal['text'];
        }
        foreach ($this->sources($column) as $source) {
            $type = isset($source['table']) ? $this->schema->type($source['table'], $source['column']) : $source['date'] ?? ($source['kind'] === self::TEXT ? 'text' : null);
            if ($type !== null) {
                return isset(self::DATE_TYPES[$type]) ? $literal['text'] : $this->split($literal['literal']);
            }
        }

        return $literal['text'];
    }

    private function split(int $literal): string
    {
        $value = $this->literals[$literal];

        return 'CONCAT(' . $this->add(substr($value, 0, 4)) . ', ' . $this->add(substr($value, 4)) . ')';
    }

    /** Adds a string literal to the statement. */
    private function add(string $value): string
    {
        $this->literals[] = $value;

        return "\0" . (count($this->literals) - 1) . "\0";
    }

    /** The name of the column that a value of an INSERT goes to. */
    private function targetColumn(int $index): string
    {
        if ($this->targetColumns === null) {
            $this->targetColumns = $this->target === '' || $this->schema === null ? [] : array_keys($this->schema->columns($this->target));
        }

        return $this->targetColumns[$index] ?? '';
    }

    /** A value as MySQL stores it in a column: rounded to the digits the column has. */
    private function store(array $value, string $table, string $column): string
    {
        $text = $value['text'];
        if ($text === '' || $table === '' || $column === '' || $this->schema === null) {
            return $text;
        }
        $definition = $this->schema->columns($table)[$column] ?? null;
        if ($definition === null) {
            return $text;
        }
        $type = $definition['type'];
        $literal = $value['operand']['literal'] ?? null;
        if ($type === 'date' || $type === 'datetime' || $type === 'timestamp') {
            return $this->storeDate($value, $type, $column);
        }
        if ($literal === null && in_array($type, ['char', 'varchar', 'tinytext', 'text', 'mediumtext', 'longtext'], true)) {
            return $this->storeText($value['operand'] ?? $value) ?? $text;
        }
        // What a UNION gives is a text.
        $position = $this->union === null ? $this->position($value['operand'] ?? $value) : null;
        if (($type === 'float' || $type === 'double') && $position !== null) {
            return $position['text'];
        }
        if ($type !== 'decimal' && !isset(self::INTEGER_TYPES[$type])) {
            return $literal !== null && !isset(self::DATE_TYPES[$type]) && PassthroughPolicy::changesAsDate($this->literals[$literal])
                ? $this->split($literal)
                : $text;
        }
        if (strcasecmp(trim($text), 'DEFAULT') === 0 || $value['kind'] === self::NULL) {
            return $text;
        }
        if ($position !== null) {
            return $position['text'];
        }
        $number = $literal !== null ? $this->literals[$literal] : ($value['kind'] === self::NUMBER ? $text : '');
        if (preg_match('~^-?\d*\.?\d+(?:e[+-]?\d+)?$~Di', $number) === 1) {
            $isDouble = stripos($number, 'e') !== false;
            if (!$isDouble && strlen((string) strrchr($number, '.')) - 1 <= $definition['scale']) {
                return $text;
            }
            // 2.5e0 is a DOUBLE, and an integer column takes the even number.
            $rounded = $isDouble && $literal === null && $type !== 'decimal' ? (string) Functions::roundDouble((float) $number, 0) : number_format(round((float) $number, $definition['scale']), $definition['scale'], '.', '');

            return $literal !== null ? $this->add($rounded) : $rounded;
        }
        if ($literal !== null || ($type !== 'decimal' && !$this->roundIntegers)) {
            return $text;
        }

        return 'ROUND(' . $this->exact($value['operand'] ?? $value, $definition['scale'])['text'] . ', ' . $definition['scale'] . ')';
    }

    /** Format numbers before applying a text column's length, without converting quoted numbers. */
    private function storeText(array $value): ?string
    {
        if ($this->scale($value) === -1) {
            return 'MYSQL_DOUBLE_TEXT(' . $value['text'] . ')';
        }
        if (isset($value['quotient'])) {
            [$left, $right, $a, $b] = $value['quotient'];
            if (is_numeric($left) && is_numeric($right) && ($answer = Numbers::quotient($left, $right, (int) $a, (int) $b)) !== null) {
                return $this->add($answer);
            }
        }
        if ($value['kind'] === self::NUMBER && preg_match('~^([-+]?)0*(\d*)(\.\d+)$~D', $value['text'], $parts) === 1) {
            $sign = $parts[1] === '-' && trim($value['text'], '-0.') !== '' ? '-' : '';

            return $this->add($sign . ($parts[2] === '' ? '0' : $parts[2]) . $parts[3]);
        }

        return $this->decimalText($value);
    }

    /** A date as the column keeps it. SQLite would take a day that does not exist for the next month. */
    private function storeDate(array $value, string $type, string $column): string
    {
        if ($this->dateType($value['operand'] ?? $value) === 'time') {
            return $this->today($value);
        }
        $literal = $value['operand']['literal'] ?? null;
        $text = $literal !== null ? $this->literals[$literal] : ($value['kind'] === self::NUMBER ? $value['text'] : null);
        $zeros = $this->schema->zeroInDate;
        $read = $value['kind'] === self::NUMBER ? Dates::fromNumber($value['text'], $zeros) : null;
        $date = $text === null ? null : Dates::toStore($type, $read === null ? $text : $read['date'] . ' ' . $read['time'], $zeros, true);
        if ($date === false) {
            if ($this->schema->strict && ColumnLimits::$forgiven !== ColumnLimits::EVERYTHING) {
                throw new QueryException('Incorrect ' . ($type === 'date' ? 'date' : 'datetime') . " value: '$text' for column '$column' at row 1", '22007', 1292);
            }
            $date = $type === 'date' ? '0000-00-00' : '0000-00-00 00:00:00';
        }

        return $date === null || $date === $text ? $value['text'] : $this->add($date);
    }

    // --------------------------------------------------------------- Numbers

    /** Preserve decimal scale and, for text functions, the display width of a floating-point number. */
    private function decimalText(array $value, bool $formatFloat = false): ?string
    {
        $scale = $this->scale($value);
        if ($formatFloat && $scale === -1) {
            // Older SQLite builds can round an exponent literal differently when parsing it.
            if ($value['kind'] === self::NUMBER && is_numeric($value['text'])) {
                return $this->add((string) Numbers::floating((float) $value['text'], 22));
            }
            $source = $this->sources($value)[0];
            $type = isset($source['table']) ? $this->schema?->type($source['table'], $source['column']) : null;
            $width = match ($type) {
                'float' => 12,
                'double' => 24,
                default => 22,
            };

            return 'MYSQL_DOUBLE_TEXT(' . $value['text'] . ', ' . $width . ')';
        }
        if ($scale === null || $scale < 0 || $scale === 0) {
            return null;
        }

        return 'MYSQL_DECIMAL_TEXT((' . $value['text'] . ') * 1.0, ' . $scale . ')';
    }

    /**
     * How many digits a number has after the point when MySQL works it out exactly: an integer, a DECIMAL and what is
     * computed from them. It is -1 for a DOUBLE, which it rounds in binary, -2 for one that MySQL shows with a number
     * of decimals, as a DOUBLE(10,2) or in MariaDB after ROUND(x, 2), and null when it is not known.
     * Result::WHOLE_DECIMAL distinguishes a DECIMAL without a fractional part from an integer.
     */
    private function scale(?array $value): int|string|null
    {
        if ($value === null || array_key_exists('scale', $value)) {
            return $value['scale'] ?? null;
        }
        if ($value['kind'] === self::NUMBER && isset($value['text'])) {
            // The digits: it may be in parentheses.
            if (stripos($value['text'], 'e') !== false) {
                return -1;
            }
            $fraction = strrchr($value['text'], '.');

            return $fraction === false ? 0 : (strspn($fraction, '0123456789', 1) ?: Result::WHOLE_DECIMAL);
        }
        if (isset($value['table'])) {
            $scale = $this->schema?->scale($value['table'], $value['column']);

            return $scale === 0 && $this->schema->type($value['table'], $value['column']) === 'decimal' ? Result::WHOLE_DECIMAL : $scale;
        }

        return isset($value['name']) && $this->schema !== null ? $this->valueScale($this->sources($value)) : null;
    }

    /**
     * A literal NULL does not affect the scale of a UNION or a choice between values.
     *
     * @param list<array|null> $values
     */
    private function valueScale(array $values): int|string|null
    {
        $scales = [];
        foreach ($values as $value) {
            if ($value === null || $value['kind'] !== self::NULL) {
                $scales[] = $this->scale($value);
            }
        }

        return self::commonScale($scales);
    }

    /** @param list<int|string|null> $scales */
    private static function commonScale(array $scales): int|string|null
    {
        if ($scales === [] || in_array(null, $scales, true)) {
            return null;
        }
        $doubles = array_filter($scales, static fn (int|string $scale): bool => $scale < 0);
        $scale = max($doubles === [] ? $scales : $doubles);

        return $scale === 0 && in_array(Result::WHOLE_DECIMAL, $scales, true) ? Result::WHOLE_DECIMAL : $scale;
    }

    /** @param list<array|null> $arguments */
    private function scaleOf(string $function, array $arguments): int|string|null
    {
        if ($function === 'COUNT') {
            return 0;
        }
        if ($function === 'FULLTEXT_MATCH') {
            // The relevance of MATCH is a DOUBLE in the servers, with all its digits.
            return -1;
        }
        $digits = null;
        if ($function === 'ROUND' || $function === 'FORMAT' || $function === 'TRUNCATE') {
            // MySQL shows no more digits than the ones it is asked for, when they are written as a number.
            $digits = $function === 'FORMAT' ? null : $arguments[1]['text'] ?? '0';
            $arguments = array_slice($arguments, 0, 1);
        } elseif (isset(self::CHOOSERS[$function])) {
            $arguments = $function === 'ELT' ? [] : self::chosen($function, $arguments);
        } elseif (!in_array($function, ['SUM', 'AVG', 'ABS', 'MOD', 'LAG', 'LEAD', 'FIRST_VALUE', 'LAST_VALUE', 'NTH_VALUE'], true)) {
            return null;
        }
        $scale = $this->valueScale($arguments);

        if ($function === 'SUM' && $scale === 0) {
            return Result::WHOLE_DECIMAL;
        }
        if ($function === 'ROUND' && $scale === -1) {
            return -2;
        }
        if ($digits !== null && $scale !== null && $scale > 0 && preg_match('~^\s*(-?)\s*(\d+)\s*$~D', $digits, $asked) === 1) {
            return $asked[1] === '-' || (int) $asked[2] === 0 ? Result::WHOLE_DECIMAL : min($scale, (int) $asked[2]);
        }

        return $function === 'AVG' && $scale !== null && $scale >= 0 ? $scale + Numbers::DIVISION : $scale;
    }

    /**
     * ROUND() and FORMAT() of a number whose type is known.
     *
     * @param list<array|null> $arguments
     */
    private function rounded(string $function, array $arguments): ?array
    {
        $number = $arguments[0] ?? null;
        if (($function !== 'ROUND' && $function !== 'FORMAT') || $number === null || count($arguments) > 2 || in_array(null, $arguments, true)) {
            return null;
        }
        $digits = $arguments[1]['text'] ?? '0';
        $isDouble = ($this->scale($number) ?? 0) < 0;
        $text = $isDouble ? 'MYSQL_ROUND_DOUBLE(' . $number['text'] . ', ' . $digits . ')' : $this->exact($number)['text'];
        if ($text === $number['text']) {
            return null;
        }

        return $function === 'ROUND'
            ? self::value($isDouble ? $text : 'ROUND(' . $text . ', ' . $digits . ')', self::NUMERIC)
            : self::value('FORMAT(' . $text . ', ' . $digits . ')', self::TEXT);
    }

    /**
     * A number without what the binary arithmetic of SQLite adds to it or takes from it, when MySQL gives it exactly.
     *
     * @param int $needed The digits that stay without this.
     */
    private function exact(array $value, int $needed = 0): array
    {
        $isColumn = isset($value['name']) && array_filter($this->sources($value), static fn (array $source): bool => isset($source['table'])) !== [];
        $scale = $isColumn || $value['kind'] === self::NUMBER ? 0 : $this->scale($value) ?? 0;

        // More digits than these are not in a REAL.
        return $scale > $needed && $scale < 13 ? ['text' => 'ROUND(' . $value['text'] . ', ' . $scale . ')'] + $value : $value;
    }

    /** @return array{array, array} Two values to compare: 0.1 + 0.2 is 0.3 for MySQL. */
    private function matchScales(array $left, array $right): array
    {
        if (min($this->scale($left) ?? -1, $this->scale($right) ?? -1) < 0) {
            return [$left, $right];
        }
        // MySQL compares a quotient with more digits than it shows: 1 / 3 is not 0.3333.
        // Before PHP 8.4, a function gets an integer in 32 bits. What is already rounded needs nothing else.
        $exact = fn (array $value): array => preg_match('~/|\bAVG\s*\(~i', $value['text']) === 1 && (isset($value['precedence']) || preg_match('~^(?:ROUND|TRUNCATE|FLOOR|CEIL|CEILING)\s*\(~i', $value['text']) !== 1)
            ? ['text' => 'MYSQL_EXACT((' . $value['text'] . ') * 1.0)'] + $value : $this->exact($value);

        return [$exact($left), $exact($right)];
    }

    // --------------------------------------------------------------- Helpers

    /** @return array{text: string, kind: int} */
    private static function value(string $text, int $kind): array
    {
        return ['text' => $text, 'kind' => $kind];
    }

    private static function index(string $token): int
    {
        return (int) substr($token, 1, -1);
    }

    /** The last part of a name, without its quotes. */
    private static function lastPart(string $name): string
    {
        return self::parts($name)[1];
    }

    /** @return array{string|null, string} What a name has before its last part, and that part without its quotes, which may have dots. */
    private static function parts(string $name): array
    {
        preg_match_all('~`(?:[^`]|``)*`|[^.`\s]+~', $name, $parts);
        $last = (string) array_pop($parts[0]);

        return [$parts[0] === [] ? null : implode('.', $parts[0]), $last !== '' && $last[0] === '`' ? str_replace('``', '`', substr($last, 1, -1)) : $last];
    }

    private static function quoted(string $name): string
    {
        return '`' . str_replace('`', '``', $name) . '`';
    }
}
