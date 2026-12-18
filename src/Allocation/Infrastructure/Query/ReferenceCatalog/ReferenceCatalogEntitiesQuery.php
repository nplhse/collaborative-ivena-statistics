<?php

declare(strict_types=1);

namespace App\Allocation\Infrastructure\Query\ReferenceCatalog;

use App\Allocation\Application\Contracts\ReferenceCatalogEntitiesInterface;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * @psalm-suppress UnusedClass Wired via #[AsAlias] for ReferenceCatalogEntitiesInterface.
 */
#[AsAlias(ReferenceCatalogEntitiesInterface::class)]
final readonly class ReferenceCatalogEntitiesQuery implements ReferenceCatalogEntitiesInterface
{
    /** @psalm-suppress PossiblyUnusedMethod Symfony autowires this service */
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
