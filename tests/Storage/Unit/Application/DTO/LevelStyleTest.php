<?php

declare(strict_types=1);

namespace App\Tests\Storage\Unit\Application\DTO;

use App\Storage\Application\DTO\LevelStyle;
use App\Storage\Domain\Enum\CapacityLevel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LevelStyleTest extends TestCase
{
    /**
     * Notice is "info" here but "warning" in StorageSummary::levelTextStyle() (#1887); this pins the current style.
     *
     * @return iterable<string, array{CapacityLevel, string}>
     */
    public static function levels(): iterable
    {
        yield 'normal' => [CapacityLevel::Normal, 'success'];
        yield 'notice' => [CapacityLevel::Notice, 'info'];
        yield 'warning' => [CapacityLevel::Warning, 'warning'];
        yield 'critical' => [CapacityLevel::Critical, 'danger'];
        yield 'exceeded' => [CapacityLevel::Exceeded, 'danger'];
        yield 'unknown' => [CapacityLevel::Unknown, 'secondary'];
    }

    #[DataProvider('levels')]
    public function testStylesEachLevel(CapacityLevel $level, string $expected): void
    {
        $style = LevelStyle::for($level);

        self::assertSame($expected, $style);
    }
}
