<?php

declare(strict_types=1);

namespace App\Statistics\Infrastructure\DependencyInjection;

use App\Plugin\Contract\PluginBundleInterface;
use App\Statistics\Application\Widget\StatisticsWidgetValidator;
use App\Statistics\Contract\Widget\StatisticsWidgetProviderInterface;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\LogicException;

/**
 * Stops the container build when a statistics widget of a plugin is invalid (ADR 059, "Lifecycle, performance and
 * validation").
 */
final class StatisticsWidgetPass implements CompilerPassInterface
{
    #[\Override]
    public function process(ContainerBuilder $container): void
    {
        $providers = [];
        foreach (array_keys($container->findTaggedServiceIds(StatisticsWidgetProviderInterface::TAG)) as $serviceId) {
            $class = $container->getParameterBag()->resolveValue($container->getDefinition($serviceId)->getClass() ?? $serviceId);
            if (!\is_string($class) || !is_a($class, StatisticsWidgetProviderInterface::class, true)) {
                throw new LogicException(\sprintf('The statistics widget provider "%s" has no class that implements %s.', $serviceId, StatisticsWidgetProviderInterface::class));
            }
            $providers[] = $class;
        }

        /** @var array<string, class-string> $bundles */
        $bundles = $container->getParameter('kernel.bundles');
        $pluginKeys = [];
        foreach ($bundles as $bundle) {
            if (is_a($bundle, PluginBundleInterface::class, true)) {
                $pluginKeys[] = $bundle::pluginKey();
            }
        }

        $problems = StatisticsWidgetValidator::problems($providers, $pluginKeys);
        if ([] !== $problems) {
            throw new LogicException(implode(' ', $problems));
        }
    }
}
