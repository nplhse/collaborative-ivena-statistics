<?php

declare(strict_types=1);

namespace App\Allocation\Infrastructure\Query;

use App\Allocation\Application\Contracts\IndicationRawOccurrenceReaderInterface;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Psr\Clock\ClockInterface;

final readonly class IndicationRawOccurrenceQuery implements IndicationRawOccurrenceReaderInterface
{
    public function __construct(
        private Connection $connection,
        private ClockInterface $clock,
    ) {
    }

    public function countOpen(): int
    {
        return (int) $this->connection->fetchOne(
            <<<'SQL'
SELECT COUNT(*)::int
FROM indication_raw r
WHERE r.review_status IN ('unreviewed', 'needs_review')
SQL,
        );
    }

    /**
     * Progress of the review worklist (#1402): all raw indications and those reviewed, that is matched, not
     * matchable or ignored. Unreviewed ones and proposals waiting for approval are open.
     *
     * @return array{total: int, reviewed: int}
     */
    public function reviewProgress(): array
    {
        /** @var array{total: int|string, reviewed: int|string} $row */
        $row = $this->connection->fetchAssociative(
            "SELECT COUNT(*) AS total, COUNT(*) FILTER (WHERE review_status IN ('matched', 'not_matchable', 'ignored')) AS reviewed FROM indication_raw",
        );

        return ['total' => (int) $row['total'], 'reviewed' => (int) $row['reviewed']];
    }

    public function countBySegment(string $segment): int
    {
        [$where, $params] = $this->segmentWhereClause($segment);

        return (int) $this->connection->fetchOne(
            sprintf('SELECT COUNT(*)::int FROM indication_raw r WHERE %s', $where),
            $params,
        );
    }

    /**
     * Counts per raw indication of one page. Each count uses the allocation index of its column,
     * instead of grouping the whole allocation table.
     *
     * @param list<int> $rawIds
     *
     * @return array<int, array{occurrence_count: int, primary_count: int, secondary_count: int}>
     */
    public function fetchCountsForIds(array $rawIds): array
    {
        if ([] === $rawIds) {
            return [];
        }

        /** @var list<array{raw_id: int|string, occurrence_count: int|string, primary_count: int|string, secondary_count: int|string}> $rows */
        $rows = $this->connection->executeQuery(
            <<<'SQL'
SELECT c.raw_id,
       c.primary_count + c.secondary_count AS occurrence_count,
       c.primary_count,
       c.secondary_count
FROM (
    SELECT r.id AS raw_id,
           (SELECT COUNT(*)::int FROM allocation a WHERE a.indication_raw_id = r.id) AS primary_count,
           (SELECT COUNT(*)::int FROM allocation a WHERE a.secondary_indication_raw_id = r.id) AS secondary_count
    FROM indication_raw r
    WHERE r.id IN (:rawIds)
) c
SQL,
            ['rawIds' => $rawIds],
            ['rawIds' => ArrayParameterType::INTEGER],
        )->fetchAllAssociative();

        $result = [];
        foreach ($rows as $row) {
            $id = (int) $row['raw_id'];
            $result[$id] = [
                'occurrence_count' => (int) $row['occurrence_count'],
                'primary_count' => (int) $row['primary_count'],
                'secondary_count' => (int) $row['secondary_count'],
            ];
        }

        return $result;
    }

    #[\Override]
    public function fetchOccurrenceCount(int $rawId): int
    {
        $counts = $this->fetchCountsForIds([$rawId]);

        return $counts[$rawId]['occurrence_count'] ?? 0;
    }

    #[\Override]
    public function fetchSampleAllocations(int $rawId, ?array $hospitalIds, int $limit = 5): array
    {
        if ([] === $hospitalIds) {
            return [];
        }

        // The newest ones are picked from both columns first, each through its own index. With "OR" and the order by
        // creation time, PostgreSQL walks all allocations until it finds enough matches, which takes seconds for a
        // rare indication (#3519).
        $scope = null === $hospitalIds ? '' : ' AND hospital_id IN (:hospitalIds)';
        $newest = <<<SQL
SELECT n.id
FROM (
    SELECT id, created_at FROM allocation WHERE indication_raw_id = :rawId{$scope}
    UNION
    SELECT id, created_at FROM allocation WHERE secondary_indication_raw_id = :rawId{$scope}
) n
ORDER BY n.created_at DESC, n.id DESC
LIMIT :limit
SQL;
        $allocations = $this->connection->createQueryBuilder()
            ->from('allocation', 'a')
            ->where('a.id IN ('.$newest.')')
            ->setParameter('rawId', $rawId)
            ->setParameter('limit', $limit, ParameterType::INTEGER);
        if (null !== $hospitalIds) {
            $allocations->setParameter('hospitalIds', $hospitalIds, ArrayParameterType::INTEGER);
        }

        return SampleAllocationRows::newest($allocations, $limit);
    }

    /**
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function segmentWhereClause(string $segment): array
    {
        return match ($segment) {
            'open' => ["r.review_status IN ('unreviewed', 'needs_review')", []],
            'unreviewed' => ["r.review_status = 'unreviewed'", []],
            'needs_review' => ["r.review_status = 'needs_review'", []],
            'new' => [
                "r.review_status IN ('unreviewed', 'needs_review') AND r.created_at >= :since",
                ['since' => $this->clock->now()->modify('-30 days')->format('Y-m-d H:i:s')],
            ],
            'top_open' => ["r.review_status IN ('unreviewed', 'needs_review')", []],
            'matched' => ["r.review_status = 'matched'", []],
            'not_matchable' => ["r.review_status = 'not_matchable'", []],
            'ignored' => ["r.review_status = 'ignored'", []],
            default => ["r.review_status IN ('unreviewed', 'needs_review')", []],
        };
    }
}
