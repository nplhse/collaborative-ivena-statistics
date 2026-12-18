<?php

declare(strict_types=1);

namespace App\Allocation\Infrastructure\Query\ReferenceCatalog;

use App\Allocation\Application\Contracts\ReferenceCatalogEntitiesInterface;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(ReferenceCatalogEntitiesInterface::class)]
final readonly class ReferenceCatalogEntitiesQuery implements ReferenceCatalogEntitiesInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    #[\Override]
    public function findAll(string $class): array
    {
        return $this->entityManager->getRepository($class)->findAll();
    }
}
