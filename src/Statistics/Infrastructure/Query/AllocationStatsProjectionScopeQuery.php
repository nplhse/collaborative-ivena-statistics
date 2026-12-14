<?php

declare(strict_types=1);

namespace App\Statistics\Infrastructure\Query;

use App\Statistics\Application\Cohort\HospitalCohort;
use App\Statistics\Infrastructure\Entity\AllocationStatsProjection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;

final readonly class AllocationStatsProjectionScopeQuery
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function countDistinctHospitalsForCohort(HospitalCohort $cohort): int
    {
        return (int) $this->entityManager->createQueryBuilder()
            ->from(AllocationStatsProjection::class, 'p')
            ->select('COUNT(DISTINCT p.hospitalId)')
            ->andWhere('p.hospitalLocationCode IN (:locationCodes)')
            ->andWhere('p.hospitalTierCode IN (:tierCodes)')
            ->setParameter('locationCodes', $cohort->locationCodeValues())
            ->setParameter('tierCodes', $cohort->tierCodeValues())
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * @return list<int>
     */
    public function distinctHospitalIdsForCohort(HospitalCohort $cohort): array
    {
        /** @var list<int|string> $raw */
        $raw = $this->entityManager->createQueryBuilder()
            ->from(AllocationStatsProjection::class, 'p')
            ->select('DISTINCT p.hospitalId')
            ->andWhere('p.hospitalLocationCode IN (:locationCodes)')
            ->andWhere('p.hospitalTierCode IN (:tierCodes)')
            ->setParameter('locationCodes', $cohort->locationCodeValues())
            ->setParameter('tierCodes', $cohort->tierCodeValues())
            ->getQuery()
            ->getSingleColumnResult();

        return array_map(static fn (int|string $id): int => (int) $id, $raw);
    }

    /**
     * @param list<int> $hospitalIds
     *
     * @return array{location:int,tier:int}|null
     */
    public function dominantLocationTierForHospitalIds(array $hospitalIds): ?array
    {
        if ([] === $hospitalIds) {
            return null;
        }

        /** @var array{location:numeric-string|int,tier:numeric-string|int}|null $row */
        $row = $this->entityManager->createQueryBuilder()
            ->from(AllocationStatsProjection::class, 'p')
            ->select('p.hospitalLocationCode AS location', 'p.hospitalTierCode AS tier')
            ->addSelect('COUNT(p.id) AS hit_count')
            ->andWhere('p.hospitalId IN (:hospitalIds)')
            ->andWhere('p.hospitalLocationCode IS NOT NULL')
            ->andWhere('p.hospitalTierCode IS NOT NULL')
            ->groupBy('location', 'tier')
            ->orderBy('hit_count', \SortDirection::Descending)
            ->setMaxResults(1)
            ->setParameter('hospitalIds', $hospitalIds)
            ->getQuery()
            ->getOneOrNullResult();

        if (!\is_array($row)) {
            return null;
        }

        return [
            'location' => (int) $row['location'],
            'tier' => (int) $row['tier'],
        ];
    }

    /**
     * @return list<int>
     */
    public function distinctHospitalIdsForState(int $stateId): array
    {
        /** @var list<int|string> $raw */
        $raw = $this->entityManager->createQueryBuilder()
            ->from(AllocationStatsProjection::class, 'p')
            ->select('DISTINCT p.hospitalId')
            ->andWhere('p.stateId = :stateId')
            ->setParameter('stateId', $stateId)
            ->getQuery()
            ->getSingleColumnResult();

        return array_map(static fn (int|string $id): int => (int) $id, $raw);
    }

    public function countDistinctHospitalsForState(int $stateId): int
    {
        return (int) $this->entityManager->createQueryBuilder()
            ->from(AllocationStatsProjection::class, 'p')
            ->select('COUNT(DISTINCT p.hospitalId)')
            ->andWhere('p.stateId = :stateId')
            ->setParameter('stateId', $stateId)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * @return list<int>
     */
    public function distinctHospitalIdsForDispatchArea(int $dispatchAreaId): array
    {
        /** @var list<int|string> $raw */
        $raw = $this->entityManager->createQueryBuilder()
            ->from(AllocationStatsProjection::class, 'p')
            ->select('DISTINCT p.hospitalId')
            ->andWhere('p.dispatchAreaId = :dispatchAreaId')
            ->setParameter('dispatchAreaId', $dispatchAreaId)
            ->getQuery()
            ->getSingleColumnResult();

        return array_map(static fn (int|string $id): int => (int) $id, $raw);
    }

    public function countDistinctHospitalsForDispatchArea(int $dispatchAreaId): int
    {
        return (int) $this->entityManager->createQueryBuilder()
            ->from(AllocationStatsProjection::class, 'p')
            ->select('COUNT(DISTINCT p.hospitalId)')
            ->andWhere('p.dispatchAreaId = :dispatchAreaId')
            ->setParameter('dispatchAreaId', $dispatchAreaId)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * @return list<int>
     */
    public function stateIdsWithAtLeastDistinctHospitals(int $minimumParticipants): array
    {
        return $this->scopeIdsWithAtLeastDistinctHospitals('state_id', $minimumParticipants);
    }

    /**
     * @return list<int>
     */
    public function dispatchAreaIdsWithAtLeastDistinctHospitals(int $minimumParticipants): array
    {
        return $this->scopeIdsWithAtLeastDistinctHospitals('dispatch_area_id', $minimumParticipants);
    }

    /**
     * Scope ids with rows of at least `$minimumParticipants` distinct hospitals, read from the table itself (not the
     * overview views), so the choice is as fresh as the projection.
     *
     * A plain GROUP BY reads every row of the projection (#1193: 130–220 ms per call on production-sized data). The
     * projection has few distinct (scope, hospital) pairs, so a recursive skip scan over the index on
     * (scope column, hospital_id) visits each pair once and jumps over the rest. Both columns are NOT NULL, so the
     * row comparison skips no pair. The result is the same as
     * `SELECT scope GROUP BY scope HAVING COUNT(DISTINCT hospital_id) >= :min ORDER BY scope`.
     *
     * @param 'state_id'|'dispatch_area_id' $scopeColumn backed by idx_asp_state_hospital and idx_asp_dispatch_area_hospital
     *
     * @return list<int>
     */
    private function scopeIdsWithAtLeastDistinctHospitals(string $scopeColumn, int $minimumParticipants): array
    {
        /** @var list<int|string> $raw */
        $raw = $this->entityManager->getConnection()->fetchFirstColumn(<<<SQL
WITH RECURSIVE pairs (scope_id, hospital_id) AS (
    (
        SELECT {$scopeColumn}, hospital_id
        FROM allocation_stats_projection
        ORDER BY {$scopeColumn}, hospital_id
        LIMIT 1
    )
    UNION ALL
    SELECT next_pair.scope_id, next_pair.hospital_id
    FROM pairs
    CROSS JOIN LATERAL (
        SELECT p.{$scopeColumn} AS scope_id, p.hospital_id
        FROM allocation_stats_projection p
        WHERE (p.{$scopeColumn}, p.hospital_id) > (pairs.scope_id, pairs.hospital_id)
        ORDER BY p.{$scopeColumn}, p.hospital_id
        LIMIT 1
    ) next_pair
)
SELECT scope_id
FROM pairs
GROUP BY scope_id
HAVING COUNT(*) >= :min
ORDER BY scope_id
SQL, ['min' => $minimumParticipants], ['min' => ParameterType::INTEGER]);

        return array_map(static fn (int|string $id): int => (int) $id, $raw);
    }
}
