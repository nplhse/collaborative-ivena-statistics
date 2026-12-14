<?php

declare(strict_types=1);

namespace App\Tests\Storage\Unit\Application\Notification;

use App\Storage\Application\Notification\CapacityAlertDirection;
use App\Storage\Application\Notification\CapacityLevelChange;
use App\Storage\Domain\Enum\CapacityLevel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CapacityLevelChangeTest extends TestCase
{
    /**
     * Every pair of two different known levels, ordered normal < notice < warning < critical < exceeded.
     *
     * @return iterable<string, array{CapacityLevel, CapacityLevel, CapacityAlertDirection}>
     */
    public static function changes(): iterable
    {
        yield 'normal to notice' => [CapacityLevel::Normal, CapacityLevel::Notice, CapacityAlertDirection::Escalated];
        yield 'normal to warning' => [CapacityLevel::Normal, CapacityLevel::Warning, CapacityAlertDirection::Escalated];
        yield 'normal to critical' => [CapacityLevel::Normal, CapacityLevel::Critical, CapacityAlertDirection::Escalated];
        yield 'normal to exceeded' => [CapacityLevel::Normal, CapacityLevel::Exceeded, CapacityAlertDirection::Escalated];
        yield 'notice to normal' => [CapacityLevel::Notice, CapacityLevel::Normal, CapacityAlertDirection::Resolved];
        yield 'notice to warning' => [CapacityLevel::Notice, CapacityLevel::Warning, CapacityAlertDirection::Escalated];
        yield 'notice to critical' => [CapacityLevel::Notice, CapacityLevel::Critical, CapacityAlertDirection::Escalated];
        yield 'notice to exceeded' => [CapacityLevel::Notice, CapacityLevel::Exceeded, CapacityAlertDirection::Escalated];
        yield 'warning to normal' => [CapacityLevel::Warning, CapacityLevel::Normal, CapacityAlertDirection::Resolved];
        yield 'warning to notice' => [CapacityLevel::Warning, CapacityLevel::Notice, CapacityAlertDirection::DeEscalated];
        yield 'warning to critical' => [CapacityLevel::Warning, CapacityLevel::Critical, CapacityAlertDirection::Escalated];
        yield 'warning to exceeded' => [CapacityLevel::Warning, CapacityLevel::Exceeded, CapacityAlertDirection::Escalated];
        yield 'critical to normal' => [CapacityLevel::Critical, CapacityLevel::Normal, CapacityAlertDirection::Resolved];
        yield 'critical to notice' => [CapacityLevel::Critical, CapacityLevel::Notice, CapacityAlertDirection::DeEscalated];
        yield 'critical to warning' => [CapacityLevel::Critical, CapacityLevel::Warning, CapacityAlertDirection::DeEscalated];
        yield 'critical to exceeded' => [CapacityLevel::Critical, CapacityLevel::Exceeded, CapacityAlertDirection::Escalated];
        yield 'exceeded to normal' => [CapacityLevel::Exceeded, CapacityLevel::Normal, CapacityAlertDirection::Resolved];
        yield 'exceeded to notice' => [CapacityLevel::Exceeded, CapacityLevel::Notice, CapacityAlertDirection::DeEscalated];
        yield 'exceeded to warning' => [CapacityLevel::Exceeded, CapacityLevel::Warning, CapacityAlertDirection::DeEscalated];
        yield 'exceeded to critical' => [CapacityLevel::Exceeded, CapacityLevel::Critical, CapacityAlertDirection::DeEscalated];
    }

    #[DataProvider('changes')]
    public function testALevelChangeAlertsInItsDirection(CapacityLevel $from, CapacityLevel $to, CapacityAlertDirection $direction): void
    {
        $change = CapacityLevelChange::between($from, $to);

        self::assertNotNull($change);
        self::assertSame($from, $change->from);
        self::assertSame($to, $change->to);
        self::assertSame($direction, $change->direction());
    }

    /**
     * @return iterable<string, array{CapacityLevel}>
     */
    public static function knownLevels(): iterable
    {
        yield 'normal' => [CapacityLevel::Normal];
        yield 'notice' => [CapacityLevel::Notice];
        yield 'warning' => [CapacityLevel::Warning];
        yield 'critical' => [CapacityLevel::Critical];
        yield 'exceeded' => [CapacityLevel::Exceeded];
    }

    #[DataProvider('knownLevels')]
    public function testAnUnchangedLevelIsNoChange(CapacityLevel $level): void
    {
        $change = CapacityLevelChange::between($level, $level);

        self::assertNull($change);
    }

    /**
     * @return iterable<string, array{CapacityLevel}>
     */
    public static function allLevels(): iterable
    {
        yield from self::knownLevels();
        yield 'unknown' => [CapacityLevel::Unknown];
    }

    #[DataProvider('allLevels')]
    public function testAnUnknownMeasuredLevelIsNoChange(CapacityLevel $lastNotified): void
    {
        $change = CapacityLevelChange::between($lastNotified, CapacityLevel::Unknown);

        self::assertNull($change);
    }

    public function testAnUnknownLastLevelCountsAsNormal(): void
    {
        $change = CapacityLevelChange::between(CapacityLevel::Unknown, CapacityLevel::Warning);

        self::assertSame(CapacityLevel::Normal, $change?->from);
    }

    public function testAnUnknownLastLevelAndANormalMeasurementIsNoChange(): void
    {
        $change = CapacityLevelChange::between(CapacityLevel::Unknown, CapacityLevel::Normal);

        self::assertNull($change);
    }
}
