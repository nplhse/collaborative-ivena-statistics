<?php

declare(strict_types=1);

namespace App\Allocation\Infrastructure\Repository;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Entity\HospitalShortName;
use App\Allocation\Domain\Entity\HospitalShortNameSighting;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<HospitalShortName>
 */
final class HospitalShortNameRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, HospitalShortName::class);
    }

    /**
     * @return array<string, HospitalShortName> keyed by normalized name
     */
    public function findAllByNormalizedName(): array
    {
        $byName = [];
        foreach ($this->findAll() as $shortName) {
            $byName[$shortName->getNormalizedName()] = $shortName;
        }

        return $byName;
    }

    /**
     * The hospital of every stored short name, for checking import rows (#2647).
     *
     * @return array<string, int|null> normalized name => hospital id, null when unassigned
     */
    public function findHospitalIdsByNormalizedName(): array
    {
        /** @var list<array{normalizedName: string, hospitalId: int|string|null}> $rows */
        $rows = $this->createQueryBuilder('n')
            ->select('n.normalizedName AS normalizedName', 'IDENTITY(n.hospital) AS hospitalId')
            ->getQuery()
            ->getArrayResult();

        $byName = [];
        foreach ($rows as $row) {
            $byName[$row['normalizedName']] = null === $row['hospitalId'] ? null : (int) $row['hospitalId'];
        }

        return $byName;
    }

    /**
     * @return list<HospitalShortName>
     */
    public function findForHospital(Hospital $hospital): array
    {
        /** @var list<HospitalShortName> $names */
        $names = $this->createQueryBuilder('n')
            ->andWhere('IDENTITY(n.hospital) = :hospitalId')
            ->setParameter('hospitalId', $hospital->getId(), Types::INTEGER)
            ->orderBy('n.name', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();

        return $names;
    }

    /**
     * Unassigned names found in files of the given hospitals, so that a hospital user sees only names from imports
     * of hospitals they have rights for.
     *
     * @param list<int> $hospitalIds
     *
     * @return list<HospitalShortName>
     */
    public function findUnassignedSightedIn(array $hospitalIds): array
    {
        if ([] === $hospitalIds) {
            return [];
        }

        /** @var list<HospitalShortName> $names */
        $names = $this->createQueryBuilder('n')
            ->andWhere('n.hospital IS NULL')
            ->andWhere(\sprintf('EXISTS (SELECT 1 FROM %s s WHERE s.shortName = n AND IDENTITY(s.hospital) IN (:hospitalIds))', HospitalShortNameSighting::class))
            ->setParameter('hospitalIds', $hospitalIds, ArrayParameterType::INTEGER)
            ->orderBy('n.name', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();

        return $names;
    }
}
