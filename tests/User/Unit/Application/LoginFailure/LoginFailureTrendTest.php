<?php

declare(strict_types=1);

namespace App\Tests\User\Unit\Application\LoginFailure;

use App\Shared\Application\DateTime\CalendarBucket;
use App\User\Application\LoginFailure\LoginFailureTrend;
use App\User\Domain\Entity\LoginFailureDaily;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(LoginFailureTrend::class)]
final class LoginFailureTrendTest extends TestCase
{
    public function testShowsTheThirtyFinishedDaysOldestFirst(): void
    {
        $trend = LoginFailureTrend::build([], 0, new \DateTimeImmutable('2026-10-29'), new \DateTimeImmutable('2026-11-28'));

        self::assertCount(30, $trend->days);
        self::assertSame('2026-10-29', $trend->days[0]['date']->format('Y-m-d'));
        self::assertSame('2026-11-27', $trend->days[29]['date']->format('Y-m-d'));
    }

    public function testADayWithoutARowIsNotCounted(): void
    {
        $trend = LoginFailureTrend::build([$this->day('2026-11-27', failures: 5, refused: 2)], 0, new \DateTimeImmutable('2026-10-29'), new \DateTimeImmutable('2026-11-28'));

        self::assertNull($trend->days[28]['attempts']);
        self::assertSame(7, $trend->days[29]['attempts']);
    }

    public function testSumsAttemptsAndFlaggedDays(): void
    {
        // 26 Nov: 3 + 1 attempts, flagged; 27 Nov: 5 attempts. 28 Oct is older than 30 days.
        $daily = [
            $this->day('2026-11-27', failures: 5),
            $this->day('2026-11-26', failures: 3, refused: 1, maxIpsPerIdentifier: 10),
            $this->day('2026-10-28', failures: 100, maxIpsPerIdentifier: 10),
        ];

        $trend = LoginFailureTrend::build($daily, 2, new \DateTimeImmutable('2026-10-29'), new \DateTimeImmutable('2026-11-28'));

        self::assertSame([9, 1, 2, 5], [$trend->attempts, $trend->flaggedDays, $trend->lockedAccounts, $trend->peak()]);
    }

    public function testThePeakIsAtLeastOne(): void
    {
        $trend = LoginFailureTrend::build([], 0, new \DateTimeImmutable('2026-10-29'), new \DateTimeImmutable('2026-11-28'));

        self::assertSame(1, $trend->peak());
    }

    public function testAPeriodEndingWithYesterdayHasOneDayPerFinishedDay(): void
    {
        // 90 finished days: 30 Aug to 27 Nov.
        $trend = LoginFailureTrend::build([$this->day('2026-08-30', failures: 4)], 0, new \DateTimeImmutable('2026-08-30'), new \DateTimeImmutable('2026-11-28'));

        self::assertCount(90, $trend->days);
        self::assertSame(['2026-08-30', '2026-11-27'], [$trend->days[0]['date']->format('Y-m-d'), $trend->days[89]['date']->format('Y-m-d')]);
        self::assertSame(4, $trend->attempts);
    }

    public function testAWeekBarSumsItsCountedDaysAndIsFlaggedWhenOneDayIs(): void
    {
        // Thursday 5 to Friday 27 November: 5.–8., 9.–15., 16.–22., 23.–27.
        $daily = [
            $this->day('2026-11-10', failures: 3),
            $this->day('2026-11-12', failures: 2, refused: 1, maxIpsPerIdentifier: 10),
            $this->day('2026-11-26', failures: 4),
        ];

        $trend = LoginFailureTrend::build($daily, 0, new \DateTimeImmutable('2026-11-05'), new \DateTimeImmutable('2026-11-28'), CalendarBucket::Week);

        self::assertSame(
            [['2026-11-05', '2026-11-08', null, false], ['2026-11-09', '2026-11-15', 6, true], ['2026-11-16', '2026-11-22', null, false], ['2026-11-23', '2026-11-27', 4, false]],
            array_map(static fn (array $bar): array => [$bar['date']->format('Y-m-d'), $bar['until']->format('Y-m-d'), $bar['attempts'], $bar['flagged']], $trend->days),
        );
        self::assertSame([10, 1, 6], [$trend->attempts, $trend->flaggedDays, $trend->peak()]);
    }

    public function testWithoutAnyDayThereAreNoBarsAndThePeakIsOne(): void
    {
        // All data without a daily row starts today, so no finished day is shown.
        $trend = LoginFailureTrend::build([], 0, new \DateTimeImmutable('2026-11-28'), new \DateTimeImmutable('2026-11-28'));

        self::assertSame([[], 1], [$trend->days, $trend->peak()]);
    }

    private function day(string $date, int $failures, int $refused = 0, int $maxIpsPerIdentifier = 1): LoginFailureDaily
    {
        return new LoginFailureDaily(new \DateTimeImmutable($date), $failures, $refused, 0, 0, 1, 1, $maxIpsPerIdentifier, 1);
    }
}
