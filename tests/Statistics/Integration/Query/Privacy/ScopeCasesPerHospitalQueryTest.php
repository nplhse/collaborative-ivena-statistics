<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Query\Privacy;

use App\Statistics\Infrastructure\Query\Privacy\ScopeCasesPerHospitalQuery;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * Fixture (id, hospital, state, dispatch area, location, tier, created_at):
 *   three cases from 2025-12-01 on and one case on 2025-11-30 23:59:59 that lies before the boundary.
 */
#[ResetDatabase]
final class ScopeCasesPerHospitalQueryTest extends KernelTestCase
{
    public function testGroupsCasesSinceTheBoundaryPerScopeAndHospital(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);
        $this->insertFixture($connection);
        $query = self::getContainer()->get(ScopeCasesPerHospitalQuery::class);
        $from = new \DateTimeImmutable('2025-12-01 00:00:00');

        self::assertSame(
            [
                [1 => [10 => 2], 2 => [20 => 1]],
                [3 => [10 => 2], 4 => [20 => 1]],
                [
                    ['location' => 1, 'tier' => 2, 'hospital' => 10, 'cases' => 2],
                    ['location' => 3, 'tier' => 3, 'hospital' => 20, 'cases' => 1],
                ],
            ],
            [
                $this->sorted($query->byState($from)),
                $this->sorted($query->byDispatchArea($from)),
                $this->sortedRows($query->byLocationAndTier($from)),
            ],
        );
    }

    public function testCachedResultsFollowAWriteToTheProjection(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        $this->insertFixture($connection);
        $query = self::getContainer()->get(ScopeCasesPerHospitalQuery::class);
        $from = new \DateTimeImmutable('2025-12-01 00:00:00');
        $before = $this->sorted($query->byState($from));

        $connection->executeStatement('UPDATE allocation_stats_projection SET created_at = :at WHERE id = 4', ['at' => '2025-12-02 08:00:00']);

        // Case 4 moves into the window: state 2 has two cases of hospital 20 instead of one.
        self::assertSame([[1 => [10 => 2], 2 => [20 => 1]], [1 => [10 => 2], 2 => [20 => 2]]], [$before, $this->sorted($query->byState($from))]);
    }

    public function testABoundaryWithTheSameFirstRowSharesTheCachedResult(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        $this->insertFixture($connection);
        $query = self::getContainer()->get(ScopeCasesPerHospitalQuery::class);
        $query->byState(new \DateTimeImmutable('2026-01-01 00:00:00'));
        $holder = self::getContainer()->get('doctrine.debug_data_holder');
        $holder->reset();

        // The first row since either boundary is case 2 (2026-03-15), so both select cases 2 and 3.
        $cases = $this->sorted($query->byState(new \DateTimeImmutable('2026-02-01 00:00:00')));
        $grouped = 0;
        foreach ($holder->getData() as $queries) {
            foreach ($queries as $sql) {
                $grouped += str_contains((string) $sql['sql'], 'GROUP BY') ? 1 : 0;
            }
        }

        self::assertSame([[1 => [10 => 1], 2 => [20 => 1]], 0], [$cases, $grouped]);
    }

    /**
     * @param array<int, array<int, int>> $cases
     *
     * @return array<int, array<int, int>>
     */
    private function sorted(array $cases): array
    {
        ksort($cases);
        foreach ($cases as &$byHospital) {
            ksort($byHospital);
        }

        return $cases;
    }

    /**
     * @param list<array{location: int, tier: int, hospital: int, cases: int}> $rows
     *
     * @return list<array{location: int, tier: int, hospital: int, cases: int}>
     */
    private function sortedRows(array $rows): array
    {
        usort($rows, static fn (array $a, array $b): int => $a['hospital'] <=> $b['hospital']);

        return $rows;
    }

    private function insertFixture(Connection $connection): void
    {
        $rows = [
            [1, 10, 1, 3, 1, 2, '2025-12-01 00:00:00'],
            [2, 10, 1, 3, 1, 2, '2026-03-15 08:00:00'],
            [3, 20, 2, 4, 3, 3, '2026-06-01 08:00:00'],
            [4, 20, 2, 4, 3, 3, '2025-11-30 23:59:59'],
        ];

        foreach ($rows as [$id, $hospitalId, $stateId, $dispatchAreaId, $locationCode, $tierCode, $createdAt]) {
            $created = new \DateTimeImmutable($createdAt);
            $connection->insert('allocation_stats_projection', [
                'id' => $id, 'import_id' => 1, 'hospital_id' => $hospitalId, 'state_id' => $stateId, 'dispatch_area_id' => $dispatchAreaId,
                'speciality_id' => 1, 'department_id' => 1, 'assignment_id' => 1,
                'created_at' => $createdAt, 'arrival_at' => $createdAt,
                'created_year' => (int) $created->format('Y'), 'created_quarter' => (int) ceil((int) $created->format('n') / 3),
                'created_month' => (int) $created->format('n'), 'created_week' => (int) $created->format('W'),
                'created_day' => (int) $created->format('j'), 'created_weekday' => (int) $created->format('N'), 'created_hour' => (int) $created->format('G'),
                'day_time_bucket_code' => 1, 'shift_bucket_code' => 1, 'transport_time_minutes' => 30, 'urgency_code' => 1,
                'hospital_location_code' => $locationCode, 'hospital_tier_code' => $tierCode,
            ]);
        }
    }
}
