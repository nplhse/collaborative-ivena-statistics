<?php

declare(strict_types=1);

namespace App\Allocation\Infrastructure\Query\FreeText;

use App\Allocation\Application\Contracts\ReferringReviewReaderInterface;
use App\Allocation\Domain\Enum\ReferringReviewSegment;
use App\Allocation\Domain\Enum\ReferringTermDecision;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Query\QueryBuilder;

/**
 * Reads of the referring hospital review (ADR 054, section 7).
 *
 * @psalm-suppress UnusedClass Wired via ReferringReviewReaderInterface autowiring.
 */
final readonly class ReferringReviewQuery implements ReferringReviewReaderInterface
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    #[\Override]
    public function ownedHospitalIds(int $userId): array
    {
        return array_map(
            intval(...),
            $this->connection->fetchFirstColumn('SELECT id FROM hospital WHERE owner_id = :userId ORDER BY id', ['userId' => $userId]),
        );
    }

    #[\Override]
    public function hasLinksInHospitals(int $termId, array $hospitalIds): bool
    {
        if ([] === $hospitalIds) {
            return false;
        }

        return false !== $this->connection->fetchOne(
            'SELECT 1 FROM allocation_referring_term l JOIN allocation a ON a.id = l.allocation_id WHERE l.referring_term_id = :termId AND a.hospital_id IN (:hospitalIds) LIMIT 1',
            ['termId' => $termId, 'hospitalIds' => $hospitalIds],
            ['hospitalIds' => ArrayParameterType::INTEGER],
        );
    }

    #[\Override]
    public function worklist(ReferringReviewSegment $segment, ?string $search, string $sortBy, string $orderBy, ?array $hospitalIds): QueryBuilder
    {
        $rejected = ReferringReviewSegment::Rejected === $segment;
        $qb = $this->connection->createQueryBuilder()
            ->select(
                't.id',
                't.term',
                't.decision',
                'dh.name AS decided_hospital_name',
                't.place',
                'COUNT(a.id) AS allocations',
                'COUNT(DISTINCT l.resolved_hospital_id) AS proposal_hospitals',
                'CASE WHEN COUNT(DISTINCT l.resolved_hospital_id) = 1 THEN (SELECT ph.name FROM hospital ph WHERE ph.id = MIN(l.resolved_hospital_id)) END AS proposal_hospital_name',
            )
            ->from('referring_term', 't')
            ->leftJoin('t', 'hospital', 'dh', 'dh.id = t.hospital_id')
            ->groupBy('t.id', 'dh.name');

        if ($rejected) {
            // Rejected terms have no links any more; only administrators see them.
            $qb->leftJoin('t', 'allocation_referring_term', 'l', 'l.referring_term_id = t.id')
                ->leftJoin('l', 'allocation', 'a', 'a.id = l.allocation_id')
                ->where('t.decision = :rejected')
                ->setParameter('rejected', ReferringTermDecision::REJECTED->value);
            if (null !== $hospitalIds) {
                $qb->andWhere('1 = 0');
            }
        } else {
            $qb->innerJoin('t', 'allocation_referring_term', 'l', 'l.referring_term_id = t.id')
                ->innerJoin('l', 'allocation', 'a', 'a.id = l.allocation_id');
            $this->restrictToHospitals($qb, $hospitalIds);
            match ($segment) {
                ReferringReviewSegment::Decided => $qb->where('t.decision IN (:decided)')
                    ->setParameter('decided', [ReferringTermDecision::HOSPITAL->value, ReferringTermDecision::PLACE->value], ArrayParameterType::STRING),
                ReferringReviewSegment::WithoutProposal => $qb->where('t.decision IS NULL')->having('MAX(l.resolved_hospital_id) IS NULL'),
                default => $qb->where('t.decision IS NULL'),
            };
            if (null !== $hospitalIds) {
                $qb->andWhere('a.hospital_id IN (:hospitalIds)');
            }
        }

        if (null !== $search && '' !== trim($search)) {
            $qb->andWhere('t.term ILIKE :search')
                ->setParameter('search', '%'.addcslashes(mb_strtolower(trim($search)), '%_\\').'%');
        }

        $direction = 'asc' === $orderBy ? 'ASC' : 'DESC';
        match ($sortBy) {
            'term' => $qb->orderBy('t.term', $direction),
            default => $qb->orderBy('allocations', $direction),
        };

        return $qb->addOrderBy('t.id', 'ASC');
    }

    #[\Override]
    public function nextOpen(?array $hospitalIds, ?string $search, ?int $afterId): ?int
    {
        $qb = $this->worklist(ReferringReviewSegment::Open, $search, 'allocations', 'desc', $hospitalIds);
        $sql = 'SELECT w.id FROM ('.$qb->getSQL().') w';
        /** @var array<string, mixed> $parameters */
        $parameters = $qb->getParameters();
        /** @var array<string, ArrayParameterType|ParameterType> $types */
        $types = $qb->getParameterTypes();

        if (null !== $afterId) {
            $sql .= ' WHERE w.id <> :afterId AND (w.allocations < :afterCount OR (w.allocations = :afterCount AND w.id > :afterId))';
            $parameters['afterId'] = $afterId;
            $parameters['afterCount'] = $this->allocations($afterId, $hospitalIds);
        }

        $id = $this->connection->fetchOne($sql.' ORDER BY w.allocations DESC, w.id ASC LIMIT 1', $parameters, $types);

        return false === $id ? null : (int) $id;
    }

    #[\Override]
    public function counts(?array $hospitalIds): array
    {
        $counts = [];
        foreach (ReferringReviewSegment::cases() as $segment) {
            $qb = $this->worklist($segment, null, 'allocations', 'desc', $hospitalIds);
            /** @var array<string, mixed> $parameters */
            $parameters = $qb->getParameters();
            /** @var array<string, ArrayParameterType|ParameterType> $types */
            $types = $qb->getParameterTypes();
            $counts[$segment->value] = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM ('.$qb->getSQL().') w', $parameters, $types);
        }

        return $counts;
    }

    #[\Override]
    public function allocations(int $termId, ?array $hospitalIds): int
    {
        return (int) $this->linksOf($termId, $hospitalIds)->select('COUNT(*)')->executeQuery()->fetchOne();
    }

    #[\Override]
    public function resolutions(int $termId, ?array $hospitalIds): array
    {
        $rows = $this->linksOf($termId, $hospitalIds)
            ->select('l.resolved_hospital_id AS hospital_id', 'h.name AS hospital_name', 'l.resolved_by', 'COUNT(*) AS allocations')
            ->leftJoin('l', 'hospital', 'h', 'h.id = l.resolved_hospital_id')
            ->groupBy('l.resolved_hospital_id', 'h.name', 'l.resolved_by')
            ->orderBy('allocations', 'DESC')
            ->addOrderBy('h.name', 'ASC')
            ->executeQuery()
            ->fetchAllAssociative();

        return array_map(static fn (array $row): array => [
            'hospital_id' => null === $row['hospital_id'] ? null : (int) $row['hospital_id'],
            'hospital_name' => null === $row['hospital_name'] ? null : (string) $row['hospital_name'],
            'resolved_by' => null === $row['resolved_by'] ? null : (string) $row['resolved_by'],
            'allocations' => (int) $row['allocations'],
        ], $rows);
    }

    #[\Override]
    public function receivingHospitals(int $termId, ?array $hospitalIds): array
    {
        $rows = $this->linksOf($termId, $hospitalIds)
            ->select('h.name', 'COUNT(*) AS allocations')
            ->innerJoin('a', 'hospital', 'h', 'h.id = a.hospital_id')
            ->groupBy('h.name')
            ->orderBy('allocations', 'DESC')
            ->addOrderBy('h.name', 'ASC')
            ->executeQuery()
            ->fetchAllAssociative();

        return array_map(static fn (array $row): array => ['name' => (string) $row['name'], 'allocations' => (int) $row['allocations']], $rows);
    }

    #[\Override]
    public function sampleAllocations(int $termId, ?array $hospitalIds, int $limit = 5): array
    {
        $rows = $this->linksOf($termId, $hospitalIds)
            ->select('a.id', 'a.public_id', 'a.created_at', 'h.name AS hospital_name')
            ->leftJoin('a', 'hospital', 'h', 'h.id = a.hospital_id')
            ->orderBy('a.created_at', 'DESC')
            ->addOrderBy('a.id', 'DESC')
            ->setMaxResults($limit)
            ->executeQuery()
            ->fetchAllAssociative();

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'public_id' => (string) $row['public_id'],
            'created_at' => (string) $row['created_at'],
            'hospital_name' => null === $row['hospital_name'] ? null : (string) $row['hospital_name'],
        ], $rows);
    }

    #[\Override]
    public function places(): array
    {
        return array_map(
            strval(...),
            $this->connection->fetchFirstColumn("SELECT DISTINCT address_city FROM hospital WHERE btrim(address_city) <> '' ORDER BY address_city"),
        );
    }

    /**
     * @param list<int>|null $hospitalIds
     */
    private function linksOf(int $termId, ?array $hospitalIds): QueryBuilder
    {
        $qb = $this->connection->createQueryBuilder()
            ->from('allocation_referring_term', 'l')
            ->innerJoin('l', 'allocation', 'a', 'a.id = l.allocation_id')
            ->where('l.referring_term_id = :termId')
            ->setParameter('termId', $termId);
        $this->restrictToHospitals($qb, $hospitalIds);
        if (null !== $hospitalIds) {
            $qb->andWhere('a.hospital_id IN (:hospitalIds)');
        }

        return $qb;
    }

    /**
     * @param list<int>|null $hospitalIds
     */
    private function restrictToHospitals(QueryBuilder $qb, ?array $hospitalIds): void
    {
        if (null !== $hospitalIds) {
            $qb->setParameter('hospitalIds', [] === $hospitalIds ? [0] : $hospitalIds, ArrayParameterType::INTEGER);
        }
    }
}
