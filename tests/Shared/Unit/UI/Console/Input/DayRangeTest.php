<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\UI\Console\Input;

use App\Shared\UI\Console\Input\DayRange;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Yesterday is 2026-11-18 in Europe/Berlin throughout, so every expected range can be counted on a calendar.
 */
final class DayRangeTest extends TestCase
{
    /**
     * @return iterable<string, array{?string, ?string, ?int, int, string, int}>
     */
    public static function ranges(): iterable
    {
        yield 'default: one day, yesterday' => [null, null, null, 1, '2026-11-18', 1];
        yield 'default of 30 days ending yesterday' => [null, null, null, 30, '2026-10-20 … 2026-11-18', 30];
        yield '--days overrides the default' => [null, null, 2, 30, '2026-11-17 … 2026-11-18', 2];
        yield 'one explicit day' => ['2026-05-10', '2026-05-10', null, 30, '2026-05-10', 1];
        yield 'both ends are included' => ['2026-05-30', '2026-06-02', null, 30, '2026-05-30 … 2026-06-02', 4];
        yield '--from alone runs through yesterday' => ['2026-11-16', null, null, 30, '2026-11-16 … 2026-11-18', 3];
        yield 'a leap day' => ['2024-02-28', '2024-03-01', null, 1, '2024-02-28 … 2024-03-01', 3];
        yield 'the longest allowed range' => ['2025-11-18', '2026-11-18', null, 1, '2025-11-18 … 2026-11-18', 366];
    }

    #[DataProvider('ranges')]
    public function testSelectsTheExpectedDays(?string $from, ?string $to, ?int $days, int $defaultDays, string $label, int $count): void
    {
        $range = DayRange::fromOptions($from, $to, $days, $defaultDays, $this->yesterday());

        self::assertSame($label, $range->label());
        self::assertSame($count, $range->count());
    }

    public function testDaysStartAtMidnightInTheTimezoneOfYesterday(): void
    {
        $range = DayRange::fromOptions('2026-10-24', '2026-10-26', null, 1, $this->yesterday());

        self::assertSame(
            ['2026-10-24T00:00:00+02:00', '2026-10-25T00:00:00+02:00', '2026-10-26T00:00:00+01:00'],
            array_map(static fn (\DateTimeImmutable $day): string => $day->format(\DATE_ATOM), $range->days),
        );
    }

    /**
     * @return iterable<string, array{?string, ?string, ?int, string}>
     */
    public static function invalidOptions(): iterable
    {
        yield '--to without --from' => [null, '2026-05-10', null, 'The --to option needs --from.'];
        yield '--days with --from' => ['2026-05-10', null, 2, 'The --days option cannot be combined with --from.'];
        yield 'zero days' => [null, null, 0, 'The --days option must be between 1 and 366.'];
        yield 'more than a year of days' => [null, null, 367, 'The --days option must be between 1 and 366.'];
        yield 'unreadable start' => ['10.05.2026', null, null, 'Invalid --from "10.05.2026". Expected format YYYY-MM-DD.'];
        yield 'impossible end' => ['2026-02-01', '2026-02-30', null, 'Invalid --to "2026-02-30". Expected format YYYY-MM-DD.'];
        yield 'start after end' => ['2026-05-11', '2026-05-10', null, '--from (2026-05-11) must not be after 2026-05-10.'];
        yield 'start after yesterday' => ['2026-11-19', null, null, '--from (2026-11-19) must not be after 2026-11-18.'];
        yield 'more than a year' => ['2025-11-17', '2026-11-18', null, 'The range covers 367 days; at most 366 days are allowed.'];
    }

    #[DataProvider('invalidOptions')]
    public function testRejectsInvalidOptions(?string $from, ?string $to, ?int $days, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains($message);

        DayRange::fromOptions($from, $to, $days, 30, $this->yesterday());
    }

    private function yesterday(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-11-18 10:00:00', new \DateTimeZone('Europe/Berlin'));
    }
}
