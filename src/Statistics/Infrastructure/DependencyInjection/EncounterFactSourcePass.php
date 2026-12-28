<?php

declare(strict_types=1);

namespace App\Statistics\Infrastructure\DependencyInjection;

use App\Plugin\Contract\PluginBundleInterface;
use App\Statistics\Application\FactSource\EncounterFactSourceValidator;
use App\Statistics\Contract\FactSource\EncounterFactSourceProviderInterface;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\LogicException;

/**
 * Stops the container build when an encounter fact source of a plugin is invalid (ADR 059, "Lifecycle, performance and
 * validation"), so a broken definition never reaches a statistics query.
 */
final class EncounterFactSourcePass implements CompilerPassInterface
{
    #[\Override]
    public function process(ContainerBuilder $container): void
    {
        $factSources = [];
        foreach (array_keys($container->findTaggedServiceIds(EncounterFactSourceProviderInterface::TAG)) as $serviceId) {
            $class = $container->getParameterBag()->resolveValue($container->getDefinition($serviceId)->getClass() ?? $serviceId);
            if (!\is_string($class) || !is_a($class, EncounterFactSourceProviderInterface::class, true)) {
                throw new LogicException(\sprintf('The encounter fact source provider "%s" has no class that implements %s.', $serviceId, EncounterFactSourceProviderInterface::class));
            }
            $factSources[$class] = $class::factSources();
        }

        /** @var array<string, class-string> $bundles */
        $bundles = $container->getParameter('kernel.bundles');
        $pluginKeys = [];
        foreach ($bundles as $bundle) {
            if (is_a($bundle, PluginBundleInterface::class, true)) {
                $pluginKeys[] = $bundle::pluginKey();
            }
        }

        $problems = EncounterFactSourceValidator::problems($factSources, $pluginKeys);
        if ([] !== $problems) {
            throw new LogicException(implode(' ', $problems));
        }
    }
}
