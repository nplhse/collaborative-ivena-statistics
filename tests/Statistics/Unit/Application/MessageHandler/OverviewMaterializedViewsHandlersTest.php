<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\Application\MessageHandler;

use App\Shared\Application\JobRun\CurrentJobRunInterface;
use App\Statistics\Application\Contract\OverviewMaterializedViewsInterface;
use App\Statistics\Application\Message\CheckOverviewMaterializedViews;
use App\Statistics\Application\Message\RefreshOverviewMaterializedViews;
use App\Statistics\Application\MessageHandler\CheckOverviewMaterializedViewsHandler;
use App\Statistics\Application\MessageHandler\RefreshOverviewMaterializedViewsHandler;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class OverviewMaterializedViewsHandlersTest extends TestCase
{
    public function testTheRetryMessageRefreshesOrFails(): void
    {
        $views = $this->createMock(OverviewMaterializedViewsInterface::class);
        $views->expects($this->once())->method('refreshOrFail');

        new RefreshOverviewMaterializedViewsHandler($views)(new RefreshOverviewMaterializedViews('new_hospital'));
    }

    public function testTheDailyCheckLeavesConsistentViewsAlone(): void
    {
        $views = $this->createMock(OverviewMaterializedViewsInterface::class);
        $views->method('driftedViews')->willReturn([]);
        $views->expects($this->never())->method('refreshOrFail');
        $jobRun = $this->createMock(CurrentJobRunInterface::class);
        $jobRun->expects($this->once())->method('addMetrics')->with(['views_drifted' => 0]);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('warning');

        new CheckOverviewMaterializedViewsHandler($views, $jobRun, $logger)(new CheckOverviewMaterializedViews());
    }
}
