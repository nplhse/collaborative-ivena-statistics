<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\DependencyInjection;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Puts the core migrations path first. Plugin bundles prepend their paths, which lands them before the application's
 * own, and doctrine:migrations:diff without --namespace writes into the first path (#1725, #2895).
 */
final class CoreMigrationsFirstPass implements CompilerPassInterface
{
    private const string CONFIGURATION = 'doctrine.migrations.configuration';
    private const string CORE_NAMESPACE = 'DoctrineMigrations';

    #[\Override]
    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition(self::CONFIGURATION)) {
            return;
        }

        $definition = $container->getDefinition(self::CONFIGURATION);
        $core = [];
        $others = [];
        foreach ($definition->getMethodCalls() as $call) {
            if ('addMigrationsDirectory' === $call[0] && self::CORE_NAMESPACE === ($call[1][0] ?? null)) {
                $core[] = $call;
            } else {
                $others[] = $call;
            }
        }

        $definition->setMethodCalls([...$core, ...$others]);
    }
}
