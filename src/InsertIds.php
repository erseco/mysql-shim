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
        . '(?:`?[\w$]+`?\s*\.\s*)?`?([\w$]+)`?\s*(?:\(((?:\s*`?[\w$]+`?\s*(?:,|(?=\))))*)\))?~i';

    /** Finds ON DUPLICATE KEY UPDATE, outside strings, identifiers and comments. */
    private const UPSERT = '~(?:\'(?:[^\'\\\\]++|\\\\.|\'\')*+\'|"(?:[^"\\\\]++|\\\\.|"")*+"|`[^`]*+`|/\*.*?\*/|(?:\#|--(?=\s))[^\n]*+)(*SKIP)(*FAIL)'
        . '|\bON(?&gap)DUPLICATE(?&gap)KEY(?&gap)UPDATE\b(?(DEFINE)(?<gap>(?:\s|/\*.*?\*/)++))~is';

    /** The last id of the connection when no row was added since mark(). MySQL has no negative ids of its own. */
    private const MARK = -1;

    /** The state before a statement. */
    private const NOTHING = ['given' => null, 'updated' => 0, 'row' => 0];

    /** What the function LAST_INSERT_ID() gives. It is shared with SQLite, so it holds nothing else. */
    private readonly \ArrayObject $last;

    /** What the statement that is running did: the value given to LAST_INSERT_ID(), and the rows that an upsert updated. */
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
        Functions::define($pdo, 'mysql_updated_id', static function (mixed $id) use ($current): mixed {
            ++$current['updated'];
            $current['row'] = (int) $id;

            return $id;
        }, 1, false);
    }

    /** Forget the previous statement. */
    public function start(): void
    {
        $this->current->exchangeArray(self::NOTHING);
    }

    /**
     * SQLite does not tell which rows an upsert updated, so have the statement report them.
     */
    public function track(string $sql, string $skeleton): string
    {
        if (stripos($skeleton, 'DUPLICATE') === false || preg_match(self::TARGET, $skeleton, $match) !== 1) {
            return $sql;
        }
        $generated = self::generated($this->schema->columns($match[1]));
        if ($generated === null) {
            return $this->mark($sql);
        }
        $tracked = preg_replace_callback(
            self::UPSERT,
            static fn (array $upsert): string => $upsert[0] . ' `' . $generated . '` = mysql_updated_id(`' . $generated . '`),',
            $sql,
            -1,
            $count,
        );
        $update = (string) preg_replace('~^.*\bDUPLICATE\b~is', '', $skeleton);
        if ($tracked === null || $count !== 1 || preg_match('~[\s,.`]' . preg_quote($generated, '~') . '`?\s*=~i', $update) === 1) {
            // SQLite only evaluates the last value that a column is given, so ours would be left out.
            return $this->mark($sql);
        }

        return $tracked;
    }

    /** Give the connection a last id that no insert gives, to know afterwards whether the statement added a row. */
    private function mark(string $sql): string
    {
        $this->pdo->exec('CREATE TEMPORARY TABLE IF NOT EXISTS _mysql_shim_mark (id INTEGER PRIMARY KEY)');
        $this->pdo->exec('REPLACE INTO temp._mysql_shim_mark VALUES (' . self::MARK . ')');

        return $sql;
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
        if ($this->current['updated'] >= $rows) {
            // The upsert added no row: it is the id of the last one it updated, and it does not count as generated.
            return $this->current['given'] ?? $this->current['row'];
        }
        if ($id === self::MARK) {
            // The upsert added no row, and which one it updated is not known.
            return $this->given();
        }
        if ($generated !== null && $this->isGiven($generated, array_keys($columns), $match[2] ?? '', substr($skeleton, strlen($match[0])))) {
            // The id was in the statement: MySQL reports it, but it does not count as generated.
            return $this->current['given'] ?? $id;
        }

        $added = $rows - $this->current['updated'];
        if ($added > 1 && $generated !== null && preg_match('~\b(?:DUPLICATE|IGNORE)\b~i', $skeleton) === 1) {
            // The rows that were not added left gaps. The added ones have the highest ids.
            $id = (int) $this->pdo->query("SELECT MIN(id) FROM (SELECT `$generated` AS id FROM `$match[1]` WHERE `$generated` <= $id ORDER BY 1 DESC LIMIT $added)")->fetchColumn();
            $added = 1;
        }

        return $this->last['id'] = $id - $added + 1;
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
        if (trim($listed) !== '') {
            $columns = array_map(static fn (string $name): string => strtolower(trim($name, " \t\r\n`")), explode(',', $listed));
        }
        $position = array_search($column, $columns, true);
        if ($position === false) {
            return false;
        }
        if (preg_match('~^\s*(?:VALUES?\s*\(|\(?\s*SELECT\s)(.*)~is', $rest, $values) !== 1) {
            return true;
        }
        $first = explode(',', (string) preg_replace('~\((?:[^()]++|(?R))*+\)~', '', $values[1]));

        return preg_match('~^\s*(?:NULL|0|DEFAULT)\s*(?:$|\)|FROM\b)~i', $first[$position] ?? '') !== 1;
    }
}
