<?php

declare(strict_types=1);

namespace App\Statistics\CaseFlow\Application;

use App\Shared\Application\DateTime\DurationClockInterface;
use App\Shared\Infrastructure\Doctrine\TableWriteVersion;
use App\Statistics\Application\DTO\StatisticsFilterPeriod;
use App\Statistics\Application\DTO\StatisticsFilterScope;
use App\Statistics\Application\StatisticsFilterFactory;
use App\Statistics\Application\StatisticsQueryKeys;
use App\Statistics\UI\Http\Controller\StatisticsFilterInputFactory;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Fills the Case Flow result cache after the projection changed (#2346), so the first visitor of the public view
 * does not pay for the queries over the whole projection (3.1 s for the last 12 months, 4.6 s for all time on
 * 2.1 M rows).
 *
 * Warmed is the public scope in the default period (last 12 months) and over all time. Its results do not depend on
 * the viewer, so every user shares them. The dashboard is built through the same criteria factory and service as
 * the page, so the cache keys match. Other scopes are cheaper (a participant's default takes about 1 s cold) and stay
 * lazy.
 *
 * The run stops when the projection changes again, because that change makes new keys and queues the next run.
 */
final readonly class CaseFlowCacheWarmer
{
    /** @var list<StatisticsFilterPeriod> */
    private const array PERIODS = [StatisticsFilterPeriod::Last12Months, StatisticsFilterPeriod::AllTime];

    public function __construct(
        private StatisticsFilterInputFactory $filterInputFactory,
        private StatisticsFilterFactory $filterFactory,
        private CaseFlowCriteriaFactory $criteriaFactory,
        private CaseFlowDashboardService $dashboardService,
        private TableWriteVersion $tableWriteVersion,
        private DurationClockInterface $durationClock,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param string|null $version the projection write version to warm for; null for the current one. A run stops as
     *                             soon as the projection is at another version.
     *
     * @return int the number of views built, including those already in the cache
     *
     * @psalm-suppress PossiblyUnusedReturnValue Production callers ignore the result; tests assert it.
     */
    public function warm(?string $version = null): int
    {
        $started = $this->durationClock->start();
        $version ??= $this->tableWriteVersion->of(['allocation_stats_projection']);

        $built = 0;
        $stopped = false;
        foreach (self::PERIODS as $period) {
            if ($this->tableWriteVersion->of(['allocation_stats_projection']) !== $version) {
                $stopped = true;
                break;
            }

            // The page request of the view, read by the same factories as the controller.
            $request = new Request([
                StatisticsQueryKeys::SCOPE => StatisticsFilterScope::Public->value,
                StatisticsQueryKeys::PERIOD => $period->value,
            ]);
            $filter = $this->filterFactory->createFromInput($this->filterInputFactory->fromQuery($request->query, null), null);
            // The cached queries do not depend on the viewer; [] is the anonymous viewer, whose pins carry no figures.
            $this->dashboardService->build($this->criteriaFactory->create(null, $filter, $request), []);
            ++$built;
        }

        $this->logger->info('case_flow_cache.warmed', [
            'built' => $built,
            'stopped_for_projection_change' => $stopped,
            'duration_ms' => $this->durationClock->elapsedMilliseconds($started),
            'memory_peak_mb' => round(memory_get_peak_usage(true) / 1_048_576, 1),
        ]);

        return $built;
    }
}
