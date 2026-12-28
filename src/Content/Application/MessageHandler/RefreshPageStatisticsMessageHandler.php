<?php

declare(strict_types=1);

namespace App\Content\Application\MessageHandler;

use App\Content\Application\Contract\PublishedPageStatisticsInterface;
use App\Content\Application\Message\RefreshPageStatisticsMessage;
use App\Shared\Application\JobRun\CurrentJobRunInterface;
use App\Statistics\AnalysisExplorer\Application\PublicAnalysis\PublicAnalysisProvider;
use App\Statistics\AnalysisExplorer\Application\PublicAnalysis\PublicAnalysisStatus;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Computes the statistics on published pages again, in every language (#1801, ADR 060). A failed computation keeps the
 * stored result; the run fails after all others are done, so Messenger tries again.
 */
#[AsMessageHandler]
final readonly class RefreshPageStatisticsMessageHandler
{
    /**
     * @param list<string> $locales
     */
    public function __construct(
        private PublishedPageStatisticsInterface $publishedPageStatistics,
        private PublicAnalysisProvider $publicAnalysisProvider,
        #[Autowire(service: 'cache.content.homepage')]
        private CacheItemPoolInterface $homepageCache,
        private CurrentJobRunInterface $jobRun,
        #[Autowire(param: 'kernel.enabled_locales')]
        private array $locales,
    ) {
    }

    /** @psalm-suppress UnusedParam The message type selects the handler; it carries no data. */
    public function __invoke(RefreshPageStatisticsMessage $message): void
    {
        $viewIds = $this->publishedPageStatistics->viewIds();
        $statuses = [];
        foreach ($viewIds as $viewId) {
            foreach ($this->locales as $locale) {
                $statuses[] = $this->publicAnalysisProvider->refresh($viewId, $locale)->status;
            }
        }

        $this->homepageCache->clear();

        $failures = \count(array_keys($statuses, PublicAnalysisStatus::Failed, true));
        $shown = \count(array_keys($statuses, PublicAnalysisStatus::Shown, true));
        $this->jobRun->addMetrics([
            'views' => \count($viewIds),
            'results_shown' => $shown,
            'results_hidden' => \count($statuses) - $shown - $failures,
            'failures' => $failures,
        ]);

        if ($failures > 0) {
            throw new \RuntimeException(sprintf('%d of %d page statistics could not be computed.', $failures, \count($statuses)));
        }
    }
}
