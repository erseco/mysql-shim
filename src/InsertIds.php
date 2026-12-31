<?php

declare(strict_types=1);

namespace MysqlSqliteBridge;

/**
 * The ids that an INSERT generates, as MySQL reports them: the first one of the statement,
 * and none when no row went in. SQLite only knows the last one of the connection.
 */
final class InsertIds
{
    private const TARGET = '~^\s*(?:INSERT|REPLACE)\s+(?:(?:LOW_PRIORITY|DELAYED|HIGH_PRIORITY|IGNORE)\s+)*(?:INTO\s+)?'
        . '(?:`?[\w$]+`?\s*\.\s*)?`?([\w$]+)`?\s*(?:\(\s*((?:\s*`?[\w$]+`?\s*(?:,|(?=\))))*)\))?~i';

    /** A statement that may not add all its rows. */
    private const LEAVES_GAPS = '~\b(?:DUPLICATE|IGNORE)\b~i';

    /** The state before a statement. */
    private const NOTHING = ['given' => null, 'updated' => 0, 'same' => 0, 'deleted' => 0, 'row' => 0];

    /** What the function LAST_INSERT_ID() gives. It is shared with SQLite, so it holds nothing else. */
    private readonly \ArrayObject $last;

    /**
     * What the statement that is running did: the value given to LAST_INSERT_ID(), the rows that an upsert updated, how
     * many of them it left as they were, the id of the last one and the rows that REPLACE deleted.
     */
    private readonly \ArrayObject $current;

    public function __construct(private readonly \PDO $pdo, private readonly Schema $schema)
    {
        $this->last = $last = new \ArrayObject(['id' => 0]);
        Functions::define($pdo, 'mysql_last_insert_id', static fn (): string => (string) $last['id'], 0, false);
        $this->current = $current = new \ArrayObject(self::NOTHING);
        Functions::define($pdo, 'mysql_give_insert_id', static function (mixed $id) use ($last, $current): mixed {
            $last['id'] = $current['given'] = (int) $id;

            return $id;
        }, 1, false);
        Functions::define($pdo, 'mysql_replaced_row', static fn (): int => ++$current['deleted'], 0, false);
        // True, so that it can be the condition to update a row: see ChangedRows::upsert().
        Functions::define($pdo, 'mysql_updated_id', static function (mixed $id, mixed $isSame) use ($current): int {
            ++$current['updated'];
            $current['same'] += (int) (bool) $isSame;
            $current['row'] = (int) $id;

            return 1;
        }, 2, false);
    }

    /** Forget the previous statement. */
    public function start(): void
    {
        $this->current->exchangeArray(self::NOTHING);
    }

    /**
     * SQLite does not tell which rows an upsert updated, so have the statement report them.
     *
     * @return (\Closure(list<array{string, string}>): string)|null For the translator: see ChangedRows::upsert().
     */
    public function track(ScannedSql $scan): ?\Closure
    {
        if (stripos($scan->skeleton, 'DUPLICATE') === false) {
            return null;
        }
        $columns = preg_match(self::TARGET, $scan->skeleton, $match) === 1 ? $this->schema->columns($match[1]) : [];

        return ChangedRows::upsert($scan, $columns, self::generated($columns));
    }

    /**
     * SQLite omits the rows that REPLACE deletes, even from total_changes(). Count them in the transaction
     * of the statement, once per row even when several unique keys find it.
     *
     * @param \Closure(): \PDOStatement $write
     */
    public function replace(string $table, \Closure $write): \PDOStatement
    {
        $target = SchemaChanges::quote($table);
        // Enabling recursive triggers would also change the behaviour of triggers installed through pdo().
        if ($this->pdo->query("SELECT 1 FROM sqlite_master WHERE type = 'trigger' UNION ALL SELECT 1 FROM sqlite_temp_master WHERE type = 'trigger' LIMIT 1")->fetchColumn() !== false) {
            $count = fn (): int => (int) $this->pdo->query("SELECT COUNT(*) FROM $target")->fetchColumn();
            $before = $count();
            $statement = $write();
            $this->current['deleted'] = max(0, $before + $statement->rowCount() - $count());

            return $statement;
        }
        $recursive = (int) $this->pdo->query('PRAGMA recursive_triggers')->fetchColumn();
        try {
            $this->pdo->exec("PRAGMA recursive_triggers = ON; CREATE TEMP TRIGGER mysql_replaced AFTER DELETE ON $target BEGIN SELECT mysql_replaced_row(); END");
            $statement = $write();
            $this->pdo->exec('DROP TRIGGER temp.mysql_replaced');

            return $statement;
        } finally {
            $this->pdo->exec("PRAGMA recursive_triggers = $recursive");
        }
    }

    /**
     * The rows that MySQL counts: an upsert counts 2 for a row that it changes, and none for one that it leaves as it was.
     *
     * @param int  $rows      The ones that SQLite wrote.
     * @param bool $foundRows Whether a row that stays as it was counts, as with CLIENT_FOUND_ROWS.
     */
    public function counted(int $rows, bool $foundRows): int
    {
        return $rows + $this->current['deleted'] + $this->current['updated'] - ($foundRows ? 1 : 2) * $this->current['same'];
    }

    /** @param array<string, array{extra: string}> $columns */
    private static function generated(array $columns): ?string
    {
        $name = array_key_first(array_filter($columns, static fn (array $column): bool => str_contains($column['extra'], 'auto_increment')));

        return $name === null ? null : (string) $name;
    }

    /** What LAST_INSERT_ID() gives. */
    public function last(): int
    {
        return $this->last['id'];
    }

    /** The value that the statement gave to LAST_INSERT_ID(), or zero. */
    public function given(): int
    {
        return $this->current['given'] ?? 0;
    }

    /**
     * @param string $skeleton The INSERT or REPLACE that has just run.
     *
     * @return int The id for the driver. Zero when there is none.
     */
    public function after(string $skeleton, int $rows): int
    {
        if ($rows < 1 || preg_match(self::TARGET, $skeleton, $match) !== 1) {
            return $this->given();
        }
        $id = (int) $this->pdo->lastInsertId();
        $columns = $this->schema->columns($match[1]);
        $generated = self::generated($columns);
        if ($columns !== [] && $generated === null) {
            return $this->given();
        }
        $rest = substr($skeleton, strlen($match[0]));
        if ($this->current['updated'] >= $rows) {
            // The upsert added no row, so none counts as generated. MySQL gives the id of the last row that it updated,
            // unless it changed none or the rows come from a SELECT.
            $isReported = $this->current['same'] < $this->current['updated'] && preg_match('~^\s*\(?\s*SELECT\b~i', $rest) !== 1;

            return $this->current['given'] ?? ($isReported ? $this->current['row'] : 0);
        }
        // One row has nothing to tell apart, and with rows that were not added it is not known which ones were.
        $own = $generated === null || $rows < 2 || preg_match(self::LEAVES_GAPS, $skeleton) === 1 ? [] : self::own($generated, array_keys($columns), $match[2] ?? '', $rest);
        if ($own !== [] && count($own) < $rows) {
            // Some rows bring their id. The generated ones are higher than any other, and the first is the lowest.
            $query = "SELECT MIN(id) FROM (SELECT `$generated` AS id FROM `$match[1]` WHERE `$generated` NOT IN (" . implode(', ', $own) . ') ORDER BY 1 DESC LIMIT ' . ($rows - count($own)) . ')';

            return $this->last['id'] = (int) $this->pdo->query($query)->fetchColumn();
        }
        if ($generated !== null && $this->isGiven($generated, array_keys($columns), $match[2] ?? '', $rest)) {
            // The id was in the statement: MySQL reports it, but it does not count as generated.
            return $this->current['given'] ?? $id;
        }

        $added = $rows - $this->current['updated'];
        if ($added > 1 && $generated !== null && preg_match(self::LEAVES_GAPS, $skeleton) === 1) {
            // The rows that were not added left gaps. The added ones have the highest ids.
            $id = (int) $this->pdo->query("SELECT MIN(id) FROM (SELECT `$generated` AS id FROM `$match[1]` WHERE `$generated` <= $id ORDER BY 1 DESC LIMIT $added)")->fetchColumn();
            $added = 1;
        }

        return $this->last['id'] = $id - $added + 1;
    }

    /**
     * The ids that the rows of a list of VALUES bring.
     *
     * @param list<string> $columns All the ones of the table.
     *
     * @return list<string> Empty when no row brings one, and when it is not known: a row has something else than a number.
     */
    private static function own(string $column, array $columns, string $listed, string $rest): array
    {
        $position = self::position($column, $columns, $listed);
        if ($position === false || preg_match('~^\s*VALUES?\s*((?:(\((?:[^()]++|(?2))*+\))[\s,;]*+)++)$~iD', $rest, $values) !== 1) {
            return [];
        }
        preg_match_all('~\(((?:[^()]++|\((?1)\))*+)\)~', $values[1], $rows);
        $own = [];
        foreach ($rows[1] as $row) {
            $value = trim(explode(',', (string) preg_replace('~\((?:[^()]++|(?R))*+\)~', '', $row))[$position] ?? '');
            if (preg_match('~^-?[1-9]\d*$~D', $value) === 1) {
                $own[] = $value;
            } elseif (!in_array(strtoupper($value), ['NULL', '0', 'DEFAULT'], true)) {
                return [];
            }
        }

        return $own;
    }

    /**
     * Where the values of a column are in each row.
     *
     * @param list<string> $columns All the ones of the table.
     */
    private static function position(string $column, array $columns, string $listed): int|false
    {
        if (trim($listed) !== '') {
            $columns = array_map(static fn (string $name): string => strtolower(trim($name, " \t\r\n`")), explode(',', $listed));
        }

        return array_search($column, $columns, true);
    }

    /**
     * Whether the statement has a value for the column, other than NULL, 0 or DEFAULT.
     *
     * @param list<string> $columns All the ones of the table.
     */
    private function isGiven(string $column, array $columns, string $listed, string $rest): bool
    {
        if (preg_match('~^\s*SET\s~i', $rest) === 1) {
            return preg_match('~(?:\bSET|,)\s*`?' . preg_quote($column, '~') . '`?\s*=\s*+(?!(?:NULL|0|DEFAULT)\s*(?:,|;|$|ON\b))~i', $rest) === 1;
        }
        $position = self::position($column, $columns, $listed);
        if ($position === false || preg_match('~^\s*VALUES?\s*\(\s*\)~i', $rest) === 1) {
            return false;
        }
        if (preg_match('~^\s*(?:VALUES?\s*\(|\(?\s*SELECT\s)(.*)~is', $rest, $values) !== 1) {
            return true;
        }
        $first = explode(',', (string) preg_replace('~\((?:[^()]++|(?R))*+\)~', '', $values[1]));

        return preg_match('~^\s*(?:NULL|0|DEFAULT)\s*(?:$|\)|FROM\b)~i', $first[$position] ?? '') !== 1;
    }
}
