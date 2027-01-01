<?php

declare(strict_types=1);

namespace MysqlSqliteBridge;

/**
 * Runs the statements that change tables, where MySQL and SQLite differ in what happens to the rows.
 *
 * The translator changes a table by copying it and dropping the original. For SQLite, dropping
 * a table deletes its rows, so with the foreign keys on it would also delete, or refuse because
 * of, the rows of other tables that reference them. They can only be turned off outside a
 * transaction, which is where MySQL always runs these statements: they commit the open one.
 *
 * It also runs the ones the translator rejects or, worse, runs in part: RENAME TABLE,
 * CREATE TABLE ... LIKE and CREATE TABLE ... SELECT.
 */
final class SchemaChanges
{
    private const VERBS = [
        'CREATE' => true, 'ALTER' => true, 'DROP' => true, 'TRUNCATE' => true, 'RENAME' => true,
        'OPTIMIZE' => true, 'REPAIR' => true, 'ANALYZE' => true, 'CHECK' => true,
    ];

    private const NAME = '(?:(?:`(?:[^`]|``)+`|[A-Za-z0-9_$]+)\s*\.\s*)?(?:`(?:[^`]|``)+`|[A-Za-z0-9_$]+)';

    /** The two ways MySQL renames a table. The translator rejects the first and ignores the second. */
    private const RENAME = '~^\s*RENAME\s+TABLES?\s+(' . self::NAME . '\s+TO\s+' . self::NAME
        . '(?:\s*,\s*' . self::NAME . '\s+TO\s+' . self::NAME . ')*)\s*;?\s*$~i';
    private const ALTER_RENAME = '~^\s*ALTER\s+TABLE\s+(' . self::NAME . ')\s+RENAME\s+(?:(?:TO|AS)\s+)?(' . self::NAME . ')\s*;?\s*$~i';

    /** The translator fails at this one. */
    private const RENAME_COLUMN = '~^\s*ALTER\s+TABLE\s+(' . self::NAME . ')\s+RENAME\s+COLUMN\s+(`(?:[^`]|``)+`|[A-Za-z0-9_$]+)\s+TO\s+(`(?:[^`]|``)+`|[A-Za-z0-9_$]+)\s*;?\s*$~i';

    /** Changing a type or a CHECK may require validating rows after the translator has copied them. */
    private const VALIDATES_ROWS = '~^\s*ALTER\s+TABLE\s+(' . self::NAME . ')\s.*\b(?:MODIFY|CHANGE|CHECK|ALGORITHM)\b~is';

    /** A foreign key in the output of SHOW CREATE TABLE, with the comma that precedes its line. */
    private const FOREIGN_KEY = '~,\s*\n\s*(CONSTRAINT `((?:[^`]|``)+)` FOREIGN KEY [^\n]*?)(?=,?\n)~';

    private readonly \Closure $run;
    private readonly \Closure $rewrite;

    /**
     * @param callable(string): Result $run     Runs a statement the way an application would.
     * @param callable(string): string $rewrite What the translator gets for a query.
     */
    public function __construct(private readonly \PDO $pdo, callable $run, callable $rewrite)
    {
        $this->run = $run(...);
        $this->rewrite = $rewrite(...);
    }

    public static function handles(string $verb): bool
    {
        return isset(self::VERBS[$verb]);
    }

    /** Whether the statement ends the open transaction first. Only the ones about temporary tables do not. */
    public static function commits(string $skeleton): bool
    {
        return preg_match('~^\s*(?:CREATE|DROP)\s+TEMPORARY\s~i', $skeleton) !== 1;
    }

    /**
     * @param string $skeleton The statement without its string literals.
     *
     * @throws \PDOException
     */
    public function run(\WP_MySQL_On_SQLite $translator, string $verb, string $sql, string $skeleton): Result
    {
        return Collations::writing($this->collationsBefore($translator, $verb, $skeleton), fn (): Result => $this->runWithForeignKeysOff($translator, $verb, $sql, $skeleton));
    }

    /**
     * Whether a table that ALTER TABLE writes again has the collations of MySQL: see Collations::mysql(). The
     * translator first changes what it knows of the columns, so what they were has to be asked before. Null for
     * any other statement, and for a connection without the option, which never needs to ask.
     */
    private function collationsBefore(\WP_MySQL_On_SQLite $translator, string $verb, string $skeleton): ?bool
    {
        if ($verb !== 'ALTER' || !Collations::mysql($this->pdo, false) || preg_match('~^\s*ALTER\s+TABLE\s+(' . self::NAME . ')~i', $skeleton, $match) !== 1) {
            return null;
        }
        $table = self::name($match[1]);

        // The collation is the third column, after the name and the type.
        return Collations::mysql($this->pdo, $this->exists($table, true), $table, static fn (): array => array_column(
            $translator->query('SHOW FULL COLUMNS FROM ' . self::quote($table))->fetchAll(\PDO::FETCH_NUM),
            2,
            0,
        ));
    }

    private function runWithForeignKeysOff(\WP_MySQL_On_SQLite $translator, string $verb, string $sql, string $skeleton): Result
    {
        if (!self::commits($skeleton) || !$this->foreignKeysAreOn()) {
            return $this->change($translator, $verb, $sql, $skeleton);
        }
        $this->refuseReferencedTables($translator, $verb, $skeleton);
        $this->refuseNeededIndexes($translator, $skeleton);

        $this->pdo->exec('PRAGMA foreign_keys = OFF');
        try {
            if (preg_match('~\bREFERENCES\b~i', $skeleton) === 1 && preg_match('~^\s*(?:CREATE|ALTER)\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?(' . self::NAME . ')~i', $skeleton, $match) === 1) {
                return $this->addForeignKey($translator, $verb, $sql, $skeleton, self::name($match[1]));
            }

            return $this->change($translator, $verb, $sql, $skeleton);
        } finally {
            $this->pdo->exec('PRAGMA foreign_keys = ON');
        }
    }

    private function change(\WP_MySQL_On_SQLite $translator, string $verb, string $sql, string $skeleton): Result
    {
        if (preg_match(self::RENAME, $skeleton, $match) === 1) {
            preg_match_all('~(' . self::NAME . ')\s+TO\s+(' . self::NAME . ')~i', $match[1], $pairs, PREG_SET_ORDER);

            // A table with another name has the rows that it had, also the ones of an earlier version.
            return $this->unchecked(fn (): Result => $this->renameTables($translator, $pairs));
        }
        if (preg_match(self::ALTER_RENAME, $skeleton, $match) === 1) {
            return $this->unchecked(fn (): Result => $this->exists(self::name($match[1]), true)
                ? $this->renameTemporaryTable($translator, self::name($match[1]), self::name($match[2]))
                : $this->renameTables($translator, [$match]));
        }
        if (preg_match(self::RENAME_COLUMN, $skeleton, $match) === 1) {
            return $this->renameColumn($translator, $match[1], self::name($match[2]), self::name($match[3]));
        }
        if ($verb === 'ALTER' && preg_match('~\bRENAME\s+(?:TO|AS)\s~i', $skeleton) === 1) {
            // The translator would leave the name as it is without a word.
            throw new QueryException("This version of MySQL on SQLite doesn't yet support 'RENAME TO with other changes'", '42000', 1235);
        }
        if (preg_match('~\bAS\s*\(~i', $skeleton) === 1 && self::hasGeneratedColumn($translator, $sql)) {
            // The translator would create it as a plain column, always NULL.
            throw new QueryException("This version of MySQL on SQLite doesn't yet support 'GENERATED COLUMNS'", '42000', 1235);
        }
        if ($verb === 'CREATE' && preg_match('~^\s*CREATE\s+(?:TEMPORARY\s+)?TABLE\b.*\b(?:LIKE|SELECT)\b~is', $skeleton) === 1) {
            $result = $this->copyTable($translator, $sql);
            if ($result !== null) {
                return $result;
            }
        }
        if (preg_match(self::VALIDATES_ROWS, $skeleton, $match) === 1) {
            return Result::done(self::atomically($translator, fn (): int => $this->resize($translator, $sql, self::name($match[1]))));
        }
        // MySQL does not look at the CHECK constraints when it checks a table.
        return $verb === 'CHECK' ? $this->unchecked(static fn (): Result => self::answer($translator, $sql)) : $this->rebuild($translator, $sql)[0];
    }

    private static function answer(\WP_MySQL_On_SQLite $translator, string $sql): Result
    {
        $statement = $translator->query($sql);

        return $statement->columnCount() > 0 ? Result::read($statement) : Result::done();
    }

    /**
     * Asks the translator for a change, which may make a table again. SQLite looks at the rows that it copies,
     * as MySQL does with the CHECK constraints of the application. When one of them has a text that is longer
     * than its column, of an earlier version or one that the change itself is about to cut, they are copied
     * once more as they are: ColumnLimits::fit() looks at the columns that the change made smaller.
     *
     * @return array{Result, bool} The answer and whether the copy skipped CHECK constraints.
     */
    private function rebuild(\WP_MySQL_On_SQLite $translator, string $sql): array
    {
        try {
            $result = self::answer($translator, $sql);
            // The translator tells the error of an OPTIMIZE TABLE or a REPAIR TABLE in a row of its answer.
            if (array_filter(array_column($result->rows, 3), static fn (mixed $text): bool => ColumnLimits::refused((string) $text) !== null) === []) {
                return [$result, false];
            }
        } catch (\PDOException $e) {
            if (ColumnLimits::refused($e->getMessage()) === null) {
                throw $e;
            }
        }

        return [$this->unchecked(static fn (): Result => self::answer($translator, $sql)), true];
    }

    /**
     * Does something while SQLite does not look at the CHECK constraints, and leaves that as it was.
     *
     * @template T
     *
     * @param \Closure(): T $work
     *
     * @return T
     */
    private function unchecked(\Closure $work): mixed
    {
        $was = (int) $this->pdo->query('PRAGMA ignore_check_constraints')->fetchColumn();
        $this->pdo->exec('PRAGMA ignore_check_constraints = ON');
        try {
            return $work();
        } finally {
            $this->pdo->exec('PRAGMA ignore_check_constraints = ' . $was);
        }
    }

    /**
     * Runs an ALTER TABLE and sees that the rows fit the columns that it made smaller: the translator copies
     * them as they are. When they do not, the caller undoes it.
     */
    private function resize(\WP_MySQL_On_SQLite $translator, string $sql, string $table): int
    {
        $temporary = $this->exists($table, true);
        $before = array_change_key_case(ColumnLimits::of($this->pdo, $temporary, $table, $old));
        [, $retried] = $this->rebuild($translator, $sql);
        [$renamed, $copy] = self::alterations($translator, $sql);
        $after = ColumnLimits::of($this->pdo, $temporary, $table, $columns);
        $smaller = ColumnLimits::smaller($before, $after, $renamed);
        $strict = $translator->is_sql_mode_active('STRICT_TRANS_TABLES') || $translator->is_sql_mode_active('STRICT_ALL_TABLES');
        $from = ($temporary ? 'temp.' : 'main.') . self::quote($table);
        ColumnLimits::fit($this->pdo, $from, $smaller, $strict);
        if ($retried) {
            // The retry bypassed every CHECK. Updating a shortened column only rechecks constraints that use it.
            foreach ($this->checks($table, $temporary, true) as $name => $clause) {
                if ($translator->query('SELECT 1 FROM ' . self::quote($table) . " WHERE NOT ($clause) LIMIT 1")->fetchColumn() !== false) {
                    throw new QueryException("Check constraint '$name' is violated.", 'HY000', 3819);
                }
            }
        }

        // The last SQLite write may be to the metadata or the sequence, not the table.
        return $temporary || $copy || ColumnLimits::copiesRows($old, $columns, $renamed)
            ? (int) $this->pdo->query("SELECT COUNT(*) FROM $from")->fetchColumn() : 0;
    }

    /** @return array<string, string> MySQL expressions by constraint name. */
    private function checks(string $table, bool $temporary, bool $enforced): array
    {
        $records = $temporary ? 'temp._wp_sqlite_mysql_information_schema_tmp_' : 'main._wp_sqlite_mysql_information_schema_';

        return $this->pdo->query("SELECT c.constraint_name, c.check_clause FROM {$records}check_constraints c"
            . " JOIN {$records}table_constraints t USING (constraint_schema, constraint_name) WHERE t.constraint_type = 'CHECK' AND t.table_name = "
            . $this->pdo->quote($table) . ($enforced ? " AND t.enforced = 'YES'" : ''))->fetchAll(\PDO::FETCH_KEY_PAIR);
    }

    /** @return array{array<string, string>, bool} Old names by new lower-case name, and whether the statement requests a copy or validates a CHECK. */
    private static function alterations(\WP_MySQL_On_SQLite $translator, string $sql): array
    {
        $parser = $translator->create_parser($sql);
        $parser->next_query();
        $renamed = [];
        $tree = $parser->get_query_ast();
        $algorithm = $tree?->get_first_descendant_node('alterAlgorithmOption')?->get_first_child_node('identifier');
        $copy = strcasecmp($algorithm?->get_first_descendant_token()?->get_value() ?? '', 'COPY') === 0;
        foreach ($tree?->get_descendant_nodes('alterListItem') ?? [] as $item) {
            $enforcement = $item->get_first_descendant_node('constraintEnforcement');
            if (($enforcement !== null || $item->get_first_descendant_node('checkConstraint') !== null)
                && !$enforcement?->has_child_token(\WP_MySQL_Lexer::NOT_SYMBOL)) {
                $copy = true;
            }
            if ($item->has_child_token(\WP_MySQL_Lexer::CHANGE_SYMBOL)) {
                [$old, $new] = array_map(
                    static fn (\WP_Parser_Node $node): string => strtolower(self::name(substr($sql, $node->get_start(), $node->get_length()))),
                    [$item->get_first_child_node('fieldIdentifier'), $item->get_first_child_node('identifier')],
                );
                $renamed[$new] = $old;
            }
        }

        return [$renamed, $copy];
    }

    /**
     * Check each DROP against the original table. Dropping a column and its index together is valid.
     *
     * @param array<string, string> $columns The columns the translator will copy, by their old name in lower case.
     * @param array<string, array<string, true>> $dropped Keys and checks already named by the statement.
     */
    public static function drop(\PDO $pdo, bool $temporary, string $table, \WP_Parser_Node $action, array &$columns, array &$dropped): void
    {
        if ($action->has_child_token(\WP_MySQL_Lexer::CONSTRAINT_SYMBOL)) {
            // The translator checks DROP CONSTRAINT itself, including ambiguous names.
            return;
        }
        $primary = $action->has_child_token(\WP_MySQL_Lexer::PRIMARY_SYMBOL);
        $identifiers = $action->get_descendant_nodes('identifier');
        $name = $primary ? 'PRIMARY' : end($identifiers)->get_first_descendant_token()->get_value();
        $kind = match (true) {
            $primary, $action->has_child_node('keyOrIndex') => 'INDEX',
            $action->has_child_token(\WP_MySQL_Lexer::FOREIGN_SYMBOL) => 'FOREIGN KEY',
            $action->has_child_token(\WP_MySQL_Lexer::CHECK_SYMBOL) => 'CHECK',
            default => 'COLUMN',
        };
        $key = strtolower($name);
        if ($kind === 'COLUMN') {
            if (isset($columns[$key])) {
                unset($columns[$key]);

                return;
            }
        } else {
            $records = $temporary ? 'temp._wp_sqlite_mysql_information_schema_tmp_' : 'main._wp_sqlite_mysql_information_schema_';
            $source = $kind === 'INDEX' ? 'statistics' : 'table_constraints';
            $test = $kind === 'INDEX' ? 'index_name = ?' : "constraint_name = ? AND constraint_type = '$kind'";
            $query = $pdo->prepare("SELECT 1 FROM $records$source WHERE table_name = ? AND $test");
            $query->execute([$table, $name]);
            if (!isset($dropped[$kind][$key]) && $query->fetchColumn() !== false) {
                $dropped[$kind][$key] = true;

                return;
            }
            if ($kind === 'CHECK') {
                throw new QueryException("Check constraint '$name' is not found in the table.", 'HY000', 3821);
            }
        }

        throw new QueryException("Can't DROP '$name'; check that column/key exists", '42000', 1091);
    }

    /**
     * SQLite can append a nullable column without copying the rows or rebuilding the indexes.
     * Text columns need the collation and layout of the translator's CREATE TABLE.
     *
     * @param array<string, array<string, mixed>> $columns New definitions by lower-case name.
     * @param array<string, string> $types SQLite type by MySQL type.
     */
    public static function append(\PDO $pdo, bool $temporary, string $table, \WP_Parser_Node $node, array $columns, array $types): bool
    {
        $actions = $node->get_descendant_nodes('alterListItem');
        if (count($actions) !== 1 || !$actions[0]->has_child_token(\WP_MySQL_Lexer::ADD_SYMBOL)
            || !$actions[0]->has_child_node('fieldDefinition') || $actions[0]->has_child_node('place')
            || $actions[0]->has_child_node('checkOrReferences') || $actions[0]->get_first_descendant_node('checkConstraint') !== null
            || $node->get_first_descendant_node('alterAlgorithmOption') !== null) {
            return false;
        }
        $key = strtolower($actions[0]->get_first_child_node('identifier')->get_first_descendant_token()->get_value());
        $column = $columns[$key];
        $type = $types[$column['DATA_TYPE']];
        if ($type === 'TEXT' || $column['IS_NULLABLE'] !== 'YES' || $column['COLUMN_DEFAULT'] !== null
            || $column['EXTRA'] !== '' || $column['COLUMN_KEY'] !== '') {
            return false;
        }

        // A rebuild brings old databases up to date with the column limits. Do not skip it there.
        $schema = $temporary ? 'temp' : 'main';
        $definition = (string) $pdo->query("SELECT sql FROM $schema.sqlite_master WHERE type = 'table' AND name = " . $pdo->quote($table) . ' COLLATE NOCASE')->fetchColumn();
        $limits = '';
        unset($columns[$key]);
        foreach ($columns as $old) {
            $limits .= ColumnLimits::check($old);
            if ($old['COLUMN_DEFAULT'] !== null && !str_contains($old['EXTRA'], 'DEFAULT_GENERATED')) {
                ColumnLimits::defined($old);
            }
        }
        if (array_diff(self::constraints($table, $limits), self::constraints($table, $definition)) !== []) {
            return false;
        }
        try {
            $pdo->exec("ALTER TABLE $schema." . self::quote($table) . ' ADD COLUMN ' . self::quote($column['COLUMN_NAME']) . " $type" . ColumnLimits::check($column));
        } catch (\PDOException $e) {
            // SQLite can recheck an older overlong row. The copy can identify which CHECK failed.
            if (!str_contains($e->getMessage(), 'CHECK constraint failed')) {
                throw $e;
            }

            return false;
        }

        return true;
    }

    /**
     * Set the order before the translator builds the new table. It has already renamed the columns
     * and appended the new ones. AFTER can name a column added earlier in the same statement.
     *
     * @param array<string, string> $copied The new names of the columns that survive the change.
     */
    public static function position(\PDO $pdo, bool $temporary, string $table, \WP_Parser_Node $node, array $copied): void
    {
        $records = $temporary ? 'temp._wp_sqlite_mysql_information_schema_tmp_columns' : 'main._wp_sqlite_mysql_information_schema_columns';
        $where = 'table_name = ' . $pdo->quote($table);
        $positions = $pdo->query("SELECT LOWER(column_name), ordinal_position FROM $records WHERE $where ORDER BY ordinal_position")->fetchAll(\PDO::FETCH_KEY_PAIR);
        $columns = array_intersect(array_map('strval', array_keys($positions)), array_map('strtolower', $copied));
        foreach ($node->get_descendant_nodes('alterListItem') as $action) {
            $place = $action->get_first_child_node('place');
            if ($action->get_first_child_token()->id === \WP_MySQL_Lexer::ADD_SYMBOL) {
                foreach ($action->get_descendant_nodes('columnDefinition') as $column) {
                    $columns[] = strtolower($column->get_first_descendant_token()->get_value());
                }
                $added = $action->get_first_child_node('identifier');
                if ($added !== null) {
                    $columns[] = strtolower($added->get_first_descendant_token()->get_value());
                }
            }
            if ($place === null) {
                continue;
            }

            $column = $action->get_first_child_node('identifier') ?? $action->get_first_child_node('fieldIdentifier');
            $name = strtolower($column->get_first_descendant_token()->get_value());
            $columns = array_values(array_diff($columns, [$name]));
            $after = $place->get_first_child_node('identifier')?->get_first_descendant_token()->get_value();
            $index = $after === null ? -1 : array_search(strtolower($after), $columns, true);
            if ($index === false) {
                throw new QueryException("Unknown column '$after' in '$table'", '42S22', 1054);
            }
            array_splice($columns, $index + 1, 0, [$name]);
        }

        $update = $pdo->prepare("UPDATE $records SET ordinal_position = ? WHERE $where AND column_name = ?");
        foreach ($columns as $index => $column) {
            if ($positions[$column] !== $index + 1) {
                $update->execute([$index + 1, $column]);
            }
        }
    }

    /**
     * Runs some statements, and undoes them all when one fails.
     *
     * @template T
     *
     * @param \Closure(): T $work
     *
     * @return T
     */
    private static function atomically(\WP_MySQL_On_SQLite $translator, \Closure $work): mixed
    {
        $translator->query('START TRANSACTION');
        try {
            $result = $work();
        } catch (\Throwable $e) {
            $translator->query('ROLLBACK');
            throw $e;
        }
        $translator->query('COMMIT');

        return $result;
    }

    private static function hasGeneratedColumn(\WP_MySQL_On_SQLite $translator, string $sql): bool
    {
        $parser = $translator->create_parser($sql);
        $parser->next_query();
        foreach ($parser->get_query_ast()?->get_descendant_nodes('fieldDefinition') ?? [] as $column) {
            if ($column->has_child_token(\WP_MySQL_Lexer::AS_SYMBOL)) {
                return true;
            }
        }

        return false;
    }

    private function foreignKeysAreOn(): bool
    {
        return (int) $this->pdo->query('PRAGMA foreign_keys')->fetchColumn() === 1;
    }

    /**
     * MySQL does not drop or empty a table that another one references. SQLite does, and
     * takes the rows of the other one with it.
     */
    private function refuseReferencedTables(\WP_MySQL_On_SQLite $translator, string $verb, string $skeleton): void
    {
        $list = '~^\s*(?:DROP\s+TABLES?\s+(?:IF\s+EXISTS\s+)?|TRUNCATE\s+(?:TABLE\s+)?)(' . self::NAME . '(?:\s*,\s*' . self::NAME . ')*)~i';
        if (preg_match($list, $skeleton, $match) !== 1) {
            return;
        }
        $tables = array_map(self::name(...), explode(',', $match[1]));
        foreach ($tables as $table) {
            foreach ($this->references($translator, $table) as [$constraint, $child]) {
                if (in_array(strtolower($child), array_map('strtolower', $tables), true)) {
                    continue;
                }
                if ($verb === 'DROP') {
                    throw new QueryException("Cannot drop table '$table' referenced by a foreign key constraint '$constraint' on table '$child'.", 'HY000', 3730);
                }
                throw new QueryException("Cannot truncate a table referenced in a foreign key constraint (`$child`, CONSTRAINT `$constraint`)", '42000', 1701);
            }
        }
    }

    /**
     * MySQL does not drop a unique key that a foreign key of another table references. SQLite does, and then
     * refuses every row of that table.
     */
    private function refuseNeededIndexes(\WP_MySQL_On_SQLite $translator, string $skeleton): void
    {
        if (preg_match('~^\s*(?:DROP\s+INDEX\s+' . self::NAME . '\s+ON|ALTER\s+TABLE)\s+(' . self::NAME . ')~i', $skeleton, $match) !== 1
            || preg_match_all('~\bDROP\s+(?:INDEX|KEY)\s+(' . self::NAME . ')~i', $skeleton, $dropped) < 1
            || preg_match('~\bADD\b~i', $skeleton) === 1) {
            return;
        }
        $table = $this->pdo->quote(self::name($match[1]));
        $lists = static function (string $sql) use ($translator): array {
            $lists = [];
            foreach ($translator->query($sql)->fetchAll(\PDO::FETCH_NUM) as [$name, $column]) {
                $lists[strtolower((string) $name)][] = strtolower((string) $column);
            }

            return $lists;
        };
        $needed = $lists('SELECT CONCAT(TABLE_NAME, CONSTRAINT_NAME), REFERENCED_COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE()'
            . " AND REFERENCED_TABLE_NAME = $table ORDER BY TABLE_NAME, CONSTRAINT_NAME, ORDINAL_POSITION");
        if ($needed === []) {
            return;
        }
        $keys = $lists("SELECT INDEX_NAME, COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = $table AND NON_UNIQUE = 0 ORDER BY INDEX_NAME, SEQ_IN_INDEX");
        $names = array_map(self::name(...), $dropped[1]);
        $left = array_diff_key($keys, array_flip(array_map('strtolower', $names)));
        foreach ($names as $name) {
            $columns = $keys[strtolower($name)] ?? null;
            if ($columns !== null && in_array($columns, $needed, true) && !in_array($columns, $left, true)) {
                throw new QueryException("Cannot drop index '$name': needed in a foreign key constraint", 'HY000', 1553);
            }
        }
    }

    /** SQLite accepts a missing parent until a row uses the key. Check the actual constraints before committing. */
    private function addForeignKey(\WP_MySQL_On_SQLite $translator, string $verb, string $sql, string $skeleton, string $table): Result
    {
        $name = $this->pdo->quote($table);
        $parents = fn (): array => $this->pdo->query(
            "SELECT \"table\", COUNT(DISTINCT id) FROM pragma_foreign_key_list($name, 'main') GROUP BY \"table\"",
        )->fetchAll(\PDO::FETCH_KEY_PAIR);
        $orphans = fn (): int => (int) $this->pdo->query("SELECT COUNT(*) FROM pragma_foreign_key_check($name)")->fetchColumn();

        return self::atomically($translator, function () use ($translator, $verb, $sql, $skeleton, $table, $parents, $orphans): Result {
            $known = $parents();
            if ($verb === 'ALTER') {
                $before = $orphans();
                $this->resize($translator, $sql, $table);
                $result = Result::done();
            } else {
                $result = $this->change($translator, $verb, $sql, $skeleton);
            }
            foreach ($parents() as $parent => $count) {
                if ($count > ($known[$parent] ?? 0) && !$this->exists((string) $parent, false)) {
                    throw new QueryException("Failed to open the referenced table '$parent'", 'HY000', 1824);
                }
            }
            if (isset($before) && $orphans() > $before) {
                throw new QueryException('Cannot add or update a child row: a foreign key constraint fails', '23000', 1452);
            }

            return $result;
        });
    }

    /**
     * Writes tables again with the collations of MySQL, or with the ones of the release, each one in a transaction of
     * its own: see Engine::migrateCollations().
     *
     * The translator writes a table from what it knows of it. What was made through the PDO or by another program
     * would go without a word, so what the table had is looked for before its transaction ends. So are the rows that
     * reference it, because a foreign key compares with the collation of the table it points at.
     *
     * @param list<string> $tables
     *
     * @throws QueryException When a table would lose something, or cannot be written. It is as it was then.
     */
    public function writeAgain(\WP_MySQL_On_SQLite $translator, string $database, array $tables, bool $mysql): void
    {
        $foreignKeys = (int) $this->foreignKeysAreOn();
        $children = [];
        foreach ($this->pdo->query("SELECT DISTINCT k.\"table\", m.name FROM sqlite_master m, pragma_foreign_key_list(m.name, 'main') k WHERE m.type = 'table'")->fetchAll(\PDO::FETCH_NUM) as [$parent, $child]) {
            $children[strtolower($parent)][] = $child;
        }
        $this->pdo->exec('PRAGMA foreign_keys = OFF');
        try {
            foreach ($tables as $table) {
                self::atomically($translator, fn () => Collations::writing($mysql, fn () => $this->writeOneAgain($translator, $database, $table, $children[strtolower($table)] ?? [])));
            }
        } finally {
            $this->pdo->exec('PRAGMA foreign_keys = ' . $foreignKeys);
        }
    }

    /** @param list<string> $children The tables that reference it. */
    private function writeOneAgain(\WP_MySQL_On_SQLite $translator, string $database, string $table, array $children): void
    {
        $asItWas = "Table '" . $table . "' is as it was, with its collations: ";
        [$parts, $orphans] = [$this->parts($table), $this->orphans($children)];
        foreach ($translator->query('OPTIMIZE TABLE ' . self::quote($database) . '.' . self::quote($table))->fetchAll(\PDO::FETCH_NUM) as [, , $type, $text]) {
            if ($type === 'Error') {
                throw new QueryException($asItWas . $text);
            }
        }
        $lost = array_keys(array_diff_assoc($parts, $this->parts($table)));
        if ($lost !== []) {
            $lost = array_unique(array_map(static fn (string $part): string => str_starts_with($part, 'CHECK(') ? 'CHECK' : $part, $lost));
            throw new QueryException($asItWas . 'it has something that no statement of MySQL made here, and would lose it: ' . implode(', ', $lost));
        }
        $lost = array_values(array_diff($this->orphans($children), $orphans));
        if ($lost !== []) {
            throw new QueryException($asItWas . $lost[0] . '. Write the text as it is there and migrate again.', '23000', 1452);
        }
    }

    /**
     * The rows of some tables that reference a row that is not there, each one with its foreign key.
     *
     * @param list<string> $tables
     *
     * @return list<string>
     */
    private function orphans(array $tables): array
    {
        $orphans = [];
        foreach ($tables as $table) {
            $name = $this->pdo->quote($table);
            try {
                array_push($orphans, ...$this->pdo->query("SELECT 'the row of ''' || o.\"table\" || ''' with rowid ' || o.rowid || ' would not find what it references in ''' || o.parent"
                    . " || ''' with (' || (SELECT group_concat(\"from\", ', ') FROM pragma_foreign_key_list($name, 'main') WHERE id = o.fkid) || ')' FROM pragma_foreign_key_check($name, 'main') o")->fetchAll(\PDO::FETCH_COLUMN));
            } catch (\PDOException $e) {
                // A key whose parent is not unique. SQLite refuses every write to the table for it, so it reaches no row.
                if (!str_contains($e->getMessage(), 'foreign key mismatch')) {
                    throw $e;
                }
            }
        }

        return $orphans;
    }

    /**
     * How many a table has of each thing that only is there afterwards if the translator knows of it: its indexes and
     * its triggers by name, its checks by expression and its foreign keys. An index with no definition is a key inside
     * the table, which the translator writes as an index with a name.
     *
     * @return array<string, int>
     */
    private function parts(string $table): array
    {
        $name = $this->pdo->quote($table) . ' COLLATE NOCASE';
        $objects = $this->pdo->query("SELECT type || ' ' || name FROM sqlite_master WHERE type IN ('index', 'trigger') AND sql IS NOT NULL AND tbl_name = " . $name . ' ORDER BY 1')->fetchAll(\PDO::FETCH_COLUMN);
        $definition = (string) $this->pdo->query("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = " . $name)->fetchColumn();

        return array_count_values(array_merge($objects, self::constraints($table, $definition)));
    }

    /** @return list<string> Keep quoted values distinct, without their parentheses, when comparing CHECKs. */
    private static function constraints(string $table, string $definition): array
    {
        $plain = preg_replace_callback(
            '~(--[^\n]*|/\*.*?\*/)|"((?:[^"]++|"")*+)"|\'(?:[^\']++|\'\')*+\'|`(?:[^`]++|``)*+`|\[[^\]]*\]~s',
            static function (array $token): string {
                // RENAME COLUMN changes backticks to double quotes in the saved definition.
                if (isset($token[2])) {
                    $token[0] = sprintf('`%s`', strtr($token[2], ['""' => '"', '`' => '``']));
                } elseif (isset($token[1])) {
                    return ' ';
                }

                return sprintf('#%s#', bin2hex($token[0]));
            },
            $definition,
        );
        if ($plain === null || preg_match_all('~\bREFERENCES\b|\bCHECK\s*(\((?:[^()]++|(?1))*+\))~i', $plain, $constraints, PREG_SET_ORDER) === false) {
            throw new QueryException("Cannot read the constraints of table '$table'.");
        }
        return array_map(static fn (array $constraint): string => isset($constraint[1]) ? 'CHECK' . $constraint[1] : 'REFERENCES', $constraints);
    }

    /**
     * All of them or none, like MySQL: the names are checked before the first one changes.
     *
     * @param list<array{0: string, 1: string, 2: string}> $pairs The names, at 1 and 2.
     */
    private function renameTables(\WP_MySQL_On_SQLite $translator, array $pairs): Result
    {
        $names = array_map('strtolower', array_map('strval', $translator->query('SHOW TABLES')->fetchAll(\PDO::FETCH_COLUMN)));
        $tables = array_fill_keys($names, true);
        foreach ($pairs as [, $from, $to]) {
            [$from, $to] = [self::name($from), self::name($to)];
            if (!isset($tables[strtolower($from)])) {
                throw new QueryException("Table '" . $from . "' doesn't exist", '42S02', 1146);
            }
            unset($tables[strtolower($from)]);
            if (isset($tables[strtolower($to)])) {
                throw new QueryException("Table '" . $to . "' already exists", '42S01', 1050);
            }
            $tables[strtolower($to)] = true;
        }
        self::atomically($translator, function () use ($translator, $pairs): void {
            foreach ($pairs as [, $from, $to]) {
                $this->renameTable($translator, self::name($from), self::name($to));
            }
        });

        return Result::done();
    }

    /**
     * Rename a table with what the translator does support: recreate it from its own
     * definition, move the rows inside SQLite, and drop the original.
     *
     * A constraint name is unique in the database, so the ones of this table are added once
     * the original is gone; and the tables that reference it are pointed at the new name.
     */
    private function renameTable(\WP_MySQL_On_SQLite $translator, string $from, string $to): void
    {
        $definition = self::definition($translator, $from);
        $own = self::foreignKeys($definition, $from, $to);

        // With the collations that it has, and not the ones that this connection gives to a new table.
        Collations::writing(Collations::isMysql($this->pdo, $from), static fn () => $translator->query('CREATE TABLE `' . $to . '`' . self::body($definition)));
        $this->pdo->exec('INSERT INTO `' . $to . '` SELECT * FROM `' . $from . '`');
        $children = array_diff(array_unique(array_column($this->references($translator, $from), 1)), [$from]);
        foreach ($children as $table) {
            foreach (self::foreignKeys(self::definition($translator, $table), $from, $to) as $name => $constraint) {
                $translator->query('ALTER TABLE `' . $table . '` DROP FOREIGN KEY `' . $name . '`');
                $translator->query('ALTER TABLE `' . $table . '` ADD ' . $constraint);
            }
        }
        $translator->query('DROP TABLE `' . $from . '`');
        foreach ($own as $constraint) {
            $translator->query('ALTER TABLE `' . $to . '` ADD ' . $constraint);
        }
    }

    /** Nothing references a temporary table, and it may hide another one with the same name. */
    private function renameTemporaryTable(\WP_MySQL_On_SQLite $translator, string $from, string $to): Result
    {
        if ($this->exists($to, true)) {
            throw new QueryException("Table '" . $to . "' already exists", '42S01', 1050);
        }
        $create = 'CREATE TEMPORARY TABLE ' . self::quote($to) . self::body(self::definition($translator, $from));
        self::atomically($translator, function () use ($translator, $create, $from, $to): void {
            Collations::writing(Collations::isMysql($this->pdo, $from, true), static fn () => $translator->query($create));
            $this->pdo->exec('INSERT INTO temp.' . self::quote($to) . ' SELECT * FROM temp.' . self::quote($from));
            $translator->query('DROP TEMPORARY TABLE ' . self::quote($from));
        });

        return Result::done();
    }

    /**
     * SQLite renames the column in place, with its rows, indexes and foreign keys. The
     * translator keeps the name in its own tables too.
     */
    private function renameColumn(\WP_MySQL_On_SQLite $translator, string $qualified, string $from, string $to): Result
    {
        $table = self::name($qualified);
        $database = (string) $translator->query('SELECT DATABASE()')->fetchColumn();
        if (strcasecmp($database, 'information_schema') === 0) {
            throw new QueryException("Access denied to database 'information_schema'", '42000', 1044);
        }
        if (preg_match('~^(`(?:[^`]|``)+`|[^`.\s]+)\s*\.~', $qualified, $match) === 1 && strcasecmp(self::name($match[1]), $database) !== 0) {
            throw new QueryException("Unknown database '" . self::name($match[1]) . "'", '42000', 1049);
        }
        $temporary = $this->exists($table, true);
        // The translator keeps its records in tables with this prefix.
        if (stripos($table, '_wp_sqlite_') === 0 || (!$temporary && !$this->exists($table, false))) {
            throw new QueryException("Table '" . $database . '.' . $table . "' doesn't exist", '42S02', 1146);
        }
        $schema = $temporary ? 'temp' : 'main';
        $columns = $this->pdo->query('SELECT LOWER(name) FROM pragma_table_info(' . $this->pdo->quote($table) . ", '$schema')")->fetchAll(\PDO::FETCH_COLUMN);
        if (!in_array(strtolower($from), $columns, true)) {
            throw new QueryException("Unknown column '" . $from . "' in '" . $table . "'", '42S22', 1054);
        }
        if (strcasecmp($from, $to) !== 0 && in_array(strtolower($to), $columns, true)) {
            throw new QueryException("Duplicate column name '" . $to . "'", '42S21', 1060);
        }

        // Newer versions of SQLite refuse them too: a column with such a name hides the row number.
        if (in_array(strtolower($to), ['rowid', '_rowid_', 'oid'], true)) {
            throw new QueryException("A column cannot be renamed to '$to' in SQLite", '42000', 1235);
        }

        $records = $schema . '._wp_sqlite_mysql_information_schema_' . ($temporary ? 'tmp_' : '');
        [$t, $old, $new] = array_map($this->pdo->quote(...), [$table, $from, $to]);
        foreach ($this->checks($table, $temporary, false) as $name => $clause) {
            if (strcasecmp($from, $to) !== 0 && in_array(strtolower($from), self::columnsIn($clause), true)) {
                throw new QueryException("Check constraint '$name' uses column '$from', hence column cannot be dropped or renamed.", 'HY000', 3959);
            }
        }

        $this->pdo->exec('SAVEPOINT rename_column');
        try {
            $this->pdo->exec("ALTER TABLE $schema." . self::quote($table) . ' RENAME COLUMN ' . self::quote($from) . ' TO ' . self::quote($to));
            foreach (['columns', 'statistics', 'key_column_usage'] as $record) {
                $this->pdo->exec("UPDATE $records$record SET column_name = $new WHERE table_name = $t AND column_name = $old");
            }
            $this->pdo->exec("UPDATE {$records}key_column_usage SET referenced_column_name = $new WHERE referenced_table_name = $t AND referenced_column_name = $old");
        } catch (\PDOException $e) {
            $this->pdo->exec('ROLLBACK TO rename_column');
            throw $e;
        } finally {
            $this->pdo->exec('RELEASE rename_column');
        }

        return Result::done();
    }

    /** @return list<string> The names in an expression, in lower case. Not the strings, nor the functions. */
    private static function columnsIn(string $expression): array
    {
        preg_match_all('~\'(?:[^\'\\\\]|\\\\.)*+\'|"(?:[^"\\\\]|\\\\.)*+"|(`(?:[^`]|``)++`|(?<![\w$\x80-\xff])[\w$\x80-\xff]++(?!\s*\())~s', $expression, $names);

        return array_map(static fn (string $name): string => strtolower(self::name($name)), array_values(array_filter($names[1], static fn (string $name): bool => $name !== '')));
    }

    /**
     * CREATE TABLE ... LIKE, which copies a definition, and CREATE TABLE ... SELECT, which
     * copies rows. The translator rejects the first, and leaves out the rows of the second
     * without a word when the statement also lists columns.
     *
     * @return Result|null Null when the statement is neither of them.
     */
    private function copyTable(\WP_MySQL_On_SQLite $translator, string $sql): ?Result
    {
        $parser = $translator->create_parser($sql);
        $parser->next_query();
        $create = $parser->get_query_ast()?->get_first_descendant_node('createTable');
        $name = $create?->get_first_child_node('tableName');
        $model = $create?->get_first_child_node('tableRef');
        $select = $create?->get_first_child_node('duplicateAsQueryExpression');
        if ($name === null || ($model === null && $select === null)) {
            return null;
        }

        $text = static fn (\WP_Parser_Node $node): string => substr($sql, $node->get_start(), $node->get_length());
        $temporary = $create->has_child_token(\WP_MySQL_Lexer::TEMPORARY_SYMBOL);
        if ($create->has_child_node('ifNotExists') && $this->exists(self::name($text($name)), $temporary)) {
            return Result::done();
        }
        if ($model !== null) {
            $definition = self::definition($translator, self::name($text($model)));
            $translator->query(substr($sql, 0, $name->get_start() + $name->get_length())
                . preg_replace('~^(\) ENGINE=\w+) AUTO_INCREMENT=\d+~m', '$1', self::body($definition)));

            return Result::done();
        }

        $query = $text(self::withoutParentheses($select->get_first_child_node()));
        $rows = $translator->query(($this->rewrite)($query));
        $columns = $this->columns($translator, $rows);
        $elements = $create->get_first_child_node('tableElementList');
        $defined = array_map(
            static fn (\WP_Parser_Node $column): string => strtolower(self::name($text($column->get_first_child_node()))),
            $elements?->get_descendant_nodes('columnDefinition') ?? [],
        );
        $new = [];
        foreach ($columns as $column => $type) {
            if (!in_array(strtolower((string) $column), $defined, true)) {
                $new[] = self::quote((string) $column) . ' ' . $type;
            }
        }
        // The new ones go after the ones the statement lists.
        $at = ($elements ?? $name)->get_start() + ($elements ?? $name)->get_length();
        $list = implode(', ', $new);
        $list = match (true) {
            $elements === null => ' (' . $list . ') ',
            $new === [] => '',
            default => ', ' . $list,
        };
        $translator->query(substr($sql, 0, $at) . $list . substr($sql, $at, $select->get_start() - $at));

        $verb = match (true) {
            $select->has_child_token(\WP_MySQL_Lexer::IGNORE_SYMBOL) => 'INSERT IGNORE',
            $select->has_child_token(\WP_MySQL_Lexer::REPLACE_SYMBOL) => 'REPLACE',
            default => 'INSERT',
        };
        $list = implode(', ', array_map(static fn (int|string $column): string => self::quote((string) $column), array_keys($columns)));
        try {
            return Result::done(($this->run)($verb . ' INTO ' . $text($name) . ' (' . $list . ') ' . $query)->affectedRows);
        } catch (QueryException $e) {
            $translator->query('DROP ' . ($temporary ? 'TEMPORARY ' : '') . 'TABLE ' . $text($name));
            throw $e;
        }
    }

    /** SQLite does not take a query with parentheses around it. */
    private static function withoutParentheses(\WP_Parser_Node $query): \WP_Parser_Node
    {
        $inner = $query->get_first_descendant_node('queryExpressionParens');
        if ($inner === null || $inner->get_start() !== $query->get_start() || $inner->get_length() !== $query->get_length()) {
            return $query;
        }

        return self::withoutParentheses($inner->get_first_child_node());
    }

    /**
     * The columns of a query, each with a type to store it: the one of the table it comes
     * from or, for an expression, one that fits all its values.
     *
     * @return array<string, string>
     */
    private function columns(\WP_MySQL_On_SQLite $translator, \PDOStatement $rows): array
    {
        $columns = [];
        $values = $rows->fetchAll(\PDO::FETCH_NUM);
        for ($i = 0, $count = $rows->columnCount(); $i < $count; ++$i) {
            $meta = $rows->getColumnMeta($i);
            if (isset($columns[$meta['name']])) {
                throw new QueryException("Duplicate column name '" . $meta['name'] . "'", '42S21', 1060);
            }
            $columns[$meta['name']] = $this->declaredType($translator, (string) ($meta['mysqli:orgtable'] ?? ''), (string) ($meta['mysqli:orgname'] ?? ''))
                ?? self::typeOf(array_column($values, $i));
        }

        return $columns;
    }

    private function declaredType(\WP_MySQL_On_SQLite $translator, string $table, string $column): ?string
    {
        if ($table === '') {
            return null;
        }
        $found = $translator->query(
            'SELECT COLUMN_TYPE, COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()'
            . ' AND TABLE_NAME = ' . $this->pdo->quote($table) . ' AND COLUMN_NAME = ' . $this->pdo->quote($column),
        )->fetch(\PDO::FETCH_NUM);
        if ($found === false) {
            return null;
        }

        return $found[0] . ($found[1] === null ? '' : ' COLLATE ' . $found[1]);
    }

    /** @param list<mixed> $values */
    private static function typeOf(array $values): string
    {
        $type = null;
        foreach ($values as $value) {
            if (is_string($value)) {
                return 'LONGTEXT';
            }
            if (is_float($value)) {
                $type = 'DOUBLE';
            } elseif ($value !== null) {
                $type ??= 'BIGINT';
            }
        }

        return $type ?? 'LONGTEXT';
    }

    public function exists(string $table, bool $temporary): bool
    {
        return $this->pdo->query(
            'SELECT 1 FROM ' . ($temporary ? 'sqlite_temp_master' : 'sqlite_master')
            . " WHERE type = 'table' AND name = " . $this->pdo->quote($table) . ' COLLATE NOCASE',
        )->fetchColumn() !== false;
    }

    private static function definition(\WP_MySQL_On_SQLite $translator, string $table): string
    {
        $row = $translator->query('SHOW CREATE TABLE ' . self::quote($table))->fetch(\PDO::FETCH_NUM);
        if ($row === false) {
            throw new QueryException("Table '" . $table . "' doesn't exist", '42S02', 1146);
        }

        return (string) $row[1];
    }

    /** What follows the name in SHOW CREATE TABLE, without the foreign keys. */
    private static function body(string $definition): string
    {
        return (string) preg_replace([self::FOREIGN_KEY, '~^CREATE (?:TEMPORARY )?TABLE `(?:[^`]|``)+`~'], '', $definition);
    }

    /**
     * The foreign keys in what SHOW CREATE TABLE printed, with the references to one table
     * pointed at another.
     *
     * @return array<string, string> The constraint clauses, by constraint name.
     */
    private static function foreignKeys(string $definition, string $from, string $to): array
    {
        preg_match_all(self::FOREIGN_KEY, $definition, $matches, PREG_SET_ORDER);
        $constraints = [];
        foreach ($matches as $match) {
            $constraints[$match[2]] = str_ireplace(' REFERENCES `' . $from . '` ', ' REFERENCES `' . $to . '` ', $match[1]);
        }

        return $constraints;
    }

    /**
     * The foreign keys that point at a table: the name of each one, and of the table it is in.
     *
     * @return list<array{string, string}>
     */
    private function references(\WP_MySQL_On_SQLite $translator, string $table): array
    {
        return $translator->query(
            'SELECT CONSTRAINT_NAME, TABLE_NAME FROM information_schema.REFERENTIAL_CONSTRAINTS'
            . ' WHERE CONSTRAINT_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME = ' . $this->pdo->quote($table),
        )->fetchAll(\PDO::FETCH_NUM);
    }

    /** The plain name in "name", "`name`" or "`database`.`name`". */
    private static function name(string $sql): string
    {
        $name = trim((string) preg_replace('~^\s*(?:`(?:[^`]|``)+`|[^`.]+)\s*\.\s*~', '', $sql));

        return $name[0] === '`' ? str_replace('``', '`', substr($name, 1, -1)) : $name;
    }

    public static function quote(string $name): string
    {
        return '`' . str_replace('`', '``', $name) . '`';
    }
}
