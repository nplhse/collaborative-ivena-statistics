<?php

declare(strict_types=1);

namespace App\Tests\Kpi\Integration\Application\Service;

use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Domain\Enum\ImportType;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Kpi\Application\Contract\AdminLinkGeneratorInterface;
use App\Kpi\Application\DTO\KpiCardDto;
use App\Kpi\Application\DTO\KpiChangeDto;
use App\Kpi\Application\Service\KpiDashboardService;
use App\Kpi\Application\Service\KpiPeriod;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use Doctrine\DBAL\Connection;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * Today is 19.11.2026 (Berlin). Current period: 21.10.–19.11.2026, previous period: 21.09.–20.10.2026.
 * Active hospitals: a delivery in the period, or not late at its start (#2656).
 */
final class KpiDashboardServiceCardsTest extends DatabaseKernelTestCase
{
    use ClockSensitiveTrait;

    private Connection $connection;

    protected function setUp(): void
    {
        self::bootKernel();
        // The EasyAdmin link generator needs the dashboard of an admin request; this test is about the numbers.
        self::getContainer()->set(AdminLinkGeneratorInterface::class, self::createStub(AdminLinkGeneratorInterface::class));
        $this->connection = self::getContainer()->get(Connection::class);
        self::mockTime('2026-11-19 10:00:00');
    }

    public function testCardsSumTheLast30DaysAndCompareThemWithThe30DaysBefore(): void
    {
        // Current period: 3 imports, 400 rows, 40 rejected → 360 imported, rejection rate 10.00 %.
        $this->insertGlobal('2026-11-19', imports: 2, total: 300, rejected: 30);
        $this->insertGlobal('2026-10-21', imports: 1, total: 100, rejected: 10);
        // Previous period: 300 rows, 40 rejected → 260 imported, rejection rate 13.33 %.
        $this->insertGlobal('2026-10-20', imports: 1, total: 200, rejected: 40);
        $this->insertGlobal('2026-09-21', imports: 1, total: 100, rejected: 0);
        // Before both periods: ignored.
        $this->insertGlobal('2026-09-20', imports: 5, total: 999, rejected: 999);

        // Too few imports for a cycle assessment, so a delivery in the period or the 30-day fallback counts (#2656).
        $a = $this->hospital(participating: true);
        $b = $this->hospital(participating: true);
        $c = $this->hospital(participating: true);
        $notParticipating = $this->hospital(participating: false);
        $this->hospital(participating: true);
        // A delivered on 1 October: active in the previous period, and in the current one by the 30-day fallback.
        $this->import($a, '2026-10-01 09:00');
        $this->insertHospital($a, '2026-10-01', successfulImports: 1);
        // B and C delivered in the current period only.
        $this->import($b, '2026-11-01 09:00');
        $this->import($c, '2026-11-19 08:00');
        $this->import($notParticipating, '2026-11-10 09:00');
        $this->insertHospital($notParticipating, '2026-11-10', successfulImports: 1);

        [$hospitals, $records, $rejection] = $this->cards();

        self::assertSame(3, $hospitals->value, 'A, B and C; not the non-participating one, not the one without an import');
        self::assertSame('kpi.card.active_hospitals.detail', $hospitals->detail?->getMessage());
        self::assertSame(['participating' => 4], $hospitals->detail->getParameters());
        self::assertEquals(new KpiChangeDto(2.0, KpiChangeDto::UNIT_COUNT), $hospitals->change, '3 − 1 (A)');

        self::assertSame(360, $records->value);
        self::assertSame(['total' => 400, 'imports' => 3], $records->detail?->getParameters());
        self::assertEquals(new KpiChangeDto(38.5, KpiChangeDto::UNIT_PERCENT), $records->change, '(360 − 260) / 260 = 38.46 %');

        self::assertSame(10.0, $rejection->value);
        self::assertTrue($rejection->isPercent);
        self::assertSame(['rejected' => 40, 'total' => 400], $rejection->detail?->getParameters());
        self::assertEquals(new KpiChangeDto(-3.33, KpiChangeDto::UNIT_POINTS, lowerIsBetter: true), $rejection->change, '10.00 − 13.33');
        self::assertSame('success', $rejection->change?->tone(), 'a lower rejection rate is an improvement');
    }

    public function testCardsWithoutDataShowNoRateAndNoComparison(): void
    {
        $this->insertGlobal('2026-11-19', imports: 1, total: 50, rejected: 5);

        [$hospitals, $records, $rejection] = $this->cards();

        self::assertSame(0, $hospitals->value);
        self::assertEquals(new KpiChangeDto(0.0, KpiChangeDto::UNIT_COUNT), $hospitals->change);
        self::assertSame(45, $records->value);
        self::assertNull($records->change?->delta, 'no records in the previous period');
        self::assertSame(10.0, $rejection->value);
        self::assertNull($rejection->change?->delta, 'no rate in the previous period');
    }

    public function testRejectionRateIsMissingWithoutRowsInThePeriod(): void
    {
        $this->insertGlobal('2026-10-20', imports: 1, total: 100, rejected: 10);

        [, $records, $rejection] = $this->cards();

        self::assertSame(0, $records->value);
        self::assertEquals(new KpiChangeDto(-100.0, KpiChangeDto::UNIT_PERCENT), $records->change);
        self::assertNull($rejection->value);
        self::assertNull($rejection->change?->delta);
    }

    public function testA90DayPeriodIsComparedWithThe90DaysBefore(): void
    {
        // 90 days: 22.08.–19.11.2026, previous: 24.05.–21.08.2026.
        $this->insertGlobal('2026-08-22', imports: 1, total: 100, rejected: 20);
        $this->insertGlobal('2026-08-21', imports: 1, total: 50, rejected: 0);
        $this->insertGlobal('2026-05-23', imports: 9, total: 999, rejected: 999); // before both periods

        [, $records, $rejection] = self::getContainer()->get(KpiDashboardService::class)->getCards(KpiPeriod::Days90)->cards;

        self::assertSame(80, $records->value);
        self::assertEquals(new KpiChangeDto(60.0, KpiChangeDto::UNIT_PERCENT), $records->change, '(80 − 50) / 50');
        self::assertSame(20.0, $rejection->value);
        self::assertEquals(new KpiChangeDto(20.0, KpiChangeDto::UNIT_POINTS, lowerIsBetter: true), $rejection->change, '20 − 0');
    }

    public function testChartHasOneEntryPerDayWithImportedRejectedAndRate(): void
    {
        $this->insertGlobal('2026-11-19', imports: 2, total: 300, rejected: 30);
        $this->insertGlobal('2026-11-17', imports: 1, total: 10, rejected: 0);
        $this->insertGlobal('2026-10-20', imports: 1, total: 100, rejected: 100); // before the 30 days

        $chart = self::getContainer()->get(KpiDashboardService::class)->getChart(KpiPeriod::Days30);

        self::assertCount(30, $chart->labels);
        self::assertSame(['21.10.', '19.11.'], [$chart->labels[0], $chart->labels[29]]);
        self::assertSame([10, 0, 270], \array_slice($chart->importedPerDay, 27));
        self::assertSame([0, 0, 30], \array_slice($chart->rejectedPerDay, 27));
        self::assertSame([0.0, null, 10.0], \array_slice($chart->rejectionRatePerDay, 27), 'no rows read on 18.11., no rate');
    }

    public function testChartOf90DaysShowsTheAveragePerDayOfEachCalendarWeek(): void
    {
        // 90 days: Saturday 22.08. to Thursday 19.11.2026; the first week has 2 days, the last one 4.
        $this->insertGlobal('2026-08-22', imports: 1, total: 100, rejected: 20);
        $this->insertGlobal('2026-11-16', imports: 1, total: 60, rejected: 0);
        $this->insertGlobal('2026-11-19', imports: 1, total: 140, rejected: 40);

        $chart = self::getContainer()->get(KpiDashboardService::class)->getChart(KpiPeriod::Days90);

        self::assertCount(14, $chart->labels);
        self::assertSame(['17.08.', '16.11.'], [$chart->labels[0], $chart->labels[13]], 'Mondays');
        self::assertSame([40, 10, 20.0], [$chart->importedPerDay[0], $chart->rejectedPerDay[0], $chart->rejectionRatePerDay[0]], '80 and 20 over 2 days');
        self::assertSame([40, 10, 20.0], [$chart->importedPerDay[13], $chart->rejectedPerDay[13], $chart->rejectionRatePerDay[13]], '160 and 40 over 4 days');
        self::assertSame([0, 0, null], [$chart->importedPerDay[1], $chart->rejectedPerDay[1], $chart->rejectionRatePerDay[1]]);
    }

    public function testChartOfAYearHasOneEntryPerCalendarMonth(): void
    {
        // 365 days: 20.11.2025 to 19.11.2026, 13 months, the first and the last partial.
        $this->insertGlobal('2025-11-20', imports: 1, total: 110, rejected: 0);
        $this->insertGlobal('2026-02-10', imports: 1, total: 280, rejected: 28);

        $chart = self::getContainer()->get(KpiDashboardService::class)->getChart(KpiPeriod::Days365);

        self::assertCount(13, $chart->labels);
        self::assertSame(['11/2025', '02/2026', '11/2026'], [$chart->labels[0], $chart->labels[3], $chart->labels[12]]);
        self::assertSame([10, 9, 0], [$chart->importedPerDay[0], $chart->importedPerDay[3], $chart->importedPerDay[12]], '110 / 11 days, 252 / 28 days');
        self::assertSame([1, 10.0], [$chart->rejectedPerDay[3], $chart->rejectionRatePerDay[3]]);
    }

    public function testAllDataStartsWithTheFirstGlobalRowAndHasNoComparison(): void
    {
        $this->insertGlobal('2026-11-18', imports: 1, total: 100, rejected: 10);
        $this->insertGlobal('2026-11-16', imports: 1, total: 100, rejected: 30);
        $hospital = $this->hospital(participating: true);
        $this->import($hospital, '2026-11-17 09:00');

        $service = self::getContainer()->get(KpiDashboardService::class);
        [$hospitals, $records, $rejection] = $service->getCards(KpiPeriod::All)->cards;
        $chart = $service->getChart(KpiPeriod::All);

        self::assertSame([1, 160, 20.0], [$hospitals->value, $records->value, $rejection->value]);
        self::assertSame([null, null, null], [$hospitals->change, $records->change, $rejection->change]);
        self::assertSame(['11/2026'], $chart->labels, '16.11. to today, one month');
        self::assertSame([40, 10, 20.0], [$chart->importedPerDay[0], $chart->rejectedPerDay[0], $chart->rejectionRatePerDay[0]], '160 and 40 over 4 days');
    }

    public function testAChartOfAllDataOverMoreThan36MonthsHasOneEntryPerCalendarYear(): void
    {
        // First row 01.03.2023: 45 months up to today, so years 2023 (306 days), 2024, 2025 and 2026 (323 days).
        $this->insertGlobal('2023-03-01', imports: 1, total: 612, rejected: 0);
        $this->insertGlobal('2026-01-10', imports: 1, total: 646, rejected: 323);

        $chart = self::getContainer()->get(KpiDashboardService::class)->getChart(KpiPeriod::All);

        self::assertSame(['2023', '2024', '2025', '2026'], $chart->labels);
        self::assertSame([2, 0, 0, 1], $chart->importedPerDay, '612 / 306 days, 323 / 323 days');
        self::assertSame([0.0, null, null, 50.0], $chart->rejectionRatePerDay);
    }

    /**
     * @return list<KpiCardDto>
     */
    private function cards(): array
    {
        return self::getContainer()->get(KpiDashboardService::class)->getCards(KpiPeriod::Days30)->cards;
    }

    private function import(int $hospitalId, string $createdAt): void
    {
        ImportFactory::createOne([
            'hospital' => HospitalFactory::find($hospitalId),
            'createdAt' => new \DateTimeImmutable($createdAt),
            'status' => ImportStatus::COMPLETED,
            'type' => ImportType::ALLOCATION,
        ]);
    }

    private function hospital(bool $participating): int
    {
        $state = StateFactory::createOne();
        $hospital = HospitalFactory::createOne([
            'state' => $state,
            'dispatchArea' => DispatchAreaFactory::createOne(['state' => $state]),
            'isParticipating' => $participating,
        ]);

        return (int) $hospital->getId();
    }

    private function insertGlobal(string $date, int $imports, int $total, int $rejected): void
    {
        $this->insertRow(null, $date, $imports, $imports, $total, $rejected);
    }

    private function insertHospital(int $hospitalId, string $date, int $successfulImports): void
    {
        $this->insertRow($hospitalId, $date, 1, $successfulImports, 10, 0);
    }

    private function insertRow(?int $hospitalId, string $date, int $imports, int $successfulImports, int $total, int $rejected): void
    {
        $this->connection->insert('kpi_daily', [
            'date' => $date,
            'hospital_id' => $hospitalId,
            'imports_count' => $imports,
            'successful_imports_count' => $successfulImports,
            'records_total' => $total,
            'records_processed' => $total,
            'records_rejected' => $rejected,
            'failed_imports_count' => 0,
            'created_at' => '2026-11-19 10:00:00',
        ]);
    }
}
