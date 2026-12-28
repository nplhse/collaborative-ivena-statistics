<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Query\Privacy;

use App\Statistics\Application\DTO\StatisticsDrawerFilter;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Statistics\Application\Insights\InsightPopulationFilter;
use App\Statistics\Infrastructure\Query\Privacy\CasesPerHospitalQuery;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * Fixture, all in dispatch area 3 unless noted (hospital: cases):
 *   hospital 10: 3 cases in March 2024 (urgency 1, indication 500), 1 case in March 2025 (urgency 2)
 *   hospital 20: 2 cases in March 2024 (urgency 2, indication 500)
 *   hospital 30: 1 case in March 2024 (urgency 1, indication 600), dispatch area 4, location code 2
 */
#[ResetDatabase]
final class CasesPerHospitalQueryTest extends KernelTestCase
{
    /** @return iterable<string, array{StatisticsScopeCriteria, StatisticsPeriodBounds, ?StatisticsDrawerFilter, ?InsightPopulationFilter, array<int, int>}> */
    public static function results(): iterable
    {
        $allTime = new StatisticsPeriodBounds(null);
        $year2024 = new StatisticsPeriodBounds(new \DateTimeImmutable('2024-01-01'), new \DateTimeImmutable('2025-01-01'));

        yield 'public, all time' => [StatisticsScopeCriteria::public(), $allTime, null, null, [10 => 4, 20 => 2, 30 => 1]];
        yield 'period' => [StatisticsScopeCriteria::public(), $year2024, null, null, [10 => 3, 20 => 2, 30 => 1]];
        yield 'drawer urgency' => [StatisticsScopeCriteria::public(), $allTime, new StatisticsDrawerFilter(urgency: 1), null, [10 => 3, 30 => 1]];
        yield 'population' => [StatisticsScopeCriteria::public(), $allTime, null, InsightPopulationFilter::indications([500]), [10 => 3, 20 => 2]];
        yield 'empty population' => [StatisticsScopeCriteria::public(), $allTime, null, InsightPopulationFilter::indications([]), []];
        yield 'dispatch area' => [new StatisticsScopeCriteria(null, dispatchAreaId: 3), $allTime, null, null, [10 => 4, 20 => 2]];
        yield 'hospital ids' => [new StatisticsScopeCriteria([20, 30]), $allTime, null, null, [20 => 2, 30 => 1]];
        yield 'cohort location' => [new StatisticsScopeCriteria(null, locationCodes: [2]), $allTime, null, null, [30 => 1]];
    }

    /** @param array<int, int> $expected */
    #[DataProvider('results')]
    public function testCountsCasesPerHospitalUnderTheSameConditionsAsThePage(
        StatisticsScopeCriteria $scope,
        StatisticsPeriodBounds $period,
        ?StatisticsDrawerFilter $drawer,
        ?InsightPopulationFilter $population,
        array $expected,
    ): void {
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);
        $this->insertFixture($connection);
        $query = self::getContainer()->get(CasesPerHospitalQuery::class);
        self::assertInstanceOf(CasesPerHospitalQuery::class, $query);

        $actual = $query->fetch($scope, $period, $drawer, $population);
        ksort($actual);

        self::assertSame($expected, $actual);
    }

    /** @return iterable<string, array{StatisticsScopeCriteria, StatisticsPeriodBounds, ?StatisticsDrawerFilter, array<int, array{scope: int, all: int}>}> */
    public static function resultsWithAllAssignments(): iterable
    {
        $allTime = new StatisticsPeriodBounds(null);
        $year2024 = new StatisticsPeriodBounds(new \DateTimeImmutable('2024-01-01'), new \DateTimeImmutable('2025-01-01'));

        yield 'dispatch area' => [new StatisticsScopeCriteria(null, dispatchAreaId: 3), $allTime, null, [10 => ['scope' => 4, 'all' => 4], 20 => ['scope' => 2, 'all' => 2], 30 => ['scope' => 0, 'all' => 1]]];
        yield 'dispatch area with drawer' => [new StatisticsScopeCriteria(null, dispatchAreaId: 3), $allTime, new StatisticsDrawerFilter(urgency: 1), [10 => ['scope' => 3, 'all' => 3], 30 => ['scope' => 0, 'all' => 1]]];
        yield 'cohort location in 2024' => [new StatisticsScopeCriteria(null, locationCodes: [2]), $year2024, null, [10 => ['scope' => 0, 'all' => 3], 20 => ['scope' => 0, 'all' => 2], 30 => ['scope' => 1, 'all' => 1]]];
        yield 'hospital ids' => [new StatisticsScopeCriteria([20, 30]), $allTime, null, [10 => ['scope' => 0, 'all' => 4], 20 => ['scope' => 2, 'all' => 2], 30 => ['scope' => 1, 'all' => 1]]];
    }

    /** @param array<int, array{scope: int, all: int}> $expected */
    #[DataProvider('resultsWithAllAssignments')]
    public function testCountsTheScopeAndAllAssignmentsInOneRead(
        StatisticsScopeCriteria $scope,
        StatisticsPeriodBounds $period,
        ?StatisticsDrawerFilter $drawer,
        array $expected,
    ): void {
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);
        $this->insertFixture($connection);
        $query = self::getContainer()->get(CasesPerHospitalQuery::class);
        self::assertInstanceOf(CasesPerHospitalQuery::class, $query);

        $actual = $query->fetchWithAllAssignments($scope, $period, $drawer);
        ksort($actual);

        self::assertSame($expected, $actual);
    }

    public function testRequiredColumnOnlyCountsCasesWhereItIsSet(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);
        $this->insertFixture($connection);
        $query = self::getContainer()->get(CasesPerHospitalQuery::class);
        self::assertInstanceOf(CasesPerHospitalQuery::class, $query);

        // Hospital 10's case of March 2025 has no indication.
        $actual = $query->fetch(StatisticsScopeCriteria::public(), new StatisticsPeriodBounds(null), requiredColumn: 'indication_normalized_id');
        ksort($actual);

        self::assertSame([10 => 3, 20 => 2, 30 => 1], $actual);
    }

    public function testRejectsAColumnThatIsNotAPlainIdentifier(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);
        $query = self::getContainer()->get(CasesPerHospitalQuery::class);
        self::assertInstanceOf(CasesPerHospitalQuery::class, $query);

        $this->expectException(\InvalidArgumentException::class);

        $query->fetch(StatisticsScopeCriteria::public(), new StatisticsPeriodBounds(null), requiredColumn: 'id IS NOT NULL OR 1 = 1 --');
    }

    private function insertFixture(Connection $connection): void
    {
        $rows = [
            // id, hospital, dispatch area, location, created_at, urgency, indication
            [1, 10, 3, 1, '2024-03-01 08:00:00', 1, 500],
            [2, 10, 3, 1, '2024-03-02 08:00:00', 1, 500],
            [3, 10, 3, 1, '2024-03-03 08:00:00', 1, 500],
            [4, 10, 3, 1, '2025-03-01 08:00:00', 2, null],
            [5, 20, 3, 1, '2024-03-01 09:00:00', 2, 500],
            [6, 20, 3, 1, '2024-03-02 09:00:00', 2, 500],
            [7, 30, 4, 2, '2024-03-01 10:00:00', 1, 600],
        ];

        foreach ($rows as [$id, $hospitalId, $dispatchAreaId, $locationCode, $createdAt, $urgency, $indication]) {
            $created = new \DateTimeImmutable($createdAt);
            $connection->insert('allocation_stats_projection', [
                'id' => $id, 'import_id' => 1, 'hospital_id' => $hospitalId, 'state_id' => 1, 'dispatch_area_id' => $dispatchAreaId,
                'speciality_id' => 1, 'department_id' => 1, 'assignment_id' => 1,
                'created_at' => $createdAt, 'arrival_at' => $createdAt,
                'created_year' => (int) $created->format('Y'), 'created_quarter' => (int) ceil((int) $created->format('n') / 3),
                'created_month' => (int) $created->format('n'), 'created_week' => (int) $created->format('W'),
                'created_day' => (int) $created->format('j'), 'created_weekday' => (int) $created->format('N'), 'created_hour' => (int) $created->format('G'),
                'day_time_bucket_code' => 1, 'shift_bucket_code' => 1, 'transport_time_minutes' => 30, 'urgency_code' => $urgency,
                'hospital_location_code' => $locationCode, 'indication_normalized_id' => $indication,
            ]);
        }
    }
}
