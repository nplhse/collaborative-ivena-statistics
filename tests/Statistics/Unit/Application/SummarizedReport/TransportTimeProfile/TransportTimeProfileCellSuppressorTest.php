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
