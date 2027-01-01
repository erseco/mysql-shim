<?php

declare(strict_types=1);

namespace MysqlSqliteBridge;

/**
 * MATCH (columns) AGAINST (words), as InnoDB answers it with its default settings.
 *
 * InnoDB keeps an index of the words of each row. Here the rows are read once per pass of each search of a
 * statement, and the search runs on what they have as InnoDB runs it on its index: the same grammar, the same three
 * passes over the terms with "+" and "-", and the same sum for the relevance, in single precision.
 *
 * @phpstan-type Search array{nodes: list<array<string, mixed>>, root: list<int>, patterns: list<array{string, string, bool, string}>, marks: bool, exact: bool, near?: array<int, array{array<string|int, int>, int}>, expanded?: array<string|int, true>}
 */
final class FullText
{
    /** What the words of a full-text index are made of. */
    private const WORD = '[\p{L}\p{M}\p{N}_]';

    /** What is between two words of a phrase. A NUL is between two columns. */
    private const GAP = '[^\p{L}\p{M}\p{N}_\0]+';

    /** The marks that the collations ignore: accents, and the points of Hebrew and Arabic. In Hindi or Thai they are vowels. */
    private const IGNORED_MARKS = '~[\x{300}-\x{36F}\x{591}-\x{5C7}\x{610}-\x{61A}\x{64B}-\x{65F}\x{670}\x{6D6}-\x{6DC}\x{6DF}-\x{6E8}\x{6EA}-\x{6ED}]+~u';

    /** INNODB_FT_DEFAULT_STOPWORD, without the ones that are too short for the index anyway. "thé" is not one of them. */
    private const STOP_WORDS = ['about', 'are', 'com', 'for', 'from', 'how', 'that', 'the', 'this', 'was', 'what', 'when', 'where', 'who', 'will', 'with', 'und', 'www'];
    private const STOPS = 'about|are|com|for|from|how|that|the|this|was|what|when|where|who|will|with|und|www';
    private const STOP_WORD = '~(?<!' . self::WORD . ')(?:' . self::STOPS . ')(?!' . self::WORD . ')~ui';

    /** Goes before each stop word of a text: without its accent "thé" would look like one. */
    private const STOP_MARK = "\x01";
    private const NOT_STOP = '(?<!\x01)';

    /** In a text without case or accents, the stop words and the words that only look like them. */
    private const STOP_FOLDED = '~(?<!' . self::WORD . ')\x01?(' . self::STOPS . ')(?!' . self::WORD . ')~u';

    /** What a word of a boolean search may have, and of one in natural language: there only "*" is an operator. */
    private const IN_BOOLEAN = '[^" \n*()+\-<>\~@%]';
    private const IN_NATURAL = '[^" \n%]';

    /**
     * The tokens of the two lexers of InnoDB. Each takes the longest text that a rule matches, so a tab is part of the
     * word that follows it, and digits are a number only when no letter comes after them.
     */
    private const BOOLEAN = '~(?<numb>[0-9]++(?!' . self::IN_BOOLEAN . '))'
        . '|(?<term>(?:\t++(?=[^\t" \n*()+\-<>\~@%]))?[^\t" \n*()+\-<>\~@%]' . self::IN_BOOLEAN . '*+)'
        . '|(?<oper>[*()+\-<>\~@])|(?<text>"[^"\n]*+")|.~su';
    private const NATURAL = '~(?<oper>\*(?!' . self::IN_NATURAL . '))'
        . '|(?<term>(?:\t++(?=[^\t" \n%]))?[^\t" \n%]' . self::IN_NATURAL . '*+)'
        . '|(?<text>"[^"\n]*+")|.~su';

    /** FTS_MAX_NESTED_EXP of InnoDB, which counts every group of a search and not how deep they are. */
    private const GROUPS = 32;
    /** A relevance of zero, as put() packs it. */
    private const NONE = "\0\0\0\0\0\0\0\0";
    /** MAX_PROXIMITY_ITEM of InnoDB: the words of a phrase that the index has. */
    private const PHRASE = 128;

    /** @var array<string, Search> The last searches, parsed: a statement has few of them. */
    private static array $parsed = [];

    /** @var \WeakMap<\PDO, array<string, array<string, mixed>>>|null What each MATCH found, by the number that the rewriter gave it, until its statement or its cursor ends. */
    private static ?\WeakMap $found = null;

    /** @var array<int, int> The rows that the search has so far, and what the operators add to their relevance: -1, 0 or 1. */
    private array $rank = [];
    /** @var array<int, int> The words that count for each of them: the number of a set, which the rows with the same words share. */
    private array $words = [];
    /** @var array<int, int>|null The same two for the rows that pass a term with "+", while it runs. */
    private ?array $passRank = null;
    /** @var array<int, int> */
    private array $passWords = [];
    /** @var list<array{int, string}> Each set of words is another one and a word more. The first one is empty. */
    private array $sets = [[0, '']];
    /** @var array<string, array<int, int>> The set that a word and a set make. */
    private array $next = [];
    /** Whether a term with "+" has run: the next one only keeps rows. */
    private bool $multi = false;
    /** @var array<string, int> The rows with each word. A word that is looked for twice counts twice, as in InnoDB. */
    private array $count = [];
    /** @var array<string, array<int, true>> The patterns that looked for each word, the first one first: they have the times it is in each row. */
    private array $from = [];
    /** @var array<string, true> The words in the order they first counted for a row: the sum follows it. */
    private array $order = [];
    /** @var array<int, string> Operators that a pass has changed, and the one before a list, by node. */
    private array $oper = [];
    /** @var array<int, true> */
    private array $visited = [];

    /**
     * @param list<array<string, mixed>>                $nodes
     * @param array<int, array<int, int|array{int, int}>> $rows What each pattern finds in each row.
     */
    private function __construct(private readonly array $nodes, private readonly array $rows) {}

    /**
     * A statement that writes is about to run: its searches rank the rows as they are now.
     *
     * @param array<string, array{string, string, string}|null> $searches The mode, the SELECT of the rows and the words of each one: see Searches. Null for one that writes nothing.
     */
    public static function read(\PDO $pdo, array $searches): void
    {
        foreach (array_diff_key(array_filter($searches), self::$found[$pdo] ?? []) as $site => [$mode, $corpus, $query]) {
            self::find($pdo, $site, $corpus, $query, $mode);
        }
    }

    /**
     * Some searches end.
     *
     * @param array<string, mixed> $searches By their number.
     */
    public static function forget(\PDO $pdo, array $searches): void
    {
        if (isset(self::$found[$pdo])) {
            self::$found[$pdo] = array_diff_key(self::$found[$pdo], $searches);
        }
    }

    /**
     * The relevance of a row for a search. The rewriter gives the words, the mode, the number of the MATCH and what tells
     * its statement from any other one, and the SELECT that reads the columns of every row of the table: the relevance of
     * one depends on all of them.
     */
    public static function match(\PDO $pdo, ?string $query, string $mode, string $site, ?string $corpus, mixed ...$columns): float
    {
        if ($corpus === null) {
            // The rewriter found a name that is not there, or that two tables have, and the database did not mind.
            throw new QueryException("Can't find FULLTEXT index matching the column list", 'HY000', 1191);
        }
        if ($query === null) {
            return 0.0;
        }
        $found = self::$found[$pdo][$site] ?? self::find($pdo, $site, $corpus, $query, $mode);
        $text = implode("\0", $columns);
        $hash = hash('xxh128', $text, true);
        $ranks = $found['ranks'][ord($hash[0]) << 4 | ord($hash[1]) >> 4] ?? '';
        for ($at = strpos($ranks, $hash); $at !== false && $at % 24 !== 0; $at = strpos($ranks, $hash, $at + 1)) {
            // These bytes are the end of a row and the start of the next one.
        }

        if ($at === false) {
            return self::rankOf($found, $text);
        }

        // Most rows of a table have none of the words: their number is not unpacked.
        return substr_compare($ranks, self::NONE, $at + 16, 8) === 0 ? 0.0 : unpack('e', $ranks, $at + 16)[1];
    }

    /**
     * Runs a search, and keeps what it finds until forget().
     *
     * @return array<string, mixed>
     */
    private static function find(\PDO $pdo, string $site, string $corpus, string $query, string $mode): array
    {
        $parsed = self::parse($query, $mode);
        if (str_starts_with($mode, 'EXPAND')) {
            $parsed = self::expand($pdo->query($corpus, \PDO::FETCH_NUM), $parsed);
        }
        $found = self::search($pdo->query($corpus, \PDO::FETCH_NUM), $parsed);
        self::$found ??= new \WeakMap();
        self::$found[$pdo] = [$site => $found] + (self::$found[$pdo] ?? []);

        return $found;
    }

    /**
     * InnoDB adds the indexed words of matching documents once. Keep them out of the parsed-query cache.
     *
     * @param iterable<list<mixed>> $table
     * @param Search $parsed
     *
     * @return Search
     */
    private static function expand(iterable $table, array $parsed): array
    {
        $words = [];
        foreach ($table as $row) {
            $text = implode("\0", $row);
            if (!isset(self::inRow($parsed, $text)->rank[0])) {
                continue;
            }
            preg_match_all('~' . self::WORD . '+~u', mb_scrub($text, 'UTF-8'), $tokens);
            foreach ($tokens[0] as $word) {
                if (self::isIndexed($word)) {
                    $words[self::fold($word, $parsed['exact'])] = true;
                }
            }
        }
        foreach ($parsed['patterns'] as [, , , $needle]) {
            unset($words[$needle]);
        }
        if ($words !== []) {
            $parsed['expanded'] = $words;
            $parsed['marks'] = $parsed['marks'] || array_intersect_key($words, array_flip(self::STOP_WORDS)) !== [];
        }

        return $parsed;
    }

    /**
     * Keeps the relevance of a row in 24 bytes: the hash of its text and the number, next to the rows whose hash starts
     * with the same 12 bits. An array with a key for each row took four times as much.
     * ponytail: 4,096 strings, which a table of many millions of rows makes long; more of them then.
     *
     * @param array<int, string> $ranks
     */
    private static function put(array &$ranks, string $hash, float $rank): void
    {
        $start = ord($hash[0]) << 4 | ord($hash[1]) >> 4;
        $ranks[$start] ??= '';
        $ranks[$start] .= $hash . pack('e', $rank);
    }

    /**
     * Reads the rows once and ranks them all.
     *
     * @param iterable<list<mixed>> $table
     * @param Search $parsed
     *
     * @return array<string, mixed>
     */
    private static function search(iterable $table, array $parsed): array
    {
        $rows = $ranks = $added = [];
        // The hashes of the rows that have a word of the search, one after another: only they have a number in it.
        $hashes = '';
        $total = 0;
        foreach ($table as $row) {
            $text = implode("\0", $row);
            if (!self::patterns($parsed, $text, strlen($hashes) >> 4, $rows, $added)) {
                // What put() does, without a call for each row of the table.
                $hash = hash('xxh128', $text, true);
                $start = ord($hash[0]) << 4 | ord($hash[1]) >> 4;
                if (isset($ranks[$start])) {
                    $ranks[$start] .= $hash . self::NONE;
                } else {
                    $ranks[$start] = $hash . self::NONE;
                }
            } else {
                $hashes .= hash('xxh128', $text, true);
            }
            ++$total;
        }
        $run = new self($parsed['nodes'], $rows);
        $ignored = false;
        $run->visit('', $parsed['root'], $ignored);
        foreach ($added as $word => $hits) {
            $run->count[$word] = strlen($hits) >> 3;
        }
        // The inverse document frequency. Zero would hide a word that every row has.
        $weights = array_map(static fn (int $count): float => $count === 0 ? 0.0 : log10($count === $total ? 1.0001 : $total / $count), $run->count);
        $scores = $run->expandedScores($added, $run->order, $weights);
        for ($row = strlen($hashes) >> 4; $row-- > 0;) {
            self::put($ranks, substr($hashes, $row << 4, 16), $scores[$row] ?? $run->relevance($row, $run->order, $weights));
        }

        return ['ranks' => $ranks, 'parsed' => $parsed, 'order' => $run->order, 'weights' => $weights];
    }

    /**
     * A row that was not in the table when it was read: a statement may change it, or give other values than the stored.
     *
     * @param array<string, mixed> $found
     */
    private static function rankOf(array $found, string $text): float
    {
        $added = [];
        $run = self::inRow($found['parsed'], $text, $added);
        $scores = $run->expandedScores($added, $found['order'], $found['weights']);

        return $scores[0] ?? $run->relevance(0, $found['order'], $found['weights']);
    }

    /**
     * @param Search             $parsed
     * @param array<string|int, string> $added
     */
    private static function inRow(array $parsed, string $text, array &$added = []): self
    {
        $rows = [];
        self::patterns($parsed, $text, 0, $rows, $added);
        $run = new self($parsed['nodes'], $rows);
        $ignored = false;
        $run->visit('', $parsed['root'], $ignored);

        return $run;
    }

    /**
     * Added words have no operators. Apply their weights in order without building sets of words for every row.
     *
     * @param array<string|int, string> $added
     * @param array<string, true>    $order
     * @param array<string, float>   $weights
     *
     * @return array<int, float>
     */
    private function expandedScores(array $added, array $order, array $weights): array
    {
        $scores = [];
        ksort($added, SORT_STRING);
        foreach ($added as $word => $packed) {
            $weight = $weights[$word] ?? 0.0;
            $hits = unpack('V*', $packed);
            for ($i = 1; $i < count($hits); $i += 2) {
                $row = $hits[$i];
                $rank = $scores[$row] ?? $this->relevance($row, $order, $weights);
                $scores[$row] = self::single($rank + self::single($hits[$i + 1] * $weight * $weight));
            }
        }

        return $scores;
    }

    /**
     * The rank of InnoDB: for each word, the times it is in the row by the square of its weight, added as a float.
     *
     * @param array<string, true>  $order
     * @param array<string, float> $weights
     */
    private function relevance(int $row, array $order, array $weights): float
    {
        if (!isset($this->rank[$row])) {
            return 0.0;
        }
        $rank = (float) $this->rank[$row];
        foreach (array_intersect_key($order, $this->wordsOf($this->words[$row])) as $word => $_) {
            $rank = self::single($rank + self::single($this->times($word, $row) * $weights[$word] * $weights[$word]));
        }

        return $rank;
    }

    /** The times a word is in a row, as the first pattern that found it there counted them. */
    private function times(int|string $word, int $row): int
    {
        $times = null;
        foreach ($this->from[$word] as $pattern => $_) {
            $times ??= $this->rows[$pattern][$row] ?? null;
        }

        return is_array($times) ? $times[0] : (int) $times;
    }

    /** A number as a C float holds it. */
    private static function single(float $number): float
    {
        return unpack('g', pack('g', $number))[1];
    }

    /**
     * What each pattern of a search finds in a row: how many times, and for the start of a word, how many times the first
     * of the words with it in alphabetical order, and how many of them there are.
     *
     * @param Search $parsed
     * @param array<int, array<int, int|array{int, int}>> $rows
     * @param array<string|int, string> $added
     */
    private static function patterns(array $parsed, string $text, int $row, array &$rows, array &$added): bool
    {
        // Most texts have only ASCII. Their patterns need not know UTF-8, and then PHP does not check that the text is.
        $isAscii = preg_match('~[\x80-\xff]~', $text) !== 1;
        if ($parsed['marks'] || $parsed['exact']) {
            // The pattern needs UTF-8, which a text cut in the middle of a letter is not.
            $text = mb_scrub($text, 'UTF-8');
        }
        if ($parsed['marks']) {
            $text = (string) preg_replace(self::STOP_WORD, self::STOP_MARK . '$0', $text);
        }
        // Without accents, the case is all that the index ignores.
        $text = $isAscii && !$parsed['exact'] ? strtolower($text) : self::fold($text, $parsed['exact']);
        if ($parsed['marks'] && !$parsed['exact']) {
            // InnoDB keeps "the" and "thé" of a row as one word, spelled like the first: all of them are stop words, or none.
            $first = [];
            $text = (string) preg_replace_callback(self::STOP_FOLDED, static function (array $match) use (&$first): string {
                $first[$match[1]] ??= $match[0] !== $match[1];

                return ($first[$match[1]] ? self::STOP_MARK : '') . $match[1];
            }, $text);
        }
        $found = [];
        foreach ($parsed['patterns'] as $n => [$pattern, $plain, $isStart, $needle]) {
            if (!str_contains($text, $needle)) {
                // Looking for the word as it is costs less than the pattern, and few rows have it.
                continue;
            }
            $times = (int) preg_match_all($isAscii ? $plain : $pattern, $text, $match);
            if ($isStart) {
                // InnoDB counts one of the words that start like this: the first that its index gives.
                $words = array_filter(array_count_values($match[0]), static fn (int|string $word): bool => self::hasLength((string) $word), ARRAY_FILTER_USE_KEY);
                ksort($words, SORT_STRING);
                $times = $words === [] ? 0 : [reset($words), count($words)];
            }
            if ($times !== 0) {
                $found[$n] = $times;
            }
        }
        $more = false;
        if (isset($parsed['expanded'])) {
            // Expansion can match every word. Keep just eight bytes per hit for the row and frequency.
            preg_match_all('~' . ($parsed['marks'] ? '\x01?' : '') . self::WORD . '+~u', $text, $tokens);
            foreach (array_count_values($tokens[0]) as $word => $times) {
                if (isset($parsed['expanded'][$word])) {
                    $added[$word] ??= '';
                    $added[$word] .= pack('V2', $row, $times);
                    $more = true;
                }
            }
        }
        foreach ($parsed['near'] ?? [] as $n => [$wanted, $distance]) {
            if (array_diff($wanted, array_keys($found)) !== []) {
                continue;
            }
            // Count every word, including stop words and words in the next column. Only the last position of each wanted word matters.
            if (!isset($wordsInRow)) {
                preg_match_all('~' . self::WORD . '+~u', $text, $wordsInRow);
            }
            $last = [];
            foreach ($wordsInRow[0] as $at => $word) {
                if (isset($wanted[$word])) {
                    $last[$word] = $at;
                    if (count($last) === count($wanted) && $at - min($last) < $distance) {
                        $found[$n] = 1;
                        break;
                    }
                }
            }
        }

        foreach ($found as $pattern => $times) {
            $rows[$pattern][$row] = $times;
        }

        return $more || $found !== [];
    }

    /**
     * A search as InnoDB parses it, or the error that it gives.
     *
     * @param string $mode BOOLEAN, NATURAL or EXPAND, and then EXACT for an index that tells "a" from "A".
     *
     * @return Search
     */
    public static function parse(string $query, string $mode): array
    {
        $key = $mode . "\0" . $query;
        if (isset(self::$parsed[$key])) {
            return self::$parsed[$key];
        }
        preg_match_all(str_starts_with($mode, 'BOOLEAN') ? self::BOOLEAN : self::NATURAL, mb_scrub($query, 'UTF-8'), $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        $tokens = [];
        foreach ($matches as $match) {
            foreach (['numb', 'term', 'oper', 'text'] as $type) {
                if (isset($match[$type])) {
                    $tokens[] = [$type, $match[$type]];
                }
            }
        }
        $parsed = ['nodes' => [], 'root' => [], 'patterns' => [], 'marks' => false, 'exact' => str_ends_with($mode, 'EXACT')];
        $i = $groups = 0;
        $parsed['root'] = self::items($tokens, $i, $groups, $parsed);
        if (isset($tokens[$i])) {
            throw self::unexpected($tokens[$i], ', expecting $end');
        }
        if ($groups > self::GROUPS) {
            throw new QueryException('Too many nested sub-expressions in a full-text search', 'HY000', 209);
        }
        foreach ($parsed['patterns'] as $pattern => $is) {
            if (@preg_match($pattern, '') === false) {
                // A phrase with thousands of stop words between its words: PCRE cannot hold its pattern, and would only warn.
                throw new QueryException("This version of MySQL on SQLite doesn't yet support 'a phrase of MATCH with so many words'", '42000', 1235);
            }
        }
        $parsed['marks'] = str_contains(implode(array_keys($parsed['patterns'])), self::NOT_STOP);
        // Each pattern, the same one for a text of ASCII, whether it is the start of a word, and a text that a row with it has.
        $parsed['patterns'] = array_map(static fn (string $pattern, array $is): array => [$pattern, substr($pattern, 0, (int) strrpos($pattern, '~') + 1), ...$is], array_keys($parsed['patterns']), $parsed['patterns']);
        // A statement has few of them, and a long process may see many.
        self::$parsed = [$key => $parsed] + array_slice(self::$parsed, 0, 9, true);

        return $parsed;
    }

    /**
     * The terms of a list, up to its end or the parenthesis that closes it.
     *
     * @param list<array{string, string}> $tokens
     * @param array<string, mixed>        $parsed The nodes and the patterns grow.
     *
     * @return list<int> The nodes of the list.
     */
    private static function items(array $tokens, int &$i, int &$groups, array &$parsed): array
    {
        $items = [];
        // Neither ")" nor "@" begins a term: the list ends there, and whoever asked for it tells whether it may.
        while (isset($tokens[$i]) && $tokens[$i] !== ['oper', ')'] && $tokens[$i] !== ['oper', '@']) {
            $prefix = $tokens[$i][0] === 'oper' && str_contains('+-~<>', $tokens[$i][1]) ? $tokens[$i++][1] : null;
            $node = null;
            if (($tokens[$i] ?? null) === ['oper', '(']) {
                ++$i;
                $inside = self::items($tokens, $i, $groups, $parsed);
                if (($tokens[$i] ?? null) !== ['oper', ')']) {
                    throw self::unexpected($tokens[$i] ?? null);
                }
                ++$i;
                if ($inside !== []) {
                    ++$groups;
                    // With an operator before it, InnoDB puts the list in a group of its own.
                    $node = self::node($parsed, ['kind' => 'group', 'items' => $prefix === null ? $inside : [self::node($parsed, ['kind' => 'list', 'items' => $inside])]]);
                }
            } elseif (($tokens[$i][0] ?? null) === 'text') {
                $text = substr($tokens[$i++][1], 1, -1);
                $distance = 0;
                if (($tokens[$i] ?? null) === ['oper', '@']) {
                    if (($tokens[$i + 1][0] ?? null) !== 'numb') {
                        throw self::unexpected($tokens[$i + 1] ?? null, ', expecting FTS_NUMB');
                    }
                    $distance = (int) $tokens[$i + 1][1];
                    $i += 2;
                }
                $node = $text === '' ? null : self::phrase($parsed, $text, $distance);
            } else {
                $stars = $i;
                while (($tokens[$i] ?? null) === ['oper', '*']) {
                    ++$i;
                }
                if (!in_array($tokens[$i][0] ?? null, ['term', 'numb'], true)) {
                    throw self::unexpected($tokens[$i] ?? null, $i > $stars ? ", expecting FTS_TERM or FTS_NUMB or '*'" : '');
                }
                $text = $tokens[$i++][1];
                $isStart = ($tokens[$i] ?? null) === ['oper', '*'];
                $node = self::term($parsed, $text, $isStart);
                $i += (int) $isStart;
            }
            if ($node !== null) {
                $items[] = $prefix === null ? $node : self::node($parsed, ['kind' => 'list', 'items' => [self::node($parsed, ['kind' => 'oper', 'oper' => $prefix]), $node]]);
            }
        }

        return $items;
    }

    /**
     * The message of InnoDB's parser, which names the kind of a token and, where few may follow, which ones.
     *
     * @param array{string, string}|null $token
     */
    private static function unexpected(?array $token, string $expecting = ''): QueryException
    {
        $name = match ($token[0] ?? '') {
            '' => '$end',
            'oper' => "'" . $token[1] . "'",
            default => 'FTS_' . strtoupper($token[0]),
        };

        return new QueryException('syntax error, unexpected ' . $name . $expecting, '42000', 1064);
    }

    /**
     * @param array<string, mixed> $parsed
     * @param array<string, mixed> $node
     */
    private static function node(array &$parsed, array $node): int
    {
        $parsed['nodes'][] = $node;

        return count($parsed['nodes']) - 1;
    }

    /**
     * The number of a pattern, which the same word gets again.
     *
     * @param array<string, mixed> $parsed
     * @param string               $needle A text that every row with the pattern has.
     */
    private static function pattern(array &$parsed, string $pattern, string $needle, bool $isStart = false): int
    {
        $parsed['patterns'][$pattern] ??= [$isStart, $needle];

        return (int) array_search($pattern, array_keys($parsed['patterns']), true);
    }

    /**
     * A word, or the words that InnoDB makes of "don't" or "a,b": the first one, and the others that fit in the index.
     *
     * @param array<string, mixed> $parsed
     */
    private static function term(array &$parsed, string $text, bool $isStart): ?int
    {
        preg_match_all('~' . self::WORD . '+~u', $text, $match);
        $words = [];
        foreach ($match[0] as $word) {
            $length = mb_strlen($word, 'UTF-8');
            if ($length <= 84 && ($words === [] || $length >= 3)) {
                $words[] = $word;
            }
        }
        $items = [];
        foreach ($words as $n => $word) {
            $folded = self::fold($word, $parsed['exact']);
            // The "*" is for the last word.
            $pattern = $isStart && $n === count($words) - 1
                ? self::pattern($parsed, '~(?<!' . self::WORD . ')' . (self::isLikeStopWord($folded, true) ? self::NOT_STOP : '') . $folded . self::WORD . '*+~u', $folded, true)
                : self::pattern($parsed, self::whole($word, $parsed['exact']), $folded);
            $items[] = self::node($parsed, ['kind' => 'term', 'word' => $folded, 'pattern' => $pattern]);
        }

        return count($items) > 1 ? self::node($parsed, ['kind' => 'list', 'items' => $items]) : $items[0] ?? null;
    }

    /**
     * The words between quotes. InnoDB leaves out the first ones until there is one that the index has; the ones after
     * it must follow in the text, also a stop word. Only the ones of the index count for the relevance.
     *
     * @param array<string, mixed> $parsed
     */
    private static function phrase(array &$parsed, string $text, int $distance): int
    {
        preg_match_all('~' . self::WORD . '+~u', $text, $match);
        $words = $match[0];
        while ($words !== [] && !self::isIndexed($words[0])) {
            array_shift($words);
        }
        $counted = [];
        foreach (array_filter($words, self::isIndexed(...)) as $word) {
            $counted[] = [self::fold($word, $parsed['exact']), self::pattern($parsed, self::whole($word, $parsed['exact']), self::fold($word, $parsed['exact']))];
        }
        if (count($counted) > self::PHRASE) {
            throw new QueryException('Too many words in a FTS phrase or proximity search', 'HY000', 191);
        }
        if ($distance !== 0) {
            // "@0" is the original phrase. A positive distance needs the indexed words in any order.
            $pattern = null;
            if (count($counted) > 1) {
                // Regular patterns start at zero. An empty phrase has -1 in text().
                $pattern = -2 - count($parsed['near'] ?? []);
                $parsed['near'][$pattern] = [array_column($counted, 1, 0), $distance];
            }

            return self::node($parsed, ['kind' => 'text', 'words' => $counted, 'pattern' => $pattern]);
        }
        $isStopWord = static fn (string $word): bool => in_array(strtolower($word), self::STOP_WORDS, true);
        $parts = array_map(static fn (string $word): string => (!$isStopWord($word) && self::isLikeStopWord(self::fold($word, $parsed['exact']), false) ? self::NOT_STOP : '')
            . self::fold($word, $parsed['exact']), $words);

        // InnoDB compares the phrase with the words of the row in lower case, also where "A" is not "a": then it never is one.
        $isNever = $parsed['exact'] && mb_strtolower(implode($words), 'UTF-8') !== implode($words);

        return self::node($parsed, [
            'kind' => 'text',
            'words' => $counted,
            'pattern' => count($words) > 1 ? self::pattern($parsed, $isNever ? '~(*FAIL)~' : '~(?<!' . self::WORD . ')' . implode(self::GAP, $parts) . '(?!' . self::WORD . ')~u', self::fold($words[0], $parsed['exact'])) : null,
        ]);
    }

    /** The pattern that finds a word of the index. A stop word is not in it, but "thé" is, and "the" finds it. */
    private static function whole(string $word, bool $exact): string
    {
        if (!self::hasLength($word)) {
            return '~(*FAIL)~';
        }
        $folded = self::fold($word, $exact);

        return '~(?<!' . self::WORD . ')' . (self::isLikeStopWord($folded, false) ? self::NOT_STOP : '') . $folded . '(?!' . self::WORD . ')~u';
    }

    /** Whether the stop words of a text need their mark, so that this word does not find them. */
    private static function isLikeStopWord(string $folded, bool $isStart): bool
    {
        return preg_grep('~^' . strtolower($folded) . ($isStart ? '' : '$') . '~D', self::STOP_WORDS) !== [];
    }

    private static function hasLength(string $word): bool
    {
        $length = mb_strlen($word, 'UTF-8');

        return $length >= 3 && $length <= 84;
    }

    /** Whether InnoDB puts a word in a full-text index, with its default settings. */
    private static function isIndexed(string $word): bool
    {
        return self::hasLength($word) && !in_array(strtolower($word), self::STOP_WORDS, true);
    }

    /**
     * A text as the index compares it: whatever its case and its accents, unless the collation of the column is binary.
     * Marks of their own, as the vowels of Arabic, count here as an accent does. LIKE does tell them apart.
     */
    private static function fold(string $text, bool $exact): string
    {
        if ($exact) {
            return $text;
        }
        /** @var string $folded */
        $folded = Accents::fold($text);
        /** @var string $plain Most texts have only ASCII by now, and this runs for each row. */
        $plain = preg_match('~[\x80-\xff]~', $folded) === 1 ? preg_replace(self::IGNORED_MARKS, '', $folded) : $folded;

        return $plain;
    }

    /**
     * fts_ast_visit() of InnoDB. The first pass runs the terms without "+" or "-" in their order, then one runs the ones
     * with "+", and another the ones with "-". A list inside another runs its three passes where it is.
     *
     * @param list<int> $items
     */
    private function visit(string $oper, array $items, bool &$hasIgnored): void
    {
        $pass = $oper === '+skip' || $oper === '-skip' ? $oper : '';
        $revisit = $ignored = false;
        foreach ($items as $id) {
            $node = $this->nodes[$id];
            if ($node['kind'] === 'list') {
                if ($pass === '') {
                    $this->visit($oper, $node['items'], $ignored);
                    if ($ignored) {
                        $revisit = true;
                        $this->oper[$id] = $oper;
                    }
                }
            } elseif ($node['kind'] === 'oper') {
                $oper = $this->oper[$id] ?? $node['oper'];
                if ($oper === '+' || $oper === '-') {
                    $this->oper[$id] = $oper . 'skip';
                }
            } elseif (!isset($this->visited[$id])) {
                if ($oper === '+' || $oper === '-') {
                    $hasIgnored = true;
                } elseif ($pass === '' || $oper === $pass) {
                    $this->visited[$id] = true;
                    $this->leaf($pass === '' ? $oper : $oper[0], $node);
                }
            }
        }
        if ($revisit) {
            foreach (['+skip', '-skip'] as $pass) {
                foreach ($items as $id) {
                    if ($this->nodes[$id]['kind'] === 'list' && ($pass === '-skip' || ($this->oper[$id] ?? '') !== '-')) {
                        $this->visit($pass, $this->nodes[$id]['items'], $ignored);
                    }
                }
            }
        }
    }

    /**
     * fts_query_visitor(): a word, a phrase or a group, with the operator before it.
     *
     * @param array<string, mixed> $node
     */
    private function leaf(string $oper, array $node): void
    {
        if ($node['kind'] === 'group') {
            $this->group($oper, $node['items']);
        } elseif ($node['kind'] === 'text') {
            $this->passRank = $oper === '+' ? [] : null;
            $this->text($oper, $node);
            $this->passed();
        } elseif (!($oper === '+' ? $this->rank === [] && $this->multi : $oper === '-' && $this->rank === [])) {
            // InnoDB does not read the word when it knows that nothing can come of it, and then it does not count either.
            $this->passRank = $oper === '+' ? [] : null;
            $this->count[$node['word']] ??= 0;
            $this->from[$node['word']][$node['pattern']] = true;
            foreach ($this->rows[$node['pattern']] ?? [] as $row => $times) {
                $words = is_array($times) ? $times[1] : 1;
                $this->count[$node['word']] += $words;
                // Once for each word of the index that starts like this.
                while ($words-- > 0) {
                    $this->row($oper, $row, 0);
                }
                $this->word($row, $node['word']);
            }
            $this->passed();
        }
        $this->multi = $this->multi || $oper === '+';
    }

    /**
     * fts_query_phrase_search(): the rows with the phrase, and for them all its words count.
     *
     * @param array<string, mixed> $node
     */
    private function text(string $oper, array $node): void
    {
        foreach ($node['words'] as [$word, $pattern]) {
            $this->count[$word] = ($this->count[$word] ?? 0) + count($this->rows[$pattern] ?? []);
            $this->from[$word][$pattern] = true;
            if (!isset($this->rows[$pattern])) {
                // No row has this word: InnoDB does not look for the ones after it.
                return;
            }
        }
        // A phrase of one word is in every row with the word.
        foreach ($this->rows[$node['pattern'] ?? $node['words'][0][1] ?? -1] ?? [] as $row => $_) {
            $this->row($oper, $row, 0);
            foreach ($node['words'] as [$word]) {
                $this->word($row, $word);
            }
        }
    }

    /**
     * fts_ast_visit_sub_exp(): what is between parentheses is a search of its own, and its rows join the others as the
     * rows of a word do.
     *
     * @param list<int> $items
     */
    private function group(string $oper, array $items): void
    {
        [$rank, $words, $multi] = [$this->rank, $this->words, $this->multi];
        [$this->rank, $this->words, $this->multi] = [[], [], false];
        $ignored = false;
        $this->visit('', $items, $ignored);
        [$found, $foundWords] = [$this->rank, $this->words];
        [$this->rank, $this->words, $this->multi] = [$rank, $words, $multi];
        $this->passRank = $oper === '+' ? [] : null;
        foreach ($found as $row => $rank) {
            $this->row($oper, $row, $rank);
            foreach (array_intersect_key($this->order, $this->wordsOf($foundWords[$row])) as $word => $_) {
                // PHP makes a number of the key "2024".
                $this->word($row, (string) $word);
            }
        }
        $this->passed();
    }

    /** fts_query_process_doc_id(): what an operator does with a row that has the word. */
    private function row(string $oper, int $row, int $rank): void
    {
        if ($oper === '+') {
            if (isset($this->passRank[$row]) || (!isset($this->rank[$row]) && $this->multi)) {
                return;
            }
            $this->passRank[$row] = max(-1, min(1, $rank + ($this->rank[$row] ?? 0)));
            $this->passWords[$row] = $this->words[$row] ?? 0;
        } elseif ($oper === '-') {
            unset($this->rank[$row], $this->words[$row]);
        } elseif ($oper === '~') {
            if (isset($this->rank[$row])) {
                $this->rank[$row] = max(-1, $this->rank[$row] - 1);
            }
        } else {
            $this->rank[$row] ??= $rank;
            $this->words[$row] ??= 0;
            if ($oper !== '') {
                $this->rank[$row] = max(-1, min(1, $this->rank[$row] + ($oper === '>' ? 1 : -1)));
            }
        }
    }

    /** fts_query_add_word_to_document(): a word counts for a row that the search still has. */
    private function word(int $row, string $word): void
    {
        if (isset($this->passRank[$row])) {
            $this->passWords[$row] = $this->with($this->passWords[$row], $word);
        } elseif (isset($this->rank[$row])) {
            $this->words[$row] = $this->with($this->words[$row], $word);
        }
    }

    /** The set with a word more. The rows with the same words share it: an array of words for each row took most of the memory of a search. */
    private function with(int $set, string $word): int
    {
        $this->order[$word] = true;

        return $this->next[$word][$set] ??= array_push($this->sets, [$set, $word]) - 1;
    }

    /** @return array<string, true> */
    private function wordsOf(int $set): array
    {
        $words = [];
        for (; $set > 0; $set = $this->sets[$set][0]) {
            $words[$this->sets[$set][1]] = true;
        }

        return $words;
    }

    /** The rows that passed a term with "+" are the ones the search has now. */
    private function passed(): void
    {
        if ($this->passRank !== null) {
            [$this->rank, $this->words, $this->passRank, $this->passWords] = [$this->passRank, $this->passWords, null, []];
        }
    }
}
