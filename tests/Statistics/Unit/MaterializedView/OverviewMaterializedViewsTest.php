<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\MaterializedView;

use App\Statistics\Application\Contract\MaterializedViewRefresherInterface;
use App\Statistics\Application\Exception\MaterializedViewRefreshFailed;
use App\Statistics\Application\Message\RefreshOverviewMaterializedViews;
use App\Statistics\Infrastructure\MaterializedView\OverviewMaterializedViews;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * A failed refresh of the overview views must not count as done (#578): it is retried through Messenger.
 */
final class OverviewMaterializedViewsTest extends TestCase
{
    public function testASuccessfulRefreshQueuesNothing(): void
    {
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects($this->never())->method('dispatch');

        self::assertTrue($this->views([true, true, true], $bus)->refreshOrDefer('new_hospital'));
    }

    public function testAFailedRefreshQueuesARetryAndReportsIt(): void
    {
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects($this->once())
            ->method('dispatch')
            ->with(self::callback(static fn (object $message): bool => $message instanceof RefreshOverviewMaterializedViews && 'hospital_removed' === $message->reason))
            ->willReturnCallback(static fn (object $message): Envelope => new Envelope($message));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('warning')
            ->with('statistics_materialized_view.refresh_deferred', ['views' => ['view_b'], 'reason' => 'hospital_removed']);

        self::assertFalse($this->views([true, false, true], $bus, $logger)->refreshOrDefer('hospital_removed'));
    }

    public function testTheRetryThrowsWhileAViewStillFails(): void
    {
        $this->expectException(MaterializedViewRefreshFailed::class);
        $this->expectExceptionMessage('view_c');

        $this->views([true, true, false], $this->createStub(MessageBusInterface::class))->refreshOrFail();
    }

    public function testAViewWithoutDefinitionCountsAsDrifted(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchOne')->willReturn(false);
        $views = new OverviewMaterializedViews(
            $this->createStub(MaterializedViewRefresherInterface::class),
            $connection,
            $this->createStub(MessageBusInterface::class),
            $this->createStub(LoggerInterface::class),
        );

        self::assertSame(
            ['mv_projection_state_hospital_count', 'mv_projection_dispatch_area_hospital_count', 'mv_projection_hospital_dimensions'],
            $views->driftedViews(),
        );
    }

    /**
     * @param list<bool> $success one entry per view: view_a, view_b, view_c
     */
    private function views(array $success, MessageBusInterface $bus, ?LoggerInterface $logger = null): OverviewMaterializedViews
    {
        $results = [];
        foreach ($success as $index => $ok) {
            $results[] = ['view' => 'view_'.\chr(97 + $index), 'success' => $ok, 'message' => ''];
        }
        $refresher = $this->createStub(MaterializedViewRefresherInterface::class);
        $refresher->method('refresh')->willReturn($results);

        return new OverviewMaterializedViews(
            $refresher,
            $this->createStub(Connection::class),
            $bus,
            $logger ?? $this->createStub(LoggerInterface::class),
        );
    }
}
