<?php

declare(strict_types=1);

namespace MysqlSqliteBridge;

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

    /** A bare collation, a quoted identifier or a string literal in the numbered statement. */
    private const COLLATION = '(`\w+`|\w+|\x00\d+\x00)';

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

        $lower = mb_strtolower($value, 'UTF-8');
        // For short labels, looking up just the non-ASCII letters costs less than reading the whole map.
        if (strlen($lower) <= 32) {
            return preg_replace_callback('~i\x{307}|[^\x00-\x7f]~u', static fn (array $m): string => self::$map[$m[0]] ?? $m[0], $lower) ?? $lower;
        }

        return strtr($lower, self::$map);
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
        $pattern = '~(?:^|[(,=]|\b(?:WHERE|AND|OR|NOT|ON|WHEN|THEN|ELSE|SELECT|DISTINCT|HAVING|BY)\b|\|\||&&)\s*+\K(' . self::OPERAND . ')(\s+(?:COLLATE\s+' . self::COLLATION . '\s+)?(?:NOT\s+)?LIKE\s+)(?!BINARY\b)(' . self::OPERAND . ')~i';

        preg_match_all($pattern, $sql, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        // A name may be what another query gives, when it is read from one. WHERE and ON do not see the names of their own SELECT.
        $isCertain = preg_match('~\b(?:FROM|JOIN|LATERAL)\s*\(|,\s*\(\s*SELECT\b|\b(?:WITH|HAVING)\b~i', $sql) !== 1;
        $result = '';
        $end = 0;
        foreach ($matches as [[$text, $at], [$left], , [$like], [$before], [$right]]) {
            $result .= substr($sql, $end, $at - $end);
            $end = $at + strlen($text);
            $compared = Rewriter::names($left . ' ' . $right);
            // The collation that the pattern names comes first.
            $name = preg_match('~\G\s+COLLATE\s+' . self::COLLATION . '~i', $sql, $collation, 0, $end) === 1 ? $collation[1] : $before;
            $name = str_starts_with($name, "\0") ? $literals[(int) substr($name, 1)] : trim($name, '`');
            if ($name === '' && str_starts_with($left, "\0") && str_starts_with($right, "\0")) {
                $name = $schema->connectionCollation ?? '';
                if (Collations::caseSensitive($name)) {
                    $binary = $left . $like . 'BINARY ' . $right;
                    $names[$binary] = $text;
                    $result .= $binary;
                    continue;
                }
            }
            $keep = $name !== '' && Collations::mindsAccents($name);
            $isLiteral = preg_match('~^(?:(?:LOWER|UPPER|LCASE|UCASE)\s*\(\s*)?\x00(\d+)\x00\s*\)?$~Di', $right, $literal) === 1;
            $id = Collations::orderId($name);
            if ($name === '' && $isCertain && $isLiteral
                && preg_match_all('~\bFROM\b~i', $sql, $tables, PREG_OFFSET_CAPTURE) === 1) {
                $id = self::columnOrder($left, substr($sql, $tables[0][0][1]) . ';', $schema);
            }
            if ($id === null) {
                // A name that the statement gives may be any of its columns.
                $skip = $name !== '' ? !$keep && !Collations::isFolded($name)
                    : $schema->has('binary', self::hasAlias($compared, $sql) ? Rewriter::names($sql) : $compared)
                        || ($isCertain && (self::isBytes($left, $schema) || self::isBytes($right, $schema)));
                if ($skip) {
                    $result .= $text;
                    continue;
                }
            }
            if ($keep) {
                // SQLite LIKE ignores the case of ASCII only.
                $right = 'LOWER(' . $right . ')';
            } elseif ($isLiteral) {
                $patternText = $literals[(int) $literal[1]];
                $folded = (string) ($id === null ? self::fold($patternText) : Collations::patternKey($patternText, $id));
                if (preg_match('~[a-z\x80-\xff]~', $folded) !== 1) {
                    // Without letters it is the same, and an index may find it.
                    $result .= $text;
                    continue;
                }
                $literals[] = $folded;
                $right = "\0" . array_key_last($literals) . "\0";
            } else {
                $right = self::folded($right, $sql, $schema, $id);
            }
            // AND(name) LIKE 'x' has no space before what is now a call.
            $gap = $left[0] === '(' ? ' ' : '';
            $folded = $gap . ($keep ? 'LOWER(' . $left . ')' : self::folded($left, $sql, $schema, $id)) . $like . $right;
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

    private static function folded(string $operand, string $sql, Schema $schema, ?int $id): string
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

        return $id === null ? 'mysql_fold(' . $operand . ')' : "mysql_pattern($operand, $id)";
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
                    static function (array $item) use ($schema, $query): string {
                        $value = (string) preg_replace('~(?:\s+COLLATE\s+\w+)?\s*(?:(?<=[\s)`])(?:ASC|DESC)\s*)?$~Di', '', $item[2], 1);
                        $end = substr($item[2], strlen($value));
                        if (preg_match('~^\s+COLLATE\s+(\w+)~i', $end, $collation) === 1 && !Collations::isFolded($collation[1])) {
                            // It has an order of its own.
                            return $item[0];
                        }
                        $sorted = self::sorted($value, $query, $schema, $collation[1] ?? null);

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
    private static function sorted(string $value, ?array $query, Schema $schema, ?string $collation): string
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
            return self::isText($meant, $query['from'], $schema) ? self::sortColumn($meant, $query['from'], $schema, $collation)
                : (count($named) > 1 && str_contains($meant, '.') && self::isColumn($meant) ? $meant : $value);
        }
        // Only a derived table can supply another alias. A GROUP_CONCAT cannot see the name of its result.
        if (!self::isText($value, $query['from'] ?? '', $schema)) {
            return $value;
        }

        // Which table has it, if there are several, is for SQLite to say. It does with a collation, and not inside a
        // call. The call is faster: a collation compares each row with many others.
        return $query !== null && $isName && preg_match('~\bJOIN\b|\(|,~i', (string) preg_replace('~\b(?:WHERE|GROUP|HAVING)\b.*~is', '', $query['from'])) === 1
            ? $value . ' COLLATE mysql_fold' : self::sortColumn($value, $query['from'] ?? '', $schema, $collation);
    }

    private static function sortColumn(string $value, string $from, Schema $schema, ?string $collation): string
    {
        $id = $collation === null ? self::columnOrder($value, $from, $schema) : Collations::orderId($collation);

        return 'mysql_fold(' . $value . ($id === null ? '' : ', ' . $id) . ')';
    }

    private static function columnOrder(string $value, string $from, Schema $schema): ?int
    {
        if (self::isColumn($value)
            && preg_match('~^FROM\s+(`[^`]+`|\w+)(?:\s+(?:AS\s+)?(?:`[^`]+`|\w+))?\s*(?=;|(?:WHERE|GROUP|HAVING|ORDER|LIMIT)\b)~i', $from, $table) === 1) {
            $column = array_slice(Rewriter::names($value), -1)[0];
            return Collations::orderId($schema->columns(trim($table[1], '`'))[$column]['collation'] ?? null);
        }

        return null;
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

    /** Whether it is a column with bytes. When another table has a text with that name, it is not known. */
    private static function isBytes(string $item, Schema $schema): bool
    {
        $name = array_slice(Rewriter::names($item), -1);

        return self::isColumn($item) && $schema->has('bytes', $name) && !$schema->has('text', $name);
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
