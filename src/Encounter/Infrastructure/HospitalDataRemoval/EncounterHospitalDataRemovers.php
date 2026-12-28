<?php

declare(strict_types=1);

namespace App\Encounter\Infrastructure\HospitalDataRemoval;

use App\Encounter\Contract\Plugin\EncounterHospitalDataRemoverInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * The hospital data removers of the installed encounter plugins (#1539). `EncounterHospitalDataRemoverCheck` checks
 * that every plugin bundle provides one (#2893).
 */
final readonly class EncounterHospitalDataRemovers
{
    /**
     * @param iterable<EncounterHospitalDataRemoverInterface> $removers
     */
    public function __construct(
        #[AutowireIterator(EncounterHospitalDataRemoverInterface::TAG)]
        private iterable $removers,
    ) {
    }

    /**
     * @return list<EncounterHospitalDataRemoverInterface>
     */
    public function all(): array
    {
        return iterator_to_array($this->removers, false);
    }
}
