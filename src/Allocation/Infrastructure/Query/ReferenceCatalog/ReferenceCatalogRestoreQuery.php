<?php

declare(strict_types=1);

namespace App\Allocation\Infrastructure\Query\ReferenceCatalog;

use App\Allocation\Application\Contracts\ReferenceCatalogRestoreReaderInterface;
use App\Allocation\Application\ReferenceCatalog\ReferenceCatalogType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * @psalm-suppress UnusedClass Wired via #[AsAlias] for ReferenceCatalogRestoreReaderInterface.
 */
#[AsAlias(ReferenceCatalogRestoreReaderInterface::class)]
final readonly class ReferenceCatalogRestoreQuery implements ReferenceCatalogRestoreReaderInterface
{
    /** @psalm-suppress PossiblyUnusedMethod Symfony autowires this service */
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    #[\Override]
    public function currentCounts(): array
    {
        $connection = $this->entityManager->getConnection();
        $counts = [];
        foreach (ReferenceCatalogType::importOrder() as $type) {
            if (ReferenceCatalogType::District === $type) {
                continue;
            }

            $table = $this->entityManager->getClassMetadata($type->entityClass())->getTableName();
            $counts[$type->value] = (int) $connection->fetchOne(\sprintf('SELECT COUNT(*) FROM %s', $table));
            if (ReferenceCatalogType::Department === $type || ReferenceCatalogType::Speciality === $type) {
                $counts[$type->value.'-alias'] = (int) $connection->fetchOne(\sprintf('SELECT COUNT(*) FROM %s_alias', $table));
            }
        }

        return $counts;
    }

    #[\Override]
    public function districtAssignments(): array
    {
        /* @var array<string, string> */
        return $this->entityManager->getConnection()->fetchAllKeyValue(
            'SELECT d.ags, a.public_id FROM district d JOIN dispatch_area a ON a.id = d.dispatch_area_id',
        );
    }
}
