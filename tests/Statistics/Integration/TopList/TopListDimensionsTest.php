<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\TopList;

use App\Allocation\Infrastructure\Factory\AllocationFactory;
use App\Allocation\Infrastructure\Factory\AssignmentFactory;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\IndicationNormalizedFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Allocation\Infrastructure\Factory\InfectionFactory;
use App\Allocation\Infrastructure\Factory\OccasionFactory;
use App\Allocation\Infrastructure\Factory\SecondaryTransportFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Statistics\Application\Contract\AllocationStatsProjectionRebuildInterface;
use App\Statistics\Application\DTO\StatisticsContext;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\DTO\StatisticsFilterPeriod;
use App\Statistics\Application\DTO\StatisticsFilterScope;
use App\Statistics\Application\TopList\TopAssignmentsReport;
use App\Statistics\Application\TopList\TopDepartmentsReport;
use App\Statistics\Application\TopList\TopDiagnosesReport;
use App\Statistics\Application\TopList\TopInfectionsReport;
use App\Statistics\Application\TopList\TopListDefinitionInterface;
use App\Statistics\Application\TopList\TopListRankedRow;
use App\Statistics\Application\TopList\TopOccasionsReport;
use App\Statistics\Application\TopList\TopSecondaryDiagnosesReport;
use App\Statistics\Application\TopList\TopSecondaryTransportsReport;
use App\Statistics\Application\TopList\TopSpecialitiesReport;
use App\User\Domain\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * One allocation with a value in every dimension; each report ranks its own column (#2817).
 */
#[ResetDatabase]
final class TopListDimensionsTest extends KernelTestCase
{
    use ClockSensitiveTrait;

    /** @var array<class-string<TopListDefinitionInterface>, string> */
    private const array EXPECTED_LABEL = [
        TopDepartmentsReport::class => 'Dimension Department',
        TopAssignmentsReport::class => 'Dimension Assignment',
        TopSpecialitiesReport::class => 'Dimension Speciality',
        TopOccasionsReport::class => 'Dimension Occasion',
        TopInfectionsReport::class => 'Dimension Infection',
        TopSecondaryTransportsReport::class => 'Dimension Secondary Transport',
        TopDiagnosesReport::class => 'Dimension Diagnosis',
        TopSecondaryDiagnosesReport::class => 'Dimension Secondary Diagnosis',
    ];

    public function testEveryReportRanksItsOwnDimension(): void
    {
        self::mockTime('2026-05-15 10:00:00');
        self::bootKernel();
        $context = $this->seed();

        foreach (self::EXPECTED_LABEL as $reportClass => $label) {
            $ranking = self::getContainer()->get($reportClass)->fetchRanking($context, 25);

            self::assertSame(
                [[$label, 1]],
                array_map(static fn (TopListRankedRow $row): array => [$row->label, $row->count], $ranking->rows),
                $reportClass,
            );
        }
    }

    private function seed(): StatisticsContext
    {
        $user = UserFactory::createOne(['username' => 'top-list-dimensions']);
        $state = StateFactory::createOne(['name' => 'Dimension State']);
        $dispatchArea = DispatchAreaFactory::createOne(['name' => 'Dimension Dispatch', 'state' => $state]);
        $hospital = HospitalFactory::createOne(['name' => 'Dimension Hospital', 'state' => $state, 'dispatchArea' => $dispatchArea]);
        $import = ImportFactory::createOne(['name' => 'Dimension Import', 'hospital' => $hospital, 'createdBy' => $user]);

        AllocationFactory::createOne([
            'import' => $import,
            'hospital' => $hospital,
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'department' => DepartmentFactory::createOne(['name' => 'Dimension Department']),
            'assignment' => AssignmentFactory::createOne(['name' => 'Dimension Assignment']),
            'speciality' => SpecialityFactory::createOne(['name' => 'Dimension Speciality']),
            'occasion' => OccasionFactory::createOne(['name' => 'Dimension Occasion']),
            'infection' => InfectionFactory::createOne(['name' => 'Dimension Infection']),
            'secondaryTransport' => SecondaryTransportFactory::createOne(['name' => 'Dimension Secondary Transport']),
            'indicationRaw' => IndicationRawFactory::createOne(['name' => 'Dimension Raw']),
            'indicationNormalized' => IndicationNormalizedFactory::createOne(['name' => 'Dimension Diagnosis']),
            'secondaryIndicationNormalized' => IndicationNormalizedFactory::createOne(['name' => 'Dimension Secondary Diagnosis']),
            'assessment' => null,
            'createdAt' => new \DateTimeImmutable('2026-04-01 12:00:00'),
            'arrivalAt' => new \DateTimeImmutable('2026-04-01 12:20:00'),
        ]);

        self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class)->rebuildForImport($import->getId());

        return new StatisticsContext(
            $user,
            new StatisticsFilter(StatisticsFilterScope::Hospital, $hospital->getId(), null, StatisticsFilterPeriod::Last12Months),
        );
    }
}
