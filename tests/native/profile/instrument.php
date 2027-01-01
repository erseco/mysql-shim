<?php

declare(strict_types=1);

// Usage: php instrument.php <installed copy> <new directory> [cache|detail]
[, $source, $target] = $argv + [1 => '', 2 => ''];
$source = $source === '' ? false : realpath($source);
$parent = realpath(dirname($target));
if (!$source || !$parent || $target === '' || str_starts_with($parent . '/', $source . '/')
    || !is_file($source . '/autoload.php') || !is_file($source . '/translator/load.php')
    || file_exists($target) || !mkdir($target, 0700)) {
    throw new RuntimeException('Supply an installed library and an unused output path');
}
foreach (['src', 'translator'] as $directory) {
    $root = $source . '/' . $directory;
    mkdir($target . '/' . $directory);
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
    foreach ($files as $file) {
        $dest = $target . '/' . $directory . substr($file->getPathname(), strlen($root));
        if ($file->isLink() || !($file->isDir() ? mkdir($dest) : copy($file->getPathname(), $dest))) {
            throw new RuntimeException('Copy failed');
        }
    }
}
copy($source . '/autoload.php', $target . '/autoload.php');
$replace = static function (string $file, string $from, string $to) use ($target): void {
    $path = $target . '/' . $file . '.php';
    $source = str_replace($from, $to, file_get_contents($path), $count);
    if ($count !== 1 || !file_put_contents($path, $source)) {
        throw new RuntimeException("Check the probe in $file against this revision");
    }
};
$detail = ($argv[3] ?? '') === 'detail';
if (!$detail && isset($argv[3])) {
    if ($argv[3] !== 'cache') {
        throw new RuntimeException('Unknown experiment');
    }
    // A cached PDOStatement can retain old column names across a same-width schema change.
    $replace('src/Schema', 'final class Schema' . "\n{", 'final class Schema' . "\n{" . "\n" . '    public array $idle = [];');
    $replace('src/Schema', 'public function forget(): void' . "\n    {", 'public function forget(): void' . "\n    {\n" . '        $this->idle = [];');
    $path = $target . '/src/Engine.php';
    $code = file_get_contents($path);
    $needle = '$statement = $this->pdo->query(';
    $member = 'final class Engine' . "\n" . '{';
    foreach ([$needle, $member] as $string) {
        if (substr_count($code, $string) !== 1) {
            throw new RuntimeException('Check the direct execution path on this revision');
        }
    }
    $code = str_replace($member, $member . <<<'PHP'

    public int $statementHits = 0;

    private function take(string $kind, string $sql): \PDOStatement
    {
        if ($kind !== PassthroughPolicy::SELECT || !$this->schema->refresh() || !isset($this->schema->idle[$sql])) {
            return $this->pdo->query($sql);
        }
        ++$this->statementHits;
        $stmt = $this->schema->idle[$sql];
        unset($this->schema->idle[$sql]);
        $stmt->execute();

        return $stmt;
    }

PHP, $code);
    $code = str_replace($needle, '$statement = $this->take($kind, ', $code);
    $offset = strpos($code, 'Result::read($statement, $doubles', strpos($code, '$statement = $this->take('));
    if ($offset === false || $offset > strpos($code, '$rows = $statement->rowCount();')) {
        throw new RuntimeException('Cannot find SELECT materialization');
    }
    $read = substr($code, $offset, strpos($code, ';', $offset) - $offset + 1);
    // Older copies return immediately. A bound read already belongs to the engine's own cache.
    $code = str_replace('return ' . $read, '$result = ' . $read . ' return $result;', $code);
    $code = str_replace($read, $read . <<<'PHP'

            if (!isset($key)) {
                $statement->closeCursor();
                if (count($this->schema->idle) >= 32) {
                    unset($this->schema->idle[array_key_first($this->schema->idle)]);
                }
                $this->schema->idle[$statement->queryString] = $statement;
            }
PHP, $code, $count);
    if ($count !== 1 || !file_put_contents($path, $code)) {
        throw new RuntimeException('Could not write experiment');
    }
    exit;
}
copy(__DIR__ . '/Profile.php', $target . '/src/Profile.php');
require $target . '/autoload.php';
require $target . '/translator/load.php';

$methods = [
    'Engine' => ['runDirectly' => 'direct', 'translate' => 'translate', 'translator' => 'lazyLoad', 'directKind' => 'policy'],
    'SqlScanner' => ['scan' => 'scan'],
    'CannedAnswers' => ['answer' => 'canned'],
    'PassthroughPolicy' => ['directKind' => 'classify'],
    'Schema' => ['refresh' => 'schemaVersion', 'remember' => 'metadata', 'has' => 'types', 'columns' => 'columns'],
    'Rewriter' => ['rewrite' => 'rewrite', 'names' => 'names', 'matches' => 'matches'],
    'Expressions' => ['rewrite' => 'expressions', '__construct' => 'tokenize', 'matchParentheses' => 'balance'],
    'Result' => ['read' => 'read'],
    'QueryException' => ['from' => 'errors'],
    'WP_MySQL_On_SQLite' => ['query' => 'wordpress', 'parse_statement' => 'ast'],
    'WP_MySQL_Lexer' => ['remaining_tokens' => 'lex'],
    'WP_Parser' => ['parse' => 'parse'],
    'WP_MySQL_On_SQLite_Statement' => ['getColumnMetadata' => 'columnMeta'],
];
if (method_exists(MysqlSqliteBridge\Rewriter::class, 'shape')) {
    $methods['Rewriter']['shape'] = 'shape';
}
if ($detail) {
    $methods['Rewriter']['hasExpressions'] = 'needsPass';
    $methods['Expressions'] += [
        'statement' => 'walk', 'lookUp' => 'lookUp', 'store' => 'store', 'comparison' => 'comparison',
        'term' => 'term', 'item' => 'item', 'named' => 'named', 'expression' => 'expression',
    ];
}
foreach ($methods as $class => $probes) {
    $class = str_starts_with($class, 'WP_') ? $class : 'MysqlSqliteBridge\\' . $class;
    foreach ($probes as $method => $key) {
        $reflection = new ReflectionMethod($class, $method);
        $file = $reflection->getFileName();
        if (!str_starts_with($file, realpath($target) . '/')) {
            throw new RuntimeException('Probes must only touch the disposable copy');
        }
        $lines = file($file);
        $start = $reflection->getStartLine() - 1;
        $end = $reflection->getEndLine() - 1;
        while ($start < $end && !str_contains($lines[$start], '{')) {
            ++$start;
        }
        if ($start >= $end || trim($lines[$end]) !== '}') {
            throw new RuntimeException("Cannot instrument $class::$method");
        }
        // Keep original line numbers for the other methods of this class.
        $lines[$start] = rtrim($lines[$start]) . ' $priorNs = \MysqlSqliteBridge\Profile::$accounted; $enteredNs = hrtime(true); try {' . "\n";
        $lines[$end] = '} finally { \MysqlSqliteBridge\Profile::end(' . var_export($key, true) . ', $enteredNs, $priorNs); }' . $lines[$end];
        if (!file_put_contents($file, implode('', $lines))) {
            throw new RuntimeException("Cannot write $file");
        }
    }
}
$replace('src/Engine', '$statement = $this->pdo->query($sqlite);', '$statement = Profile::query($this->pdo, $sqlite);');
if (str_contains(file_get_contents($target . '/src/Engine.php'), '$this->schema->prepared[')) {
    $replace('src/Engine', '$this->pdo->prepare($key)', 'Profile::prepare($this->pdo, $key)');
    $params = str_contains(file_get_contents($target . '/src/Engine.php'), 'PassthroughPolicy::integerFilter') ? '$integer === null ? $scan->literals : null' : '$scan->literals';
    $replace('src/Engine', '$statement->execute(' . $params . ')', 'Profile::execute($statement, ' . $params . ')');
}
if (str_contains(file_get_contents($target . '/src/Engine.php'), '$this->pdo->prepare($upsert)')) {
    $replace('src/Engine', '$this->pdo->prepare($upsert)', 'Profile::prepare($this->pdo, $upsert)');
    $replace('src/Engine', '$statement->execute($scan->literals)', 'Profile::execute($statement, $scan->literals)');
}
$replace('src/Engine', '// SQLite undoes a failed statement.', 'Profile::count("refused"); // SQLite undoes a failed statement.');
$replace('src/Functions', '->createFunction($name, $function,', '->createFunction($name, Profile::callback("fn:$name", $function),');
$replace('src/Functions', '->sqliteCreateFunction($name, $function,', '->sqliteCreateFunction($name, Profile::callback("fn:$name", $function),');
$replace('src/Collations', '->createCollation($name, $compare)', '->createCollation($name, Profile::callback("cmp:$name", $compare))');
$replace('src/Collations', '->sqliteCreateCollation($name, $compare)', '->sqliteCreateCollation($name, Profile::callback("cmp:$name", $compare))');
$replace('src/Schema', '$answer ??= $ask();', 'if ($answer !== null) Profile::count("metadataHit"); $answer ??= $ask();');
$replace('translator/sqlite/class-wp-mysql-on-sqlite', '$entry = $this->ast_cache[ $key ];', '\MysqlSqliteBridge\Profile::count("astHit"); $entry = $this->ast_cache[ $key ];');
$replace(
    'translator/sqlite/class-wp-sqlite-connection',
    '$stmt = $this->pdo->prepare( $sql );' . "\n\t\t" . '$stmt->execute( $params );',
    '$stmt = \MysqlSqliteBridge\Profile::query($this->pdo, $sql, $params);',
);

if (isset($methods['Rewriter']['shape'])) {
    $replace('src/Engine', 'if ($kind === null) {', <<<'PHP'
        Profile::count($shape === null ? 'noShape' : ($kind === null ? 'shapeMiss' : 'shapeHit'));
                    if ($kind === null) {
        PHP);
}
$replace('src/Expressions', 'return $rewritten ?? $sql;', <<<'PHP'
    Profile::count($rewritten === null ? 'notParsed' : ($rewritten === $sql ? 'unchanged' : 'changed'));
            if ($doubles) Profile::count('typedResult');
            return $rewritten ?? $sql;
    PHP);
$replace('src/Expressions', '$rewritten = $pass->statement();', 'Profile::count("pass" . $i); $rewritten = $pass->statement();');
if ($detail) {
    $replace('src/Rewriter', '$writes = isset($statement[2]);', 'Profile::$trigger = "schema"; $writes = isset($statement[2]);');
    $replace('src/Rewriter', '$expressions = ', 'Profile::$trigger = "other"; $expressions = ');
    foreach ([
        'roundOrAssign' => 'preg_match(self::ASSIGNED, $skeleton) === 1)) {',
        'aggregate' => 'self::names(implode(\' \', $added[1])))) {',
        'dateOrDecimal' => match (true) {
            str_contains(file_get_contents($target . '/src/Rewriter.php'), 'self::needsLiterals($scan, $writes,') => 'if (self::needsLiterals($scan, $writes, $schema)) {',
            method_exists(MysqlSqliteBridge\Rewriter::class, 'needsLiterals') => 'if (self::needsLiterals($scan, $writes)) {',
            isset($methods['Rewriter']['shape']) => '($writes && preg_grep(self::DECIMAL, $scan->literals) !== [])) {',
            default => '\d+)$~Di\', $literal) === 1)) {',
        },
    ] as $why => $guard) {
        $replace('src/Rewriter', $guard, $guard . ' Profile::$trigger = "' . $why . '";');
    }
    $replace('src/Expressions', 'return $rewritten ?? $sql;', <<<'PHP'
        $verb = preg_match('/^\s*(INSERT|SELECT|DELETE|REPLACE|UPDATE|WITH)\b/i', $sql, $m) ? strtoupper($m[1]) : 'other';
                    $outcome = $rewritten === null ? 'unparsed' : ($sql !== $rewritten ? 'changed' : ($doubles ? 'types' : 'same'));
                    Profile::count("walker:$verb:$outcome:" . Profile::$trigger);
                    return $rewritten ?? $sql;
        PHP);
    if (method_exists(MysqlSqliteBridge\Expressions::class, 'listedValue')) {
        $replace(
            'src/Expressions',
            '$value = $this->listedValue();',
            '$value = $this->listedValue(); Profile::count($value === null ? "fullExpression" : "listedValue");',
        );
    }
    // Separate diagnostic run. Every pattern gets two timestamps, including misses.
    $replace('src/Rewriter', 'foreach ($patterns as $pattern) {', 'foreach ($patterns as $index => $pattern) {');
    $replace('src/Rewriter', 'if (preg_match($pattern, $text) === 1) {', <<<'PHP'
        $key = ($patterns === self::EXPRESSIONS ? 'expressionPattern' : 'datePattern') . $index;
                    $start = hrtime(true);
                    $matched = preg_match($pattern, $text) === 1;
                    Profile::end($key, $start, Profile::$accounted);
                    if ($matched) {
                        Profile::count($key . 'Hit');
                        Profile::$trigger = $key;
        PHP);
}
