<?php

declare(strict_types=1);

namespace App\Statistics\Infrastructure\Query;

use App\Statistics\Application\DTO\StatisticsDrawerFilter;
use App\Statistics\Infrastructure\Entity\AllocationStatsProjection;
use App\Statistics\Infrastructure\Query\Privacy\EntityHospitalIds;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Component\Uid\Uuid;

final readonly class ProjectionTopEntityQuery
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
     * @return list<array{label:string,count:int,entityId:?int,publicId:?string,hospitalIds:list<int>}>
     */
    public function fetchTopAggregates(
        ?\DateTimeImmutable $from,
        ?\DateTimeImmutable $toExclusive,
        ?array $hospitalIds,
        int $limit,
        string $projectionJoinProperty,
        string $entityFqcn,
        ?StatisticsDrawerFilter $drawerFilter = null,
        ?int $dispatchAreaId = null,
        bool $requireJoinedEntity = false,
    ): array {
        if (!class_exists($entityFqcn)) {
            throw new \InvalidArgumentException(sprintf('Unknown entity class "%s".', $entityFqcn));
        }

        // #2317: the label comes from the joined entity's table, so its writes also make new keys.
        return $this->cache->get(
            'top_entity_aggregates',
            [$this->cache->periodKey($from, $toExclusive), $hospitalIds, $limit, $projectionJoinProperty, $entityFqcn, $drawerFilter, $dispatchAreaId, $requireJoinedEntity],
            fn (): array => $this->computeTopAggregates($from, $toExclusive, $hospitalIds, $limit, $projectionJoinProperty, $entityFqcn, $drawerFilter, $dispatchAreaId, $requireJoinedEntity),
            [$this->entityManager->getClassMetadata($entityFqcn)->getTableName()],
        );
    }

    /**
     * @param list<int>|null $hospitalIds
     * @param class-string   $entityFqcn
     *
     * @return list<array{label:string,count:int,entityId:?int,publicId:?string,hospitalIds:list<int>}>
     */
    private function computeTopAggregates(
        ?\DateTimeImmutable $from,
        ?\DateTimeImmutable $toExclusive,
        ?array $hospitalIds,
        int $limit,
        string $projectionJoinProperty,
        string $entityFqcn,
        ?StatisticsDrawerFilter $drawerFilter,
        ?int $dispatchAreaId,
        bool $requireJoinedEntity,
    ): array {
        $qb = $this->createBaseQb($from, $toExclusive, $hospitalIds, $drawerFilter, $dispatchAreaId);
        if ($requireJoinedEntity) {
            $this->assertProjectionProperty($projectionJoinProperty);
            $qb->innerJoin($entityFqcn, 'ent', 'ON', sprintf('ent.id = p.%s', $projectionJoinProperty))
                ->andWhere(sprintf('p.%s IS NOT NULL', $projectionJoinProperty));
        } else {
            $qb->leftJoin($entityFqcn, 'ent', 'ON', sprintf('ent.id = p.%s', $projectionJoinProperty));
        }

        $qb->select('ent.id AS entityId', 'ent.publicId AS publicId', 'COALESCE(ent.name, :unknown) AS label', 'COUNT(p.id) AS cnt')
            ->setParameter('unknown', 'Unknown')
            ->groupBy('entityId', 'publicId', 'label')
            ->orderBy('cnt', \SortDirection::Descending)
            ->addOrderBy('ent.name')
            ->addOrderBy('entityId')
            ->setMaxResults($limit);

        /** @var list<array{entityId:int|string|null,publicId:Uuid|string|null,label:string,cnt:numeric-string|int}> $rows */
        $rows = $qb->getQuery()->getArrayResult();

        $ranked = array_map(
            static function (array $row): array {
                $entityId = $row['entityId'] ?? null;
                $publicId = $row['publicId'] ?? null;
                if ($publicId instanceof Uuid) {
                    $publicId = $publicId->toRfc4122();
                } elseif (!\is_string($publicId) || '' === $publicId) {
                    $publicId = null;
                }

                return [
                    'label' => $row['label'],
                    'count' => (int) $row['cnt'],
                    'entityId' => null !== $entityId && '' !== $entityId ? (int) $entityId : null,
                    'publicId' => $publicId,
                ];
            },
            $rows,
        );

        $hospitalIdsByEntity = EntityHospitalIds::fetch(
            $this->createBaseQb($from, $toExclusive, $hospitalIds, $drawerFilter, $dispatchAreaId),
            $projectionJoinProperty,
            array_column($ranked, 'entityId'),
        );

        return array_map(
            static fn (array $row): array => $row + ['hospitalIds' => $hospitalIdsByEntity[(string) $row['entityId']] ?? []],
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

    private function assertProjectionProperty(string $property): void
    {
        if (1 !== preg_match('/^[a-zA-Z][a-zA-Z0-9]*$/', $property)) {
            throw new \InvalidArgumentException(sprintf('Invalid projection property "%s".', $property));
        }
    }
}
