<?php

declare(strict_types=1);

namespace App\Allocation\Infrastructure\Repository;

use App\Allocation\Domain\Entity\Allocation;
use App\Import\Domain\Entity\Import;
use App\Shared\Infrastructure\Repository\PublicIdRepositoryTrait;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Uid\Uuid;

/**
 * @extends ServiceEntityRepository<Allocation>
 */
final class AllocationRepository extends ServiceEntityRepository
{
    use PublicIdRepositoryTrait;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Allocation::class);
    }

    public function deleteByImport(Import $import): int
    {
        return $this->createQueryBuilder('a')
            ->delete()
            ->where('IDENTITY(a.import) = :importId')
            ->setParameter('importId', $import->getId(), Types::INTEGER)
            ->getQuery()
            ->execute();
    }

    public function findOneForShowByPublicId(Uuid|string $publicId): ?Allocation
    {
        $resolved = $publicId instanceof Uuid ? $publicId : Uuid::fromString($publicId);

        /** @var Allocation|null $allocation */
        $allocation = $this->createQueryBuilder('a')
            ->addSelect(
                'dispatchArea',
                'state',
                'department',
                'speciality',
                'indicationRaw',
                'indicationNormalized',
                'secondaryIndicationRaw',
                'secondaryIndicationNormalized',
                'assignment',
                'occasion',
                'secondaryTransport',
                'infection',
                'assessment',
                'hospital',
                'hospitalDispatchArea',
                'hospitalState',
            )
            ->join('a.dispatchArea', 'dispatchArea')
            ->join('a.state', 'state')
            ->join('a.department', 'department')
            ->join('a.speciality', 'speciality')
            ->join('a.indicationRaw', 'indicationRaw')
            ->leftJoin('a.indicationNormalized', 'indicationNormalized')
            ->leftJoin('a.secondaryIndicationRaw', 'secondaryIndicationRaw')
            ->leftJoin('a.secondaryIndicationNormalized', 'secondaryIndicationNormalized')
            ->join('a.assignment', 'assignment')
            ->leftJoin('a.occasion', 'occasion')
            ->leftJoin('a.secondaryTransport', 'secondaryTransport')
            ->leftJoin('a.infection', 'infection')
            ->leftJoin('a.assessment', 'assessment')
            ->join('a.hospital', 'hospital')
            ->leftJoin('hospital.dispatchArea', 'hospitalDispatchArea')
            ->leftJoin('hospital.state', 'hospitalState')
            ->where('a.publicId = :publicId')
            ->setParameter('publicId', $resolved->toRfc4122())
            ->getQuery()
            ->getOneOrNullResult();

        return $allocation;
    }
}
