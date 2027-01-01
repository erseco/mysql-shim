<?php

declare(strict_types=1);

namespace MysqlSqliteBridge\Tests;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bin/patch-translator.php';

final class TranslatorPatchTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/shim-translator-' . bin2hex(random_bytes(4));
        foreach (['sqlite', 'mysql', 'parser'] as $part) {
            mkdir($this->directory . '/' . $part, 0777, true);
        }
        file_put_contents($this->directory . '/version.php', "<?php\ndefine( 'SQLITE_DRIVER_VERSION', '" . TRANSLATOR_VERSION . "' );\n");
        $files = [];
        foreach (translator_patches() as $patch) {
            $files[$patch['file']] = ($files[$patch['file']] ?? "<?php\n") . $patch['from'];
        }
        foreach ($files as $file => $source) {
            file_put_contents($this->directory . '/' . $file, $source);
        }
    }

    protected function tearDown(): void
    {
        unlink($this->directory . '/version.php');
        foreach (['sqlite', 'mysql', 'parser'] as $part) {
            array_map(unlink(...), glob($this->directory . '/' . $part . '/*') ?: []);
            rmdir($this->directory . '/' . $part);
        }
        rmdir($this->directory);
    }

    public function testThePatchesApplyOnceAndOnlyOnce(): void
    {
        self::assertSame(array_keys(translator_patches()), patch_translator($this->directory));
        $patched = file_get_contents($this->directory . '/sqlite/class-wp-mysql-on-sqlite.php');
        self::assertStringContainsString('$mysql_collations ??= \MysqlSqliteBridge\Collations::mysql( $this->connection->get_pdo(), $table_is_temporary, null === $new_table_name ? null : $table_name, fn () => array_column( $column_info, \'COLLATION_NAME\', \'COLUMN_NAME\' ) );', $patched);
        self::assertStringContainsString('\MysqlSqliteBridge\Collations::column( $mysql_collations,', $patched);
        foreach (['session-defaults', 'session-default-value', 'set-utf8-names',
            'function-calls', 'keyword-function-calls', 'having-without-group-by', 'month-arithmetic', 'trim-function', 'empty-information-schema-tables', 'update-with-outer-join', 'update-list-value', 'substring-function', 'show-create-collation',
            'automatic-column-clock', 'automatic-update-value', 'automatic-sqlite-default', 'show-automatic-default', 'show-automatic-update',
            'temporal-default-modes', 'time-precision', 'store-time', 'store-datetime', 'ignore-invalid-dates', 'insert-supplied-id', 'insert-ignore-null', 'update-ignore-null', 'insert-omitted-default', 'insert-enum-default', 'insert-list-default', 'insert-set-default', 'insert-value-count', 'insert-query-value-count', 'insert-query-columns', 'insert-query-source',
            'delete-tables', 'delete-with-one-alias', 'update-join-condition', 'alter-drop-missing', 'alter-change-missing', 'alter-column-position', 'show-create-missing', 'show-index-missing', 'show-spatial-key', 'show-index-condition', 'show-condition', 'geometry-types', 'alter-copy-types', 'alter-copy-arguments', 'alter-copy-columns', 'append-nullable-column', 'alter-temporal-columns', 'add-column-implicit-default', 'add-date-function', 'column-limit-check', 'column-default-length', 'insert-column-limit', 'update-column-limit',
            'calculated-found-rows', 'update-list-default', 'update-changed-rows-condition', 'upsert-changed-rows', 'replace-affected-rows'] as $name) {
            self::assertStringContainsString('// mysql-sqlite-bridge: ' . $name . '.', $patched);
        }
        self::assertSame(1, substr_count($patched, TRANSLATOR_PATCHES['previous-found-rows']['to']));
        // Single columns of a query have no room for a comment.
        self::assertSame(1, substr_count($patched, TRANSLATOR_PATCHES['alter-original-types']['to']));
        self::assertSame(1, substr_count($patched, TRANSLATOR_PATCHES['insert-column-length']['to']));
        self::assertSame(1, substr_count($patched, TRANSLATOR_PATCHES['update-column-length']['to']));
        $builder = file_get_contents($this->directory . '/sqlite/class-wp-sqlite-information-schema-builder.php');
        self::assertStringContainsString("'referential_constraints'", $builder);
        self::assertStringContainsString("'key_column_usage'", $builder);
        self::assertStringContainsString("'check_constraints'", $builder);
        self::assertStringContainsString('// mysql-sqlite-bridge: table-collation.', $builder);
        foreach (['automatic-default', 'automatic-update-type', 'automatic-update-arguments', 'automatic-update', 'temporal-default-driver', 'temporal-signed-default', 'temporal-literal-default'] as $name) {
            self::assertStringContainsString('// mysql-sqlite-bridge: ' . $name . '.', $builder);
        }
        self::assertStringContainsString('// mysql-sqlite-bridge: decimal-zero-precision.', $builder);
        self::assertStringContainsString('// mysql-sqlite-bridge: column-default-collation.', $builder);
        self::assertStringContainsString('-- mysql-sqlite-bridge: column-key.', $builder);
        self::assertStringContainsString(TRANSLATOR_PATCHES['drop-table-constraints']['from'], $builder);
        // Many patches change this file, and it says once that it is not the one of upstream.
        self::assertStringStartsWith(TRANSLATOR_NOTICE, $patched);
        self::assertSame(1, substr_count($patched, TRANSLATOR_NOTICE));

        self::assertSame([], patch_translator($this->directory));
        self::assertSame($patched, file_get_contents($this->directory . '/sqlite/class-wp-mysql-on-sqlite.php'));
        self::assertSame($builder, file_get_contents($this->directory . '/sqlite/class-wp-sqlite-information-schema-builder.php'));
    }

    public function testThePiecesOfADiff(): void
    {
        $diff = "Where it comes from.\n\ndiff --git a/x/one.php b/x/one.php\nindex 1..2 100644\n--- a/x/one.php\n+++ b/x/one.php\n@@ -1,3 +1,3 @@ class A {\n \ta\n-\tb\n+\tB\n \n"
            . "@@ -9,2 +9,3 @@\n c\n+--d\n e\ndiff --git a/two.php b/two.php\n--- a/two.php\n+++ b/two.php\n@@ -1 +1 @@\n-f\n+g\n";

        self::assertSame([
            'speed 1' => ['file' => 'x/one.php', 'from' => "\ta\n\tb\n\n", 'to' => "\ta\n\tB\n\n"],
            'speed 2' => ['file' => 'x/one.php', 'from' => "c\ne\n", 'to' => "c\n--d\ne\n"],
            'speed 3' => ['file' => 'two.php', 'from' => "f\n", 'to' => "g\n"],
        ], patches_in($diff));
    }

    public function testAnotherVersionIsRejected(): void
    {
        file_put_contents($this->directory . '/version.php', "<?php\ndefine( 'SQLITE_DRIVER_VERSION', '9.9.9' );\n");

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('does not hold version ' . TRANSLATOR_VERSION);
        patch_translator($this->directory);
    }

    public function testAMissingDirectoryIsRejected(): void
    {
        $this->expectException(\RuntimeException::class);

        patch_translator($this->directory . '/nope');
    }

    public function testUpstreamTextThatChangedIsAnError(): void
    {
        file_put_contents($this->directory . '/sqlite/class-wp-mysql-on-sqlite.php', "<?php\n// rewritten upstream\n");

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Cannot apply "binary-column-collation"');
        patch_translator($this->directory);
    }

    public function testTheInstalledTranslatorIsPatched(): void
    {
        // On a copy: the patcher writes what is missing, and the next run would find nothing wrong.
        foreach (['version.php', ...array_unique(array_column(translator_patches(), 'file'))] as $file) {
            copy(dirname(MYSQL_SHIM_TRANSLATOR) . '/' . $file, $this->directory . '/' . $file);
        }
        self::assertSame([], patch_translator($this->directory), 'Run bin/build-translator.sh.');
    }
}
