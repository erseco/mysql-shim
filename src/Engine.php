<?php

declare(strict_types=1);

namespace MysqlSqliteBridge;

/**
 * Runs MySQL statements on a SQLite connection.
 *
 * A statement that reads the same in both dialects goes straight to SQLite.
 * Everything else, and anything SQLite rejects, goes to the WordPress
 * MySQL-on-SQLite translator, which shares the connection and is only loaded
 * when first needed.
 */
final class Engine
{
    /** MySQL column types the translator stores without rewriting the value. */
    private const PLAIN_TYPES = [
        'tinyint' => true, 'smallint' => true, 'mediumint' => true, 'int' => true, 'integer' => true,
        'bigint' => true, 'float' => true, 'double' => true, 'real' => true, 'decimal' => true,
        'varchar' => true, 'tinytext' => true, 'text' => true, 'mediumtext' => true,
        'longtext' => true, 'json' => true, 'enum' => true, 'set' => true,
    ];

    /** The errors after which SQLite may undo the whole transaction: no memory, interrupted, input or output, full disk. */
    private const ENDS_THE_TRANSACTION = [7, 9, 10, 13];

    /** How many statements to remember. A request has a few hundred that are not alike. */
    private const STATEMENTS = 1000;

    private readonly \Closure $translatorFactory;
    private readonly bool $passthrough;
    /** Whether a write counts the rows that it finds, and not only the ones that it changes: CLIENT_FOUND_ROWS. */
    private readonly bool $foundRows;
    /** FOUND_ROWS() reads the previous result, including one returned without the translator. */
    private int|\Closure $selectedRows = 0;
    /** What ROW_COUNT() gives: the rows that the last statement changed. SQLite reads it, so it holds nothing else. */
    private readonly \ArrayObject $counted;
    private readonly ?string $sqlMode;
    private readonly CannedAnswers $canned;
    private ?\WP_MySQL_On_SQLite $translator = null;
    private bool $strict = true;
    private bool $lexical = true;
    private Schema $schema;
    private ?SchemaChanges $changes = null;
    private readonly InsertIds $ids;
    /** A caller-supplied or exposed PDO can outlive the engine with its transaction open. */
    private bool $ownsConnection = false;
    /** SET autocommit = 0 starts a transaction on the first table access. */
    private bool $autocommit = true;
    /** What SET foreign_key_checks asked for inside a transaction, where SQLite cannot change it. */
    private ?bool $foreignKeys = null;
    /** After USE information_schema. SQLite would look for its tables among the ones of the user. */
    private bool $informationSchema = false;
    /** Whether SQLite has the functions of Geometry, which few applications use. */
    private bool $hasGeometry = false;
    /** Whether a write is running. It stays when PHP does not come back from it: see guarded(). */
    private bool $writing = false;
    /** @var array<string, true> The collations that SQLite has asked for. */
    private array $collations = [];
    /** @var array{direct: int, translated: int, canned: int} */
    private array $stats = ['direct' => 0, 'translated' => 0, 'canned' => 0];

    /**
     * @param callable(\PDO): \WP_MySQL_On_SQLite $translatorFactory Builds the translator on the given connection.
     * @param array{passthrough?: bool, found_rows?: bool, sql_mode?: string|null, variables?: array<string, string|int>} $options
     */
    public function __construct(private readonly \PDO $pdo, callable $translatorFactory, array $options = [])
    {
        $this->translatorFactory = $translatorFactory(...);
        // An application may read its options from an INI file, where everything is a text.
        $this->passthrough = (bool) ($options['passthrough'] ?? true);
        // There "false", "off" and "no" are not true.
        $this->foundRows = filter_var($options['found_rows'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $this->counted = $counted = new \ArrayObject(['rows' => 0]);
        Functions::define($pdo, 'row_count', static fn (): int => $counted['rows'], 0, false);
        $this->sqlMode = $options['sql_mode'] ?? null;
        $this->canned = new CannedAnswers($options['variables'] ?? []);
        Functions::define($pdo, 'mysql_store_text', $this->canned->storeText(...), 6, false);
        $this->schema = new Schema($pdo, fn (string $table): array => $this->translator()->query(
            'SELECT COLUMN_NAME, DATA_TYPE, COALESCE(NUMERIC_SCALE, DATETIME_PRECISION), EXTRA FROM information_schema.columns'
            . ' WHERE table_schema = DATABASE() AND table_name = ' . $this->pdo->quote($table) . ' ORDER BY ORDINAL_POSITION',
        )->fetchAll(\PDO::FETCH_NUM), $this->parse(...), $this->value(...));
        $this->schema->connectionCollation = 'utf8mb4_general_ci';
        // Until the translator is loaded and tells.
        $this->schema->zeroInDate = $this->sqlMode !== null && preg_match('~\b(?:NO_ZERO_IN_DATE|TRADITIONAL|DEFAULT)\b~i', $this->sqlMode) !== 1;
        $this->lexical = $this->sqlMode === null || preg_match('~\b(?:ANSI_QUOTES|PIPES_AS_CONCAT|ANSI)\b~i', $this->sqlMode) !== 1;
        $this->ids = new InsertIds($pdo, $this->schema);
    }

    private function changes(): SchemaChanges
    {
        return $this->changes ??= new SchemaChanges(
            $this->pdo,
            $this->fill(...),
            fn (string $sql): string => $this->lexical ? Rewriter::rewrite($sql, SqlScanner::scan($sql), $this->schema) : $sql,
        );
    }

    /**
     * Open a SQLite database file and prepare it for MySQL statements.
     *
     * @param array{translator?: string, database?: string, mysql_version?: int, pragmas?: list<string>, mysql_collations?: bool,
     *              passthrough?: bool, found_rows?: bool, sql_mode?: string|null, variables?: array<string, string|int>} $options
     *        "translator" is the path of the translator's load.php; by default, translator/load.php next to src/.
     *        "mysql_version" is the version to emulate, as an integer (80400 is 8.4.0).
     *        "mysql_collations" gives the text columns of the tables that this connection creates the collation that
     *        they have in MySQL, and not NOCASE: see Collations::mysql() and migrateCollations().
     *        "found_rows" makes a write count the rows that it finds, as CLIENT_FOUND_ROWS and PDO::MYSQL_ATTR_FOUND_ROWS
     *        do, and not only the ones that it changes.
     */
    public static function open(string $path, array $options = []): self
    {
        // Installed layout: the translator sits next to src/.
        $loader = $options['translator'] ?? dirname(__DIR__) . '/translator/load.php';
        if (!is_string($loader) || !is_file($loader)) {
            throw new \InvalidArgumentException('The "translator" option must be the path of the translator\'s load.php.');
        }
        // Now, and not at the first statement that needs it, when others have already written.
        self::refuseAnotherTranslator($loader);
        $database = $options['database'] ?? 'moodle';
        $version = isset($options['mysql_version']) ? (int) $options['mysql_version'] : null;

        // From PHP 8.4, connect() returns the class that has the methods Functions needs.
        $pdo = method_exists(\PDO::class, 'connect') ? \PDO::connect('sqlite:' . $path) : new \PDO('sqlite:' . $path);
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        foreach ($options['pragmas'] ?? [] as $pragma) {
            $pdo->exec('PRAGMA ' . $pragma);
        }
        // The translator turns this on when it starts; statements that run before that need it too.
        $pdo->exec('PRAGMA foreign_keys = ON');
        // An application may read its options from an INI file, where everything is a text.
        // There "false", "off" and "no" are not true.
        Collations::register($pdo, filter_var($options['mysql_collations'] ?? false, FILTER_VALIDATE_BOOLEAN));
        Functions::register($pdo);

        $factory = static function (\PDO $pdo) use ($loader, $path, $database, $version): \WP_MySQL_On_SQLite {
            require_once $loader;
            self::refuseAnotherTranslator($loader);
            // The translator has its own defaults; keep whatever the connection already uses.
            $journal = strtoupper((string) $pdo->query('PRAGMA journal_mode')->fetchColumn());
            $timeout = (int) $pdo->query('PRAGMA busy_timeout')->fetchColumn();

            return new \WP_MySQL_On_SQLite(
                'mysql-on-sqlite:path=' . $path . ';dbname=' . $database,
                null,
                null,
                ['sqlite_pdo' => $pdo, 'sqlite_journal_mode' => $journal, 'sqlite_busy_timeout' => $timeout] + ($version === null ? [] : ['mysql_version' => $version]),
            );
        };

        $engine = new self($pdo, $factory, $options);
        $engine->ownsConnection = true;
        // A simple name reaches the translator unchanged in the DSN.
        if (preg_match('~^[\w-]+$~D', $database) === 1) {
            $engine->schema->database = $database;
        }

        return $engine;
    }

    /** A loader does nothing when the same classes are there already, and those may not have our fixes. */
    private static function refuseAnotherTranslator(string $loader): void
    {
        $loaded = defined('WP_MYSQL_ON_SQLITE_LOADER_PATH') ? constant('WP_MYSQL_ON_SQLITE_LOADER_PATH') : $loader;
        if (realpath($loaded) !== realpath($loader)) {
            throw new \LogicException('Another copy of the translator is loaded: ' . $loaded);
        }
    }

    public function __destruct()
    {
        if ($this->ownsConnection && $this->translator?->inTransaction()) {
            try {
                $this->ids->rollback($this->translator, 'ROLLBACK');
            } catch (\PDOException) {
                // Closing SQLite still rolls back the rows if the counter could not be saved.
            }
        }
        Statistics::refresh($this->pdo);
    }

    /**
     * @throws QueryException When the statement fails.
     */
    public function query(string $sql): Result
    {
        // What ROW_COUNT() gives after rows, and after an error.
        $counted = -1;
        try {
            $result = $this->answer(self::withoutVersion($sql));
            $counted = $result->hasRows ? -1 : $result->affectedRows;
            if ($result->hasRows) {
                $this->selectedRows = $this->translator->shim_total ?? count($result->rows);
            }

            return $result;
        } catch (QueryException|\PDOException $e) {
            $error = $e instanceof QueryException ? $e : QueryException::from($e);
            $this->canned->failed($error);
            throw $error;
        } finally {
            $this->counted['rows'] = $counted;
            $this->endSearches();
        }
    }

    /** Consume a SELECT once, on this connection, without retaining its rows. */
    public function cursor(string $sql): Cursor
    {
        $scan = SqlScanner::scan($sql);
        if (Schema::describes($scan->skeleton)) {
            throw new QueryException('Metadata answers cannot be streamed', 'HY000', 1235);
        }
        $result = $this->stream($sql, $scan);
        if (!$result instanceof Cursor) {
            throw new QueryException('This SELECT cannot be streamed', 'HY000', 1235);
        }

        return $result;
    }

    /** A cursor for one SELECT, or its Result when the engine has the answer: LAST_INSERT_ID() and the metadata. */
    public function select(string $sql): Cursor|Result
    {
        return $this->stream($sql, SqlScanner::scan($sql));
    }

    private function stream(string $sql, ScannedSql $scan): Cursor|Result
    {
        if (preg_match('~^\s*SELECT\b~i', $scan->skeleton) !== 1 || (str_contains($sql, ';') && count(SqlScanner::split($sql)) !== 1)) {
            throw new QueryException('A cursor requires one SELECT statement', '42000', 1235);
        }
        try {
            $answer = $this->answer($sql, $scan);
            $this->selectedRows = $this->translator->shim_total ?? ($answer instanceof Cursor ? $answer->rowCounter() : count($answer->rows));
            if ($answer instanceof Cursor) {
                // It is read while other statements run: what its searches find lives as long as it.
                $this->endSearches($answer);
            }

            return $answer;
        } catch (\PDOException $error) {
            throw QueryException::from($error);
        } finally {
            $this->counted['rows'] = -1;
            $this->endSearches();
        }
    }

    /** What the searches of a statement found is not kept when it ends, or when its cursor does. */
    private function endSearches(?Cursor $cursor = null): void
    {
        [$searches, $this->schema->searches] = [$this->schema->searches, []];
        if ($searches === []) {
            // Most statements have none, and then the class is not loaded.
            return;
        }
        if ($cursor === null) {
            FullText::forget($this->pdo, $searches);
        } else {
            $pdo = $this->pdo;
            $cursor->atEnd = static fn () => FullText::forget($pdo, $searches);
        }
    }

    private function answer(string $sql, ?ScannedSql $select = null): Result|Cursor
    {
        if (isset($this->translator->shim_total)) {
            $this->translator->shim_total = null;
        }
        if ($this->writing) {
            // PHP did not come back from a write, and this is what runs at shutdown. What the write left is not whole.
            $this->writing = false;
            $this->endLostTransaction();
        }
        $this->ids->start();
        $this->schema->now = null;
        // SQLite substitutes NULL for an unbound marker, even in a DELETE.
        if (str_contains($sql, '?') && !$this->markersAreQuoted($sql)) {
            throw new QueryException('Invalid SQL or unbound parameter marker', '42000', 1064);
        }
        $scan = $select ?? SqlScanner::scan($sql);
        if (trim($scan->skeleton, " \t\r\n;") === '') {
            return self::nothing($sql);
        }

        $answer = $this->canned->answer($sql, $scan);
        if ($answer !== null) {
            ++$this->stats['canned'];

            return $answer;
        }
        if (preg_match('~^\s*SELECT\s+(LAST_INSERT_ID\(\))(?:\s+(?:AS\s+)?`?(\w+)`?)?\s*;?\s*$~iD', $scan->skeleton, $match) === 1) {
            ++$this->stats['canned'];

            return Result::rows([$match[2] ?? $match[1]], [[$this->ids->last()]]);
        }

        if (!$this->autocommit) {
            $this->beginTransaction($sql, $scan->skeleton);
        }

        if (Schema::describes($scan->skeleton)) {
            $known = true;
            $answer = $this->schema->remember($sql, function () use ($sql, $scan, &$known): Result {
                $known = false;
                if ($this->passthrough && $this->lexical && !$this->informationSchema) {
                    $description = $this->schema->description($scan);
                    if ($description !== null) {
                        ++$this->stats['direct'];

                        return $description;
                    }
                }

                return $this->run($sql, $scan);
            });
            $this->stats['canned'] += (int) $known;

            return $answer;
        }

        if ($select !== null) {
            return $this->run($sql, $scan, true);
        }

        // The rewriter validates date literals before the translator sees the statement.
        $previous = ColumnLimits::$forgiven;
        ColumnLimits::$forgiven = match (true) {
            stripos($scan->skeleton, 'IGNORE') !== false && $this->ignores($scan->skeleton) => ColumnLimits::EVERYTHING,
            // A retry cannot undo changes to named locks. Handle trailing spaces on the first attempt.
            stripos($scan->skeleton, '_LOCK') !== false && preg_match('~\b(?:GET_LOCK|RELEASE_LOCK|RELEASE_ALL_LOCKS)\s*\(~i', $scan->skeleton) === 1 => ColumnLimits::SPACES,
            default => null,
        };
        $before = $this->lexical && preg_match('~^\s*INSERT\b~i', $scan->skeleton) === 1 ? (int) $this->pdo->lastInsertId() : null;
        try {
            return $this->run($sql, $scan);
        } catch (QueryException $error) {
            if ($before !== null && ($error->errno === 1062 || $error->errno === 1406)) {
                $this->ids->refused($scan, $before, $error->errno);
            }
            throw $error;
        } finally {
            ColumnLimits::$forgiven = $previous;
        }
    }

    private function run(string $sql, ScannedSql $scan, bool $stream = false): Result|Cursor
    {
        [$original, $originalScan, $doubles, $isPlain, $kind, $scales] = [$sql, $scan, [], false, '', []];
        // ANSI modes only change how the scanner reads a double quote or a pair of pipes.
        if ($this->lexical || (preg_match('~^\s*SELECT\b~i', $scan->skeleton) === 1
            && (!str_contains($sql, '"') || !$this->translator()->is_sql_mode_active('ANSI_QUOTES'))
            && (!str_contains($scan->skeleton, '||') || !$this->translator()->is_sql_mode_active('PIPES_AS_CONCAT')))) {
            // An application sends a few statements again and again, with other values.
            $shape = $this->schema->refresh() && $this->lexical ? Rewriter::shape($scan) : null;
            [$kind, $doubles, $scales, $special] = $this->schema->plain[$shape ?? ''] ?? [null, [], [], []];
            if ($kind === null) {
                $sql = $this->rewrite($original, $scan, false, $doubles, $isPlain, $scales);
                if ($sql !== $original) {
                    // A rewritten COLLATE must still make the original name available on the connection.
                    Collations::learnNames($this->pdo, $scan, $this->collations);
                    $scan = SqlScanner::scan($sql);
                }
                $kind = $this->passthrough && $this->lexical && $originalScan->sqlite !== null ? $this->directKind($scan, $special) : '';
                if ($isPlain && $shape !== null && $this->schema->isKnown) {
                    if (count($this->schema->plain) >= self::STATEMENTS) {
                        // The ones of an import, which do not come back, must not keep the others out.
                        $this->schema->plain = [];
                    }
                    $this->schema->plain[$shape] = [$kind, $doubles, $scales, $special];
                }
            }
            // Session stores often need only reads and one upsert on a freshly opened connection.
            if ($kind === '' && $this->passthrough && $this->ownsConnection && $this->translator === null
                && $this->sqlMode === null && $scan->sqlite !== null && stripos($scan->skeleton, 'DUPLICATE') !== false) {
                $kind = PassthroughPolicy::UPSERT;
            }
        }

        if ($kind !== '' && !$this->informationSchema && ($special === [] || PassthroughPolicy::storesAsWritten($kind, $scan, $special))) {
            try {
                $result = $this->runDirectly($kind, $sql, $scan, $doubles, $stream, $scales);
                if ($result !== null) {
                    ++$this->stats['direct'];

                    return $result;
                }
            } catch (\PDOException $e) {
                // An earlier row of a failed REPLACE may already have counted a deletion.
                $this->ids->start();
                if (Collations::learn($this->pdo, $e->getMessage(), $this->collations)) {
                    return $this->run($original, $originalScan, $stream);
                }
                // SQLite undoes a failed statement. The translator gives the MySQL verdict.
                if (in_array($e->errorInfo[1] ?? null, self::ENDS_THE_TRANSACTION, true)) {
                    $this->endLostTransaction();
                    throw $e;
                }
            }
        }

        if ($stream) {
            // The translator prepares and executes in one call. Even a missing collation
            // can come from a nested query in a function that has already run.
            if ((!$this->lexical && !$this->schema->refresh()) || !$this->schema->collationsKnown) {
                Collations::learnAll($this->pdo, $this->collations);
                $this->schema->collationsKnown = true;
            }
            Collations::learnNames($this->pdo, $scan, $this->collations);

            return $this->translate($sql, $scan, $doubles, true, $scales);
        }

        try {
            return $this->translate($sql, $scan, $doubles, false, $scales);
        } catch (QueryException $e) {
            if (Collations::learn($this->pdo, $e->getMessage(), $this->collations)) {
                // The first time does not count.
                --$this->stats['translated'];
                $this->ids->start();

                return $this->run($original, $originalScan);
            }
            if ($e->errno === 1406 && ColumnLimits::$forgiven === null && preg_match('~^\s*(?:INSERT|REPLACE|UPDATE|WITH)\b~i', $scan->skeleton) === 1) {
                // A column refused a text that is too long. MySQL takes it when only the spaces at its end are too
                // many: the translator cuts them this time. The first time does not count.
                --$this->stats['translated'];
                $this->ids->start();
                ColumnLimits::$forgiven = ColumnLimits::SPACES;

                return $this->translate($sql, $scan, $doubles, false);
            }
            if (!$this->lexical || !str_contains($e->getMessage(), 'cannot store REAL value in INTEGER column')) {
                throw $e;
            }
            // MySQL rounds what does not fit an integer column. Few statements need it, so they pay for it.
            $this->ids->start();
            $rounded = $this->rewrite($original, $originalScan, true);

            return $this->translate($rounded, SqlScanner::scan($rounded), [], false);
        }
    }

    /**
     * Rewrites a statement. One that writes has the rows of its full-text searches read first: SQLite may change a row
     * before it asks for the relevance of another one.
     *
     * @param list<bool> $doubles See Rewriter::rewrite().
     */
    private function rewrite(string $sql, ScannedSql $scan, bool $roundIntegers, array &$doubles = [], bool &$isPlain = false, array &$scales = []): string
    {
        if ($scan->sqlite === null && $scan->terminated && str_contains($scan->skeleton, '/*!') && preg_match('~^\s*SELECT\b~i', $scan->skeleton) === 1) {
            $sql = $this->activeSelect($sql);
            $scan = SqlScanner::scan($sql);
        }
        $rewritten = Rewriter::rewrite($sql, $scan, $this->schema, $roundIntegers, $doubles, $isPlain, $scales);
        if ($this->schema->searches !== []) {
            FullText::read($this->pdo, $this->schema->searches);
        }

        return $rewritten;
    }

    /** Use the translator's version and SQL mode to see exactly which expressions a comment adds. */
    private function activeSelect(string $sql): string
    {
        $select = '';
        $end = 0;
        foreach ($this->translator()->create_parser($sql)->get_tokens() as $token) {
            if ($token->id === \WP_MySQL_Lexer::EOF) {
                return $select;
            }
            if ($token->id === \WP_MySQL_Lexer::SEMICOLON_SYMBOL && trim(substr($sql, $token->start + 1)) !== '') {
                return $sql;
            }
            $gap = substr($sql, $end, $token->start - $end);
            // The spaces around an active delimiter are part of an expression's column name.
            if (trim($gap) !== '') {
                $gap = preg_match('~^(\s*)(?:/\*!\d*|\*/)(\s*)$~D', $gap, $spaces) === 1 ? $spaces[1] . $spaces[2] : ' ';
            }
            $select .= ($gap === '' && $token->start > $end ? ' ' : $gap) . $token->get_bytes();
            $end = $token->start + $token->length;
        }

        // The lexer stopped before the end. Never execute a partial statement.
        return $sql;
    }

    /** The tree of a statement, or null when the translator cannot read it. */
    private function parse(string $sql): ?\WP_Parser_Node
    {
        $parser = $this->translator()->create_parser($sql);
        $parser->next_query();

        return $parser->get_query_ast();
    }

    /** What a SELECT of one value gives. It is a part of the statement that runs, and does not count as another one. */
    private function value(string $sql): mixed
    {
        $stats = $this->stats;
        try {
            return $this->run($sql, SqlScanner::scan($sql))->rows[0][0];
        } finally {
            $this->stats = $stats;
        }
    }

    /** Writes the rows of a table that has just been made, and may hide another one. */
    private function fill(string $sql): Result
    {
        $this->schema->forget();
        // This is a write inside another one, which has come back so far.
        $this->writing = false;

        return $this->query($sql);
    }

    /**
     * Whether a statement has the IGNORE with which MySQL cuts to its column the text that it writes. SQLite
     * would leave the row out. The lexer of the translator knows what is a name, and which comments with a
     * version are part of the statement.
     *
     * @param string $skeleton The statement without its string literals.
     */
    private function ignores(string $skeleton): bool
    {
        // Nearly every one is written like this, and an import has thousands of rows after it.
        if (preg_match('~^\s*(?:INSERT|UPDATE)\s+(?:LOW_PRIORITY\s+)?IGNORE\s~i', $skeleton) === 1) {
            return true;
        }
        $before = null;
        foreach ($this->translator()->create_parser($skeleton)->get_tokens() as $token) {
            // Other clauses have the word: IGNORE INDEX, IGNORE 1 LINES.
            if ($token->id === \WP_MySQL_Lexer::IGNORE_SYMBOL && in_array($before, [\WP_MySQL_Lexer::INSERT_SYMBOL, \WP_MySQL_Lexer::UPDATE_SYMBOL, \WP_MySQL_Lexer::LOW_PRIORITY_SYMBOL], true)) {
                return true;
            }
            $before = $token->id;
        }

        return false;
    }

    private function markersAreQuoted(string $sql): bool
    {
        // The MySQL lexer knows which quotes and versioned comments are active.
        // It can stop early on invalid input, leaving an unseen marker in the suffix.
        foreach ($this->translator()->create_parser($sql)->get_tokens() as $token) {
            if ($token->id === \WP_MySQL_Lexer::PARAM_MARKER) {
                return false;
            }
            if ($token->id === \WP_MySQL_Lexer::EOF) {
                return true;
            }
        }

        return false;
    }

    /** A statement that is only for some versions of MySQL, as mysqldump writes them: /*!40101 SET … *\/. */
    private static function withoutVersion(string $sql): string
    {
        return preg_match('~^(?:\s|(?:\#|--(?=\s))[^\n]*\n|/\*(?!!)(?:[^*]++|\*(?!/))*+\*/)*+/\*!(\d{5,6})?((?:[^*]++|\*(?!/))*+)\*/[\s;]*$~D', $sql, $match) === 1 && (int) $match[1] <= 80400 ? $match[2] : $sql;
    }

    public function pdo(): \PDO
    {
        $this->ownsConnection = false;
        // What the application runs there does not come through run(), which gives them when they are asked for.
        Collations::give($this->pdo);

        return $this->pdo;
    }

    /**
     * Writes again the tables whose text columns do not have the collations that "mysql_collations" gives to a new
     * table, so that they have them; or, with false, the ones of release 0.3.0 again, which that release can read.
     * Nothing else changes the collations of a table that exists: not opening the database, nor ALTER TABLE.
     *
     * The collations of MySQL take for one text what NOCASE and BINARY take for two, such as "José" and "jose", or
     * "a" and "a ". So the rows that a unique or primary key would refuse are looked for first, without the index.
     * By default each table has its own transaction. One that fails stays as it was, and so does one
     * that would lose something that was not made with a statement of MySQL, or a row that references it.
     *
     * @param bool $atomic Rebuild all the tables in one transaction so that a failure rolls back every change.
     *
     * @return list<string> The tables that changed.
     *
     * @throws QueryException With number 1062, the table, the key and the two texts, when two rows would be one for
     *                        a key, and with number 1192 inside a transaction. No table has changed then, nor when
     *                        a temporary table hides one of them.
     */
    public function migrateCollations(bool $mysql = true, bool $atomic = false): array
    {
        try {
            // SQLite knows of every transaction. Before PHP 8.4, PDO only knows of the ones that it began.
            $this->pdo->exec('BEGIN');
            $this->pdo->exec('COMMIT');
        } catch (\PDOException $e) {
            throw new QueryException('migrateCollations() does not run inside a transaction: commit it or roll it back first. No table has changed.', 'HY000', 1192, $e);
        }
        $this->writing = true;
        Collations::give($this->pdo);
        try {
            return $this->migrateTables($this->translator(), $mysql, $atomic);
        } catch (\PDOException $e) {
            throw QueryException::from($e);
        } finally {
            $this->writing = false;
        }
    }

    /** @return list<string> The tables that changed. */
    private function migrateTables(\WP_MySQL_On_SQLite $translator, bool $mysql, bool $atomic): array
    {
        // Not query(), which opens a transaction for a statement when autocommit is off.
        $rows = static fn (string $sql): array => $translator->query($sql)->fetchAll(\PDO::FETCH_NUM);
        $tables = $collations = $keys = [];
        // The database of the file, also after USE information_schema.
        $database = '';
        $columns = "SELECT TABLE_NAME, COLUMN_NAME, COLLATION_NAME, TABLE_SCHEMA FROM information_schema.columns WHERE TABLE_SCHEMA <> 'information_schema' AND COLLATION_NAME IS NOT NULL ORDER BY TABLE_NAME";
        foreach ($rows($columns) as [$table, $column, $collation, $database]) {
            $collations[$table] ??= Collations::columns($this->pdo, $table);
            $wanted = Collations::column($mysql, $collation);
            if (isset($collations[$table][$column]) && ' COLLATE ' . $collations[$table][$column] !== $wanted) {
                $tables[$table][$column] = $wanted;
            }
        }
        if ($tables === []) {
            return [];
        }
        // The collations of the release only take for one text what the ones of MySQL take for two after a NUL.
        $unique = "SELECT TABLE_NAME, INDEX_NAME, COLUMN_NAME FROM information_schema.statistics WHERE TABLE_SCHEMA <> 'information_schema' AND NON_UNIQUE = 0 ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX";
        foreach ($mysql ? $rows($unique) : [] as [$table, $key, $column]) {
            $keys[$table][$key][] = $column;
        }
        // PHP makes a number of a table that is called 2024.
        $names = array_map(strval(...), array_keys($tables));
        foreach ($names as $table) {
            if ($this->changes()->exists($table, true)) {
                throw new QueryException("A temporary table hides the table '" . $table . "': drop it, or migrate from another connection. No table has changed.");
            }
            $changed = $tables[$table];
            foreach ($keys[$table] ?? [] as $key => $columns) {
                $quoted = array_map(self::name(...), $columns);
                $compared = array_map(static fn (string $name, string $column): string => $name . ($changed[$column] ?? ''), $quoted, $columns);
                // A key with a NULL refuses no row.
                $pair = $compared === $quoted ? false : $this->pdo->query(
                    'SELECT MIN(rowid), MAX(rowid) FROM ' . self::name($table) . ' WHERE ' . implode(' IS NOT NULL AND ', $quoted) . ' IS NOT NULL'
                    . ' GROUP BY ' . implode(', ', $compared) . ' HAVING COUNT(*) > 1 LIMIT 1',
                )->fetch(\PDO::FETCH_NUM);
                if ($pair !== false) {
                    [$one, $other] = array_map(fn (int $row): string => "'" . implode('-', $this->pdo->query(
                        'SELECT ' . implode(', ', $quoted) . ' FROM ' . self::name($table) . ' WHERE rowid = ' . $row,
                    )->fetch(\PDO::FETCH_NUM)) . "'", $pair);

                    throw new QueryException('Duplicate entry ' . $one . " for key '" . $table . '.' . $key . "': with the collations of MySQL it is the same text as "
                        . $other . '. Change one of the two rows and migrate again. No table has changed.', '23000', 1062);
                }
            }
        }
        // The definition of a table may name a collation that SQLite has not asked for yet.
        Collations::learnAll($this->pdo, $this->collations);
        $this->changes()->writeAgain($translator, $database, $names, $mysql, $atomic);

        return $names;
    }

    private static function name(string $name): string
    {
        return '`' . str_replace('`', '``', $name) . '`';
    }

    public function inTransaction(): bool
    {
        // The translator runs every START TRANSACTION. Before PHP 8.4, PDO does not know of it.
        return $this->translator !== null && $this->translator->inTransaction();
    }

    /** @return array{direct: int, translated: int, canned: int} */
    public function stats(): array
    {
        return $this->stats;
    }

    /** @param array<string, string> $special Columns to check against the actual values, even for a known statement. */
    private function directKind(ScannedSql $scan, array &$special): string
    {
        $kind = PassthroughPolicy::directKind($scan) ?? '';
        $insert = PassthroughPolicy::isInsert($kind);
        if (!$insert && $kind !== PassthroughPolicy::UPDATE) {
            return $kind;
        }

        // The translator casts written values by column type, and by SQL mode.
        $this->translator();
        if (!$this->strict || !$this->lexical) {
            return '';
        }
        $target = PassthroughPolicy::writeTarget($kind, $scan->skeleton);
        // No columns: an unknown table. Let the translator handle it.
        $columns = $target === null ? [] : $this->schema->columns($target['table']);
        $text = [];
        foreach ($columns as $name => $column) {
            if ($kind === PassthroughPolicy::UPDATE && str_contains($column['extra'], 'on update')) {
                return '';
            }
            if ($insert && !in_array($name, $target['columns'], true)) {
                if ($column['scale'] > 0 && ($column['type'] === 'datetime' || $column['type'] === 'timestamp') && str_contains($column['extra'], 'default_generated')) {
                    // SQLite's current timestamp only has whole seconds.
                    return '';
                }
                continue;
            }
            if (!isset(self::PLAIN_TYPES[$column['type']])) {
                // DATETIME(3) needs zeros even at a whole second.
                $special[$name] = $column['scale'] > 0 ? "{$column['type']}({$column['scale']})" : $column['type'];
            } elseif (!$insert && $column['type'] === 'varchar') {
                // A copied value can contain a NUL past which SQLite's CHECK does not count.
                $text[$name] = $column['type'];
            } elseif ($insert && str_contains($column['extra'], 'auto_increment')) {
                $special[$name] = 'auto_increment';
            }
        }

        // The shape tells a literal from a copy. A CHAR still needs its trailing spaces checked each time.
        return $columns === [] || ($text !== [] && !PassthroughPolicy::storesAsWritten($kind, $scan, $text)) ? '' : $kind;
    }

    /**
     * @param list<bool>            $doubles See Result::read().
     * @param list<int|string|null> $scales  See Result::read().
     *
     * @return Result|Cursor|null Null when the translator has to answer.
     */
    private function runDirectly(string $kind, string $sql, ScannedSql $scan, array $doubles, bool $stream, array $scales = []): Result|Cursor|null
    {
        if ($kind === PassthroughPolicy::UPSERT) {
            $upsert = ChangedRows::literalUpsert($scan, $this->schema);
            if ($upsert === null) {
                return null;
            }
            $guard = Collations::areGiven($this->pdo);
            if ($guard) {
                // A connection can open a file with tables of both kinds.
                $target = PassthroughPolicy::writeTarget(PassthroughPolicy::INSERT, $scan->skeleton);
                if ($target === null || !Collations::isMysql($this->pdo, $target['table'])) {
                    return null;
                }
            }
            $write = function () use ($upsert, $scan): \PDOStatement {
                $statement = $this->pdo->prepare($upsert);
                $statement->execute($scan->literals);

                return $statement;
            };
            $statement = $guard ? $this->guarded($write) : $write();

            return Result::done($this->ids->counted($statement->rowCount(), $this->foundRows));
        }
        // Checking the names below can send a statement back to the translator after SQLite
        // has already evaluated its first row. Decide before execution for a one-shot cursor.
        if ($stream && $scan->sqlite !== $sql) {
            return null;
        }
        $names = [];
        // A statement may also name a collation.
        $guard = $kind !== PassthroughPolicy::SELECT && (Collations::areGiven($this->pdo) || ($kind !== PassthroughPolicy::INSERT && stripos($scan->skeleton, 'COLLATE') !== false));
        // MySQL does not count the rows that an UPDATE leaves as they were.
        $changing = $kind === PassthroughPolicy::UPDATE && !$this->foundRows ? ChangedRows::update($scan, $this->schema, !$guard && strlen($sql) <= 4096) : null;
        $integer = is_array($changing) ? $changing : null;
        $sqlite = is_array($changing) ? $changing[0] : PassthroughPolicy::concatenated($changing ?? (string) $scan->sqlite, $names);
        if ($sqlite === null) {
            return null;
        }
        if (str_contains($sqlite, 'mysql_fold(')) {
            $sqlite = PassthroughPolicy::ordered($sqlite, $this->schema);
        }
        if ($stream) {
            // A prepare error can safely fall through to the translator (e.g. HAVING without
            // GROUP BY). Once execute starts, even a failed SELECT may have called user code.
            $statement = $this->pdo->prepare($sqlite);
            try {
                $statement->execute();

                return Result::read($statement, $doubles, $names, true, $scales);
            } catch (\PDOException $error) {
                throw QueryException::from($error);
            }
        }
        if ($kind === PassthroughPolicy::REPLACE) {
            $table = PassthroughPolicy::writeTarget($kind, $scan->skeleton)['table'];
            // REPLACE must roll back its temporary trigger together with the write.
            $rows = $this->guarded(fn () => $this->ids->replace($table, fn () => $this->pdo->query($sqlite)))->rowCount();

            return Result::done($this->ids->counted($rows, $this->foundRows), $this->ids->after($scan, $rows));
        }
        $key = null;
        if ($guard) {
            $statement = $this->guarded(fn () => $this->pdo->query($sqlite));
        } elseif ($integer !== null || ($sqlite === $scan->sqlite && strlen($sqlite) <= 4096
            && (PassthroughPolicy::bindsStrings($kind, $scan) || ($integer = PassthroughPolicy::integerFilter($kind, $scan)) !== null))) {
            $key = $integer[0] ?? $scan->skeleton;
            $statement = $this->schema->prepared[$key] ?? $this->pdo->prepare($key);
            unset($this->schema->prepared[$key]);
            if ($integer !== null) {
                $statement->bindValue(1, $integer[1], \PDO::PARAM_INT);
                foreach ($scan->literals as $i => $value) {
                    $statement->bindValue($i + 2, $value);
                }
            }
            $statement->execute($integer === null ? $scan->literals : null);
        } else {
            $statement = $this->pdo->query($sqlite);
        }
        if ($kind === PassthroughPolicy::SELECT) {
            if ($scan->sqlite !== $sql && !self::hasItsNames($statement, $names, $sql)) {
                return null;
            }

            $result = Result::read($statement, $doubles, $names, false, $scales);
        } else {
            $rows = $statement->rowCount();
            $result = Result::done($rows, $kind === PassthroughPolicy::INSERT ? $this->ids->after($scan, $rows) : $this->ids->given());
        }
        if ($key !== null) {
            if (count($this->schema->prepared) >= 32) {
                $this->schema->prepared = [];
            }
            $this->schema->prepared[$key] = $statement;
        }

        return $result;
    }

    /**
     * Runs a write that may compare two texts in PHP: see Collations::exact(). If PHP does not come back from there,
     * SQLite ends the statement with a wrong answer, and nobody has said yet that it is to be committed. A savepoint is a
     * transaction when there is none.
     *
     * After exit() and the limits of PHP nothing here runs, and the connection undoes the write when it closes. What runs
     * at shutdown may use it before: answer() looks at $writing. The translator has a transaction for each write.
     *
     * @param \Closure(): \PDOStatement $write
     */
    private function guarded(\Closure $write): \PDOStatement
    {
        $this->writing = true;
        try {
            $this->pdo->exec('SAVEPOINT bridge_write');
            $written = $write();
            $this->pdo->exec('RELEASE bridge_write');

            return $written;
        } catch (\Throwable $e) {
            try {
                $this->pdo->exec('ROLLBACK TO bridge_write');
                $this->pdo->exec('RELEASE bridge_write');
            } catch (\PDOException) {
                // SQLite has undone the whole transaction, or cannot end this one because another connection reads.
                $this->endLostTransaction();
            }
            throw $e;
        } finally {
            $this->writing = false;
        }
    }

    /**
     * Whether the columns without an alias are called as they are written: SQLite got LOWER("a") as LOWER('a').
     *
     * @param array<string, string> $names See Result::read().
     */
    private static function hasItsNames(\PDOStatement $statement, array $names, string $sql): bool
    {
        for ($i = 0, $count = $statement->columnCount(); $i < $count; ++$i) {
            $meta = $statement->getColumnMeta($i);
            // Result::read() takes the quotes of a string off.
            if (($meta['table'] ?? '') === '' && !str_starts_with($meta['name'], "'") && !str_contains($sql, strtr($meta['name'], $names))) {
                return false;
            }
        }

        return true;
    }

    /**
     * The translator would run the statement again outside the transaction that SQLite has undone. Undoing it here
     * does no harm if it was, and tells the translator, which only asks SQLite from PHP 8.4. Before, it does not know of
     * a transaction that it did not begin.
     */
    private function endLostTransaction(): void
    {
        try {
            $this->translator?->query('ROLLBACK');
            $this->pdo->exec('ROLLBACK');
        } catch (\PDOException) {
        }
    }

    private function beginTransaction(string $sql, string $skeleton): void
    {
        if ($this->inTransaction() || preg_match('~^\s*(?:SET|START|BEGIN|COMMIT|ROLLBACK)\b~i', $skeleton) === 1) {
            return;
        }
        // FROM also occurs in EXTRACT(), and DUAL is not a table.
        if (preg_match('~^\s*SELECT\b~i', $skeleton) === 1
            && (stripos($skeleton, 'FROM') === false || $this->parse($sql)?->get_descendant_nodes('tableRef') === [])) {
            return;
        }
        $this->translator()->query('START TRANSACTION');
    }

    /** The translator remembers this setting, but does nothing with it. */
    private function readAutocommit(\WP_MySQL_On_SQLite $translator, string $skeleton): void
    {
        if (stripos($skeleton, 'autocommit') === false) {
            return;
        }
        $value = $translator->query('SELECT @@autocommit')->fetchColumn();
        $this->autocommit = !in_array(strtoupper((string) $value), ['0', 'OFF'], true);
        if ($this->autocommit && $translator->inTransaction()) {
            $translator->query('COMMIT');
        }
    }

    /**
     * @param list<bool>            $doubles See Result::read().
     * @param list<int|string|null> $scales  See Result::read().
     */
    private function translate(string $sql, ScannedSql $scan, array $doubles, bool $stream, array $scales = []): Result|Cursor
    {
        $translator = $this->translator();
        $skeleton = $scan->skeleton;
        $verb = strtoupper(substr($skeleton, $start = strspn($skeleton, " \t\r\n("), strcspn($skeleton, " \t\r\n(;", $start)));

        if (preg_match('~\bWITH\s+ROLLUP\b~i', $skeleton) === 1) {
            // The translator would leave the totals out without a word.
            throw new QueryException("This version of MySQL on SQLite doesn't yet support 'WITH ROLLUP'", '42000', 1235);
        }

        if (!$this->hasGeometry && preg_match('~\b(?:ST_\w+|POINT|MBR(?:Intersects|Disjoint|Contains|Within))\s*\(~i', $skeleton) === 1) {
            Geometry::register($this->pdo);
            $this->hasGeometry = true;
        }

        ++$this->stats['translated'];
        // A retry starts again at the first row.
        $this->canned->clear();
        $translator->shim_now = $this->schema->now;
        $this->writing = $verb !== 'SELECT';
        $changes = isset(Schema::CHANGES[$verb]);
        try {
            if ($changes) {
                if (in_array($verb, ['ANALYZE', 'CHECK', 'OPTIMIZE', 'REPAIR'], true) || preg_match('~\bRENAME\b~i', $skeleton) === 1) {
                    // The first ones give the error as a row. A RENAME can be halfway through before it needs a collation.
                    Collations::learnAll($this->pdo, $this->collations);
                }
                if ($translator->inTransaction() && SchemaChanges::commits($skeleton)) {
                    $translator->query('COMMIT');
                    $this->applyForeignKeyChecks($translator);
                }

                return $this->changes()->run($translator, $verb, $sql, $skeleton);
            }
            if ($verb === 'ROLLBACK' && $translator->inTransaction()) {
                $this->ids->rollback($translator, $sql);

                return Result::done();
            }
            if (self::changesTransaction($translator, $skeleton)) {
                return Result::done();
            }
            // The rows that change, for the count and the id.
            if ($verb === 'REPLACE') {
                $translator->shim_replace = $this->ids->replace(...);
            } elseif ($verb === 'INSERT' && $this->lexical) {
                $translator->shim_insert = $this->ids->batch($scan);
            }
            $translator->shim_condition = match ($verb) {
                'INSERT' => $this->ids->track($scan),
                'UPDATE' => $this->foundRows ? null : ChangedRows::condition($scan, $this->schema),
                default => null,
            };
            if (stripos($skeleton, 'FOUND_ROWS') !== false) {
                $translator->shim_found_rows(is_int($this->selectedRows) ? $this->selectedRows : ($this->selectedRows)());
            }
            $statement = $translator->query($sql);
        } catch (\PDOException $e) {
            throw QueryException::from($e, $verb);
        } finally {
            $translator->shim_condition = null;
            $translator->shim_replace = null;
            $translator->shim_insert = null;
            $this->writing = false;
            if ($changes || $verb === 'ROLLBACK') {
                // SQLite undoes a temporary table too.
                $this->schema->forget();
            } elseif ($verb === 'SET') {
                $this->readModes($translator);
                $this->readForeignKeyChecks($translator, $skeleton);
                $this->readAutocommit($translator, $skeleton);
                if (preg_match('~\b(?:NAMES|collation_connection|character_set_connection)\b~i', $skeleton) === 1) {
                    $this->schema->connectionCollation = (string) $translator->query('SELECT @@collation_connection')->fetchColumn();
                }
            }
            if ($verb === 'SET' || $verb === 'USE') {
                // The mode and the database count for what a table is said to have.
                $this->schema->forget();
            }
            // USE may be in a version comment. In these statements it can only be USE INDEX.
            if (!in_array($verb, ['SELECT', 'INSERT', 'REPLACE', 'UPDATE', 'DELETE', 'WITH'], true) && preg_match('~\bUSE\b~i', $skeleton) === 1) {
                $this->informationSchema = strcasecmp((string) $translator->query('SELECT DATABASE()')->fetchColumn(), 'information_schema') === 0;
            }
            $this->applyForeignKeyChecks($translator);
        }

        if ($statement->columnCount() > 0) {
            return Result::read($statement, $doubles, [], $stream, $scales);
        }

        $rows = $statement->rowCount();

        return Result::done($this->ids->counted($rows, $this->foundRows), $verb === 'INSERT' || $verb === 'REPLACE' ? $this->ids->after($scan, $rows) : $this->ids->given());
    }

    /** Starts or ends a transaction, for which the translator does not need to read the statement. */
    private static function changesTransaction(\WP_MySQL_On_SQLite $translator, string $skeleton): bool
    {
        $statement = strtoupper(trim($skeleton, " \t\r\n;"));
        if (!in_array($statement, ['START TRANSACTION', 'BEGIN', 'COMMIT'], true)) {
            return false;
        }
        if ($translator->inTransaction()) {
            try {
                $translator->commit();
            } catch (\PDOException) {
                // The statement also undoes a transaction that cannot be committed.
                return false;
            }
        }
        if ($statement === 'START TRANSACTION' || $statement === 'BEGIN') {
            $translator->beginTransaction();
        }

        return true;
    }

    /**
     * The answer to a statement without words: the server accepts a comment, but not a blank.
     */
    private static function nothing(string $sql): Result
    {
        if (trim($sql, " \t\r\n;") === '') {
            throw new QueryException('Query was empty', '42000', 1065);
        }

        return Result::done();
    }

    /**
     * The translator remembers this setting but does nothing with it.
     */
    private function readForeignKeyChecks(\WP_MySQL_On_SQLite $translator, string $skeleton): void
    {
        if (stripos($skeleton, 'foreign_key_checks') !== false) {
            $value = $translator->query('SELECT @@foreign_key_checks')->fetchColumn();
            // Nothing, or DEFAULT: they are on.
            $this->foreignKeys = !in_array(strtoupper((string) $value), ['0', 'OFF'], true);
        }
    }

    private function applyForeignKeyChecks(\WP_MySQL_On_SQLite $translator): void
    {
        if ($this->foreignKeys !== null && !$translator->inTransaction()) {
            $this->pdo->exec('PRAGMA foreign_keys = ' . ($this->foreignKeys ? 'ON' : 'OFF'));
            $this->foreignKeys = null;
        }
    }

    private function translator(): \WP_MySQL_On_SQLite
    {
        if ($this->translator === null) {
            $translator = ($this->translatorFactory)($this->pdo);
            $translator->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
            if ($this->sqlMode !== null) {
                $translator->query('SET SESSION sql_mode = ' . $this->pdo->quote($this->sqlMode));
            }
            $this->readModes($translator);
            $this->translator = $translator;
        }

        return $this->translator;
    }

    private function readModes(\WP_MySQL_On_SQLite $translator): void
    {
        $this->strict = $translator->is_sql_mode_active('STRICT_TRANS_TABLES')
            || $translator->is_sql_mode_active('STRICT_ALL_TABLES');
        $this->schema->strict = $this->strict;
        $this->schema->zeroIsId = $translator->is_sql_mode_active('NO_AUTO_VALUE_ON_ZERO');
        $this->schema->zeroInDate = !$translator->is_sql_mode_active('NO_ZERO_IN_DATE');
        // With ANSI_QUOTES a double quote delimits an identifier, which the scanner reads as a string.
        // With PIPES_AS_CONCAT, "||" is not OR.
        $this->lexical = !$translator->is_sql_mode_active('ANSI_QUOTES') && !$translator->is_sql_mode_active('PIPES_AS_CONCAT');
    }
}
