<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\ClosureAnalytics\Application;

use App\Shared\Infrastructure\Doctrine\TableWriteVersion;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\DTO\StatisticsFilterPeriod;
use App\Statistics\Application\DTO\StatisticsFilterScope;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Statistics\Application\TimeSeries\TimeSeriesGrain;
use App\Statistics\ClosureAnalytics\Application\ClosureAnalyticsService;
use App\Statistics\ClosureAnalytics\Application\ClosureOverviewCache;
use App\Statistics\ClosureAnalytics\Application\DTO\ClosureAnalyticsCriteria;
use App\Statistics\ClosureAnalytics\Infrastructure\Query\ClosureTemporalQuery;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Contracts\Cache\CacheInterface;

final class ClosureOverviewCacheTest extends TestCase
{
    public function testAnOverviewEntryOfAnotherTypeIsAnError(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageIsOrContains('Cached closure overview has an unexpected type.');

        $this->cacheWithForeignEntry()->overview($this->criteria());
    }

    public function testAMetricsEntryOfAnotherTypeIsAnError(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageIsOrContains('Cached closure metrics have an unexpected type.');

        $this->cacheWithForeignEntry()->metrics($this->criteria());
    }

    public function testAnEntryStaysUntilANamedEntryChanges(): void
    {
        $clock = new MockClock('2026-12-01 12:00:00');
        $writes = 1;
        $calculations = 0;
        $names = $this->createStub(Connection::class);
        $names->method('fetchAssociative')->willReturnCallback(static function () use (&$writes): array {
            return ['committed_writes' => $writes];
        });
        $closures = $this->createStub(Connection::class);
        $closures->method('transactional')->willReturnCallback(static function () use (&$calculations): array {
            ++$calculations;

            return [];
        });
        $query = new ClosureTemporalQuery($closures);
        $cache = new ClosureOverviewCache(new ClosureAnalyticsService($query, $clock), $query, $clock, new TableWriteVersion($names), new ArrayAdapter(clock: $clock));

        $cache->metrics($this->criteria());
        $perCalculation = $calculations;
        $clock->modify('+30 days');
        $cache->metrics($this->criteria());
        $afterThirtyDays = $calculations;
        ++$writes;
        $cache->metrics($this->criteria());

        self::assertGreaterThan(0, $perCalculation);
        self::assertSame([$perCalculation, 2 * $perCalculation], [$afterThirtyDays, $calculations]);
    }

    /**
     * A pool that answers every key with an object of another type, as after a change of the cached classes.
     */
    private function cacheWithForeignEntry(): ClosureOverviewCache
    {
        $pool = new class implements CacheInterface {
            /**
             * @param array<string, mixed>|null $metadata
             */
            public function get(string $key, callable $callback, ?float $beta = null, ?array &$metadata = null): mixed
            {
                return new \stdClass();
            }

            public function delete(string $key): bool
            {
                return true;
            }
        };
        $clock = new MockClock('2026-12-17 12:00:00');
        $query = new ClosureTemporalQuery($this->createStub(Connection::class));

        return new ClosureOverviewCache(new ClosureAnalyticsService($query, $clock), $query, $clock, new TableWriteVersion($this->createStub(Connection::class)), $pool);
    }

    private function criteria(): ClosureAnalyticsCriteria
    {
        return new ClosureAnalyticsCriteria(
            new StatisticsScopeCriteria([1]),
            new StatisticsPeriodBounds(null, null),
            TimeSeriesGrain::Month,
            new StatisticsFilter(StatisticsFilterScope::Hospital, 1, null, StatisticsFilterPeriod::AllTime),
        );
    }
}
