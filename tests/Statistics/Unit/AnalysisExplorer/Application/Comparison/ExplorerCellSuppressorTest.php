<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\AnalysisExplorer\Application\Comparison;

use App\Statistics\AnalysisExplorer\Application\Comparison\ExplorerCasesPerHospitalReaderInterface;
use App\Statistics\AnalysisExplorer\Application\Comparison\ExplorerCellSuppressor;
use App\Statistics\AnalysisExplorer\Application\ExplorerMetricProfileRegistry;
use App\Statistics\AnalysisExplorer\Domain\AnalysisQuery;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisAxisRef;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisResultRow;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisRunResult;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisTotals;
use App\Statistics\AnalysisExplorer\Domain\DTO\BoxPlotStats;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDataSourceKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDimensionKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisMetricKey;
use App\Statistics\Application\CellSuppression\CellSuppressionLabel;
use App\Statistics\Application\CellSuppression\CellSuppressionViewer;
use App\Statistics\Application\Contract\HospitalAccessInterface;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\User\Domain\Entity\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The small-cell rule on explorer results (#1859). Hospitals 1–9 are foreign, 50 is the viewer's own; cells get their
 * cases spread over three foreign hospitals unless a test says otherwise. Texts are the reason keys.
 */
final class ExplorerCellSuppressorTest extends TestCase
{
    private const string CASES = 'stats.cell_suppression.cases';

    private const string HOSPITALS = 'stats.cell_suppression.hospitals';

    private const string HIDDEN = 'stats.cell_suppression.complementary';

    public function testAHiddenBucketHidesTheSmallestOtherBucket(): void
    {
        // a 20, b 30, c 5: c < 10, and a (the smallest other) hides it from the total of 55.
        $result = $this->suppress($this->flat(['a' => 20, 'b' => 30, 'c' => 5]), $this->cellsOf(['a' => 20, 'b' => 30, 'c' => 5]));

        self::assertSame(self::HIDDEN, $result->suppressedLabel('a', null));
        self::assertNull($result->suppressedLabel('b', null));
        self::assertSame(self::CASES, $result->suppressedLabel('c', null));
        self::assertNull($result->grandTotalSuppressedLabel());
        self::assertSame([null, 30, null], array_map(static fn (AnalysisResultRow $row): int|float|null => $row->valueFor(AnalysisMetricKey::AllocationCount), $result->rows));
        self::assertSame(55, $result->totalFor(AnalysisMetricKey::AllocationCount), 'The total stays.');
    }

    public function testAMatrixRepeatsTheComplementUntilEveryRowAndColumnIsSafe(): void
    {
        // r1: s1 5, s2 20 (row 25); r2: s1 15, s2 25 (row 40); columns 20 and 45; total 65.
        // r1s1 < 10 → row 1 hides r1s2, column s1 hides r2s1 → row 2 now has one hidden cell and hides r2s2.
        $cells = ['r1|s1' => 5, 'r1|s2' => 20, 'r2|s1' => 15, 'r2|s2' => 25];
        $result = $this->suppress($this->matrix($cells), $this->cellsOf($cells), columnAxis: AnalysisAxisRef::breakdown(AnalysisDimensionKey::Gender->value));

        self::assertSame(self::CASES, $result->suppressedLabel('r1', 's1'));
        self::assertSame(self::HIDDEN, $result->suppressedLabel('r1', 's2'));
        self::assertSame(self::HIDDEN, $result->suppressedLabel('r2', 's1'));
        self::assertSame(self::HIDDEN, $result->suppressedLabel('r2', 's2'));
        self::assertNull($result->suppressedLabel('r1', AnalysisRunResult::TOTAL), 'Row and column totals are shown.');
        self::assertNull($result->suppressedLabel(AnalysisRunResult::TOTAL, 's1'));
        self::assertSame(25, $result->totals->byRow['r1']['allocation_count']);
    }

    public function testOverlappingBucketsOnlyHideSmallCells(): void
    {
        // One case can carry several clinical resources: the buckets do not add up, so nothing is hidden as complement.
        $result = $this->suppress($this->flat(['icu' => 20, 'cath' => 5]), $this->cellsOf(['icu' => 20, 'cath' => 5]), rowAxis: AnalysisAxisRef::breakdown(AnalysisDimensionKey::ClinicalResources->value));

        self::assertNull($result->suppressedLabel('icu', null));
        self::assertSame(self::CASES, $result->suppressedLabel('cath', null));
    }

    public function testARateIsHiddenWhenItsNumeratorIsSmall(): void
    {
        // 20 cases: 25 % = 5 cases with resuscitation bay (hidden), 50 % = 10 with a physician (shown).
        $result = $this->suppress(
            $this->flat(['a' => 20, 'b' => 40], [AnalysisMetricKey::ResusRate->value => 25.0, AnalysisMetricKey::WithPhysicianRate->value => 50.0]),
            $this->cellsOf(['a' => 20, 'b' => 40]),
        );

        self::assertNull($result->suppressedLabel('a', null, AnalysisMetricKey::AllocationCount));
        self::assertSame(self::CASES, $result->suppressedLabel('a', null, AnalysisMetricKey::ResusRate));
        self::assertNull($result->suppressedLabel('a', null, AnalysisMetricKey::WithPhysicianRate));
        self::assertNull($result->rows[0]->valueFor(AnalysisMetricKey::ResusRate));
        self::assertSame(50.0, $result->rows[0]->valueFor(AnalysisMetricKey::WithPhysicianRate));
        self::assertNull($result->suppressedLabel('b', null, AnalysisMetricKey::ResusRate), '25 % of 40 = 10 cases.');
    }

    public function testOwnHospitalsAreAlwaysShown(): void
    {
        $cells = [
            ['bucket' => 'a', 'series' => null, 'hospitalId' => 50, 'cases' => 3],
            ...$this->spread('b', null, 30),
        ];

        $result = $this->suppress($this->flat(['a' => 3, 'b' => 30]), $cells);

        self::assertFalse($result->hasSuppressedCells());
    }

    public function testAdministratorsSeeEverything(): void
    {
        $result = $this->suppress($this->flat(['a' => 20, 'c' => 5]), $this->cellsOf(['a' => 20, 'c' => 5]), admin: true);

        self::assertFalse($result->hasSuppressedCells());
    }

    public function testTheHospitalSourceNeedsThreeHospitals(): void
    {
        // Tier "basic": 2 hospitals (hidden), "max": 3 hospitals with 1 each; the complement of 2 hides max as well.
        // "regional" with 4 hospitals stays.
        $cells = [];
        foreach (['basic' => [1, 2], 'max' => [3, 4, 5], 'regional' => [6, 7, 8, 9]] as $bucket => $hospitals) {
            foreach ($hospitals as $hospitalId) {
                $cells[] = ['bucket' => $bucket, 'series' => null, 'hospitalId' => $hospitalId, 'cases' => 1];
            }
        }
        $rows = [];
        foreach (['basic' => 2, 'max' => 3, 'regional' => 4] as $bucket => $count) {
            $rows[] = new AnalysisResultRow($bucket, $bucket, null, null, ['hospital_count' => $count, 'max_beds' => 900]);
        }
        $result = new AnalysisRunResult('Tiers', [AnalysisMetricKey::HospitalCount, AnalysisMetricKey::MaxBeds], AnalysisMetricKey::HospitalCount, AnalysisAxisRef::breakdown(AnalysisDimensionKey::HospitalTier->value), null, $rows, new AnalysisTotals(['hospital_count' => 9, 'max_beds' => 900]));

        $suppressed = $this->suppress($result, $cells, source: AnalysisDataSourceKey::Hospitals);

        self::assertSame(self::HOSPITALS, $suppressed->suppressedLabel('basic', null));
        self::assertSame(self::HIDDEN, $suppressed->suppressedLabel('max', null));
        self::assertNull($suppressed->suppressedLabel('regional', null, AnalysisMetricKey::HospitalCount));
        self::assertSame(900, $suppressed->rows[2]->valueFor(AnalysisMetricKey::MaxBeds));
        self::assertNull($suppressed->totalFor(AnalysisMetricKey::MaxBeds), 'It could be the hidden maximum of "basic".');
        self::assertSame(self::HIDDEN, $suppressed->grandTotalSuppressedLabel(AnalysisMetricKey::MaxBeds));
        self::assertSame(9, $suppressed->totalFor(AnalysisMetricKey::HospitalCount));
    }

    /**
     * Allocations and median transport time per hospital: 9 hospitals in a cell hide the box, 10 show it with its minimum
     * and maximum (#2821, #3198).
     */
    #[DataProvider('locationMeasureCases')]
    public function testBoxPlotsOfAllocationsPerHospitalNeedTenHospitals(AnalysisMetricKey $metric, int $hospitals, bool $shown, bool $admin): void
    {
        $box = new BoxPlotStats($hospitals, 1.0, 2.0, 3.0, 4.0, 9.0);
        $result = new AnalysisRunResult('Allocations', [$metric], $metric, AnalysisAxisRef::breakdown(AnalysisDimensionKey::HospitalTier->value), null, [
            new AnalysisResultRow('max', 'max', null, null, [$metric->value => 3.0], $box),
        ], new AnalysisTotals([]));
        $cells = [];
        // Ten foreign hospitals with enough cases each: only the location-measure minimum can hide the cell.
        foreach (range(1, $hospitals) as $hospitalId) {
            $cells[] = ['bucket' => 'max', 'series' => null, 'hospitalId' => $hospitalId, 'cases' => 20];
        }

        $suppressed = $this->suppress($result, $cells, source: AnalysisDataSourceKey::Hospitals, admin: $admin);

        $row = $suppressed->rows[0];
        if ($shown) {
            self::assertSame(3.0, $row->metricValues[$metric->value]);
            self::assertSame($box, $row->boxPlot);
            self::assertNull($suppressed->suppressedLabel('max', null, $metric));

            return;
        }
        self::assertNull($row->metricValues[$metric->value]);
        self::assertNull($row->boxPlot);
        self::assertSame('stats.cell_suppression.hospitals', $suppressed->suppressedLabel('max', null, $metric));
    }

    /**
     * @return iterable<string, array{AnalysisMetricKey, int, bool, bool}>
     */
    public static function locationMeasureCases(): iterable
    {
        $allocations = AnalysisMetricKey::AllocationsPerHospitalDistribution;
        $transportTime = AnalysisMetricKey::TransportTimePerHospitalDistribution;

        yield 'allocations, 9 hospitals' => [$allocations, 9, false, false];
        yield 'allocations, 10 hospitals' => [$allocations, 10, true, false];
        yield 'allocations, 9 hospitals, administrator' => [$allocations, 9, true, true];
        yield 'transport time, 9 hospitals' => [$transportTime, 9, false, false];
        yield 'transport time, 10 hospitals' => [$transportTime, 10, true, false];
    }

    public function testATransportTimeBoxPlotOfOneForeignHospitalIsHidden(): void
    {
        // #2862: the box holds 12 values, all from foreign hospital 1 (the reader counts valid values only).
        $box = new BoxPlotStats(12, 5.0, 10.0, 15.0, 20.0, 30.0);
        $metric = AnalysisMetricKey::TransportTimeDistribution;
        $result = new AnalysisRunResult('Transport time', [$metric], $metric, AnalysisAxisRef::breakdown(AnalysisDimensionKey::Urgency->value), null, [
            new AnalysisResultRow('1', '1', null, null, [$metric->value => 15.0], $box),
        ], new AnalysisTotals([]));

        $suppressed = $this->suppress($result, [['bucket' => '1', 'series' => null, 'hospitalId' => 1, 'cases' => 12]]);

        self::assertNull($suppressed->rows[0]->boxPlot);
        self::assertSame(self::HOSPITALS, $suppressed->suppressedLabel('1', null, $metric));
    }

    /**
     * #3286: the row has a value, but the reader knows no cell with its key, so its hospitals are unknown.
     */
    #[DataProvider('unknownCellCases')]
    public function testARowWithAValueButWithoutAKnownCellIsHidden(AnalysisMetricKey $metric, AnalysisDataSourceKey $source, ?BoxPlotStats $box): void
    {
        $result = new AnalysisRunResult('Unknown', [$metric], $metric, AnalysisAxisRef::breakdown(AnalysisDimensionKey::HospitalTier->value), null, [
            new AnalysisResultRow('max', 'max', null, null, [$metric->value => 12.0], $box),
        ], new AnalysisTotals([]));

        $suppressed = $this->suppress($result, [], source: $source);

        self::assertNull($suppressed->rows[0]->metricValues[$metric->value]);
        self::assertNull($suppressed->rows[0]->boxPlot);
        self::assertSame(self::HOSPITALS, $suppressed->suppressedLabel('max', null, $metric));
    }

    /**
     * @return iterable<string, array{AnalysisMetricKey, AnalysisDataSourceKey, ?BoxPlotStats}>
     */
    public static function unknownCellCases(): iterable
    {
        $box = new BoxPlotStats(12, 5.0, 10.0, 12.0, 20.0, 30.0);

        yield 'case count' => [AnalysisMetricKey::AllocationCount, AnalysisDataSourceKey::Allocations, null];
        yield 'transport time box' => [AnalysisMetricKey::TransportTimeDistribution, AnalysisDataSourceKey::Allocations, $box];
        yield 'beds box' => [AnalysisMetricKey::BedsDistribution, AnalysisDataSourceKey::Hospitals, $box];
    }

    public function testAnEmptyRowWithoutAKnownCellIsShown(): void
    {
        $result = $this->suppress($this->flat(['a' => 20, 'b' => 0]), $this->cellsOf(['a' => 20]));

        self::assertFalse($result->hasSuppressedCells());
        self::assertSame(0, $result->rows[1]->valueFor(AnalysisMetricKey::AllocationCount));
    }

    /**
     * Beds are master data: the hospital rule is enough for the box with its minimum and maximum (#3198).
     */
    #[DataProvider('bedsCases')]
    public function testABedsBoxPlotNeedsThreeHospitals(int $hospitals, bool $shown): void
    {
        $box = new BoxPlotStats($hospitals, 100.0, 200.0, 300.0, 400.0, 900.0);
        $metric = AnalysisMetricKey::BedsDistribution;
        $result = new AnalysisRunResult('Beds', [$metric], $metric, AnalysisAxisRef::breakdown(AnalysisDimensionKey::HospitalTier->value), null, [
            new AnalysisResultRow('max', 'max', null, null, [$metric->value => 300.0], $box),
        ], new AnalysisTotals([]));

        $suppressed = $this->suppress($result, $this->hospitals(['max' => $hospitals]), source: AnalysisDataSourceKey::Hospitals);

        self::assertSame($shown ? $box : null, $suppressed->rows[0]->boxPlot);
        self::assertSame($shown ? null : self::HOSPITALS, $suppressed->suppressedLabel('max', null, $metric));
    }

    /**
     * @return iterable<string, array{int, bool}>
     */
    public static function bedsCases(): iterable
    {
        yield '2 hospitals' => [2, false];
        yield '3 hospitals' => [3, true];
    }

    public function testMinimumAndMaximumOfAllocationsNeedTenHospitals(): void
    {
        // "basic" has 9 hospitals, "max" 10. The total maximum of 700 is the one of "basic", so the total is hidden too.
        $suppressed = $this->suppress($this->allocationExtremes(['basic' => [5, 700], 'max' => [20, 400]]), $this->hospitals(['basic' => 9, 'max' => 10]), source: AnalysisDataSourceKey::Hospitals);

        self::assertNull($suppressed->rows[0]->valueFor(AnalysisMetricKey::MinAllocations));
        self::assertNull($suppressed->rows[0]->valueFor(AnalysisMetricKey::MaxAllocations));
        self::assertSame(self::HOSPITALS, $suppressed->suppressedLabel('basic', null, AnalysisMetricKey::MaxAllocations));
        self::assertSame(20, $suppressed->rows[1]->valueFor(AnalysisMetricKey::MinAllocations));
        self::assertSame(400, $suppressed->rows[1]->valueFor(AnalysisMetricKey::MaxAllocations));
        self::assertNull($suppressed->totalFor(AnalysisMetricKey::MinAllocations));
        self::assertNull($suppressed->totalFor(AnalysisMetricKey::MaxAllocations));
        self::assertSame(self::HIDDEN, $suppressed->grandTotalSuppressedLabel(AnalysisMetricKey::MaxAllocations));
    }

    public function testTotalMinimumAndMaximumAreShownWhenEveryRowShowsThem(): void
    {
        $suppressed = $this->suppress($this->allocationExtremes(['basic' => [5, 700], 'max' => [20, 400]]), $this->hospitals(['basic' => 10, 'max' => 10]), source: AnalysisDataSourceKey::Hospitals);

        self::assertSame(5, $suppressed->totalFor(AnalysisMetricKey::MinAllocations));
        self::assertSame(700, $suppressed->totalFor(AnalysisMetricKey::MaxAllocations));
        self::assertFalse($suppressed->hasSuppressedCells());
    }

    /**
     * @param non-empty-array<string, array{int, int}> $extremes bucket => minimum and maximum
     */
    private function allocationExtremes(array $extremes): AnalysisRunResult
    {
        $rows = [];
        foreach ($extremes as $bucket => [$minimum, $maximum]) {
            $rows[] = new AnalysisResultRow($bucket, $bucket, null, null, ['min_allocations' => $minimum, 'max_allocations' => $maximum]);
        }
        $totals = new AnalysisTotals([
            'min_allocations' => min(array_column($extremes, 0)),
            'max_allocations' => max(array_column($extremes, 1)),
        ]);

        return new AnalysisRunResult('Allocations', [AnalysisMetricKey::MinAllocations, AnalysisMetricKey::MaxAllocations], AnalysisMetricKey::MaxAllocations, AnalysisAxisRef::breakdown(AnalysisDimensionKey::HospitalTier->value), null, $rows, $totals);
    }

    /**
     * Foreign hospitals per bucket, each in one bucket only.
     *
     * @param array<string, int> $counts
     *
     * @return list<array{bucket: string, series: ?string, hospitalId: int, cases: int}>
     */
    private function hospitals(array $counts): array
    {
        $cells = [];
        $hospitalId = 100;
        foreach ($counts as $bucket => $count) {
            for ($i = 0; $i < $count; ++$i) {
                $cells[] = ['bucket' => $bucket, 'series' => null, 'hospitalId' => $hospitalId++, 'cases' => 20];
            }
        }

        return $cells;
    }

    /**
     * @param list<array{bucket: string, series: ?string, hospitalId: int, cases: int}> $cells
     */
    private function suppress(
        AnalysisRunResult $result,
        array $cells,
        ?AnalysisAxisRef $rowAxis = null,
        ?AnalysisAxisRef $columnAxis = null,
        AnalysisDataSourceKey $source = AnalysisDataSourceKey::Allocations,
        bool $admin = false,
    ): AnalysisRunResult {
        $reader = self::createStub(ExplorerCasesPerHospitalReaderInterface::class);
        $reader->method('cells')->willReturn($cells);
        $access = self::createStub(HospitalAccessInterface::class);
        $access->method('isAdminHospitalScopeUser')->willReturn($admin);
        $access->method('accessibleHospitalIds')->willReturn([50]);
        $translator = self::createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);

        $suppressor = new ExplorerCellSuppressor($reader, new CellSuppressionViewer($access), new CellSuppressionLabel($translator), new ExplorerMetricProfileRegistry());

        return $suppressor->apply(new AnalysisQuery(
            dataSourceKey: $source,
            metricKeys: $result->metricKeys,
            visualMetricKey: $result->visualMetricKey,
            rowAxis: $rowAxis ?? $result->rowAxis,
            columnAxis: $columnAxis,
            scopeCriteria: StatisticsScopeCriteria::public(),
            periodBounds: new StatisticsPeriodBounds(null),
        ), $result, new User());
    }

    /**
     * @param array<string, int>   $counts bucket => cases
     * @param array<string, float> $extra  more metric values of every row
     */
    private function flat(array $counts, array $extra = []): AnalysisRunResult
    {
        $rows = [];
        foreach ($counts as $bucket => $count) {
            $rows[] = new AnalysisResultRow($bucket, $bucket, null, null, ['allocation_count' => $count, ...$extra]);
        }
        $metrics = [AnalysisMetricKey::AllocationCount, ...array_map(AnalysisMetricKey::from(...), array_keys($extra))];

        return new AnalysisRunResult('Flat', $metrics, AnalysisMetricKey::AllocationCount, AnalysisAxisRef::breakdown(AnalysisDimensionKey::Urgency->value), null, $rows, new AnalysisTotals(['allocation_count' => array_sum($counts)]));
    }

    /**
     * @param array<string, int> $counts "row|series" => cases
     */
    private function matrix(array $counts): AnalysisRunResult
    {
        $rows = [];
        $byRow = [];
        $byColumn = [];
        foreach ($counts as $key => $count) {
            [$bucket, $series] = explode('|', $key);
            $rows[] = new AnalysisResultRow($bucket, $bucket, $series, $series, ['allocation_count' => $count]);
            $byRow[$bucket]['allocation_count'] = ($byRow[$bucket]['allocation_count'] ?? 0) + $count;
            $byColumn[$series]['allocation_count'] = ($byColumn[$series]['allocation_count'] ?? 0) + $count;
        }

        return new AnalysisRunResult('Matrix', [AnalysisMetricKey::AllocationCount], AnalysisMetricKey::AllocationCount, AnalysisAxisRef::breakdown(AnalysisDimensionKey::Urgency->value), AnalysisAxisRef::breakdown(AnalysisDimensionKey::Gender->value), $rows, new AnalysisTotals(['allocation_count' => array_sum($counts)], $byRow, $byColumn));
    }

    /**
     * @param array<string, int> $counts "bucket" or "bucket|series" => cases
     *
     * @return list<array{bucket: string, series: ?string, hospitalId: int, cases: int}>
     */
    private function cellsOf(array $counts): array
    {
        $cells = [];
        foreach ($counts as $key => $count) {
            [$bucket, $series] = [...explode('|', $key), null];
            $cells = [...$cells, ...$this->spread($bucket, $series, $count)];
        }

        return $cells;
    }

    /**
     * Cases of one cell over foreign hospitals 1, 2 and 3.
     *
     * @return list<array{bucket: string, series: ?string, hospitalId: int, cases: int}>
     */
    private function spread(string $bucket, ?string $series, int $cases): array
    {
        $cells = [];
        foreach ([1, 2, 3] as $i => $hospitalId) {
            $share = intdiv($cases, 3) + ($i < $cases % 3 ? 1 : 0);
            if ($share > 0) {
                $cells[] = ['bucket' => $bucket, 'series' => $series, 'hospitalId' => $hospitalId, 'cases' => $share];
            }
        }

        return $cells;
    }
}
