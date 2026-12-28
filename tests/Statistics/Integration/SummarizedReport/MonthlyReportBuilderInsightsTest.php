<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\SummarizedReport;

use App\Allocation\Domain\Enum\AllocationGender;
use App\Allocation\Domain\Enum\AllocationUrgency;
use App\Allocation\Infrastructure\Factory\AllocationFactory;
use App\Allocation\Infrastructure\Factory\AssignmentFactory;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\IndicationNormalizedFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Statistics\Application\Contract\AllocationStatsProjectionRebuildInterface;
use App\Statistics\Application\DTO\StatisticsContext;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\DTO\StatisticsFilterPeriod;
use App\Statistics\Application\DTO\StatisticsFilterScope;
use App\Statistics\Application\SummarizedReport\Monthly\MonthlyReportBuilder;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;

final class MonthlyReportBuilderInsightsTest extends DatabaseKernelTestCase
{
    public function testInsightsCompareSelectedMonthAgainstPreviousMonth(): void
    {
        $user = UserFactory::createOne([
            'email' => sprintf('monthly-insights-%s@example.test', bin2hex(random_bytes(4))),
            'isVerified' => true,
        ]);
        $state = StateFactory::createOne();
        $dispatchArea = DispatchAreaFactory::createOne(['state' => $state]);
        $hospital = HospitalFactory::createOne([
            'owner' => $user,
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'name' => 'Monthly Insights Hospital',
        ]);
        SpecialityFactory::createOne();
        DepartmentFactory::createOne();
        AssignmentFactory::createOne();
        $raw = IndicationRawFactory::createOne();
        $normalized = IndicationNormalizedFactory::createOne();
        $import = ImportFactory::createOne([
            'hospital' => $hospital,
            'createdBy' => $user,
        ]);

        AllocationFactory::createMany(40, [
            'import' => $import,
            'hospital' => $hospital,
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'indicationRaw' => $raw,
            'indicationNormalized' => $normalized,
            'isWithPhysician' => false,
            'createdAt' => new \DateTimeImmutable('2024-02-10 10:00:00'),
        ]);
        AllocationFactory::createMany(40, [
            'import' => $import,
            'hospital' => $hospital,
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'indicationRaw' => $raw,
            'indicationNormalized' => $normalized,
            'isWithPhysician' => true,
            'createdAt' => new \DateTimeImmutable('2024-03-10 10:00:00'),
        ]);

        self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class)
            ->rebuildForImport((int) $import->getId());

        /** @var Connection $connection */
        $connection = self::getContainer()->get(Connection::class);
        $hospitalId = (int) $hospital->getId();
        $this->insertHospitalKpi($connection, $hospitalId, '2024-02-01', 100, 15);
        $this->insertHospitalKpi($connection, $hospitalId, '2024-03-01', 100, 3);

        /** @var MonthlyReportBuilder $builder */
        $builder = self::getContainer()->get(MonthlyReportBuilder::class);
        $view = $builder->build(
            new StatisticsContext(
                null,
                new StatisticsFilter(
                    StatisticsFilterScope::Hospital,
                    $hospitalId,
                    null,
                    StatisticsFilterPeriod::Month,
                    2024,
                    3,
                ),
            ),
            'de',
            new \DateTimeImmutable('2024-08-15 12:00:00', new \DateTimeZone('Europe/Berlin')),
            2024,
            3,
        );

        self::assertTrue($view->hasData);
        self::assertSame(40, $view->allocationCount);
        self::assertSame(100.0, $view->withPhysicianPercent);
        self::assertSame(100.0, $view->withPhysicianMomPercent);
        self::assertStringContainsString('comparison_period=month', $view->benchmarkingUrl);
        self::assertStringContainsString('comparison_month=2', $view->benchmarkingUrl);
        self::assertNotEmpty($view->insights);
        $bodies = array_map(static fn (\App\Statistics\Application\Insights\HospitalInsight $insight): string => $insight->title.' '.$insight->body, $view->insights);
        $joined = implode("\n", $bodies);
        self::assertTrue(
            str_contains($joined, 'Arztbegleitung') || str_contains($joined, 'physician') || str_contains($joined, 'Importqualität'),
            'Expected physician or quality insight vs previous month, got: '.$joined,
        );
        self::assertStringContainsString('Februar', $view->previousMonthLabel);
    }

    public function testBuildComputesKpiAndTransportMomDeltasAgainstPreviousMonth(): void
    {
        $user = UserFactory::createOne([
            'email' => sprintf('monthly-kpi-%s@example.test', bin2hex(random_bytes(4))),
            'isVerified' => true,
        ]);
        $state = StateFactory::createOne();
        $dispatchArea = DispatchAreaFactory::createOne(['state' => $state]);
        $hospital = HospitalFactory::createOne([
            'owner' => $user,
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'name' => 'Monthly KPI Hospital',
        ]);
        SpecialityFactory::createOne();
        DepartmentFactory::createOne();
        AssignmentFactory::createOne();
        $raw = IndicationRawFactory::createOne();
        $normalized = IndicationNormalizedFactory::createOne();
        $import = ImportFactory::createOne([
            'hospital' => $hospital,
            'createdBy' => $user,
        ]);

        $common = [
            'import' => $import,
            'hospital' => $hospital,
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'indicationRaw' => $raw,
            'indicationNormalized' => $normalized,
        ];
        $this->createMonth(
            [...$common, 'createdAt' => new \DateTimeImmutable('2024-02-10 10:00:00'), 'arrivalAt' => new \DateTimeImmutable('2024-02-10 10:40:00')],
            withPhysician: 2,
            resus: 5,
            male: 6,
            emergency: 2,
            inpatient: 5,
        );
        $this->createMonth(
            [...$common, 'createdAt' => new \DateTimeImmutable('2024-03-10 10:00:00'), 'arrivalAt' => new \DateTimeImmutable('2024-03-10 10:20:00')],
            withPhysician: 6,
            resus: 2,
            male: 3,
            emergency: 4,
            inpatient: 5,
        );

        self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class)
            ->rebuildForImport((int) $import->getId());

        /** @var MonthlyReportBuilder $builder */
        $builder = self::getContainer()->get(MonthlyReportBuilder::class);
        $view = $builder->build(
            new StatisticsContext(
                null,
                new StatisticsFilter(
                    StatisticsFilterScope::Hospital,
                    (int) $hospital->getId(),
                    null,
                    StatisticsFilterPeriod::Month,
                    2024,
                    3,
                ),
            ),
            'de',
            new \DateTimeImmutable('2024-08-15 12:00:00', new \DateTimeZone('Europe/Berlin')),
            2024,
            3,
        );

        self::assertTrue($view->hasData);
        self::assertSame([60.0, 40.0], [$view->withPhysicianPercent, $view->withPhysicianMomPercent]);
        self::assertSame([20.0, -30.0], [$view->resusPercent, $view->resusMomPercent]);
        self::assertSame([20.0, -20.0], [$view->meanTransportMinutes, $view->meanTransportMomMinutes]);
        self::assertSame(['bg-gender-male' => -30.0, 'bg-gender-female' => 30.0, 'bg-gender-other' => 0.0], array_column($view->genderSegments, 'percentDeltaPp', 'barClass'));
        self::assertSame(['bg-urgency-1' => 20.0, 'bg-urgency-2' => 0.0, 'bg-urgency-3' => -20.0], array_column($view->urgencySegments, 'percentDeltaPp', 'barClass'));
    }

    /**
     * Ten allocations of one month. The other cases are female and outpatient.
     *
     * @param array<string, mixed> $common
     */
    private function createMonth(array $common, int $withPhysician, int $resus, int $male, int $emergency, int $inpatient): void
    {
        for ($case = 0; $case < 10; ++$case) {
            AllocationFactory::createOne([
                ...$common,
                'isWithPhysician' => $case < $withPhysician,
                'requiresResus' => $case < $resus,
                'gender' => $case < $male ? AllocationGender::MALE : AllocationGender::FEMALE,
                'urgency' => match (true) {
                    $case < $emergency => AllocationUrgency::EMERGENCY,
                    $case < $emergency + $inpatient => AllocationUrgency::INPATIENT,
                    default => AllocationUrgency::OUTPATIENT,
                },
            ]);
        }
    }

    private function insertHospitalKpi(
        Connection $connection,
        int $hospitalId,
        string $date,
        int $recordsTotal,
        int $recordsRejected,
    ): void {
        $connection->insert('kpi_daily', [
            'date' => $date,
            'hospital_id' => $hospitalId,
            'imports_count' => 1,
            'successful_imports_count' => 1,
            'records_total' => $recordsTotal,
            'records_processed' => $recordsTotal,
            'records_rejected' => $recordsRejected,
            'failed_imports_count' => 0,
            'created_at' => new \DateTimeImmutable()->format('Y-m-d H:i:s'),
        ]);
    }
}
