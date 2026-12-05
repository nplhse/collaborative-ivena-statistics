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
use App\Statistics\Application\TopList\AbstractTopNTableReport;
use App\Statistics\Application\TopList\TopInfectionsReport;
use App\Statistics\Application\TopList\TopListRankedRow;
use App\Statistics\Application\TopList\TopOccasionsReport;
use App\Statistics\Application\TopList\TopSecondaryDiagnosesReport;
use App\Statistics\Application\TopList\TopSecondaryTransportsReport;
use App\User\Domain\Factory\UserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * 5 allocations: 2 with value A, 1 with value B and 2 without a value.
 */
#[ResetDatabase]
final class TopListMissingValuesTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use Factories;

    /**
     * @param class-string<AbstractTopNTableReport>                                       $reportClass
     * @param 'infection'|'secondaryIndicationNormalized'|'secondaryTransport'|'occasion' $field
     * @param list<array{string, int, float}>                                             $expectedRows
     */
    #[DataProvider('reportProvider')]
    public function testShareTotalFollowsWhetherMissingValuesCount(
        string $reportClass,
        string $field,
        int $expectedTotal,
        array $expectedRows,
    ): void {
        self::mockTime('2026-05-15 10:00:00');
        self::bootKernel();

        $ranking = self::getContainer()->get($reportClass)->fetchRanking($this->seed($field), 25);

        self::assertSame($expectedTotal, $ranking->totalAllocations);
        self::assertSame(
            $expectedRows,
            array_map(static fn (TopListRankedRow $row): array => [$row->label, $row->count, $row->share], $ranking->rows),
        );
    }

    /**
     * @return iterable<string, array{class-string<AbstractTopNTableReport>, 'infection'|'secondaryIndicationNormalized'|'secondaryTransport'|'occasion', int, list<array{string, int, float}>}>
     */
    public static function reportProvider(): iterable
    {
        // Missing values are left out of the rows and of the total: 2/3 = 66.7 %, 1/3 = 33.3 %.
        $withoutMissing = [['Value A', 2, 66.7], ['Value B', 1, 33.3]];

        yield 'infections' => [TopInfectionsReport::class, 'infection', 3, $withoutMissing];
        yield 'secondary diagnoses' => [TopSecondaryDiagnosesReport::class, 'secondaryIndicationNormalized', 3, $withoutMissing];
        yield 'secondary transports' => [TopSecondaryTransportsReport::class, 'secondaryTransport', 3, $withoutMissing];
        // Contrast: occasions keep an "Unknown" row, and it counts towards the total of 5: 40 %, 20 %, 40 %.
        yield 'occasions' => [TopOccasionsReport::class, 'occasion', 5, [['Value A', 2, 40.0], ['Unknown', 2, 40.0], ['Value B', 1, 20.0]]];
    }

    /**
     * @param 'infection'|'secondaryIndicationNormalized'|'secondaryTransport'|'occasion' $field
     */
    private function seed(string $field): StatisticsContext
    {
        $user = UserFactory::createOne(['username' => 'top-list-missing-'.bin2hex(random_bytes(4))]);
        $state = StateFactory::createOne(['name' => 'TopListMissingState']);
        $dispatchArea = DispatchAreaFactory::createOne(['name' => 'TopListMissingDispatch', 'state' => $state]);
        $hospital = HospitalFactory::createOne(['name' => 'TopListMissingHospital', 'state' => $state, 'dispatchArea' => $dispatchArea]);
        $import = ImportFactory::createOne(['name' => 'TopListMissingImport', 'hospital' => $hospital, 'createdBy' => $user]);

        [$valueA, $valueB] = match ($field) {
            'infection' => [InfectionFactory::createOne(['name' => 'Value A']), InfectionFactory::createOne(['name' => 'Value B'])],
            'secondaryIndicationNormalized' => [IndicationNormalizedFactory::createOne(['name' => 'Value A']), IndicationNormalizedFactory::createOne(['name' => 'Value B'])],
            'secondaryTransport' => [SecondaryTransportFactory::createOne(['name' => 'Value A']), SecondaryTransportFactory::createOne(['name' => 'Value B'])],
            'occasion' => [OccasionFactory::createOne(['name' => 'Value A']), OccasionFactory::createOne(['name' => 'Value B'])],
        };

        $common = [
            'import' => $import,
            'hospital' => $hospital,
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'speciality' => SpecialityFactory::createOne(['name' => 'TopListMissingSpec']),
            'department' => DepartmentFactory::createOne(['name' => 'TopListMissingDept']),
            'assignment' => AssignmentFactory::createOne(['name' => 'TopListMissingAssign']),
            'indicationRaw' => IndicationRawFactory::createOne(['name' => 'TopListMissingRaw']),
            'indicationNormalized' => null,
            'secondaryIndicationNormalized' => null,
            'infection' => null,
            'occasion' => null,
            'secondaryTransport' => null,
            'assessment' => null,
            'createdAt' => new \DateTimeImmutable('2026-04-01 12:00:00'),
            'arrivalAt' => new \DateTimeImmutable('2026-04-01 12:20:00'),
        ];
        AllocationFactory::createMany(2, [...$common, $field => $valueA]);
        AllocationFactory::createOne([...$common, $field => $valueB]);
        AllocationFactory::createMany(2, $common);

        self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class)->rebuildForImport($import->getId());

        return new StatisticsContext(
            $user,
            new StatisticsFilter(StatisticsFilterScope::Hospital, $hospital->getId(), null, StatisticsFilterPeriod::Last12Months),
        );
    }
}
