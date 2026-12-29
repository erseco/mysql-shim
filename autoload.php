<?php

declare(strict_types=1);

/**
 * Autoloader for applications that do not use Composer's (Moodle loads the
 * library from inside its own tree).
 *
 * Each class also gets the name that it had until version 0.2, in MysqlShim\. It is given when the class
 * loads, and not when somebody asks for it, because `catch` and `instanceof` do not ask.
 */
spl_autoload_register(static function (string $class): void {
    if (preg_match('~^(?:MysqlSqliteBridge|MysqlShim)\\\\(.+)$~D', $class, $match) !== 1) {
        return;
    }
    $file = __DIR__ . '/src/' . str_replace('\\', '/', $match[1]) . '.php';
    if (is_file($file)) {
        require_once $file;
        class_alias('MysqlSqliteBridge\\' . $match[1], 'MysqlShim\\' . $match[1]);
    }
});
