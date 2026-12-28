<?php

declare(strict_types=1);

namespace App\Statistics\Application\Widget;

use App\Statistics\Contract\Widget\StatisticsWidgetProviderInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * The widget providers of the installed plugins. StatisticsWidgetPass has validated them when the container was built.
 */
final readonly class StatisticsWidgetRegistry
{
    /**
     * @param iterable<StatisticsWidgetProviderInterface> $providers
     */
    public function __construct(
        #[AutowireIterator(StatisticsWidgetProviderInterface::TAG)]
        private iterable $providers,
    ) {
    }

    /**
     * @return iterable<StatisticsWidgetProviderInterface>
     */
    public function all(): iterable
    {
        return $this->providers;
    }

    public function forPlugin(string $pluginKey): ?StatisticsWidgetProviderInterface
    {
        foreach ($this->providers as $provider) {
            if ($provider::pluginKey() === $pluginKey) {
                return $provider;
            }
        }

        return null;
    }
}
