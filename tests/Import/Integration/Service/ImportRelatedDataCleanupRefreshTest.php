<?php

declare(strict_types=1);

namespace App\Tests\Import\Integration\Service;

use App\Allocation\Infrastructure\Repository\AllocationRepository;
use App\Import\Application\Service\ImportFileStorage;
use App\Import\Application\Service\ImportRelatedDataCleanupService;
use App\Import\Infrastructure\Repository\ImportRejectRepository;
use App\Statistics\Application\Contract\AllocationStatsProjectionRebuildInterface;
use App\Statistics\Application\Contract\ClosureRebuildRequestInterface;
use App\Statistics\Application\Contract\OverviewMaterializedViewsInterface;
use App\Statistics\Application\Contract\ProjectionOverviewChangeDetectorInterface;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * #578: after a deletion the overview views are only reported as refreshed when the refresh worked.
 */
final class ImportRelatedDataCleanupRefreshTest extends KernelTestCase
{
    public function testARefreshedOverviewIsLogged(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('info')->with(
            'statistics_materialized_view.refreshed_after_structural_change',
            ['import_id' => 7, 'reason' => 'hospital_removed'],
        );

        $this->service(true, $logger)->refreshOverview(['import_id' => 7]);
    }

    public function testADeferredRefreshIsNotLoggedAsDone(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('info');

        $this->service(false, $logger)->refreshOverview(['import_id' => 7]);
    }

    private function service(bool $refreshed, LoggerInterface $logger): ImportRelatedDataCleanupService
    {
        self::bootKernel();
        $container = self::getContainer();
        $views = $this->createMock(OverviewMaterializedViewsInterface::class);
        $views->expects($this->once())->method('refreshOrDefer')->with('hospital_removed')->willReturn($refreshed);

        return new ImportRelatedDataCleanupService(
            $container->get(EntityManagerInterface::class),
            $container->get(Connection::class),
            $container->get(ImportRejectRepository::class),
            $container->get(AllocationRepository::class),
            $container->get(\App\Allocation\Infrastructure\Repository\ClosureIntervalRepository::class),
            $container->get(\App\Allocation\Infrastructure\Repository\MciCaseRepository::class),
            $this->createStub(AllocationStatsProjectionRebuildInterface::class),
            $this->createStub(ProjectionOverviewChangeDetectorInterface::class),
            $views,
            $this->createStub(ClosureRebuildRequestInterface::class),
            $logger,
            $container->get(ImportFileStorage::class),
        );
    }
}
