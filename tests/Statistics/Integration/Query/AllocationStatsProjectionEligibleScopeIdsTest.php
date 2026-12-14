<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Query;

use App\Statistics\Infrastructure\Query\AllocationStatsProjectionScopeQuery;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * States and dispatch areas with rows of at least N distinct hospitals (#1193). The skip scan must return what the
 * former `GROUP BY … HAVING COUNT(DISTINCT hospital_id) >= N` returned; both are checked on the same rows.
 *
 * Rows (hospital → state / dispatch area):
 *
 * | hospital | state | dispatch area | rows |
 * |---|---|---|---|
 * | 10 | 1 | 21 | 3 |
 * | 11 | 1 | 21 | 1 |
 * | 12 | 1 | 21 | 1 |
 * | 10 | 2 | 22 | 1 |
 * | 13 | 2 | 22 | 1 |
 * | 14 | 3 | 23 | 4 |
 *
 * Distinct hospitals: state 1 / area 21 → 3, state 2 / area 22 → 2, state 3 / area 23 → 1. The rows of hospital 10
 * and 14 count once per scope.
 */
#[ResetDatabase]
final class AllocationStatsProjectionEligibleScopeIdsTest extends KernelTestCase
{
    private const array ROWS = [
        [10, 1, 21], [10, 1, 21], [10, 1, 21],
        [11, 1, 21],
        [12, 1, 21],
        [10, 2, 22],
        [13, 2, 22],
        [14, 3, 23], [14, 3, 23], [14, 3, 23], [14, 3, 23],
    ];

    /**
     * @return iterable<string, array{int, list<int>, list<int>}>
     */
    public static function minimumProvider(): iterable
    {
        yield 'privacy minimum 3' => [3, [1], [21]];
        yield 'minimum 2' => [2, [1, 2], [21, 22]];
        yield 'minimum 1' => [1, [1, 2, 3], [21, 22, 23]];
        yield 'minimum above every scope' => [4, [], []];
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function minimums(): iterable
    {
        foreach (self::minimumProvider() as $name => [$minimum]) {
            yield $name => [$minimum];
        }
    }

    /**
     * @param list<int> $expectedStateIds
     * @param list<int> $expectedDispatchAreaIds
     */
    #[DataProvider('minimumProvider')]
    public function testReturnsTheScopesWithEnoughDistinctHospitals(int $minimum, array $expectedStateIds, array $expectedDispatchAreaIds): void
    {
        $this->insertRows();
        $query = self::getContainer()->get(AllocationStatsProjectionScopeQuery::class);

        $stateIds = $query->stateIdsWithAtLeastDistinctHospitals($minimum);
        $dispatchAreaIds = $query->dispatchAreaIdsWithAtLeastDistinctHospitals($minimum);

        self::assertSame([$expectedStateIds, $expectedDispatchAreaIds], [$stateIds, $dispatchAreaIds]);
    }

    #[DataProvider('minimums')]
    public function testMatchesTheFormerGroupByQuery(int $minimum): void
    {
        $this->insertRows();
        $query = self::getContainer()->get(AllocationStatsProjectionScopeQuery::class);

        $stateIds = $query->stateIdsWithAtLeastDistinctHospitals($minimum);
        $dispatchAreaIds = $query->dispatchAreaIdsWithAtLeastDistinctHospitals($minimum);

        self::assertSame(
            [$this->formerGroupBy('state_id', $minimum), $this->formerGroupBy('dispatch_area_id', $minimum)],
            [$stateIds, $dispatchAreaIds],
        );
    }

    public function testAnEmptyProjectionHasNoScopes(): void
    {
        self::bootKernel();
        $query = self::getContainer()->get(AllocationStatsProjectionScopeQuery::class);

        $stateIds = $query->stateIdsWithAtLeastDistinctHospitals(1);
        $dispatchAreaIds = $query->dispatchAreaIdsWithAtLeastDistinctHospitals(1);

        self::assertSame([[], []], [$stateIds, $dispatchAreaIds]);
    }

    private function insertRows(): void
    {
        self::bootKernel();
        $connection = self::getContainer()->get(Connection::class);
        foreach (self::ROWS as $index => [$hospitalId, $stateId, $dispatchAreaId]) {
            $connection->executeStatement(<<<'SQL'
                INSERT INTO allocation_stats_projection (
                    id, import_id, hospital_id, state_id, dispatch_area_id,
                    speciality_id, department_id, assignment_id,
                    created_at, arrival_at,
                    created_year, created_quarter, created_month, created_week, created_day, created_weekday, created_hour,
                    day_time_bucket_code, shift_bucket_code, transport_time_minutes, urgency_code
                ) VALUES (
                    :id, 1, :hospital_id, :state_id, :dispatch_area_id,
                    1, 1, 1,
                    '2024-03-01 08:00:00', '2024-03-01 08:30:00',
                    2024, 1, 3, 9, 1, 5, 8,
                    1, 1, 30, 1
                )
                SQL, ['id' => $index + 1, 'hospital_id' => $hospitalId, 'state_id' => $stateId, 'dispatch_area_id' => $dispatchAreaId]);
        }
    }

    /**
     * The query before #1193, as the reference.
     *
     * @param 'state_id'|'dispatch_area_id' $column
     *
     * @return list<int>
     */
    private function formerGroupBy(string $column, int $minimum): array
    {
        $rows = self::getContainer()->get(Connection::class)->fetchFirstColumn(
            "SELECT {$column} FROM allocation_stats_projection GROUP BY {$column} HAVING COUNT(DISTINCT hospital_id) >= :min ORDER BY {$column}",
            ['min' => $minimum],
        );

        return array_map(static fn (mixed $id): int => (int) $id, $rows);
    }
}
