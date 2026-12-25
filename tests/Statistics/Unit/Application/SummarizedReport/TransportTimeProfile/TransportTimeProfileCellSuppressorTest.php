<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\Application\SummarizedReport\TransportTimeProfile;

use App\Statistics\Application\CellSuppression\CellSuppressionContext;
use App\Statistics\Application\CellSuppression\CellSuppressionLabel;
use App\Statistics\Application\SummarizedReport\TransportTimeProfile\Dto\TransportTimeProfileCell;
use App\Statistics\Application\SummarizedReport\TransportTimeProfile\Dto\TransportTimeProfileMatrixRow;
use App\Statistics\Application\SummarizedReport\TransportTimeProfile\Dto\TransportTimeProfileMatrixSection;
use App\Statistics\Application\SummarizedReport\TransportTimeProfile\TransportTimeProfileCellSuppressor;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\IdentityTranslator;

/**
 * The small-cell rule (#1858) on the transport time profile matrix. The viewer owns hospital 1; a cell is shown with
 * at least 3 hospitals, 2 of them foreign, and at least 10 cases. Unless noted, every cell comes from the foreign
 * hospitals 2, 3 and 4. The identity translator returns the label key.
 */
final class TransportTimeProfileCellSuppressorTest extends TestCase
{
    private const string CASES = 'stats.cell_suppression.cases';
    private const string HOSPITALS = 'stats.cell_suppression.hospitals';
    private const string COMPLEMENTARY = 'stats.cell_suppression.complementary';

    /**
     * The bucket case counts add up to the total: 20_30 has 5 cases and is hidden, so the smallest shown bucket
     * (10_20, 15 cases) is hidden as well. A hidden bucket hides its whole column in every section; an empty cell
     * stays empty.
     */
    public function testAHiddenBucketHidesItsWholeColumn(): void
    {
        $sections = [
            $this->section('volume', ['cases' => ['under_10' => 20, '10_20' => 15, '20_30' => 5]]),
            $this->section('with_physician_section', ['other' => ['under_10' => 12, '10_20' => 11, '20_30' => null]]),
        ];

        [$result, $hiddenBuckets] = $this->suppressor()->apply($sections, $this->cells([
            'volume.under_10' => [2, 3, 4],
            'volume.10_20' => [2, 3, 4],
            'volume.20_30' => [2, 3, 4],
        ]));

        self::assertSame(['20_30' => self::CASES, '10_20' => self::COMPLEMENTARY], $hiddenBuckets);
        self::assertSame([
            'volume' => ['cases' => ['under_10' => 20, '10_20' => self::COMPLEMENTARY, '20_30' => self::CASES]],
            'with_physician_section' => ['other' => ['under_10' => 12, '10_20' => self::COMPLEMENTARY, '20_30' => null]],
        ], $this->summary($result));
    }

    /**
     * Gender, urgency and transport mode add up to the bucket: in under_10, F has 4 cases and is hidden, so M (the
     * smallest other row) is hidden too. In 10_20 both rows are large enough.
     */
    public function testThePartitionSectionsAreCheckedPerBucket(): void
    {
        $sections = [$this->section('gender', [
            'M' => ['under_10' => 12, '10_20' => 15],
            'F' => ['under_10' => 4, '10_20' => 11],
        ])];

        [$result, $hiddenBuckets] = $this->suppressor()->apply($sections, $this->cells([
            'gender.under_10.M' => [2, 3, 4],
            'gender.under_10.F' => [2, 3, 4],
            'gender.10_20.M' => [2, 3, 4],
            'gender.10_20.F' => [2, 3, 4],
        ]));

        self::assertSame([], $hiddenBuckets);
        self::assertSame(['gender' => [
            'M' => ['under_10' => self::COMPLEMENTARY, '10_20' => 15],
            'F' => ['under_10' => self::CASES, '10_20' => 11],
        ]], $this->summary($result));
    }

    /**
     * Rates and ranked entities are single cells without a complement: physician with 3 cases is hidden, a
     * department from two hospitals is hidden, and a ranked row without an entity is left as it is.
     */
    public function testRatesAndRankingsAreSingleCells(): void
    {
        $sections = [
            $this->section('rates', ['with_physician' => ['under_10' => 3, '10_20' => 12]]),
            $this->section('departments', [
                'rank_1' => ['under_10' => [12, 7], '10_20' => [14, 7]],
                'rank_2' => ['under_10' => [2, null], '10_20' => [11, 8]],
            ]),
        ];

        [$result] = $this->suppressor()->apply($sections, $this->cells([
            'physician.under_10.1' => [2, 3, 4],
            'physician.10_20.1' => [2, 3, 4],
            'department.under_10.7' => [2, 5],
            'department.10_20.7' => [2, 3, 4],
            'department.10_20.8' => [2, 3, 4],
        ]));

        self::assertSame([
            'rates' => ['with_physician' => ['under_10' => self::CASES, '10_20' => 12]],
            'departments' => [
                'rank_1' => ['under_10' => self::HOSPITALS, '10_20' => 14],
                'rank_2' => ['under_10' => 2, '10_20' => 11],
            ],
        ], $this->summary($result));
    }

    public function testAViewerWhoSeesEveryCellGetsTheMatrixUnchanged(): void
    {
        $sections = [$this->section('volume', ['cases' => ['under_10' => 20, '10_20' => 2]])];

        [$result, $hiddenBuckets] = $this->suppressor()->apply($sections, CellSuppressionContext::none());

        self::assertSame([], $hiddenBuckets);
        self::assertSame(['volume' => ['cases' => ['under_10' => 20, '10_20' => 2]]], $this->summary($result));
    }

    public function testAHiddenCellKeepsTheShortLabelOfItsRow(): void
    {
        $row = new TransportTimeProfileMatrixRow('1', 'SK1 (Notfallversorgung)', 'percent', ['under_10' => new TransportTimeProfileCell(50, false, 3, 10.0)], shortLabel: 'SK1');

        [$result] = $this->suppressor()->apply(
            [new TransportTimeProfileMatrixSection('urgency', 'title.urgency', [$row])],
            $this->cells(['urgency.under_10.1' => [2, 3, 4]]),
        );

        self::assertSame('SK1', $result[0]->rows[0]->shortLabel);
    }

    /**
     * under_10: SK1 has 4 cases and is hidden, SK2 is hidden as its complement, SK3 keeps its 60 %. The bucket 10_20
     * is hidden as a whole. 20_30 has no cases and keeps its own text.
     */
    public function testAHiddenShareOfAChartIsNamedAndTheOthersKeepTheirValue(): void
    {
        $noCases = 'no cases';
        $sections = [
            $this->section('volume', ['cases' => ['under_10' => 40, '10_20' => 5, '20_30' => null, 'over_60' => 12]]),
            $this->section('urgency', [
                '1' => ['under_10' => 4, '10_20' => 5, '20_30' => null],
                '2' => ['under_10' => 12, '10_20' => 0, '20_30' => null],
                '3' => ['under_10' => 24, '10_20' => 0, '20_30' => null],
            ]),
        ];
        $empty = [null, null, $noCases, null, null, null, null];
        $chartSpecs = ['urgency' => ['series' => [
            ['name' => 'SK1', 'data' => [10.0, 100.0, null, 0.0, 0.0, 0.0, 0.0], 'suppressedLabels' => $empty],
            ['name' => 'SK2', 'data' => [30.0, 0.0, null, 0.0, 0.0, 0.0, 0.0], 'suppressedLabels' => $empty],
            ['name' => 'SK3', 'data' => [60.0, 0.0, null, 0.0, 0.0, 0.0, 0.0], 'suppressedLabels' => $empty],
        ]]];
        $suppressor = $this->suppressor();
        [$matrix] = $suppressor->apply($sections, $this->cells([
            'volume.under_10' => [2, 3, 4],
            'volume.10_20' => [2, 3, 4],
            'volume.over_60' => [2, 3, 4],
            'urgency.under_10.1' => [2, 3, 4],
            'urgency.under_10.2' => [2, 3, 4],
            'urgency.under_10.3' => [2, 3, 4],
        ]));

        $series = $suppressor->applyToChartSpecs($chartSpecs, $matrix, [])['urgency']['series'];

        self::assertSame([null, null, null, 0.0, 0.0, 0.0, 0.0], $series[0]['data']);
        self::assertSame([self::CASES, self::CASES, $noCases, null, null, null, null], $series[0]['suppressedLabels']);
        self::assertSame([null, null, null, 0.0, 0.0, 0.0, 0.0], $series[1]['data']);
        self::assertSame([self::COMPLEMENTARY, self::CASES, $noCases, null, null, null, null], $series[1]['suppressedLabels']);
        self::assertSame([60.0, null, null, 0.0, 0.0, 0.0, 0.0], $series[2]['data']);
        self::assertSame([null, self::CASES, $noCases, null, null, null, null], $series[2]['suppressedLabels']);
    }

    /**
     * F has 9 cases in total (5 + 4). M (60 + 60) is too large for that, but its overall share would give F away as the
     * rest of 100 %. A hidden share of the row also hides its deviations.
     */
    public function testTheOverallShareOfASmallGroupIsHiddenWithASecondOne(): void
    {
        $rows = $this->overallRows('gender', [
            'M' => ['under_10' => 60, '10_20' => 60],
            'F' => ['under_10' => 5, '10_20' => 4],
        ]);

        self::assertSame(['M' => self::COMPLEMENTARY, 'F' => self::CASES], $this->overalls($rows));
        self::assertNull($rows[0]->overallPercent);
    }

    /**
     * Physician: 3 of 53 cases are hidden, and 53 minus the shown 50 would give them away. The shown cell keeps its
     * share, but not its deviation: share minus deviation is the overall share.
     */
    public function testAnOverallShareThatGivesAHiddenCellAwayIsHiddenWithItsDeviations(): void
    {
        $rows = $this->overallRows('physician', ['with_physician' => ['under_10' => 3, '10_20' => 50]]);

        self::assertSame(['with_physician' => self::COMPLEMENTARY], $this->overalls($rows));
        $shown = $rows[0]->cells['10_20'];
        self::assertSame([50, 10.0, null, ''], [$shown->count, $shown->percent, $shown->deltaPp, $shown->heatClass]);
    }

    /**
     * Physician: the hidden cells have 6 + 7 = 13 cases together, so the overall share gives neither of them away.
     */
    public function testAnOverallShareThatGivesNoHiddenCellAwayIsShown(): void
    {
        $rows = $this->overallRows('physician', ['with_physician' => ['under_10' => 6, '10_20' => 7, '20_30' => 50]]);

        self::assertSame(['with_physician' => 25.0], $this->overalls($rows));
        self::assertSame(5.0, $rows[0]->cells['20_30']->deltaPp);
    }

    /**
     * under_10 hides group 1 (4 cases) and group 2 as its complement; both overall shares would give them away. Group 3
     * is the smallest one, but has no hidden cell and keeps its overall share. Group 4 has no cases: 0 % is no small cell.
     */
    public function testAGroupWithoutAHiddenCellKeepsItsOverallShare(): void
    {
        $rows = $this->overallRows('urgency', [
            '1' => ['under_10' => 4, '10_20' => 90],
            '2' => ['under_10' => 11, '10_20' => 80],
            '3' => ['under_10' => 12, '10_20' => 12],
            '4' => ['under_10' => 0, '10_20' => 0],
        ]);

        self::assertSame(['1' => self::COMPLEMENTARY, '2' => self::COMPLEMENTARY, '3' => 25.0, '4' => 25.0], $this->overalls($rows));
    }

    public function testAViewerWhoSeesEveryCellGetsTheOverallShareOfASmallGroup(): void
    {
        $rows = $this->overallRows('physician', ['with_physician' => ['under_10' => 3]], CellSuppressionContext::none());

        self::assertSame(['with_physician' => 25.0], $this->overalls($rows));
        self::assertSame(5.0, $rows[0]->cells['under_10']->deltaPp);
    }

    /**
     * Applies the rule to one section whose rows have an overall share of 25 % and whose cells deviate by 5 points.
     *
     * @param array<array-key, array<string, int>> $rows row key => bucket => count
     *
     * @return list<TransportTimeProfileMatrixRow>
     */
    private function overallRows(string $section, array $rows, ?CellSuppressionContext $cells = null): array
    {
        $matrixRows = [];
        $hospitals = [];
        foreach ($rows as $rowKey => $counts) {
            $matrixCells = [];
            foreach ($counts as $bucket => $count) {
                $matrixCells[$bucket] = new TransportTimeProfileCell(200, false, $count, 10.0, 5.0, 'heat');
                $hospitals[$section.'.'.$bucket.'.'.('physician' === $section ? '1' : $rowKey)] = [2, 3, 4];
            }
            $matrixRows[] = new TransportTimeProfileMatrixRow((string) $rowKey, (string) $rowKey, 'percent', $matrixCells, 25.0);
        }

        [$result] = $this->suppressor()->apply(
            [new TransportTimeProfileMatrixSection($section, 'title', $matrixRows)],
            $cells ?? $this->cells($hospitals),
        );

        return $result[0]->rows;
    }

    /**
     * @param list<TransportTimeProfileMatrixRow> $rows
     *
     * @return array<array-key, float|string|null> the overall share, or the text shown instead
     */
    private function overalls(array $rows): array
    {
        $overalls = [];
        foreach ($rows as $row) {
            $overalls[$row->key] = $row->overallSuppressionLabel ?? $row->overallPercent;
        }

        return $overalls;
    }

    private function suppressor(): TransportTimeProfileCellSuppressor
    {
        return new TransportTimeProfileCellSuppressor(new CellSuppressionLabel(new IdentityTranslator()));
    }

    /**
     * @param array<string, list<int>> $hospitalsByCell
     */
    private function cells(array $hospitalsByCell): CellSuppressionContext
    {
        return new CellSuppressionContext([1], $hospitalsByCell);
    }

    /**
     * @param array<array-key, array<string, int|array{int, int|null}|null>> $rows row key => bucket => count, [count, entity id] or null for an empty cell
     */
    private function section(string $key, array $rows): TransportTimeProfileMatrixSection
    {
        $matrixRows = [];
        foreach ($rows as $rowKey => $cells) {
            $matrixCells = [];
            foreach ($cells as $bucket => $value) {
                $matrixCells[$bucket] = match (true) {
                    null === $value => new TransportTimeProfileCell(0, false),
                    \is_array($value) => new TransportTimeProfileCell(50, false, $value[0], 10.0, entityLabel: 'Entity', entityId: $value[1]),
                    default => new TransportTimeProfileCell(50, false, $value, 10.0),
                };
            }
            $matrixRows[] = new TransportTimeProfileMatrixRow((string) $rowKey, (string) $rowKey, 'count', $matrixCells);
        }

        return new TransportTimeProfileMatrixSection($key, 'title.'.$key, $matrixRows);
    }

    /**
     * @param list<TransportTimeProfileMatrixSection> $sections
     *
     * @return array<string, array<string, array<string, int|string|null>>> the count, or the label of a hidden cell
     */
    private function summary(array $sections): array
    {
        $summary = [];
        foreach ($sections as $section) {
            foreach ($section->rows as $row) {
                foreach ($row->cells as $bucket => $cell) {
                    $summary[$section->key][$row->key][$bucket] = $cell->suppressionLabel ?? $cell->count;
                }
            }
        }

        return $summary;
    }
}
