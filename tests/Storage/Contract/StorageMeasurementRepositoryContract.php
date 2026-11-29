<?php

declare(strict_types=1);

namespace App\Tests\Storage\Contract;

use App\Storage\Application\Contract\StorageMeasurementRepositoryInterface;
use App\Storage\Domain\Entity\StorageMeasurement;
use App\Storage\Domain\Enum\CapacityLevel;
use App\Tests\Support\Storage\StorageMeasurementBuilder;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Expectations every StorageMeasurementRepositoryInterface meets (ADR 017, "Persistence"): one measurement per day,
 * a second save on the same day replaces the values of the stored measurement.
 */
abstract class StorageMeasurementRepositoryContract extends KernelTestCase
{
    public function testHasNoLatestMeasurementBeforeTheFirst(): void
    {
        $latest = $this->repository()->latest();

        self::assertNull($latest);
    }

    public function testHasNoHistoryBeforeTheFirstMeasurement(): void
    {
        $history = $this->repository()->findSince(new \DateTimeImmutable('2026-01-01'));

        self::assertSame([], $history);
    }

    public function testTheFirstSaveOfADayReturnsTheMeasurementWithAnId(): void
    {
        $measurement = StorageMeasurementBuilder::create(day: '2026-10-25');

        $saved = $this->repository()->save($measurement);

        self::assertSame($measurement, $saved);
        self::assertNotNull($saved->getId());
    }

    public function testFindsTheMeasurementOfADayAtAnyTimeOfThatDay(): void
    {
        $this->repository()->save(StorageMeasurementBuilder::create(day: '2026-10-25', usedBytes: 850));
        $this->forgetLoaded();

        $found = $this->repository()->findForDay(new \DateTimeImmutable('2026-10-25 17:45'));

        self::assertSame(850, $found?->getUsedBytes());
    }

    public function testFindsNothingForADayWithoutMeasurement(): void
    {
        $this->repository()->save(StorageMeasurementBuilder::create(day: '2026-10-25'));
        $this->forgetLoaded();

        $found = $this->repository()->findForDay(new \DateTimeImmutable('2026-10-24'));

        self::assertNull($found);
    }

    public function testASecondSaveOnTheSameDayReturnsTheStoredMeasurement(): void
    {
        $first = $this->repository()->save(StorageMeasurementBuilder::create(day: '2026-10-25'));
        $rerun = StorageMeasurementBuilder::measuredAt(new \DateTimeImmutable('2026-10-25 14:10'));

        $saved = $this->repository()->save($rerun);

        self::assertSame($first, $saved);
        self::assertNotSame($rerun, $saved);
    }

    public function testASecondSaveOnTheSameDayKeepsTheId(): void
    {
        $id = $this->repository()->save(StorageMeasurementBuilder::create(day: '2026-10-25'))->getId();
        $this->forgetLoaded();

        $saved = $this->repository()->save(StorageMeasurementBuilder::measuredAt(new \DateTimeImmutable('2026-10-25 14:10')));

        self::assertSame($id, $saved->getId());
    }

    public function testASecondSaveOnTheSameDayTakesOverTheNewValues(): void
    {
        $this->repository()->save(StorageMeasurementBuilder::create(day: '2026-10-25', usedBytes: 850, level: CapacityLevel::Notice));

        $this->repository()->save(StorageMeasurementBuilder::measuredAt(new \DateTimeImmutable('2026-10-25 14:10'), CapacityLevel::Warning, usedBytes: 950));

        $this->forgetLoaded();
        $found = $this->repository()->findForDay(new \DateTimeImmutable('2026-10-25'));
        self::assertNotNull($found);
        self::assertSame(950, $found->getUsedBytes());
        self::assertSame(CapacityLevel::Warning, $found->getLevel());
        self::assertSame('2026-10-25 14:10', $found->getMeasuredAt()->format('Y-m-d H:i'));
    }

    public function testKeepsOneMeasurementPerDay(): void
    {
        $this->repository()->save(StorageMeasurementBuilder::create(day: '2026-10-25'));

        $this->repository()->save(StorageMeasurementBuilder::measuredAt(new \DateTimeImmutable('2026-10-25 14:10')));

        $this->forgetLoaded();
        self::assertCount(1, $this->repository()->findSince(new \DateTimeImmutable('2026-10-25')));
    }

    public function testTheLatestIsTheMeasurementOfTheMostRecentDay(): void
    {
        $this->saveDaysInMixedOrder();

        $latest = $this->repository()->latest();

        self::assertSame('2026-10-25', $latest?->getMeasuredOn()->format('Y-m-d'));
    }

    public function testTheHistoryStartsAtTheGivenDayOldestFirst(): void
    {
        $this->saveDaysInMixedOrder();

        $history = $this->repository()->findSince(new \DateTimeImmutable('2026-10-23 12:00'));

        self::assertSame(
            ['2026-10-23', '2026-10-24', '2026-10-25'],
            array_map(static fn (StorageMeasurement $measurement): string => $measurement->getMeasuredOn()->format('Y-m-d'), $history),
        );
    }

    abstract protected function repository(): StorageMeasurementRepositoryInterface;

    /** Drops loaded objects, so the next read comes from the storage behind the repository. */
    abstract protected function forgetLoaded(): void;

    private function saveDaysInMixedOrder(): void
    {
        $this->repository()->save(StorageMeasurementBuilder::create(day: '2026-10-23'));
        $this->repository()->save(StorageMeasurementBuilder::create(day: '2026-10-25'));
        $this->repository()->save(StorageMeasurementBuilder::create(day: '2026-10-20'));
        $this->repository()->save(StorageMeasurementBuilder::create(day: '2026-10-24'));
        $this->forgetLoaded();
    }
}
