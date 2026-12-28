        // Observe the existing statement, including the first 500-row writer callback.
        // A generator over fetchAll() would have no incremental PDO pulls.
        final class ExportStatement extends PDOStatement
        {
            public static int $pulls = 0;

            public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
            {
                if ($this->queryString === 'SELECT * FROM `export_rows`') {
                    ++self::$pulls;
                }

                return parent::fetch($mode, $cursorOrientation, $cursorOffset);
            }
        }

        $database = $observed ?? $session->engine;
        $database->query('CREATE TABLE export_rows (id INT NOT NULL PRIMARY KEY, label TEXT, missing TEXT)');
        $pdo = $database->pdo();
        $label = str_pad('Canción niño Ελληνικά العربية ', 1024, 'x');
        $pdo->prepare('WITH RECURSIVE seq(i) AS (VALUES(1) UNION ALL SELECT i+1 FROM seq WHERE i<20000)
            INSERT INTO export_rows SELECT i, ?, NULL FROM seq')->execute([$label]);
        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [ExportStatement::class]);
        $facts['rows'] = $facts['batches'] = 0;
        $export->rows('export_rows', static function (string $chunk) use (&$facts, $label): void {
            if (str_starts_with($chunk, 'INSERT INTO ')) {
                if ($chunk !== "INSERT INTO `export_rows` (`id`, `label`, `missing`) VALUES\n") {
                    throw new RuntimeException('Unexpected table or columns');
                }
                $facts['firstBatchPulls'] ??= ExportStatement::$pulls;
                ++$facts['batches'];
            } elseif (str_starts_with($chunk, '(')) {
                for ($i = 0, $offset = 0; $i < 500; ++$i) {
                    $id = ++$facts['rows'];
                    $expected = "($id,'$label',NULL)" . ($i === 499 ? ";\n" : ",\n");
                    if (substr_compare($chunk, $expected, $offset, strlen($expected)) !== 0) {
                        throw new RuntimeException('Unexpected exported value at row ' . $id);
                    }
                    $offset += strlen($expected);
                }
                if ($offset !== strlen($chunk)) {
                    throw new RuntimeException('Unexpected trailing data');
                }
            }
        });
        $facts['pulls'] = ExportStatement::$pulls;
        $database->query('DROP TABLE export_rows');
