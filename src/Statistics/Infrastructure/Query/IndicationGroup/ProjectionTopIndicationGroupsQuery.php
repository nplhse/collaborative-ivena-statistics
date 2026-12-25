<?php

declare(strict_types=1);

namespace App\Statistics\Infrastructure\Query\IndicationGroup;

use App\Allocation\Domain\Entity\IndicationGroup;
use App\Allocation\Domain\Entity\IndicationNormalized;
use App\Statistics\Application\DTO\StatisticsDrawerFilter;
use App\Statistics\Infrastructure\Entity\AllocationStatsProjection;
use App\Statistics\Infrastructure\Query\ProjectionDrawerFilterApplier;
use App\Statistics\Infrastructure\Query\ProjectionFilterApplier;
use App\Statistics\Infrastructure\Query\ProjectionResultCache;
use Doctrine\ORM\EntityManagerInterface;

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
     * @return list<array{groupId: int, label: string, count: int}>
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
            [$this->cache->periodKey($from, $toExclusive), $hospitalIds, $limit, $dispatchAreaId, $drawerFilter],
            fn (): array => $this->compute($from, $toExclusive, $hospitalIds, $limit, $dispatchAreaId, $drawerFilter),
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
     * @return list<array{groupId: int, label: string, count: int}>
     */
    private function compute(
        ?\DateTimeImmutable $from,
        ?\DateTimeImmutable $toExclusive,
        ?array $hospitalIds,
        int $limit,
        ?int $dispatchAreaId,
        ?StatisticsDrawerFilter $drawerFilter,
    ): array {
        $qb = $this->entityManager->createQueryBuilder()
            ->from(AllocationStatsProjection::class, 'p')
            ->innerJoin(IndicationNormalized::class, 'inorm', 'ON', 'inorm.id = p.indicationNormalizedId')
            ->innerJoin(IndicationGroup::class, 'g', 'ON', 'g MEMBER OF inorm.groups')
            ->select('g.id AS groupId', 'g.name AS label', 'COUNT(p.id) AS cnt')
            ->groupBy('groupId', 'label')
            ->orderBy('cnt', \SortDirection::Descending)
            ->addOrderBy('label')
            ->addOrderBy('groupId')
            ->setMaxResults($limit);

        $this->filterApplier->applyCreatedAtRange($qb, 'p.createdAt', $from, $toExclusive);
        $this->filterApplier->applyHospitalScope($qb, 'p.hospitalId', $hospitalIds);
        $this->filterApplier->applyDispatchAreaScope($qb, 'p.dispatchAreaId', $dispatchAreaId);
        if ($drawerFilter instanceof StatisticsDrawerFilter && $drawerFilter->isActive()) {
            $this->drawerFilterApplier->apply($qb, $drawerFilter);
        }

        /** @var list<array{groupId:int|string,label:string,cnt:numeric-string|int}> $rows */
        $rows = $qb->getQuery()->getArrayResult();

        return array_map(
            static fn (array $row): array => [
                'groupId' => (int) $row['groupId'],
                'label' => $row['label'],
                'count' => (int) $row['cnt'],
            ],
            $rows,
        );
    }
}
