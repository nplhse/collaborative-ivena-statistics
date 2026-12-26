<?php

declare(strict_types=1);

namespace App\Statistics\ClosureAnalytics\Application;

use App\Shared\Infrastructure\Doctrine\TableWriteVersion;
use App\Shared\Infrastructure\Monitoring\Metrics\MetricCatalog;
use App\Shared\Infrastructure\Monitoring\Metrics\OperationalMetrics;
use App\Statistics\ClosureAnalytics\Application\DTO\ClosureAnalyticsCriteria;
use App\Statistics\ClosureAnalytics\Application\DTO\ClosureAnalyticsResult;
use App\Statistics\ClosureAnalytics\Application\DTO\ClosureTimeBucket;
use App\Statistics\ClosureAnalytics\Application\DTO\ClosureTimeMetrics;
use App\Statistics\ClosureAnalytics\Infrastructure\Query\ClosureTemporalQuery;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * Keeps the overview analysis and the duration metrics of Closure Analytics per criteria (#2589): every result runs
 * the base CTEs of {@see \App\Statistics\ClosureAnalytics\Infrastructure\Query\ClosureTemporalSql} again, about ten
 * times for the analysis frame.
 *
 * The entries share the pool of {@see Volume\ClosureVolumeBurdenCache}, so every closure rebuild and every removal of
 * hospital data clears them too. The current month is part of the key, because the development series runs until it, and
 * so are the writes to the tables the names of the breakdowns come from, so a renamed entry shows at once (#3205).
 */
final readonly class ClosureOverviewCache
{
    /** 90 days, like {@see Volume\ClosureVolumeBurdenCache} (#3205). */
    private const int TTL_SECONDS = 90 * 86400;

    /** @var non-empty-list<string> */
    private const array NAME_TABLES = ['hospital', 'department', 'speciality'];

    public function __construct(
        private ClosureAnalyticsService $service,
        private ClosureTemporalQuery $temporalQuery,
        private ClockInterface $clock,
        private TableWriteVersion $tableWriteVersion,
        #[Autowire(service: 'cache.statistics.closure_volume')]
        private CacheInterface $cache,
        private ?OperationalMetrics $metrics = null,
    ) {
    }

    public function overview(ClosureAnalyticsCriteria $criteria): ClosureAnalyticsResult
    {
        $result = $this->get('closure_overview', $criteria, fn (): ClosureAnalyticsResult => $this->service->buildOverview($criteria));
        if (!$result instanceof ClosureAnalyticsResult) {
            throw new \LogicException('Cached closure overview has an unexpected type.');
        }

        return $result;
    }

    public function metrics(ClosureAnalyticsCriteria $criteria): ClosureTimeMetrics
    {
        $metrics = $this->get('closure_metrics', $criteria, fn (): ClosureTimeMetrics => $this->temporalQuery->fetchMetrics($criteria));
        if (!$metrics instanceof ClosureTimeMetrics) {
            throw new \LogicException('Cached closure metrics have an unexpected type.');
        }

        return $metrics;
    }

    /**
     * The closure duration per month or day, before {@see DTO\ClosureDevelopmentSeries} completes the axis.
     *
     * @return list<ClosureTimeBucket>
     */
    public function timeSeries(ClosureAnalyticsCriteria $criteria): array
    {
        /** @var list<ClosureTimeBucket> $series */
        $series = $this->get('closure_time_series', $criteria, fn (): array => $this->temporalQuery->fetchTimeSeries($criteria));

        return $series;
    }

    /**
     * @param \Closure(): (object|list<ClosureTimeBucket>) $compute
     */
    private function get(string $name, ClosureAnalyticsCriteria $criteria, \Closure $compute): mixed
    {
        // The criteria hold the permitted hospital scope, so a key never serves another scope.
        $key = $name.'.'.hash('xxh128', serialize([
            $criteria,
            $this->clock->now()->format('Y-m'),
            $this->tableWriteVersion->of(self::NAME_TABLES),
        ]));
        $miss = false;
        $value = $this->cache->get($key, function (ItemInterface $item) use ($compute, &$miss): object|array {
            $item->expiresAfter(self::TTL_SECONDS);
            $miss = true;

            return $compute();
        });
        $this->metrics?->count(MetricCatalog::STATISTICS_PROJECTION_CACHE, ['query' => $name, 'result' => $miss ? 'miss' : 'hit']);

        return $value;
    }
}
