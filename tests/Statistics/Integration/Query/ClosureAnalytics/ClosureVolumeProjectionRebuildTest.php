<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Query\ClosureAnalytics;

use App\Allocation\Domain\Entity\Department;
use App\Allocation\Domain\Entity\DispatchArea;
use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Entity\Speciality;
use App\Allocation\Domain\Entity\State;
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
use App\Import\Domain\Entity\Import;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Shared\Application\DateTime\DurationClockInterface;
use App\Statistics\Application\Contract\AllocationStatsProjectionRebuildInterface;
use App\Statistics\Application\Contract\ClosureVolumeProjectionRebuildInterface;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\DTO\StatisticsFilterPeriod;
use App\Statistics\Application\DTO\StatisticsFilterScope;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Statistics\Application\TimeSeries\TimeSeriesGrain;
use App\Statistics\ClosureAnalytics\Application\ClosureAnalyticsService;
use App\Statistics\ClosureAnalytics\Application\ClosureOverviewCache;
use App\Statistics\ClosureAnalytics\Application\DTO\ClosureAnalyticsCriteria;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeAnchorBuilder;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeBurdenCache;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeHourPlanner;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeMetricKind;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeProvisionalReason;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeQuality;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeReadModel;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeReferenceCalendar;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeReferenceConfig;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeReferenceSelector;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeSeriesScope;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeStratum;
use App\Statistics\ClosureAnalytics\Infrastructure\Monitoring\ClosureRebuildTelemetry;
use App\Statistics\ClosureAnalytics\Infrastructure\Projection\ClosureVolumeProjectionRebuilder;
use App\Statistics\ClosureAnalytics\Infrastructure\Query\ClosureCoverageQuery;
use App\Statistics\ClosureAnalytics\Infrastructure\Query\ClosureEventQuery;
use App\Tests\Statistics\Support\RebuildsClosureAnalysis;
use App\Tests\Support\Foundry\CreatesDataForTheClass;
use App\User\Domain\Factory\UserFactory;
use DAMA\DoctrineTestBundle\PHPUnit\ShareSetUpBeforeClassChanges;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
#[ShareSetUpBeforeClassChanges]
final class ClosureVolumeProjectionRebuildTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use CreatesDataForTheClass;
    use RebuildsClosureAnalysis;

    private const array SEED_ENTITIES = [
        'hospital' => Hospital::class,
        'department' => Department::class,
        'import' => Import::class,
        'foreignHospital' => Hospital::class,
        'foreignDepartment' => Department::class,
        'foreignImport' => Import::class,
        'state' => State::class,
        'dispatch' => DispatchArea::class,
        'speciality' => Speciality::class,
    ];

    /** @var array<string, int> */
    private static array $seedIds = [];

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        self::$seedIds = self::createDataForTheClass(static fn (): array => self::createComparableTuesday());
    }

    public function testBurdenCacheServesRepeatedRequestsUntilTheNextRebuild(): void
    {
        self::bootKernel();
        $seed = $this->seedComparableTuesday();
        $connection = self::getContainer()->get(Connection::class);
        $this->insertClosure($connection, $seed, $seed['departmentId'], '2026-06-02 10:00:00', '2026-06-02 11:00:00', 'cached');
        $this->insertClosure($connection, $seed, $seed['foreignDepartmentId'], '2026-06-02 10:00:00', '2026-06-02 11:00:00', 'foreign', $seed['foreignHospitalId'], $seed['foreignImportId']);
        $this->rebuildAllocations($seed['importId'], $seed['foreignImportId']);
        $this->rebuildClosureAnalysis();
        $volume = self::getContainer()->get(ClosureVolumeProjectionRebuildInterface::class);
        $volume->rebuild();
        $cache = self::getContainer()->get(ClosureVolumeBurdenCache::class);
        $criteria = $this->criteria([$seed['hospitalId']], new StatisticsPeriodBounds(
            new \DateTimeImmutable('2026-06-02 10:00:00'),
            new \DateTimeImmutable('2026-06-02 11:00:00'),
        ));

        $first = $cache->burden($criteria, ClosureVolumeStratum::Sk1);
        self::assertTrue($first->built);
        self::assertNotNull($first->observedArea);

        // Without a rebuild the stored result is served even though the projection changed underneath.
        $connection->executeStatement('DELETE FROM closure_volume_population_hour WHERE hospital_id = :hospital', ['hospital' => $seed['hospitalId']]);
        self::assertEquals($first, $cache->burden($criteria, ClosureVolumeStratum::Sk1));
        self::assertFalse(self::getContainer()->get(ClosureVolumeReadModel::class)->burden($criteria, ClosureVolumeStratum::Sk1)->built);

        // Any rebuild clears the cache, here one that only touches the other hospital.
        $volume->rebuild(null, [$seed['foreignHospitalId']]);
        self::assertFalse($cache->burden($criteria, ClosureVolumeStratum::Sk1)->built);
    }

    public function testOverviewCacheMatchesTheCalculationAndServesItUntilTheNextRebuild(): void
    {
        self::bootKernel();
        $seed = $this->seedComparableTuesday();
        $connection = self::getContainer()->get(Connection::class);
        $this->insertClosure($connection, $seed, $seed['departmentId'], '2026-06-02 10:00:00', '2026-06-02 11:00:00', 'cached');
        $this->insertClosure($connection, $seed, $seed['foreignDepartmentId'], '2026-06-02 10:00:00', '2026-06-02 11:00:00', 'foreign', $seed['foreignHospitalId'], $seed['foreignImportId']);
        $this->rebuildAllocations($seed['importId'], $seed['foreignImportId']);
        $this->rebuildClosureAnalysis();
        $volume = self::getContainer()->get(ClosureVolumeProjectionRebuildInterface::class);
        $volume->rebuild();
        $cache = self::getContainer()->get(ClosureOverviewCache::class);
        $criteria = $this->criteria([$seed['hospitalId']]);

        // One closure of one hour in the own hospital.
        $fresh = self::getContainer()->get(ClosureAnalyticsService::class)->buildOverview($criteria);
        self::assertSame([1, 60], [$fresh->metrics->closureCount, $fresh->metrics->closedMinutes]);
        self::assertEquals($fresh, $cache->overview($criteria));
        self::assertEquals($fresh->metrics, $cache->metrics($criteria));
        // Another scope is another entry: both hospitals have one closure each.
        self::assertSame(2, $cache->overview($this->criteria([$seed['hospitalId'], $seed['foreignHospitalId']]))->metrics->closureCount);

        // Without a volume rebuild the stored result is served, although a second closure is now analysed.
        $this->insertClosure($connection, $seed, $seed['departmentId'], '2026-06-02 12:00:00', '2026-06-02 12:30:00', 'later');
        $this->rebuildClosureAnalysis();
        $stored = $cache->overview($criteria);
        self::assertSame(1, $stored->metrics->closureCount);
        self::assertSame(1, $cache->metrics($criteria)->closureCount);

        // Any rebuild clears the cache, here one that only touches the other hospital.
        $volume->rebuild(null, [$seed['foreignHospitalId']]);
        $recomputed = $cache->overview($criteria);
        self::assertSame([2, 90], [$recomputed->metrics->closureCount, $recomputed->metrics->closedMinutes]);
        $recomputedMetrics = $cache->metrics($criteria);
        self::assertSame(2, $recomputedMetrics->closureCount);
    }

    public function testRebuildIsRepeatableAndUnitesOverlappingClosuresWithoutForeignLeakage(): void
    {
        self::bootKernel();
        $seed = $this->seedComparableTuesday();
        $connection = self::getContainer()->get(Connection::class);
        $first = $this->insertClosure($connection, $seed, $seed['departmentId'], '2026-06-02 10:00:00', '2026-06-02 11:00:00', 'overlap-a');
        $second = $this->insertClosure($connection, $seed, $seed['departmentId'], '2026-06-02 10:00:00', '2026-06-02 11:00:00', 'overlap-b');
        $neighbor = $this->insertClosure($connection, $seed, $seed['departmentId'], '2026-06-02 12:00:00', '2026-06-02 13:00:00', 'neighbor');
        $foreign = $this->insertClosure($connection, $seed, $seed['foreignDepartmentId'], '2026-06-02 10:00:00', '2026-06-02 11:00:00', 'foreign', $seed['foreignHospitalId'], $seed['foreignImportId']);

        $this->rebuildAllocations($seed['importId'], $seed['foreignImportId']);
        $this->rebuildClosureAnalysis();
        $volume = self::getContainer()->get(ClosureVolumeProjectionRebuildInterface::class);
        $firstEvent = $this->eventIdForClosure($connection, $first);
        $foreignEvent = $this->eventIdForClosure($connection, $foreign);
        $volume->rebuild();
        $rows = (int) $connection->fetchOne('SELECT COUNT(*) FROM closure_volume_hour');
        $volume->rebuild();

        self::assertSame($rows, (int) $connection->fetchOne('SELECT COUNT(*) FROM closure_volume_hour'));
        self::assertSame(0, (int) $connection->fetchOne(
            'SELECT COUNT(*) FROM (SELECT 1 FROM closure_volume_hour GROUP BY event_id, scope, speciality_id, department_id, metric_kind, bucket_start HAVING COUNT(*) > 1) duplicated',
        ));
        self::assertGreaterThan(0, (int) $connection->fetchOne(
            'SELECT COUNT(*) FROM closure_volume_hour WHERE event_id = :id AND scope = :scope AND in_closure = TRUE',
            ['id' => $firstEvent, 'scope' => 'speciality'],
        ));
        self::assertGreaterThan(0, (int) $connection->fetchOne(
            'SELECT COUNT(*) FROM closure_volume_hour WHERE event_id = :id',
            ['id' => $foreignEvent],
        ));

        $readModel = self::getContainer()->get(ClosureVolumeReadModel::class);
        $period = new StatisticsPeriodBounds(
            new \DateTimeImmutable('2026-06-02 10:30:00'),
            new \DateTimeImmutable('2026-06-02 11:00:00'),
        );
        $clipped = $readModel->burden($this->criteria([$seed['hospitalId']], $period), ClosureVolumeStratum::Sk1);
        self::assertTrue($clipped->built);
        self::assertEqualsWithDelta(0.5, $clipped->observedArea ?? -1, 0.001);
        self::assertEqualsWithDelta(0.5, $clipped->expectedArea ?? -1, 0.001);
        self::assertEqualsWithDelta(0.0, $clipped->absoluteDeviation ?? -1, 0.001);

        $foreignOnly = $readModel->burden($this->criteria([$seed['foreignHospitalId']], $period), ClosureVolumeStratum::Sk1);
        self::assertEqualsWithDelta(2.5, $foreignOnly->observedArea ?? -1, 0.001);
        $empty = $readModel->burden($this->criteria([]), ClosureVolumeStratum::Sk1);
        self::assertFalse($empty->built);
        self::assertNull($empty->observedArea);

        $detail = $readModel->detail($this->criteria([$seed['hospitalId']]), $firstEvent, $seed['hospitalId'], ClosureVolumeStratum::Sk1);
        self::assertTrue($detail->applicable);
        self::assertNotNull($detail->during);
        self::assertEqualsWithDelta(1.0, $detail->during->observedArea ?? -1, 0.001);
        self::assertEqualsWithDelta(1.0, $detail->during->expectedArea ?? -1, 0.001);
        self::assertFalse($detail->during->influenced);
        $windows = [];
        foreach ($detail->windows as $window) {
            $windows[$window->kind] = $window;
        }
        self::assertFalse($windows['post_1']->influenced);
        self::assertTrue($windows['post_3']->influenced);
        self::assertSame('post_1', $detail->comparison['post'] ?? null);
        self::assertNotNull($detail->comparison);
        $notAffected = $readModel->detail($this->criteria([$seed['hospitalId']]), $firstEvent, $seed['hospitalId'], ClosureVolumeStratum::Sk2);
        self::assertFalse($notAffected->applicable);
        self::assertNotSame($neighbor, $first);
        self::assertNotSame($second, $first);
    }

    public function testKnownClosureHoursLeaveTheReferenceAndLaterAssignmentsChangeIt(): void
    {
        self::bootKernel();
        $seed = $this->seedComparableTuesday();
        $connection = self::getContainer()->get(Connection::class);
        $closure = $this->insertClosure($connection, $seed, $seed['departmentId'], '2026-06-02 10:00:00', '2026-06-02 11:00:00', 'target');
        $this->rebuildAllocations($seed['importId']);
        $this->rebuildClosureAnalysis();
        $volume = self::getContainer()->get(ClosureVolumeProjectionRebuildInterface::class);
        $eventId = $this->eventIdForClosure($connection, $closure);
        $volume->rebuild();

        $before = $connection->fetchAssociative(
            "SELECT reference_mode, reference_slot_count, expected_area FROM closure_volume_hour WHERE event_id = :id AND scope = 'speciality' AND in_closure = TRUE AND metric_kind = :metric",
            ['id' => $eventId, 'metric' => 'emergency'],
        );
        self::assertIsArray($before);
        self::assertSame('weekday_hour', $before['reference_mode']);
        self::assertSame(4, (int) $before['reference_slot_count']);
        self::assertEqualsWithDelta(1.0, (float) $before['expected_area'], 0.001);

        $this->insertClosure($connection, $seed, $seed['departmentId'], '2026-05-12 10:00:00', '2026-05-12 11:00:00', 'blocked-reference');
        $volume->rebuild();
        $blocked = $connection->fetchAssociative(
            "SELECT reference_mode, expected_area, blocked_slot_count FROM closure_volume_hour WHERE event_id = :id AND scope = 'speciality' AND in_closure = TRUE AND metric_kind = :metric",
            ['id' => $eventId, 'metric' => 'emergency'],
        );
        self::assertIsArray($blocked);
        self::assertSame('day_time_bucket', $blocked['reference_mode']);
        self::assertSame(1, (int) $blocked['blocked_slot_count'], 'The closed 12 May 10:00 slot is counted, not used.');
        self::assertLessThan(1.0, (float) $blocked['expected_area']);

        AllocationFactory::createOne(self::allocation($seed, $seed['department'], '2026-05-05 10:20:00'));
        $this->rebuildAllocations($seed['importId']);
        $volume->rebuild();
        $changed = $connection->fetchOne(
            "SELECT expected_area FROM closure_volume_hour WHERE event_id = :id AND scope = 'speciality' AND in_closure = TRUE AND metric_kind = :metric",
            ['id' => $eventId, 'metric' => 'emergency'],
        );
        self::assertNotEqualsWithDelta((float) $blocked['expected_area'], (float) $changed, 0.0001);
    }

    public function testEveryPopulationGetsAllMetricsWithTheirClosureRelevance(): void
    {
        self::bootKernel();
        $seed = $this->seedComparableTuesday();
        $connection = self::getContainer()->get(Connection::class);
        $emergency = $this->insertClosure($connection, $seed, $seed['departmentId'], '2026-06-02 10:00:00', '2026-06-02 11:00:00', 'sk1-only');
        $this->rebuildAllocations($seed['importId']);
        $this->rebuildClosureAnalysis();
        self::getContainer()->get(ClosureVolumeProjectionRebuildInterface::class)->rebuild();
        $eventId = $this->eventIdForClosure($connection, $emergency);

        /** @var array<string, string> $relevance */
        $relevance = $connection->fetchAllKeyValue(
            "SELECT DISTINCT metric_kind, closure_relevance FROM closure_volume_hour WHERE event_id = :id AND scope = 'department'",
            ['id' => $eventId],
        );
        ksort($relevance);
        self::assertSame([
            'cathlab' => 'none',
            'emergency' => 'closed',
            'inpatient' => 'none',
            'outpatient' => 'none',
            'resus' => 'none',
        ], $relevance);
        self::assertSame(['department', 'hospital', 'speciality'], $connection->fetchFirstColumn(
            'SELECT DISTINCT scope FROM closure_volume_hour WHERE event_id = :id ORDER BY scope',
            ['id' => $eventId],
        ));
        $provisional = $connection->fetchAssociative(
            'SELECT bool_and(provisional) AS provisional, MIN(provisional_reason) AS reason FROM closure_volume_hour WHERE event_id = :id',
            ['id' => $eventId],
        );
        self::assertIsArray($provisional);
        self::assertTrue((bool) $provisional['provisional'], 'Import periods are not derived, so nothing confirms the window after the event.');
        self::assertSame('awaiting_allocations', $provisional['reason']);
        self::assertSame('4/4', $connection->fetchOne("SELECT metrics->>'reference_window' FROM job_run WHERE job = 'closure_rebuild' ORDER BY started_at DESC, id DESC LIMIT 1"));

        $events = self::getContainer()->get(ClosureEventQuery::class);
        $criteria = $this->criteria([$seed['hospitalId']]);
        $event = $events->fetchEvent($criteria, (string) $eventId);
        self::assertNotNull($event);
        self::assertTrue($event->provisional());
        self::assertSame(ClosureVolumeProvisionalReason::AwaitingAllocations, $event->provisionalReason);
        self::assertSame(1, $events->countEvents($this->withResultStates($criteria, ['provisional'])));
        self::assertSame(0, $events->countEvents($this->withResultStates($criteria, ['final'])));
        self::assertSame(1, $events->countEvents($this->withResultStates($criteria, ['final', 'provisional'])));

        $detail = self::getContainer()->get(ClosureVolumeReadModel::class)->detail($criteria, $eventId, $seed['hospitalId'], ClosureVolumeStratum::All);
        self::assertSame([ClosureVolumeMetricKind::Emergency], $detail->closedMetrics);
        self::assertSame(
            [ClosureVolumeMetricKind::Inpatient, ClosureVolumeMetricKind::Outpatient, ClosureVolumeMetricKind::Resus, ClosureVolumeMetricKind::Cathlab],
            $detail->comparisonMetrics,
        );
    }

    /**
     * @param list<string> $states
     */
    private function withResultStates(ClosureAnalyticsCriteria $criteria, array $states): ClosureAnalyticsCriteria
    {
        return new ClosureAnalyticsCriteria(
            $criteria->scope,
            $criteria->period,
            $criteria->timeSeriesGrain,
            $criteria->filter,
            hospitalIds: $criteria->hospitalIds,
            resultStates: $states,
        );
    }

    public function testResourceMetricsAreClosedOnlyWhileEveryUrgencyIs(): void
    {
        self::bootKernel();
        $seed = $this->seedComparableTuesday();
        $connection = self::getContainer()->get(Connection::class);
        $whole = $this->insertClosure($connection, $seed, $seed['departmentId'], '2026-06-02 10:00:00', '2026-06-02 11:00:00', 'whole-department', careLevel: 'other');
        $this->rebuildAllocations($seed['importId']);
        $this->rebuildClosureAnalysis();
        self::getContainer()->get(ClosureVolumeProjectionRebuildInterface::class)->rebuild(null, null, 'backward');
        $eventId = $this->eventIdForClosure($connection, $whole);

        self::assertSame(0, (int) $connection->fetchOne(
            "SELECT COUNT(*) FROM closure_volume_hour WHERE event_id = :id AND scope = 'department' AND closure_relevance <> 'closed'",
            ['id' => $eventId],
        ));
        self::assertSame(5, (int) $connection->fetchOne(
            "SELECT COUNT(DISTINCT metric_kind) FROM closure_volume_hour WHERE event_id = :id AND scope = 'department' AND in_closure",
            ['id' => $eventId],
        ));
        self::assertSame('8/0', $connection->fetchOne("SELECT metrics->>'reference_window' FROM job_run WHERE job = 'closure_rebuild' ORDER BY started_at DESC, id DESC LIMIT 1"));
    }

    public function testSeveralHospitalsShareTheSummedDenominator(): void
    {
        self::bootKernel();
        $seed = $this->seedComparableTuesday();
        $connection = self::getContainer()->get(Connection::class);
        $quietDepartment = DepartmentFactory::createOne(['name' => 'Quiet Volume Department']);
        $this->insertClosure($connection, $seed, (int) $seed['departmentId'], '2026-06-02 10:00:00', '2026-06-02 11:00:00', 'share-a');
        $this->insertClosure($connection, $seed, (int) $quietDepartment->getId(), '2026-06-02 10:00:00', '2026-06-02 11:00:00', 'share-b', $seed['foreignHospitalId'], $seed['foreignImportId']);
        $otherSpeciality = SpecialityFactory::createOne(['name' => 'Other Volume Speciality']);
        foreach (['2026-05-05', '2026-05-12', '2026-05-19', '2026-05-26'] as $day) {
            for ($index = 0; $index < 4; ++$index) {
                AllocationFactory::createOne([
                    ...self::allocation($seed, $seed['foreignDepartment'], $day.' 10:'.(10 + $index).':00', true),
                    'speciality' => $otherSpeciality,
                ]);
            }
        }
        AllocationFactory::createOne(self::allocation($seed, $seed['foreignDepartment'], '2026-06-02 10:15:00', true));

        $this->rebuildAllocations($seed['importId'], $seed['foreignImportId']);
        $this->rebuildClosureAnalysis();
        self::getContainer()->get(ClosureVolumeProjectionRebuildInterface::class)->rebuild();

        $period = new StatisticsPeriodBounds(
            new \DateTimeImmutable('2026-06-02 10:00:00'),
            new \DateTimeImmutable('2026-06-02 11:00:00'),
        );
        $readModel = self::getContainer()->get(ClosureVolumeReadModel::class);
        $combined = $readModel->burden($this->criteria([$seed['hospitalId'], $seed['foreignHospitalId']], $period), ClosureVolumeStratum::Sk1);
        $own = $readModel->burden($this->criteria([$seed['hospitalId']], $period), ClosureVolumeStratum::Sk1);
        $other = $readModel->burden($this->criteria([$seed['foreignHospitalId']], $period), ClosureVolumeStratum::Sk1);

        self::assertEqualsWithDelta(1.0, $own->share ?? -1, 0.001);
        self::assertEqualsWithDelta(0.0, $other->share ?? -1, 0.001);
        self::assertEqualsWithDelta(0.2, $combined->share ?? -1, 0.001);
        self::assertNotEqualsWithDelta(0.5, $combined->share ?? -1, 0.001);
    }

    /**
     * #1013: the denominator only counts the time a hospital has closure data. By hand: the own hospital has one
     * closure on Tuesday 2 June 2026 10–11, so its closure data spans that day (no closure import with a derived
     * period yet, so the span of its closure events stands in). Its reference for June is May 4 – June 1 (no data in
     * July): one allocation at 10:xx on each of the four Tuesdays, so 1.0 expected at 10:00 and 0 in every other hour
     * of that day. Numerator 1.0, denominator 1.0, share 100 %. The other hospital has the same reference volume but no
     * closure data, so it stays out instead of doubling the denominator (old share 50 %).
     */
    public function testShareCountsOnlyHospitalsAndTimeWithClosureDataAlsoForAllTime(): void
    {
        self::bootKernel();
        $seed = $this->seedComparableTuesday();
        $connection = self::getContainer()->get(Connection::class);
        $this->insertClosure($connection, $seed, $seed['departmentId'], '2026-06-02 10:00:00', '2026-06-02 11:00:00', 'share-only-own');
        foreach (['2026-05-05', '2026-05-12', '2026-05-19', '2026-05-26'] as $day) {
            AllocationFactory::createOne(self::allocation($seed, $seed['foreignDepartment'], $day.' 10:40:00', true));
        }

        $this->rebuildAllocations($seed['importId'], $seed['foreignImportId']);
        $this->rebuildClosureAnalysis();
        self::getContainer()->get(ClosureVolumeProjectionRebuildInterface::class)->rebuild();

        $readModel = self::getContainer()->get(ClosureVolumeReadModel::class);
        $allTime = $readModel->burden($this->criteria([$seed['hospitalId'], $seed['foreignHospitalId']]), ClosureVolumeStratum::Sk1);

        self::assertTrue($allTime->built);
        self::assertEqualsWithDelta(1.0, $allTime->expectedArea ?? -1, 0.001);
        self::assertEqualsWithDelta(1.0, $allTime->expectedHospital ?? -1, 0.001);
        self::assertEqualsWithDelta(1.0, $allTime->share ?? -1, 0.001);

        $foreignOnly = $readModel->burden($this->criteria([$seed['foreignHospitalId']]), ClosureVolumeStratum::Sk1);
        self::assertNull($foreignOnly->expectedHospital);
        self::assertNull($foreignOnly->share);
    }

    /**
     * #1013: with a derived export period, a covered day without allocations is a real zero in the reference. By hand:
     * the allocation import covers May to July, so the June reference has the four May Tuesdays with one allocation at
     * 10:xx and the four July Tuesdays with none: 4 / 8 = 0.5 expected at 10:00, 0 in every other hour of 2 June.
     */
    public function testDenominatorReferenceCountsCoveredDaysWithoutAllocationsAsZero(): void
    {
        self::bootKernel();
        $seed = $this->seedComparableTuesday();
        $connection = self::getContainer()->get(Connection::class);
        $this->insertClosure($connection, $seed, $seed['departmentId'], '2026-06-02 10:00:00', '2026-06-02 11:00:00', 'share-covered-zero');

        $this->rebuildAllocations($seed['importId'], $seed['foreignImportId']);
        $this->rebuildClosureAnalysis();
        self::getContainer()->get(ClosureVolumeProjectionRebuildInterface::class)->rebuild();
        $connection->update('import', [
            'type' => 'Allocation',
            'export_starts_at' => '2026-05-01 00:00:00',
            'export_ends_at' => '2026-08-01 00:00:00',
            'export_period_source' => 'derived',
        ], ['id' => $seed['importId']]);

        $burden = self::getContainer()->get(ClosureVolumeReadModel::class)
            ->burden($this->criteria([$seed['hospitalId']]), ClosureVolumeStratum::Sk1);

        self::assertEqualsWithDelta(0.5, $burden->expectedHospital ?? -1, 0.001);
    }

    public function testDetailUsesDepartmentScopeWhileSpecialityReferenceIncludesSisterDepartment(): void
    {
        self::bootKernel();
        $seed = $this->seedComparableTuesday();
        $connection = self::getContainer()->get(Connection::class);
        $sisterDepartment = DepartmentFactory::createOne(['name' => 'Sister Volume Department']);
        $closure = $this->insertClosure($connection, $seed, $seed['departmentId'], '2026-06-02 10:00:00', '2026-06-02 11:00:00', 'sister-scope');
        AllocationFactory::createOne(self::allocation($seed, $sisterDepartment, '2026-06-02 10:16:00'));
        $this->rebuildAllocations($seed['importId']);
        $this->rebuildClosureAnalysis();
        self::getContainer()->get(ClosureVolumeProjectionRebuildInterface::class)->rebuild();

        $eventId = $this->eventIdForClosure($connection, $closure);
        $readModel = self::getContainer()->get(ClosureVolumeReadModel::class);
        $criteria = $this->criteria([$seed['hospitalId']]);
        $departmentView = $readModel->detail($criteria, $eventId, $seed['hospitalId'], ClosureVolumeStratum::Sk1, ClosureVolumeSeriesScope::Department);
        $specialityView = $readModel->detail($criteria, $eventId, $seed['hospitalId'], ClosureVolumeStratum::Sk1, ClosureVolumeSeriesScope::Speciality);

        self::assertTrue($departmentView->applicable);
        self::assertArrayHasKey('referenceAreaRatio', $departmentView->chart);
        self::assertArrayNotHasKey('referenceObserved', $departmentView->chart);
        self::assertArrayNotHasKey('referenceAreaRatio', $specialityView->chart);
        self::assertNotNull($departmentView->during);
        self::assertGreaterThan(0.0, $departmentView->during->observedArea);

        $departmentObserved = (float) $connection->fetchOne(
            "SELECT COALESCE(SUM(observed_area), 0) FROM closure_volume_hour WHERE event_id = :event_id AND scope = 'department' AND in_closure = TRUE AND metric_kind IN ('emergency', 'inpatient', 'outpatient') AND closure_relevance <> 'none'",
            ['event_id' => $eventId],
        );
        $specialityObserved = (float) $connection->fetchOne(
            "SELECT COALESCE(SUM(observed_area), 0) FROM closure_volume_hour WHERE event_id = :event_id AND scope = 'speciality' AND in_closure = TRUE AND metric_kind IN ('emergency', 'inpatient', 'outpatient') AND closure_relevance <> 'none'",
            ['event_id' => $eventId],
        );
        self::assertGreaterThan($departmentObserved, $specialityObserved);
    }

    /**
     * The build table is written with COPY only (pdo_pgsql). A connection through another driver, here a real one
     * through ext-pgsql, is refused before anything is dropped or written.
     */
    public function testRefusesAConnectionWithoutPdoPgsql(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $pgsql = DriverManager::getConnection(['driver' => 'pgsql'] + $container->get(Connection::class)->getParams());
        $rebuilder = new ClosureVolumeProjectionRebuilder(
            $pgsql,
            $container->get(ClosureVolumeAnchorBuilder::class),
            $container->get(ClosureVolumeReferenceConfig::class),
            $container->get(ClosureVolumeReferenceCalendar::class),
            $container->get(ClosureVolumeHourPlanner::class),
            $container->get(ClosureVolumeReferenceSelector::class),
            $container->get(ClosureCoverageQuery::class),
            $container->get(ClosureRebuildTelemetry::class),
            new BufferingLogger(),
            $container->get(DurationClockInterface::class),
        );

        try {
            $this->expectException(\LogicException::class);
            $this->expectExceptionMessageIsOrContains('The closure volume rebuild writes with COPY and needs the pdo_pgsql driver, not PgSql\Connection.');

            $rebuilder->rebuild();
        } finally {
            $pgsql->close();
        }
    }

    public function testFailureInsideAnAbortedTransactionKeepsTheOriginalException(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $connection = $container->get(Connection::class);
        $logger = new BufferingLogger();
        $rebuilder = new ClosureVolumeProjectionRebuilder(
            $connection,
            $container->get(ClosureVolumeAnchorBuilder::class),
            $container->get(ClosureVolumeReferenceConfig::class),
            $container->get(ClosureVolumeReferenceCalendar::class),
            $container->get(ClosureVolumeHourPlanner::class),
            $container->get(ClosureVolumeReferenceSelector::class),
            $container->get(ClosureCoverageQuery::class),
            $container->get(ClosureRebuildTelemetry::class),
            $logger,
            $container->get(DurationClockInterface::class),
        );
        // The test runs inside a transaction: a failed statement aborts it, so the clean-up DROP fails too.
        $connection->beginTransaction();
        $rebuilder->beforePublishHook = static function () use ($connection): void {
            try {
                $connection->executeStatement('SELECT 1 FROM closure_volume_missing_table');
            } catch (\Throwable $failed) {
                throw new \RuntimeException('publish failed', 0, $failed);
            }
        };

        try {
            $rebuilder->rebuild();
            self::fail('The publish hook should abort the rebuild.');
        } catch (\RuntimeException $exception) {
            self::assertSame('publish failed', $exception->getMessage());
        } finally {
            $connection->rollBack();
        }

        $messages = array_map(static fn (array $entry): string => (string) $entry[1], $logger->cleanLogs());
        self::assertContains('closure_volume.build_table_cleanup_failed', $messages);
    }

    public function testALateClaimReplacesItsHospitalInTheBuildTableAndPublishesTheSameRows(): void
    {
        self::bootKernel();
        $seed = $this->seedComparableTuesday();
        $connection = self::getContainer()->get(Connection::class);
        $this->insertClosure($connection, $seed, $seed['departmentId'], '2026-06-02 10:00:00', '2026-06-02 11:00:00', 'late-a');
        $this->insertClosure($connection, $seed, $seed['foreignDepartmentId'], '2026-06-02 10:00:00', '2026-06-02 11:00:00', 'late-b', $seed['foreignHospitalId'], $seed['foreignImportId']);
        $this->rebuildAllocations($seed['importId'], $seed['foreignImportId']);
        $this->rebuildClosureAnalysis();
        $rebuilder = self::getContainer()->get(ClosureVolumeProjectionRebuilder::class);
        $rows = static fn (): array => $connection->fetchAllAssociative(
            'SELECT event_id, scope, speciality_id, department_id, metric_kind, bucket_start, observed_area, expected_area, reference_slot_count FROM closure_volume_hour ORDER BY event_id, scope, speciality_id, department_id, metric_kind, bucket_start',
        );
        $rebuilder->rebuild();
        $expected = $rows();

        // The late claim deletes the hospital's rows from the filled build table and rebuilds them in pass 2.
        $rebuilder->rebuild(expandHospitals: static fn (?array $hospitalIds): array => ['full' => false, 'refresh' => [$seed['hospitalId']]]);

        self::assertNotSame([], $expected);
        self::assertSame($expected, $rows());
        self::assertEqualsCanonicalizing(
            ['uniq_closure_volume_population_hour_grain', 'idx_closure_volume_population_hour_population'],
            $connection->fetchFirstColumn("SELECT indexname FROM pg_indexes WHERE tablename = 'closure_volume_population_hour'"),
        );
    }

    /**
     * The rebuild around both daylight-saving switches of 2026 in Europe/Berlin (#2301), one closure per department:
     *
     * - 25 October 01:00–04:00: across the repeated hour, 4 hours; 02:00 is one bucket of 7200 seconds.
     * - 25 October 05:00–06:00: the −3 h window starts at 02:00 CET; before #2301 this gave a second 02:00 bucket and
     *   the rebuild failed on the unique grain index.
     * - 24 October 20:00 until "02:00" (read as CET): the closure keeps the repeated hour as one bucket.
     * - 29 March 01:00–04:00: across the missing hour, 2 hours, no bucket at 02:00.
     */
    public function testTheRebuildKeepsOneBucketPerWallClockHourAcrossDaylightSavingSwitches(): void
    {
        self::bootKernel();
        self::mockTime(new \DateTimeImmutable('2026-11-30 12:00:00', new \DateTimeZone('Europe/Berlin')));
        $seed = $this->seedComparableTuesday();
        $connection = self::getContainer()->get(Connection::class);
        $closures = [
            'across' => ['2026-10-25 01:00:00', '2026-10-25 04:00:00'],
            'edge' => ['2026-10-25 05:00:00', '2026-10-25 06:00:00'],
            'ambiguous_end' => ['2026-10-24 20:00:00', '2026-10-25 02:00:00'],
            'spring' => ['2026-03-29 01:00:00', '2026-03-29 04:00:00'],
        ];
        $events = [];
        foreach ($closures as $name => [$startsAt, $endsAt]) {
            $department = DepartmentFactory::createOne(['name' => 'DST '.$name]);
            $events[$name] = $this->insertClosure($connection, $seed, (int) $department->getId(), $startsAt, $endsAt, 'dst-'.$name);
        }
        $this->rebuildAllocations($seed['importId']);
        $this->rebuildClosureAnalysis();

        self::getContainer()->get(ClosureVolumeProjectionRebuildInterface::class)->rebuild();

        self::assertSame(0, (int) $connection->fetchOne(
            'SELECT COUNT(*) FROM (SELECT 1 FROM closure_volume_hour GROUP BY event_id, scope, speciality_id, department_id, metric_kind, bucket_start HAVING COUNT(*) > 1) duplicated',
        ));
        $hours = function (string $name, bool $inClosure) use ($connection, $events): array {
            /** @var array<string, int|string> $rows */
            $rows = $connection->fetchAllKeyValue(
                "SELECT TO_CHAR(bucket_start, 'YYYY-MM-DD HH24:MI'), bucket_seconds FROM closure_volume_hour
                WHERE event_id = :event AND scope = 'department' AND metric_kind = 'emergency' AND in_closure = :in_closure ORDER BY bucket_start",
                ['event' => $this->eventIdForClosure($connection, $events[$name]), 'in_closure' => $inClosure],
                ['in_closure' => \Doctrine\DBAL\ParameterType::BOOLEAN],
            );

            return array_map(static fn (int|string $seconds): int => (int) $seconds, $rows);
        };

        self::assertSame(['2026-10-25 01:00' => 3600, '2026-10-25 02:00' => 7200, '2026-10-25 03:00' => 3600], $hours('across', true));
        self::assertSame(7200, $hours('edge', false)['2026-10-25 02:00'] ?? null);
        self::assertSame(7200, $hours('ambiguous_end', true)['2026-10-25 02:00'] ?? null);
        self::assertArrayNotHasKey('2026-10-25 02:00', $hours('ambiguous_end', false));
        self::assertSame(['2026-03-29 01:00' => 3600, '2026-03-29 03:00' => 3600], $hours('spring', true));
    }

    public function testOngoingClosureHasNoFollowUpAndDoesNotTreatTheFutureAsZero(): void
    {
        self::bootKernel();
        $seed = $this->seedComparableTuesday();
        $connection = self::getContainer()->get(Connection::class);
        $closure = $this->insertClosure($connection, $seed, $seed['departmentId'], '2026-06-02 10:00:00', '2026-06-03 06:00:00', 'ongoing');
        $this->rebuildAllocations($seed['importId']);
        // The closure is planned until 06:00 the next day (a closure lasts at most 24 hours); at 12:00 it still runs.
        self::mockTime(new \DateTimeImmutable('2026-06-02 12:00:00', new \DateTimeZone('Europe/Berlin')));
        self::getContainer()->get(ClosureVolumeProjectionRebuildInterface::class)->rebuild();

        $detail = self::getContainer()->get(ClosureVolumeReadModel::class)->detail(
            $this->criteria([$seed['hospitalId']]),
            $this->eventIdForClosure($connection, $closure),
            $seed['hospitalId'],
            ClosureVolumeStratum::Sk1,
        );
        self::assertTrue($detail->ongoing);
        self::assertNotNull($detail->during);
        self::assertFalse($detail->during->complete);
        self::assertSame(ClosureVolumeQuality::Incomplete, $detail->during->quality);
        $post = null;
        foreach ($detail->windows as $window) {
            if ('post_1' === $window->kind) {
                $post = $window;
            }
        }
        self::assertNotNull($post);
        self::assertSame(ClosureVolumeQuality::Ongoing, $post->quality);
        self::assertNull($post->observedArea);
        self::assertNull($detail->comparison);
    }

    public function testClosureAcrossTheFallBackNightHasOneBucketForTheRepeatedHour(): void
    {
        self::bootKernel();
        $seed = $this->seedComparableTuesday();
        $connection = self::getContainer()->get(Connection::class);
        $closure = $this->insertClosure($connection, $seed, $seed['departmentId'], '2026-10-25 01:00:00', '2026-10-25 04:00:00', 'fall-back');
        $this->rebuildAllocations($seed['importId']);
        self::getContainer()->get(ClosureVolumeProjectionRebuildInterface::class)->rebuild();

        // 02:00–03:00 happens twice on 25 October 2026 in Europe/Berlin: one wall-clock bucket of 7200 seconds.
        $rows = $connection->fetchAllAssociative(
            "SELECT bucket_start, bucket_seconds FROM closure_volume_hour WHERE event_id = :event_id AND scope = 'department' AND in_closure = TRUE AND metric_kind = 'emergency' ORDER BY bucket_start",
            ['event_id' => $this->eventIdForClosure($connection, $closure)],
        );
        self::assertSame(
            [
                ['bucket_start' => '2026-10-25 01:00:00', 'bucket_seconds' => 3600],
                ['bucket_start' => '2026-10-25 02:00:00', 'bucket_seconds' => 7200],
                ['bucket_start' => '2026-10-25 03:00:00', 'bucket_seconds' => 3600],
            ],
            array_map(static fn (array $row): array => ['bucket_start' => (string) $row['bucket_start'], 'bucket_seconds' => (int) $row['bucket_seconds']], $rows),
        );
    }

    /**
     * @return array{
     *     hospitalId: int,
     *     departmentId: int,
     *     importId: int,
     *     specialityId: int,
     *     foreignHospitalId: int,
     *     foreignDepartmentId: int,
     *     foreignImportId: int,
     *     hospital: object,
     *     department: object,
     *     import: object,
     *     foreignHospital: object,
     *     foreignDepartment: object,
     *     foreignImport: object,
     *     state: object,
     *     dispatch: object,
     *     speciality: object
     * }
     */
    /**
     * The seed of setUpBeforeClass(), with its entities loaded in the entity manager of the current kernel.
     *
     * @return array<string, mixed>
     */
    private function seedComparableTuesday(): array
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $seed = self::$seedIds;
        foreach (self::SEED_ENTITIES as $key => $class) {
            $entity = $entityManager->find($class, self::$seedIds[$key.'Id']);
            self::assertNotNull($entity);
            $seed[$key] = $entity;
        }

        return $seed;
    }

    /**
     * @return array<string, int>
     */
    private static function createComparableTuesday(): array
    {
        $user = UserFactory::createOne(['username' => 'closure-volume-'.bin2hex(random_bytes(4))]);
        $state = StateFactory::createOne();
        $dispatch = DispatchAreaFactory::createOne(['state' => $state]);
        $hospital = HospitalFactory::createOne(['name' => 'Volume Hospital', 'state' => $state, 'dispatchArea' => $dispatch, 'owner' => $user]);
        $foreignHospital = HospitalFactory::createOne(['name' => 'Foreign Volume Hospital', 'state' => $state, 'dispatchArea' => $dispatch]);
        $speciality = SpecialityFactory::createOne(['name' => 'Volume Speciality']);
        $department = DepartmentFactory::createOne(['name' => 'Volume Department']);
        $foreignDepartment = DepartmentFactory::createOne(['name' => 'Foreign Volume Department']);
        AssignmentFactory::createOne(['name' => 'Volume Assignment']);
        IndicationRawFactory::createOne(['name' => 'Volume Raw', 'code' => random_int(800, 900)]);
        IndicationNormalizedFactory::createOne(['name' => 'Volume Indication']);
        $import = ImportFactory::createOne(['hospital' => $hospital, 'createdBy' => $user]);
        $foreignImport = ImportFactory::createOne(['hospital' => $foreignHospital, 'createdBy' => $user]);

        $seed = [
            'hospitalId' => (int) $hospital->getId(),
            'departmentId' => (int) $department->getId(),
            'importId' => (int) $import->getId(),
            'specialityId' => (int) $speciality->getId(),
            'foreignHospitalId' => (int) $foreignHospital->getId(),
            'foreignDepartmentId' => (int) $foreignDepartment->getId(),
            'foreignImportId' => (int) $foreignImport->getId(),
            'stateId' => (int) $state->getId(),
            'dispatchId' => (int) $dispatch->getId(),
        ];
        $entities = [
            'hospital' => $hospital,
            'department' => $department,
            'import' => $import,
            'foreignHospital' => $foreignHospital,
            'foreignDepartment' => $foreignDepartment,
            'foreignImport' => $foreignImport,
            'state' => $state,
            'dispatch' => $dispatch,
            'speciality' => $speciality,
        ];
        foreach (['2026-05-05', '2026-05-12', '2026-05-19', '2026-05-26'] as $day) {
            AllocationFactory::createOne(self::allocation($entities, $department, $day.' 10:10:00'));
        }
        AllocationFactory::createOne(self::allocation($entities, $department, '2026-06-02 10:15:00'));
        for ($index = 0; $index < 5; ++$index) {
            AllocationFactory::createOne(self::allocation($entities, $foreignDepartment, '2026-06-02 10:2'.$index.':00', true));
        }

        return $seed;
    }

    /**
     * @param array<string, mixed> $seed
     *
     * @return array<string, mixed>
     */
    private static function allocation(array $seed, object $department, string $createdAt, bool $foreign = false): array
    {
        return [
            'import' => $foreign ? $seed['foreignImport'] : $seed['import'],
            'hospital' => $foreign ? $seed['foreignHospital'] : $seed['hospital'],
            'state' => $seed['state'],
            'dispatchArea' => $seed['dispatch'],
            'speciality' => $seed['speciality'],
            'department' => $department,
            'createdAt' => new \DateTimeImmutable($createdAt),
            'arrivalAt' => new \DateTimeImmutable($createdAt)->modify('+20 minutes'),
            'urgency' => AllocationUrgency::EMERGENCY,
            'requiresResus' => false,
            'requiresCathlab' => false,
        ];
    }

    /**
     * @param array<string, mixed> $seed
     */
    private function insertClosure(
        Connection $connection,
        array $seed,
        int $departmentId,
        string $startsAt,
        string $endsAt,
        string $groupId,
        ?int $hospitalId = null,
        ?int $importId = null,
        string $careLevel = 'emergency',
    ): int {
        $connection->insert('closure_interval', [
            'hospital_id' => $hospitalId ?? $seed['hospitalId'],
            'import_id' => $importId ?? $seed['importId'],
            'speciality_id' => $seed['specialityId'],
            'department_id' => $departmentId,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'care_level' => $careLevel,
            'reason' => 'no_bed_capacity',
            'facility_kind' => 'clinic',
            'closure_unit' => 'volume unit',
            'source_group_id' => $groupId,
            'source_recorded_at' => $startsAt,
            'source_changed_at' => $startsAt,
        ]);

        $id = (int) $connection->lastInsertId();
        $connection->executeStatement(
            "UPDATE import SET status = 'Completed' WHERE id = :id",
            ['id' => $importId ?? $seed['importId']],
        );

        return $id;
    }

    private function eventIdForClosure(Connection $connection, int $closureIntervalId): int
    {
        return (int) $connection->fetchOne(
            'SELECT ai.event_id FROM closure_analysis_source s INNER JOIN closure_analysis_interval ai ON ai.id = s.analysis_interval_id WHERE s.closure_interval_id = :id',
            ['id' => $closureIntervalId],
        );
    }

    private function rebuildAllocations(int ...$importIds): void
    {
        $rebuilder = self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class);
        foreach ($importIds as $importId) {
            $rebuilder->rebuildForImport($importId);
        }
    }

    /**
     * @param list<int> $hospitalIds
     */
    private function criteria(array $hospitalIds, ?StatisticsPeriodBounds $period = null): ClosureAnalyticsCriteria
    {
        return new ClosureAnalyticsCriteria(
            new StatisticsScopeCriteria($hospitalIds),
            $period ?? new StatisticsPeriodBounds(null, null),
            TimeSeriesGrain::Day,
            new StatisticsFilter(StatisticsFilterScope::MyHospitals, null, null, StatisticsFilterPeriod::AllTime),
        );
    }
}
