<?php

declare(strict_types=1);

/** Opt a disposable installed copy into one or more experiments. Never edit the checked-out library. */
$options = ['scan', 'classify', 'expressions', 'functions', 'collations'];
$enabled = isset($argv[2]) ? explode(',', $argv[2]) : $options;
$copy = isset($argv[1]) && $argv[1] !== '' ? realpath($argv[1]) : false;
if ($copy === false || is_dir("$copy/.git") || is_file("$copy/.git") || is_link("$copy/src")
    || !is_file("$copy/translator/load.php") || array_diff($enabled, $options) !== []) {
    fwrite(STDERR, 'Usage: php enable.php <fresh installed copy> [' . implode(',', $options) . "]\n");
    exit(2);
}

// C can skip these exact groups only. A new pattern requires another differential review.
require "$copy/autoload.php";
foreach ([
    ['classify', MysqlShim\PassthroughPolicy::class, 'RISKY', 'e66c793703ef57f062e11c88dcd3aafe4534f86dcfef11f560b1c28b742ba0cc'],
    ['expressions', MysqlShim\Rewriter::class, 'EXPRESSIONS', '7d97c18f4d8bcaa3f60aba3d562f94af536dbf466a39e30bb063122e15f743a8'],
] as [$option, $class, $constant, $expected]) {
    if (in_array($option, $enabled, true) && hash('sha256', serialize((new ReflectionClass($class))->getConstant($constant))) !== $expected) {
        throw new RuntimeException("Review the C prefilter before enabling it with the new $constant patterns");
    }
}

$patches = [];
if (in_array('scan', $enabled, true)) {
    $patches['SqlScanner']['$sqlite = \'\';'] = <<<'PHP'
        if (\function_exists('mysql_sqlite_bridge_scan')) {
                    return new ScannedSql(...\mysql_sqlite_bridge_scan($sql));
                }
                $sqlite = '';
        PHP;
}
if (in_array('classify', $enabled, true)) {
    $patches['PassthroughPolicy']['foreach (self::RISKY as $pattern)']
        = 'foreach (\function_exists(\'mysql_sqlite_bridge_classify\') && \mysql_sqlite_bridge_classify($skeleton) ? [] : self::RISKY as $pattern)';
}
if (in_array('expressions', $enabled, true)) {
    $patches['Rewriter']['self::matches(self::EXPRESSIONS, $skeleton)']
        = '((!\function_exists(\'mysql_sqlite_bridge_classify\') || !\mysql_sqlite_bridge_classify($skeleton, true)) && self::matches(self::EXPRESSIONS, $skeleton))';
}
$flags = (int) in_array('functions', $enabled, true) + 2 * (int) in_array('collations', $enabled, true);
if ($flags) {
    $open = <<<'PHP'
        method_exists(\PDO::class, 'connect') ? \PDO::connect('sqlite:' . $path) : new \PDO('sqlite:' . $path)
        PHP;
    $patches['Engine']['$pdo = ' . $open] = '$native = \function_exists(\'mysql_sqlite_bridge_open\');' . "\n"
        . '        $pdo = $native ? \mysql_sqlite_bridge_open(\'sqlite:\' . $path, ' . $flags . ') : (' . $open . ')';
    foreach ([1 => 'Functions', 2 => 'Collations'] as $bit => $class) {
        if ($flags & $bit) {
            $patches['Engine']["$class::register(\$pdo);"] = "$class::register(\$pdo, \$native);";
            $patches[$class]['function register(\PDO $pdo)'] = 'function register(\PDO $pdo, bool $native = false)';
        }
    }
}
if ($flags & 1) {
    foreach (['lower', 'upper', 'mysql_fold'] as $name) {
        $from = "self::define(\$pdo, '$name',";
        $patches['Functions'][$from] = '$native || ' . $from;
    }
}
if ($flags & 2) {
    $patches['Collations']['foreach (self::COMMON as $name) {'] = <<<'PHP'
        foreach (self::COMMON as $name) {
                    if ($native && str_ends_with($name, '_bin')) {
                        continue;
                    }
        PHP;
    $patches['Collations']['// The one that this library writes.'] = 'if ($native) { return; }';
}

$files = [];
foreach ($patches as $class => $edits) {
    $file = "$copy/src/$class.php";
    if (is_link($file) || !is_file($file) || !is_writable($file) || stat($file)['nlink'] !== 1) {
        throw new RuntimeException("Expected a writable file in the installed copy: $file");
    }
    $source = (string) file_get_contents($file);
    if (str_contains($source, 'mysql_sqlite_bridge_')) {
        throw new RuntimeException("Already patched $class");
    }
    foreach ($edits as $from => $to) {
        if (substr_count($source, $from) !== 1) {
            throw new RuntimeException("Source changed in $class: $from");
        }
        $source = str_replace($from, $to, $source);
    }
    $files[$file] = $source;
}
foreach ($files as $file => $source) {
    if (file_put_contents($file, $source) !== strlen($source)) {
        throw new RuntimeException("Could not write $file");
    }
}
