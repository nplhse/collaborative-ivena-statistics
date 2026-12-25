<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\Application\MessageHandler;

use App\Statistics\Application\Contract\AllocationProjectionRunTelemetryInterface;
use App\Statistics\Application\Contract\AllocationStatsProjectionRebuildInterface;
use App\Statistics\Application\Contract\ClosureRebuildRequestInterface;
use App\Statistics\Application\Contract\ImportAllocationRangeReaderInterface;
use App\Statistics\Application\Contract\OverviewMaterializedViewsInterface;
use App\Statistics\Application\Contract\ProjectionOverviewChangeDetectorInterface;
use App\Statistics\Application\DTO\AllocationStatsProjectionRebuildResult;
use App\Statistics\Application\DTO\ImportAllocationRange;
use App\Statistics\Application\Message\RebuildAllocationStatsProjection;
use App\Statistics\Application\Message\WarmBenchmarkingCache;
use App\Statistics\Application\Message\WarmCaseFlowCache;
use App\Statistics\Application\Message\WarmPublicViewsCache;
use App\Statistics\Application\MessageHandler\RebuildAllocationStatsProjectionHandler;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

final class RebuildAllocationStatsProjectionHandlerTest extends TestCase
{
    public function testInvokesRebuilderWithoutRefreshWhenNoStructuralChange(): void
    {
        $importId = 901;

        $rebuilder = $this->createMock(AllocationStatsProjectionRebuildInterface::class);
        $rebuilder->expects($this->once())
            ->method('rebuildForImport')
            ->with($importId)
            ->willReturn(new AllocationStatsProjectionRebuildResult(0, 1));

        $changeDetector = $this->createMock(ProjectionOverviewChangeDetectorInterface::class);
        $changeDetector->expects($this->once())
            ->method('willIntroduceNewHospitals')
            ->with($importId)
            ->willReturn(false);

        $materializedViewRefresher = $this->createMock(OverviewMaterializedViewsInterface::class);
        $materializedViewRefresher->expects($this->never())->method('refreshOrDefer');

        $scheduler = $this->createMock(ClosureRebuildRequestInterface::class);
        $scheduler->expects($this->once())->method('requestVolume')->with(
            15,
            self::equalTo(new \DateTimeImmutable('2026-03-01 00:00:00')),
            self::equalTo(new \DateTimeImmutable('2026-04-01 00:00:00')),
        );

        $handler = new RebuildAllocationStatsProjectionHandler(
            $rebuilder,
            $changeDetector,
            $materializedViewRefresher,
            $scheduler,
            $this->importRange(new ImportAllocationRange(15, new \DateTimeImmutable('2026-03-01 00:00:00'), new \DateTimeImmutable('2026-04-01 00:00:00'))),
            $this->createStub(LoggerInterface::class),
            $this->telemetry(),
            $this->bus(),
        );
        $handler(new RebuildAllocationStatsProjection($importId));
    }

    public function testRefreshesMaterializedViewsWhenNewHospitalIntroduced(): void
    {
        $importId = 902;

        $rebuilder = $this->createMock(AllocationStatsProjectionRebuildInterface::class);
        $rebuilder->expects($this->once())
            ->method('rebuildForImport')
            ->with($importId)
            ->willReturn(new AllocationStatsProjectionRebuildResult(0, 1));

        $changeDetector = $this->createMock(ProjectionOverviewChangeDetectorInterface::class);
        $changeDetector->expects($this->once())
            ->method('willIntroduceNewHospitals')
            ->with($importId)
            ->willReturn(true);

        $materializedViewRefresher = $this->createMock(OverviewMaterializedViewsInterface::class);
        $materializedViewRefresher->expects($this->once())
            ->method('refreshOrDefer')
            ->with('new_hospital')
            ->willReturn(true);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('info')
            ->with(
                'statistics_materialized_view.refreshed_after_structural_change',
                ['import_id' => $importId, 'reason' => 'new_hospital'],
            );

        $scheduler = $this->createMock(ClosureRebuildRequestInterface::class);
        $scheduler->expects($this->once())->method('requestVolume')->with(
            15,
            self::equalTo(new \DateTimeImmutable('2026-03-01 00:00:00')),
            self::equalTo(new \DateTimeImmutable('2026-04-01 00:00:00')),
        );

        $handler = new RebuildAllocationStatsProjectionHandler(
            $rebuilder,
            $changeDetector,
            $materializedViewRefresher,
            $scheduler,
            $this->importRange(new ImportAllocationRange(15, new \DateTimeImmutable('2026-03-01 00:00:00'), new \DateTimeImmutable('2026-04-01 00:00:00'))),
            $logger,
            $this->telemetry(),
            $this->bus(),
        );
        $handler(new RebuildAllocationStatsProjection($importId));
    }

    public function testAFailedRefreshIsDeferredAndNotReportedAsDone(): void
    {
        $rebuilder = $this->createStub(AllocationStatsProjectionRebuildInterface::class);
        $rebuilder->method('rebuildForImport')->willReturn(new AllocationStatsProjectionRebuildResult(0, 1));
        $changeDetector = $this->createStub(ProjectionOverviewChangeDetectorInterface::class);
        $changeDetector->method('willIntroduceNewHospitals')->willReturn(true);
        $views = $this->createMock(OverviewMaterializedViewsInterface::class);
        $views->expects($this->once())->method('refreshOrDefer')->with('new_hospital')->willReturn(false);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('info');
        $telemetry = $this->createMock(AllocationProjectionRunTelemetryInterface::class);
        $telemetry->method('measure')->willReturnCallback(static fn (string $op, \Closure $work): mixed => $work());
        $telemetry->expects($this->never())->method('materializedViewsRefreshed');

        $handler = new RebuildAllocationStatsProjectionHandler(
            $rebuilder,
            $changeDetector,
            $views,
            $this->createStub(ClosureRebuildRequestInterface::class),
            $this->importRange(null),
            $logger,
            $telemetry,
            $this->bus(),
        );
        $handler(new RebuildAllocationStatsProjection(903));
    }

    public function testAnImportWithoutRangeRequestsNoClosureVolume(): void
    {
        $rebuilder = $this->createStub(AllocationStatsProjectionRebuildInterface::class);
        $rebuilder->method('rebuildForImport')->willReturn(new AllocationStatsProjectionRebuildResult(0, 0));
        $scheduler = $this->createMock(ClosureRebuildRequestInterface::class);
        $scheduler->expects($this->never())->method('requestVolume');
        $handler = new RebuildAllocationStatsProjectionHandler(
            $rebuilder,
            $this->createStub(ProjectionOverviewChangeDetectorInterface::class),
            $this->createStub(OverviewMaterializedViewsInterface::class),
            $scheduler,
            $this->importRange(null),
            $this->createStub(LoggerInterface::class),
            $this->telemetry(),
            $this->bus(),
        );

        $handler(new RebuildAllocationStatsProjection(904));
    }

    private function telemetry(): AllocationProjectionRunTelemetryInterface
    {
        $telemetry = $this->createStub(AllocationProjectionRunTelemetryInterface::class);
        $telemetry->method('measure')->willReturnCallback(static fn (string $op, \Closure $work): mixed => $work());

        return $telemetry;
    }

    private function importRange(?ImportAllocationRange $range): ImportAllocationRangeReaderInterface
    {
        $reader = $this->createStub(ImportAllocationRangeReaderInterface::class);
        $reader->method('forImport')->willReturn($range);

        return $reader;
    }

    public function testARebuildQueuesTheCacheWarmUps(): void
    {
        $rebuilder = $this->createStub(AllocationStatsProjectionRebuildInterface::class);
        $rebuilder->method('rebuildForImport')->willReturn(new AllocationStatsProjectionRebuildResult(0, 3));
        $dispatched = [];
        $handler = new RebuildAllocationStatsProjectionHandler(
            $rebuilder,
            $this->createStub(ProjectionOverviewChangeDetectorInterface::class),
            $this->createStub(OverviewMaterializedViewsInterface::class),
            $this->createStub(ClosureRebuildRequestInterface::class),
            $this->importRange(null),
            $this->createStub(LoggerInterface::class),
            $this->telemetry(),
            $this->bus($dispatched),
        );

        $handler(new RebuildAllocationStatsProjection(905));

        self::assertEquals([new WarmBenchmarkingCache(), new WarmCaseFlowCache(), new WarmPublicViewsCache()], $dispatched);
    }

    /**
     * A bus that records the dispatched messages; the handler queues the benchmarking cache warm-up (#2327).
     *
     * @param list<object> $dispatched
     */
    private function bus(array &$dispatched = []): MessageBusInterface
    {
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static function (object $message) use (&$dispatched): Envelope {
            $dispatched[] = $message;

            return new Envelope($message);
        });

        return $bus;
    }
}
