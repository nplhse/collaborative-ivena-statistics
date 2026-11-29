<?php

declare(strict_types=1);

namespace App\Tests\Storage\Unit\Application\DTO;

use App\Storage\Application\Capacity\CapacityThresholds;
use App\Storage\Application\DTO\StorageCapacityOverview;
use App\Storage\Domain\Enum\CapacityLevel;
use App\Storage\Domain\Enum\CapacitySource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StorageCapacityOverviewTest extends TestCase
{
    public function testHasABudgetWithBudgetBytes(): void
    {
        $overview = $this->overview(budgetBytes: 1000);

        $hasBudget = $overview->hasBudget();

        self::assertTrue($hasBudget);
    }

    public function testHasNoBudgetWithoutBudgetBytes(): void
    {
        $overview = $this->overview(budgetBytes: null);

        $hasBudget = $overview->hasBudget();

        self::assertFalse($hasBudget);
    }

    /**
     * @return iterable<string, array{int|null, int|null, bool}>
     */
    public static function filesystems(): iterable
    {
        yield 'total and free space' => [10_000, 500, true];
        yield 'no total' => [null, 500, false];
        yield 'no free space' => [10_000, null, false];
    }

    #[DataProvider('filesystems')]
    public function testHasAFilesystemOnlyWithTotalAndFreeSpace(?int $total, ?int $free, bool $expected): void
    {
        $overview = $this->overview(filesystemTotalBytes: $total, filesystemFreeBytes: $free);

        $hasFilesystem = $overview->hasFilesystem();

        self::assertSame($expected, $hasFilesystem);
    }

    public function testStylesTheBudgetByItsLevel(): void
    {
        $overview = $this->overview(budgetLevel: CapacityLevel::Notice);

        $style = $overview->budgetStyle();

        self::assertSame('info', $style);
    }

    public function testStylesTheFilesystemByItsLevel(): void
    {
        $overview = $this->overview(filesystemLevel: CapacityLevel::Warning);

        $style = $overview->filesystemStyle();

        self::assertSame('warning', $style);
    }

    private function overview(
        ?int $budgetBytes = 1000,
        CapacityLevel $budgetLevel = CapacityLevel::Normal,
        ?int $filesystemTotalBytes = 10_000,
        ?int $filesystemFreeBytes = 500,
        CapacityLevel $filesystemLevel = CapacityLevel::Normal,
    ): StorageCapacityOverview {
        return new StorageCapacityOverview(
            CapacitySource::Budget,
            $budgetBytes,
            500,
            50.0,
            $budgetLevel,
            $filesystemTotalBytes,
            $filesystemFreeBytes,
            9500,
            95.0,
            $filesystemLevel,
            new CapacityThresholds(80, 90, 99),
        );
    }
}
