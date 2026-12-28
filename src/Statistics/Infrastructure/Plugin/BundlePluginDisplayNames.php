<?php

declare(strict_types=1);

namespace App\Statistics\Infrastructure\Plugin;

use App\Plugin\Contract\PluginBundleInterface;
use App\Statistics\Application\Contract\PluginDisplayNamesInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Translation\TranslatableInterface;

final readonly class BundlePluginDisplayNames implements PluginDisplayNamesInterface
{
    /**
     * @param array<string, class-string> $bundles by bundle name
     */
    public function __construct(
        #[Autowire(param: 'kernel.bundles')]
        private array $bundles,
    ) {
    }

    #[\Override]
    public function displayName(string $pluginKey): ?TranslatableInterface
    {
        foreach ($this->bundles as $class) {
            if (is_a($class, PluginBundleInterface::class, true) && $pluginKey === $class::pluginKey()) {
                return $class::displayName();
            }
        }

        return null;
    }
}
