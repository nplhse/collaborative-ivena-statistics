<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Integration\Infrastructure\Factory;

use App\Allocation\Infrastructure\Factory\AllocationFactory;
use App\Allocation\Infrastructure\Factory\AssessmentFactory;
use App\Allocation\Infrastructure\Factory\AssignmentFactory;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\IndicationNormalizedFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Allocation\Infrastructure\Factory\InfectionFactory;
use App\Allocation\Infrastructure\Factory\MciCaseFactory;
use App\Allocation\Infrastructure\Factory\OccasionFactory;
use App\Allocation\Infrastructure\Factory\SecondaryTransportFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Factory\UserFactory;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * The default dates of allocations, MCI cases (#2215) and raw indications (#2216) count from the mocked clock, not
 * from the real time: up to ten years before it, the arrival 1–60 minutes after the creation. The same holds for the
 * master data and catalog factories (#2218): hospitals, states and dispatch areas up to one year before it (a dispatch
 * area's optional update up to 182 days), catalogs and assessments up to ten years.
 */
final class ClockRelativeFactoryDatesTest extends DatabaseKernelTestCase
{
    use ClockSensitiveTrait;

    private const string MOCKED_NOW = '2015-06-01 09:00:00'; // far from the real time: real-time defaults would fail at once

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        self::mockTime(self::MOCKED_NOW);

        UserFactory::createOne();
        $state = StateFactory::createOne();
        $area = DispatchAreaFactory::createOne(['state' => $state]);
        HospitalFactory::createOne(['state' => $state, 'dispatchArea' => $area]);
        ImportFactory::createOne();
        SpecialityFactory::createOne();
        DepartmentFactory::createOne();
        AssignmentFactory::createOne();
        IndicationRawFactory::createOne();
        IndicationNormalizedFactory::createOne();
    }

    public function testAllocationDatesLieInTheTenYearsBeforeTheMockedClock(): void
    {
        foreach (AllocationFactory::createMany(20) as $allocation) {
            $this->assertWindow($allocation->getCreatedAt(), $allocation->getArrivalAt());
        }
    }

    public function testIndicationRawDatesLieInTheTenYearsBeforeTheMockedClock(): void
    {
        foreach (IndicationRawFactory::createMany(20) as $raw) {
            $this->assertBeforeMockedClock($raw->getCreatedAt(), 3650);
        }
    }

    public function testMciCaseDatesLieInTheTenYearsBeforeTheMockedClock(): void
    {
        foreach (MciCaseFactory::createMany(20) as $case) {
            $this->assertWindow($case->getCreatedAt(), $case->getArrivalAt());
        }
    }

    public function testMasterDataAndCatalogDatesCountFromTheMockedClock(): void
    {
        OccasionFactory::createOne();
        InfectionFactory::createOne();
        SecondaryTransportFactory::createOne();
        AssessmentFactory::createOne();

        $oneYear = [HospitalFactory::all(), StateFactory::all(), DispatchAreaFactory::all()];
        $tenYears = [
            SpecialityFactory::all(), DepartmentFactory::all(), AssignmentFactory::all(), OccasionFactory::all(),
            InfectionFactory::all(), SecondaryTransportFactory::all(), IndicationNormalizedFactory::all(), AssessmentFactory::all(),
        ];
        foreach ($oneYear as $entities) {
            self::assertNotEmpty($entities);
            foreach ($entities as $entity) {
                $this->assertBeforeMockedClock($entity->getCreatedAt(), 365);
            }
        }
        foreach ($tenYears as $entities) {
            self::assertNotEmpty($entities);
            foreach ($entities as $entity) {
                $this->assertBeforeMockedClock($entity->getCreatedAt(), 3650);
            }
        }
    }

    public function testDispatchAreaUpdateLiesInTheHalfYearBeforeTheMockedClock(): void
    {
        $updated = 0;
        foreach (DispatchAreaFactory::createMany(30) as $area) {
            $updatedAt = $area->getUpdatedAt();
            if (null !== $updatedAt) {
                ++$updated;
                $this->assertBeforeMockedClock($updatedAt, 182);
            }
        }
        self::assertGreaterThan(0, $updated);
    }

    /**
     * The factories subtract seconds (days × 24 h) from the Unix timestamp. The lower bound does the same: modify()
     * counts in local time, which is one hour off when the daylight saving time changes in between (#2523).
     */
    private function assertBeforeMockedClock(?\DateTimeImmutable $date, int $days): void
    {
        self::assertNotNull($date);
        $now = new \DateTimeImmutable(self::MOCKED_NOW);
        self::assertLessThanOrEqual($now, $date);
        self::assertGreaterThanOrEqual($now->getTimestamp() - $days * 86400, $date->getTimestamp());
    }

    private function assertWindow(?\DateTimeImmutable $createdAt, ?\DateTimeImmutable $arrivalAt): void
    {
        $this->assertBeforeMockedClock($createdAt, 3650);
        self::assertNotNull($createdAt);
        self::assertNotNull($arrivalAt);

        $minutes = ($arrivalAt->getTimestamp() - $createdAt->getTimestamp()) / 60;
        self::assertGreaterThanOrEqual(1, $minutes);
        self::assertLessThanOrEqual(60, $minutes);
    }
}
