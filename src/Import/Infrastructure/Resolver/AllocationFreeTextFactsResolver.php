<?php

declare(strict_types=1);

namespace App\Import\Infrastructure\Resolver;

use App\Allocation\Application\Contracts\HospitalCatalogReaderInterface;
use App\Allocation\Application\Contracts\ReferringTermRegistryInterface;
use App\Allocation\Application\Contracts\VehicleRegistryInterface;
use App\Allocation\Application\FreeText\Extraction\FreeTextFactExtractor;
use App\Allocation\Application\FreeText\Extraction\FreeTextFacts;
use App\Allocation\Application\FreeText\Extraction\VehicleKey;
use App\Allocation\Application\FreeText\Referring\HospitalCatalog;
use App\Allocation\Application\FreeText\Referring\ReferringHospitalResolver;
use App\Allocation\Domain\Entity\Allocation;
use App\Allocation\Domain\Entity\AllocationReferringTerm;
use App\Allocation\Domain\Entity\AllocationVehicle;
use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Entity\ReferringTerm;
use App\Allocation\Domain\Entity\Vehicle;
use App\Allocation\Domain\Enum\ReferringTermDecision;
use App\Import\Application\Contracts\AllocationEntityResolverInterface;
use App\Import\Application\DTO\AllocationRowDTO;
use App\Import\Infrastructure\ReadOnlyAssociationReferencer;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * Reads the facts of the positive list from the row's free text (ADR 054) and links the vehicles and the referring
 * hospital terms to the allocation. Runs after the dispatch area resolver, because a call sign without regional code
 * takes the allocation's dispatch area as an assumption; the receiving hospital, which the referring strategies leave
 * out, is set when the allocation is created. The links are persisted with the allocation, so a rejected row leaves no
 * link behind.
 */
#[AsTaggedItem('allocation.import_resolver', priority: -100)]
final class AllocationFreeTextFactsResolver implements AllocationEntityResolverInterface
{
    /** Read once per import, on the first allocation with a referring term. */
    private ?HospitalCatalog $catalog = null;

    public function __construct(
        private readonly FreeTextFactExtractor $extractor,
        private readonly VehicleRegistryInterface $vehicles,
        private readonly ReadOnlyAssociationReferencer $referencer,
        private readonly ReferringTermRegistryInterface $referringTerms,
        private readonly HospitalCatalogReaderInterface $catalogReader,
        private readonly ReferringHospitalResolver $referringResolver,
    ) {
    }

    #[\Override]
    public function warm(): void
    {
        $this->vehicles->reset();
        $this->referringTerms->reset();
        $this->catalog = null;
    }

    #[\Override]
    public function supports(Allocation $entity, AllocationRowDTO $dto): bool
    {
        return true;
    }

    #[\Override]
    public function apply(Allocation $entity, AllocationRowDTO $dto): void
    {
        $facts = $this->extractor->extract($dto->notes);
        if (!$facts instanceof FreeTextFacts) {
            return;
        }

        $entity->setFreeTextExtractorVersion(FreeTextFactExtractor::VERSION);
        $entity->setFreeTextPathogens($facts->pathogenCodes(), $facts->unknownPathogen);

        $dispatchAreaId = $entity->getDispatchArea()?->getId();
        if (null === $dispatchAreaId) {
            throw new \LogicException('The dispatch area must be resolved before the free-text facts.');
        }

        foreach ($facts->callSigns as $position => $occurrence) {
            $vehicleId = $this->vehicles->idFor(VehicleKey::forOccurrence($occurrence, $dispatchAreaId));
            $entity->addVehicle(new AllocationVehicle(
                $entity,
                $this->referencer->readOnlyReference(Vehicle::class, $vehicleId),
                $position,
                $occurrence->writtenPrefix,
            ));
        }

        if ([] === $facts->referringTerms) {
            return;
        }

        $this->catalog ??= $this->catalogReader->catalog();
        $receivingHospitalId = $entity->getHospital()?->getId();
        foreach ($facts->referringTerms as $term) {
            $state = $this->referringTerms->stateFor($term);
            if (ReferringTermDecision::REJECTED === $state->decision) {
                continue;
            }

            $result = $this->referringResolver->resolve($state, $receivingHospitalId, $this->catalog);
            $entity->addReferringTerm(new AllocationReferringTerm(
                $entity,
                $this->referencer->readOnlyReference(ReferringTerm::class, $state->id),
                null === $result?->hospitalId ? null : $this->referencer->readOnlyReference(Hospital::class, $result->hospitalId),
                $result?->resolvedBy,
            ));
        }
    }
}
