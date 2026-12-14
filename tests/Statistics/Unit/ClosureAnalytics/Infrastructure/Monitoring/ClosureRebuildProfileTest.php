<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\ClosureAnalytics\Infrastructure\Monitoring;

use App\Statistics\ClosureAnalytics\Infrastructure\Monitoring\ClosureRebuildProfile;
use App\Tests\Support\DateTime\ClockDurationClock;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class ClosureRebuildProfileTest extends TestCase
{
    public function testStepsAddUpAndAreSortedBySeconds(): void
    {
        $profile = new ClosureRebuildProfile(new ClockDurationClock(new MockClock()));

        self::assertSame(42, $profile->time('plan', static fn (): int => 42));
        $profile->record('insert', 2.0, 1);
        $profile->record('insert', 1.0, 1);
        $profile->countQueries('hourly_counts', 4);

        $steps = $profile->steps();
        self::assertSame(['insert', 'plan', 'hourly_counts'], array_keys($steps));
        self::assertEqualsWithDelta(3.0, $steps['insert']['seconds'], 0.0001);
        self::assertSame(2, $steps['insert']['queries']);
        self::assertSame(6, $profile->queries());

        $profile->reset();
        self::assertSame([], $profile->steps());
        self::assertSame(0, $profile->queries());
    }

    /** A step is timed with the duration clock (#1755): 1.25 s of mocked time inside the work. */
    public function testAStepTakesTheTimeOfItsWork(): void
    {
        $clock = new MockClock('2026-12-08 10:00:00.000000', 'UTC');
        $profile = new ClosureRebuildProfile(new ClockDurationClock($clock));

        $profile->time('anchors', static fn () => $clock->sleep(1.25), 2);

        self::assertSame(['anchors' => ['seconds' => 1.25, 'queries' => 2]], $profile->steps());
    }

    public function testFailingStepIsStillTimed(): void
    {
        $profile = new ClosureRebuildProfile(new ClockDurationClock(new MockClock()));

        try {
            $profile->time('publish', static function (): never {
                throw new \RuntimeException('failed');
            }, 3);
        } catch (\RuntimeException) {
        }

        self::assertSame(3, $profile->steps()['publish']['queries']);
    }
}
