<?php

declare(strict_types=1);

namespace App\Statistics\Infrastructure\Query;

use App\Statistics\Application\DTO\StatisticsDrawerFilter;
use App\Statistics\Infrastructure\Entity\AllocationStatsProjection;
use App\Statistics\Infrastructure\Query\Privacy\EntityHospitalIds;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Component\Uid\Uuid;

final readonly class ProjectionDiagnosisQuery
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private ProjectionFilterApplier $filterApplier,
        private ProjectionDrawerFilterApplier $drawerFilterApplier,
        private ProjectionResultCache $cache,
    ) {
    }

    /**
     * Cached until the projection or an indication changes (#3205).
     *
     * @param list<int>|null $hospitalIds
     *
     * @return list<array{label:string,count:int,indicationId:?int,publicId:?string,hospitalIds:list<int>}>
     */
    public function fetchTopDiagnosisAggregates(
        ?\DateTimeImmutable $from,
        ?\DateTimeImmutable $toExclusive,
        ?array $hospitalIds,
        int $limit,
        ?StatisticsDrawerFilter $drawerFilter = null,
        ?int $dispatchAreaId = null,
    ): array {
        return $this->cache->get(
            'top_diagnosis_aggregates',
            [$this->cache->periodKey($from, $toExclusive), $hospitalIds, $limit, $drawerFilter, $dispatchAreaId],
            fn (): array => $this->computeTopDiagnosisAggregates($from, $toExclusive, $hospitalIds, $limit, $drawerFilter, $dispatchAreaId),
            ['indication_normalized'],
        );
    }

    /**
     * @param list<int>|null $hospitalIds
     *
     * @return list<array{label:string,count:int,indicationId:?int,publicId:?string,hospitalIds:list<int>}>
     */
    private function computeTopDiagnosisAggregates(
        ?\DateTimeImmutable $from,
        ?\DateTimeImmutable $toExclusive,
        ?array $hospitalIds,
        int $limit,
        ?StatisticsDrawerFilter $drawerFilter,
        ?int $dispatchAreaId,
    ): array {
        $qb = $this->createBaseQb($from, $toExclusive, $hospitalIds, $drawerFilter, $dispatchAreaId)
            ->leftJoin(\App\Allocation\Domain\Entity\IndicationNormalized::class, 'inorm', 'ON', 'inorm.id = p.indicationNormalizedId')
            ->select('inorm.id AS indicationId', 'inorm.publicId AS publicId', 'COALESCE(inorm.name, :unknown) AS label', 'COUNT(p.id) AS cnt')
            ->setParameter('unknown', 'Unknown')
            ->groupBy('indicationId', 'publicId', 'label')
            ->orderBy('cnt', \SortDirection::Descending)
            ->addOrderBy('inorm.name')
            ->addOrderBy('indicationId')
            ->setMaxResults($limit);

        /** @var list<array{indicationId:int|string|null,publicId:Uuid|string|null,label:string,cnt:numeric-string|int}> $rows */
        $rows = $qb->getQuery()->getArrayResult();

        $ranked = array_map(
            static function (array $row): array {
                $indicationId = $row['indicationId'] ?? null;
                $publicId = $row['publicId'] ?? null;
                if ($publicId instanceof Uuid) {
                    $publicId = $publicId->toRfc4122();
                } elseif (!\is_string($publicId) || '' === $publicId) {
                    $publicId = null;
                }

                return [
                    'label' => $row['label'],
                    'count' => (int) $row['cnt'],
                    'indicationId' => null !== $indicationId && '' !== $indicationId ? (int) $indicationId : null,
                    'publicId' => $publicId,
                ];
            },
            $rows,
        );

        $hospitalIdsByEntity = EntityHospitalIds::fetch(
            $this->createBaseQb($from, $toExclusive, $hospitalIds, $drawerFilter, $dispatchAreaId),
            'indicationNormalizedId',
            array_column($ranked, 'indicationId'),
        );

        return array_map(
            static fn (array $row): array => $row + ['hospitalIds' => $hospitalIdsByEntity[(string) $row['indicationId']] ?? []],
            $ranked,
        );
    }

    /**
     * @param list<int>|null $hospitalIds
     */
    private function createBaseQb(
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
