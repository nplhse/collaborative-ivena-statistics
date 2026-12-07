<?php

declare(strict_types=1);

namespace App\Engagement\Application;

use App\Allocation\Domain\Enum\SubmissionRhythm;
use App\Engagement\Application\Dto\ReminderPeriod;
use Psr\Clock\ClockInterface;

/**
 * Which period a hospital's submission reminder asks for, and when it is due (#2101, ADR 051). A hospital without a
 * chosen rhythm is reminded monthly, as before.
 *
 * - monthly: due every month, asks for the previous month;
 * - quarterly: due in January, April, July and October, asks for the previous quarter;
 * - yearly: due in January, asks for the previous year.
 *
 * The reporting period, whose figures the reminder shows, is the period before the upload period.
 */
final readonly class ReminderPeriodResolver
{
    private const string TIMEZONE = 'Europe/Berlin';

    public function __construct(
        private ClockInterface $clock,
    ) {
    }

    public static function effectiveRhythm(?SubmissionRhythm $rhythm): SubmissionRhythm
    {
        return $rhythm ?? SubmissionRhythm::Monthly;
    }

    /**
     * Whether the reminder of this rhythm is due in the month of the reference date; the day (first working day)
     * is decided by MonthlyReminderDispatchGuard.
     */
    public function isDueInMonth(?SubmissionRhythm $rhythm, ?\DateTimeImmutable $referenceDate = null): bool
    {
        $month = (int) $this->reference($referenceDate)->format('n');

        return match (self::effectiveRhythm($rhythm)) {
            SubmissionRhythm::Monthly => true,
            SubmissionRhythm::Quarterly => 1 === $month % 3,
            SubmissionRhythm::Yearly => 1 === $month,
        };
    }

    public function forRhythm(?SubmissionRhythm $rhythm, ?\DateTimeImmutable $referenceDate = null): ReminderPeriod
    {
        $rhythm = self::effectiveRhythm($rhythm);
        $currentStart = $this->currentPeriodStart($rhythm, $this->reference($referenceDate));
        $step = $this->step($rhythm);
        $uploadStart = $currentStart->modify('-'.$step);
        $reportingStart = $uploadStart->modify('-'.$step);

        return new ReminderPeriod(
            $rhythm,
            $uploadStart,
            $currentStart,
            $reportingStart,
            $uploadStart,
            $this->key($rhythm, $uploadStart),
            $this->key($rhythm, $reportingStart),
        );
    }

    /**
     * Reporting period of a stored dispatch period (the upload period it asked for), in the same format; null for a
     * malformed period.
     */
    public function reportingKeyOfUploadKey(string $uploadKey): ?string
    {
        $tz = new \DateTimeZone(self::TIMEZONE);
        if (1 === preg_match('/^(\d{4})-Q([1-4])$/', $uploadKey, $quarter)) {
            $start = new \DateTimeImmutable(\sprintf('%s-%02d-01 00:00:00', $quarter[1], 3 * ((int) $quarter[2] - 1) + 1), $tz);

            return $this->key(SubmissionRhythm::Quarterly, $start->modify('-3 months'));
        }

        if (1 === preg_match('/^\d{4}$/', $uploadKey)) {
            return (string) ((int) $uploadKey - 1);
        }

        $month = \DateTimeImmutable::createFromFormat('!Y-m', $uploadKey, $tz);
        if (false === $month || $month->format('Y-m') !== $uploadKey) {
            return null;
        }

        return $month->modify('-1 month')->format('Y-m');
    }

    private function reference(?\DateTimeImmutable $referenceDate): \DateTimeImmutable
    {
        return ($referenceDate ?? $this->clock->now())->setTimezone(new \DateTimeZone(self::TIMEZONE));
    }

    private function currentPeriodStart(SubmissionRhythm $rhythm, \DateTimeImmutable $reference): \DateTimeImmutable
    {
        $year = (int) $reference->format('Y');
        $month = (int) $reference->format('n');
        $startMonth = match ($rhythm) {
            SubmissionRhythm::Monthly => $month,
            SubmissionRhythm::Quarterly => 3 * intdiv($month - 1, 3) + 1,
            SubmissionRhythm::Yearly => 1,
        };

        return $reference->setDate($year, $startMonth, 1)->setTime(0, 0);
    }

    private function step(SubmissionRhythm $rhythm): string
    {
        return match ($rhythm) {
            SubmissionRhythm::Monthly => '1 month',
            SubmissionRhythm::Quarterly => '3 months',
            SubmissionRhythm::Yearly => '1 year',
        };
    }

    private function key(SubmissionRhythm $rhythm, \DateTimeImmutable $start): string
    {
        return match ($rhythm) {
            SubmissionRhythm::Monthly => $start->format('Y-m'),
            SubmissionRhythm::Quarterly => \sprintf('%s-Q%d', $start->format('Y'), intdiv((int) $start->format('n') - 1, 3) + 1),
            SubmissionRhythm::Yearly => $start->format('Y'),
        };
    }
}
