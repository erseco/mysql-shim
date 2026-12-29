<?php

declare(strict_types=1);

/** What the tools of this directory share. shape() needs the lexer of the translator. */

/**
 * What bench.php and request.php time, with the same journal: "lib" is an installed copy of the library, and "alone" is
 * the translator of WordPress without it. The translator is not asked for the names of the columns, which takes it more
 * time. The library always gives them.
 *
 * @return \Closure(string): list<list<mixed>>
 */
function open_version(string $mode, string $copy, string $file, string $database): \Closure
{
    if ($mode === 'lib') {
        require $copy . '/autoload.php';
        $engine = MysqlSqliteBridge\Engine::open($file, ['database' => $database, 'mysql_version' => 80400, 'pragmas' => ['journal_mode = WAL', 'synchronous = NORMAL']]);

        return static fn (string $statement): array => $engine->query($statement)->rows;
    }
    require $copy . '/load.php';
    $driver = new WP_MySQL_On_SQLite("mysql-on-sqlite:path=$file;dbname=$database", null, null, ['mysql_version' => 80400]);

    return static function (string $statement) use ($driver): array {
        $result = $driver->query($statement);

        return $result->columnCount() > 0 ? $result->fetchAll(PDO::FETCH_NUM) : [];
    };
}

/** @return \Generator<int, array<string, mixed>> The entries of a trace, with the statement in "sql". */
function read_trace(string $file): \Generator
{
    $lines = fopen($file, 'r') ?: throw new RuntimeException("Cannot read $file");
    while (($line = fgets($lines)) !== false) {
        $entry = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
        $entry['sql'] ??= base64_decode((string) $entry['base64'], true);
        yield $entry;
    }
}

/**
 * A statement without what changes from one call to the next. It keeps what may change its meaning:
 * the kind of each literal, whether a string looks like a number or a date, and NULL.
 */
function shape(string $sql): string
{
    $out = [];
    foreach ((new WP_MySQL_Lexer($sql))->remaining_tokens() as $token) {
        $out[] = match ($token->id) {
            WP_MySQL_Lexer::INT_NUMBER, WP_MySQL_Lexer::LONG_NUMBER, WP_MySQL_Lexer::ULONGLONG_NUMBER => $token->get_bytes() === '0' ? '0' : '1',
            WP_MySQL_Lexer::DECIMAL_NUMBER, WP_MySQL_Lexer::FLOAT_NUMBER => '1.5',
            WP_MySQL_Lexer::HEX_NUMBER, WP_MySQL_Lexer::BIN_NUMBER => "x'00'",
            WP_MySQL_Lexer::SINGLE_QUOTED_TEXT, WP_MySQL_Lexer::DOUBLE_QUOTED_TEXT => literal_kind($token->get_value()),
            WP_MySQL_Lexer::EOF => '',
            default => $token->get_bytes(),
        };
    }
    $shape = trim(implode(' ', $out));
    // Lists of values and rows of an INSERT: one, a few or many.
    $item = "(?:[01]|1\\.5|x'00'|'[^']*'|NULL)";
    $shape = (string) preg_replace_callback(
        "~($item)((?: , $item)+)(?= \\))~",
        static fn (array $m): string => ($n = substr_count($m[2], ' , ') + 1) < 4 || preg_match('~^(?: , ' . preg_quote($m[1], '~') . ')+$~', $m[2]) !== 1 ? $m[0] : $m[1] . ($n < 20 ? ' , …few' : ($n < 1000 ? ' , …tens' : ' , …thousands')),
        $shape,
    );

    return (string) preg_replace("~\\bVALUES (\\((?:[^()']++|'[^']*'|\\([^()]*\\))*+\\))(?: , \\((?:[^()']++|'[^']*'|\\([^()]*\\))*+\\))+~i", 'VALUES $1 , …rows', $shape);
}

function literal_kind(string $value): string
{
    return match (true) {
        $value === '' => "''",
        preg_match('~^-?\d+$~D', $value) === 1 => "'1'",
        is_numeric($value) => "'1.5'",
        preg_match('~^\d{4}-\d{1,2}-\d{1,2}$~D', $value) === 1 => "'2024-01-31'",
        preg_match('~^\d{4}-\d{1,2}-\d{1,2}[ T]\d{1,2}:~', $value) === 1 => "'2024-01-31 10:00:00'",
        str_contains($value, '%') => "'%s%'",
        preg_match('~[^\x00-\x7f]~', $value) === 1 => "'ñ'",
        default => "'s'",
    };
}
