<?php

declare(strict_types=1);

namespace App\Statistics\Infrastructure\Query;

use App\Statistics\Application\Contract\ProjectionEarliestDateProviderInterface;
use App\Statistics\Application\DTO\StatisticsDrawerFilter;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Infrastructure\Entity\AllocationStatsProjection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Contracts\Service\ResetInterface;

final class ProjectionTimeSeriesQuery implements ProjectionEarliestDateProviderInterface, ResetInterface
{
    private bool $earliestCreatedAtLoaded = false;

    private ?\DateTimeImmutable $earliestCreatedAt = null;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ProjectionFilterApplier $filterApplier,
        private readonly ProjectionDrawerFilterApplier $drawerFilterApplier,
        private readonly ProjectionResultCache $cache,
    ) {
    }

    #[\Override]
    public function reset(): void
    {
        $this->earliestCreatedAtLoaded = false;
        $this->earliestCreatedAt = null;
    }

    /**
     * @param list<int>|null $hospitalIds
     */
    public function countCreatedInPeriod(
        ?\DateTimeImmutable $from,
        ?\DateTimeImmutable $toExclusive,
        ?array $hospitalIds,
        ?StatisticsDrawerFilter $drawerFilter = null,
        ?int $dispatchAreaId = null,
        ?string $requireNonNullProperty = null,
    ): int {
        // #2317: pages count the same population several times (totals, privacy, teasers).
        return $this->cache->get(
            'created_in_period_count',
            $this->computeCountCreatedInPeriod(...),
            [new StatisticsPeriodBounds($from, $toExclusive), $hospitalIds, $drawerFilter, $dispatchAreaId, $requireNonNullProperty],
        );
    }

    /**
     * @param list<int>|null $hospitalIds
     */
    private function computeCountCreatedInPeriod(
        StatisticsPeriodBounds $period,
        ?array $hospitalIds,
        ?StatisticsDrawerFilter $drawerFilter,
        ?int $dispatchAreaId,
        ?string $requireNonNullProperty,
    ): int {
        $qb = $this->createBaseCountQb($period->from, $period->toExclusive, $hospitalIds, $drawerFilter, $dispatchAreaId)
            ->select('COUNT(p.id)');
        if (null !== $requireNonNullProperty) {
            if (1 !== preg_match('/^[a-zA-Z][a-zA-Z0-9]*$/', $requireNonNullProperty)) {
                throw new \InvalidArgumentException(sprintf('Invalid projection property "%s".', $requireNonNullProperty));
            }
            $qb->andWhere(sprintf('p.%s IS NOT NULL', $requireNonNullProperty));
        }

        return (int) $qb->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * @param list<int>|null $hospitalIds
     */
    public function hasAnyInScope(?array $hospitalIds, ?int $dispatchAreaId = null): bool
    {
        $row = $this->createBaseCountQb(null, null, $hospitalIds, null, $dispatchAreaId)
            ->select('p.id AS id')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return null !== $row;
    }

    #[\Override]
    public function getEarliestCreatedAt(): ?\DateTimeImmutable
    {
        if ($this->earliestCreatedAtLoaded) {
            return $this->earliestCreatedAt;
        }

        $value = $this->entityManager->createQueryBuilder()
            ->from(AllocationStatsProjection::class, 'p')
            ->select('MIN(p.createdAt) AS min_created_at')
            ->getQuery()
            ->getSingleScalarResult();

        if (null === $value || '' === $value) {
            $this->earliestCreatedAt = null;
            $this->earliestCreatedAtLoaded = true;

            return null;
        }

        if ($value instanceof \DateTimeInterface) {
            $this->earliestCreatedAt = \DateTimeImmutable::createFromInterface($value);
            $this->earliestCreatedAtLoaded = true;

            return $this->earliestCreatedAt;
        }

        $this->earliestCreatedAt = new \DateTimeImmutable((string) $value);
        $this->earliestCreatedAtLoaded = true;

        return $this->earliestCreatedAt;
    }

    /**
     * @param list<int>|null $hospitalIds
     *
     * @return list<array{year:int,month:int,count:int}>
     */
    public function countByMonthInPeriod(
        ?\DateTimeImmutable $from,
        ?\DateTimeImmutable $toExclusive,
        ?array $hospitalIds,
        ?int $dispatchAreaId = null,
        ?StatisticsDrawerFilter $drawerFilter = null,
    ): array {
        $qb = $this->createBaseCountQb($from, $toExclusive, $hospitalIds, $drawerFilter, $dispatchAreaId)
            ->select('p.createdYear AS year', 'p.createdMonth AS month', 'COUNT(p.id) AS count')
            ->groupBy('year', 'month')
            ->orderBy('year', \SortDirection::Ascending)
            ->addOrderBy('month', \SortDirection::Ascending);

        /** @var list<array{year:numeric-string|int,month:numeric-string|int,count:numeric-string|int}> $raw */
        $raw = $qb->getQuery()->getArrayResult();

        return array_map(
            static fn (array $row): array => [
                'year' => (int) $row['year'],
                'month' => (int) $row['month'],
                'count' => (int) $row['count'],
            ],
            $raw,
        );
    }

    /**
     * The hospitals behind each day ("Y-m-d") or month ("Y-m") of a period (#1858), for the small-cell rule. The
     * rows are grouped by hospital, so the result stays small: days or months times hospitals.
     *
     * @param list<int>|null $hospitalIds
     *
     * @return array<string, list<int>>
     */
    public function hospitalsByDateInPeriod(
        ?\DateTimeImmutable $from,
        ?\DateTimeImmutable $toExclusive,
        ?array $hospitalIds,
        bool $byDay,
        ?int $dispatchAreaId = null,
        ?StatisticsDrawerFilter $drawerFilter = null,
    ): array {
        $qb = $this->createBaseCountQb($from, $toExclusive, $hospitalIds, $drawerFilter, $dispatchAreaId)
            ->select('p.createdYear AS year', 'p.createdMonth AS month', 'p.hospitalId AS hospitalId')
            ->groupBy('year', 'month', 'hospitalId');
        if ($byDay) {
            $qb->addSelect('p.createdDay AS day')->addGroupBy('day');
        }

        /** @var list<array{year:numeric-string|int,month:numeric-string|int,day?:numeric-string|int,hospitalId:numeric-string|int}> $rows */
        $rows = $qb->getQuery()->getArrayResult();
        $out = [];
        foreach ($rows as $row) {
            $key = $byDay
                ? sprintf('%04d-%02d-%02d', (int) $row['year'], (int) $row['month'], (int) ($row['day'] ?? 1))
                : sprintf('%04d-%02d', (int) $row['year'], (int) $row['month']);
            $out[$key][] = (int) $row['hospitalId'];
        }

        return $out;
    }

    /**
     * @param list<int>|null $hospitalIds
     *
     * @return array<string,int>
     */
    public function countByDayInPeriod(
        ?\DateTimeImmutable $from,
        \DateTimeImmutable $toExclusive,
        ?array $hospitalIds,
        ?StatisticsDrawerFilter $drawerFilter = null,
        ?int $dispatchAreaId = null,
    ): array {
        $qb = $this->createBaseCountQb($from, $toExclusive, $hospitalIds, $drawerFilter, $dispatchAreaId)
            ->select('p.createdYear AS year', 'p.createdMonth AS month', 'p.createdDay AS day', 'COUNT(p.id) AS count')
            ->groupBy('year', 'month', 'day')
            ->orderBy('year', \SortDirection::Ascending)
            ->addOrderBy('month', \SortDirection::Ascending)
            ->addOrderBy('day', \SortDirection::Ascending);

        /** @var list<array{year:numeric-string|int,month:numeric-string|int,day:numeric-string|int,count:numeric-string|int}> $rows */
        $rows = $qb->getQuery()->getArrayResult();
        $out = [];
        foreach ($rows as $row) {
            $out[sprintf('%04d-%02d-%02d', (int) $row['year'], (int) $row['month'], (int) $row['day'])] = (int) $row['count'];
        }

        return $out;
    }

    /**
     * @param list<int>|null $hospitalIds
     */
    private function createBaseCountQb(
        ?\DateTimeImmutable $from,
        ?\DateTimeImmutable $toExclusive,
        ?array $hospitalIds,
        ?StatisticsDrawerFilter $drawerFilter = null,
        ?int $dispatchAreaId = null,
    ): QueryBuilder {
        $qb = $this->entityManager->createQueryBuilder()
            ->from(AllocationStatsProjection::class, 'p');
        $this->filterApplier->applyCreatedAtRange($qb, 'p.createdAt', $from, $toExclusive);
        $this->filterApplier->applyHospitalScope($qb, 'p.hospitalId', $hospitalIds);
        $this->filterApplier->applyDispatchAreaScope($qb, 'p.dispatchAreaId', $dispatchAreaId);

        if ($drawerFilter instanceof StatisticsDrawerFilter && $drawerFilter->isActive()) {
            $this->drawerFilterApplier->apply($qb, $drawerFilter);
        }

        return $qb;
    }
}
