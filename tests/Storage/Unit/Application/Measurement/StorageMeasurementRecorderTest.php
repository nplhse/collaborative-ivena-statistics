<?php

declare(strict_types=1);

namespace App\Tests\Storage\Unit\Application\Measurement;

use App\Storage\Application\Event\StorageMeasured;
use App\Storage\Application\Measurement\StorageAnalyzer;
use App\Storage\Application\Measurement\StorageMeasurementInProgress;
use App\Storage\Application\Measurement\StorageMeasurementRecorder;
use App\Storage\Domain\Enum\CapacityLevel;
use App\Tests\Support\Storage\InMemoryStorageMeasurementRepository;
use App\Tests\Support\Storage\StorageMeasurementBuilder;
use App\Tests\Support\Storage\StubStorageAnalyzer;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/**
 * Storing and announcing the day's measurement, with an in-memory repository; the bus and Doctrine path is in the
 * integration ScheduledStorageMeasurementTest.
 */
final class StorageMeasurementRecorderTest extends TestCase
{
    private const string LOCK = 'storage-measurement';

    private InMemoryStorageMeasurementRepository $repository;

    private LockFactory $lockFactory;

    /** @var list<StorageMeasured> */
    private array $announced = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->repository = new InMemoryStorageMeasurementRepository();
        $this->lockFactory = new LockFactory(new InMemoryStore());
    }

    public function testStoresTheMeasurementAsTheRowOfItsDay(): void
    {
        $recorder = $this->recorder();

        $recorded = $recorder->record();

        self::assertFalse($recorded->replacedEarlierRun);
        self::assertSame(1, $recorded->measurement->getId());
        self::assertSame($recorded->measurement, $this->repository->findForDay(new \DateTimeImmutable(StubStorageAnalyzer::MEASURED_ON)));
    }

    public function testAnnouncesTheStoredMeasurement(): void
    {
        $recorder = $this->recorder();

        $recorded = $recorder->record();

        self::assertTrue($recorded->announced);
        self::assertCount(1, $this->announced);
        self::assertSame(1, $this->announced[0]->measurementId);
        self::assertSame('2026-10-26', $this->announced[0]->measuredOn->format('Y-m-d'));
        self::assertSame(CapacityLevel::Notice, $this->announced[0]->level, '4000 of 5000 bytes are 80 %');
    }

    public function testAnnouncesNothingWhenAskedNotTo(): void
    {
        $recorder = $this->recorder();

        $recorded = $recorder->record(announce: false);

        self::assertFalse($recorded->announced);
        self::assertSame([], $this->announced);
        self::assertSame(1, $recorded->measurement->getId(), 'stored all the same');
    }

    public function testASecondRunOfTheDayReplacesTheEarlierRow(): void
    {
        $this->repository->save(StorageMeasurementBuilder::create(day: StubStorageAnalyzer::MEASURED_ON, usedBytes: 100, id: 5));
        $recorder = $this->recorder();

        $recorded = $recorder->record();

        self::assertTrue($recorded->replacedEarlierRun);
        self::assertSame(5, $recorded->measurement->getId());
        self::assertSame(4000, $recorded->measurement->getUsedBytes());
        self::assertSame(5, $this->announced[0]->measurementId);
    }

    public function testRefusesToRunWhileAnotherMeasurementHoldsTheLock(): void
    {
        $lock = $this->lockFactory->createLock(self::LOCK);
        $lock->acquire();
        $recorder = $this->recorder();

        $this->expectException(StorageMeasurementInProgress::class);
        $this->expectExceptionMessageIsOrContains('Another storage measurement is running.');

        $recorder->record();
    }

    public function testReleasesTheLockWhenTheMeasurementFails(): void
    {
        $recorder = $this->recorder(StubStorageAnalyzer::create(scanFails: true));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('disk gone');

        try {
            $recorder->record();
        } finally {
            self::assertTrue($this->lockFactory->createLock(self::LOCK)->acquire(), 'the next run can take the lock');
        }
    }

    private function recorder(?StorageAnalyzer $analyzer = null): StorageMeasurementRecorder
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(StorageMeasured::class, function (StorageMeasured $event): void {
            $this->announced[] = $event;
        });

        return new StorageMeasurementRecorder($analyzer ?? StubStorageAnalyzer::create(), $this->repository, $dispatcher, $this->lockFactory);
    }
}
