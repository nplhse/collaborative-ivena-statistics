<?php

declare(strict_types=1);

namespace App\Statistics\Application\MessageHandler;

use App\Statistics\Application\Contract\AllocationProjectionRunTelemetryInterface;
use App\Statistics\Application\Contract\AllocationStatsProjectionRebuildInterface;
use App\Statistics\Application\Contract\ClosureRebuildRequestInterface;
use App\Statistics\Application\Contract\ImportAllocationRangeReaderInterface;
use App\Statistics\Application\Contract\OverviewMaterializedViewsInterface;
use App\Statistics\Application\Contract\ProjectionOverviewChangeDetectorInterface;
use App\Statistics\Application\DTO\ImportAllocationRange;
use App\Statistics\Application\Message\RebuildAllocationStatsProjection;
use App\Statistics\Application\Message\WarmBenchmarkingCache;
use App\Statistics\Application\Message\WarmCaseFlowCache;
use App\Statistics\Application\Message\WarmPublicViewsCache;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

#[AsMessageHandler]
final readonly class RebuildAllocationStatsProjectionHandler
{
    public function __construct(
        private AllocationStatsProjectionRebuildInterface $rebuilder,
        private ProjectionOverviewChangeDetectorInterface $changeDetector,
        private OverviewMaterializedViewsInterface $overviewViews,
        private ClosureRebuildRequestInterface $closureRebuildScheduler,
        private ImportAllocationRangeReaderInterface $importAllocationRange,
        private LoggerInterface $logger,
        private AllocationProjectionRunTelemetryInterface $telemetry,
        private MessageBusInterface $messageBus,
    ) {
    }

    public function __invoke(RebuildAllocationStatsProjection $message): void
    {
        $this->telemetry->begin($message->importId, 'messenger');
        try {
            $this->rebuild($message->importId);
        } catch (\Throwable $e) {
            $this->telemetry->end($e);

            throw $e;
        }
        $this->telemetry->end();
    }

    private function rebuild(int $importId): void
    {
        $needsRefresh = $this->telemetry->measure(
            'projection.change_detection',
            fn (): bool => $this->changeDetector->willIntroduceNewHospitals($importId),
        );

        $this->telemetry->rebuilt($this->rebuilder->rebuildForImport($importId));
        $this->telemetry->measure('projection.closure_request', fn () => $this->requestClosureVolume($importId));
        // The changed projection gives every cached result a new key; warm the default views in their own low-priority
        // messages (#2327, #2346, #3205).
        $this->messageBus->dispatch(new WarmBenchmarkingCache(), [new DispatchAfterCurrentBusStamp()]);
        $this->messageBus->dispatch(new WarmCaseFlowCache(), [new DispatchAfterCurrentBusStamp()]);
        $this->messageBus->dispatch(new WarmPublicViewsCache(), [new DispatchAfterCurrentBusStamp()]);

        if (!$needsRefresh) {
            return;
        }

        $refreshed = $this->telemetry->measure(
            'projection.mv_refresh',
            fn (): bool => $this->overviewViews->refreshOrDefer('new_hospital'),
            ['groups' => 1],
        );
        if (!$refreshed) {
            // A retrying message refreshes later (#578); until then the run must not claim fresh views.
            return;
        }
        $this->telemetry->materializedViewsRefreshed();

        $this->logger->info('statistics_materialized_view.refreshed_after_structural_change', [
            'import_id' => $importId,
            'reason' => 'new_hospital',
        ]);
    }

    /**
     * Only closure events whose reference can reach this import's allocations need a new volume.
     */
    private function requestClosureVolume(int $importId): void
    {
        $range = $this->importAllocationRange->forImport($importId);
        if ($range instanceof ImportAllocationRange) {
            $this->closureRebuildScheduler->requestVolume($range->hospitalId, $range->from, $range->toExclusive);
        }
    }
}
