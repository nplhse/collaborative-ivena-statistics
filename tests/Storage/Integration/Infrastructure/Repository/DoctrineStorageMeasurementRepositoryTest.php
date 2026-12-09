<?php

declare(strict_types=1);

namespace App\Tests\Storage\Integration\Infrastructure\Repository;

use App\Storage\Application\Contract\StorageMeasurementRepositoryInterface;
use App\Storage\Domain\Enum\CapacityLevel;
use App\Storage\Domain\Enum\CapacitySource;
use App\Storage\Domain\Enum\MeasurementItemFlag;
use App\Storage\Domain\Enum\MeasurementItemStatus;
use App\Storage\Domain\Enum\MeasurementMode;
use App\Storage\Domain\Enum\StorageCategory;
use App\Storage\Domain\Enum\StorageLocation;
use App\Storage\Domain\ValueObject\StorageMeasurementItem;
use App\Storage\Infrastructure\Repository\DoctrineStorageMeasurementRepository;
use App\Tests\Storage\Contract\StorageMeasurementRepositoryContract;
use App\Tests\Support\Storage\StorageMeasurementBuilder;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

#[ResetDatabase]
final class DoctrineStorageMeasurementRepositoryTest extends KernelTestCase
{
    use StorageMeasurementRepositoryContract;

    use Factories;

    private EntityManagerInterface $entityManager;

    private DoctrineStorageMeasurementRepository $repository;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->repository = new DoctrineStorageMeasurementRepository($this->entityManager);
    }

    public function testStoresItemsAndSizesBeyond32Bits(): void
    {
        $items = [
            new StorageMeasurementItem(StorageLocation::Shared, StorageCategory::Imports, 'var_imports', 3 * 1024 ** 3, locationDetail: 'var/imports'),
            new StorageMeasurementItem(StorageLocation::PreviousRelease, StorageCategory::Media, 'public_uploads_media', 512, locationDetail: '41', flags: [MeasurementItemFlag::LeftoverInRelease]),
            new StorageMeasurementItem(StorageLocation::Database, StorageCategory::Database, 'database', null, MeasurementItemStatus::Failed),
        ];
        $this->repository->save(StorageMeasurementBuilder::create(
            day: '2026-10-25',
            usedBytes: 12 * 1024 ** 3,
            level: CapacityLevel::Normal,
            capacityBytes: 20 * 1024 ** 3,
            mode: MeasurementMode::Deployer,
            items: $items,
        ));
        $this->entityManager->clear();

        $loaded = $this->repository->findForDay(new \DateTimeImmutable('2026-10-25'));

        self::assertNotNull($loaded);
        self::assertSame(12 * 1024 ** 3, $loaded->getUsedBytes());
        self::assertSame(20 * 1024 ** 3, $loaded->getCapacityBytes());
        self::assertSame(CapacitySource::Budget, $loaded->getCapacitySource());
        self::assertSame(MeasurementMode::Deployer, $loaded->getMode());
        self::assertEquals($items, $loaded->getItems());
    }

    public function testASecondSaveOnTheSameDayUpdatesTheRow(): void
    {
        $this->repository->save(StorageMeasurementBuilder::create(day: '2026-10-25'));
        $this->entityManager->clear();

        $this->repository->save(StorageMeasurementBuilder::measuredAt(new \DateTimeImmutable('2026-10-25 14:10'), CapacityLevel::Warning, usedBytes: 950));

        self::assertSame(1, (int) self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM storage_measurement'));
    }

    #[\Override]
    protected function repository(): StorageMeasurementRepositoryInterface
    {
        return $this->repository;
    }

    #[\Override]
    protected function forgetLoaded(): void
    {
        $this->entityManager->clear();
    }
}
