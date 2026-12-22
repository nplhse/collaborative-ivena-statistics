<?php

declare(strict_types=1);

use Rector\Config\RectorConfig;
use Rector\Doctrine\Set\DoctrineSetList;
use Rector\Symfony\Set\SymfonySetList;

$entityPath = __DIR__.'/src/**/Domain/Entity/*';
$pluginEntityPath = __DIR__.'/plugins/*/src/Domain/Entity/*';

$config = RectorConfig::configure()
    ->withPaths([
        __DIR__.'/config',
        __DIR__.'/src',
        __DIR__.'/tests',
        __DIR__.'/plugins',
    ])
    ->withPhpSets(
        php85: true
    )
    ->withPreparedSets(
        codeQuality: true,
        typeDeclarations: true,
    )
    ->withComposerBased(
        symfony: true,
        phpunit: true,
        doctrine: true,
        twig: true,
    )
    ->withSets([
        SymfonySetList::CONFIGS,
        SymfonySetList::SYMFONY_CODE_QUALITY,
        SymfonySetList::SYMFONY_CONSTRUCTOR_INJECTION,
        DoctrineSetList::DOCTRINE_CODE_QUALITY,
        Zenstruck\Foundry\Utils\Rector\FoundrySetList::FOUNDRY_2_7,
    ])
    ->withSkip([
        // Fixtures for the wall clock PHPStan rules contain the patterns on purpose.
        __DIR__.'/tests/PHPStan/Unit/Rules/data',
        // Migrations of encounter schema plugins stay as generated, like the application's (not in the paths).
        __DIR__.'/plugins/*/migrations',
        // The plugin contract names the classes as text: with ::class it would depend on every released context (#2882).
        Rector\Php55\Rector\String_\StringClassNameToClassConstantRector::class => [__DIR__.'/src/Plugin/Contract/PluginApiSurface.php'],
        Rector\Php80\Rector\Class_\ClassPropertyAssignToConstructorPromotionRector::class => [$entityPath, $pluginEntityPath],
        Rector\Php81\Rector\Property\ReadOnlyPropertyRector::class => [$entityPath, $pluginEntityPath],
        Rector\TypeDeclaration\Rector\Property\TypedPropertyFromAssignsRector::class => [$entityPath, $pluginEntityPath],
    ])
    ->withCache(__DIR__.'/var/cache/rector')
    ->withParallel();

return static function (RectorConfig $rectorConfig) use ($config): void {
    $config($rectorConfig);

    // Rector's internal PHPStan caches reflection data with absolute vendor paths. In the shared system temp folder
    // a removed worktree leaves paths behind that break Rector in every other checkout (#1132), so keep it per checkout.
    $phpstanCacheDirectory = __DIR__.'/var/cache/rector-phpstan';
    if (!is_dir($phpstanCacheDirectory)) {
        mkdir($phpstanCacheDirectory, 0o777, true);
    }

    $rectorConfig->containerCacheDirectory($phpstanCacheDirectory);
};
