<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Query\ClosureAnalytics;

use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\DTO\StatisticsFilterPeriod;
use App\Statistics\Application\DTO\StatisticsFilterScope;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Statistics\Application\TimeSeries\TimeSeriesGrain;
use App\Statistics\ClosureAnalytics\Application\DTO\ClosureAnalyticsCriteria;
use App\Statistics\ClosureAnalytics\Infrastructure\Query\ClosureIntervalDetailQuery;
use App\Tests\Statistics\Support\RebuildsClosureAnalysis;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * The interval detail reads the source timestamps itself, since the base CTEs no longer join the sources (#2740).
 */
#[CoversClass(ClosureIntervalDetailQuery::class)]
#[ResetDatabase]
final class ClosureIntervalDetailQueryTest extends KernelTestCase
{
    use Factories;
    use RebuildsClosureAnalysis;

    public function testShowsTheLatestRecordedAndChangedTimeOfItsSources(): void
    {
        self::bootKernel();
        $user = UserFactory::createOne();
        $hospital = HospitalFactory::createOne();
        $import = ImportFactory::createOne(['hospital' => $hospital, 'createdBy' => $user]);
        $specialityId = (int) SpecialityFactory::createOne()->getId();
        $departmentId = (int) DepartmentFactory::createOne()->getId();
        $connection = self::getContainer()->get(Connection::class);
        // Two identical intervals of one unit form one analysis interval with two sources.
        foreach ([['2026-01-10 08:00:00', '2026-01-10 09:30:00'], ['2026-01-10 08:05:00', '2026-01-10 09:10:00']] as [$recorded, $changed]) {
            $connection->insert('closure_interval', [
                'hospital_id' => $hospital->getId(),
                'import_id' => $import->getId(),
                'speciality_id' => $specialityId,
                'department_id' => $departmentId,
                'starts_at' => '2026-01-10 10:00:00',
                'ends_at' => '2026-01-10 12:00:00',
                'care_level' => 'emergency',
                'reason' => 'no_bed_capacity',
                'facility_kind' => 'clinic',
                'closure_unit' => 'Unit A',
                'source_group_id' => null,
                'source_recorded_at' => $recorded,
                'source_changed_at' => $changed,
            ]);
        }
        $this->rebuildClosureAnalysis();
        $analysisId = (int) $connection->fetchOne('SELECT id FROM closure_analysis_interval');
        self::assertSame(2, (int) $connection->fetchOne('SELECT COUNT(*) FROM closure_analysis_source WHERE analysis_interval_id = ?', [$analysisId]));

        $filter = new StatisticsFilter(StatisticsFilterScope::Hospital, $hospital->getId(), null, StatisticsFilterPeriod::Year, 2026);
        $criteria = new ClosureAnalyticsCriteria(
            new StatisticsScopeCriteria([$hospital->getId()]),
            new StatisticsPeriodBounds(new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2027-01-01')),
            TimeSeriesGrain::Month,
            $filter,
        );
        $row = self::getContainer()->get(ClosureIntervalDetailQuery::class)->fetch($criteria, $analysisId);

        self::assertNotNull($row);
        self::assertSame('2026-01-10 08:05:00', $row->sourceRecordedAt?->format('Y-m-d H:i:s'));
        self::assertSame('2026-01-10 09:30:00', $row->sourceChangedAt?->format('Y-m-d H:i:s'));
    }
}
