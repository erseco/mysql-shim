<?php

declare(strict_types=1);

require __DIR__ . '/../../bootstrap.php';

// Run the existing suite against the disposable source copy, ahead of Composer.
spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'MysqlShim\\')) {
        $path = __DIR__ . '/../../../build/under-test/src/' . str_replace('\\', '/', substr($class, 10)) . '.php';
        if (is_file($path)) {
            require $path;
        }
    }
}, true, true);
