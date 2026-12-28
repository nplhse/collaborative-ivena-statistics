<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Application\Mapping;

use App\Allocation\Domain\Service\ClosureIntervalDuration;
use App\Import\Application\Exception\ImportException;
use App\Import\Application\Mapping\ClosureIntervalClock;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ClosureIntervalClockTest extends TestCase
{
    /**
     * @param int $declared IVENA duration
     * @param int $elapsed  derived from start and end
     */
    #[DataProvider('elapsedDurationProvider')]
    public function testAcceptsTheElapsedDuration(string $startsOn, string $startsAt, string $endsOn, string $endsAt, int $declared, int $elapsed): void
    {
        $clock = new ClosureIntervalClock();

        $times = $clock->resolve($startsOn, $startsAt, $endsOn, $endsAt, $declared, $startsOn.' '.$startsAt, $startsOn.' '.$startsAt);

        self::assertSame($elapsed, ClosureIntervalDuration::minutesBetween($times['startsAt'], $times['endsAt']));
    }

    /**
     * @return iterable<string, array{string, string, string, string, int, int}>
     */
    public static function elapsedDurationProvider(): iterable
    {
        // 09:50 CET to 08:00 CEST: 21 h 10 min elapsed.
        yield 'spring, across the DST switch' => ['28.03.2026', '09:50:00', '29.03.2026', '08:00:00', 1270, 1270];
        // 12:00 CEST to 12:00 CET: 25 h elapsed.
        yield 'autumn, across the DST switch' => ['24.10.2026', '12:00:00', '25.10.2026', '12:00:00', 1500, 1500];
    }

    /**
     * IVENA reports some closures across a DST switch with the difference of the clock
     * times. The stored duration stays the elapsed time.
     *
     * @param int $declared IVENA duration
     * @param int $elapsed  derived from start and end
     */
    #[DataProvider('provideWallClockDurationsAcrossDst')]
    public function testAcceptsWallClockDurationAcrossDst(
        string $startsOn,
        string $startsAt,
        string $endsOn,
        string $endsAt,
        int $declared,
        int $elapsed,
    ): void {
        $clock = new ClosureIntervalClock();

        $times = $clock->resolve($startsOn, $startsAt, $endsOn, $endsAt, $declared, $startsOn.' '.$startsAt, $startsOn.' '.$startsAt);

        self::assertSame($elapsed, ClosureIntervalDuration::minutesBetween($times['startsAt'], $times['endsAt']));
    }

    /**
     * @return iterable<string, array{string, string, string, string, int, int}>
     */
    public static function provideWallClockDurationsAcrossDst(): iterable
    {
        // 07:30 CET to 08:30 CEST: 25 h on the clock, 24 h elapsed.
        yield 'spring, overnight 24 h closure' => ['28.03.2026', '07:30:00', '29.03.2026', '08:30:00', 1500, 1440];
        // 09:50 CET to 08:00 CEST: 22 h 10 min on the clock, 21 h 10 min elapsed.
        yield 'spring, overnight to a fixed end' => ['28.03.2026', '09:50:00', '29.03.2026', '08:00:00', 1330, 1270];
        // 01:30 CET to 03:30 CEST: 2 h on the clock, 1 h elapsed.
        yield 'spring, inside the night' => ['29.03.2026', '01:30:00', '29.03.2026', '03:30:00', 120, 60];
        // 12:00 CEST to 12:00 CET: 24 h on the clock, 25 h elapsed.
        yield 'autumn, overnight' => ['24.10.2026', '12:00:00', '25.10.2026', '12:00:00', 1440, 1500];
    }

    public function testRejectsDurationThatMatchesNeitherElapsedNorClockTime(): void
    {
        $clock = new ClosureIntervalClock();

        $this->expectException(ImportException::class);
        $this->expectExceptionMessageIsOrContains('Closure duration 1400 does not match elapsed minutes 1440 or clock difference 1500');

        $clock->resolve('28.03.2026', '07:30:00', '29.03.2026', '08:30:00', 1400, '28.03.2026 07:30:00', '28.03.2026 07:30:00');
    }

    public function testRejectsEndThatIsNotAfterStart(): void
    {
        $clock = new ClosureIntervalClock();

        $this->expectException(ImportException::class);

        $clock->resolve('01.01.2026', '10:00:00', '01.01.2026', '09:00:00', 60, '01.01.2026 10:00:00', '01.01.2026 10:00:00');
    }

    public function testRejectsUnparseableTimestamp(): void
    {
        $clock = new ClosureIntervalClock();

        $this->expectException(ImportException::class);

        $clock->resolve('32.01.2026', '10:00:00', '01.01.2026', '11:00:00', 60, '01.01.2026 10:00:00', '01.01.2026 10:00:00');
    }
}
