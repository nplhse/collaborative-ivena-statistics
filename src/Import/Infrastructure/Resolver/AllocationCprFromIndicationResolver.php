<?php

declare(strict_types=1);

namespace App\Import\Infrastructure\Resolver;

use App\Allocation\Domain\Entity\Allocation;
use App\Allocation\Infrastructure\Repository\IndicationNormalizedRepository;
use App\Import\Application\Contracts\AllocationEntityResolverInterface;
use App\Import\Application\DTO\AllocationRowDTO;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * Sets CPR from the normalized indication when the export does not record it. The normalized indication is used because
 * the codes of the exports differ. Runs after the resolvers that set the indication and the flags.
 */
#[AsTaggedItem(priority: -100)]
final class AllocationCprFromIndicationResolver implements AllocationEntityResolverInterface
{
    private const array CPR_CODES = [131, 132, 133, 134];

    /** @var list<int> */
    private array $cprIndicationIds = [];

    public function __construct(
        private readonly IndicationNormalizedRepository $indications,
    ) {
    }

    #[\Override]
    public function warm(): void
    {
        $this->cprIndicationIds = [];
        foreach ($this->indications->findBy(['code' => self::CPR_CODES]) as $indication) {
            $this->cprIndicationIds[] = (int) $indication->getId();
        }
    }

    #[\Override]
    public function supports(Allocation $entity, AllocationRowDTO $dto): bool
    {
        return $dto->isCprDerivable;
    }

    #[\Override]
    public function apply(Allocation $entity, AllocationRowDTO $dto): void
    {
        $entity->setIsCPR(\in_array($entity->getIndicationNormalized()?->getId(), $this->cprIndicationIds, true));
    }
}
