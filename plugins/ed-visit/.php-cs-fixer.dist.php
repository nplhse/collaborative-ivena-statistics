<?php

declare(strict_types=1);

// PHP-CS-Fixer with the rules of the application (ADR 057), only for the plugin's own code. APP names the folder of
// the application, by default ../.. (the plugin inside the application repository).
$application = getenv('APP') ?: dirname(__DIR__, 2);

/** @var PhpCsFixer\Config $config */
$config = require $application.'/.php-cs-fixer.dist.php';

return $config
    ->setCacheFile(__DIR__.'/.php-cs-fixer.cache')
    ->setFinder(new PhpCsFixer\Finder()
        ->in(__DIR__)
        // Migrations stay as generated, like the application's.
        ->exclude(['migrations', 'var'])
    );
