<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\GenericAnalysis;

use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Statistics\GenericAnalysis\Domain\DTO\AnalysisQuery;
use App\Statistics\GenericAnalysis\Domain\DTO\AnalysisResultRow;
use App\Statistics\GenericAnalysis\Infrastructure\Query\GenericAllocationAnalysisQuery;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use Doctrine\DBAL\Connection;

/**
 * Fixture: hospital 101 has three allocations in January (urgency 1, 1, 2; transport 10, 20 and 30 minutes) and
 * one in February (urgency 1, 15 minutes). Hospital 102 has one allocation in January that is outside the scope.
 *
 * Expected by hand: January urgency 1 = 2, January urgency 2 = 1, February urgency 1 = 1, grand total 4;
 * mean transport time January (10 + 20 + 30) / 3 = 20, February 15.
 */
final class GenericAllocationAnalysisQueryTest extends DatabaseKernelTestCase
{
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
        // Integer bucket values come back as floats (`normalizeBucketValue()` casts every non-string number).
        self::assertSame(
            [[1.0, 1.0, 2], [1.0, 2.0, 1], [2.0, 1.0, 1]],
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
        self::assertSame(1.0, $result->rows[0]->bucket);
        self::assertNull($result->rows[0]->series);
        self::assertSame(3, $result->rows[0]->metrics['count']);
        self::assertEqualsWithDelta(20.0, $result->rows[0]->metrics['mean_transport_time'], 0.001);
        self::assertSame(2.0, $result->rows[1]->bucket);
        self::assertEqualsWithDelta(15.0, $result->rows[1]->metrics['mean_transport_time'], 0.001);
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
