<?php

declare(strict_types=1);

namespace App\Statistics\Infrastructure\MaterializedView;

use App\Statistics\Application\Contract\MaterializedViewDriftReaderInterface;
use App\Statistics\Application\Contract\MaterializedViewRefresherInterface;
use App\Statistics\Application\Contract\OverviewMaterializedViewsInterface;
use App\Statistics\Application\Exception\MaterializedViewRefreshFailed;
use App\Statistics\Application\Message\RefreshOverviewMaterializedViews;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Keeps the overview materialized views in line with the projection (#578): a failed refresh is retried through
 * Messenger instead of being reported as done, and drift is found by comparing each view with its own definition.
 */
final readonly class OverviewMaterializedViews implements OverviewMaterializedViewsInterface
{
    public function __construct(
        private MaterializedViewRefresherInterface $refresher,
        private MaterializedViewDriftReaderInterface $driftReader,
        private MessageBusInterface $bus,
        private LoggerInterface $logger,
    ) {
    }

    #[\Override]
    public function refreshOrDefer(string $reason): bool
    {
        $failed = $this->failedViews();
        if ([] === $failed) {
            return true;
        }

        $this->logger->warning('statistics_materialized_view.refresh_deferred', [
            'views' => $failed,
            'reason' => $reason,
        ]);
        $this->bus->dispatch(new RefreshOverviewMaterializedViews($reason));

        return false;
    }

    #[\Override]
    public function refreshOrFail(): void
    {
        $failed = $this->failedViews();
        if ([] !== $failed) {
            throw MaterializedViewRefreshFailed::forViews($failed);
        }
    }

    #[\Override]
    public function driftedViews(): array
    {
        $drifted = [];
        foreach (StatisticsMaterializedViewGroups::viewsForGroup(StatisticsMaterializedViewGroups::OVERVIEW) as $view) {
            if ($this->driftReader->hasDrifted($view)) {
                $drifted[] = $view;
            }
        }

        return $drifted;
    }

    /**
     * @return list<string>
     */
    private function failedViews(): array
    {
        $failed = [];
        foreach ($this->refresher->refresh([StatisticsMaterializedViewGroups::OVERVIEW]) as $result) {
            if (!$result['success']) {
                $failed[] = $result['view'];
            }
        }

        return $failed;
    }
}
