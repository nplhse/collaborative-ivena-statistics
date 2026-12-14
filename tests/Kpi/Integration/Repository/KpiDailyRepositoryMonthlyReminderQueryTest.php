<?php

declare(strict_types=1);

namespace App\Tests\Kpi\Integration\Repository;

use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Kpi\Infrastructure\Repository\KpiDailyRepository;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * Today is 15.06.2026 (Berlin). The last 30 days are 17.05.2026 to 15.06.2026, both included.
 */
final class KpiDailyRepositoryMonthlyReminderQueryTest extends DatabaseKernelTestCase
{
    use ClockSensitiveTrait;

    private KpiDailyRepository $repository;

    private Connection $connection;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        self::mockTime('2026-06-15 10:00:00');
        $this->repository = self::getContainer()->get(KpiDailyRepository::class);
        $this->connection = self::getContainer()->get(Connection::class);
    }

    /**
     * April: 10 of 100 records rejected. May: 30 of 200 (two rows), the row of 01.06. lies outside.
     */
    #[DataProvider('provideMonths')]
    public function testRejectionRateForHospitalInRangeSumsTheRowsOfTheRange(string $from, string $toExclusive, float $expected): void
    {
        $hospitalId = $this->createHospitalId();
        $this->insertHospitalKpi($hospitalId, '2026-04-01', 100, 10);
        $this->insertHospitalKpi($hospitalId, '2026-05-01', 150, 20);
        $this->insertHospitalKpi($hospitalId, '2026-05-31', 50, 10);
        $this->insertHospitalKpi($hospitalId, '2026-06-01', 100, 50);

        $rate = $this->repository->rejectionRateForHospitalInRange($hospitalId, new \DateTimeImmutable($from), new \DateTimeImmutable($toExclusive));

        self::assertSame($expected, $rate);
    }

    /**
     * @return iterable<string, array{string, string, float}>
     */
    public static function provideMonths(): iterable
    {
        yield 'April' => ['2026-04-01', '2026-05-01', 10.0];
        yield 'May' => ['2026-05-01', '2026-06-01', 15.0];
    }

    public function testRejectionRateForHospitalInRangeIsNullWithoutData(): void
    {
        $hospitalId = $this->createHospitalId();

        $rate = $this->repository->rejectionRateForHospitalInRange($hospitalId, new \DateTimeImmutable('2026-04-01'), new \DateTimeImmutable('2026-05-01'));

        self::assertNull($rate);
    }

    public function testParticipatingHospitalsWithASuccessfulImportInTheLast30Days(): void
    {
        $first = $this->createHospitalId();
        $second = $this->createHospitalId();
        $withoutSuccess = $this->createHospitalId();
        $notParticipating = (int) HospitalFactory::createOne(['isParticipating' => false])->getId();
        $this->insertHospitalKpi($first, '2026-06-15', 50, 5);
        $this->insertHospitalKpi($first, '2026-06-01', 50, 5);
        $this->insertHospitalKpi($second, '2026-06-15', 40, 4);
        $this->insertHospitalKpi($withoutSuccess, '2026-06-15', 10, 1, successfulImports: 0);
        $this->insertHospitalKpi($notParticipating, '2026-06-15', 10, 0);

        $ids = $this->repository->participatingHospitalIdsWithSuccessfulImportLast30Days();

        self::assertSame([$first, $second], $ids, 'each hospital once; not without a successful import, not when not participating (#2111)');
    }

    #[DataProvider('provideBoundaryDays')]
    public function testTheLast30DaysStartThirtyDaysBackIncludingToday(string $date, int $expected): void
    {
        $this->insertHospitalKpi($this->createHospitalId(), $date, 50, 5);

        self::assertCount($expected, $this->repository->participatingHospitalIdsWithSuccessfulImportLast30Days());
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function provideBoundaryDays(): iterable
    {
        yield 'today (day 1)' => ['2026-06-15', 1];
        yield '17.05. (day 30)' => ['2026-05-17', 1];
        yield '16.05. (day 31)' => ['2026-05-16', 0];
    }

    private function createHospitalId(): int
    {
        return (int) HospitalFactory::createOne()->getId();
    }

    private function insertHospitalKpi(
        int $hospitalId,
        string $date,
        int $recordsTotal,
        int $recordsRejected,
        int $successfulImports = 1,
    ): void {
        $this->connection->insert('kpi_daily', [
            'date' => $date,
            'hospital_id' => $hospitalId,
            'imports_count' => 1,
            'successful_imports_count' => $successfulImports,
            'records_total' => $recordsTotal,
            'records_processed' => $recordsTotal,
            'records_rejected' => $recordsRejected,
            'failed_imports_count' => 0,
            'created_at' => '2026-06-15 10:00:00',
        ]);
    }
}
