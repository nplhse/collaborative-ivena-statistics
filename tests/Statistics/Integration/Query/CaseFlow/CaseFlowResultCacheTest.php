<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Query\CaseFlow;

use App\Allocation\Domain\Enum\HospitalSize;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Statistics\CaseFlow\Infrastructure\Query\CaseFlowDestinationStructureQuery;
use App\Statistics\CaseFlow\Infrastructure\Query\CaseFlowOriginDistributionQuery;
use App\Statistics\CaseFlow\Infrastructure\Query\CaseFlowRegionalMetricsQuery;
use App\Statistics\CaseFlow\Infrastructure\Query\CaseFlowTransportDistributionQuery;
use App\Statistics\CaseFlow\Infrastructure\Query\Dto\CaseFlowDestinationPoolRow;
use App\Statistics\GeographicMap\Infrastructure\Query\GeographicDestinationHospitalQuery;
use App\Tests\Statistics\Support\InsertsProjectionRowsTrait;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use Doctrine\DBAL\Connection;

/**
 * The regional metrics and the destination structure of Case Flow are cached until the projection or a hospital
 * changes (#2346), with the same numbers as without the cache.
 *
 * Fixture: dispatch areas North and South; hospital A (area North, size Large, full tier) and hospital B (area South,
 * size Small, basic tier). Five projection rows in March 2026, all in the public scope:
 *
 * | row | hospital | origin area | tier code |
 * |---|---|---|---|
 * | 1 | A | North | 3 |
 * | 2 | A | North | 3 |
 * | 3 | A | South | 3 |
 * | 4 | B | South | 1 |
 * | 5 | B | North | 1 |
 *
 * Regional cases (origin area = area of the hospital): rows 1, 2 and 4 = 3 of 5. Full tier: rows 1–3 = 3. Every row
 * has the default transport time of 20 minutes.
 */
final class CaseFlowResultCacheTest extends DatabaseKernelTestCase
{
    use InsertsProjectionRowsTrait;

    private const string FROM = '2026-01-01 00:00:00';

    private const string TO = '2026-04-01 00:00:00';

    private int $north;

    private int $south;

    private int $hospitalA;

    private int $hospitalB;

    public function testRegionalMetricsComeFromTheCacheUntilTheProjectionChanges(): void
    {
        $first = $this->regional();
        [$second, $aggregates] = $this->countingAggregates(fn (): array => $this->regional());
        $this->insertProjectionRow('2026-03-20 10:00:00', ['id' => 6, 'hospital_id' => $this->hospitalB, 'dispatch_area_id' => $this->south, 'hospital_tier_code' => 1]);
        $afterWrite = $this->regional();

        // [total, regional, full tier]; the sixth row is regional (South to B) and not full tier.
        self::assertSame([[5, 3, 3], [5, 3, 3], 0, [6, 4, 3]], [$first, $second, $aggregates, $afterWrite]);
    }

    public function testRegionalMetricsFollowAHospitalThatMovesToAnotherDispatchArea(): void
    {
        $first = $this->regional();
        // A moves to South: rows 1 and 2 (North to A) stop and row 3 (South to A) starts being regional; row 4 stays.
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE hospital SET dispatch_area_id = :south WHERE id = :id', ['south' => $this->south, 'id' => $this->hospitalA]);
        $afterMove = $this->regional();

        self::assertSame([[5, 3, 3], [5, 2, 3]], [$first, $afterMove]);
    }

    public function testDestinationStructureComesFromTheCacheAndFollowsAHospitalSizeChange(): void
    {
        $first = $this->bySize();
        [$second, $aggregates] = $this->countingAggregates(fn (): array => $this->bySize());
        self::getContainer()->get(Connection::class)->executeStatement("UPDATE hospital SET size = 'Large' WHERE id = :id", ['id' => $this->hospitalB]);
        $afterResize = $this->bySize();

        self::assertSame([['Large' => [3, 1], 'Small' => [2, 1]], ['Large' => [3, 1], 'Small' => [2, 1]], 0, ['Large' => [5, 2]]], [$first, $second, $aggregates, $afterResize]);
    }

    public function testTheTierGroupingIsCachedSeparately(): void
    {
        $first = $this->byTier();
        [$again, $aggregates] = $this->countingAggregates(fn (): array => $this->byTier());

        self::assertSame([['3' => [3, 1], '1' => [2, 1]], ['3' => [3, 1], '1' => [2, 1]], 0], [$first, $again, $aggregates]);
    }

    public function testOriginsComeFromTheCacheAndFollowARenamedDispatchArea(): void
    {
        $first = $this->origins();
        [$second, $aggregates] = $this->countingAggregates(fn (): array => $this->origins());
        self::getContainer()->get(Connection::class)->executeStatement("UPDATE dispatch_area SET name = 'Cache North renamed' WHERE id = :id", ['id' => $this->north]);
        $afterRename = $this->origins();

        // Origins North: rows 1, 2 and 5; South: rows 3 and 4.
        self::assertSame(
            [['Cache North' => 3, 'Cache South' => 2], ['Cache North' => 3, 'Cache South' => 2], 0, ['Cache North renamed' => 3, 'Cache South' => 2]],
            [$first, $second, $aggregates, $afterRename],
        );
    }

    public function testTheTransportTimeDistributionComesFromTheCache(): void
    {
        $distribution = fn (): array => array_map(
            static fn ($row): array => [$row->bucketKey, $row->caseCount],
            self::getContainer()->get(CaseFlowTransportDistributionQuery::class)->fetchTransportTime(new \DateTimeImmutable(self::FROM), new \DateTimeImmutable(self::TO), StatisticsScopeCriteria::public()),
        );

        $first = $distribution();
        [$second, $aggregates] = $this->countingAggregates($distribution);

        // Every fixture row has the default transport time of 20 minutes.
        self::assertSame([[['20_30', 5]], [['20_30', 5]], 0], [$first, $second, $aggregates]);
    }

    public function testDestinationHospitalsComeFromTheCacheAndFollowARenamedHospital(): void
    {
        $hospitals = fn (): array => array_map(
            static fn ($row): array => [$row->name, $row->caseCount],
            self::getContainer()->get(GeographicDestinationHospitalQuery::class)->fetch(new \DateTimeImmutable(self::FROM), new \DateTimeImmutable(self::TO), StatisticsScopeCriteria::public()),
        );

        $first = $hospitals();
        [$second, $aggregates] = $this->countingAggregates($hospitals);
        self::getContainer()->get(Connection::class)->executeStatement("UPDATE hospital SET name = 'Cache B renamed' WHERE id = :id", ['id' => $this->hospitalB]);
        $afterRename = $hospitals();

        self::assertSame([[['Cache A', 3], ['Cache B', 2]], [['Cache A', 3], ['Cache B', 2]], 0, [['Cache A', 3], ['Cache B renamed', 2]]], [$first, $second, $aggregates, $afterRename]);
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        self::bootKernel();
        $state = StateFactory::createOne();
        $this->north = (int) DispatchAreaFactory::createOne(['name' => 'Cache North', 'state' => $state])->getId();
        $this->south = (int) DispatchAreaFactory::createOne(['name' => 'Cache South', 'state' => $state])->getId();
        $this->hospitalA = (int) HospitalFactory::createOne(['name' => 'Cache A', 'state' => $state, 'dispatchArea' => DispatchAreaFactory::find($this->north), 'size' => HospitalSize::LARGE])->getId();
        $this->hospitalB = (int) HospitalFactory::createOne(['name' => 'Cache B', 'state' => $state, 'dispatchArea' => DispatchAreaFactory::find($this->south), 'size' => HospitalSize::SMALL])->getId();

        $rows = [
            [$this->hospitalA, $this->north, 3],
            [$this->hospitalA, $this->north, 3],
            [$this->hospitalA, $this->south, 3],
            [$this->hospitalB, $this->south, 1],
            [$this->hospitalB, $this->north, 1],
        ];
        foreach ($rows as $index => [$hospital, $area, $tier]) {
            $this->insertProjectionRow(sprintf('2026-03-%02d 10:00:00', $index + 1), [
                'hospital_id' => $hospital,
                'dispatch_area_id' => $area,
                'state_id' => (int) $state->getId(),
                'hospital_tier_code' => $tier,
            ]);
        }
    }

    /**
     * @return array{int, int, int}
     */
    private function regional(): array
    {
        $row = self::getContainer()->get(CaseFlowRegionalMetricsQuery::class)->fetch(
            new \DateTimeImmutable(self::FROM),
            new \DateTimeImmutable(self::TO),
            StatisticsScopeCriteria::public(),
        );

        return [$row->totalCases, $row->regionalCases, $row->fullTierCases];
    }

    /**
     * @return array<string, array{int, int}>
     */
    private function bySize(): array
    {
        return $this->pools(self::getContainer()->get(CaseFlowDestinationStructureQuery::class)->fetchBySize(
            new \DateTimeImmutable(self::FROM),
            new \DateTimeImmutable(self::TO),
            StatisticsScopeCriteria::public(),
        ));
    }

    /**
     * @return array<string, array{int, int}>
     */
    private function byTier(): array
    {
        return $this->pools(self::getContainer()->get(CaseFlowDestinationStructureQuery::class)->fetchByTier(
            new \DateTimeImmutable(self::FROM),
            new \DateTimeImmutable(self::TO),
            StatisticsScopeCriteria::public(),
        ));
    }

    /**
     * @return array<string, int> origin name => cases
     */
    private function origins(): array
    {
        $origins = [];
        foreach (self::getContainer()->get(CaseFlowOriginDistributionQuery::class)->fetch(new \DateTimeImmutable(self::FROM), new \DateTimeImmutable(self::TO), StatisticsScopeCriteria::public()) as $row) {
            $origins[$row->originName] = $row->caseCount;
        }

        return $origins;
    }

    /**
     * @param list<CaseFlowDestinationPoolRow> $rows
     *
     * @return array<string, array{int, int}> pool => [cases, hospitals]
     */
    private function pools(array $rows): array
    {
        $pools = [];
        foreach ($rows as $row) {
            $pools[$row->poolKey] = [$row->caseCount, $row->hospitalCount];
        }

        return $pools;
    }

    /**
     * Runs the call and counts the aggregate queries over the projection it sent; the cache lookup sends none.
     *
     * @template T
     *
     * @param \Closure(): T $call
     *
     * @return array{T, int}
     */
    private function countingAggregates(\Closure $call): array
    {
        $holder = self::getContainer()->get('doctrine.debug_data_holder');
        $holder->reset();

        $result = $call();

        $aggregates = 0;
        foreach ($holder->getData() as $queries) {
            foreach ($queries as $query) {
                $aggregates += str_contains((string) $query['sql'], 'FROM allocation_stats_projection asp') && str_contains((string) $query['sql'], 'COUNT(') ? 1 : 0;
            }
        }

        return [$result, $aggregates];
    }
}
