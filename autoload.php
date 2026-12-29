<?php

declare(strict_types=1);

/**
 * Autoloader for applications that do not use Composer's (Moodle loads the
 * library from inside its own tree).
 */
spl_autoload_register(static function (string $class): void {
    // The name until 0.2. The configuration of sites that are already installed has it.
    if (strncmp($class, 'MysqlShim\\', 10) === 0) {
        $name = 'MysqlSqliteBridge\\' . substr($class, 10);
        if (class_exists($name)) {
            class_alias($name, $class);
        }

        return;
    }
    if (strncmp($class, 'MysqlSqliteBridge\\', 18) !== 0) {
        return;
    }
    $file = __DIR__ . '/src/' . str_replace('\\', '/', substr($class, 18)) . '.php';
    if (is_file($file)) {
        require $file;
    }
});
