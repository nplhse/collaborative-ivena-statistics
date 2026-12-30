<?php

$finder = new PhpCsFixer\Finder()
    // Limit to application and test code. Migrations are intentionally excluded
    // to keep formatting/semantics changes scoped and predictable.
    ->in(__DIR__.'/src')
    ->in(__DIR__.'/tests')
    // Encounter schema plugins (ADR 037); their migrations are excluded like the application's.
    ->in(__DIR__.'/plugins')
    ->exclude('migrations')
    ->exclude('var')
    // Fixtures for the wall clock PHPStan rules contain the patterns on purpose.
    ->exclude('PHPStan/Unit/Rules/data')
    // Written by Symfony when the container of the test installation is built with debug.
    ->notPath('Fixtures/Installation/config/reference.php')
;

return new PhpCsFixer\Config()
    ->setRiskyAllowed(true)
    ->setRules([
        '@Symfony' => true,

        // Do not edit @psalm-suppress comments
        'phpdoc_to_comment' => [
            'ignored_tags' => ['psalm-suppress'],
        ],
        // Adds `declare(strict_types=1);` to PHP files
        'declare_strict_types' => [
            'preserve_existing_declaration' => true,
        ],
    ])
    ->setFinder($finder)
;
