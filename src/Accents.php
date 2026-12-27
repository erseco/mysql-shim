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
        'σ' => 'σϲ',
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
        if (stripos($sql, 'LIKE') !== false) {
            $sql = self::like($sql, $literals, $schema, $names);
        }

        return stripos($sql, 'ORDER') !== false ? self::order($sql, $schema) : $sql;
    }

    /**
     * @param list<string>          $literals
     * @param array<string, string> $names
     */
    private static function like(string $sql, array &$literals, Schema $schema, array &$names): string
    {
        // After a word or a sign that ends an expression, so that it is all that is on the left.
        $pattern = '~(?:^|[(,=]|\b(?:WHERE|AND|OR|NOT|ON|WHEN|THEN|ELSE|SELECT|DISTINCT|HAVING)\b|\|\||&&)\s*+\K(' . self::OPERAND . ')(\s+(?:NOT\s+)?LIKE\s+)(?!BINARY\b)(' . self::OPERAND . ')~i';
        $from = preg_match('~\bFROM\b~i', $sql, $match, PREG_OFFSET_CAPTURE) === 1 ? $match[0][1] : strlen($sql);

        return (string) preg_replace_callback($pattern, static function (array $m) use (&$literals, $schema, &$names, $sql, $from): string {
            [$text, $left, $like, $right] = [$m[0][0], $m[1][0], $m[3][0], $m[4][0]];
            $compared = Rewriter::names($left . ' ' . $right);
            // A name that the statement gives may be any of its columns.
            if ($schema->has('binary', self::hasAlias($compared, $sql) ? Rewriter::names($sql) : $compared)) {
                return $text;
            }
            if (preg_match('~^(?:(?:LOWER|UPPER|LCASE|UCASE)\s*\(\s*)?\x00(\d+)\x00\s*\)?$~Di', $right, $literal) === 1) {
                $folded = self::fold($literals[(int) $literal[1]]);
                if (preg_match('~[a-z\x80-\xff]~', $folded) !== 1) {
                    // Without letters it is the same, and an index may find it.
                    return $text;
                }
                $literals[] = $folded;
                $right = "\0" . array_key_last($literals) . "\0";
            } else {
                $right = 'mysql_fold(' . $right . ')';
            }
            $folded = 'mysql_fold(' . $left . ')' . $like . $right;
            if ($m[0][1] < $from) {
                $names[$folded] = $text;
            }

            return $folded;
        }, $sql, flags: PREG_OFFSET_CAPTURE);
    }

    private static function order(string $sql, Schema $schema): string
    {
        if (preg_match('~\b(?:UNION|EXCEPT|INTERSECT|OVER)\b~i', $sql) === 1) {
            // There, only the columns of the result, or the ones of the call, can be used.
            return $sql;
        }

        return (string) preg_replace_callback(
            '~\bORDER\s+BY\s+\K(?:(?!\b(?:LIMIT|FOR|LOCK)\b)[^();]|(\((?:[^()]++|(?1))*+\)))++~i',
            static fn (array $list): string => (string) preg_replace_callback(
                '~\G(\s*+)((?:[^(),]|(\((?:[^()]++|(?3))*+\)))+?)((?:\s+(?:ASC|DESC))?\s*(?:,|$))~i',
                static fn (array $m): string => $m[1] . (self::isText($m[2], $sql, $schema) ? 'mysql_fold(' . $m[2] . ')' : $m[2]) . $m[4],
                $list[0],
            ),
            $sql,
        );
    }

    /** Whether something to sort by is a column with text, or a function that gives one, without a binary collation. */
    private static function isText(string $item, string $sql, Schema $schema): bool
    {
        if (preg_match('~^(?:GROUP_CONCAT|CONCAT|CONCAT_WS|TRIM|LOWER|UPPER|LCASE|UCASE)\s*\(~i', $item) === 1) {
            return !$schema->has('binary', Rewriter::names($item));
        }
        $name = array_slice(Rewriter::names($item), -1);

        // SQLite does not see the names that the query gives inside a call, but the column.
        return preg_match('~^' . self::NAME . '$~D', $item) === 1 && !self::hasAlias($name, $sql)
            && $schema->has('text', $name) && !$schema->has('binary', $name) && !$schema->has('number', $name);
    }

    /**
     * Whether the statement gives one of these names to something.
     *
     * @param list<string> $names In lower case.
     */
    private static function hasAlias(array $names, string $sql): bool
    {
        // After AS, or right after a value: not after a word that comes before a column.
        preg_match_all('~(?:\bAS\s+|(?<!\bSELECT|\bDISTINCT|\bBY|\bWHERE|\bAND|\bOR|\bON|\bNOT)(?<=[\w`)])\s+)(' . self::NAME . ')(?=\s*(?:,|\)|$|\bFROM\b))~i', $sql, $given);

        return array_intersect($names, Rewriter::names(implode(' ', $given[1]))) !== [];
    }
}
