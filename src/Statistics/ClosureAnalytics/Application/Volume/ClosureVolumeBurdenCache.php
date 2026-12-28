<?php

declare(strict_types=1);

namespace App\Statistics\ClosureAnalytics\Application\Volume;

use App\Shared\Infrastructure\Monitoring\Metrics\MetricCatalog;
use App\Shared\Infrastructure\Monitoring\Metrics\OperationalMetrics;
use App\Statistics\ClosureAnalytics\Application\DTO\ClosureAnalyticsCriteria;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * Keeps the overview burden per criteria and stratum, since one calculation can take seconds.
 * Every closure rebuild clears it. A deploy and the first day of a month compute the results again, because an open
 * period lags behind "now" until then.
 */
final readonly class ClosureVolumeBurdenCache
{
    /** 90 days, like the results of the projection (#3205): the results depend on imported data. */
    private const int TTL_SECONDS = 90 * 86400;

    public function __construct(
        private ClosureVolumeReadModel $readModel,
        #[Autowire(service: 'cache.statistics.closure_volume')]
        private CacheInterface&CacheItemPoolInterface $cache,
        private ?OperationalMetrics $metrics = null,
    ) {
    }

    public function burden(ClosureAnalyticsCriteria $criteria, ClosureVolumeStratum $stratum): ClosureVolumeBurdenView
    {
        // The criteria hold the permitted hospital scope, so a key never serves another scope.
        $key = 'burden.'.$stratum->value.'.'.hash('xxh128', serialize($criteria));
        $miss = false;
        $view = $this->cache->get($key, function (ItemInterface $item) use ($criteria, $stratum, &$miss): ClosureVolumeBurdenView {
            $item->expiresAfter(self::TTL_SECONDS);
            $miss = true;

            return $this->readModel->burden($criteria, $stratum);
        });
        $this->metrics?->count(MetricCatalog::STATISTICS_PROJECTION_CACHE, ['query' => 'closure_volume_burden', 'result' => $miss ? 'miss' : 'hit']);
        if (!$view instanceof ClosureVolumeBurdenView) {
            throw new \LogicException('Cached closure volume burden has an unexpected type.');
        }

        return $view;
    }

    public function clear(): void
    {
        $this->cache->clear();
    }
}
