<?php

declare(strict_types=1);

namespace App\Analytics\Application\Service;

use App\Analytics\Application\DTO\UsageAnalyticsOverviewDto;
use App\Analytics\Application\DTO\UsageTrendDto;
use App\Analytics\Domain\AnalyticsCalendar;
use App\Analytics\Infrastructure\Query\AnalyticsMonthlyUsersQuery;
use App\Analytics\Infrastructure\Query\AnalyticsReportingQuery;
use App\Analytics\Infrastructure\Repository\AnalyticsRequestRepository;
use App\Shared\Application\DateTime\CalendarBucket;

final readonly class AnalyticsDashboardService
{
    private const int MAU_DAYS = 30;

    /** @psalm-suppress PossiblyUnusedMethod */
    public function __construct(
        private AnalyticsRequestRepository $requestRepository,
        private AnalyticsReportingQuery $reportingQuery,
        private AnalyticsMonthlyUsersService $monthlyUsersService,
        private AnalyticsMonthlyUsersQuery $monthlyUsersQuery,
    ) {
    }

    public function getOverview(): UsageAnalyticsOverviewDto
    {
        $from7 = AnalyticsCalendar::daysAgo(6);

        return new UsageAnalyticsOverviewDto(
            requestsToday: $this->reportingQuery->countSince(AnalyticsCalendar::startOfToday()),
            requestsLast7Days: $this->reportingQuery->countSince($from7),
            requestsLast30Days: $this->reportingQuery->countSince(AnalyticsCalendar::daysAgo(29)),
            featureAreas: $this->reportingQuery->featureAreaDistributionSince($from7),
            topRoutes: $this->reportingQuery->topRoutesSince($from7),
            authenticationSplit: $this->reportingQuery->authenticationSplitSince($from7),
            retention: $this->requestRepository->retentionSnapshot(),
        );
    }

    /**
     * Distinct users today (DAU), in the last 7 days (WAU) and in the last 30 days (MAU), Berlin calendar days
     * including today; the same numbers as on the usage analytics overview. `previousMau` is the stored MAU of the
     * 30 days before (the day 30 days ago), null until the daily aggregation has counted it.
     *
     * @return array{dau: int, wau: int, mau: int, previousMau: ?int}
     */
    public function getActiveUsers(): array
    {
        $retention = $this->requestRepository->retentionSnapshot();
        $previousDay = AnalyticsCalendar::daysAgo(self::MAU_DAYS);
        $previous = $this->reportingQuery->activeUsersByDay($previousDay, $previousDay->modify('+1 day'));

        return [
            'dau' => $retention['dau'],
            'wau' => $retention['wau'],
            'mau' => $retention['mau'],
            'previousMau' => $previous[$previousDay->format('Y-m-d')]['mau'] ?? null,
        ];
    }

    /**
     * Users for the last `$days` days including today, or with null since the first aggregated day (#2656), grouped by
     * `$bucket`. Past days come from the daily aggregates, today from the raw rows; a past day without a counted value
     * is null and left out of an average.
     *
     * - Per day: DAU, WAU and MAU of the day.
     * - Per calendar week: the average DAU of its days in the period (one decimal), and the distinct users of the whole week, which
     *   is the stored WAU of its Sunday; null while the week has not ended.
     * - Per calendar month: the average DAU of its days in the period, and the distinct users of the whole month
     *   (#2695): the stored count of an ended month (null when it could not be counted) and the month to date for the
     *   current month.
     * - Per calendar year (more than CalendarBucket::MAX_MONTHS months): the average DAU of its days in the period.
     */
    public function getUsageTrend(?int $days, CalendarBucket $bucket): UsageTrendDto
    {
        $today = AnalyticsCalendar::startOfToday();
        $from = null === $days
            ? min($this->reportingQuery->firstAggregatedDay() ?? $today, $today)
            : $today->modify(sprintf('-%d days', $days - 1));
        $tomorrow = $today->modify('+1 day');
        $bucket = $bucket->fit($from, $tomorrow);
        $byDay = $this->reportingQuery->activeUsersByDay($from, $today);
        $live = $this->requestRepository->retentionSnapshot();
        $byDay[$today->format('Y-m-d')] = ['dau' => $live['dau'], 'wau' => $live['wau'], 'mau' => $live['mau']];

        $monthlyUsers = [];
        if (CalendarBucket::Month === $bucket) {
            $monthlyUsers = $this->monthlyUsersQuery->storedMonths(CalendarBucket::Month->start($from), $tomorrow);
            $monthlyUsers[CalendarBucket::Month->start($today)->format('Y-m-d')] = $this->monthlyUsersService->currentMonthToDate();
        }

        $labels = $dau = $wau = $mau = [];
        foreach ($bucket->groups($from, $tomorrow) as $group) {
            $labels[] = $bucket->label($group['start']);
            if (CalendarBucket::Day === $bucket) {
                $row = $byDay[$group['start']->format('Y-m-d')] ?? null;
                $dau[] = $row['dau'] ?? null;
                $wau[] = $row['wau'] ?? null;
                $mau[] = $row['mau'] ?? null;

                continue;
            }

            $dailyUsers = [];
            for ($day = $group['from']; $day < $group['toExclusive']; $day = $day->modify('+1 day')) {
                $value = $byDay[$day->format('Y-m-d')]['dau'] ?? null;
                if (null !== $value) {
                    $dailyUsers[] = $value;
                }
            }

            $dau[] = [] === $dailyUsers ? null : round(array_sum($dailyUsers) / \count($dailyUsers), 1);
            $groupEnd = $bucket->next($group['start']);
            $wau[] = $groupEnd <= $today ? ($byDay[$groupEnd->modify('-1 day')->format('Y-m-d')]['wau'] ?? null) : null;
            $mau[] = $monthlyUsers[$group['start']->format('Y-m-d')] ?? null;
        }

        return match ($bucket) {
            CalendarBucket::Day => new UsageTrendDto($labels, $dau, $wau, $mau),
            CalendarBucket::Week => new UsageTrendDto($labels, $dau, $wau, null),
            CalendarBucket::Month => new UsageTrendDto($labels, $dau, null, $mau),
            CalendarBucket::Year => new UsageTrendDto($labels, $dau, null, null),
        };
    }
}
