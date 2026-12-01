<?php

declare(strict_types=1);

namespace App\Allocation\Infrastructure\Repository;

use App\Allocation\Domain\Entity\Allocation;
use App\Allocation\Domain\Enum\AllocationGender;
use App\Allocation\Domain\Enum\AllocationUrgency;
use App\Import\Domain\Entity\Import;
use App\Shared\Infrastructure\Repository\PublicIdRepositoryTrait;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * @extends ServiceEntityRepository<Allocation>
 */
final class AllocationRepository extends ServiceEntityRepository
{
    use PublicIdRepositoryTrait;

    public function __construct(
        ManagerRegistry $registry,
        private readonly ClockInterface $clock,
    ) {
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

    public function findOneForShow(int $id): ?Allocation
    {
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
            ->where('a.id = :id')
            ->setParameter('id', $id, Types::INTEGER)
            ->getQuery()
            ->getOneOrNullResult();

        return $allocation;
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

    /**
     * @return list<array{year: int, month: int, count: int}>
     */
    public function countByMonthLast12Months(): array
    {
        $from = $this->clock->now()->modify('first day of this month')
            ->modify('-11 months')
            ->setTime(0, 0, 0);

        return $this->aggregateCountByMonthSince($from, null);
    }

    /**
     * Wie {@see countByMonthLast12Months()}, eingeschränkt auf die angegebenen Krankenhäuser.
     *
     * @param list<int> $hospitalIds
     *
     * @return list<array{year: int, month: int, count: int}>
     */
    public function countByMonthLast12MonthsForHospitals(array $hospitalIds): array
    {
        if ([] === $hospitalIds) {
            return [];
        }

        $from = $this->clock->now()->modify('first day of this month')
            ->modify('-11 months')
            ->setTime(0, 0, 0);

        return $this->aggregateCountByMonthSince($from, $hospitalIds);
    }

    /**
     * @param list<int>|null $hospitalIds
     *
     * @return list<array{year: int, month: int, count: int}>
     */
    private function aggregateCountByMonthSince(\DateTimeImmutable $from, ?array $hospitalIds): array
    {
        $sql = <<<'SQL'
SELECT EXTRACT(YEAR FROM created_at)::INT AS year,
       EXTRACT(MONTH FROM created_at)::INT AS month,
       COUNT(id)::INT AS count
FROM allocation
WHERE created_at >= :from
  AND created_at IS NOT NULL
SQL;
        $params = ['from' => $from];
        $types = ['from' => Types::DATETIME_IMMUTABLE];

        if (null !== $hospitalIds) {
            $sql .= ' AND hospital_id IN (:hospitalIds)';
            $params['hospitalIds'] = $hospitalIds;
            $types['hospitalIds'] = ArrayParameterType::INTEGER;
        }

        $sql .= ' GROUP BY 1, 2 ORDER BY 1 ASC, 2 ASC';

        /** @var list<array{year:numeric-string|int,month:numeric-string|int,count:numeric-string|int}> $raw */
        $raw = $this->getEntityManager()->getConnection()->fetchAllAssociative($sql, $params, $types);

        return $this->mapMonthCountRows($raw);
    }

    /**
     * @param list<array{year:numeric-string|int,month:numeric-string|int,count:numeric-string|int}> $raw
     *
     * @return list<array{year: int, month: int, count: int}>
     */
    private function mapMonthCountRows(array $raw): array
    {
        return array_map(
            static fn (array $row): array => [
                'year' => (int) $row['year'],
                'month' => (int) $row['month'],
                'count' => (int) $row['count'],
            ],
            $raw,
        );
    }

    public function countAll(): int
    {
        return (int) $this->createQueryBuilder('a')
            ->select('COUNT(a.id)')
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function countBefore(\DateTimeInterface $before): int
    {
        return (int) $this->createQueryBuilder('a')
            ->select('COUNT(a.id)')
            ->where('a.createdAt < :before')
            ->setParameter('before', $before, Types::DATETIME_IMMUTABLE)
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function getEarliestCreatedAt(): ?\DateTimeImmutable
    {
        $qb = $this->createQueryBuilder('a')
            ->select('MIN(a.createdAt)')
            ->where('a.createdAt IS NOT NULL');

        $result = $qb->getQuery()->getSingleScalarResult();

        if (null === $result) {
            return null;
        }

        if ($result instanceof \DateTimeInterface) {
            return \DateTimeImmutable::createFromInterface($result);
        }

        if ('' === (string) $result) {
            return null;
        }

        return new \DateTimeImmutable((string) $result);
    }

    public function countCreatedSince(\DateTimeInterface $from): int
    {
        return $this->countCreatedInPeriod($from, null);
    }

    public function countCreatedInPeriod(\DateTimeInterface $from, ?\DateTimeInterface $toExclusive): int
    {
        $qb = $this->createQueryBuilder('a')
            ->select('COUNT(a.id)')
            ->where('a.createdAt >= :from')
            ->setParameter('from', $from, Types::DATETIME_IMMUTABLE);
        $this->applyCreatedAtBefore($qb, $toExclusive);

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    /**
     * @param list<int> $hospitalIds
     */
    public function countCreatedSinceForHospitals(\DateTimeInterface $from, array $hospitalIds): int
    {
        return $this->countCreatedInPeriodForHospitals($from, null, $hospitalIds);
    }

    /**
     * @param list<int> $hospitalIds
     */
    public function countCreatedInPeriodForHospitals(
        \DateTimeInterface $from,
        ?\DateTimeInterface $toExclusive,
        array $hospitalIds,
    ): int {
        if ([] === $hospitalIds) {
            return 0;
        }

        $qb = $this->createQueryBuilder('a')
            ->select('COUNT(a.id)')
            ->where('a.createdAt >= :from')
            ->andWhere('a.hospital IN (:hospitalIds)')
            ->setParameter('from', $from, Types::DATETIME_IMMUTABLE)
            ->setParameter('hospitalIds', $hospitalIds);
        $this->applyCreatedAtBefore($qb, $toExclusive);

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    /**
     * @param list<int> $hospitalIds
     *
     * @return array<string, int> Keys M, F, X
     */
    public function countGroupedByGenderSinceForHospitals(\DateTimeInterface $from, array $hospitalIds): array
    {
        return $this->countGroupedByGenderInPeriodForHospitals($from, null, $hospitalIds);
    }

    /**
     * @param list<int> $hospitalIds
     *
     * @return array<string, int>
     */
    public function countGroupedByGenderInPeriodForHospitals(
        \DateTimeInterface $from,
        ?\DateTimeInterface $toExclusive,
        array $hospitalIds,
    ): array {
        if ([] === $hospitalIds) {
            return [];
        }

        $qb = $this->createQueryBuilder('a')
            ->select('a.gender AS gender')
            ->addSelect('COUNT(a.id) AS cnt')
            ->where('a.createdAt >= :from')
            ->andWhere('a.hospital IN (:hospitalIds)')
            ->setParameter('from', $from, Types::DATETIME_IMMUTABLE)
            ->setParameter('hospitalIds', $hospitalIds)
            ->groupBy('a.gender');
        $this->applyCreatedAtBefore($qb, $toExclusive);
        $rows = $qb->getQuery()->getArrayResult();

        $out = [];
        foreach ($rows as $row) {
            $gender = $row['gender'] ?? null;
            $key = $gender instanceof AllocationGender ? $gender->value : (string) $gender;
            $out[$key] = isset($row['cnt']) ? (int) $row['cnt'] : 0;
        }

        return $out;
    }

    /**
     * @param list<int> $hospitalIds
     *
     * @return array<int, int> Keys 1, 2, 3 (AllocationUrgency)
     */
    public function countGroupedByUrgencySinceForHospitals(\DateTimeInterface $from, array $hospitalIds): array
    {
        return $this->countGroupedByUrgencyInPeriodForHospitals($from, null, $hospitalIds);
    }

    /**
     * @param list<int> $hospitalIds
     *
     * @return array<int, int>
     */
    public function countGroupedByUrgencyInPeriodForHospitals(
        \DateTimeInterface $from,
        ?\DateTimeInterface $toExclusive,
        array $hospitalIds,
    ): array {
        if ([] === $hospitalIds) {
            return [];
        }

        $qb = $this->createQueryBuilder('a')
            ->select('a.urgency AS urgency')
            ->addSelect('COUNT(a.id) AS cnt')
            ->where('a.createdAt >= :from')
            ->andWhere('a.hospital IN (:hospitalIds)')
            ->setParameter('from', $from, Types::DATETIME_IMMUTABLE)
            ->setParameter('hospitalIds', $hospitalIds)
            ->groupBy('a.urgency');
        $this->applyCreatedAtBefore($qb, $toExclusive);
        $rows = $qb->getQuery()->getArrayResult();

        $out = [];
        foreach ($rows as $row) {
            $urgency = $row['urgency'] ?? null;
            $key = $urgency instanceof AllocationUrgency ? $urgency->value : (int) $urgency;
            $out[$key] = isset($row['cnt']) ? (int) $row['cnt'] : 0;
        }

        return $out;
    }

    /**
     * @return array<string, int> Keys M, F, X
     */
    public function countGroupedByGenderSince(\DateTimeInterface $from): array
    {
        return $this->countGroupedByGenderInPeriod($from, null);
    }

    /**
     * @return array<string, int>
     */
    public function countGroupedByGenderInPeriod(\DateTimeInterface $from, ?\DateTimeInterface $toExclusive): array
    {
        $qb = $this->createQueryBuilder('a')
            ->select('a.gender AS gender')
            ->addSelect('COUNT(a.id) AS cnt')
            ->where('a.createdAt >= :from')
            ->setParameter('from', $from, Types::DATETIME_IMMUTABLE)
            ->groupBy('a.gender');
        $this->applyCreatedAtBefore($qb, $toExclusive);
        $rows = $qb->getQuery()->getArrayResult();

        $out = [];
        foreach ($rows as $row) {
            $gender = $row['gender'] ?? null;
            $key = $gender instanceof AllocationGender ? $gender->value : (string) $gender;
            $out[$key] = isset($row['cnt']) ? (int) $row['cnt'] : 0;
        }

        return $out;
    }

    /**
     * @return array<int, int> Keys 1, 2, 3 (AllocationUrgency)
     */
    public function countGroupedByUrgencySince(\DateTimeInterface $from): array
    {
        return $this->countGroupedByUrgencyInPeriod($from, null);
    }

    /**
     * @return array<int, int>
     */
    public function countGroupedByUrgencyInPeriod(\DateTimeInterface $from, ?\DateTimeInterface $toExclusive): array
    {
        $qb = $this->createQueryBuilder('a')
            ->select('a.urgency AS urgency')
            ->addSelect('COUNT(a.id) AS cnt')
            ->where('a.createdAt >= :from')
            ->setParameter('from', $from, Types::DATETIME_IMMUTABLE)
            ->groupBy('a.urgency');
        $this->applyCreatedAtBefore($qb, $toExclusive);
        $rows = $qb->getQuery()->getArrayResult();

        $out = [];
        foreach ($rows as $row) {
            $urgency = $row['urgency'] ?? null;
            $key = $urgency instanceof AllocationUrgency ? $urgency->value : (int) $urgency;
            $out[$key] = isset($row['cnt']) ? (int) $row['cnt'] : 0;
        }

        return $out;
    }

    /**
     * Häufigste Indikations-/Diagnose-Bezeichnungen: normalisierter Name, sonst Roh-Name.
     *
     * Aggregiert in PHP (wie {@see aggregateCountByMonthSince()}), da Doctrine-DQL kein
     * GROUP BY mit COALESCE-Ausdrücken zuverlässig unterstützt.
     *
     * @param list<int>|null $hospitalIds null = keine Krankenhaus-Einschränkung
     *
     * @return list<array{label: string, count: int}>
     */
    public function fetchTopDiagnosisAggregates(
        \DateTimeInterface $from,
        ?\DateTimeInterface $toExclusive,
        ?array $hospitalIds,
        int $limit,
    ): array {
        if (null !== $hospitalIds && [] === $hospitalIds) {
            return [];
        }

        $qb = $this->createQueryBuilder('a')
            ->join('a.indicationRaw', 'inRaw')
            ->leftJoin('a.indicationNormalized', 'inNorm')
            ->where('a.createdAt >= :from')
            ->setParameter('from', $from, Types::DATETIME_IMMUTABLE);
        $this->applyCreatedAtBefore($qb, $toExclusive);

        if (null !== $hospitalIds) {
            $qb->andWhere('a.hospital IN (:hospitalIds)')
                ->setParameter('hospitalIds', $hospitalIds);
        }

        /** @var Allocation[] $allocations */
        $allocations = $qb->getQuery()->getResult();

        $buckets = [];
        foreach ($allocations as $allocation) {
            $normalized = $allocation->getIndicationNormalized();
            $raw = $allocation->getIndicationRaw();

            $normName = $normalized?->getName();
            $label = (null !== $normName && '' !== $normName)
                ? $normName
                : ($raw?->getName() ?? '');
            if ('' === $label) {
                continue;
            }

            $buckets[$label] = ($buckets[$label] ?? 0) + 1;
        }

        arsort($buckets, \SORT_NUMERIC);

        $out = [];
        foreach ($buckets as $label => $count) {
            $out[] = ['label' => $label, 'count' => $count];
            if (\count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }

    private function applyCreatedAtBefore(\Doctrine\ORM\QueryBuilder $qb, ?\DateTimeInterface $toExclusive): void
    {
        if (!$toExclusive instanceof \DateTimeInterface) {
            return;
        }

        $qb->andWhere('a.createdAt < :toExclusive')
            ->setParameter('toExclusive', $toExclusive, Types::DATETIME_IMMUTABLE);
    }
}
