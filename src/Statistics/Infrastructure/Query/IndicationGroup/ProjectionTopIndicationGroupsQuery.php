<?php

declare(strict_types=1);

namespace App\Statistics\Infrastructure\Query\IndicationGroup;

use App\Allocation\Domain\Entity\IndicationGroup;
use App\Allocation\Domain\Entity\IndicationNormalized;
use App\Statistics\Application\DTO\StatisticsDrawerFilter;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Infrastructure\Entity\AllocationStatsProjection;
use App\Statistics\Infrastructure\Query\ProjectionDrawerFilterApplier;
use App\Statistics\Infrastructure\Query\ProjectionFilterApplier;
use App\Statistics\Infrastructure\Query\ProjectionResultCache;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;

final readonly class ProjectionTopIndicationGroupsQuery
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private ProjectionFilterApplier $filterApplier,
        private ProjectionDrawerFilterApplier $drawerFilterApplier,
        private ProjectionResultCache $cache,
    ) {
    }

    /**
     * @param list<int>|null $hospitalIds
     *
     * @return list<array{groupId: int, label: string, count: int, hospitalIds: list<int>}>
     */
    public function fetchTopGroupAggregates(
        ?\DateTimeImmutable $from,
        ?\DateTimeImmutable $toExclusive,
        ?array $hospitalIds,
        int $limit,
        ?int $dispatchAreaId = null,
        ?StatisticsDrawerFilter $drawerFilter = null,
    ): array {
        // #2317: labels and group membership come from the indication tables, so their writes also make new keys.
        return $this->cache->get(
            'top_indication_group_aggregates',
            $this->compute(...),
            [new StatisticsPeriodBounds($from, $toExclusive), $hospitalIds, $limit, $dispatchAreaId, $drawerFilter],
            [
                $this->entityManager->getClassMetadata(IndicationNormalized::class)->getTableName(),
                $this->entityManager->getClassMetadata(IndicationGroup::class)->getTableName(),
                'indication_group_indication_normalized',
            ],
        );
    }

    /**
     * @param list<int>|null $hospitalIds
     *
     * @return list<array{groupId: int, label: string, count: int, hospitalIds: list<int>}>
     */
    private function compute(
        StatisticsPeriodBounds $period,
        ?array $hospitalIds,
        int $limit,
        ?int $dispatchAreaId,
        ?StatisticsDrawerFilter $drawerFilter,
    ): array {
        $qb = $this->createBaseQb($period, $hospitalIds, $dispatchAreaId, $drawerFilter)
            ->select('g.id AS groupId', 'g.name AS label', 'COUNT(p.id) AS cnt')
            ->groupBy('groupId', 'label')
            ->orderBy('cnt', \SortDirection::Descending)
            ->addOrderBy('label')
            ->addOrderBy('groupId')
            ->setMaxResults($limit);

        /** @var list<array{groupId:int|string,label:string,cnt:numeric-string|int}> $rows */
        $rows = $qb->getQuery()->getArrayResult();

        $hospitalIdsByGroup = $this->hospitalIdsByGroup(
            $this->createBaseQb($period, $hospitalIds, $dispatchAreaId, $drawerFilter),
            array_map(static fn (array $row): int => (int) $row['groupId'], $rows),
        );

        return array_map(
            static fn (array $row): array => [
                'groupId' => (int) $row['groupId'],
                'label' => $row['label'],
                'count' => (int) $row['cnt'],
                'hospitalIds' => $hospitalIdsByGroup[(int) $row['groupId']] ?? [],
            ],
            $rows,
        );
    }

    /**
     * The hospitals behind the ranked groups, for the small-cell rule (#3288).
     *
     * @param list<int> $groupIds
     *
     * @return array<int, list<int>>
     */
    private function hospitalIdsByGroup(QueryBuilder $baseQb, array $groupIds): array
    {
        if ([] === $groupIds) {
            return [];
        }

        /** @var list<array{groupId: int|string, hospitalId: int|string}> $rows */
        $rows = $baseQb
            ->select('g.id AS groupId', 'p.hospitalId AS hospitalId')
            ->andWhere('g.id IN (:rankedGroupIds)')
            ->setParameter('rankedGroupIds', $groupIds)
            ->groupBy('groupId', 'hospitalId')
            ->orderBy('hospitalId')
            ->getQuery()
            ->getArrayResult();

        $byGroup = [];
        foreach ($rows as $row) {
            $byGroup[(int) $row['groupId']][] = (int) $row['hospitalId'];
        }

        return $byGroup;
    }

    /**
     * @param list<int>|null $hospitalIds
     */
    private function createBaseQb(
        StatisticsPeriodBounds $period,
        ?array $hospitalIds,
        ?int $dispatchAreaId,
        ?StatisticsDrawerFilter $drawerFilter,
    ): QueryBuilder {
        $qb = $this->entityManager->createQueryBuilder()
            ->from(AllocationStatsProjection::class, 'p')
            ->innerJoin(IndicationNormalized::class, 'inorm', 'ON', 'inorm.id = p.indicationNormalizedId')
            ->innerJoin(IndicationGroup::class, 'g', 'ON', 'g MEMBER OF inorm.groups');

        $this->filterApplier->applyCreatedAtRange($qb, 'p.createdAt', $period->from, $period->toExclusive);
        $this->filterApplier->applyHospitalScope($qb, 'p.hospitalId', $hospitalIds);
        $this->filterApplier->applyDispatchAreaScope($qb, 'p.dispatchAreaId', $dispatchAreaId);
        if ($drawerFilter instanceof StatisticsDrawerFilter && $drawerFilter->isActive()) {
            $this->drawerFilterApplier->apply($qb, $drawerFilter);
        }

        return $qb;
    }
}
