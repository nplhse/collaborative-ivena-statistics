<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\Application\DateTime;

use App\Shared\Application\DateTime\CalendarBucket;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(CalendarBucket::class)]
final class CalendarBucketTest extends TestCase
{
    public function testDaysAreTheirOwnGroup(): void
    {
        $groups = CalendarBucket::Day->groups($this->day('2026-11-17'), $this->day('2026-11-20'));

        self::assertSame(['17.11.', '18.11.', '19.11.'], $this->labels(CalendarBucket::Day, $groups));
        self::assertSame(['2026-11-17', '2026-11-18'], [$groups[0]['from']->format('Y-m-d'), $groups[0]['toExclusive']->format('Y-m-d')]);
    }

    public function testWeeksRunFromMondayToSundayAndArePartialAtTheEdges(): void
    {
        // Thursday 5 November to Thursday 19 November 2026.
        $groups = CalendarBucket::Week->groups($this->day('2026-11-05'), $this->day('2026-11-20'));

        self::assertSame(['02.11.', '09.11.', '16.11.'], $this->labels(CalendarBucket::Week, $groups), 'Mondays');
        self::assertSame(
            [['2026-11-05', '2026-11-09'], ['2026-11-09', '2026-11-16'], ['2026-11-16', '2026-11-20']],
            array_map(static fn (array $group): array => [$group['from']->format('Y-m-d'), $group['toExclusive']->format('Y-m-d')], $groups),
        );
    }

    public function testMonthsAreCalendarMonthsAcrossTheTurnOfTheYear(): void
    {
        $groups = CalendarBucket::Month->groups($this->day('2025-12-31'), $this->day('2026-03-02'));

        self::assertSame(['12/2025', '01/2026', '02/2026', '03/2026'], $this->labels(CalendarBucket::Month, $groups));
        self::assertSame(['2025-12-31', '2026-01-01'], [$groups[0]['from']->format('Y-m-d'), $groups[0]['toExclusive']->format('Y-m-d')]);
        self::assertSame(['2026-02-01', '2026-03-01'], [$groups[2]['from']->format('Y-m-d'), $groups[2]['toExclusive']->format('Y-m-d')], '28 days');
        self::assertSame(['2026-03-01', '2026-03-02'], [$groups[3]['from']->format('Y-m-d'), $groups[3]['toExclusive']->format('Y-m-d')]);
    }

    public function testYearsAreCalendarYears(): void
    {
        $groups = CalendarBucket::Year->groups($this->day('2021-03-03'), $this->day('2026-11-20'));

        self::assertSame(['2021', '2022', '2023', '2024', '2025', '2026'], $this->labels(CalendarBucket::Year, $groups));
        self::assertSame(['2021-03-03', '2022-01-01'], [$groups[0]['from']->format('Y-m-d'), $groups[0]['toExclusive']->format('Y-m-d')]);
        self::assertSame(['2026-01-01', '2026-11-20'], [$groups[5]['from']->format('Y-m-d'), $groups[5]['toExclusive']->format('Y-m-d')]);
    }

    public function testMonthsBecomeYearsBeyond36CalendarMonths(): void
    {
        // December 2023 to November 2026: 36 months; November 2023 adds the 37th.
        self::assertSame(CalendarBucket::Month, CalendarBucket::Month->fit($this->day('2023-12-31'), $this->day('2026-11-20')));
        self::assertSame(CalendarBucket::Year, CalendarBucket::Month->fit($this->day('2023-11-30'), $this->day('2026-11-20')));
        self::assertSame(CalendarBucket::Week, CalendarBucket::Week->fit($this->day('2020-01-01'), $this->day('2026-11-20')), 'only months are widened');
    }

    public function testAnEmptyPeriodHasNoGroup(): void
    {
        self::assertSame([], CalendarBucket::Month->groups($this->day('2026-11-19'), $this->day('2026-11-19')));
    }

    private function day(string $date): \DateTimeImmutable
    {
        return new \DateTimeImmutable($date, new \DateTimeZone('Europe/Berlin'));
    }

    /**
     * @param list<array{start: \DateTimeImmutable, from: \DateTimeImmutable, toExclusive: \DateTimeImmutable}> $groups
     *
     * @return list<string>
     */
    private function labels(CalendarBucket $bucket, array $groups): array
    {
        return array_map(static fn (array $group): string => $bucket->label($group['start']), $groups);
    }
}
