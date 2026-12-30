<?php

declare(strict_types=1);

namespace MysqlSqliteBridge;

/**
 * The MATCH (columns) AGAINST (words) of a statement: finds the table that each one searches, and makes it a call to
 * fulltext_match(). See FullText.
 *
 * The table depends on where the MATCH is: on what its own query reads, on the names that WITH gives there, and on the
 * columns that a subquery gives. The tree of the statement, which the parser of the translator makes, tells all that.
 *
 * What a column of a query is ("origin"): a column of a table (the place where the statement names the table, the table
 * and the column), the error for a search on it, or null for one that is not there.
 *
 * @phpstan-type Origin array{\WP_Parser_Node, string, string}|QueryException|null
 */
final class Searches
{
    /** The parts of a FROM that have its tables inside. */
    private const FROM = ['fromClause', 'tableReferenceList', 'tableReferenceListParens', 'tableReference', 'escapedTableReference', 'tableFactor', 'joinedTable', 'singleTable', 'singleTableParens'];

    /** What makes the rows of a query others than the ones of its tables. So does DISTINCT. */
    private const GATHERED = ['groupByClause', 'havingClause', 'sumExpr', 'windowFunctionCall'];

    /** The statements with a search that have been rewritten: what one finds is its own, each time it runs. */
    private static int $runs = 0;

    /** @var list<array{\WP_Parser_Node, array<string, \WP_Parser_Node|null>, list<\WP_Parser_Node>}> Each MATCH, with what walk() knows there. */
    private array $matches = [];
    /** @var \WeakMap<\WP_Parser_Node, array<string, \WP_Parser_Node|null>> What WITH gives a name to, for each query. */
    private \WeakMap $names;
    /** @var \WeakMap<\WP_Parser_Node, array<string, list<array{string, Origin}>>> See sources(). */
    private \WeakMap $sources;
    /** @var \WeakMap<\WP_Parser_Node, bool> Whether the statement says in which order the rows of each SELECT come. */
    private \WeakMap $isSorted;

    /** @param list<string> $literals */
    private function __construct(private readonly string $sql, private array $literals, private readonly Schema $schema)
    {
        $this->names = new \WeakMap();
        $this->sources = new \WeakMap();
        $this->isSorted = new \WeakMap();
    }

    /**
     * @param string                $sql      Each literal is its number between two NUL.
     * @param list<string>          $literals Grows: the words, and the SELECT that reads the rows of each table.
     * @param array<string, string> $names    Gets what each call was.
     */
    public static function rewrite(string $sql, array &$literals, array &$names, Schema $schema): string
    {
        // For the parser a literal is a text with its number, in the same place. The number is not one for b'101'.
        $numbered = (string) preg_replace_callback('~\bb\x00\K\d+~i', static fn (array $m): string => str_repeat('0', strlen($m[0])), $sql);
        $tree = ($schema->parse)(strtr($numbered, "\0", "'"));
        if ($tree === null) {
            // The translator will tell what is wrong with it.
            return $sql;
        }
        $statement = new self($sql, $literals, $schema);
        $statement->walk($tree, [], []);
        $changes = $statement->changes($tree->get_first_child_node('simpleStatement')?->has_child_node('selectStatement') !== true, $names);
        $literals = $statement->literals;
        // From the last one: the offsets are the ones of the statement as it was.
        krsort($changes);
        foreach ($changes as $at => [$length, $text]) {
            $sql = substr_replace($sql, $text, $at, $length);
        }

        return $sql;
    }

    /**
     * Finds each MATCH, and what can be named where it is.
     *
     * @param array<string, \WP_Parser_Node|null> $names   What WITH gives a name to, the last one first. Null for a query that reads itself.
     * @param list<\WP_Parser_Node>               $queries The ones whose tables have a name there, the nearest first.
     */
    private function walk(\WP_Parser_Node $node, array $names, array $queries): void
    {
        if (self::isMatch($node)) {
            $this->matches[] = [$node, $names, $queries];

            return;
        }
        $with = $node->get_first_child_node('withClause');
        foreach ($with?->get_child_nodes('commonTableExpression') ?? [] as $named) {
            $name = $this->name($named);
            $this->walk($named, $with->has_child_token(\WP_MySQL_Lexer::RECURSIVE_SYMBOL) ? [$name => null] + $names : $names, $queries);
            $names = [$name => $named] + $names;
        }
        if ($node->rule_name === 'queryExpression') {
            // Its ORDER BY is not in the SELECT, and names the same tables.
            $selects = self::selects($node);
            $query = count($selects) === 1 ? $selects[0] : null;
            if ($query !== null) {
                // The one next to the SELECT is the last that sets it, and counts: an order around its parentheses comes after its LIMIT.
                $this->isSorted[$query] = $node->has_child_node('orderClause');
            }
        } else {
            $query = in_array($node->rule_name, ['querySpecification', 'updateStatement', 'deleteStatement'], true) ? $node : null;
        }
        if ($query !== null) {
            $this->names[$query] = $names;
            $queries = $query === ($queries[0] ?? null) ? $queries : [$query, ...$queries];
        }
        foreach ($node->get_child_nodes() as $child) {
            if ($child !== $with) {
                $this->walk($child, $names, match ($child->rule_name) {
                    // It does not see the tables next to it.
                    'derivedTable' => array_slice($queries, 1),
                    // ON DUPLICATE KEY UPDATE names the columns of the table that the row goes to.
                    'insertUpdateList' => [$node],
                    default => $queries,
                });
            }
        }
    }

    /**
     * What each MATCH becomes, and the order of the rows where the servers give the best ones first.
     *
     * @param array<string, string> $names
     *
     * @return array<int, array{int, string}> The length of what is replaced and the new text, by offset.
     */
    private function changes(bool $writes, array &$names): array
    {
        $changes = $calls = $searches = [];
        $run = ++self::$runs;
        foreach ($this->matches as [$match, $with, $queries]) {
            $options = $match->get_first_child_node('fulltextOptions');
            if ($options?->get_first_descendant_token(\WP_MySQL_Lexer::EXPANSION_SYMBOL) !== null) {
                // It searches again for the words of the rows it found: answering without them would be another search.
                throw new QueryException("This version of MySQL on SQLite doesn't yet support 'WITH QUERY EXPANSION'", '42000', 1235);
            }
            $mode = $options?->get_first_descendant_token(\WP_MySQL_Lexer::BOOLEAN_SYMBOL) !== null ? 'BOOLEAN' : 'NATURAL';
            $expression = $match->get_first_child_node('bitExpr');
            [$words, $search, $corpus] = ['NULL', '', 'NULL'];
            $searched = $this->searched($match, $queries);
            if ($searched !== null) {
                [$table, $indexed] = $searched;
                $mode .= $this->schema->isBinary($table, $indexed[0]) ? ' EXACT' : '';
                $read = 'SELECT ' . implode(', ', array_map(SchemaChanges::quote(...), $indexed)) . ' FROM ' . SchemaChanges::quote($table);
                $text = $this->words($expression, $with, $queries);
                if ($text !== null) {
                    // The servers tell a mistake in the words even when no row is searched.
                    FullText::parse($text, $mode);
                }
                // The same search twice, as in a column and in the ORDER BY, is one: the table is read once for both.
                $search = ($searches[$mode . ' ' . $read . "\0" . $text] ??= count($searches)) . ' ' . $run;
                $this->schema->searches[$search] = $writes && $text !== null ? [$mode, $read, $text] : null;
                [$words, $corpus] = [$text === null ? 'NULL' : $this->literal($text), $this->literal($read)];
            }
            $columns = $this->text($match->get_first_child_node('identListArg')->get_first_child_node('identList'));
            $call = 'fulltext_match(' . $words . ", '" . $mode . "', '" . $search . "', " . $corpus . ', ' . $columns . ')';
            $names[$call] = $this->text($match);
            $calls[spl_object_id($match)] = $call;
            $changes[$match->get_start()] = [$match->get_length(), $call];
        }
        foreach ($this->isSorted as $select => $isSorted) {
            $best = $isSorted ? null : self::best($select);
            if ($best !== null) {
                $where = $select->get_first_child_node('whereClause');
                $changes[$where->get_start() + $where->get_length()] = [0, ' ORDER BY ' . $calls[spl_object_id($best)] . ' DESC'];
            }
        }

        return $changes;
    }

    /**
     * The table that a MATCH searches, and the columns there: as in the servers, a table that its own query reads, with
     * a FULLTEXT index on exactly these columns.
     *
     * @param list<\WP_Parser_Node> $queries See walk().
     *
     * @return array{string, list<string>}|null Null for a name that is not there, or that two tables have: the database tells it.
     */
    private function searched(\WP_Parser_Node $match, array $queries): ?array
    {
        $origins = [];
        $isAmbiguous = false;
        foreach ($match->get_first_child_node('identListArg')->get_descendant_nodes('simpleIdentifier') as $column) {
            $found = [];
            foreach ($queries as $around => $query) {
                if (in_array([], $this->sources($query), true)) {
                    // A table that is not there.
                    return null;
                }
                $found = $this->named(self::path($column), $query);
                if ($found !== []) {
                    // MySQL does not search the table of a query around the one of the MATCH. MariaDB does.
                    $origins[] = $around > 0 ? new QueryException('Incorrect arguments to MATCH', 'HY000', 1210) : $found[0];
                    $isAmbiguous = $isAmbiguous || count($found) > 1;
                    break;
                }
            }
            if ($found === []) {
                return null;
            }
        }
        if (in_array(null, $origins, true)) {
            return null;
        }
        $error = null;
        foreach ($origins as $origin) {
            $error ??= match (true) {
                $origin instanceof QueryException => $origin,
                $origin[0] !== $origins[0][0] => new QueryException('Incorrect arguments to MATCH', 'HY000', 1210),
                default => null,
            };
        }
        if ($error === null) {
            $columns = array_column($origins, 2);
            if ($this->schema->isIndexed($origins[0][1], $columns)) {
                // Of two tables with the column, USING takes the one of the first. Without it, the database says that there are two.
                return [$origins[0][1], $columns];
            }
            $error = new QueryException("Can't find FULLTEXT index matching the column list", 'HY000', 1191);
        }

        return $isAmbiguous ? null : throw $error;
    }

    /**
     * What a name is in the tables of a query: more than one thing when several of them have it.
     *
     * @param list<string> $path See path().
     *
     * @return list<Origin>
     */
    private function named(array $path, \WP_Parser_Node $query): array
    {
        $column = strtolower((string) array_pop($path));
        $owner = strtolower((string) array_pop($path));
        $found = [];
        foreach ($this->sources($query) as $name => $columns) {
            foreach ($owner === '' || $owner === (string) $name ? $columns : [] as [$known, $origin]) {
                if ($known === $column) {
                    $found[] = $origin;
                }
            }
        }

        return $found;
    }

    /**
     * The tables that a query reads, by the name that each one has in it, with their columns. A table that is not there has none.
     *
     * @return array<string, list<array{string, Origin}>>
     */
    private function sources(\WP_Parser_Node $query): array
    {
        return $this->sources[$query] ??= $this->tables($query, $this->names[$query] ?? []);
    }

    /**
     * @param array<string, \WP_Parser_Node|null> $names See walk().
     *
     * @return array<string, list<array{string, Origin}>>
     */
    private function tables(\WP_Parser_Node $from, array $names): array
    {
        $tables = [];
        $alias = $from->get_first_child_node('tableAlias');
        foreach ($from->get_child_nodes() as $node) {
            if ($node->rule_name === 'tableRef') {
                $path = self::path($node);
                $table = (string) end($path);
                $name = strtolower($table);
                $tables[$alias === null ? $name : $this->name($alias)] = count($path) === 1 && array_key_exists($name, $names)
                    ? $this->columns($names[$name])
                    : array_map(static fn (int|string $column): array => [(string) $column, [$node, $table, (string) $column]], array_keys($this->schema->stored($table)));
            } elseif ($node->rule_name === 'derivedTable') {
                $alias = $node->get_first_child_node('tableAlias');
                $tables[$alias === null ? '' : $this->name($alias)] = $this->columns($node);
            } elseif (in_array($node->rule_name, self::FROM, true)) {
                $tables += $this->tables($node, $names);
            }
        }

        return $tables;
    }

    /**
     * The columns that a subquery with a name gives, in their order.
     *
     * @return list<array{string, Origin}>
     */
    private function columns(?\WP_Parser_Node $named): array
    {
        $query = $named?->get_first_child_node('subquery');
        $selects = $query === null ? [] : self::selects($query);
        $columns = [];
        foreach (($selects[0] ?? null)?->get_first_child_node('selectItemList')?->get_children() ?? [] as $item) {
            $wild = $item instanceof \WP_Parser_Node ? $item->get_first_child_node('tableWild') : null;
            if ($wild !== null || ($item instanceof \WP_Parser_Token && $item->id === \WP_MySQL_Lexer::MULT_OPERATOR)) {
                $owner = $wild === null ? null : strtolower((string) array_slice(self::path($wild), -1)[0]);
                foreach ($this->sources($selects[0]) as $name => $given) {
                    array_push($columns, ...($owner === null || $owner === (string) $name ? $given : []));
                }
            } elseif ($item instanceof \WP_Parser_Node) {
                $value = self::bare($item->get_first_child_node('expr'));
                $path = $value instanceof \WP_Parser_Node && $value->rule_name === 'columnRef' ? self::path($value) : [];
                $alias = $item->get_first_child_node('selectAlias');
                $columns[] = [
                    $alias === null ? strtolower((string) end($path)) : $this->name($alias),
                    $path === [] ? new QueryException('Incorrect arguments to MATCH', 'HY000', 1210) : $this->named($path, $selects[0])[0] ?? null,
                ];
            }
        }
        if (count($selects) > 1 || ($selects !== [] && self::isGathered($selects[0])) || ($query !== null && self::has($query, ['limitClause']))) {
            // The servers search the rows of a subquery when they are the rows of its tables.
            $error = new QueryException("The used table type doesn't support FULLTEXT indexes", 'HY000', 1214);
            $columns = array_map(static fn (array $column): array => [$column[0], $column[1] === null ? null : $error], $columns);
        }
        foreach ($named?->get_first_child_node('columnInternalRefList')?->get_child_nodes('columnInternalRef') ?? [] as $i => $name) {
            if (isset($columns[$i])) {
                $columns[$i][0] = $this->name($name);
            }
        }

        return $columns;
    }

    /**
     * The words of a MATCH. In the servers they are the same for every row, so the ones that are not a literal are asked
     * first: then a statement that writes can rank the rows before it changes any.
     *
     * @param array<string, \WP_Parser_Node|null> $with    See walk().
     * @param list<\WP_Parser_Node>               $queries
     */
    private function words(\WP_Parser_Node $expression, array $with, array $queries): ?string
    {
        $literal = self::bare($expression);
        if ($literal instanceof \WP_Parser_Token && $literal->id === \WP_MySQL_Lexer::SINGLE_QUOTED_TEXT) {
            return $this->literals[(int) $literal->get_value()];
        }
        $changes = new QueryException('Incorrect arguments to AGAINST', 'HY000', 1210);
        $select = 'SELECT ' . $this->text($expression);
        if (preg_match('~\b(?:RAND|UUID)\s*\(~i', $select) === 1) {
            throw $changes;
        }
        $named = array_map($this->text(...), array_reverse(array_filter($with)));
        try {
            $words = ($this->schema->ask)(Rewriter::spelled(($named === [] ? '' : 'WITH RECURSIVE ' . implode(', ', $named) . ' ') . $select, $this->literals));
        } catch (QueryException $error) {
            foreach ($error->errno === 1054 ? $expression->get_descendant_nodes('columnRef') : [] as $column) {
                foreach ($queries as $query) {
                    if ($this->named(self::path($column), $query) !== []) {
                        // It is there, and has another value in each row.
                        throw $changes;
                    }
                }
            }
            throw $error;
        }

        return $words === null ? null : (string) $words;
    }

    /**
     * The MATCH that sorts the rows of a SELECT without an ORDER BY. The servers give them best first when they read them
     * from the index of a search. It is so for one table whose WHERE has the search, alone or greater than a number, as
     * one of the conditions that AND joins; the first such search sorts.
     *
     * In boolean mode MySQL 8.4 takes the first rows of the index that a LIMIT asks for, and sorts only those, when the
     * search has no "+", "-" or phrase and is all the WHERE. MariaDB sorts them all, and so does this.
     */
    private static function best(\WP_Parser_Node $select): ?\WP_Parser_Node
    {
        $from = $select->get_first_child_node('fromClause');
        $where = $select->get_first_child_node('whereClause');
        if ($from === null || $where === null || count($from->get_descendant_nodes('tableFactor')) > 1 || self::has($from, ['indexHintList']) || self::isGathered($select)) {
            return null;
        }

        return self::sorting($where->get_first_child_node('expr'));
    }

    private static function sorting(\WP_Parser_Node $conditions): ?\WP_Parser_Node
    {
        $best = null;
        $isNot = false;
        // The grammar has no precedence: each condition has all the ones that follow inside, also after a NOT or an OR.
        do {
            $parts = $conditions->get_children();
            if ($parts[0] instanceof \WP_Parser_Token) {
                [$isNot, $conditions] = [true, $parts[1]];
                continue;
            }
            $conditions = count($parts) > 1 && end($parts) instanceof \WP_Parser_Node ? array_pop($parts) : null;
            if ($conditions !== null && !in_array(array_pop($parts)->id, [\WP_MySQL_Lexer::AND_SYMBOL, \WP_MySQL_Lexer::LOGICAL_AND_OPERATOR], true)) {
                return null;
            }
            $best ??= $isNot || count($parts) > 1 ? null : self::condition($parts[0]);
            $isNot = false;
        } while ($conditions !== null);

        return $best;
    }

    private static function condition(\WP_Parser_Node $condition): ?\WP_Parser_Node
    {
        $node = self::bare($condition);
        if ($node instanceof \WP_Parser_Token || self::isMatch($node)) {
            return $node instanceof \WP_Parser_Node ? $node : null;
        }
        if ($node->rule_name === 'expr') {
            return self::sorting($node);
        }
        $sides = $node->get_child_nodes('predicate');
        $operator = $node->get_first_child_node('compOp')?->get_first_child_token()->id;
        if (in_array($operator, [\WP_MySQL_Lexer::LESS_THAN_OPERATOR, \WP_MySQL_Lexer::LESS_OR_EQUAL_OPERATOR], true)) {
            $sides = array_reverse($sides);
        } elseif (!in_array($operator, [\WP_MySQL_Lexer::GREATER_THAN_OPERATOR, \WP_MySQL_Lexer::GREATER_OR_EQUAL_OPERATOR], true)) {
            return null;
        }
        [$match, $number] = array_map(self::bare(...), $sides);
        $least = $number instanceof \WP_Parser_Token && is_numeric($number->get_bytes()) ? (float) $number->get_bytes() : null;
        // "Not less than nothing" is every row, and no search.
        $isEvery = in_array($operator, [\WP_MySQL_Lexer::LESS_OR_EQUAL_OPERATOR, \WP_MySQL_Lexer::GREATER_OR_EQUAL_OPERATOR], true) && $least === 0.0;

        return $match instanceof \WP_Parser_Node && self::isMatch($match) && $least !== null && !$isEvery ? $match : null;
    }

    private static function isMatch(\WP_Parser_Node $node): bool
    {
        return $node->rule_name === 'simpleExprBody' && $node->has_child_token(\WP_MySQL_Lexer::MATCH_SYMBOL);
    }

    /** @return list<\WP_Parser_Node> The SELECTs of a query: several when UNION, EXCEPT or INTERSECT join them. */
    private static function selects(\WP_Parser_Node $query): array
    {
        $selects = [];
        foreach ($query->get_child_nodes() as $part) {
            if ($part->rule_name === 'querySpecification') {
                $selects[] = $part;
            } elseif (str_starts_with($part->rule_name, 'query')) {
                array_push($selects, ...self::selects($part));
            }
        }

        return $selects;
    }

    private static function isGathered(\WP_Parser_Node $select): bool
    {
        foreach ($select->get_child_nodes('selectOption') as $option) {
            if ($option->get_first_descendant_token(\WP_MySQL_Lexer::DISTINCT_SYMBOL) !== null) {
                return true;
            }
        }

        return self::has($select, self::GATHERED);
    }

    /**
     * Whether a part of a query has one of these inside, and not in a subquery.
     *
     * @param list<string> $rules
     */
    private static function has(\WP_Parser_Node $node, array $rules): bool
    {
        foreach ($node->get_child_nodes() as $child) {
            if (in_array($child->rule_name, $rules, true) || ($child->rule_name !== 'subquery' && self::has($child, $rules))) {
                return true;
            }
        }

        return false;
    }

    /** What a node has once the levels of the grammar with one thing are passed, and the parentheses around it. */
    private static function bare(\WP_Parser_Node $node): \WP_Parser_Node|\WP_Parser_Token
    {
        while ($node instanceof \WP_Parser_Node && $node->rule_name !== 'columnRef') {
            $children = $node->get_children();
            if (count($children) === 3 && $children[0] instanceof \WP_Parser_Token && $children[0]->id === \WP_MySQL_Lexer::OPEN_PAR_SYMBOL) {
                $children = [$children[1]];
            }
            if (count($children) !== 1) {
                break;
            }
            $node = $children[0];
        }

        return $node;
    }

    /** @return list<string> A name, after the ones of its table and its database when it has them. */
    private static function path(\WP_Parser_Node $node): array
    {
        return array_map(static fn (\WP_Parser_Node $part): string => $part->get_first_descendant_token()->get_value(), $node->get_descendant_nodes('identifier'));
    }

    /** The first name in a node, in lower case. The alias of a column may be a literal. */
    private function name(\WP_Parser_Node $node): string
    {
        $literal = $node->get_first_child_node('textStringLiteral');

        return strtolower($literal === null
            ? $node->get_first_descendant_node('identifier')->get_first_descendant_token()->get_value()
            : $this->literals[(int) $literal->get_first_child_token()->get_value()]);
    }

    private function text(\WP_Parser_Node $node): string
    {
        return substr($this->sql, $node->get_start(), $node->get_length());
    }

    private function literal(string $text): string
    {
        $this->literals[] = $text;

        return "\0" . array_key_last($this->literals) . "\0";
    }
}
