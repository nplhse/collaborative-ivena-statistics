<?php

declare(strict_types=1);

namespace App\Tests\Shared\Integration\DateTime;

use App\Shared\Application\DateTime\DurationClockInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * In the test environment mockTime() decides durations as well (#1755, ADR 021 "Durations"): without sleep() every
 * duration is 0, with sleep() it is exact.
 */
final class DurationClockMockTimeTest extends KernelTestCase
{
    use ClockSensitiveTrait;

    public function testMockTimeDecidesTheDurations(): void
    {
        self::bootKernel();
        self::mockTime('2026-12-07 10:00:00');
        $durations = self::getContainer()->get(DurationClockInterface::class);
        $started = $durations->start();
        $nothingPassed = $durations->elapsedMilliseconds($started);

        Clock::get()->sleep(2);

        self::assertSame([0, 2000], [$nothingPassed, $durations->elapsedMilliseconds($started)]);
    }
}
