<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\ClosureAnalytics\Application;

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

        return new ClosureOverviewCache(new ClosureAnalyticsService($query, $clock), $query, $clock, $pool);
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
