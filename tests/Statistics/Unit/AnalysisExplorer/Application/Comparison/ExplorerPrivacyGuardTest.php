<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\AnalysisExplorer\Application\Comparison;

use App\Allocation\Application\Contracts\HospitalDataSnapshotReaderInterface;
use App\Statistics\AnalysisExplorer\Application\Comparison\ExplorerCasesPerHospitalReaderInterface;
use App\Statistics\AnalysisExplorer\Application\Comparison\ExplorerCellSuppressor;
use App\Statistics\AnalysisExplorer\Application\Comparison\ExplorerComparisonGate;
use App\Statistics\AnalysisExplorer\Application\Comparison\ExplorerPrivacyGuard;
use App\Statistics\AnalysisExplorer\Application\Comparison\ScopeHospitalIdsReaderInterface;
use App\Statistics\AnalysisExplorer\Application\ExplorerMetricProfileRegistry;
use App\Statistics\AnalysisExplorer\Application\ExplorerTimeAxisLevels;
use App\Statistics\AnalysisExplorer\Domain\AnalysisQuery;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisAxisRef;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisResultRow;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisRunResult;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisTotals;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDataSourceKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDimensionKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisMetricKey;
use App\Statistics\Application\CellSuppression\CellSuppressionLabel;
use App\Statistics\Application\CellSuppression\CellSuppressionViewer;
use App\Statistics\Application\Contract\HospitalAccessInterface;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Statistics\Application\TimeSeries\TimeSeriesDataLevels;
use App\User\Domain\Entity\User;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The order of the privacy rules and the fail-closed case (#2843). The rules themselves are covered by
 * ComparisonPrivacyRuleTest, ExplorerComparisonGateTest and ExplorerCellSuppressorTest.
 */
final class ExplorerPrivacyGuardTest extends TestCase
{
    public function testAWithheldResultIsNotComputed(): void
    {
        $result = $this->guard([1 => 20, 2 => 20])->run(
            $this->query(),
            new User(),
            static fn (): AnalysisRunResult => throw new \LogicException('The result was computed.'),
        );

        self::assertNull($result);
    }

    public function testAShownResultHidesItsSmallCells(): void
    {
        $result = $this->guard([1 => 2, 2 => 2, 3 => 2])->run($this->query(), new User(), $this->computes(6));

        self::assertInstanceOf(AnalysisRunResult::class, $result);
        self::assertNull($result->rows[0]->valueFor(AnalysisMetricKey::AllocationCount));
        self::assertSame('stats.cell_suppression.cases', $result->suppressedLabel('male', null));
    }

    public function testValuesWithoutContributingHospitalsAreWithheld(): void
    {
        self::assertNull($this->guard([])->run($this->query(), new User(), $this->computes(20)));
    }

    public function testZerosWithoutContributingHospitalsAreShown(): void
    {
        $result = $this->guard([])->run($this->query(), new User(), $this->computes(0));

        self::assertSame(0, $result?->rows[0]->valueFor(AnalysisMetricKey::AllocationCount));
    }

    public function testAdministratorsSeeTheResultUnchanged(): void
    {
        $result = $this->guard([], admin: true)->run($this->query(), new User(), $this->computes(5));

        self::assertSame(5, $result?->rows[0]->valueFor(AnalysisMetricKey::AllocationCount));
    }

    /**
     * @param array<int, int> $casesByHospital foreign hospital id => cases, all in the bucket "male"
     */
    private function guard(array $casesByHospital, bool $admin = false): ExplorerPrivacyGuard
    {
        $cells = [];
        foreach ($casesByHospital as $hospitalId => $cases) {
            $cells[] = ['bucket' => 'male', 'series' => null, 'hospitalId' => $hospitalId, 'cases' => $cases];
        }
        $reader = self::createStub(ExplorerCasesPerHospitalReaderInterface::class);
        $reader->method('casesByHospital')->willReturn($casesByHospital);
        $reader->method('cells')->willReturn($cells);
        $access = self::createStub(HospitalAccessInterface::class);
        $access->method('isAdminHospitalScopeUser')->willReturn($admin);
        $access->method('accessibleHospitalIds')->willReturn([]);
        $translator = self::createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);
        $viewer = new CellSuppressionViewer($access);

        return new ExplorerPrivacyGuard(
            new ExplorerComparisonGate($reader, $viewer, new NullLogger()),
            new ExplorerCellSuppressor($reader, $viewer, new CellSuppressionLabel($translator), new ExplorerMetricProfileRegistry()),
            $reader,
            $viewer,
            new ExplorerTimeAxisLevels(
                new TimeSeriesDataLevels(self::createStub(ScopeHospitalIdsReaderInterface::class), self::createStub(HospitalDataSnapshotReaderInterface::class)),
                $viewer,
                new MockClock('2024-06-15'),
            ),
        );
    }

    /**
     * @return \Closure(): AnalysisRunResult
     */
    private function computes(int $cases): \Closure
    {
        return static fn (): AnalysisRunResult => new AnalysisRunResult(
            title: 'Gender',
            metricKeys: [AnalysisMetricKey::AllocationCount],
            visualMetricKey: AnalysisMetricKey::AllocationCount,
            rowAxis: AnalysisAxisRef::breakdown(AnalysisDimensionKey::Gender->value),
            columnAxis: null,
            rows: [new AnalysisResultRow('male', 'Male', null, null, ['allocation_count' => $cases])],
            totals: new AnalysisTotals(['allocation_count' => $cases]),
        );
    }

    private function query(): AnalysisQuery
    {
        return new AnalysisQuery(
            dataSourceKey: AnalysisDataSourceKey::Allocations,
            metricKeys: [AnalysisMetricKey::AllocationCount],
            visualMetricKey: AnalysisMetricKey::AllocationCount,
            rowAxis: AnalysisAxisRef::breakdown(AnalysisDimensionKey::Gender->value),
            columnAxis: null,
            scopeCriteria: StatisticsScopeCriteria::public(),
            periodBounds: new StatisticsPeriodBounds(null),
        );
    }
}
