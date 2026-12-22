<?php

declare(strict_types=1);

namespace App\Encounter\Application\Plugin;

use App\Encounter\Contract\Plugin\EncounterPluginBundleInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The installed encounter plugins by key, each named by its display name (PluginBundleInterface::displayName(),
 * #2845). For the encounter grant form and list.
 */
final readonly class EncounterPluginLabels
{
    /**
     * @param array<string, class-string> $bundles by bundle name
     */
    public function __construct(
        #[Autowire(param: 'kernel.bundles')]
        private array $bundles,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * @return array<string, string> label by plugin key, sorted by label
     */
    public function installed(): array
    {
        $labels = [];
        foreach ($this->bundles as $class) {
            if (is_a($class, EncounterPluginBundleInterface::class, true)) {
                $labels[$class::pluginKey()] = $class::displayName()->trans($this->translator);
            }
        }
        asort($labels, \SORT_NATURAL | \SORT_FLAG_CASE);

        return $labels;
    }
}
