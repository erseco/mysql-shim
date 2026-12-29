<?php

declare(strict_types=1);

return (new PhpCsFixer\Config())
    ->setRiskyAllowed(true)
    ->setCacheFile(__DIR__ . '/.cache/php-cs-fixer.json')
    ->setRules([
        '@PER-CS' => true,
        'function_declaration' => ['closure_fn_spacing' => 'one'],
        'declare_strict_types' => true,
        'no_unused_imports' => true,
        'ordered_imports' => true,
        'single_quote' => true,
    ])
    ->setFinder(PhpCsFixer\Finder::create()->in([__DIR__ . '/bin', __DIR__ . '/src', __DIR__ . '/tests'])->append([__DIR__ . '/autoload.php', __DIR__ . '/mysqli.php', __FILE__]));
