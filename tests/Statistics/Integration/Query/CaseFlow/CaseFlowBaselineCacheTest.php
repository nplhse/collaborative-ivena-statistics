<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Query\CaseFlow;

use App\Statistics\CaseFlow\Infrastructure\Query\CaseFlowBaselineQuery;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * The public baseline of Case Flow is cached until the projection changes (#581), with the same numbers. Fixture
 * (created_at, minutes to arrival, tier code):
 *
 * | id | created_at | minutes | tier |
 * |---|---|---|---|
 * | 1 | 2025-12-20 08:00 | 90 | 3 |
 * | 2 | 2026-02-01 08:00 | 10 | 3 |
 * | 3 | 2026-03-01 08:00 | 20 | 3 |
 * | 4 | 2026-04-01 08:00 | 40 | 1 |
 *
 * Period [2026-01-01, now): rows 2–4, mean 23.33 min, median 20 min, full tier 2 of 3 = 66.67 %.
 */
#[ResetDatabase]
final class CaseFlowBaselineCacheTest extends KernelTestCase
{
    private Connection $connection;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = self::getContainer()->get(Connection::class);
        $this->insertRow(1, '2025-12-20 08:00:00', 90, 3);
        $this->insertRow(2, '2026-02-01 08:00:00', 10, 3);
        $this->insertRow(3, '2026-03-01 08:00:00', 20, 3);
        $this->insertRow(4, '2026-04-01 08:00:00', 40, 1);
    }

    public function testARequestASecondLaterIsAnsweredFromTheCache(): void
    {
        $first = $this->baseline('2026-06-15 10:00:00');
        $holder = self::getContainer()->get('doctrine.debug_data_holder');
        $holder->reset();

        $second = $this->baseline('2026-06-15 10:00:01');

        self::assertSame([$first, 0], [$second, $this->aggregateQueries($holder->getData())]);
        self::assertEqualsWithDelta([23.333, 20.0, 66.667], array_values($first), 0.001);
    }

    public function testTheBaselineFollowsAWrite(): void
    {
        $this->baseline('2026-06-15 10:00:00');

        $this->insertRow(5, '2026-06-15 09:00:00', 30, 1);
        $after = $this->baseline('2026-06-15 10:00:01');

        // Rows 2–5: mean (10 + 20 + 40 + 30) / 4 = 25, median 25, full tier 2 of 4 = 50 %.
        self::assertEqualsWithDelta([25.0, 25.0, 50.0], array_values($after), 0.001);
    }

    /**
     * @return array{meanTransport: ?float, medianTransport: ?float, fullTierPercent: ?float}
     */
    private function baseline(string $now): array
    {
        return self::getContainer()->get(CaseFlowBaselineQuery::class)->fetchPublicBaseline(
            new \DateTimeImmutable('2026-01-01 00:00:00'),
            new \DateTimeImmutable($now),
        );
    }

    /**
     * @param array<string, list<array<string, mixed>>> $data
     */
    private function aggregateQueries(array $data): int
    {
        $count = 0;
        foreach ($data as $queries) {
            foreach ($queries as $query) {
                $count += str_contains((string) $query['sql'], 'PERCENTILE_CONT') ? 1 : 0;
            }
        }

        return $count;
    }

    private function insertRow(int $id, string $createdAt, int $minutes, int $tier): void
    {
        $created = new \DateTimeImmutable($createdAt);
        $this->connection->insert('allocation_stats_projection', [
            'id' => $id, 'import_id' => 1, 'hospital_id' => 7, 'state_id' => 1, 'dispatch_area_id' => 3,
            'speciality_id' => 1, 'department_id' => 1, 'assignment_id' => 1,
            'created_at' => $createdAt, 'arrival_at' => $created->modify(sprintf('+%d minutes', $minutes))->format('Y-m-d H:i:s'),
            'created_year' => (int) $created->format('Y'), 'created_quarter' => (int) ceil((int) $created->format('n') / 3),
            'created_month' => (int) $created->format('n'), 'created_week' => (int) $created->format('W'),
            'created_day' => (int) $created->format('j'), 'created_weekday' => (int) $created->format('N'), 'created_hour' => (int) $created->format('G'),
            'day_time_bucket_code' => 1, 'shift_bucket_code' => 1, 'transport_time_minutes' => $minutes, 'urgency_code' => 1,
            'hospital_location_code' => 1, 'hospital_tier_code' => $tier,
        ]);
    }
}
