<?php

declare(strict_types=1);

namespace App\Encounter\Application\Plugin;

use App\Encounter\Application\Dimension\EncounterDimensionRegistry;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The installed encounter plugins by key, each named by the labels of its schemas (#2900): plugins have no name of
 * their own, their schemas have one. For the encounter grant form and list.
 */
final readonly class EncounterPluginLabels
{
    public function __construct(
        private EncounterDimensionRegistry $schemas,
        private EncounterPluginResolver $plugins,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * @return array<string, string> label by plugin key, in the order of the schemas
     */
    public function installed(): array
    {
        $labels = [];
        foreach ($this->schemas->schemas() as $schema) {
            $pluginKey = $this->plugins->ofSchema($schema);
            if (null !== $pluginKey) {
                $labels[$pluginKey][] = $this->schemas->get($schema)->label()->trans($this->translator);
            }
        }

        return array_map(static fn (array $names): string => implode(', ', $names), $labels);
    }
}
