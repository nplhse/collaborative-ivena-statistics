<?php

declare(strict_types=1);

namespace App\Import\Infrastructure\Resolver;

use App\Allocation\Application\Contracts\VehicleRegistryInterface;
use App\Allocation\Application\FreeText\Extraction\FreeTextFactExtractor;
use App\Allocation\Application\FreeText\Extraction\VehicleKey;
use App\Allocation\Domain\Entity\Allocation;
use App\Allocation\Domain\Entity\AllocationVehicle;
use App\Allocation\Domain\Entity\Vehicle;
use App\Import\Application\Contracts\AllocationEntityResolverInterface;
use App\Import\Application\DTO\AllocationRowDTO;
use App\Import\Infrastructure\ReadOnlyAssociationReferencer;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * Reads the facts of the positive list from the row's free text (ADR 054) and links the vehicles to the allocation.
 * Runs after the dispatch area resolver, because a call sign without regional code takes the allocation's dispatch
 * area as an assumption. The links are persisted with the allocation, so a rejected row leaves nothing behind.
 */
#[AsTaggedItem('allocation.import_resolver', priority: -100)]
final readonly class AllocationFreeTextFactsResolver implements AllocationEntityResolverInterface
{
    public function __construct(
        private FreeTextFactExtractor $extractor,
        private VehicleRegistryInterface $vehicles,
        private ReadOnlyAssociationReferencer $referencer,
    ) {
    }

    #[\Override]
    public function warm(): void
    {
        $this->vehicles->reset();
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
        if (!$facts instanceof \App\Allocation\Application\FreeText\Extraction\FreeTextFacts) {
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
    }
}
