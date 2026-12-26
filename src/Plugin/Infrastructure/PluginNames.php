<?php

declare(strict_types=1);

namespace App\Plugin\Infrastructure;

use App\Plugin\Contract\PluginBundleInterface;
use App\Shared\Application\Plugin\PluginNamesInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Translation\TranslatorInterface;

#[AsAlias(PluginNamesInterface::class)]
final readonly class PluginNames implements PluginNamesInterface
{
    /**
     * @param array<string, class-string> $bundles
     */
    public function __construct(
        #[Autowire(param: 'kernel.bundles')]
        private array $bundles,
        private TranslatorInterface $translator,
    ) {
    }

    #[\Override]
    public function name(string $pluginKey): string
    {
        foreach ($this->bundles as $class) {
            if (is_a($class, PluginBundleInterface::class, true) && $pluginKey === $class::pluginKey()) {
                return $class::displayName()->trans($this->translator);
            }
        }

        return $pluginKey;
    }
}
