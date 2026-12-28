<?php

declare(strict_types=1);

namespace App\Statistics\Application\FactSource;

use App\Statistics\Contract\FactSource\EncounterFactSource;
use App\Statistics\Contract\FactSource\EncounterFactSourceProviderInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * The encounter fact sources of the installed plugins. EncounterFactSourcePass has validated them when the container
 * was built.
 */
final readonly class EncounterFactSourceRegistry
{
    /**
     * @param iterable<EncounterFactSourceProviderInterface> $providers
     */
    public function __construct(
        #[AutowireIterator(EncounterFactSourceProviderInterface::TAG)]
        private iterable $providers,
    ) {
    }

    /**
     * @return list<EncounterFactSource>
     */
    public function all(): array
    {
        $sources = [];
        foreach ($this->providers as $provider) {
            array_push($sources, ...$provider::factSources());
        }

        return $sources;
    }
}
