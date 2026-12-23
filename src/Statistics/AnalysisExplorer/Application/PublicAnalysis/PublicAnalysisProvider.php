<?php

declare(strict_types=1);

namespace App\Statistics\AnalysisExplorer\Application\PublicAnalysis;

use App\Statistics\AnalysisExplorer\Application\AnalysisExecution;
use App\Statistics\AnalysisExplorer\Application\ExplorerAnalysisSummaryFactory;
use App\Statistics\AnalysisExplorer\Application\ExplorerConfigMapper;
use App\Statistics\AnalysisExplorer\Domain\AnalysisViewConfig;
use App\Statistics\AnalysisExplorer\Domain\Exception\InvalidExplorerConfigException;
use App\Statistics\Application\DTO\StatisticsFilterPeriod;
use App\Statistics\Domain\Entity\SavedExplorerView;
use App\Statistics\Infrastructure\Repository\SavedExplorerViewRepository;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Translation\LocaleSwitcher;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * Saved explorer views for public pages (#1801, ADR 060). Results are always computed as a guest and stored until the
 * weekly refresh, so every visitor sees the same numbers, administrators included.
 */
#[Autoconfigure(public: true)] // Only for the tests, until the statistics block uses the service (#1801, step 2).
final readonly class PublicAnalysisProvider
{
    /** One day longer than the weekly rhythm: a result does not expire before the refresh replaces it. */
    private const int CACHE_TTL_SECONDS = 8 * 86400;

    public function __construct(
        private SavedExplorerViewRepository $repository,
        private PublicAnalysisPolicy $policy,
        private ExplorerConfigMapper $configMapper,
        private AnalysisExecution $analysisExecution,
        private ExplorerAnalysisSummaryFactory $summaryFactory,
        private LocaleSwitcher $localeSwitcher,
        private ClockInterface $clock,
        #[Autowire(service: 'cache.statistics.public_analysis')]
        private CacheInterface $cache,
        #[Autowire(param: 'app.version')]
        private string $appVersion,
    ) {
    }

    /** The stored result; computed only when there is none, for example for a new or changed view. */
    public function get(int $viewId, string $locale): PublicAnalysis
    {
        // Beta 0 switches off the random early expiration, which would add data states between two refreshes.
        return $this->load($viewId, $locale, 0.0);
    }

    /** Computes the result again and replaces the stored one. When that fails, the stored one stays. */
    public function refresh(int $viewId, string $locale): PublicAnalysis
    {
        return $this->load($viewId, $locale, \INF);
    }

    private function load(int $viewId, string $locale, float $beta): PublicAnalysis
    {
        $view = $this->repository->find($viewId);
        if (!$view instanceof SavedExplorerView || !$this->policy->allows($view)) {
            return new PublicAnalysis(PublicAnalysisStatus::NotAllowed);
        }

        $state = $view->getConfigJson();
        // The title is not part of the result, so renaming a view keeps it.
        unset($state['title']);
        // A release can change the stored classes and the chart data, so its version is part of the key.
        $key = hash('xxh128', $this->appVersion.'|'.$locale.'|'.json_encode($state, \JSON_THROW_ON_ERROR));

        return $this->cache->get($key, function (ItemInterface $item, bool &$save) use ($state, $locale): PublicAnalysis {
            $item->expiresAfter(self::CACHE_TTL_SECONDS);

            $analysis = $this->localeSwitcher->runWithLocale($locale, fn (): PublicAnalysis => $this->compute($state, $locale));
            $save = PublicAnalysisStatus::Failed !== $analysis->status;

            return $analysis;
        }, $beta);
    }

    /**
     * @param array<string, mixed> $state
     */
    private function compute(array $state, string $locale): PublicAnalysis
    {
        try {
            $config = $this->configMapper->viewConfigFromState($state, null);
        } catch (InvalidExplorerConfigException) {
            return new PublicAnalysis(PublicAnalysisStatus::NotAllowed);
        }

        $execution = $this->analysisExecution->execute($config, null);
        if (!$this->isAsStored($execution->config, $state)) {
            return new PublicAnalysis(PublicAnalysisStatus::NotAllowed);
        }

        return match ($execution->emptyReason) {
            null => new PublicAnalysis(
                status: PublicAnalysisStatus::Shown,
                chartSpecs: $execution->chartSpecs,
                defaultChartType: $execution->defaultChartType,
                table: $execution->table,
                summary: $this->summaryFactory->create($execution->config, null, $locale)->plainText(),
                coversWholePeriod: StatisticsFilterPeriod::AllTime === $config->statisticsFilter->period,
                computedAt: $this->clock->now(),
            ),
            'withheld' => new PublicAnalysis(PublicAnalysisStatus::Withheld),
            'no_data', 'no_source' => new PublicAnalysis(PublicAnalysisStatus::NoData),
            // AnalysisExecution has logged the cause.
            'query_error' => new PublicAnalysis(PublicAnalysisStatus::Failed),
            default => new PublicAnalysis(PublicAnalysisStatus::NotAllowed),
        };
    }

    /**
     * The explorer replaces what is not available, for example a cohort with too few hospitals by all allocations. The
     * page would then show other numbers than the saved view, so the analysis that ran has to match the stored one.
     *
     * @param array<string, mixed> $state
     */
    private function isAsStored(AnalysisViewConfig $executed, array $state): bool
    {
        $query = $this->configMapper->toStateArray($executed)['query'];

        return array_all(
            ['scope', 'period', 'rows', 'columns', 'metrics', 'visualMetric'],
            static fn (string $part): bool => $query[$part] === ($state['query'][$part] ?? null),
        );
    }
}
