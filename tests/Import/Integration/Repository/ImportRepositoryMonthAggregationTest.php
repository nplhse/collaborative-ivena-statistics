<?php

declare(strict_types=1);

namespace App\Tests\Import\Integration\Repository;

use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Import\Infrastructure\Repository\ImportRepository;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Factory\UserFactory;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

final class ImportRepositoryMonthAggregationTest extends DatabaseKernelTestCase
{
    use ClockSensitiveTrait;

    private ImportRepository $repository;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->repository = self::getContainer()->get(ImportRepository::class);
    }

    public function testCountByMonthLast12MonthsAggregatesInWindowOnly(): void
    {
        // On 15 March 2026 the window starts on 1 April 2025.
        self::mockTime('2026-03-15 10:00:00');
        [$hospital, $user] = $this->seedHospital();
        ImportFactory::createOne([
            'hospital' => $hospital,
            'createdBy' => $user,
            'createdAt' => new \DateTimeImmutable('2025-04-11 00:00:00'),
            'status' => ImportStatus::COMPLETED,
        ]);
        ImportFactory::createOne([
            'hospital' => $hospital,
            'createdBy' => $user,
            'createdAt' => new \DateTimeImmutable('2025-04-14 00:00:00'),
            'status' => ImportStatus::COMPLETED,
        ]);
        ImportFactory::createOne([
            'hospital' => $hospital,
            'createdBy' => $user,
            'createdAt' => new \DateTimeImmutable('2025-05-11 00:00:00'),
            'status' => ImportStatus::FAILED,
        ]);
        ImportFactory::createOne([
            'hospital' => $hospital,
            'createdBy' => $user,
            'createdAt' => new \DateTimeImmutable('2025-03-31 00:00:00'),
            'status' => ImportStatus::COMPLETED,
        ]);

        $rows = $this->repository->countByMonthLast12Months();

        self::assertSame([
            ['year' => 2025, 'month' => 4, 'count' => 2],
            ['year' => 2025, 'month' => 5, 'count' => 1],
        ], $rows);
    }

    /**
     * @return array{0: object, 1: object}
     */
    private function seedHospital(): array
    {
        $user = UserFactory::createOne([
            'email' => sprintf('import-month-agg-%s@example.test', bin2hex(random_bytes(4))),
            'isVerified' => true,
        ]);
        $state = StateFactory::createOne();
        $dispatchArea = DispatchAreaFactory::createOne(['state' => $state]);
        $hospital = HospitalFactory::createOne([
            'owner' => $user,
            'state' => $state,
            'dispatchArea' => $dispatchArea,
        ]);

        return [$hospital, $user];
    }
}
