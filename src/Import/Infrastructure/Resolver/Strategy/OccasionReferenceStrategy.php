<?php

declare(strict_types=1);

namespace App\Import\Infrastructure\Resolver\Strategy;

use App\Allocation\Domain\Entity\Occasion;
use App\Allocation\Domain\Entity\OccasionAlias;
use App\Allocation\Domain\ReferenceNameKey;
use App\Allocation\Infrastructure\Repository\OccasionRepository;
use Doctrine\ORM\EntityManagerInterface;

final class OccasionReferenceStrategy
{
    /** @var array<string,int> */
    private array $occasionIdByKey = [];

    public function __construct(
        private readonly OccasionRepository $occasionRepo,
        private readonly EntityManagerInterface $em,
    ) {
    }

    public function warm(): void
    {
        // The service lives as long as the worker: load the current names and aliases before every import.
        $this->occasionIdByKey = [];

        foreach ($this->occasionRepo->findBy([], ['name' => 'ASC']) as $occasion) {
            $id = $occasion->getId();
            if (null === $id) {
                throw new \DomainException('Occasion id must not be null.');
            }

            $key = ReferenceNameKey::normalize((string) $occasion->getName());
            $this->occasionIdByKey[$key] = $id;
        }

        /** @var list<array{key: string, occasionId: int}> $aliases */
        $aliases = $this->em->createQuery('SELECT a.normalizedName AS key, o.id AS occasionId FROM '.OccasionAlias::class.' a JOIN a.occasion o')->getArrayResult();
        foreach ($aliases as $alias) {
            // A name wins over an alias with the same spelling.
            $this->occasionIdByKey[$alias['key']] ??= $alias['occasionId'];
        }
    }

    /**
     * @param object $entity must expose setOccasion()
     */
    public function apply(object $entity, ?string $occasionName): void
    {
        $key = ReferenceNameKey::normalize((string) $occasionName);
        if ('' === $key) {
            return;
        }

        $occasionId = $this->occasionIdByKey[$key] ?? null;
        if (null === $occasionId) {
            // current resolvers intentionally "return early" on unknown keys
            return;
        }

        /** @var Occasion $occasionRef */
        $occasionRef = $this->em->getReference(Occasion::class, $occasionId);
        $entity->setOccasion($occasionRef);
    }
}
