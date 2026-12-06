<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Integration\Infrastructure\Factory;

use App\Allocation\Infrastructure\Factory\AllocationFactory;
use App\Allocation\Infrastructure\Factory\AssignmentFactory;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\IndicationNormalizedFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Allocation\Infrastructure\Factory\MciCaseFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Factory\UserFactory;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * The default dates of allocations, MCI cases (#2215) and raw indications (#2216) count from the mocked clock, not
 * from the real time: up to ten years before it, the arrival 1–60 minutes after the creation.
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
        $now = new \DateTimeImmutable(self::MOCKED_NOW);
        foreach (IndicationRawFactory::createMany(20) as $raw) {
            $createdAt = $raw->getCreatedAt();
            self::assertNotNull($createdAt);
            self::assertLessThanOrEqual($now, $createdAt);
            self::assertGreaterThanOrEqual($now->modify('-3650 days'), $createdAt);
        }
    }

    public function testMciCaseDatesLieInTheTenYearsBeforeTheMockedClock(): void
    {
        foreach (MciCaseFactory::createMany(20) as $case) {
            $this->assertWindow($case->getCreatedAt(), $case->getArrivalAt());
        }
    }

    private function assertWindow(?\DateTimeImmutable $createdAt, ?\DateTimeImmutable $arrivalAt): void
    {
        self::assertNotNull($createdAt);
        self::assertNotNull($arrivalAt);
        $now = new \DateTimeImmutable(self::MOCKED_NOW);

        self::assertLessThanOrEqual($now, $createdAt);
        self::assertGreaterThanOrEqual($now->modify('-3650 days'), $createdAt);
        $minutes = ($arrivalAt->getTimestamp() - $createdAt->getTimestamp()) / 60;
        self::assertGreaterThanOrEqual(1, $minutes);
        self::assertLessThanOrEqual(60, $minutes);
    }
}
