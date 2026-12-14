<?php

declare(strict_types=1);

namespace App\Tests\Kpi\Integration\Application\Service;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Kpi\Application\Service\KpiAggregationService;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;

/**
 * Aggregation of one Berlin calendar day (10.05.2026) into kpi_daily. Fixture:
 *
 * | Hospital | Created (Berlin)    | Status    | Rows | Rejected | Counted                 |
 * |----------|---------------------|-----------|------|----------|-------------------------|
 * | A        | 2026-05-10 00:00:00 | Completed | 100  | 5        | yes, successful         |
 * | A        | 2026-05-10 12:00:00 | Partial   | 40   | 10       | yes, successful         |
 * | A        | 2026-05-10 23:59:59 | Failed    | 0    | 0        | yes, failed             |
 * | A        | 2026-05-10 13:00:00 | Pending   | 70   | 7        | no, not final           |
 * | A        | 2026-05-10 14:00:00 | Running   | 60   | 6        | no, not final           |
 * | A        | 2026-05-10 15:00:00 | Cancelled | 50   | 8        | no, cancelled (#1912)   |
 * | B        | 2026-05-10 09:00:00 | Cancelled | 20   | 4        | no, cancelled (#1912)   |
 * | B        | 2026-05-09 23:59:59 | Completed | 30   | 3        | no, day before          |
 * | B        | 2026-05-11 00:00:00 | Completed | 10   | 1        | no, day after           |
 *
 * Hospital A: 3 imports, 2 successful, 1 failed, 140 records (100 + 40 + 0), 15 rejected (5 + 10).
 * Hospital B: no row, its only import of the day was cancelled.
 * Global: the same as hospital A.
 */
final class KpiAggregationServiceTest extends DatabaseKernelTestCase
{
    private const string ROW_SQL = 'SELECT imports_count, successful_imports_count, failed_imports_count, records_total, records_processed, records_rejected FROM kpi_daily';

    private KpiAggregationService $service;

    private Connection $connection;

    private User $user;

    private Hospital $hospitalA;

    private Hospital $hospitalB;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->service = self::getContainer()->get(KpiAggregationService::class);
        $this->connection = self::getContainer()->get(Connection::class);
        $this->user = UserFactory::createOne(['username' => 'kpi-aggregation']);
        $this->hospitalA = HospitalFactory::createOne(['name' => 'KPI Hospital A', 'owner' => $this->user]);
        $this->hospitalB = HospitalFactory::createOne(['name' => 'KPI Hospital B', 'owner' => $this->user]);
    }

    public function testReturnsTheNumberOfRowsWrittenOnePerHospitalAndOneGlobal(): void
    {
        $this->createFixture();

        $rows = $this->service->aggregateForDate(new \DateTimeImmutable('2026-05-10'));

        self::assertSame(2, $rows);
    }

    public function testHospitalRowCountsTheFinalImportsOfTheBerlinDay(): void
    {
        $this->createFixture();

        $this->service->aggregateForDate(new \DateTimeImmutable('2026-05-10'));

        self::assertSame([
            'imports_count' => 3,
            'successful_imports_count' => 2,
            'failed_imports_count' => 1,
            'records_total' => 140,
            'records_processed' => 140,
            'records_rejected' => 15,
        ], $this->hospitalRow($this->hospitalA, '2026-05-10'));
    }

    public function testAHospitalWithOnlyCancelledImportsGetsNoRow(): void
    {
        $this->createFixture();

        $this->service->aggregateForDate(new \DateTimeImmutable('2026-05-10'));

        self::assertSame(0, (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM kpi_daily WHERE date = :date AND hospital_id = :hospitalId',
            ['date' => '2026-05-10', 'hospitalId' => $this->hospitalB->getId()],
        ));
    }

    public function testGlobalRowSumsAllHospitals(): void
    {
        $this->createFixture();

        $this->service->aggregateForDate(new \DateTimeImmutable('2026-05-10'));

        self::assertSame([
            'imports_count' => 3,
            'successful_imports_count' => 2,
            'failed_imports_count' => 1,
            'records_total' => 140,
            'records_processed' => 140,
            'records_rejected' => 15,
        ], $this->globalRow('2026-05-10'));
    }

    public function testAUtcTimeBeforeMidnightAggregatesTheNextBerlinDay(): void
    {
        $this->createFixture();

        // 22:30 UTC on 09.05.2026 is 00:30 on 10.05. in Berlin (CEST, UTC+2).
        $this->service->aggregateForDate(new \DateTimeImmutable('2026-05-09 22:30:00', new \DateTimeZone('UTC')));

        self::assertSame(15, $this->globalRow('2026-05-10')['records_rejected']);
        self::assertSame(0, $this->rowCount('2026-05-09'));
    }

    public function testWritesNoRowsForADayWithoutCountedImports(): void
    {
        $this->createImport($this->hospitalA, '2026-05-12 10:00:00', ImportStatus::PENDING, 70, 7);
        $this->createImport($this->hospitalA, '2026-05-12 11:00:00', ImportStatus::CANCELLED, 20, 2);

        $rows = $this->service->aggregateForDate(new \DateTimeImmutable('2026-05-12'));

        self::assertSame(0, $rows);
        self::assertSame(0, $this->rowCount('2026-05-12'));
    }

    public function testRunningTheDayAgainReplacesItsRows(): void
    {
        $this->createFixture();
        $this->service->aggregateForDate(new \DateTimeImmutable('2026-05-10'));
        $this->createImport($this->hospitalB, '2026-05-10 18:00:00', ImportStatus::COMPLETED, 50, 2);

        $this->service->aggregateForDate(new \DateTimeImmutable('2026-05-10'));

        self::assertSame(3, $this->rowCount('2026-05-10'));
        self::assertSame(190, $this->globalRow('2026-05-10')['records_total']);
    }

    public function testRunningADayKeepsTheRowsOfOtherDays(): void
    {
        $this->createFixture();
        $this->service->aggregateForDate(new \DateTimeImmutable('2026-05-09'));

        $this->service->aggregateForDate(new \DateTimeImmutable('2026-05-10'));

        self::assertSame(2, $this->rowCount('2026-05-09'));
    }

    private function createFixture(): void
    {
        $this->createImport($this->hospitalA, '2026-05-10 00:00:00', ImportStatus::COMPLETED, 100, 5);
        $this->createImport($this->hospitalA, '2026-05-10 12:00:00', ImportStatus::PARTIAL, 40, 10);
        $this->createImport($this->hospitalA, '2026-05-10 23:59:59', ImportStatus::FAILED, 0, 0);
        $this->createImport($this->hospitalA, '2026-05-10 13:00:00', ImportStatus::PENDING, 70, 7);
        $this->createImport($this->hospitalA, '2026-05-10 14:00:00', ImportStatus::RUNNING, 60, 6);
        $this->createImport($this->hospitalA, '2026-05-10 15:00:00', ImportStatus::CANCELLED, 50, 8);
        $this->createImport($this->hospitalB, '2026-05-10 09:00:00', ImportStatus::CANCELLED, 20, 4);
        $this->createImport($this->hospitalB, '2026-05-09 23:59:59', ImportStatus::COMPLETED, 30, 3);
        $this->createImport($this->hospitalB, '2026-05-11 00:00:00', ImportStatus::COMPLETED, 10, 1);
    }

    private function createImport(Hospital $hospital, string $berlinTime, ImportStatus $status, int $rowCount, int $rowsRejected): void
    {
        ImportFactory::createOne([
            'hospital' => $hospital,
            'createdBy' => $this->user,
            'createdAt' => new \DateTimeImmutable($berlinTime, new \DateTimeZone('Europe/Berlin')),
            'status' => $status,
            'rowCount' => $rowCount,
            'rowsPassed' => $rowCount - $rowsRejected,
            'rowsRejected' => $rowsRejected,
        ]);
    }

    /**
     * @return array<string, int>
     */
    private function hospitalRow(Hospital $hospital, string $date): array
    {
        $row = $this->connection->fetchAssociative(
            self::ROW_SQL.' WHERE date = :date AND hospital_id = :hospitalId',
            ['date' => $date, 'hospitalId' => $hospital->getId()],
        );
        self::assertIsArray($row);

        return array_map(intval(...), $row);
    }

    /**
     * @return array<string, int>
     */
    private function globalRow(string $date): array
    {
        $row = $this->connection->fetchAssociative(self::ROW_SQL.' WHERE date = :date AND hospital_id IS NULL', ['date' => $date]);
        self::assertIsArray($row);

        return array_map(intval(...), $row);
    }

    private function rowCount(string $date): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM kpi_daily WHERE date = :date', ['date' => $date]);
    }
}
