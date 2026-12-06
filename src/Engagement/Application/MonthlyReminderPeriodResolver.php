<?php

declare(strict_types=1);

namespace App\Engagement\Application;

use Psr\Clock\ClockInterface;

final readonly class MonthlyReminderPeriodResolver
{
    private const string TIMEZONE = 'Europe/Berlin';

    public function __construct(
        private ClockInterface $clock,
    ) {
    }

    /**
     * reporting* = last complete reporting month used for insights and KPIs.
     * upload* = month users are asked to upload (one month ahead of reporting).
     * chart* = the twelve months ending with the upload month (chart, submission status, longest gap).
     *
     * @return array{
     *     referenceDate: \DateTimeImmutable,
     *     reportingYear: int,
     *     reportingMonth: int,
     *     reportingMonthStart: \DateTimeImmutable,
     *     reportingMonthEnd: \DateTimeImmutable,
     *     uploadYear: int,
     *     uploadMonth: int,
     *     chartStart: \DateTimeImmutable,
     *     chartMonthKeys: list<string>,
     *     chartLabels: list<string>,
     * }
     */
    public function resolve(?\DateTimeImmutable $referenceDate = null): array
    {
        $tz = new \DateTimeZone(self::TIMEZONE);
        $reference = ($referenceDate ?? $this->clock->now())->setTimezone($tz);

        $currentMonthStart = $reference->modify('first day of this month 00:00:00');
        $uploadMonthStart = $currentMonthStart->modify('-1 month');
        $reportingMonthStart = $uploadMonthStart->modify('-1 month');
        $reportingYear = (int) $reportingMonthStart->format('Y');
        $reportingMonth = (int) $reportingMonthStart->format('n');
        $reportingMonthEnd = $reportingMonthStart->modify('+1 month');

        // Twelve months ending with the upload month; the current month cannot have a submission yet (#1936).
        $chartStart = $uploadMonthStart->modify('-11 months');
        $chartMonthKeys = [];
        $chartLabels = [];
        $cursor = $chartStart;
        while ($cursor <= $uploadMonthStart) {
            $chartMonthKeys[] = $cursor->format('Y-m');
            $chartLabels[] = $cursor->format('M');
            $cursor = $cursor->modify('+1 month');
        }

        return [
            'referenceDate' => $reference,
            'reportingYear' => $reportingYear,
            'reportingMonth' => $reportingMonth,
            'reportingMonthStart' => $reportingMonthStart,
            'reportingMonthEnd' => $reportingMonthEnd,
            'uploadYear' => (int) $uploadMonthStart->format('Y'),
            'uploadMonth' => (int) $uploadMonthStart->format('n'),
            'chartStart' => $chartStart,
            'chartMonthKeys' => $chartMonthKeys,
            'chartLabels' => $chartLabels,
        ];
    }

    /**
     * Reporting month (`Y-m`) of a dispatch, whose period is the upload month (`Y-m`) it asked for; null for a
     * malformed period.
     */
    public function reportingPeriodOfUploadPeriod(string $uploadPeriod): ?string
    {
        $uploadMonthStart = \DateTimeImmutable::createFromFormat('!Y-m', $uploadPeriod, new \DateTimeZone(self::TIMEZONE));
        if (false === $uploadMonthStart || $uploadMonthStart->format('Y-m') !== $uploadPeriod) {
            return null;
        }

        return $uploadMonthStart->modify('-1 month')->format('Y-m');
    }
}
