<?php

declare(strict_types=1);

namespace App\Tests\Storage\Integration\Infrastructure\Repository;

use App\Storage\Application\Contract\StorageCapacityAlertStoreInterface;
use App\Storage\Domain\Enum\CapacityLevel;
use App\Storage\Infrastructure\Repository\DoctrineStorageCapacityAlertStore;
use App\Tests\Storage\Contract\StorageCapacityAlertStoreContract;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

#[ResetDatabase]
final class DoctrineStorageCapacityAlertStoreTest extends KernelTestCase
{
    use StorageCapacityAlertStoreContract;

    use Factories;

    private EntityManagerInterface $entityManager;

    private DoctrineStorageCapacityAlertStore $store;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->store = new DoctrineStorageCapacityAlertStore($this->entityManager);
    }

    public function testKeepsASingleRowWithTheDayOfTheLatestChange(): void
    {
        $this->store->recordNotified(CapacityLevel::Warning, new \DateTimeImmutable('2026-10-24'), new \DateTimeImmutable('2026-10-24 03:31'));
        $this->entityManager->clear();

        $this->store->recordNotified(CapacityLevel::Notice, new \DateTimeImmutable('2026-10-25 17:00'), new \DateTimeImmutable('2026-10-25 03:31'));

        self::assertSame(
            [['id' => 1, 'last_notified_level' => 'notice', 'changed_on' => '2026-10-25']],
            self::getContainer()->get(Connection::class)->fetchAllAssociative('SELECT id, last_notified_level, changed_on FROM storage_capacity_alert'),
        );
    }

    #[\Override]
    protected function store(): StorageCapacityAlertStoreInterface
    {
        return $this->store;
    }

    #[\Override]
    protected function forgetLoaded(): void
    {
        $this->entityManager->clear();
    }
}
