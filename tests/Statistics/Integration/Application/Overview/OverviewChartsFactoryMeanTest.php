<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Application\Overview;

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
use App\Statistics\Application\Overview\Dto\OverviewChartsViewModel;
use App\Statistics\Application\Overview\OverviewChartsFactory;
use App\Statistics\Infrastructure\Query\Overview\GetOverviewDashboardMetricsQuery;
use App\Statistics\Infrastructure\Query\Overview\OverviewQueryCriteria;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Factory\UserFactory;

/**
 * Median age and mean transport time of the overview follow its case count (#2790).
 *
 * Fixture: three foreign hospitals, 3 allocations each on 15 March 2024 (9, so the count shows "< 10" to a viewer
 * who is not an administrator), every transport 20 minutes long.
 */
final class OverviewChartsFactoryMeanTest extends DatabaseKernelTestCase
{
    public function testAHiddenCaseCountHidesTheMeans(): void
    {
        $this->seed(['2024-03-15' => 3]);

        $charts = $this->build(new CellSuppressionContext([999_999]));

        self::assertSame([null, null], [$charts->medianAge, $charts->meanTransportMinutes]);
    }

    public function testAdministratorsSeeTheMeans(): void
    {
        $this->seed(['2024-03-15' => 3]);

        $charts = $this->build(CellSuppressionContext::none());

        self::assertSame(20.0, $charts->meanTransportMinutes);
        self::assertNotNull($charts->medianAge);
    }

    private function build(CellSuppressionContext $cells): OverviewChartsViewModel
    {
        $criteria = new OverviewQueryCriteria(
            new \DateTimeImmutable('2024-03-01 00:00:00'),
            new \DateTimeImmutable('2024-04-01 00:00:00'),
            null,
        );
        $metrics = self::getContainer()->get(GetOverviewDashboardMetricsQuery::class)($criteria);

        return self::getContainer()->get(OverviewChartsFactory::class)->build($criteria, $metrics, $cells);
    }

    /**
     * @param array<string, int> $countsPerHospitalByDay day => allocations per hospital on it
     */
    private function seed(array $countsPerHospitalByDay): void
    {
        $user = UserFactory::createOne([
            'email' => sprintf('overview-mean-%s@example.test', bin2hex(random_bytes(4))),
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
                'name' => 'Overview Mean Hospital '.$name,
            ]);
            $import = ImportFactory::createOne(['hospital' => $hospital, 'createdBy' => $user]);

            foreach ($countsPerHospitalByDay as $day => $count) {
                $createdAt = new \DateTimeImmutable($day.' 10:00:00');
                AllocationFactory::createMany($count, [
                    'import' => $import,
                    'hospital' => $hospital,
                    'state' => $state,
                    'dispatchArea' => $dispatchArea,
                    'indicationRaw' => IndicationRawFactory::createOne(),
                    'indicationNormalized' => IndicationNormalizedFactory::createOne(),
                    'createdAt' => $createdAt,
                    'arrivalAt' => $createdAt->modify('+20 minutes'),
                ]);
            }

            self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class)->rebuildForImport((int) $import->getId());
        }
    }
}
