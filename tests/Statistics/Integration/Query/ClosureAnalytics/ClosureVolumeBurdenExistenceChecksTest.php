<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Query\ClosureAnalytics;

use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\DTO\StatisticsFilterPeriod;
use App\Statistics\Application\DTO\StatisticsFilterScope;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Statistics\Application\TimeSeries\TimeSeriesGrain;
use App\Statistics\ClosureAnalytics\Application\DTO\ClosureAnalyticsCriteria;
use App\Statistics\ClosureAnalytics\Infrastructure\Query\ClosureTemporalQuery;
use App\Statistics\ClosureAnalytics\Infrastructure\Query\ClosureVolumeProjectionQuery;
use App\Tests\Statistics\Support\RebuildsClosureAnalysis;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * The two existence checks of the volume burden frame (#1195):
 *
 * - `ClosureTemporalQuery::hasClosures()` answers what `fetchMetrics()->closureCount > 0` answered before, for the same
 *   criteria. Fixture: one hospital, one emergency closure on 1 June 2026, 08:00–10:00, department "Burden A", reason
 *   `no_bed_capacity`.
 * - `ClosureVolumeProjectionQuery::hasRows()` answers whether `closure_volume_hour` has a row of the hospitals.
 */
#[ResetDatabase]
final class ClosureVolumeBurdenExistenceChecksTest extends KernelTestCase
{
    use Factories;
    use RebuildsClosureAnalysis;

    /**
     * @return iterable<string, array{string, string, bool, list<string>, list<string>, bool}>
     */
    public static function criteriaProvider(): iterable
    {
        // period from, period to (exclusive), other department only, care levels, reasons, expected
        yield 'period with the closure' => ['2026-06-01', '2026-06-02', false, [], [], true];
        yield 'period partly covering the closure' => ['2026-05-01', '2026-06-01 09:00', false, [], [], true];
        yield 'period after the closure' => ['2026-06-02', '2026-06-03', false, [], [], false];
        yield 'period ending when the closure starts' => ['2026-05-31', '2026-06-01 08:00', false, [], [], false];
        yield 'other department' => ['2026-06-01', '2026-06-02', true, [], [], false];
        yield 'matching care level' => ['2026-06-01', '2026-06-02', false, ['emergency'], [], true];
        yield 'other care level' => ['2026-06-01', '2026-06-02', false, ['inpatient'], [], false];
        yield 'matching reason' => ['2026-06-01', '2026-06-02', false, [], ['no_bed_capacity'], true];
        yield 'other reason' => ['2026-06-01', '2026-06-02', false, [], ['technical_fault'], false];
    }

    /**
     * @param list<string> $careLevels
     * @param list<string> $reasons
     */
    #[DataProvider('criteriaProvider')]
    public function testHasClosuresAnswersLikeTheClosureCount(string $from, string $to, bool $otherDepartment, array $careLevels, array $reasons, bool $expected): void
    {
        $criteria = $this->criteria($from, $to, $otherDepartment, $careLevels, $reasons);
        $query = self::getContainer()->get(ClosureTemporalQuery::class);

        $hasClosures = $query->hasClosures($criteria);
        $formerCheck = $query->fetchMetrics($criteria)->closureCount > 0;

        self::assertSame([$expected, $expected], [$hasClosures, $formerCheck]);
    }

    public function testHasRowsOnlyForHospitalsWithVolumeHours(): void
    {
        self::bootKernel();
        $connection = self::getContainer()->get(Connection::class);
        // Hospital 7 has a volume hour; hospital 8 has a population row without any measure, which the view leaves out.
        $connection->executeStatement("INSERT INTO closure_volume_population_hour (event_id, scope, hospital_id, speciality_id, department_id, bucket_start, emergency_bucket_end) VALUES (1, 'department', 7, 1, 1, '2026-06-01 08:00:00', '2026-06-01 09:00:00')");
        $connection->executeStatement("INSERT INTO closure_volume_population_hour (event_id, scope, hospital_id, speciality_id, department_id, bucket_start) VALUES (2, 'department', 8, 1, 1, '2026-06-01 08:00:00')");
        $query = self::getContainer()->get(ClosureVolumeProjectionQuery::class);

        $answers = [$query->hasRows([7]), $query->hasRows([8]), $query->hasRows([8, 7]), $query->hasRows([9]), $query->hasRows([])];

        self::assertSame([true, false, true, false, false], $answers);
    }

    /**
     * @param list<string> $careLevels
     * @param list<string> $reasons
     */
    private function criteria(string $from, string $to, bool $otherDepartment, array $careLevels, array $reasons): ClosureAnalyticsCriteria
    {
        self::bootKernel();
        $user = UserFactory::createOne();
        $state = StateFactory::createOne();
        $dispatch = DispatchAreaFactory::createOne(['state' => $state]);
        $hospital = HospitalFactory::createOne(['state' => $state, 'dispatchArea' => $dispatch]);
        $speciality = SpecialityFactory::createOne();
        $department = DepartmentFactory::createOne(['name' => 'Burden A']);
        $other = DepartmentFactory::createOne(['name' => 'Burden B']);
        $import = ImportFactory::createOne(['hospital' => $hospital, 'createdBy' => $user]);
        self::getContainer()->get(Connection::class)->insert('closure_interval', [
            'hospital_id' => $hospital->getId(),
            'import_id' => $import->getId(),
            'speciality_id' => $speciality->getId(),
            'department_id' => $department->getId(),
            'starts_at' => '2026-06-01 08:00:00',
            'ends_at' => '2026-06-01 10:00:00',
            'care_level' => 'emergency',
            'reason' => 'no_bed_capacity',
            'facility_kind' => 'clinic',
            'closure_unit' => 'Burden unit',
            'source_group_id' => 'burden-group',
            'source_recorded_at' => '2026-06-01 08:00:00',
            'source_changed_at' => '2026-06-01 08:00:00',
        ]);
        $this->rebuildClosureAnalysis();

        return new ClosureAnalyticsCriteria(
            new StatisticsScopeCriteria([$hospital->getId()]),
            new StatisticsPeriodBounds(new \DateTimeImmutable($from), new \DateTimeImmutable($to)),
            TimeSeriesGrain::Day,
            new StatisticsFilter(StatisticsFilterScope::Hospital, $hospital->getId(), null, StatisticsFilterPeriod::Month, 2026, 6),
            $otherDepartment ? [$other->getId()] : [],
            [],
            $careLevels,
            $reasons,
            hospitalIds: [$hospital->getId()],
        );
    }
}
