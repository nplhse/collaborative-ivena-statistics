<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Query;

use App\Allocation\Application\Explore\Catalog\CatalogDimensionKey;
use App\Allocation\Infrastructure\Factory\IndicationNormalizedFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Query\Catalog\CatalogCoverageQuery;
use App\Shared\Infrastructure\Doctrine\TableWriteVersion;
use App\Shared\Infrastructure\Monitoring\Metrics\OperationalMetrics;
use App\Shared\Infrastructure\Monitoring\Sentry\SentryMonitoringSettings;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Statistics\Benchmarking\Application\Contract\BenchmarkAggregationProviderInterface;
use App\Statistics\ClosedDepartmentAssignments\Infrastructure\Query\ClosedDepartmentMetricsQuery;
use App\Statistics\ClosedDepartmentAssignments\Infrastructure\Query\ClosedDepartmentSliceQuery;
use App\Statistics\DataQuality\Infrastructure\Query\DataQualityHospitalAllocationCountsQuery;
use App\Statistics\Infrastructure\Query\Overview\GetOverviewDashboardMetricsQuery;
use App\Statistics\Infrastructure\Query\Overview\OverviewQueryCriteria;
use App\Statistics\Infrastructure\Query\Overview\OverviewSliceQuery;
use App\Statistics\Infrastructure\Query\Overview\OverviewTopEntitiesBatchQuery;
use App\Statistics\Infrastructure\Query\ProjectionDiagnosisQuery;
use App\Statistics\Infrastructure\Query\ProjectionResultCache;
use App\Statistics\Infrastructure\Query\SummarizedReport\TransportTimeProfileSliceQuery;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * Aggregates over the projection are cached until the projection changes (#1196), with the same numbers as without
 * the cache. Fixture: hospital 7, indication 5, four projection rows (`created_at`):
 *
 * | id | created_at |
 * |---|---|
 * | 1 | 2024-02-01 10:00 |
 * | 2 | 2025-01-10 08:00 |
 * | 3 | 2025-02-05 12:00 |
 * | 4 | 2025-03-20 18:00 |
 */
#[ResetDatabase]
final class ProjectionResultCacheTest extends KernelTestCase
{
    /** "Now" of the first request; the second request comes one second later. */
    private const string NOW = '2025-03-21 10:00:00';

    private Connection $connection;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = self::getContainer()->get(Connection::class);
        foreach (['2024-02-01 10:00:00', '2025-01-10 08:00:00', '2025-02-05 12:00:00', '2025-03-20 18:00:00'] as $index => $createdAt) {
            $this->insertRow($index + 1, $createdAt);
        }
    }

    /**
     * A second period after January and February 2025 (rows 2 and 3), and how often the result is computed for both.
     *
     * @return iterable<string, array{?string, ?string, int}>
     */
    public static function periods(): iterable
    {
        yield 'other bounds around the same rows' => ['2025-01-05', '2025-02-28 23:59:59', 1];
        yield 'January only' => ['2025-01-01', '2025-02-01', 2];
        yield 'February only' => ['2025-02-01', '2025-03-01', 2];
        yield 'open end' => ['2025-01-01', null, 2];
        yield 'open start' => [null, '2025-03-01', 2];
        yield 'end is exclusive' => ['2025-01-01', '2025-02-05 12:00:00', 2];
        yield 'no rows' => ['2025-04-01', null, 2];
    }

    #[DataProvider('periods')]
    public function testPeriodsWithTheSameRowsShareAResult(?string $from, ?string $toExclusive, int $expected): void
    {
        $computed = 0;
        $compute = static function (StatisticsPeriodBounds $period) use (&$computed): int {
            return ++$computed;
        };

        $this->cache()->get('test', $compute, [new StatisticsPeriodBounds(new \DateTimeImmutable('2025-01-01'), new \DateTimeImmutable('2025-03-01'))]);
        $this->cache()->get('test', $compute, [new StatisticsPeriodBounds($this->date($from), $this->date($toExclusive))]);

        self::assertSame($expected, $computed);
    }

    public function testPassesTheArgumentsUnchangedToTheComputation(): void
    {
        $arguments = [new StatisticsPeriodBounds(new \DateTimeImmutable('2025-01-01'), new \DateTimeImmutable(self::NOW)), [7], null];

        $received = $this->cache()->get('test', static fn (mixed ...$received): array => $received, $arguments);

        self::assertEquals($arguments, $received);
    }

    public function testAnotherArgumentIsAResultOfItsOwn(): void
    {
        $compute = static fn (array $hospitalIds, ?int $dispatchAreaId): string => json_encode([$hospitalIds, $dispatchAreaId], \JSON_THROW_ON_ERROR);

        $results = [
            $this->cache()->get('test', $compute, [[7], null]),
            $this->cache()->get('test', $compute, [[7], 3]),
            $this->cache()->get('test', $compute, [[8], 3]),
        ];

        self::assertSame(['[[7],null]', '[[7],3]', '[[8],3]'], $results);
    }

    public function testComputesOnceUntilTheProjectionChanges(): void
    {
        $computed = 0;
        $compute = static function (string $argument) use (&$computed): int {
            return ++$computed;
        };

        $this->cache()->get('test', $compute, ['a']);
        $this->cache()->get('test', $compute, ['a']);
        $this->insertRow(5, '2025-03-21 09:00:00');
        $this->cache()->get('test', $compute, ['a']);

        self::assertSame(2, $computed);
    }

    public function testDashboardMetricsKeepTheirNumbersAndFollowAWrite(): void
    {
        $query = self::getContainer()->get(GetOverviewDashboardMetricsQuery::class);
        $criteria = fn (string $now): OverviewQueryCriteria => new OverviewQueryCriteria(new \DateTimeImmutable('2025-01-01'), new \DateTimeImmutable($now), [7]);

        $first = $query($criteria(self::NOW))->scopedTotal;
        [$secondLater, $aggregatesOfSecond] = $this->countingAggregates(static fn (): int => $query($criteria('2025-03-21 10:00:01'))->scopedTotal);
        $this->insertRow(5, '2025-03-21 09:00:00');
        $afterWrite = $query($criteria('2025-03-21 10:00:02'))->scopedTotal;

        // Rows 2, 3 and 4 are in [2025-01-01, now); the request a second later is answered from the cache.
        self::assertSame([3, 3, 0, 4], [$first, $secondLater, $aggregatesOfSecond, $afterWrite]);
    }

    public function testSelfBenchmarkKeepsItsNumbersAndFollowsAWrite(): void
    {
        $provider = self::getContainer()->get(BenchmarkAggregationProviderInterface::class);
        $scope = new StatisticsScopeCriteria([7]);
        $totals = static function (string $now, string $yearBefore) use ($provider, $scope): array {
            $result = $provider->aggregateForOverview(
                $scope,
                new StatisticsPeriodBounds(new \DateTimeImmutable('2025-01-01'), new \DateTimeImmutable($now)),
                $scope,
                new StatisticsPeriodBounds(new \DateTimeImmutable('2024-01-01'), new \DateTimeImmutable($yearBefore)),
            );

            return [$result->primary->total, $result->comparison->total];
        };

        $first = $totals(self::NOW, '2024-03-21 10:00:00');
        [$secondLater, $aggregatesOfSecond] = $this->countingAggregates(static fn (): array => $totals('2025-03-21 10:00:01', '2024-03-21 10:00:01'));
        $this->insertRow(5, '2025-03-21 09:00:00');
        $afterWrite = $totals('2025-03-21 10:00:02', '2024-03-21 10:00:02');

        // Primary: rows 2, 3 and 4; comparison (2024 until the same day): row 1.
        self::assertSame([[3, 1], [3, 1], 0, [4, 1]], [$first, $secondLater, $aggregatesOfSecond, $afterWrite]);
    }

    public function testBenchmarkReportKeepsItsNumbersAndFollowsAWrite(): void
    {
        $provider = self::getContainer()->get(BenchmarkAggregationProviderInterface::class);
        $totals = static function (string $now) use ($provider): array {
            $result = $provider->aggregate(
                new StatisticsScopeCriteria([7]),
                new StatisticsPeriodBounds(new \DateTimeImmutable('2025-01-01'), new \DateTimeImmutable($now)),
                StatisticsScopeCriteria::public(),
                new StatisticsPeriodBounds(null),
            );

            return [$result->primary->total, $result->comparison->total];
        };

        $first = $totals(self::NOW);
        [$secondLater, $aggregatesOfSecond] = $this->countingAggregates(static fn (): array => $totals('2025-03-21 10:00:01'));
        $this->insertRow(5, '2025-03-21 09:00:00');
        $afterWrite = $totals('2025-03-21 10:00:02');

        // Primary: rows 2, 3 and 4 of hospital 7 since 2025; comparison: all rows of all time (#2316).
        self::assertSame([[3, 4], [3, 4], 0, [4, 5]], [$first, $secondLater, $aggregatesOfSecond, $afterWrite]);
    }

    public function testARenamedIndicationShowsAtOnceInBothBenchmarks(): void
    {
        $provider = self::getContainer()->get(BenchmarkAggregationProviderInterface::class);
        $indicationId = (int) IndicationNormalizedFactory::createOne(['name' => 'Old name'])->getId();
        $this->insertRow(5, '2025-03-21 09:00:00', $indicationId);
        $scope = new StatisticsScopeCriteria([7]);
        $period = new StatisticsPeriodBounds(null);
        $labels = static fn (): string => serialize([
            $provider->aggregate($scope, $period, $scope, $period)->distributionRows,
            $provider->aggregateForOverview($scope, $period, $scope, $period)->distributionRows,
        ]);

        $before = $labels();
        $this->connection->executeStatement("UPDATE indication_normalized SET name = 'New name' WHERE id = ?", [$indicationId]);
        $after = $labels();

        // One label per benchmark.
        self::assertSame([2, 0], [substr_count($before, 'Old name'), substr_count($before, 'New name')]);
        self::assertSame([0, 2], [substr_count($after, 'Old name'), substr_count($after, 'New name')]);
    }

    /**
     * @return iterable<string, array{\Closure(ContainerInterface, StatisticsPeriodBounds): mixed}>
     */
    public static function cachedQueries(): iterable
    {
        $scope = new StatisticsScopeCriteria([7]);
        $criteria = static fn (StatisticsPeriodBounds $period): OverviewQueryCriteria => OverviewQueryCriteria::fromPeriodBounds($period, [7]);

        yield 'overview charts' => [static fn (ContainerInterface $c, StatisticsPeriodBounds $period): mixed => $c->get(OverviewSliceQuery::class)($criteria($period))];
        yield 'overview top lists' => [static fn (ContainerInterface $c, StatisticsPeriodBounds $period): mixed => $c->get(OverviewTopEntitiesBatchQuery::class)($criteria($period), 5)];
        yield 'closed department key figures' => [static fn (ContainerInterface $c, StatisticsPeriodBounds $period): mixed => $c->get(ClosedDepartmentMetricsQuery::class)->fetchKpis($period->from, $period->toExclusive, $scope)];
        yield 'closed department metrics' => [static fn (ContainerInterface $c, StatisticsPeriodBounds $period): mixed => $c->get(ClosedDepartmentMetricsQuery::class)->fetch($period->from, $period->toExclusive, $scope)];
        yield 'closed department charts' => [static fn (ContainerInterface $c, StatisticsPeriodBounds $period): mixed => $c->get(ClosedDepartmentSliceQuery::class)->fetchSummary($period->from, $period->toExclusive, $scope)];
        yield 'closed department rankings' => [static fn (ContainerInterface $c, StatisticsPeriodBounds $period): mixed => $c->get(ClosedDepartmentSliceQuery::class)->fetchRankings($period->from, $period->toExclusive, $scope)];
        yield 'top diagnoses' => [static fn (ContainerInterface $c, StatisticsPeriodBounds $period): mixed => $c->get(ProjectionDiagnosisQuery::class)->fetchTopDiagnosisAggregates($period->from, $period->toExclusive, [7], 5)];
        yield 'cases per hospital of the data quality' => [static fn (ContainerInterface $c, StatisticsPeriodBounds $period): mixed => $c->get(DataQualityHospitalAllocationCountsQuery::class)->fetch(null, $period, $scope)];
        yield 'transport time profile' => [static fn (ContainerInterface $c, StatisticsPeriodBounds $period): mixed => $c->get(TransportTimeProfileSliceQuery::class)->fetch($scope, $period)];
    }

    /**
     * @param \Closure(ContainerInterface, StatisticsPeriodBounds): mixed $query
     */
    #[DataProvider('cachedQueries')]
    public function testAQueryReadsTheProjectionAgainOnlyAfterAWrite(\Closure $query): void
    {
        $result = static fn (string $now): string => serialize($query(self::getContainer(), new StatisticsPeriodBounds(new \DateTimeImmutable('2025-01-01'), new \DateTimeImmutable($now))));

        $first = $result(self::NOW);
        [$secondLater, $aggregatesOfSecond] = $this->countingAggregates(static fn (): string => $result('2025-03-21 10:00:01'));
        $this->insertRow(5, '2025-03-21 09:00:00');
        $afterWrite = $result('2025-03-21 10:00:02');

        self::assertSame([$first, 0], [$secondLater, $aggregatesOfSecond]);
        self::assertNotSame($first, $afterWrite);
    }

    public function testChartsWithTheirHospitalsAreAResultOfTheirOwn(): void
    {
        $query = self::getContainer()->get(OverviewSliceQuery::class);
        $criteria = new OverviewQueryCriteria(null, null, [7]);

        $hospitals = [$query($criteria)->hospitalsByCell, $query($criteria, true)->hospitalsByCell['time_series.2025-01'] ?? null];

        self::assertSame([[], [7]], $hospitals);
    }

    public function testARenamedSpecialityShowsAtOnceInTheTopListsAndRankings(): void
    {
        $speciality = SpecialityFactory::createOne(['name' => 'Old name', 'createdBy' => UserFactory::createOne()]);
        $this->connection->executeStatement('UPDATE allocation_stats_projection SET speciality_id = ?', [(int) $speciality->getId()]);
        $names = static fn (): array => [
            self::getContainer()->get(OverviewTopEntitiesBatchQuery::class)(new OverviewQueryCriteria(null, null, [7]), 5)[OverviewTopEntitiesBatchQuery::DIMENSION_SPECIALITY][0]['label'],
            self::getContainer()->get(ClosedDepartmentSliceQuery::class)->fetchRankings(null, null, new StatisticsScopeCriteria([7]))->specialities[0]['name'],
        ];

        $before = $names();
        $this->connection->executeStatement("UPDATE speciality SET name = 'New name' WHERE id = ?", [(int) $speciality->getId()]);

        self::assertSame([['Old name', 'Old name'], ['New name', 'New name']], [$before, $names()]);
    }

    public function testAResultOutlivesTheUsualTimeBetweenTwoImports(): void
    {
        $clock = new MockClock(self::NOW);
        $cache = new ProjectionResultCache($this->connection, self::getContainer()->get(TableWriteVersion::class), new ArrayAdapter(clock: $clock));
        $computed = 0;
        $compute = static function (string $argument) use (&$computed): int {
            return ++$computed;
        };

        $cache->get('test', $compute, ['a']);
        $clock->modify('+60 days');
        $cache->get('test', $compute, ['a']);

        self::assertSame(1, $computed);
    }

    public function testSelfBenchmarkOfTwoEmptyScopesReadsNothing(): void
    {
        $provider = self::getContainer()->get(BenchmarkAggregationProviderInterface::class);
        $empty = new StatisticsScopeCriteria([]);
        $period = new StatisticsPeriodBounds(new \DateTimeImmutable('2025-01-01'), new \DateTimeImmutable(self::NOW));

        [$result, $aggregates] = $this->countingAggregates(static fn () => $provider->aggregateForOverview($empty, $period, $empty, $period));

        self::assertSame([0, 0, 0], [$result->primary->total, $result->comparison->total, $aggregates]);
    }

    public function testIndicationCoverageKeepsItsNumbersAndFollowsAWrite(): void
    {
        $query = self::getContainer()->get(CatalogCoverageQuery::class);
        $counts = static function () use ($query): array {
            $coverage = $query->forDimension(CatalogDimensionKey::Indication, 5);

            return [$coverage->allocationCount, $coverage->totalAllocationCount];
        };

        $first = $counts();
        [$second, $aggregatesOfSecond] = $this->countingAggregates($counts);
        $this->insertRow(5, '2025-03-21 09:00:00', indicationId: 6);
        $afterWrite = $counts();

        // Four rows of indication 5 out of four; then a fifth row of another indication.
        self::assertSame([[4, 4], [4, 4], 0, [4, 5]], [$first, $second, $aggregatesOfSecond, $afterWrite]);
    }

    public function testCountsHitsAndMissesByTheQueryNameBeforeTheDot(): void
    {
        $sent = [];
        $cache = new ProjectionResultCache(
            $this->connection,
            self::getContainer()->get(TableWriteVersion::class),
            new ArrayAdapter(),
            new OperationalMetrics(
                new SentryMonitoringSettings('https://key@o1.ingest.de.sentry.io/2'),
                new NullLogger(),
                static function (string $type, string $name, int|float $value, array $attributes) use (&$sent): void {
                    $sent[] = $attributes;
                },
            ),
        );

        $cache->get('scope_cases.state', static fn (string $argument): int => 1, ['a']);
        $cache->get('scope_cases.state', static fn (string $argument): int => 1, ['a']);

        self::assertSame([['query' => 'scope_cases', 'result' => 'miss'], ['query' => 'scope_cases', 'result' => 'hit']], $sent);
    }

    private function cache(): ProjectionResultCache
    {
        return self::getContainer()->get(ProjectionResultCache::class);
    }

    /**
     * Runs the call and counts the aggregate queries over the projection it sent (`COUNT(` in the statement); the
     * cache lookup itself (write version, first and last row of a period) sends none.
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
                $aggregates += str_contains((string) $query['sql'], 'FROM allocation_stats_projection') && str_contains((string) $query['sql'], 'COUNT(') ? 1 : 0;
            }
        }

        return [$result, $aggregates];
    }

    private function date(?string $value): ?\DateTimeImmutable
    {
        return null === $value ? null : new \DateTimeImmutable($value);
    }

    private function insertRow(int $id, string $createdAt, int $indicationId = 5): void
    {
        $at = new \DateTimeImmutable($createdAt);
        $this->connection->executeStatement(<<<'SQL'
            INSERT INTO allocation_stats_projection (
                id, import_id, hospital_id, state_id, dispatch_area_id,
                speciality_id, department_id, assignment_id, indication_normalized_id,
                created_at, arrival_at,
                created_year, created_quarter, created_month, created_week, created_day, created_weekday, created_hour,
                day_time_bucket_code, shift_bucket_code, transport_time_minutes, urgency_code, age, department_was_closed
            ) VALUES (
                :id, 1, 7, 1, 3,
                1, 1, 1, :indication,
                :created_at, :created_at,
                :year, :quarter, :month, :week, :day, :weekday, :hour,
                1, 1, 30, 1, 40, TRUE
            )
            SQL, [
            'id' => $id,
            'indication' => $indicationId,
            'created_at' => $createdAt,
            'year' => (int) $at->format('Y'),
            'quarter' => intdiv((int) $at->format('n') - 1, 3) + 1,
            'month' => (int) $at->format('n'),
            'week' => (int) $at->format('W'),
            'day' => (int) $at->format('j'),
            'weekday' => (int) $at->format('N'),
            'hour' => (int) $at->format('G'),
        ]);
    }
}
