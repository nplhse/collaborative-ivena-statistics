<?php

declare(strict_types=1);

namespace App\Tests\Analytics\Unit\Domain;

use App\Analytics\Domain\AnalyticsCalendar;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

final class AnalyticsCalendarTest extends TestCase
{
    use ClockSensitiveTrait;

    public function testTimezoneIsEuropeBerlin(): void
    {
        $timezone = AnalyticsCalendar::timezone();

        self::assertSame('Europe/Berlin', $timezone->getName());
    }

    public function testDayBoundsUseEuropeBerlinMidnightToMidnight(): void
    {
        // The calendar date of the given value is used as it is; the instant is not converted to Berlin.
        $day = new \DateTimeImmutable('2026-03-29 15:45:00', new \DateTimeZone('UTC'));

        [$from, $to] = AnalyticsCalendar::dayBounds($day);

        self::assertSame('2026-03-29 00:00:00 Europe/Berlin', $from->format('Y-m-d H:i:s e'));
        self::assertSame('2026-03-30 00:00:00 Europe/Berlin', $to->format('Y-m-d H:i:s e'));
    }

    public function testStartOfDayKeepsTheCalendarDateOfALateBerlinTime(): void
    {
        $lateEvening = new \DateTimeImmutable('2026-05-15 23:59:00', new \DateTimeZone('Europe/Berlin'));

        $start = AnalyticsCalendar::startOfDay($lateEvening);

        self::assertSame('2026-05-15 00:00:00 Europe/Berlin', $start->format('Y-m-d H:i:s e'));
    }

    /**
     * @param \Closure(): \DateTimeImmutable $day
     */
    #[DataProvider('provideRelativeDays')]
    public function testRelativeDaysFollowTheBerlinCalendarOfTheMockedClock(string $now, \Closure $day, string $expected): void
    {
        self::mockTime(new \DateTimeImmutable($now, new \DateTimeZone('UTC')));

        $result = $day();

        self::assertSame($expected, $result->format('Y-m-d H:i:s e'));
    }

    /**
     * @return iterable<string, array{0: string, 1: \Closure(): \DateTimeImmutable, 2: string}>
     */
    public static function provideRelativeDays(): iterable
    {
        // 10:00 UTC on 15.05.2026 is 12:00 in Berlin (CEST, UTC+2).
        yield 'start of today' => ['2026-05-15 10:00:00', AnalyticsCalendar::startOfToday(...), '2026-05-15 00:00:00 Europe/Berlin'];
        yield 'yesterday' => ['2026-05-15 10:00:00', AnalyticsCalendar::yesterday(...), '2026-05-14 00:00:00 Europe/Berlin'];
        yield 'two days ago' => ['2026-05-15 10:00:00', static fn (): \DateTimeImmutable => AnalyticsCalendar::daysAgo(2), '2026-05-13 00:00:00 Europe/Berlin'];
        // 23:30 UTC on 28.03.2026 is already 00:30 on 29.03. in Berlin (CET, UTC+1).
        yield 'start of today after midnight in Berlin' => ['2026-03-28 23:30:00', AnalyticsCalendar::startOfToday(...), '2026-03-29 00:00:00 Europe/Berlin'];
        yield 'yesterday after midnight in Berlin' => ['2026-03-28 23:30:00', AnalyticsCalendar::yesterday(...), '2026-03-28 00:00:00 Europe/Berlin'];
        yield 'seven days ago after midnight in Berlin' => ['2026-03-28 23:30:00', static fn (): \DateTimeImmutable => AnalyticsCalendar::daysAgo(7), '2026-03-22 00:00:00 Europe/Berlin'];
    }
}
