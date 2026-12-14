<?php

declare(strict_types=1);

namespace App\Tests\Admin\Unit\Application\Audit;

use App\Admin\Application\Audit\AuditEntryDetails;
use App\Admin\Application\Audit\AuditFilterOptions;
use App\Admin\Application\Audit\AuditRequestStats;
use App\Admin\Application\Audit\AuditTimelineCursor;
use App\Admin\Application\Audit\AuditTimelineEntry;
use App\Admin\Application\Audit\AuditTimelineFilter;
use App\Admin\Application\Audit\AuditTimelineReader;

/**
 * In-memory audit log for the service tests. It filters by request, actor and origin only; the SQL with every
 * criterion is tested in AuditTimelineQueryTest.
 */
final class InMemoryAuditTimelineReader implements AuditTimelineReader
{
    /** The limit of the last countNewer() call. */
    public ?int $countLimit = null;

    /**
     * @param list<AuditTimelineEntry> $entries
     */
    public function __construct(private readonly array $entries)
    {
    }

    public function page(AuditTimelineFilter $filter, ?AuditTimelineCursor $after, int $size): array
    {
        $entries = array_filter(
            $this->matching($filter),
            static fn (AuditTimelineEntry $e): bool => !$after instanceof AuditTimelineCursor || [$e->occurredAt, $e->id] < [$after->occurredAt, $after->id],
        );
        usort($entries, static fn (AuditTimelineEntry $a, AuditTimelineEntry $b): int => AuditTimelineEntry::compareAscending($b, $a));

        return ['entries' => \array_slice($entries, 0, $size), 'hasMore' => \count($entries) > $size];
    }

    public function requestStats(array $requestIds, AuditTimelineFilter $filter): array
    {
        $stats = [];
        foreach ($requestIds as $requestId) {
            $all = $this->matching(new AuditTimelineFilter(requestId: $requestId));
            $stats[$requestId] = new AuditRequestStats(
                total: \count($all),
                matching: \count($this->matching($filter->withRequestId($requestId))),
                distinctActors: \count(array_unique(array_map(static fn (AuditTimelineEntry $e): ?int => $e->actorId, $all))),
                distinctOrigins: \count(array_unique(array_map(static fn (AuditTimelineEntry $e): string => $e->origin, $all))),
            );
        }

        return $stats;
    }

    public function request(string $requestId, int $limit): array
    {
        $entries = $this->matching(new AuditTimelineFilter(requestId: $requestId));
        usort($entries, AuditTimelineEntry::compareAscending(...));

        return \array_slice($entries, 0, $limit);
    }

    public function details(int $id): ?AuditEntryDetails
    {
        return null;
    }

    public function filterOptions(): AuditFilterOptions
    {
        return new AuditFilterOptions([], [], []);
    }

    public function countNewer(AuditTimelineFilter $filter, AuditTimelineCursor $since, int $limit): int
    {
        $this->countLimit = $limit;

        return 0;
    }

    /**
     * @return list<AuditTimelineEntry>
     */
    private function matching(AuditTimelineFilter $filter): array
    {
        return array_values(array_filter(
            $this->entries,
            static fn (AuditTimelineEntry $e): bool => (null === $filter->requestId || $filter->requestId === $e->requestId)
                && (null === $filter->actorId || $filter->actorId === $e->actorId)
                && (null === $filter->origin || $filter->origin === $e->origin),
        ));
    }
}
