<?php

declare(strict_types=1);

namespace App\Kpi\Application\Service;

use App\Kpi\Application\Contract\AdminLinkGeneratorInterface;
use App\Kpi\Application\DTO\KpiCardDto;
use App\Kpi\Application\DTO\KpiCardsDto;
use App\Kpi\Application\DTO\KpiChangeDto;
use App\Kpi\Application\DTO\KpiChartSeriesDto;
use App\Kpi\Infrastructure\Repository\KpiDailyRepository;
use Psr\Clock\ClockInterface;
use Symfony\Component\Translation\TranslatableMessage;

final readonly class KpiDashboardService
{
    private const string TIMEZONE = 'Europe/Berlin';

    public function __construct(
        private KpiDailyRepository $kpiDailyRepository,
        private ActiveHospitalCounter $activeHospitalCounter,
        private AdminLinkGeneratorInterface $adminLinkGenerator,
        private ClockInterface $clock,
    ) {
    }

    /**
     * The KPI cards for the period, each compared with the period of the same length before it; all data has no
     * comparison. Definitions: docs/04-features/kpi/kpi-aggregation.md#admin-kpi-row.
     */
    public function getCards(KpiPeriod $period): KpiCardsDto
    {
        [$from, $toExclusive] = $this->period($period);
        $days = $period->days();
        $previousFrom = null === $days ? null : $from->modify(sprintf('-%d days', $days));

        $current = $this->kpiDailyRepository->globalTotalsInRange($from, $toExclusive);
        $activeHospitals = $this->activeHospitalCounter->countInPeriod($from, $toExclusive);
        $imported = $current['recordsTotal'] - $current['recordsRejected'];
        $rejectionRate = $this->rejectionRate($current);

        $activeHospitalsChange = $importedChange = $rejectionRateChange = null;
        if ($previousFrom instanceof \DateTimeImmutable) {
            $previous = $this->kpiDailyRepository->globalTotalsInRange($previousFrom, $from);
            $previousRejectionRate = $this->rejectionRate($previous);
            $activeHospitalsChange = new KpiChangeDto(
                (float) ($activeHospitals - $this->activeHospitalCounter->countInPeriod($previousFrom, $from)),
                KpiChangeDto::UNIT_COUNT,
            );
            $importedChange = new KpiChangeDto(
                self::percentChange($imported, $previous['recordsTotal'] - $previous['recordsRejected']),
                KpiChangeDto::UNIT_PERCENT,
            );
            $rejectionRateChange = new KpiChangeDto(
                null === $rejectionRate || null === $previousRejectionRate ? null : round($rejectionRate - $previousRejectionRate, 2),
                KpiChangeDto::UNIT_POINTS,
                lowerIsBetter: true,
            );
        }

        return new KpiCardsDto([
            new KpiCardDto(
                label: new TranslatableMessage('kpi.card.active_hospitals', domain: 'admin'),
                value: $activeHospitals,
                detailUrl: $this->adminLinkGenerator->hospitalCrudIndexUrl(),
                icon: 'fas fa-hospital',
                detail: new TranslatableMessage(
                    'kpi.card.active_hospitals.detail',
                    ['participating' => $this->kpiDailyRepository->countParticipatingHospitals()],
                    'admin',
                ),
                change: $activeHospitalsChange,
            ),
            new KpiCardDto(
                label: new TranslatableMessage('kpi.card.records_imported', domain: 'admin'),
                value: $imported,
                detailUrl: $this->adminLinkGenerator->importCrudIndexUrl(),
                icon: 'fa fa-database',
                detail: new TranslatableMessage('kpi.card.records_imported.detail', [
                    'total' => $current['recordsTotal'],
                    'imports' => $current['importsCount'],
                ], 'admin'),
                change: $importedChange,
            ),
            new KpiCardDto(
                label: new TranslatableMessage('kpi.card.rejection_rate', domain: 'admin'),
                value: $rejectionRate,
                detailUrl: $this->adminLinkGenerator->importRejectCrudIndexUrl(),
                icon: 'fas fa-chart-line',
                isPercent: true,
                detail: new TranslatableMessage('kpi.card.rejection_rate.detail', [
                    'rejected' => $current['recordsRejected'],
                    'total' => $current['recordsTotal'],
                ], 'admin'),
                change: $rejectionRateChange,
            ),
        ]);
    }

    /**
     * Relative change in percent, rounded to one decimal; null when the previous period is zero.
     */
    public static function percentChange(int $current, int $previous): ?float
    {
        if ($previous <= 0) {
            return null;
        }

        return round((float) ($current - $previous) / (float) $previous * 100.0, 1);
    }

    /**
     * @param array{recordsTotal: int, recordsRejected: int, ...} $totals
     */
    private function rejectionRate(array $totals): ?float
    {
        return KpiDailyRepository::calculateRejectionRate($totals['recordsRejected'], $totals['recordsTotal']);
    }

    /**
     * Imported and rejected records per day and the rejection rate, per day, calendar week, calendar month or calendar
     * year of the period (`KpiPeriod::bucket()`, `CalendarBucket::fit()`). A week, month or year shows the average per
     * day of its days inside the period, rounded, and the rate of its summed rows; the rate is null without rows read.
     */
    public function getChart(KpiPeriod $period): KpiChartSeriesDto
    {
        [$from, $toExclusive] = $this->period($period);
        $bucket = $period->bucket()->fit($from, $toExclusive);
        $indexed = [];
        foreach ($this->kpiDailyRepository->getDailySeriesGlobal($from, $toExclusive) as $row) {
            $indexed[$row['date']->format('Y-m-d')] = $row;
        }

        $labels = $imported = $rejected = $rates = [];
        foreach ($bucket->groups($from, $toExclusive) as $group) {
            $totals = ['recordsTotal' => 0, 'recordsRejected' => 0];
            $days = 0;
            for ($day = $group['from']; $day < $group['toExclusive']; $day = $day->modify('+1 day')) {
                $row = $indexed[$day->format('Y-m-d')] ?? null;
                $totals['recordsTotal'] += $row['recordsTotal'] ?? 0;
                $totals['recordsRejected'] += $row['recordsRejected'] ?? 0;
                ++$days;
            }

            $labels[] = $bucket->label($group['start']);
            $imported[] = (int) round(($totals['recordsTotal'] - $totals['recordsRejected']) / $days);
            $rejected[] = (int) round($totals['recordsRejected'] / $days);
            $rates[] = $this->rejectionRate($totals);
        }

        return new KpiChartSeriesDto($labels, $imported, $rejected, $rates);
    }

    /**
     * All data starts with the first day of the global `kpi_daily` rows, or today without any.
     *
     * @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable} first day and the day after the last
     */
    private function period(KpiPeriod $period): array
    {
        $today = $this->clock->now()->setTimezone(new \DateTimeZone(self::TIMEZONE))->modify('today');
        $days = $period->days();
        $from = null === $days
            ? ($this->kpiDailyRepository->firstGlobalDate() ?? $today)
            : $today->modify(sprintf('-%d days', $days - 1));

        return [$from, $today->modify('+1 day')];
    }
}
