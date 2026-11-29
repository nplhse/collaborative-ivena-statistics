<?php

declare(strict_types=1);

namespace App\Statistics\Application\MessageHandler;

use App\Shared\Application\JobRun\CurrentJobRunInterface;
use App\Statistics\Application\Contract\OverviewMaterializedViewsInterface;
use App\Statistics\Application\Message\CheckOverviewMaterializedViews;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Daily scheduler job `statistics_mv_consistency` (#578, ADR 019 job run log): refreshes drifted overview views and
 * fails the run when a refresh fails.
 *
 * @psalm-suppress UnusedClass Registered via #[AsMessageHandler].
 */
#[AsMessageHandler]
final readonly class CheckOverviewMaterializedViewsHandler
{
    public function __construct(
        private OverviewMaterializedViewsInterface $views,
        private CurrentJobRunInterface $jobRun,
        private LoggerInterface $logger,
    ) {
    }

    /** @psalm-suppress UnusedParam The message type selects the handler; it carries no data. */
    public function __invoke(CheckOverviewMaterializedViews $message): void
    {
        $drifted = $this->views->driftedViews();
        $this->jobRun->addMetrics(['views_drifted' => \count($drifted)]);
        if ([] === $drifted) {
            return;
        }

        $this->logger->warning('statistics_materialized_view.drift', ['views' => $drifted]);
        $this->views->refreshOrFail();
    }
}
