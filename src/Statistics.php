<?php

declare(strict_types=1);

namespace MysqlSqliteBridge;

/**
 * Tells SQLite which indexes are better than it supposes. Without statistics it takes any of them for one with ten rows for
 * each value, and a search in a large table may use one that is of no use, and take a thousand times longer.
 *
 * It says little more than that. PRAGMA optimize also says how many rows a table has, and how bad an index with few values
 * is. SQLite would leave an index alone that the next rows need: a connection that fills a small table would read all of
 * it in each search.
 */
final class Statistics
{
    /** Up to 1 MB, any index is good enough. */
    private const PAGES = 256;

    /** The values of a smaller table say nothing about the ones that will come. */
    private const ROWS = 1000;

    /** What SQLite supposes: the rows of a table, and the ones for each value of an index. */
    private const SUPPOSED = [1048576, 10];

    /** Next to the statistics, the pages of the file when they were made. SQLite skips a table that does not exist. */
    private const MARK = 'mysql_shim_pages';

    /** For the end of a connection: it does not wait for another one, and an error does not matter. */
    public static function refresh(\PDO $pdo): void
    {
        // Whoever has the PDO may go on with it, and may want its errors in another way.
        $errors = $pdo->getAttribute(\PDO::ATTR_ERRMODE);
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $timeout = $pdo->query('PRAGMA busy_timeout')->fetchColumn();
        $pdo->exec('PRAGMA busy_timeout = 0');
        try {
            $pages = $pdo->query('PRAGMA page_count')->fetchColumn();
            if ($pages >= self::PAGES && $pages >= 2 * self::pagesBefore($pdo)) {
                self::make($pdo, $pages);
            }
        } catch (\PDOException) {
            // The file is locked or damaged, there is a transaction, or SQLite has already undone this one.
        }
        $pdo->exec('PRAGMA busy_timeout = ' . $timeout);
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, $errors);
    }

    private static function pagesBefore(\PDO $pdo): int
    {
        return $pdo->query("SELECT 1 FROM sqlite_master WHERE name = 'sqlite_stat1'")->fetchColumn() === false
            ? 0 : (int) $pdo->query("SELECT stat FROM sqlite_stat1 WHERE tbl = '" . self::MARK . "'")->fetchColumn();
    }

    /** Of two bad indexes, the better one stays the better one: 30 rows are 12, and a million are 27. */
    public static function softened(int $rows): int
    {
        return $rows <= self::SUPPOSED[1] ? $rows : self::SUPPOSED[1] + (int) ceil(log($rows / self::SUPPOSED[1], 2));
    }

    private static function make(\PDO $pdo, int $pages): void
    {
        // An error when there is a transaction, of the application or of whoever has the PDO.
        $pdo->exec('BEGIN');
        try {
            // An index may be in the order of one.
            Collations::give($pdo);
            $pdo->exec('PRAGMA analysis_limit = 400');
            $pdo->exec('ANALYZE main');
            $write = $pdo->prepare('UPDATE sqlite_stat1 SET stat = ? WHERE rowid = ?');
            foreach ($pdo->query('SELECT rowid, stat FROM sqlite_stat1 WHERE CAST(stat AS INTEGER) >= ' . self::ROWS . ' AND idx IS NOT NULL')->fetchAll(\PDO::FETCH_KEY_PAIR) as $row => $stat) {
                // The rows of the table, and the ones for each value of the first column of the index, of the first two…
                $write->execute([implode(' ', [self::SUPPOSED[0], ...array_map(static fn (string $rows): int => self::softened((int) $rows), array_slice(explode(' ', $stat), 1))]), $row]);
            }
            $pdo->exec('DELETE FROM sqlite_stat1 WHERE CAST(stat AS INTEGER) <> ' . self::SUPPOSED[0]);
            $pdo->exec("INSERT INTO sqlite_stat1 (tbl, idx, stat) VALUES ('" . self::MARK . "', NULL, '$pages')");
            $pdo->exec('COMMIT');
        } catch (\Throwable) {
            // Another connection uses the file, it cannot be written, or a collation cannot compare. The next one will do it.
            $pdo->exec('ROLLBACK');
        }
    }
}
