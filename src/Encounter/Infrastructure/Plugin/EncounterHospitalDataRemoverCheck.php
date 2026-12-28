<?php

declare(strict_types=1);

namespace App\Encounter\Infrastructure\Plugin;

use App\Encounter\Contract\Plugin\EncounterHospitalDataRemoverInterface;
use App\Encounter\Contract\Plugin\EncounterPluginBundleInterface;
use App\Encounter\Infrastructure\HospitalDataRemoval\EncounterHospitalDataRemovers;
use App\Plugin\Contract\PluginBundleInterface;
use App\Shared\Application\HospitalDataRemoval\HospitalDataRemovalParticipantInterface;
use App\Shared\Application\Plugin\PluginObligationCheckInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Every plugin removes its own records when the data of a hospital is removed (ADR 052, #2893, #2894): an encounter
 * plugin with a remover in the namespace of its bundle, any other plugin whose `dataTables()` lists tables with a
 * hospital data removal participant in that namespace. The rule for both kinds of plugins is kept in one place, here,
 * because the plugin core does not know encounter plugins.
 */
final readonly class EncounterHospitalDataRemoverCheck implements PluginObligationCheckInterface
{
    /**
     * @param array<string, class-string>                       $bundles      by bundle name
     * @param iterable<HospitalDataRemovalParticipantInterface> $participants
     */
    public function __construct(
        private EncounterHospitalDataRemovers $removers,
        #[Autowire(param: 'kernel.bundles')]
        private array $bundles,
        #[AutowireIterator(HospitalDataRemovalParticipantInterface::TAG)]
        private iterable $participants,
    ) {
    }

    #[\Override]
    public function problems(): array
    {
        $removers = array_map(static fn (object $remover): string => $remover::class, $this->removers->all());
        $participants = [];
        foreach ($this->participants as $participant) {
            $participants[] = $participant::class;
        }

        return self::missing($this->bundles, $removers, $participants);
    }

    /**
     * @param array<string, class-string> $bundles      by bundle name
     * @param list<string>                $removers     classes of the encounter hospital data removers
     * @param list<string>                $participants classes of the hospital data removal participants
     *
     * @return list<string>
     */
    public static function missing(array $bundles, array $removers, array $participants): array
    {
        $problems = [];
        foreach ($bundles as $name => $class) {
            if (!is_a($class, PluginBundleInterface::class, true)) {
                continue;
            }

            $namespace = substr($class, 0, (int) strrpos($class, '\\') + 1);
            $inNamespace = static fn (string $service): bool => str_starts_with($service, $namespace);
            if (is_a($class, EncounterPluginBundleInterface::class, true)) {
                if (!array_any($removers, $inNamespace)) {
                    $problems[] = \sprintf('The encounter plugin %s provides no %s.', $name, EncounterHospitalDataRemoverInterface::class);
                }
            } elseif ([] !== $class::dataTables() && !array_any($participants, $inNamespace)) {
                $problems[] = \sprintf('The plugin %s lists data tables but provides no %s.', $name, HospitalDataRemovalParticipantInterface::class);
            }
        }

        return $problems;
    }
}
