<?php

declare(strict_types=1);

namespace App\Encounter\Application\Display;

use App\Encounter\Application\Dimension\EncounterDimensionRegistry;
use App\Encounter\Contract\Display\EncounterRecordCountProviderInterface;
use App\Shared\Application\Navigation\Menu\LiteralLabel;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Collects the record counts of all schemas for a set of encounters (#2698). A schema without registered dimension
 * is labelled with its name.
 */
final readonly class EncounterRecordCountRegistry
{
    /**
     * @param iterable<EncounterRecordCountProviderInterface> $providers
     *
     * @psalm-suppress PossiblyUnusedMethod Autowired.
     */
    public function __construct(
        #[AutowireIterator(EncounterRecordCountProviderInterface::TAG)]
        private iterable $providers,
        private EncounterDimensionRegistry $dimensions,
    ) {
    }

    /**
     * @param list<int> $encounterIds
     *
     * @return array<int, list<EncounterRecordCount>> by encounter id, ordered by schema name; none for an encounter
     *                                                without records
     */
    public function forEncounters(array $encounterIds): array
    {
        if ([] === $encounterIds) {
            return [];
        }

        $providers = iterator_to_array($this->providers, false);
        usort($providers, static fn (EncounterRecordCountProviderInterface $a, EncounterRecordCountProviderInterface $b): int => $a->schema() <=> $b->schema());

        $counts = [];
        foreach ($providers as $provider) {
            $schema = $provider->schema();
            $label = $this->dimensions->has($schema) ? $this->dimensions->get($schema)->label() : new LiteralLabel($schema);
            foreach ($provider->recordCounts($encounterIds) as $encounterId => $count) {
                if ($count > 0) {
                    $counts[$encounterId][] = new EncounterRecordCount($schema, $label, $count);
                }
            }
        }

        return $counts;
    }
}
