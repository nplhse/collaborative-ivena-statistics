<?php

declare(strict_types=1);

namespace App\Import\Infrastructure\Resolver;

use App\Allocation\Domain\Entity\Allocation;
use App\Allocation\Domain\Entity\Assignment;
use App\Allocation\Domain\Entity\AssignmentAlias;
use App\Allocation\Domain\ReferenceNameKey;
use App\Allocation\Infrastructure\Repository\AssignmentRepository;
use App\Import\Application\Contracts\AllocationEntityResolverInterface;
use App\Import\Application\DTO\AllocationRowDTO;
use App\Import\Application\Exception\ReferenceNotFoundException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

#[AsTaggedItem('allocation.import_resolver')]
final class AllocationAssignmentResolver implements AllocationEntityResolverInterface
{
    /** @var array<string,int> */
    private array $assignmentIdByKey = [];

    public function __construct(
        private readonly AssignmentRepository $assignmentRepository,
        private readonly EntityManagerInterface $em,
    ) {
    }

    #[\Override]
    public function warm(): void
    {
        // The service lives as long as the worker: drop names and aliases that were removed since the last import.
        $this->assignmentIdByKey = [];

        foreach ($this->assignmentRepository->findBy([], ['name' => 'ASC']) as $assignment) {
            $assignmentId = $assignment->getId();

            if (null === $assignmentId) {
                throw new \DomainException(sprintf('Assignment "%s" is invalid: id is null.', (string) $assignment->getName()));
            }

            $key = ReferenceNameKey::normalize((string) $assignment->getName());

            $this->assignmentIdByKey[$key] = $assignmentId;
        }

        foreach ($this->em->getRepository(AssignmentAlias::class)->findAll() as $alias) {
            $assignmentId = $alias->getAssignment()?->getId();
            if (null === $assignmentId) {
                throw new \DomainException('Assignment id must not be null.');
            }

            // A name wins over an alias with the same spelling.
            $this->assignmentIdByKey[$alias->getNormalizedName()] ??= $assignmentId;
        }
    }

    #[\Override]
    public function supports(Allocation $entity, AllocationRowDTO $dto): bool
    {
        return true;
    }

    #[\Override]
    public function apply(Allocation $entity, AllocationRowDTO $dto): void
    {
        $key = ReferenceNameKey::normalize((string) $dto->assignment);

        $assignmentId = $this->assignmentIdByKey[$key] ?? null;
        if (null === $assignmentId) {
            throw ReferenceNotFoundException::forField('assignment', $dto->assignment);
        }

        /** @var Assignment $assignmentRef */
        $assignmentRef = $this->em->getReference(Assignment::class, $assignmentId);
        $entity->setAssignment($assignmentRef);
    }
}
