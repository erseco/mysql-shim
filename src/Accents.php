<?php

declare(strict_types=1);

namespace MysqlShim;

/**
 * Searches and sorts texts without minding the accents, as MySQL does unless a column has a binary collation:
 * LIKE '%cancion%' finds "canción", and "Álvarez" comes before "Zapata".
 *
 * SQLite only takes "A" and "a" for the same letter. A collation of ours could change that everywhere, but it would
 * run PHP for every comparison, and the indexes that are already in a file would be out of order. So "=" and the
 * unique indexes stay as they are, and here LIKE and ORDER BY get a text without accents, once for each row.
 */
final class Accents
{
    /** The letters that MySQL and MariaDB take for another one with utf8mb4_unicode_ci and utf8mb4_unicode_520_ci. */
    private const LETTERS = [
        'a' => 'àáâãäåāăąǎǟǡǻȁȃȧḁạảấầẩẫậắằẳẵặ',
        'b' => 'ḃḅḇ',
        'c' => 'çćĉċčḉ',
        'd' => 'ďḋḍḏḑḓ',
        'e' => 'èéêëēĕėęěȅȇȩḕḗḙḛḝẹẻẽếềểễệ',
        'f' => 'ḟ',
        'g' => 'ĝğġģǧǵḡ',
        'h' => 'ĥȟḣḥḧḩḫẖ',
        'i' => 'ìíîïĩīĭįǐȉȋḭḯỉị',
        'j' => 'ĵǰ',
        'k' => 'ķǩḱḳḵ',
        'l' => 'ĺļľḷḹḻḽ',
        'm' => 'ḿṁṃ',
        'n' => 'ñńņňǹṅṇṉṋ',
        'o' => 'òóôõöōŏőơǒǫǭȍȏȫȭȯȱṍṏṑṓọỏốồổỗộớờởỡợ',
        'p' => 'ṕṗ',
        'r' => 'ŕŗřȑȓṙṛṝṟ',
        's' => 'śŝşšſșṡṣṥṧṩẛ',
        't' => 'ţťțṫṭṯṱẗ',
        'u' => 'ùúûüũūŭůűųưǔǖǘǚǜȕȗṳṵṷṹṻụủứừửữự',
        'v' => 'ṽṿ',
        'w' => 'ŵẁẃẅẇẉẘ',
        'x' => 'ẋẍ',
        'y' => 'ýÿŷȳẏẙỳỵỷỹ',
        'z' => 'źżžẑẓẕ',
        'α' => 'άἀἁἂἃἄἅἆἇὰάᾀᾁᾂᾃᾄᾅᾆᾇᾰᾱᾲᾳᾴᾶᾷ',
        'β' => 'ϐ',
        'ε' => 'έϵἐἑἒἓἔἕὲέ',
        'η' => 'ήἠἡἢἣἤἥἦἧὴήᾐᾑᾒᾓᾔᾕᾖᾗῂῃῄῆῇ',
        'θ' => 'ϑ',
        'ι' => 'ͺίΐϊἰἱἲἳἴἵἶἷὶίιῐῑῒΐῖῗ',
        'κ' => 'ϰ',
        'ο' => 'όὀὁὂὃὄὅὸό',
        'π' => 'ϖ',
        'ρ' => 'ϱῤῥ',
        'σ' => 'ςϲ',
        'υ' => 'ύϋΰϒϓϔὐὑὒὓὔὕὖὗὺύῠῡῢΰῦῧ',
        'φ' => 'ϕ',
        'ω' => 'ώὠὡὢὣὤὥὦὧὼώᾠᾡᾢᾣᾤᾥᾦᾧῲῳῴῶῷ',
        'г' => 'ґ',
        'е' => 'ѐё',
        'ж' => 'ӂ',
        'и' => 'ѝӣ',
        'у' => 'ӯ',
    ];

    private const NAME = '(?:`[^`]*`|[\\w$\\x80-\\xff]++)(?:\\s*\\.\\s*(?:`[^`]*`|[\\w$\\x80-\\xff]++))*+';

    /** A name, a call, a group or a literal in the numbered skeleton of the Rewriter. */
    private const OPERAND = '(?:(?:[A-Za-z_]\\w*\\s*)?(\\((?:[^()]++|(?-1))*+\\))|' . self::NAME . '|\\x00\\d+\\x00)';

    /** @var array<string, string>|null */
    private static ?array $map = null;

    /** A text in lower case and without accents. Anything else stays as it is. */
    public static function fold(mixed $value): mixed
    {
        if (!is_string($value)) {
            return $value;
        }
        if (preg_match('~[\x80-\xff]~', $value) !== 1) {
            return strtolower($value);
        }
        if (self::$map === null) {
            // The lower case of a capital I with a dot. Anywhere else the servers do not take a letter and an accent of its own for one.
            self::$map = ["i\u{307}" => 'i'];
            foreach (self::LETTERS as $letter => $others) {
                self::$map += array_fill_keys(mb_str_split($others), $letter);
            }
        }

        return strtr(mb_strtolower($value, 'UTF-8'), self::$map);
    }

    /**
     * @param string                $sql      The numbered skeleton: see the Rewriter.
     * @param list<string>          $literals Grows when a literal is added.
     * @param array<string, string> $names    What was before in the place of what a query selects.
     */
    public static function ignore(string $sql, array &$literals, Schema $schema, array &$names): string
    {
        $changed = [];
        if (stripos($sql, 'LIKE') !== false) {
            $sql = self::like($sql, $literals, $schema, $changed);
            $names = self::renamed($names, $changed);
        }
        $changed = [];
        if (stripos($sql, 'ORDER') !== false) {
            $sql = self::order($sql, $schema, $changed);
            $names = self::renamed($names, $changed);
        }

        return $sql;
    }

    /**
     * Adds what has changed. The changes of before may have one of these inside.
     *
     * @param array<string, string> $names
     * @param array<string, string> $changed
     *
     * @return array<string, string>
     */
    private static function renamed(array $names, array $changed): array
    {
        $before = $names;
        // The longest first: ORDER BY name is also the start of ORDER BY name, id.
        uasort($changed, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        foreach ($changed as $new => $old) {
            // Only whole names.
            $pattern = '~' . (preg_match('~^[\w$\x80-\xff]~', $old) === 1 ? '(?<![\w$\x80-\xff])' : '') . preg_quote($old, '~') . (preg_match('~[\w$\x80-\xff]$~D', $old) === 1 ? '(?![\w$\x80-\xff])' : '') . '~';
            $keys = array_map(static fn (int|string $key): string => (string) preg_replace_callback($pattern, static fn (): string => $new, (string) $key), array_keys($names));
            $names = array_combine($keys, $names);
        }

        return $names + array_map(static fn (string $old): string => strtr($old, $before), $changed);
    }

    /**
     * @param list<string>          $literals
     * @param array<string, string> $names
     */
    private static function like(string $sql, array &$literals, Schema $schema, array &$names): string
    {
        // After a word or a sign that ends an expression, so that it is all that is on the left.
        $pattern = '~(?:^|[(,=]|\b(?:WHERE|AND|OR|NOT|ON|WHEN|THEN|ELSE|SELECT|DISTINCT|HAVING|BY)\b|\|\||&&)\s*+\K(' . self::OPERAND . ')(\s+(?:NOT\s+)?LIKE\s+)(?!BINARY\b)(' . self::OPERAND . ')~i';

        preg_match_all($pattern, $sql, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        $result = '';
        $end = 0;
        foreach ($matches as [[$text, $at], [$left], , [$like], [$right]]) {
            $result .= substr($sql, $end, $at - $end);
            $end = $at + strlen($text);
            if (preg_match('~\G\s*\x00~', $sql, $rest, 0, $end) === 1) {
                // It is not all of the pattern: _utf8mb4'x', x'ff', or 'a' 'b'.
                $result .= $text;
                continue;
            }
            $compared = Rewriter::names($left . ' ' . $right);
            // The collation that the pattern names comes first.
            $isNamed = preg_match('~\G\s+COLLATE\s+(\w+)~i', $sql, $collation, 0, $end) === 1 && Collations::isFolded($collation[1]);
            // A name that the statement gives may be any of its columns.
            if (!$isNamed && ($schema->has('binary', self::hasAlias($compared, $sql) ? Rewriter::names($sql) : $compared) || self::isBytes($left, substr($sql, 0, $at), $sql, $schema) || self::isBytes($right, substr($sql, 0, $at), $sql, $schema))) {
                $result .= $text;
                continue;
            }
            if (preg_match('~^(?:(?:LOWER|UPPER|LCASE|UCASE)\s*\(\s*)?\x00(\d+)\x00\s*\)?$~Di', $right, $literal) === 1) {
                $folded = (string) self::fold($literals[(int) $literal[1]]);
                if (preg_match('~[a-z\x80-\xff]~', $folded) !== 1) {
                    // Without letters it is the same, and an index may find it.
                    $result .= $text;
                    continue;
                }
                $literals[] = $folded;
                $right = "\0" . array_key_last($literals) . "\0";
            } else {
                $right = self::folded($right, $sql, $schema);
            }
            // AND(name) LIKE 'x' has no space before what is now a call.
            $gap = $left[0] === '(' ? ' ' : '';
            $folded = $gap . self::folded($left, $sql, $schema) . $like . $right;
            if (self::isSelected(substr($sql, 0, $at))) {
                // An item of its own starts after the space.
                $names += [$folded => $text, ltrim($folded) => $text];
            }

            $result .= $folded;
        }

        return $result . substr($sql, $end);
    }

    /** Whether what comes next is part of what a query gives, also inside a call or a subquery. */
    private static function isSelected(string $before): bool
    {
        // A column may be called like a clause.
        $before = (string) preg_replace('~`[^`]*`|\.\s*\w+~', '', $before);
        do {
            $before = (string) preg_replace('~\([^()]*+\)~', '', $before, -1, $groups);
        } while ($groups > 0);
        foreach (explode('(', $before) as $level) {
            if (preg_match('~.*\b(SELECT|FROM|WHERE|ON|HAVING|BY|SET)\b~is', $level, $clause) === 1 && strcasecmp($clause[1], 'SELECT') === 0) {
                return true;
            }
        }

        return false;
    }

    private static function folded(string $operand, string $sql, Schema $schema): string
    {
        $names = Rewriter::names($operand);
        if ($schema->has('number', $names)) {
            if (self::isColumn($operand) && !$schema->has('text', array_slice($names, -1)) && !self::hasAlias($names, $sql)) {
                // A column with a number, which has no letters.
                return $operand;
            }
            if (PHP_VERSION_ID < 80400 && !self::givesText($operand)) {
                // There, a function gets a number in 32 bits.
                $operand = 'CAST(' . $operand . ' AS CHAR)';
            }
        }

        return 'mysql_fold(' . $operand . ')';
    }

    /** @param array<string, string> $names */
    private static function order(string $sql, Schema $schema, array &$names): string
    {
        if (preg_match('~\b(?:UNION|EXCEPT|INTERSECT|OVER)\b~i', $sql) === 1) {
            // There, only the columns of the result, or the ones of the call, can be used.
            return $sql;
        }

        $offset = 0;

        return preg_replace_callback(
            '~(\bORDER\s+BY\s+)((?:[^();FL]++|(?!\b(?:LIMIT|FOR|LOCK)\b)[FL]|(\((?:[^()]++|(?3))*+\)))++)~i',
            static function (array $m) use ($sql, $schema, &$names, &$offset): string {
                [$text, $start, $list] = $m;
                $at = (int) strpos($sql, $text, $offset);
                $offset = $at + strlen($text);
                $before = substr($sql, 0, $at);
                $query = self::query($before);
                $changed = $start . (preg_replace_callback(
                    '~\G(\s*+)((?:[^(),]++|(\((?:[^()]++|(?3))*+\)))++)(,|$)~',
                    static function (array $item) use ($sql, $schema, $query): string {
                        $value = (string) preg_replace('~(?:\s+COLLATE\s+\w+)?\s*(?:(?<=[\s)`])(?:ASC|DESC)\s*)?$~Di', '', $item[2], 1);
                        $end = substr($item[2], strlen($value));
                        if (preg_match('~^\s+COLLATE\s+(\w+)~i', $end, $collation) === 1 && !Collations::isFolded($collation[1])) {
                            // It has an order of its own.
                            return $item[0];
                        }
                        $sorted = self::sorted($value, $sql, $query, $schema);

                        // The collation that is written would count, and not the one that ignores the accents.
                        return $item[1] . $sorted . ($sorted === $value || !str_contains($sorted, 'mysql_fold') ? $end : preg_replace('~^\s+COLLATE\s+\w+~i', '', $end)) . $item[4];
                    },
                    $list,
                ) ?? $list);
                if ($changed !== $text && substr_count($before, '(') > substr_count($before, ')')) {
                    // Inside a call or a subquery, which may be a column without an alias.
                    $names[$changed] = $text;
                }

                return $changed;
            },
            $sql,
        ) ?? $sql;
    }

    /** @param array{items: list<array{string, string}>, from: string}|null $query */
    private static function sorted(string $value, string $sql, ?array $query, Schema $schema): string
    {
        $isName = preg_match('~^(?:`[^`]*`|[\w$\x80-\xff]++)$~D', $value) === 1;
        $named = array_filter($query['items'] ?? [], static fn (array $item): bool => $isName && $item[1] === strtolower(trim($value, '`')));
        if (count(array_unique(array_column($named, 0))) > 1) {
            // Two items with that name: it is for SQLite to choose.
            return $value;
        }
        $meant = $query === null || !$isName ? null : self::meant($value, $query['items']);
        if ($meant !== null) {
            // The names that the query gives do not count for what it reads.
            return self::isText($meant, $query['from'], $schema) ? 'mysql_fold(' . $meant . ')' : (count($named) > 1 && str_contains($meant, '.') && self::isColumn($meant) ? $meant : $value);
        }
        if (!self::isText($value, $sql, $schema)) {
            return $value;
        }

        // Which table has it, if there are several, is for SQLite to say. It does with a collation, and not inside a
        // call. The call is faster: a collation compares each row with many others.
        return $query !== null && $isName && preg_match('~\bJOIN\b|\(|,~i', (string) preg_replace('~\b(?:WHERE|GROUP|HAVING)\b.*~is', '', $query['from'])) === 1
            ? $value . ' COLLATE mysql_fold' : 'mysql_fold(' . $value . ')';
    }

    /**
     * The query that an ORDER BY belongs to.
     *
     * @return array{items: list<array{string, string}>, from: string}|null What it selects, each with its name in lower
     *         case, and the rest. Null for the ORDER BY of a call, an UPDATE or a DELETE.
     */
    private static function query(string $before): ?array
    {
        preg_match_all('~`[^`]*`|[(),]|\b(?:SELECT|FROM)\b~i', $before, $found, PREG_OFFSET_CAPTURE);
        $depth = 0;
        $from = strlen($before);
        $cuts = [];
        foreach (array_reverse($found[0]) as [$token, $at]) {
            $token = strtoupper($token);
            if ($token === ')') {
                ++$depth;
            } elseif ($token === '(') {
                if (--$depth < 0) {
                    return null;
                }
            } elseif ($depth === 0 && $token === 'FROM') {
                $from = $at;
                $cuts = [];
            } elseif ($depth === 0 && $token === ',') {
                $cuts[] = $at;
            } elseif ($depth === 0 && $token === 'SELECT') {
                $items = [];
                $start = $at + 6;
                foreach ([...array_reverse($cuts), $from] as $end) {
                    $items[] = self::item(substr($before, $start, $end - $start));
                    $start = $end + 1;
                }

                // At the end, a table would be taken for a name that the query gives.
                return ['items' => $items, 'from' => substr($before, $from) . ';'];
            }
        }

        return null;
    }

    /** @return array{string, string} What an item of a SELECT is, and its name in lower case. */
    private static function item(string $text): array
    {
        $text = trim((string) preg_replace('~^\s*(?:(?:ALL|DISTINCT|DISTINCTROW|HIGH_PRIORITY|STRAIGHT_JOIN|SQL_\w+)\s+)+~i', '', $text));
        // After an operator it is not a name, as in a AND b, nor is the end of a CASE or of an INTERVAL.
        if (preg_match('~^(.*?[\w$`)\x00\x80-\xff])\s+(AS\s+)?(`[^`]*`|[\w$\x80-\xff]+)$~Dis', $text, $match) === 1
            && preg_match('~(?:^|[^\w$\x80-\xff])(?:AND|OR|XOR|NOT|DIV|MOD|LIKE|REGEXP|RLIKE|IS|IN|BINARY|COLLATE|INTERVAL\s+\S+)$~Di', $match[1]) !== 1 && ($match[2] !== '' || strcasecmp($match[3], 'END') !== 0)) {
            return [$match[1], strtolower(trim($match[3], '`'))];
        }

        return [$text, self::isColumn($text) ? (string) array_slice(Rewriter::names($text), -1)[0] : ''];
    }

    /**
     * What a position or a name of an ORDER BY stands for in what is selected. SQLite only looks for it there when it is
     * alone, and not inside a call.
     *
     * @param list<array{string, string}> $items
     */
    private static function meant(string $value, array $items): ?string
    {
        if (ctype_digit($value)) {
            $before = array_column(array_slice($items, 0, (int) $value), 0);

            return array_filter($before, static fn (string $item): bool => str_ends_with($item, '*')) === [] ? $before[(int) $value - 1] ?? null : null;
        }

        return array_column($items, 0, 1)[strtolower(trim($value, '`'))] ?? null;
    }

    /** Whether something to sort by is a column with text, or a function that gives one, without a binary collation. */
    private static function isText(string $item, string $sql, Schema $schema): bool
    {
        if (preg_match('~^(?:MIN|MAX)\s*\(([^()]+)\)$~Di', $item, $inside) === 1) {
            return self::isText(trim($inside[1]), $sql, $schema);
        }
        if (self::givesText($item)) {
            return !$schema->has('binary', Rewriter::names($item));
        }
        $name = array_slice(Rewriter::names($item), -1);

        // SQLite does not see the names that the query gives inside a call, but the column.
        return self::isColumn($item) && !self::hasAlias($name, $sql)
            && $schema->has('text', $name) && !$schema->has('binary', $name) && !$schema->has('number', $name);
    }

    /**
     * Whether it is a column with bytes. It is not known when another table has a text with that name, or when the statement
     * gives the name to something else.
     */
    private static function isBytes(string $item, string $before, string $sql, Schema $schema): bool
    {
        if (!self::isColumn($item) || !self::hasBytes($item, $schema)) {
            return false;
        }
        // WHERE and ON do not see the names that their own SELECT gives.
        if (preg_match('~\bHAVING\b(?!.*\b(?:SELECT|WHERE)\b)~is', $before) !== 1 && preg_match('~\bWITH\b|(?:\bFROM|\bJOIN|,)\s*\(~i', $sql) !== 1) {
            return true;
        }
        $name = array_slice(Rewriter::names($item), -1);
        preg_match_all('~' . self::NAME . '|\S~', $sql, $tokens);
        $words = $tokens[0];
        foreach ($words as $i => $token) {
            if ($i === 0 || Rewriter::names($token) !== $name || preg_match('~^(?:[,)]|FROM|)$~Di', $words[$i + 1] ?? '') !== 1) {
                continue;
            }
            $isNamed = strcasecmp($words[$i - 1], 'AS') === 0;
            $value = $words[$i - ($isNamed ? 2 : 1)] ?? '';
            if ($value === ')') {
                // MAX(data) AS data has bytes too. What another function gives is a text.
                if (preg_match('~\b(?:MAX|MIN|ANY_VALUE|COALESCE|IFNULL|NULLIF|IF|GREATEST|LEAST)\s*(\((?:[^()]++|(?1))*+\))(?:\s*AS)?$~Di', implode(' ', array_slice($words, 0, $i)), $call) !== 1
                    || array_filter(Rewriter::names($call[1]), static fn (string $inner): bool => self::hasBytes($inner, $schema)) === []) {
                    return false;
                }
            } elseif (($isNamed || (preg_match('~^[\w`\0]~', $value) === 1 && !Expressions::isWord($value))) && !self::hasBytes($value, $schema)) {
                return false;
            }
        }

        return true;
    }

    private static function hasBytes(string $column, Schema $schema): bool
    {
        $name = array_slice(Rewriter::names($column), -1);

        return $schema->has('bytes', $name) && !$schema->has('text', $name);
    }

    private static function isColumn(string $text): bool
    {
        return preg_match('~^' . self::NAME . '$~D', $text) === 1;
    }

    /** Whether it is a call to a function that gives a text, and nothing else. */
    private static function givesText(string $item): bool
    {
        return preg_match('~^(?:GROUP_CONCAT|CONCAT|CONCAT_WS|TRIM|LOWER|UPPER|LCASE|UCASE)\s*(\((?:[^()]++|(?1))*+\))$~Di', $item) === 1;
    }

    /**
     * Whether the statement gives one of these names to something.
     *
     * @param list<string> $names In lower case.
     */
    private static function hasAlias(array $names, string $sql): bool
    {
        // After AS, or right after a value: not after a word that comes before a column.
        preg_match_all('~(?:\bAS\s+|(?<!\bSELECT|\bDISTINCT|\bBY|\bWHERE|\bAND|\bOR|\bON|\bNOT|\bFROM|\bJOIN)(?<=[\w`)])\s+)(' . self::NAME . ')(?=\s*(?:,|\)|$|\bFROM\b))~i', $sql, $given);

        return array_intersect($names, Rewriter::names(implode(' ', $given[1]))) !== [];
    }
}
