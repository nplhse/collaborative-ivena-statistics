<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\GenericAnalysis;

use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Statistics\GenericAnalysis\Domain\DTO\AnalysisQuery;
use App\Statistics\GenericAnalysis\Domain\DTO\AnalysisResultRow;
use App\Statistics\GenericAnalysis\Infrastructure\Query\GenericAllocationAnalysisQuery;
use App\Tests\Statistics\Support\InsertsProjectionRowsTrait;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Fixture: hospital 101 has three allocations in January (urgency 1, 1, 2; transport 10, 20 and 30 minutes) and
 * one in February (urgency 1, 15 minutes). Hospital 102 has one allocation in January that is outside the scope.
 *
 * Expected by hand: January urgency 1 = 2, January urgency 2 = 1, February urgency 1 = 1, grand total 4;
 * mean transport time January (10 + 20 + 30) / 3 = 20, February 15.
 */
final class GenericAllocationAnalysisQueryTest extends DatabaseKernelTestCase
{
    use InsertsProjectionRowsTrait;

    private const int HOSPITAL = 101;
    private const int OTHER_HOSPITAL = 102;

    private int $nextProjectionId = 1;

    public function testCountsPerMonthAndUrgencyAddUpToTheGrandTotal(): void
    {
        self::bootKernel();
        $this->seedFixture();

        $result = $this->query()->execute(new AnalysisQuery(
            primaryDimensionKey: 'month',
            scopeCriteria: new StatisticsScopeCriteria([self::HOSPITAL]),
            periodBounds: new StatisticsPeriodBounds(null),
            seriesDimensionKey: 'urgency',
        ));

        self::assertSame(4, $result->grandTotal);
        self::assertSame(['count'], $result->metricKeys);
        // month and urgency_code are integer columns and stay integers (#2119).
        self::assertSame(
            [[1, 1, 2], [1, 2, 1], [2, 1, 1]],
            array_map(static fn (AnalysisResultRow $row): array => [$row->bucket, $row->series, $row->countValue()], $result->rows),
        );
    }

    public function testNumericMetricsArePerBucket(): void
    {
        self::bootKernel();
        $this->seedFixture();

        $result = $this->query()->execute(new AnalysisQuery(
            primaryDimensionKey: 'month',
            scopeCriteria: new StatisticsScopeCriteria([self::HOSPITAL]),
            periodBounds: new StatisticsPeriodBounds(null),
            metricKeys: ['count', 'mean_transport_time'],
        ));

        self::assertCount(2, $result->rows);
        self::assertSame(1, $result->rows[0]->bucket);
        self::assertNull($result->rows[0]->series);
        self::assertSame(3, $result->rows[0]->metrics['count']);
        self::assertEqualsWithDelta(20.0, $result->rows[0]->metrics['mean_transport_time'], 0.001);
        self::assertSame(2, $result->rows[1]->bucket);
        self::assertEqualsWithDelta(15.0, $result->rows[1]->metrics['mean_transport_time'], 0.001);
    }

    public function testChronologicalUnitsSeparateTheYearsAndWeeksUseTheIsoYear(): void
    {
        self::bootKernel();
        // Friday of week 53 of 2020, Monday of week 1 of 2025, and January 2025 and 2026.
        foreach (['2021-01-01', '2024-12-30', '2025-01-01', '2025-01-10', '2026-01-09'] as $day) {
            $this->allocation(self::HOSPITAL, $day.' 08:00:00', 1, 10);
        }

        self::assertSame([202053 => 1, 202501 => 2, 202502 => 1, 202602 => 1], $this->countsBy('calendar_week'));
        self::assertSame([202101 => 1, 202412 => 1, 202501 => 2, 202601 => 1], $this->countsBy('calendar_month'));
        self::assertSame([20211 => 1, 20244 => 1, 20251 => 2, 20261 => 1], $this->countsBy('calendar_quarter'));
        self::assertSame([1 => 4, 12 => 1], $this->countsBy('month'));
    }

    public function testCasesPerHospitalArePerBucketAndSeries(): void
    {
        self::bootKernel();
        $this->seedFixture();

        $rows = $this->query()->casesPerHospital(new AnalysisQuery(
            primaryDimensionKey: 'month',
            scopeCriteria: new StatisticsScopeCriteria([self::HOSPITAL, self::OTHER_HOSPITAL]),
            periodBounds: new StatisticsPeriodBounds(null),
        ));

        self::assertEqualsCanonicalizing([
            ['bucket' => 1, 'series' => null, 'hospitalId' => self::HOSPITAL, 'cases' => 3],
            ['bucket' => 1, 'series' => null, 'hospitalId' => self::OTHER_HOSPITAL, 'cases' => 1],
            ['bucket' => 2, 'series' => null, 'hospitalId' => self::HOSPITAL, 'cases' => 1],
        ], $rows);
    }

    /**
     * @return iterable<string, array{string, ?string, int}>
     */
    public static function axesWithUnknownValues(): iterable
    {
        yield 'every allocation has an urgency' => ['urgency', null, 8];
        yield 'no gender in 8' => ['gender', null, 7];
        yield 'no age in 3, 6 and 8, an age above 99 in 4' => ['age_group', null, 4];
        yield 'no transport time in 2 and 6, a negative one in 5' => ['transport_time_bucket', null, 5];
        yield 'age group and transport time are both known in 1 and 7 only' => ['age_group', 'transport_time_bucket', 2];
        yield 'ventilation is recorded in 1 and 7 only' => ['ventilation', null, 2];
    }

    /**
     * The data basis of core dimensions (#2868): eight allocations, some without a known value on an axis. The shown
     * rows add up to the evaluated allocations.
     */
    #[DataProvider('axesWithUnknownValues')]
    public function testTheDataBasisLeavesOutAllocationsWithoutAKnownValue(string $primary, ?string $series, int $included): void
    {
        self::bootKernel();
        $this->seedUnknownValues();
        $query = new AnalysisQuery($primary, new StatisticsScopeCriteria([self::HOSPITAL]), new StatisticsPeriodBounds(null), seriesDimensionKey: $series);

        self::assertSame([self::HOSPITAL => ['total' => 8, 'included' => $included, 'all' => 8]], $this->query()->dataBasis($query, false));
        self::assertSame($included, $this->query()->execute($query)->grandTotal);
    }

    public function testAClinicalFeatureWithoutAValueCountsAsNo(): void
    {
        self::bootKernel();
        $this->seedUnknownValues();
        $query = new AnalysisQuery('clinical_features', new StatisticsScopeCriteria([self::HOSPITAL]), new StatisticsPeriodBounds(null));

        self::assertSame([self::HOSPITAL => ['total' => 8, 'included' => 8, 'all' => 8]], $this->query()->dataBasis($query, false));
    }

    private function seedUnknownValues(): void
    {
        // Age, transport time in minutes, gender code, ventilated.
        foreach ([
            [30, 10, 1, true],
            [30, null, 1, null],
            [null, 10, 1, null],
            [105, 10, 1, null],
            [45, -5, 1, null],
            [null, null, 1, null],
            [45, 20, 1, false],
            [null, 20, null, null],
        ] as [$age, $minutes, $gender, $ventilated]) {
            $this->insertProjectionRow('2025-01-10 08:00:00', [
                'hospital_id' => self::HOSPITAL,
                'age' => $age,
                'transport_time_minutes' => $minutes,
                'gender_code' => $gender,
                'is_ventilated' => $ventilated,
            ]);
        }
    }

    public function testAnEmptyHospitalScopeGivesAnEmptyResult(): void
    {
        self::bootKernel();
        $this->seedFixture();

        $result = $this->query()->execute(new AnalysisQuery('month', new StatisticsScopeCriteria([]), new StatisticsPeriodBounds(null)));

        self::assertSame([], $result->rows);
        self::assertSame(0, $result->grandTotal);
        self::assertSame(['count'], $result->metricKeys);
    }

    public function testAnEmptyHospitalScopeHasNoCasesPerHospital(): void
    {
        self::bootKernel();
        $this->seedFixture();

        $rows = $this->query()->casesPerHospital(new AnalysisQuery('month', new StatisticsScopeCriteria([]), new StatisticsPeriodBounds(null)));

        self::assertSame([], $rows);
    }

    /**
     * @return array<array-key, int> bucket => cases, in the order of the query
     */
    private function countsBy(string $dimension): array
    {
        $result = $this->query()->execute(new AnalysisQuery($dimension, new StatisticsScopeCriteria([self::HOSPITAL]), new StatisticsPeriodBounds(null)));
        $counts = [];
        foreach ($result->rows as $row) {
            $counts[(string) $row->bucket] = $row->countValue();
        }

        return $counts;
    }

    private function query(): GenericAllocationAnalysisQuery
    {
        return self::getContainer()->get(GenericAllocationAnalysisQuery::class);
    }

    private function seedFixture(): void
    {
        $this->allocation(self::HOSPITAL, '2026-01-10 08:00:00', 1, 10);
        $this->allocation(self::HOSPITAL, '2026-01-20 08:00:00', 1, 20);
        $this->allocation(self::HOSPITAL, '2026-01-25 08:00:00', 2, 30);
        $this->allocation(self::HOSPITAL, '2026-02-05 08:00:00', 1, 15);
        $this->allocation(self::OTHER_HOSPITAL, '2026-01-15 08:00:00', 1, 10);
    }

    private function allocation(int $hospitalId, string $createdAt, int $urgencyCode, int $transportMinutes): void
    {
        $at = new \DateTimeImmutable($createdAt);
        $arrival = $at->modify(sprintf('+%d minutes', $transportMinutes));
        self::getContainer()->get(Connection::class)->insert('allocation_stats_projection', [
            'id' => $this->nextProjectionId++,
            'import_id' => 1,
            'hospital_id' => $hospitalId,
            'state_id' => 1,
            'dispatch_area_id' => 1,
            'speciality_id' => 1,
            'department_id' => 1,
            'assignment_id' => 1,
            'created_at' => $at->format('Y-m-d H:i:s'),
            'arrival_at' => $arrival->format('Y-m-d H:i:s'),
            'created_year' => (int) $at->format('Y'),
            'created_quarter' => intdiv((int) $at->format('n') - 1, 3) + 1,
            'created_month' => (int) $at->format('n'),
            'created_week' => (int) $at->format('W'),
            'created_day' => (int) $at->format('j'),
            'created_weekday' => (int) $at->format('N'),
            'created_hour' => (int) $at->format('G'),
            'day_time_bucket_code' => 1,
            'shift_bucket_code' => 1,
            'transport_time_minutes' => $transportMinutes,
            'urgency_code' => $urgencyCode,
        ]);
    }
}
