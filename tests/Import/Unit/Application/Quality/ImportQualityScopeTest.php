<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Application\Quality;

use App\Import\Application\DTO\Quality\ImportQualityScope;
use App\Import\Application\Quality\ImportQualityPeriod;
use PHPUnit\Framework\TestCase;

final class ImportQualityScopeTest extends TestCase
{
    public function testPeriodCoversBerlinCalendarDaysIncludingToday(): void
    {
        // 23:30 UTC on 7 December is already 8 December in Berlin.
        $scope = ImportQualityScope::forPeriod(ImportQualityPeriod::Month, new \DateTimeImmutable('2026-12-07 23:30:00 UTC'), 4);

        self::assertSame('2026-11-09 00:00:00', $scope->from->format('Y-m-d H:i:s'));
        self::assertSame('2026-12-09 00:00:00', $scope->untilExclusive->format('Y-m-d H:i:s'));
        self::assertSame('2026-12-08', $scope->until()->format('Y-m-d'));
        self::assertSame('2026-08-11 00:00:00', $scope->comparisonFrom()->format('Y-m-d H:i:s'));
        self::assertSame(4, $scope->hospitalId);
    }

    public function testYearAndInvalidInput(): void
    {
        $scope = ImportQualityScope::forPeriod(ImportQualityPeriod::fromQuery('365'), new \DateTimeImmutable('2026-12-08 12:00:00 UTC'), 0);

        self::assertSame('2025-12-09', $scope->from->format('Y-m-d'));
        self::assertNull($scope->hospitalId);
        self::assertSame(ImportQualityPeriod::Month, ImportQualityPeriod::fromQuery('7'));
        self::assertSame(ImportQualityPeriod::Month, ImportQualityPeriod::fromQuery(null));
    }
}
