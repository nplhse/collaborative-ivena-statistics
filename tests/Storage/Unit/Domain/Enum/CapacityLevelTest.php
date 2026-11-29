<?php

declare(strict_types=1);

namespace App\Tests\Storage\Unit\Domain\Enum;

use App\Storage\Domain\Enum\CapacityLevel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CapacityLevelTest extends TestCase
{
    /**
     * @return iterable<string, array{CapacityLevel, int|null}>
     */
    public static function ranks(): iterable
    {
        yield 'normal' => [CapacityLevel::Normal, 0];
        yield 'notice' => [CapacityLevel::Notice, 1];
        yield 'warning' => [CapacityLevel::Warning, 2];
        yield 'critical' => [CapacityLevel::Critical, 3];
        yield 'exceeded' => [CapacityLevel::Exceeded, 4];
        yield 'unknown has no rank' => [CapacityLevel::Unknown, null];
    }

    #[DataProvider('ranks')]
    public function testRanksFromNormalToExceeded(CapacityLevel $level, ?int $expected): void
    {
        $rank = $level->rank();

        self::assertSame($expected, $rank);
    }

    /**
     * @return iterable<string, array{CapacityLevel, bool}>
     */
    public static function knownLevels(): iterable
    {
        yield 'normal' => [CapacityLevel::Normal, true];
        yield 'exceeded' => [CapacityLevel::Exceeded, true];
        yield 'unknown' => [CapacityLevel::Unknown, false];
    }

    #[DataProvider('knownLevels')]
    public function testOnlyUnknownIsNotKnown(CapacityLevel $level, bool $expected): void
    {
        $known = $level->isKnown();

        self::assertSame($expected, $known);
    }

    /**
     * @return iterable<string, array{CapacityLevel, string}>
     */
    public static function labelKeys(): iterable
    {
        yield 'warning' => [CapacityLevel::Warning, 'storage.level.warning'];
        yield 'unknown' => [CapacityLevel::Unknown, 'storage.level.unknown'];
    }

    #[DataProvider('labelKeys')]
    public function testLabelKeyFollowsTheValue(CapacityLevel $level, string $expected): void
    {
        $labelKey = $level->labelKey();

        self::assertSame($expected, $labelKey);
    }
}
