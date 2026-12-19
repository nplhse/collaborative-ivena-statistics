<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Query\ClosureAnalytics;

use App\Tests\Statistics\Support\BuildsIncrementalClosureScenario;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * ADR 015 phase 4 with an incomplete scenario: imports arrive month by month, so these tests build their own data
 * instead of the complete scenario of ClosureVolumeIncrementalRebuildTest.
 */
#[ResetDatabase]
final class ClosureVolumeIncrementalImportsTest extends KernelTestCase
{
    use BuildsIncrementalClosureScenario;

    #[Test]
    public function provisionalEventsBecomeFinalWithTheMissingImports(): void
    {
        self::build(allocationsUntil: '2026-06-01', closuresUntil: '2026-06-01');
        self::assertSame(
            ['awaiting_allocations'],
            self::connection()->fetchFirstColumn('SELECT DISTINCT provisional_reason FROM closure_volume_hour WHERE provisional'),
        );

        self::allocationImport('2026-06-01', '2026-07-01', self::tuesdayAllocations('2026-06-01', '2026-07-01'));
        self::assertIncrementalEqualsFull();
        self::assertSame(
            ['awaiting_closures'],
            self::connection()->fetchFirstColumn('SELECT DISTINCT provisional_reason FROM closure_volume_hour WHERE provisional'),
        );

        self::closureImport('2026-06-01', '2026-07-01', []);
        self::assertIncrementalEqualsFull();
        self::assertSame(0, (int) self::connection()->fetchOne('SELECT COUNT(*) FROM closure_volume_hour WHERE provisional'));
    }

    #[Test]
    public function chronologicalMonthlyImportsMatchAFullRebuildAfterEveryMonth(): void
    {
        self::seedHospital();
        self::allocationImport('2026-03-01', '2026-04-01', self::tuesdayAllocations('2026-03-01', '2026-04-01'));
        self::closureImport('2026-03-01', '2026-04-01', []);
        self::rebuildAll();
        foreach ([['2026-04-01', '2026-05-01'], ['2026-05-01', '2026-06-01'], ['2026-06-01', '2026-07-01']] as [$from, $to]) {
            self::allocationImport($from, $to, self::tuesdayAllocations($from, $to));
            self::closureImport($from, $to, self::closuresIn($from, $to));
            self::assertIncrementalEqualsFull();
        }
        self::assertSame(0, (int) self::connection()->fetchOne('SELECT COUNT(*) FROM closure_volume_hour WHERE provisional AND bucket_start < ?', ['2026-06-01']));
    }
}
