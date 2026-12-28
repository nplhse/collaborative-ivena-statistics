<?php

declare(strict_types=1);

namespace App\Allocation\Infrastructure\Repository;

use App\Allocation\Domain\Entity\HospitalShortName;
use App\Allocation\Domain\Entity\HospitalShortNameSighting;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<HospitalShortNameSighting>
 */
final class HospitalShortNameSightingRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, HospitalShortNameSighting::class);
    }

    /**
     * @return array<string, HospitalShortNameSighting> keyed by "<short name id>:<hospital id>"
     */
    public function findAllByKey(): array
    {
        $byKey = [];
        foreach ($this->findAll() as $sighting) {
            $byKey[\sprintf('%d:%d', (int) $sighting->getShortName()->getId(), (int) $sighting->getHospital()->getId())] = $sighting;
        }

        return $byKey;
    }

    /**
     * Sightings of the given names, limited to files of the given hospitals (null: all hospitals), largest first.
     *
     * @param list<HospitalShortName> $shortNames
     * @param list<int>|null          $hospitalIds
     *
     * @return array<int, list<HospitalShortNameSighting>> keyed by short name id
     */
    public function findForShortNames(array $shortNames, ?array $hospitalIds = null): array
    {
        if ([] === $shortNames || [] === $hospitalIds) {
            return [];
        }

        $qb = $this->createQueryBuilder('s')
            ->innerJoin('s.hospital', 'h')
            ->addSelect('h')
            ->andWhere('s.shortName IN (:shortNames)')
            ->setParameter('shortNames', $shortNames)
            ->orderBy('s.rowCount', \SortDirection::Descending);
        if (null !== $hospitalIds) {
            $qb->andWhere('IDENTITY(s.hospital) IN (:hospitalIds)')
                ->setParameter('hospitalIds', $hospitalIds, ArrayParameterType::INTEGER);
        }

        /** @var list<HospitalShortNameSighting> $sightings */
        $sightings = $qb->getQuery()->getResult();

        $byName = [];
        foreach ($sightings as $sighting) {
            $byName[(int) $sighting->getShortName()->getId()][] = $sighting;
        }

        return $byName;
    }
}
