<?php

declare(strict_types=1);

/**
 * Makes an installed copy of the library write down every statement that it gets:
 *
 *     bin/build-dist.sh <copy>
 *     php tests/workload/instrument.php <copy> <trace file>
 *
 * The trace has one JSON object per line. The text in "<trace file>.step", if there is such a file,
 * names what the application was doing. A trace has the values of the statements: only use made up data.
 */
[, $copy, $trace] = $argv + [1 => '', ''];
$engine = $copy . '/src/Engine.php';
if ($trace === '' || !is_file($engine)) {
    fwrite(STDERR, "Usage: php tests/workload/instrument.php <installed copy> <trace file>\n");
    exit(2);
}

$source = (string) file_get_contents($engine);
foreach ([
    ['public function query(string $sql): Result', "public function query(string \$sql): Result\n    {\n        return Trace::record(\$this, \$sql, \$this->answer(...));\n    }\n\n    private function answer(string \$sql): Result"],
    ['return $this->query($sql);', 'return $this->answer($sql);'],
    ['} catch (\PDOException) {', "} catch (\\PDOException \$e) {\n                    Trace::\$refused = \$e->getMessage();"],
] as [$from, $to]) {
    if (substr_count($source, $from) !== 1) {
        fwrite(STDERR, "Not instrumented: Engine.php has changed, or it already is. Missing: $from\n");
        exit(1);
    }
    $source = str_replace($from, $to, $source);
}
$class = str_replace('__TRACE__', var_export($trace, true), (string) file_get_contents(__DIR__ . '/Trace.php'));
file_put_contents($copy . '/src/Trace.php', $class);
file_put_contents($engine, $source);
echo "Instrumented: $copy writes $trace\n";
