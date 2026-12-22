<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\SummarizedReport;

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
use App\Statistics\Application\CellSuppression\CellSuppressionContext;
use App\Statistics\Application\Contract\AllocationStatsProjectionRebuildInterface;
use App\Statistics\Application\DTO\StatisticsContext;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\DTO\StatisticsFilterPeriod;
use App\Statistics\Application\DTO\StatisticsFilterScope;
use App\Statistics\Application\SummarizedReport\Monthly\Dto\MonthlyReportView;
use App\Statistics\Application\SummarizedReport\Monthly\MonthlyReportBuilder;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Factory\UserFactory;

/**
 * The mean transport time follows the allocation count of its month (#2790).
 *
 * Fixture, three foreign hospitals, every transport 20 minutes long: February 2024: 5 allocations each (15),
 * March 2024: 3 allocations each (9, so the count shows "< 10" to a viewer who is not an administrator).
 * The mean also needs 10 valid transport times (#2869): an allocation that arrived before it was created has none.
 */
final class MonthlyReportBuilderMeanTransportTest extends DatabaseKernelTestCase
{
    public function testAHiddenCountHidesTheMeanTransportTimeAndItsChange(): void
    {
        $this->seed(['2024-02-15' => 5, '2024-03-15' => 3]);

        $view = $this->build(2024, 3, new CellSuppressionContext([999_999]));

        self::assertNotNull($view->allocationCountSuppressionLabel);
        self::assertSame([null, null], [$view->meanTransportMinutes, $view->meanTransportMomMinutes]);
    }

    public function testAHiddenPreviousMonthHidesOnlyTheChange(): void
    {
        $this->seed(['2024-02-15' => 3, '2024-03-15' => 5]);

        $view = $this->build(2024, 3, new CellSuppressionContext([999_999]));

        self::assertNull($view->allocationCountSuppressionLabel);
        self::assertSame([20.0, null], [$view->meanTransportMinutes, $view->meanTransportMomMinutes]);
    }

    public function testAMeanOfTooFewValuesShowsTheValuesText(): void
    {
        // March: 5 allocations per hospital, 3 of them without a valid transport time, so 15 cases but 6 values.
        $this->seed(['2024-02-15' => 5, '2024-03-15' => 5], ['2024-03-15' => 3]);

        $view = $this->build(2024, 3, new CellSuppressionContext([999_999]));

        self::assertNull($view->allocationCountSuppressionLabel);
        self::assertSame([null, null, '< 10 values', null], [$view->meanTransportMinutes, $view->meanTransportMomMinutes, $view->meanTransportSuppressionLabel, $view->meanTransportObservations]);
    }

    public function testAShownMeanGivesTheNumberOfItsValues(): void
    {
        $this->seed(['2024-02-15' => 5, '2024-03-15' => 5], ['2024-03-15' => 1]);

        $view = $this->build(2024, 3, new CellSuppressionContext([999_999]));

        // 15 allocations, 12 with a valid transport time of 20 minutes.
        self::assertSame([20.0, 0.0, null, 12], [$view->meanTransportMinutes, $view->meanTransportMomMinutes, $view->meanTransportSuppressionLabel, $view->meanTransportObservations]);
    }

    public function testAdministratorsSeeTheMeanTransportTimeOfASmallMonth(): void
    {
        $this->seed(['2024-02-15' => 5, '2024-03-15' => 3]);

        $view = $this->build(2024, 3, CellSuppressionContext::none());

        self::assertSame([20.0, 0.0], [$view->meanTransportMinutes, $view->meanTransportMomMinutes]);
    }

    private function build(int $year, int $month, CellSuppressionContext $cells): MonthlyReportView
    {
        return self::getContainer()->get(MonthlyReportBuilder::class)->build(
            new StatisticsContext(
                null,
                new StatisticsFilter(StatisticsFilterScope::Public, null, null, StatisticsFilterPeriod::Month, $year, $month),
            ),
            'en',
            new \DateTimeImmutable('2024-08-15 12:00:00', new \DateTimeZone('Europe/Berlin')),
            $year,
            $month,
            $cells,
        );
    }

    /**
     * @param array<string, int> $countsPerHospitalByDay  day => allocations per hospital on it
     * @param array<string, int> $invalidPerHospitalByDay day => how many of them arrived before they were created
     */
    private function seed(array $countsPerHospitalByDay, array $invalidPerHospitalByDay = []): void
    {
        $user = UserFactory::createOne([
            'email' => sprintf('monthly-mean-%s@example.test', bin2hex(random_bytes(4))),
            'isVerified' => true,
        ]);
        $state = StateFactory::createOne();
        $dispatchArea = DispatchAreaFactory::createOne(['state' => $state]);
        SpecialityFactory::createOne();
        AssignmentFactory::createOne();
        DepartmentFactory::createOne();

        foreach (['A', 'B', 'C'] as $name) {
            $hospital = HospitalFactory::createOne([
                'owner' => $user,
                'state' => $state,
                'dispatchArea' => $dispatchArea,
                'name' => 'Monthly Mean Hospital '.$name,
            ]);
            $import = ImportFactory::createOne(['hospital' => $hospital, 'createdBy' => $user]);

            foreach ($countsPerHospitalByDay as $day => $count) {
                $createdAt = new \DateTimeImmutable($day.' 10:00:00');
                AllocationFactory::createMany($count - ($invalidPerHospitalByDay[$day] ?? 0), [
                    'import' => $import,
                    'hospital' => $hospital,
                    'state' => $state,
                    'dispatchArea' => $dispatchArea,
                    'indicationRaw' => IndicationRawFactory::createOne(),
                    'indicationNormalized' => IndicationNormalizedFactory::createOne(),
                    'createdAt' => $createdAt,
                    'arrivalAt' => $createdAt->modify('+20 minutes'),
                ]);
                for ($i = 0; $i < ($invalidPerHospitalByDay[$day] ?? 0); ++$i) {
                    AllocationFactory::createOne([
                        'import' => $import,
                        'hospital' => $hospital,
                        'state' => $state,
                        'dispatchArea' => $dispatchArea,
                        'indicationRaw' => IndicationRawFactory::createOne(),
                        'indicationNormalized' => IndicationNormalizedFactory::createOne(),
                        'createdAt' => $createdAt,
                        'arrivalAt' => $createdAt->modify('-5 minutes'),
                    ]);
                }
            }

            self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class)->rebuildForImport((int) $import->getId());
        }
    }
}
