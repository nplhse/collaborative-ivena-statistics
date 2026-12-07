<?php

declare(strict_types=1);

namespace App\Tests\Engagement\Unit\Application;

use App\Allocation\Domain\Enum\SubmissionRhythm;
use App\Engagement\Application\ReminderPeriodResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * #2101, ADR 051: the reminder asks for the period that ended last (upload period) and shows the one before it
 * (reporting period). Without a chosen rhythm it stays monthly.
 */
final class ReminderPeriodResolverTest extends TestCase
{
    /**
     * @return iterable<string, array{SubmissionRhythm|null, string, string, string, string, string, string, string}>
     */
    public static function periods(): iterable
    {
        // rhythm, reference date, upload start, upload end (exclusive), reporting start, upload key, reporting key, unit
        yield 'not chosen, 2 November 2026' => [null, '2026-11-02 08:00', '2026-10-01', '2026-11-01', '2026-09-01', '2026-10', '2026-09', 'month'];
        yield 'monthly, 4 January 2027 (turn of the year)' => [SubmissionRhythm::Monthly, '2027-01-04 08:00', '2026-12-01', '2027-01-01', '2026-11-01', '2026-12', '2026-11', 'month'];
        yield 'quarterly, 1 April 2026' => [SubmissionRhythm::Quarterly, '2026-04-01 08:00', '2026-01-01', '2026-04-01', '2025-10-01', '2026-Q1', '2025-Q4', 'quarter'];
        yield 'quarterly, 1 July 2026' => [SubmissionRhythm::Quarterly, '2026-07-01 08:00', '2026-04-01', '2026-07-01', '2026-01-01', '2026-Q2', '2026-Q1', 'quarter'];
        yield 'quarterly, 4 January 2027' => [SubmissionRhythm::Quarterly, '2027-01-04 08:00', '2026-10-01', '2027-01-01', '2026-07-01', '2026-Q4', '2026-Q3', 'quarter'];
        yield 'quarterly, mid-quarter (admin send, 18 November 2026)' => [SubmissionRhythm::Quarterly, '2026-11-18 15:00', '2026-07-01', '2026-10-01', '2026-04-01', '2026-Q3', '2026-Q2', 'quarter'];
        yield 'yearly, 4 January 2027' => [SubmissionRhythm::Yearly, '2027-01-04 08:00', '2026-01-01', '2027-01-01', '2025-01-01', '2026', '2025', 'year'];
        yield 'yearly, mid-year (admin send, 18 November 2026)' => [SubmissionRhythm::Yearly, '2026-11-18 15:00', '2025-01-01', '2026-01-01', '2024-01-01', '2025', '2024', 'year'];
    }

    #[DataProvider('periods')]
    public function testThePeriodsFollowTheRhythm(?SubmissionRhythm $rhythm, string $reference, string $uploadStart, string $uploadEnd, string $reportingStart, string $uploadKey, string $reportingKey, string $unit): void
    {
        $period = new ReminderPeriodResolver(new MockClock())->forRhythm($rhythm, $this->berlin($reference));

        self::assertSame(
            [$uploadStart, $uploadEnd, $reportingStart, $uploadStart, $uploadKey, $reportingKey, $unit],
            [
                $period->uploadStart->format('Y-m-d'),
                $period->uploadEnd->format('Y-m-d'),
                $period->reportingStart->format('Y-m-d'),
                $period->reportingEnd->format('Y-m-d'),
                $period->uploadKey,
                $period->reportingKey,
                $period->unit(),
            ],
        );
    }

    /**
     * @return iterable<string, array{SubmissionRhythm|null, list<int>}>
     */
    public static function dueMonths(): iterable
    {
        yield 'not chosen' => [null, range(1, 12)];
        yield 'monthly' => [SubmissionRhythm::Monthly, range(1, 12)];
        yield 'quarterly' => [SubmissionRhythm::Quarterly, [1, 4, 7, 10]];
        yield 'yearly' => [SubmissionRhythm::Yearly, [1]];
    }

    /**
     * @param list<int> $expected
     */
    #[DataProvider('dueMonths')]
    public function testTheReminderIsDueInTheMonthsAfterThePeriodEnds(?SubmissionRhythm $rhythm, array $expected): void
    {
        $resolver = new ReminderPeriodResolver(new MockClock());

        $due = array_values(array_filter(range(1, 12), fn (int $month): bool => $resolver->isDueInMonth($rhythm, $this->berlin(\sprintf('2027-%02d-01 08:00', $month)))));

        self::assertSame($expected, $due);
    }

    public function testTheReportingKeyOfAStoredDispatchIsThePeriodBefore(): void
    {
        $resolver = new ReminderPeriodResolver(new MockClock());

        self::assertSame(
            ['2026-08', '2025-12', '2026-Q2', '2025-Q4', '2025', null, null, null],
            [
                $resolver->reportingKeyOfUploadKey('2026-09'),
                $resolver->reportingKeyOfUploadKey('2026-01'),
                $resolver->reportingKeyOfUploadKey('2026-Q3'),
                $resolver->reportingKeyOfUploadKey('2026-Q1'),
                $resolver->reportingKeyOfUploadKey('2026'),
                $resolver->reportingKeyOfUploadKey('2026-13'),
                $resolver->reportingKeyOfUploadKey('2026-Q5'),
                $resolver->reportingKeyOfUploadKey('September'),
            ],
        );
    }

    public function testWithoutAReferenceDateTheClockDecides(): void
    {
        $period = new ReminderPeriodResolver(new MockClock('2026-10-01 06:30:00', new \DateTimeZone('UTC')))->forRhythm(SubmissionRhythm::Quarterly);

        // 06:30 UTC is 08:30 in Berlin on 1 October: the third quarter has ended.
        self::assertSame('2026-Q3', $period->uploadKey);
    }

    private function berlin(string $dateTime): \DateTimeImmutable
    {
        return new \DateTimeImmutable($dateTime, new \DateTimeZone('Europe/Berlin'));
    }
}
