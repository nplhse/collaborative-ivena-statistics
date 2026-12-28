<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\AnalysisExplorer\Application\Comparison;

use App\Statistics\AnalysisExplorer\Application\Comparison\ExplorerCasesPerHospitalReaderInterface;
use App\Statistics\AnalysisExplorer\Application\Comparison\ExplorerDataBasisFactory;
use App\Statistics\AnalysisExplorer\Application\DTO\ExplorerDataBasis;
use App\Statistics\AnalysisExplorer\Domain\AnalysisQuery;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisAxisRef;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisRunResult;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisTotals;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDataSourceKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDimensionKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisMetricKey;
use App\Statistics\Application\CellSuppression\CellSuppressionViewer;
use App\Statistics\Application\Contract\HospitalAccessInterface;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\User\Domain\Entity\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * When the data basis is shown (ADR 059). Hospital 50 is the viewer's own, 1 to 3 are foreign. Counts per hospital are
 * [total, included, all assignments].
 */
final class ExplorerDataBasisFactoryTest extends TestCase
{
    /**
     * @param array<int, array{int, int, int}> $counts
     */
    #[DataProvider('counts')]
    public function testTheLineIsShownOnlyWhenItsNumbersPassThePrivacyRules(array $counts, ?ExplorerDataBasis $expected): void
    {
        self::assertEquals($expected, $this->create($counts));
    }

    /**
     * @return iterable<string, array{array<int, array{int, int, int}>, ?ExplorerDataBasis}>
     */
    public static function counts(): iterable
    {
        yield 'own hospital, exact down to one case' => [[50 => [3, 2, 3]], new ExplorerDataBasis(2, 3)];
        yield 'nothing evaluated' => [[50 => [3, 0, 3]], new ExplorerDataBasis(0, 3)];
        yield 'no allocations' => [[], null];
        yield 'three foreign hospitals' => [[1 => [20, 15, 20], 2 => [20, 15, 20], 3 => [20, 15, 20]], new ExplorerDataBasis(45, 60)];
        yield 'nothing left out' => [[1 => [20, 20, 20], 2 => [20, 20, 20], 3 => [20, 20, 20]], new ExplorerDataBasis(60, 60)];
        yield 'fewer than ten cases left out' => [[1 => [20, 17, 20], 2 => [20, 17, 20], 3 => [20, 17, 20]], null];
        yield 'cases left out in one foreign hospital only' => [[1 => [40, 20, 40], 2 => [20, 20, 20], 3 => [20, 20, 20]], null];
        yield 'fewer than ten cases evaluated' => [[1 => [20, 3, 20], 2 => [20, 3, 20], 3 => [20, 3, 20]], null];
        yield 'too few hospitals in the total' => [[1 => [20, 20, 20], 2 => [20, 20, 20]], null];
        yield 'remainder of a single hospital' => [[1 => [20, 20, 25], 2 => [20, 20, 20], 3 => [20, 20, 20]], null];
    }

    public function testAdministratorsSeeItWithoutTheRules(): void
    {
        self::assertEquals(new ExplorerDataBasis(1, 2), $this->create([1 => [2, 1, 2]], admin: true));
    }

    public function testAHiddenGrandTotalHidesTheLine(): void
    {
        $label = [AnalysisRunResult::cellKey(AnalysisRunResult::TOTAL, AnalysisRunResult::TOTAL) => [AnalysisRunResult::ALL_METRICS => 'hidden']];

        self::assertNull($this->create([50 => [3, 2, 3]], suppressed: $label));
    }

    public function testAnalysesOfHospitalsHaveNoDataBasis(): void
    {
        self::assertNull($this->create([50 => [3, 2, 3]], source: AnalysisDataSourceKey::Hospitals));
    }

    /**
     * @param list<int>|null $scope
     */
    #[DataProvider('scopes')]
    public function testAllAssignmentsAreReadOnlyForAScopeWithOtherHospitals(?array $scope, bool $expected): void
    {
        $reader = $this->createMock(ExplorerCasesPerHospitalReaderInterface::class);
        $reader->expects(self::once())->method('dataBasis')->with(self::anything(), $expected)->willReturn([]);

        $this->factory($reader)->create($this->query(AnalysisDataSourceKey::Allocations, $scope), $this->runResult(), new User());
    }

    /**
     * @return iterable<string, array{list<int>|null, bool}>
     */
    public static function scopes(): iterable
    {
        yield 'own hospital' => [[50], false];
        yield 'own and foreign hospital' => [[1, 50], true];
        yield 'all hospitals' => [null, true];
    }

    /**
     * @param array<int, array{int, int, int}>     $counts
     * @param array<string, array<string, string>> $suppressed
     */
    private function create(array $counts, bool $admin = false, array $suppressed = [], AnalysisDataSourceKey $source = AnalysisDataSourceKey::Allocations): ?ExplorerDataBasis
    {
        $reader = self::createStub(ExplorerCasesPerHospitalReaderInterface::class);
        $reader->method('dataBasis')->willReturn(array_map(
            static fn (array $count): array => ['total' => $count[0], 'included' => $count[1], 'all' => $count[2]],
            $counts,
        ));

        return $this->factory($reader, $admin)->create($this->query($source), $this->runResult($suppressed), new User());
    }

    private function factory(ExplorerCasesPerHospitalReaderInterface $reader, bool $admin = false): ExplorerDataBasisFactory
    {
        $access = self::createStub(HospitalAccessInterface::class);
        $access->method('isAdminHospitalScopeUser')->willReturn($admin);
        $access->method('accessibleHospitalIds')->willReturn([50]);

        return new ExplorerDataBasisFactory($reader, new CellSuppressionViewer($access));
    }

    /**
     * @param list<int>|null $scope
     */
    private function query(AnalysisDataSourceKey $source, ?array $scope = null): AnalysisQuery
    {
        return new AnalysisQuery(
            dataSourceKey: $source,
            metricKeys: [AnalysisMetricKey::AllocationCount],
            visualMetricKey: AnalysisMetricKey::AllocationCount,
            rowAxis: AnalysisAxisRef::breakdown(AnalysisDimensionKey::Gender->value),
            columnAxis: null,
            scopeCriteria: new StatisticsScopeCriteria($scope),
            periodBounds: new StatisticsPeriodBounds(null),
        );
    }

    /**
     * @param array<string, array<string, string>> $suppressed
     */
    private function runResult(array $suppressed = []): AnalysisRunResult
    {
        return new AnalysisRunResult(
            title: 'Test',
            metricKeys: [AnalysisMetricKey::AllocationCount],
            visualMetricKey: AnalysisMetricKey::AllocationCount,
            rowAxis: AnalysisAxisRef::breakdown(AnalysisDimensionKey::Gender->value),
            columnAxis: null,
            rows: [],
            totals: new AnalysisTotals([]),
            suppressedLabels: $suppressed,
        );
    }
}
