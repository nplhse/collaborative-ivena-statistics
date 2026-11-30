<?php

declare(strict_types=1);

namespace App\Tests\Import\Integration\Service;

use App\Allocation\Infrastructure\Repository\AllocationRepository;
use App\Allocation\Infrastructure\Repository\ClosureIntervalRepository;
use App\Allocation\Infrastructure\Repository\MciCaseRepository;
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
    /** @var list<array{string, array<array-key, mixed>}> */
    private array $infoLogs = [];

    /** @var list<string> */
    private array $refreshReasons = [];

    public function testARefreshedOverviewIsLogged(): void
    {
        $service = $this->service(refreshed: true);

        $service->refreshOverview(['import_id' => 7]);

        self::assertSame(['hospital_removed'], $this->refreshReasons);
        self::assertSame([
            ['statistics_materialized_view.refreshed_after_structural_change', ['import_id' => 7, 'reason' => 'hospital_removed']],
        ], $this->infoLogs);
    }

    public function testADeferredRefreshIsNotLoggedAsDone(): void
    {
        $service = $this->service(refreshed: false);

        $service->refreshOverview(['import_id' => 7]);

        self::assertSame(['hospital_removed'], $this->refreshReasons);
        self::assertSame([], $this->infoLogs);
    }

    private function service(bool $refreshed): ImportRelatedDataCleanupService
    {
        $container = self::getContainer();
        $views = $this->createStub(OverviewMaterializedViewsInterface::class);
        $views->method('refreshOrDefer')->willReturnCallback(function (string $reason) use ($refreshed): bool {
            $this->refreshReasons[] = $reason;

            return $refreshed;
        });
        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('info')->willReturnCallback(function (string|\Stringable $message, array $context = []): void {
            $this->infoLogs[] = [(string) $message, $context];
        });

        return new ImportRelatedDataCleanupService(
            $container->get(EntityManagerInterface::class),
            $container->get(Connection::class),
            $container->get(ImportRejectRepository::class),
            $container->get(AllocationRepository::class),
            $container->get(ClosureIntervalRepository::class),
            $container->get(MciCaseRepository::class),
            $this->createStub(AllocationStatsProjectionRebuildInterface::class),
            $this->createStub(ProjectionOverviewChangeDetectorInterface::class),
            $views,
            $this->createStub(ClosureRebuildRequestInterface::class),
            $logger,
            $container->get(ImportFileStorage::class),
        );
    }
}
