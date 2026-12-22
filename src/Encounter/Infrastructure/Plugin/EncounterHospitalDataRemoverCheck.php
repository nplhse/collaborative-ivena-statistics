<?php

declare(strict_types=1);

namespace App\Encounter\Infrastructure\Plugin;

use App\Encounter\Contract\Plugin\EncounterHospitalDataRemoverInterface;
use App\Encounter\Contract\Plugin\EncounterPluginBundleInterface;
use App\Encounter\Infrastructure\HospitalDataRemoval\EncounterHospitalDataRemovers;
use App\Shared\Application\Plugin\PluginObligationCheckInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Every encounter plugin removes its own records when the data of a hospital is removed (ADR 052, #2893): a remover
 * lies in the namespace of its bundle.
 */
final readonly class EncounterHospitalDataRemoverCheck implements PluginObligationCheckInterface
{
    /**
     * @param array<string, class-string> $bundles by bundle name
     */
    public function __construct(
        private EncounterHospitalDataRemovers $removers,
        #[Autowire(param: 'kernel.bundles')]
        private array $bundles,
    ) {
    }

    #[\Override]
    public function problems(): array
    {
        $removers = array_map(static fn (object $remover): string => $remover::class, $this->removers->all());

        return self::missing($this->bundles, $removers);
    }

    /**
     * @param array<string, class-string> $bundles  by bundle name
     * @param list<string>                $removers classes of the removers
     *
     * @return list<string>
     */
    public static function missing(array $bundles, array $removers): array
    {
        $problems = [];
        foreach ($bundles as $name => $class) {
            if (!is_a($class, EncounterPluginBundleInterface::class, true)) {
                continue;
            }

            $namespace = substr($class, 0, (int) strrpos($class, '\\') + 1);
            if (!array_any($removers, static fn (string $remover): bool => str_starts_with($remover, $namespace))) {
                $problems[] = \sprintf('The encounter plugin %s provides no %s.', $name, EncounterHospitalDataRemoverInterface::class);
            }
        }

        return $problems;
    }
}
