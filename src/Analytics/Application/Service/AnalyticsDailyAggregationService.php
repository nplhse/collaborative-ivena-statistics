<?php

declare(strict_types=1);

namespace App\Analytics\Application\Service;

use App\Analytics\Application\DTO\AnalyticsAggregationResult;
use App\Analytics\Domain\AnalyticsCalendar;
use App\Analytics\Domain\Entity\AnalyticsAccessDaily;
use App\Analytics\Domain\Entity\AnalyticsActiveUsersDaily;
use App\Analytics\Domain\Entity\AnalyticsAggregationRun;
use App\Analytics\Domain\Entity\AnalyticsRequestDaily;
use App\Analytics\Domain\Entity\AnalyticsUniquesDaily;
use App\Analytics\Domain\Enum\FeatureArea;
use App\Analytics\Infrastructure\Persistence\AnalyticsDailyAggregateStore;
use App\Analytics\Infrastructure\Query\AnalyticsDayAggregationQuery;
use App\Analytics\Infrastructure\Repository\AnalyticsActiveUsersDailyRepository;
use Doctrine\ORM\EntityManagerInterface;

final readonly class AnalyticsDailyAggregationService
{
    /** @psalm-suppress PossiblyUnusedMethod */
    public function __construct(
        private AnalyticsDayAggregationQuery $aggregationQuery,
        private AnalyticsDailyAggregateStore $aggregateStore,
        private EntityManagerInterface $entityManager,
        private AnalyticsActiveUsersDailyRepository $activeUsers,
        private AnalyticsRawRetentionService $retentionService,
    ) {
    }

    public function aggregateForDate(\DateTimeImmutable $date): AnalyticsAggregationResult
    {
        $calendarDate = AnalyticsCalendar::startOfDay($date);

        return $this->entityManager->wrapInTransaction(function () use ($calendarDate): AnalyticsAggregationResult {
            $rawRequestCount = $this->aggregationQuery->countRequests($calendarDate);

            // Raw rows of an aggregated day are deleted after the retention period. Rebuilding
            // such a day would replace its aggregates with zeros, so keep them as they are.
            if (0 === $rawRequestCount && $this->aggregationQuery->hasAggregationRun($calendarDate)) {
                return new AnalyticsAggregationResult(
                    date: $calendarDate->format('Y-m-d'),
                    rawRequestCount: 0,
                    aggregateRowsWritten: 0,
                    keptExisting: true,
                );
            }

            $this->aggregateStore->deleteByDate($calendarDate);
            $this->entityManager->clear();

            $rowsWritten = 0;

            $rowsWritten += $this->persistRequestDaily($calendarDate);
            $rowsWritten += $this->persistUniques($calendarDate);
            $accessCounts = $this->aggregationQuery->fetchAccessCounts($calendarDate);
            $rowsWritten += $this->persistAccesses($calendarDate, $rawRequestCount, $accessCounts);
            $this->recordActiveUsers($calendarDate);

            $this->entityManager->persist(new AnalyticsAggregationRun(
                date: $calendarDate,
                rawRequestCount: $rawRequestCount,
                aggregateRowsWritten: $rowsWritten,
            ));
            ++$rowsWritten;

            $this->entityManager->flush();

            return new AnalyticsAggregationResult(
                date: $calendarDate->format('Y-m-d'),
                rawRequestCount: $rawRequestCount,
                aggregateRowsWritten: $rowsWritten,
                unclassifiedRequests: $accessCounts['unclassified'],
            );
        });
    }

    /**
     * Writes the day's counted accesses (#950) when they can be counted, also when they are zero:
     * - a day with requests needs every request classified;
     * - a day without requests counts as zero only inside the counted period, i.e. after a day
     *   with access counts. Before that the day stays outside the counted period.
     *
     * @param array{authenticated: int, anonymous: int, unclassified: int} $accessCounts
     */
    private function persistAccesses(\DateTimeImmutable $date, int $rawRequestCount, array $accessCounts): int
    {
        if ($accessCounts['unclassified'] > 0) {
            return 0;
        }

        if (0 === $rawRequestCount && !$this->aggregationQuery->hasAccessCountsBefore($date)) {
            return 0;
        }

        $this->entityManager->persist(new AnalyticsAccessDaily($date, true, $accessCounts['authenticated']));
        $this->entityManager->persist(new AnalyticsAccessDaily($date, false, $accessCounts['anonymous']));

        return 2;
    }

    private function persistRequestDaily(\DateTimeImmutable $date): int
    {
        $count = 0;
        foreach ($this->aggregationQuery->fetchRequestDaily($date) as $row) {
            $this->entityManager->persist(new AnalyticsRequestDaily(
                date: $date,
                featureArea: FeatureArea::from($row['featureArea']),
                routeName: $row['routeName'],
                isAuthenticated: $row['isAuthenticated'],
                userRole: $row['userRole'],
                requestCount: $row['requestCount'],
            ));
            ++$count;
        }

        return $count;
    }

    private function persistUniques(\DateTimeImmutable $date): int
    {
        $uniques = $this->aggregationQuery->fetchUniques($date);
        if (null === $uniques) {
            return 0;
        }

        $this->entityManager->persist(new AnalyticsUniquesDaily(
            date: $date,
            dau: $uniques['dau'],
            distinctVisitors: $uniques['distinctVisitors'],
            distinctSessions: $uniques['distinctSessions'],
        ));

        return 1;
    }

    /**
     * Rolling WAU/MAU of the day (#1322). A window counts only when it starts on or after the retention cutoff:
     * older raw days may be deleted already, and counting them would understate the users. A window that cannot
     * be counted keeps the value stored before, so re-aggregating older days never replaces a complete value.
     */
    private function recordActiveUsers(\DateTimeImmutable $date): void
    {
        $cutoff = AnalyticsCalendar::daysAgo($this->retentionService->retentionDays());
        $count = fn (int $days): ?int => $date->modify(sprintf('-%d days', $days - 1)) >= $cutoff
            ? $this->aggregationQuery->countDistinctUsers($date, $days)
            : null;
        $wau = $count(7);
        $mau = $count(30);

        $row = $this->activeUsers->findByDate($date);
        if (!$row instanceof AnalyticsActiveUsersDaily) {
            if (null === $wau && null === $mau) {
                return;
            }

            $row = new AnalyticsActiveUsersDaily($date);
            $this->entityManager->persist($row);
        }

        $row->record($wau, $mau);
    }
}
