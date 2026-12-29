<?php

declare(strict_types=1);

/**
 * What the scripts of this directory share: the key of a text under a family of collations, and how each
 * strategy of docs/experiments/unicode-comparison.md writes a column, an index and a comparison.
 *
 * It needs neither Composer nor PHPUnit, because bench.php also runs in PHP-WASM.
 */

namespace MysqlSqliteBridge\Tests\Unicode;

use MysqlSqliteBridge\Accents;

/** Starts the text that stands for a weight that no character is alone. It has no weight where that happens. */
const TOKEN = "\x01";

/** The collations that have a table in keys/, and whether they ignore the spaces at the end of a text. */
const FAMILIES = [
    'unicode_ci' => ['collation' => 'utf8mb4_unicode_ci', 'pad' => true],
    'unicode_520_ci' => ['collation' => 'utf8mb4_unicode_520_ci', 'pad' => true],
    'general_ci' => ['collation' => 'utf8mb4_general_ci', 'pad' => true],
    'spanish_ci' => ['collation' => 'utf8mb4_spanish_ci', 'pad' => true],
    '0900_ai_ci' => ['collation' => 'utf8mb4_0900_ai_ci', 'pad' => false],
];

/** A column with a `_bin` collation: no table, and SQLite compares it without PHP. */
const BIN = 'bin';

const STRATEGIES = ['S0', 'S1', 'S2', 'S3', 'S3g', 'S4'];

/** How many times SQLite has called PHP, for a collation or for a function. */
final class Calls
{
    public static int $count = 0;
}

/**
 * The key of a text: two texts are the same one for the collation when their keys are the same bytes.
 *
 * @param 'table'|'mb' $source The table of keys/, or Accents::fold() of the release, which asks mbstring.
 *
 * @return \Closure(string): string
 */
function key_of(string $family, string $source = 'table'): \Closure
{
    static $made = [];

    return $made[$source . $family] ??= $source === 'mb' ? mb_key(FAMILIES[$family]['pad']) : table_key($family);
}

/** @return \Closure(string): string */
function mb_key(bool $pad): \Closure
{
    return static fn (string $text): string => $pad ? rtrim((string) Accents::fold($text), ' ') : (string) Accents::fold($text);
}

/** @return \Closure(string): string */
function table_key(string $family): \Closure
{
    $table = require __DIR__ . '/keys/' . $family . '.php';
    $map = [];
    foreach ($table['classes'] as $key => $characters) {
        $map += array_fill_keys(mb_str_split($characters, 1, 'UTF-8'), (string) $key);
    }
    $pad = $table['pad'];
    $astral = $table['astral'];
    // One call for each character that is not printable ASCII: strtr() with the whole table reads all of it every time.
    $replace = static fn (array $match): string => $astral !== null && strlen($match[0]) === 4 ? $astral : $map[$match[0]] ?? $match[0];

    return static function (string $text) use ($pad, $replace): string {
        if (preg_match('#[^\x20-\x7e]#', $text) === 1) {
            $text = (string) preg_replace_callback('#[\xC2-\xF4][\x80-\xBF]{1,3}|[\x00-\x1F\x7F]#', $replace, $text);
        }
        // Not strtolower(), which read the locale until PHP 8.2.
        $text = strtr($text, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz');

        return $pad ? rtrim($text, ' ') : $text;
    };
}

/** A comparator as the ones of Collations: it remembers the keys, because a sort compares each text many times. */
function comparator(\Closure $key): \Closure
{
    $keys = [];
    $remembered = static function (string $text) use ($key, &$keys): string {
        if (isset($keys[$text])) {
            return $keys[$text];
        }
        $made = $key($text);
        if (strlen($text) <= 200) {
            if (count($keys) >= 10000) {
                $keys = [];
            }
            $keys[$text] = $made;
        }

        return $made;
    };

    return static function (string $a, string $b) use ($remembered): int {
        ++Calls::$count;

        return $a === $b ? 0 : strcmp($remembered($a), $remembered($b));
    };
}

/** PHP 8.4 moved these methods to a class of their own, and 8.5 deprecates the old ones. */
function collation(\PDO $db, string $name, \Closure $compare): void
{
    $db instanceof \Pdo\Sqlite ? $db->createCollation($name, $compare) : $db->sqliteCreateCollation($name, $compare);
}

function deterministic(\PDO $db, string $name, \Closure $function): void
{
    $db instanceof \Pdo\Sqlite
        ? $db->createFunction($name, $function, 1, \Pdo\Sqlite::DETERMINISTIC)
        : $db->sqliteCreateFunction($name, $function, 1, \PDO::SQLITE_DETERMINISTIC);
}

function open(string $file): \PDO
{
    $db = method_exists(\PDO::class, 'connect') ? \PDO::connect('sqlite:' . $file) : new \PDO('sqlite:' . $file);
    $db->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);

    return $db;
}

/**
 * How a strategy writes the schema and the comparisons of a text column. A family is a key of FAMILIES, or BIN.
 */
final class Strategy
{
    /**
     * @param 'table'|'mb' $source Where the keys come from: see key_of().
     * @param string       $one    The family of the only comparator that S1 can have.
     * @param string       $prefix Before the family, the name of a collation of S2. 'utf8mb4_' gives the names of MySQL.
     */
    public function __construct(public readonly string $id, public readonly string $source = 'table', private readonly string $one = 'unicode_ci', private readonly string $prefix = 'mysql_')
    {
        if (!in_array($id, STRATEGIES, true)) {
            throw new \InvalidArgumentException('A strategy is one of: ' . implode(', ', STRATEGIES));
        }
    }

    /** What the connection needs before the first statement. Every call of PHP is counted in Calls. */
    public function prepare(\PDO $db): void
    {
        if ($this->id === 'S1') {
            collation($db, 'NOCASE', comparator(key_of($this->one, $this->source)));
        }
        foreach (array_keys(FAMILIES) as $family) {
            if ($this->id === 'S2') {
                // The table of a family is read when its first text is compared. Each family has its own comparator.
                unset($compare);
                $compare = null;
                collation($db, $this->prefix . $family, function (string $a, string $b) use ($family, &$compare): int {
                    $compare ??= comparator(key_of($family, $this->source));

                    return $compare($a, $b);
                });
            } elseif ($this->keyed()) {
                deterministic($db, 'mysql_key_' . $family, function (?string $text) use ($family): ?string {
                    ++Calls::$count;

                    return $text === null ? null : key_of($family, $this->source)($text);
                });
            }
        }
    }

    /** Whether a comparison is one of keys, which the statement has to say. */
    public function keyed(): bool
    {
        return in_array($this->id, ['S3', 'S3g', 'S4'], true);
    }

    /** The definition of a text column, and of the column that S3g adds to it. */
    public function column(string $name, string $family, string $rest = ''): string
    {
        $collation = match (true) {
            $this->id === 'S2' => $family === BIN ? 'RTRIM' : $this->prefix . $family,
            default => $family === BIN ? 'BINARY' : 'NOCASE',
        };
        $column = "`$name` TEXT COLLATE $collation$rest";
        if ($this->id === 'S3g') {
            $column .= ", `{$name}__k` TEXT GENERATED ALWAYS AS (" . self::call("`$name`", $family) . ') STORED';
        }

        return $column;
    }

    public function index(string $index, string $table, string $column, string $family, bool $unique = false): string
    {
        return 'CREATE ' . ($unique ? 'UNIQUE ' : '') . "INDEX `$index` ON `$table` (" . ($this->keyed() ? $this->operand("`$column`", $family) : "`$column`") . ')';
    }

    /** A column in a comparison. $column may have the name of its table before it. */
    public function operand(string $column, string $family): string
    {
        return match ($this->id) {
            'S3' => self::call($column, $family),
            'S3g' => rtrim($column, '`') . '__k' . (str_ends_with($column, '`') ? '`' : ''),
            // Printable ASCII with no space at the end is its own key, but for the case.
            'S4' => $family === BIN ? self::call($column, $family) : "(CASE WHEN $column GLOB '*[^ -~]*' OR $column GLOB '* ' THEN " . self::call($column, $family) . " ELSE $column END) COLLATE NOCASE",
            default => $column,
        };
    }

    /** A literal that is compared with a column of that family, as SQL. */
    public function literal(string $text, string $family): string
    {
        if ($this->keyed()) {
            $text = $family === BIN ? rtrim($text, ' ') : key_of($family, $this->source)($text);
        }

        return "'" . str_replace("'", "''", $text) . "'";
    }

    /** A literal that is compared with another one, under the collation of the connection or the one that is named. */
    public function constant(string $text, string $family): string
    {
        return $this->literal($text, $family) . match (true) {
            $this->keyed() => '',
            $this->id === 'S2' => ' COLLATE ' . ($family === BIN ? 'RTRIM' : $this->prefix . $family),
            default => $family === BIN ? ' COLLATE BINARY' : ' COLLATE NOCASE',
        };
    }

    /**
     * Makes a text column of a table of the release, and the index on it, what this strategy writes. S1 builds
     * every index again. Nothing changes when it fails, as it does when the index is unique and two rows are now
     * the same text.
     */
    public function migrate(\PDO $db, string $table, string $column, string $family, string $index): void
    {
        if ($this->id === 'S1') {
            $db->exec('REINDEX');

            return;
        }
        $quoted = $db->quote($table);
        $db->beginTransaction();
        try {
            if ($this->id === 'S2') {
                // SQLite cannot change the collation of a column: the table is written again.
                $create = (string) $db->query("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = $quoted")->fetchColumn();
                $indexes = $db->query("SELECT sql FROM sqlite_master WHERE type = 'index' AND tbl_name = $quoted AND sql IS NOT NULL")->fetchAll(\PDO::FETCH_COLUMN);
                $sequence = $db->query("SELECT seq FROM sqlite_sequence WHERE name = $quoted")->fetchColumn();
                $create = (string) preg_replace('~^CREATE TABLE\s+\S+~', "CREATE TABLE `{$table}__new`", $create);
                $create = (string) preg_replace("~(`$column`[^,]*?)COLLATE NOCASE~", '$1COLLATE ' . $this->prefix . $family, $create, 1, $changed);
                if ($changed !== 1) {
                    throw new \RuntimeException("$table.$column is not a text column of the release");
                }
                $db->exec($create);
                $db->exec("INSERT INTO `{$table}__new` SELECT * FROM `$table`");
                $db->exec("DROP TABLE `$table`");
                $db->exec("ALTER TABLE `{$table}__new` RENAME TO `$table`");
                $db->exec("UPDATE sqlite_sequence SET seq = $sequence WHERE name = $quoted");
                array_map($db->exec(...), $indexes);
            } else {
                // The same name, so that what the engine knows of the index is still true.
                $unique = str_starts_with((string) $db->query('SELECT sql FROM sqlite_master WHERE name = ' . $db->quote($index))->fetchColumn(), 'CREATE UNIQUE');
                $db->exec("DROP INDEX `$index`");
                $db->exec($this->index($index, $table, $column, $family, $unique));
            }
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
    }

    private static function call(string $column, string $family): string
    {
        return $family === BIN ? "rtrim($column, ' ')" : "mysql_key_$family($column)";
    }
}

/** The same numbers in every PHP, also where an integer has 32 bits, as in PHP-WASM. */
function random(int &$state, int $below): int
{
    return (int) hexdec(substr(md5((string) $state++), 0, 6)) % $below;
}

/**
 * A text of the tables that bench.php measures, the same one in every strategy and every PHP.
 *
 * With 'mixed', 30 of 100 have a letter that is not ASCII and 2 of 100 end in a space. No two texts are the same
 * one only for the collation, so that every strategy answers with the same rows and only the cost differs.
 *
 * @param 'name'|'code'|'tag' $kind
 * @param 'ascii'|'mixed'     $data
 */
function text(string $kind, int $i, string $data): string
{
    $accented = $data === 'mixed' && ($i * 37 + 11) % 100 < 30;
    $text = match ($kind) {
        'name' => sprintf('%06d %s', $i, ($accented ? ['María', 'José', 'Lucía', 'Ángel', 'Inés', 'Raúl', 'Sofía', 'Andrés', 'Belén', 'Iván'] : ['Maria', 'Jose', 'Lucia', 'Angel', 'Ines', 'Raul', 'Sofia', 'Andres', 'Belen', 'Ivan'])[$i % 10]),
        'code' => sprintf('%s-%07d', $accented ? 'RÉF' : 'REF', $i),
        'tag' => sprintf('%s-%02d', $accented ? 'categoría' : 'categoria', $i),
    };

    return $data === 'mixed' && ($i * 53 + 7) % 100 < 2 ? $text . ' ' : $text;
}

/**
 * The texts whose classes corpus.php asks the servers for: 1 to 6 characters of a fixed alphabet.
 *
 * @return list<string>
 */
function corpus(int $many = 5000, int $seed = 20261229): array
{
    $alphabet = mb_str_split(
        'aAbBcCdDeEiIjJnNoOsSuUyYzZ019-_. '
        . 'áÁàâäÄãåÅçÇéÉèêëíÍïñÑóÓöÖõøØúÚüÜýÿŠšŽžŁłĐđ'
        . 'ßẞœŒæÆİıĳĲ'
        . 'αΑάΆβΒσΣςωΩώ'
        . 'аАбБеЕёЁйЙяЯіІїЇ'
        . 'ﬁﬂǆǅǄ'
        . 'ＡａＢｂ１'
        . "\u{0301}\u{0308}\u{0327}"
        . "  \u{00A0}\u{3000}"
        . "\u{1F600}\u{1F601}\u{1C89}\u{1C8A}",
        1,
        'UTF-8',
    );
    $texts = [];
    for ($i = 0; $i < $many; ++$i) {
        $text = '';
        for ($length = 1 + random($seed, 6); $length > 0; --$length) {
            $text .= $alphabet[random($seed, count($alphabet))];
        }
        $texts[] = $text;
    }

    return $texts;
}
