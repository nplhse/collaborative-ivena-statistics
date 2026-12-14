<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Query\Benchmarking;

use App\Allocation\Infrastructure\Factory\IndicationNormalizedFactory;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Statistics\Benchmarking\Infrastructure\Query\BenchmarkAggregationProvider;
use App\Statistics\Benchmarking\Infrastructure\Query\Dto\BenchmarkAggregationResult;
use App\Statistics\Benchmarking\Infrastructure\Query\Dto\BenchmarkDistributionRow;
use App\Tests\Statistics\Support\InsertsProjectionRowsTrait;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;

/**
 * Every cell of the benchmarking report and the hospitals behind it (#2316). The test passes unchanged before and
 * after the single-pass queries, so their numbers are the same.
 *
 * Primary side: hospital 101 from 2026-01-01 (rows 1 and 2). Comparison side: all hospitals, all time (rows 1–6).
 *
 * | row | hospital | created_at | weekday | gender | age | transport min | type | day time | shift | urgency | indication |
 * |---|---|---|---|---|---|---|---|---|---|---|---|
 * | 1 | 101 | 2026-03-02 08:00 | 1 | 1 male | 82 | 5 | 1 | 2 | 1 | 1 | Alpha |
 * | 2 | 101 | 2026-03-07 20:00 | 6 | 2 female | 45 | 25 | 2 | 4 | 2 | 2 | Alpha |
 * | 3 | 101 | 2025-06-01 03:00 | 7 | 1 male | – | 65 | – | 1 | 3 | 3 | – |
 * | 4 | 102 | 2026-03-03 09:00 | 2 | – | 15 | 12 | 1 | 2 | 1 | 1 | Bravo |
 * | 5 | 102 | 2026-03-04 14:00 | 3 | 3 other | 101 | – | 1 | 3 | 1 | 1 | Alpha |
 * | 6 | 103 | 2026-03-05 10:00 | 4 | 1 male | 82 | 35 | 2 | 2 | 1 | 2 | Bravo |
 *
 * Age 101 and a missing age both fall into "unknown"; a missing transport time is "unknown". Missing transport types
 * and indications form no bucket.
 */
final class BenchmarkAggregationCellsTest extends DatabaseKernelTestCase
{
    use InsertsProjectionRowsTrait;

    private int $alpha;

    private int $bravo;

    public function testEveryDistributionCellCountsBothSides(): void
    {
        $result = $this->aggregate(false);

        self::assertSame(2, $result->primary->total);
        self::assertSame(6, $result->comparison->total);
        self::assertSame($this->expectedRows(), $this->rows($result));
        self::assertSame([], $result->primaryHospitalsByCell);
        self::assertSame([], $result->comparisonHospitalsByCell);
    }

    public function testEveryDistributionCellNamesTheHospitalsOfBothSides(): void
    {
        $result = $this->aggregate(true);

        self::assertSame($this->expectedRows(), $this->rows($result));

        $primary = $this->distributionCells($result->primaryHospitalsByCell);
        $comparison = $this->distributionCells($result->comparisonHospitalsByCell);
        $expectedPrimary = [];
        $expectedComparison = [];
        foreach ($this->expectedHospitals() as $cell => [$primaryHospitals, $comparisonHospitals]) {
            $expectedPrimary[$cell] = $primaryHospitals;
            $expectedComparison[$cell] = $comparisonHospitals;
        }
        ksort($expectedPrimary);
        ksort($expectedComparison);

        self::assertSame($expectedPrimary, $primary);
        self::assertSame($expectedComparison, $comparison);
        self::assertSame([101], $result->primaryHospitalsByCell['total']);
        self::assertSame([101, 102, 103], $result->comparisonHospitalsByCell['total']);
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        self::bootKernel();

        $this->alpha = (int) IndicationNormalizedFactory::createOne(['name' => 'Alpha'])->getId();
        $this->bravo = (int) IndicationNormalizedFactory::createOne(['name' => 'Bravo'])->getId();

        $rows = [
            ['2026-03-02 08:00:00', 101, 1, 82, 5, 1, 2, 1, 1, $this->alpha],
            ['2026-03-07 20:00:00', 101, 2, 45, 25, 2, 4, 2, 2, $this->alpha],
            ['2025-06-01 03:00:00', 101, 1, null, 65, null, 1, 3, 3, null],
            ['2026-03-03 09:00:00', 102, null, 15, 12, 1, 2, 1, 1, $this->bravo],
            ['2026-03-04 14:00:00', 102, 3, 101, null, 1, 3, 1, 1, $this->alpha],
            ['2026-03-05 10:00:00', 103, 1, 82, 35, 2, 2, 1, 2, $this->bravo],
        ];
        foreach ($rows as [$createdAt, $hospital, $gender, $age, $minutes, $type, $dayTime, $shift, $urgency, $indication]) {
            $this->insertProjectionRow($createdAt, [
                'hospital_id' => $hospital,
                'gender_code' => $gender,
                'age' => $age,
                'transport_time_minutes' => $minutes,
                'transport_type_code' => $type,
                'day_time_bucket_code' => $dayTime,
                'shift_bucket_code' => $shift,
                'urgency_code' => $urgency,
                'indication_normalized_id' => $indication,
            ]);
        }
    }

    /**
     * Dimension, bucket key, label, primary count, comparison count.
     *
     * @return list<array{string, string, ?string, int, int}>
     */
    private function expectedRows(): array
    {
        $rows = [
            ['gender', 'male', null, 1, 3],
            ['gender', 'female', null, 1, 1],
            ['gender', 'other', null, 0, 1],
            ['gender', 'unknown', null, 0, 1],
            ['age_group', '80_89', null, 1, 2],
            ['age_group', '40_49', null, 1, 1],
            ['age_group', 'unknown', null, 0, 2],
            ['age_group', '0_17', null, 0, 1],
            ['transport_time', 'under_10', null, 1, 1],
            ['transport_time', '20_30', null, 1, 1],
            ['transport_time', 'over_60', null, 0, 1],
            ['transport_time', '10_20', null, 0, 1],
            ['transport_time', 'unknown', null, 0, 1],
            ['transport_time', '30_40', null, 0, 1],
            ['transport_type', '1', null, 1, 3],
            ['transport_type', '2', null, 1, 2],
            ['day_time_bucket', '2', null, 1, 3],
            ['day_time_bucket', '4', null, 1, 1],
            ['day_time_bucket', '1', null, 0, 1],
            ['day_time_bucket', '3', null, 0, 1],
            ['shift_bucket', '1', null, 1, 4],
            ['shift_bucket', '2', null, 1, 1],
            ['shift_bucket', '3', null, 0, 1],
            ['urgency', '1', null, 1, 3],
            ['urgency', '2', null, 1, 2],
            ['urgency', '3', null, 0, 1],
            // Heatmaps: the key is the weekday, the label the bucket code.
            ['day_time_heatmap', '1', '2', 1, 1],
            ['day_time_heatmap', '6', '4', 1, 1],
            ['day_time_heatmap', '7', '1', 0, 1],
            ['day_time_heatmap', '2', '2', 0, 1],
            ['day_time_heatmap', '3', '3', 0, 1],
            ['day_time_heatmap', '4', '2', 0, 1],
            ['shift_heatmap', '1', '1', 1, 1],
            ['shift_heatmap', '6', '2', 1, 1],
            ['shift_heatmap', '7', '3', 0, 1],
            ['shift_heatmap', '2', '1', 0, 1],
            ['shift_heatmap', '3', '1', 0, 1],
            ['shift_heatmap', '4', '1', 0, 1],
            ['indication', (string) $this->alpha, 'Alpha', 2, 3],
            ['indication', (string) $this->bravo, 'Bravo', 0, 2],
        ];
        sort($rows);

        return $rows;
    }

    /**
     * Cell => [primary hospitals, comparison hospitals]. A cell lists only the hospitals with a case on that side.
     *
     * @return array<string, array{list<int>, list<int>}>
     */
    private function expectedHospitals(): array
    {
        return [
            'gender.male' => [[101], [101, 103]],
            'gender.female' => [[101], [101]],
            'gender.other' => [[], [102]],
            'gender.unknown' => [[], [102]],
            'age_group.80_89' => [[101], [101, 103]],
            'age_group.40_49' => [[101], [101]],
            'age_group.unknown' => [[], [101, 102]],
            'age_group.0_17' => [[], [102]],
            'transport_time.under_10' => [[101], [101]],
            'transport_time.20_30' => [[101], [101]],
            'transport_time.over_60' => [[], [101]],
            'transport_time.10_20' => [[], [102]],
            'transport_time.unknown' => [[], [102]],
            'transport_time.30_40' => [[], [103]],
            'transport_type.1' => [[101], [101, 102]],
            'transport_type.2' => [[101], [101, 103]],
            'day_time_bucket.2' => [[101], [101, 102, 103]],
            'day_time_bucket.4' => [[101], [101]],
            'day_time_bucket.1' => [[], [101]],
            'day_time_bucket.3' => [[], [102]],
            'shift_bucket.1' => [[101], [101, 102, 103]],
            'shift_bucket.2' => [[101], [101]],
            'shift_bucket.3' => [[], [101]],
            'urgency.1' => [[101], [101, 102]],
            'urgency.2' => [[101], [101, 103]],
            'urgency.3' => [[], [101]],
            'day_time_heatmap.1.2' => [[101], [101]],
            'day_time_heatmap.6.4' => [[101], [101]],
            'day_time_heatmap.7.1' => [[], [101]],
            'day_time_heatmap.2.2' => [[], [102]],
            'day_time_heatmap.3.3' => [[], [102]],
            'day_time_heatmap.4.2' => [[], [103]],
            'shift_heatmap.1.1' => [[101], [101]],
            'shift_heatmap.6.2' => [[101], [101]],
            'shift_heatmap.7.3' => [[], [101]],
            'shift_heatmap.2.1' => [[], [102]],
            'shift_heatmap.3.1' => [[], [102]],
            'shift_heatmap.4.1' => [[], [103]],
            'indication.'.$this->alpha => [[101], [101, 102]],
            'indication.'.$this->bravo => [[], [102, 103]],
        ];
    }

    private function aggregate(bool $withHospitals): BenchmarkAggregationResult
    {
        return self::getContainer()->get(BenchmarkAggregationProvider::class)->aggregate(
            new StatisticsScopeCriteria([101]),
            new StatisticsPeriodBounds(new \DateTimeImmutable('2026-01-01 00:00:00')),
            StatisticsScopeCriteria::public(),
            new StatisticsPeriodBounds(null),
            withHospitals: $withHospitals,
        );
    }

    /**
     * @return list<array{string, string, ?string, int, int}>
     */
    private function rows(BenchmarkAggregationResult $result): array
    {
        $rows = array_map(
            static fn (BenchmarkDistributionRow $row): array => [$row->dimension, $row->bucketKey, $row->bucketLabel, $row->primaryCount, $row->comparisonCount],
            $result->distributionRows,
        );
        sort($rows);

        return $rows;
    }

    /**
     * The distribution cells of a hospital map ("<dimension>.<key>"), without the core count aliases.
     *
     * @param array<string, list<int>> $cells
     *
     * @return array<string, list<int>>
     */
    private function distributionCells(array $cells): array
    {
        $cells = array_filter($cells, static fn (string $cell): bool => str_contains($cell, '.'), \ARRAY_FILTER_USE_KEY);
        ksort($cells);

        return $cells;
    }
}
