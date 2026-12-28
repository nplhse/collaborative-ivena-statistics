<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Application\Overview;

use App\Allocation\Domain\Enum\HospitalLocation;
use App\Allocation\Domain\Enum\HospitalTier;
use App\Allocation\Infrastructure\Factory\AllocationFactory;
use App\Allocation\Infrastructure\Factory\AssignmentFactory;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\IndicationNormalizedFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Domain\Enum\ImportType;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Statistics\Application\Contract\AllocationStatsProjectionRebuildInterface;
use App\Statistics\Application\DTO\StatisticsContext;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\DTO\StatisticsFilterPeriod;
use App\Statistics\Application\DTO\StatisticsFilterScope;
use App\Statistics\Application\Overview\Dto\OverviewSelfBenchmarkFrameViewModel;
use App\Statistics\Application\Overview\OverviewSelfBenchmarkFrameFactory;
use App\Statistics\Benchmarking\Application\DTO\BenchmarkMetric;
use App\Statistics\Benchmarking\Application\DTO\BenchmarkMetricKey;
use App\Tests\Support\Foundry\CreatesDataForTheClass;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use DAMA\DoctrineTestBundle\PHPUnit\ShareSetUpBeforeClassChanges;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpFoundation\Request;

use function Zenstruck\Foundry\Persistence\flush_after;

/**
 * #1071: the overview compares with the previous period of the same length.
 *
 * "Now" is 2026-11-13 10:00. Fixture for one hospital:
 * - 100 allocations on 5 October (inside 1–13 October),
 * - 40 allocations on 20 October (after the 13th, so outside the running-month comparison),
 * - 125 allocations on 5 November,
 * - one import, which covers 1 October to 13 November.
 *
 * Expected by hand for the running month November:
 * - comparison period 1 October 00:00 – 13 October 10:00 → 100 allocations,
 * - volume +25.0% (125 against 100),
 * - cases per day over 12 days on both sides: 125 / 12 = 10.4 and 100 / 12 = 8.3.
 * For the complete month October (140) no data was delivered for September, so there is no comparison (#3297). For all time there is no comparison and no insight.
 * The fixture is created once for the class (#2817).
 */
#[ShareSetUpBeforeClassChanges]
final class OverviewSelfBenchmarkFrameFactoryTest extends DatabaseKernelTestCase
{
    use ClockSensitiveTrait;
    use CreatesDataForTheClass;

    private static int $userId = 0;

    private static int $hospitalId = 0;

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        [self::$userId, self::$hospitalId] = self::createDataForTheClass(static fn (): array => self::createFixture());
    }

    protected function setUp(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-11-13 10:00:00'));
    }

    public function testRunningMonthIsComparedWithTheSameDaysOfThePreviousMonth(): void
    {
        [$user, $hospitalId] = $this->fixture();

        $frame = $this->frame($user, $hospitalId, StatisticsFilterPeriod::Month, 11);

        self::assertTrue($frame->hasComparison());
        self::assertSame('2026-10-01', $frame->comparisonFirstDay()?->format('Y-m-d'));
        self::assertSame('2026-10-13', $frame->comparisonLastDay()?->format('Y-m-d'));

        $casesPerDay = $this->metric($frame, BenchmarkMetricKey::CasesPerDay);
        self::assertSame(10.4, $casesPerDay->primaryValue);
        self::assertSame(8.3, $casesPerDay->comparisonValue);

        self::assertNotSame([], $frame->hospitalInsights);
        self::assertSame('Allocation volume', $frame->hospitalInsights[0]->title);
        self::assertSame('+25.0% allocations compared with the same days of the previous month.', $frame->hospitalInsights[0]->body);
    }

    public function testAPreviousPeriodWithoutDataIsLeftOut(): void
    {
        [$user, $hospitalId] = $this->fixture();

        $frame = $this->frame($user, $hospitalId, StatisticsFilterPeriod::Month, 10);

        self::assertFalse($frame->hasComparison());
        self::assertTrue($frame->comparisonLacksData);
        self::assertTrue($frame->namesMissingData);
        self::assertSame([], $frame->hospitalInsights);
    }

    /**
     * 2026 runs since 316 days and has 265 allocations: 265 / 316 = 0.8. The whole year would give 265 / 365 = 0.7.
     */
    public function testARunningPeriodWithoutComparisonDividesByTheDaysSoFar(): void
    {
        [$user, $hospitalId] = $this->fixture();

        $frame = $this->frame($user, $hospitalId, StatisticsFilterPeriod::Year, null);

        self::assertFalse($frame->hasComparison());
        self::assertSame(0.8, $this->metric($frame, BenchmarkMetricKey::CasesPerDay)->primaryValue);
    }

    public function testAllTimeHasNoComparisonAndNoInsights(): void
    {
        [$user, $hospitalId] = $this->fixture();

        $frame = $this->frame($user, $hospitalId, StatisticsFilterPeriod::AllTime, null);

        self::assertFalse($frame->hasComparison());
        self::assertNull($frame->comparisonFirstDay());
        self::assertSame([], $frame->hospitalInsights);
    }

    /**
     * #3292: only one hospital contributes to 1-13 October, so its figures fail the comparison rule for a viewer
     * without own hospitals.
     */
    public function testAPreviousPeriodThatFailsTheComparisonRuleIsLeftOut(): void
    {
        $filter = new StatisticsFilter(StatisticsFilterScope::Public, null, null, StatisticsFilterPeriod::Month, 2026, 11);

        $frame = self::getContainer()->get(OverviewSelfBenchmarkFrameFactory::class)->build(
            Request::create('/statistics/'),
            new StatisticsContext(null, $filter),
            'November 2026',
        );

        self::assertTrue($frame->comparisonWithheld);
        self::assertFalse($frame->hasComparison());
        self::assertSame([], $frame->hospitalInsights);
    }

    private function frame(User $user, int $hospitalId, StatisticsFilterPeriod $period, ?int $month): OverviewSelfBenchmarkFrameViewModel
    {
        $filter = new StatisticsFilter(
            StatisticsFilterScope::Hospital,
            $hospitalId,
            null,
            $period,
            StatisticsFilterPeriod::AllTime === $period ? null : 2026,
            $month,
        );

        return self::getContainer()->get(OverviewSelfBenchmarkFrameFactory::class)->build(
            Request::create('/statistics/'),
            new StatisticsContext($user, $filter),
            'November 2026',
        );
    }

    private function metric(OverviewSelfBenchmarkFrameViewModel $frame, BenchmarkMetricKey $key): BenchmarkMetric
    {
        foreach ($frame->kpiMetrics as $metric) {
            if ($metric->key === $key) {
                return $metric;
            }
        }

        self::fail(sprintf('Metric %s missing', $key->value));
    }

    /**
     * @return array{User, int}
     */
    private function fixture(): array
    {
        $user = self::getContainer()->get(EntityManagerInterface::class)->find(User::class, self::$userId);
        self::assertInstanceOf(User::class, $user);

        return [$user, self::$hospitalId];
    }

    /**
     * @return array{int, int} ids of the user and the hospital
     */
    private static function createFixture(): array
    {
        $user = UserFactory::new()->asAdmin()->create(['username' => 'overview-cmp-'.bin2hex(random_bytes(4))]);
        $state = StateFactory::createOne(['name' => 'OverviewCmpState']);
        $dispatchArea = DispatchAreaFactory::createOne(['name' => 'OverviewCmpDispatch', 'state' => $state]);
        $hospital = HospitalFactory::createOne([
            'name' => 'OverviewCmpHospital',
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'tier' => HospitalTier::FULL,
            'location' => HospitalLocation::URBAN,
        ]);

        // Every relation is passed explicitly, so the 265 allocations do not each look up random related rows.
        $related = [
            'speciality' => SpecialityFactory::createOne(['name' => 'OverviewCmpSpec']),
            'department' => DepartmentFactory::createOne(['name' => 'OverviewCmpDept']),
            'assignment' => AssignmentFactory::createOne(['name' => 'OverviewCmpAssign']),
            'indicationRaw' => IndicationRawFactory::createOne(['name' => 'OverviewCmpRaw', 'code' => 912_371]),
            'infection' => null,
            'occasion' => null,
            'secondaryTransport' => null,
            'assessment' => null,
        ];
        $indication = IndicationNormalizedFactory::createOne(['name' => 'OverviewCmpNorm']);

        $import = ImportFactory::createOne([
            'name' => 'OverviewCmpImport',
            'hospital' => $hospital,
            'createdBy' => $user,
            'type' => ImportType::ALLOCATION,
            'status' => ImportStatus::COMPLETED,
            'exportStartsAt' => new \DateTimeImmutable('2026-10-01 00:00:00'),
            'exportEndsAt' => new \DateTimeImmutable('2026-11-14 00:00:00'),
        ]);

        flush_after(static function () use ($related, $import, $hospital, $state, $dispatchArea, $indication): void {
            foreach (['2026-10-05 10:00:00' => 100, '2026-10-20 10:00:00' => 40, '2026-11-05 10:00:00' => 125] as $createdAt => $count) {
                $at = new \DateTimeImmutable($createdAt);
                AllocationFactory::createMany($count, [
                    ...$related,
                    'import' => $import,
                    'hospital' => $hospital,
                    'state' => $state,
                    'dispatchArea' => $dispatchArea,
                    'indicationNormalized' => $indication,
                    'createdAt' => $at,
                    'arrivalAt' => $at->modify('+20 minutes'),
                ]);
            }
        });

        self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class)->rebuildForImport($import->getId());

        return [(int) $user->getId(), (int) $hospital->getId()];
    }
}
