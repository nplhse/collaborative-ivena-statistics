<?php

declare(strict_types=1);

namespace App\Import\Infrastructure\Resolver\Strategy;

use App\Allocation\Domain\Entity\Infection;
use App\Allocation\Domain\Entity\InfectionAlias;
use App\Allocation\Domain\ReferenceNameKey;
use App\Allocation\Infrastructure\Repository\InfectionRepository;
use Doctrine\ORM\EntityManagerInterface;

final class InfectionReferenceStrategy
{
    /** @var array<string,int> */
    private array $infectionIdByKey = [];

    public function __construct(
        private readonly InfectionRepository $infectionRepo,
        private readonly EntityManagerInterface $em,
    ) {
    }

    public function warm(): void
    {
        // The service lives as long as the worker: load the current names and aliases before every import.
        $this->infectionIdByKey = [];

        foreach ($this->infectionRepo->findBy([], ['name' => 'ASC']) as $infection) {
            $id = $infection->getId();
            if (null === $id) {
                throw new \DomainException('Infection id must not be null.');
            }

            $key = ReferenceNameKey::normalize((string) $infection->getName());
            $this->infectionIdByKey[$key] = $id;
        }

        /** @var list<array{key: string, infectionId: int}> $aliases */
        $aliases = $this->em->createQuery('SELECT a.normalizedName AS key, o.id AS infectionId FROM '.InfectionAlias::class.' a JOIN a.infection o')->getArrayResult();
        foreach ($aliases as $alias) {
            // A name wins over an alias with the same spelling.
            $this->infectionIdByKey[$alias['key']] ??= $alias['infectionId'];
        }
    }

    /**
     * @param object $entity must expose setInfection()
     */
    public function apply(object $entity, ?string $infectionName): void
    {
        $key = ReferenceNameKey::normalize((string) $infectionName);
        if ('' === $key) {
            return;
        }

        $infectionId = $this->infectionIdByKey[$key] ?? null;
        if (null === $infectionId) {
            // current resolvers intentionally "return early" on unknown keys
            return;
        }

        /** @var Infection $infectionRef */
        $infectionRef = $this->em->getReference(Infection::class, $infectionId);
        $entity->setInfection($infectionRef);
    }
}
