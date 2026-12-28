<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\Application\Overview;

use App\Allocation\Application\Contracts\HospitalDataSnapshotReaderInterface;
use App\Allocation\Application\DTO\MyHospitals\CoveredPeriod;
use App\Allocation\Application\DTO\MyHospitals\HospitalDataSnapshot;
use App\Statistics\AnalysisExplorer\Application\Comparison\ScopeHospitalIdsReaderInterface;
use App\Statistics\Application\DTO\StatisticsFilterScope;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Statistics\Application\Overview\OverviewComparisonCoverage;
use App\Statistics\Application\Overview\OverviewComparisonKind;
use App\Statistics\Application\Overview\OverviewComparisonPeriod;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * 2026 is compared with 2025 (#3297). Each hospital has 10 allocations per day, so a gap of one day counts.
 */
final class OverviewComparisonCoverageTest extends TestCase
{
    /**
     * @return iterable<string, array{StatisticsFilterScope, list<list<array{string, string}>>, bool}>
     */
    public static function deliveries(): iterable
    {
        $complete = [['2025-01-01', '2026-12-31']];
        $withoutMay = [['2025-01-01', '2025-04-30'], ['2025-06-01', '2026-12-31']];
        $halfMay = [['2025-01-01', '2025-05-15'], ['2025-06-01', '2026-12-31']];
        $joinedInDecember = [['2025-12-01', '2026-12-31']];
        $joinedAfterwards = [['2026-01-01', '2026-12-31']];
        $leftInNovember = [['2025-01-01', '2025-11-30']];
        $onlyBefore = [['2023-01-01', '2024-12-31']];

        $one = StatisticsFilterScope::Hospital;
        yield 'one hospital, complete' => [$one, [$complete], false];
        yield 'one hospital, a month is missing' => [$one, [$withoutMay], true];
        yield 'one hospital, a month is partly delivered' => [$one, [$halfMay], true];
        yield 'one hospital, only the last month' => [$one, [$joinedInDecember], true];
        yield 'one hospital, the end is missing' => [$one, [$leftInNovember], true];
        yield 'one hospital, empty' => [$one, [$joinedAfterwards], true];

        $own = StatisticsFilterScope::MyHospitals;
        yield 'my hospitals, one joined afterwards' => [$own, [$complete, $joinedAfterwards], true];
        yield 'my hospitals, one has data in neither period' => [$own, [$complete, $onlyBefore], false];

        $all = StatisticsFilterScope::Public;
        yield 'all hospitals, another hospital delivered the missing month' => [$all, [$withoutMay, $complete], false];
        yield 'all hospitals, a month is partly delivered' => [$all, [$halfMay], false];
        yield 'all hospitals, nobody delivered a month' => [$all, [$withoutMay, $joinedInDecember], true];
        yield 'all hospitals, empty' => [$all, [$joinedAfterwards], true];
    }

    /**
     * @param list<list<array{string, string}>> $deliveries
     */
    #[DataProvider('deliveries')]
    public function testLacksData(StatisticsFilterScope $scope, array $deliveries, bool $expected): void
    {
        self::assertSame($expected, $this->lacksData($scope, $deliveries, 10));
    }

    /**
     * One allocation in 10 days: 11 missing days would have held about one. The period of an import comes from its first
     * and last record, so such days say nothing. A year would have held 36.
     */
    public function testShortGapsDoNotCount(): void
    {
        self::assertFalse($this->lacksData(StatisticsFilterScope::Hospital, [[['2025-01-12', '2026-12-31']]], 0.1));
        self::assertTrue($this->lacksData(StatisticsFilterScope::Hospital, [[['2026-01-01', '2026-12-31']]], 0.1));
    }

    public function testOnlyAdministratorsAndOwnersOfAllHospitalsReadThatDataIsMissing(): void
    {
        $coverage = $this->coverage([[], []], 10);
        $scope = StatisticsScopeCriteria::public();

        self::assertTrue($coverage->mayNameMissingData($scope, null));
        self::assertTrue($coverage->mayNameMissingData($scope, [1, 2, 3]));
        self::assertFalse($coverage->mayNameMissingData($scope, [1]));
        self::assertFalse($coverage->mayNameMissingData($scope, []));
    }

    /**
     * @param list<list<array{string, string}>> $deliveries
     */
    private function lacksData(StatisticsFilterScope $scope, array $deliveries, float $perDay): bool
    {
        return $this->coverage($deliveries, $perDay)->lacksData($scope, StatisticsScopeCriteria::public(), new OverviewComparisonPeriod(
            new StatisticsPeriodBounds(new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2027-01-01')),
            new StatisticsPeriodBounds(new \DateTimeImmutable('2025-01-01'), new \DateTimeImmutable('2026-01-01')),
            OverviewComparisonKind::Year,
        ));
    }

    /**
     * @param list<list<array{string, string}>> $deliveries the covered periods of hospital 1, 2, ...
     */
    private function coverage(array $deliveries, float $perDay): OverviewComparisonCoverage
    {
        $snapshots = [];
        foreach ($deliveries as $index => $periods) {
            $covered = array_map(static fn (array $period): CoveredPeriod => new CoveredPeriod(new \DateTimeImmutable($period[0]), new \DateTimeImmutable($period[1])), $periods);
            $days = [] === $covered ? 0 : (int) $covered[0]->firstDay->diff($covered[\count($covered) - 1]->lastDay)->days + 1;
            $snapshots[$index + 1] = new HospitalDataSnapshot($index + 1, (int) round($days * $perDay), null, null, [], $covered, \count($covered), 0, 0, 0, 0, null, [], []);
        }
        $hospitalIds = self::createStub(ScopeHospitalIdsReaderInterface::class);
        $hospitalIds->method('hospitalIds')->willReturn(array_keys($snapshots));
        $reader = self::createStub(HospitalDataSnapshotReaderInterface::class);
        $reader->method('read')->willReturn($snapshots);

        return new OverviewComparisonCoverage($hospitalIds, $reader);
    }
}
