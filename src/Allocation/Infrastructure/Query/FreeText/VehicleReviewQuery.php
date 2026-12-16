<?php

declare(strict_types=1);

namespace App\Allocation\Infrastructure\Query\FreeText;

use App\Allocation\Application\Contracts\VehicleReviewReaderInterface;
use App\Allocation\Domain\Enum\VehicleReviewSegment;
use App\Allocation\Domain\Enum\VehicleStatus;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Query\QueryBuilder;

/**
 * Reads of the vehicle review (ADR 054). Every count covers the allocations of the given hospitals only; null means all
 * hospitals (administrators). A spelling without links in those hospitals does not appear. Never reads free text.
 *
 * @psalm-suppress UnusedClass Wired via VehicleReviewReaderInterface autowiring.
 */
final readonly class VehicleReviewQuery implements VehicleReviewReaderInterface
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * @return list<int>
     */
    #[\Override]
    public function ownedHospitalIds(int $userId): array
    {
        return array_map(
            intval(...),
            $this->connection->fetchFirstColumn('SELECT id FROM hospital WHERE owner_id = :userId ORDER BY id', ['userId' => $userId]),
        );
    }

    /**
     * @param list<int> $hospitalIds
     */
    #[\Override]
    public function hasLinksInHospitals(int $vehicleId, array $hospitalIds): bool
    {
        if ([] === $hospitalIds) {
            return false;
        }

        return false !== $this->connection->fetchOne(
            'SELECT 1 FROM allocation_vehicle av JOIN allocation a ON a.id = av.allocation_id WHERE av.vehicle_id IN (SELECT f.id FROM vehicle f WHERE f.id = :vehicleId OR f.alias_of_id = :vehicleId) AND a.hospital_id IN (:hospitalIds) LIMIT 1',
            ['vehicleId' => $vehicleId, 'hospitalIds' => $hospitalIds],
            ['hospitalIds' => ArrayParameterType::INTEGER],
        );
    }

    /**
     * Rows of the worklist with `id`, `region_code`, `call_sign`, `type`, `status`, `dispatch_area_name`,
     * `dispatch_area_basis` and `occurrences`.
     *
     * @param list<int>|null $hospitalIds
     */
    #[\Override]
    public function worklist(
        VehicleReviewSegment $segment,
        ?string $search,
        string $sortBy,
        string $orderBy,
        ?array $hospitalIds,
    ): QueryBuilder {
        $qb = $this->connection->createQueryBuilder()
            ->select(
                'v.id',
                'v.region_code',
                'v.call_sign',
                'v.type',
                'v.status',
                'v.dispatch_area_basis',
                'da.name AS dispatch_area_name',
                'COUNT(*) AS occurrences',
            )
            ->from('vehicle', 'v')
            ->innerJoin('v', 'vehicle', 'm', 'm.id = v.id OR m.alias_of_id = v.id')
            ->innerJoin('m', 'allocation_vehicle', 'av', 'av.vehicle_id = m.id')
            ->leftJoin('v', 'dispatch_area', 'da', 'da.id = v.dispatch_area_id')
            ->where('v.status = :status')
            ->andWhere('v.alias_of_id IS NULL')
            ->setParameter('status', $segment->status()->value)
            ->groupBy('v.id', 'da.name');

        $this->restrictToHospitals($qb, $hospitalIds);

        if (null !== $search && '' !== trim($search)) {
            $qb->andWhere('(v.call_sign ILIKE :search OR v.region_code ILIKE :search)')
                ->setParameter('search', '%'.addcslashes(trim($search), '%_\\').'%');
        }

        $direction = 'desc' === $orderBy ? 'DESC' : 'ASC';
        match ($sortBy) {
            'callSign' => $qb->orderBy('v.call_sign', $direction),
            'regionCode' => $qb->orderBy('v.region_code', $direction.' NULLS LAST')->addOrderBy('v.call_sign', 'ASC'),
            default => $qb->orderBy('occurrences', $direction),
        };

        return $qb->addOrderBy('v.id', 'ASC');
    }

    /**
     * Next open spelling after the given one, in the order of the worklist (most occurrences first). Without a current
     * spelling, the first open one.
     *
     * @param list<int>|null $hospitalIds
     */
    #[\Override]
    public function nextOpen(?array $hospitalIds, ?string $search, ?int $afterId): ?int
    {
        $qb = $this->worklist(VehicleReviewSegment::Open, $search, 'occurrences', 'desc', $hospitalIds);
        $sql = 'SELECT w.id FROM ('.$qb->getSQL().') w';
        /** @var array<string, mixed> $parameters */
        $parameters = $qb->getParameters();
        /** @var array<string, ArrayParameterType|ParameterType> $types */
        $types = $qb->getParameterTypes();

        if (null !== $afterId) {
            $sql .= ' WHERE w.id <> :afterId AND (w.occurrences < :afterCount OR (w.occurrences = :afterCount AND w.id > :afterId))';
            $parameters['afterId'] = $afterId;
            $parameters['afterCount'] = $this->occurrences($afterId, $hospitalIds);
        }

        $id = $this->connection->fetchOne($sql.' ORDER BY w.occurrences DESC, w.id ASC LIMIT 1', $parameters, $types);

        return false === $id ? null : (int) $id;
    }

    /**
     * Spellings per status, for the tabs and the progress.
     *
     * @param list<int>|null $hospitalIds
     *
     * @return array<string, int> status value => spellings
     */
    #[\Override]
    public function countsByStatus(?array $hospitalIds): array
    {
        if ([] === $hospitalIds) {
            return [];
        }

        $scope = null === $hospitalIds ? '' : 'JOIN allocation a ON a.id = av.allocation_id AND a.hospital_id IN (:hospitalIds)';
        $rows = $this->connection->fetchAllKeyValue(
            <<<SQL
SELECT v.status, COUNT(*)
FROM vehicle v
WHERE v.alias_of_id IS NULL
  AND EXISTS (SELECT 1 FROM allocation_vehicle av {$scope} WHERE av.vehicle_id IN (SELECT f.id FROM vehicle f WHERE f.id = v.id OR f.alias_of_id = v.id))
GROUP BY v.status
SQL,
            null === $hospitalIds ? [] : ['hospitalIds' => $hospitalIds],
            null === $hospitalIds ? [] : ['hospitalIds' => ArrayParameterType::INTEGER],
        );

        $counts = [];
        foreach ($rows as $status => $count) {
            $counts[(string) $status] = (int) $count;
        }

        return $counts;
    }

    /**
     * @param list<int>|null $hospitalIds
     */
    #[\Override]
    public function occurrences(int $vehicleId, ?array $hospitalIds): int
    {
        $qb = $this->linksOf($vehicleId, $hospitalIds)->select('COUNT(*)');

        return (int) $qb->executeQuery()->fetchOne();
    }

    /**
     * How the spelling was written: occurrences per written prefix value, the key '' for "no prefix".
     *
     * @param list<int>|null $hospitalIds
     *
     * @return array<string, int>
     */
    #[\Override]
    public function prefixCounts(int $vehicleId, ?array $hospitalIds): array
    {
        $qb = $this->linksOf($vehicleId, $hospitalIds)
            ->select("COALESCE(av.written_prefix, '') AS prefix", 'COUNT(*) AS occurrences')
            ->groupBy('prefix')
            ->orderBy('occurrences', 'DESC')
            ->addOrderBy('prefix', 'ASC');

        $counts = [];
        foreach ($qb->executeQuery()->fetchAllKeyValue() as $prefix => $count) {
            $counts[(string) $prefix] = (int) $count;
        }

        return $counts;
    }

    /**
     * Dispatch areas of the allocations that name the spelling.
     *
     * @param list<int>|null $hospitalIds
     *
     * @return list<array{id: int, name: string, occurrences: int}>
     */
    #[\Override]
    public function allocationDispatchAreas(int $vehicleId, ?array $hospitalIds): array
    {
        $qb = $this->linksOf($vehicleId, $hospitalIds)
            ->select('da.id', 'da.name', 'COUNT(*) AS occurrences')
            ->innerJoin('a', 'dispatch_area', 'da', 'da.id = a.dispatch_area_id')
            ->groupBy('da.id', 'da.name')
            ->orderBy('occurrences', 'DESC')
            ->addOrderBy('da.name', 'ASC');

        return array_map(
            static fn (array $row): array => ['id' => (int) $row['id'], 'name' => (string) $row['name'], 'occurrences' => (int) $row['occurrences']],
            $qb->executeQuery()->fetchAllAssociative(),
        );
    }

    /**
     * Dispatch areas of the confirmed spellings with the same regional code, with the number of spellings each.
     * More than one entry means the code points to two dispatch areas.
     *
     * @return list<array{id: int, name: string, vehicles: int}>
     */
    #[\Override]
    public function confirmedDispatchAreasOfCode(string $regionCode): array
    {
        $rows = $this->connection->fetchAllAssociative(
            <<<'SQL'
SELECT da.id, da.name, COUNT(*) AS vehicles
FROM vehicle v
JOIN dispatch_area da ON da.id = v.dispatch_area_id
WHERE v.region_code = :regionCode
  AND v.status = :status
  AND v.alias_of_id IS NULL
GROUP BY da.id, da.name
ORDER BY vehicles DESC, da.name ASC
SQL,
            ['regionCode' => $regionCode, 'status' => VehicleStatus::CONFIRMED->value],
        );

        return array_map(
            static fn (array $row): array => ['id' => (int) $row['id'], 'name' => (string) $row['name'], 'vehicles' => (int) $row['vehicles']],
            $rows,
        );
    }

    /**
     * Ids of the open spellings with the code that have no dispatch area yet, which the bulk option of the review fills.
     * With hospitals, only spellings that occur in their allocations.
     *
     * @param list<int>|null $hospitalIds
     *
     * @return list<int>
     */
    #[\Override]
    public function openWithoutDispatchAreaOfCode(string $regionCode, ?array $hospitalIds): array
    {
        $qb = $this->connection->createQueryBuilder()
            ->select('v.id')
            ->from('vehicle', 'v')
            ->where('v.region_code = :regionCode')
            ->andWhere('v.status = :status')
            ->andWhere('v.dispatch_area_id IS NULL')
            ->andWhere('v.alias_of_id IS NULL')
            ->setParameter('regionCode', $regionCode)
            ->setParameter('status', VehicleStatus::PROPOSED->value)
            ->orderBy('v.id', 'ASC');

        if (null !== $hospitalIds) {
            $qb->andWhere('EXISTS (SELECT 1 FROM allocation_vehicle av JOIN allocation a ON a.id = av.allocation_id WHERE av.vehicle_id = v.id AND a.hospital_id IN (:hospitalIds))')
                ->setParameter('hospitalIds', [] === $hospitalIds ? [0] : $hospitalIds, ArrayParameterType::INTEGER);
        }

        return array_map(intval(...), $qb->executeQuery()->fetchFirstColumn());
    }

    /**
     * Aliases of a canonical spelling with their own occurrences, for administrators.
     *
     * @return list<array{id: int, label: string, occurrences: int}>
     */
    #[\Override]
    public function aliasesOf(int $vehicleId): array
    {
        $rows = $this->connection->fetchAllAssociative(
            <<<'SQL'
SELECT v.id, TRIM(COALESCE(v.region_code, '') || ' ' || v.call_sign) AS label, COUNT(av.allocation_id) AS occurrences
FROM vehicle v
LEFT JOIN allocation_vehicle av ON av.vehicle_id = v.id
WHERE v.alias_of_id = :vehicleId
GROUP BY v.id
ORDER BY occurrences DESC, v.id ASC
SQL,
            ['vehicleId' => $vehicleId],
        );

        return array_map(
            static fn (array $row): array => ['id' => (int) $row['id'], 'label' => (string) $row['label'], 'occurrences' => (int) $row['occurrences']],
            $rows,
        );
    }

    /**
     * Canonical spellings with the same call sign that may be the same vehicle: another or no regional code, and the
     * same dispatch area or none; spellings of the same dispatch area come first. For the merge section of administrators.
     *
     * @return list<array{id: int, label: string, status: string, occurrences: int}>
     */
    #[\Override]
    public function mergeCandidates(int $vehicleId): array
    {
        $rows = $this->connection->fetchAllAssociative(
            <<<'SQL'
SELECT c.id, TRIM(COALESCE(c.region_code, '') || ' ' || c.call_sign) AS label, c.status,
       (SELECT COUNT(*) FROM allocation_vehicle av WHERE av.vehicle_id IN (SELECT f.id FROM vehicle f WHERE f.id = c.id OR f.alias_of_id = c.id)) AS occurrences
FROM vehicle v
JOIN vehicle c ON c.call_sign = v.call_sign AND c.id <> v.id AND c.alias_of_id IS NULL
WHERE v.id = :vehicleId
  AND c.region_code IS DISTINCT FROM v.region_code
  AND (c.dispatch_area_id IS NULL OR v.dispatch_area_id IS NULL OR c.dispatch_area_id = v.dispatch_area_id)
ORDER BY CASE WHEN c.dispatch_area_id IS NOT DISTINCT FROM v.dispatch_area_id THEN 0 ELSE 1 END, occurrences DESC, c.id ASC
LIMIT 10
SQL,
            ['vehicleId' => $vehicleId],
        );

        return array_map(
            static fn (array $row): array => ['id' => (int) $row['id'], 'label' => (string) $row['label'], 'status' => (string) $row['status'], 'occurrences' => (int) $row['occurrences']],
            $rows,
        );
    }

    /**
     * Ids of the spellings with exactly this regional code (null: none) and call sign.
     *
     * @return list<int>
     */
    #[\Override]
    public function findSpellings(?string $regionCode, string $callSign): array
    {
        return array_map(intval(...), $this->connection->fetchFirstColumn(
            'SELECT id FROM vehicle WHERE region_code IS NOT DISTINCT FROM :regionCode AND call_sign = :callSign ORDER BY id',
            ['regionCode' => $regionCode, 'callSign' => $callSign],
        ));
    }

    /**
     * Newest allocations that name the spelling, for links to Explore.
     *
     * @param list<int>|null $hospitalIds
     *
     * @return list<array{id: int, public_id: string, created_at: string, hospital_name: string|null}>
     */
    #[\Override]
    public function sampleAllocations(int $vehicleId, ?array $hospitalIds, int $limit = 5): array
    {
        $qb = $this->linksOf($vehicleId, $hospitalIds)
            ->select('a.id', 'a.public_id', 'a.created_at', 'h.name AS hospital_name')
            ->leftJoin('a', 'hospital', 'h', 'h.id = a.hospital_id')
            ->orderBy('a.created_at', 'DESC')
            ->addOrderBy('a.id', 'DESC')
            ->setMaxResults($limit);

        return array_map(
            static fn (array $row): array => [
                'id' => (int) $row['id'],
                'public_id' => (string) $row['public_id'],
                'created_at' => (string) $row['created_at'],
                'hospital_name' => null === $row['hospital_name'] ? null : (string) $row['hospital_name'],
            ],
            $qb->executeQuery()->fetchAllAssociative(),
        );
    }

    /**
     * @param list<int>|null $hospitalIds
     */
    private function linksOf(int $vehicleId, ?array $hospitalIds): QueryBuilder
    {
        $qb = $this->connection->createQueryBuilder()
            ->from('allocation_vehicle', 'av')
            ->innerJoin('av', 'allocation', 'a', 'a.id = av.allocation_id')
            ->where('av.vehicle_id IN (SELECT f.id FROM vehicle f WHERE f.id = :vehicleId OR f.alias_of_id = :vehicleId)')
            ->setParameter('vehicleId', $vehicleId);

        if (null !== $hospitalIds) {
            $qb->andWhere('a.hospital_id IN (:hospitalIds)')
                ->setParameter('hospitalIds', [] === $hospitalIds ? [0] : $hospitalIds, ArrayParameterType::INTEGER);
        }

        return $qb;
    }

    /**
     * @param list<int>|null $hospitalIds
     */
    private function restrictToHospitals(QueryBuilder $qb, ?array $hospitalIds): void
    {
        if (null === $hospitalIds) {
            return;
        }

        $qb->innerJoin('av', 'allocation', 'a', 'a.id = av.allocation_id')
            ->andWhere('a.hospital_id IN (:hospitalIds)')
            ->setParameter('hospitalIds', [] === $hospitalIds ? [0] : $hospitalIds, ArrayParameterType::INTEGER);
    }
}
