<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Query\ClosureAnalytics;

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
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\DTO\StatisticsFilterPeriod;
use App\Statistics\Application\DTO\StatisticsFilterScope;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Statistics\Application\TimeSeries\TimeSeriesGrain;
use App\Statistics\ClosureAnalytics\Application\ClosureEventAssignmentPopulation;
use App\Statistics\ClosureAnalytics\Application\DTO\ClosureAnalyticsCriteria;
use App\Statistics\ClosureAnalytics\Application\Profile\ClosureProfileCoursePoint;
use App\Statistics\ClosureAnalytics\Application\Profile\ClosureProfileDepartment;
use App\Statistics\ClosureAnalytics\Application\Profile\ClosureProfileRef;
use App\Statistics\ClosureAnalytics\Application\Profile\ClosureProfileView;
use App\Statistics\ClosureAnalytics\Application\Profile\ClosureRecurringProfileRow;
use App\Statistics\ClosureAnalytics\Application\Profile\ClosureRecurringProfileTableQuery;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeMetricKind;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeStratum;
use App\Statistics\ClosureAnalytics\Infrastructure\Query\ClosureEventAllocationQuery;
use App\Statistics\ClosureAnalytics\Infrastructure\Query\ClosureEventQuery;
use App\Statistics\ClosureAnalytics\Infrastructure\Query\ClosureProfileCourseQuery;
use App\Statistics\ClosureAnalytics\Infrastructure\Query\ClosureProfileListQuery;
use App\Statistics\ClosureAnalytics\Infrastructure\Query\ClosureProfilePhaseQuery;
use App\Statistics\ClosureAnalytics\Infrastructure\Query\ClosureProfileQuery;
use App\Tests\Statistics\Support\ClosureVolumeHourRows;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class ClosureProfileQueryTest extends KernelTestCase
{
    use ClockSensitiveTrait;

    public function testConfigurationsDurationsSpecialitiesAndPeriodStayDistinct(): void
    {
        self::bootKernel();
        $seed = $this->seedHospital();
        $connection = self::getContainer()->get(Connection::class);
        $short = $this->insertEvent($connection, $seed['hospitalId'], '2026-05-01 10:00:00', '2026-05-01 11:00:00');
        $long = $this->insertEvent($connection, $seed['hospitalId'], '2026-05-02 12:00:00', '2026-05-02 15:00:00');
        $otherDepartment = $this->insertEvent($connection, $seed['hospitalId'], '2026-05-03 10:00:00', '2026-05-03 12:00:00');
        $both = $this->insertEvent($connection, $seed['hospitalId'], '2026-05-04 08:00:00', '2026-05-04 10:00:00');
        $outside = $this->insertEvent($connection, $seed['hospitalId'], '2025-03-01 10:00:00', '2025-03-01 11:00:00');

        $this->insertInterval($connection, $short, $seed, $seed['specialityA'], $seed['departmentA'], '2026-05-01 10:00:00', '2026-05-01 11:00:00', 'unit-a');
        $this->insertInterval($connection, $long, $seed, $seed['specialityA'], $seed['departmentA'], '2026-05-02 12:00:00', '2026-05-02 15:00:00', 'unit-b');
        $this->insertInterval($connection, $otherDepartment, $seed, $seed['specialityA'], $seed['departmentB'], '2026-05-03 10:00:00', '2026-05-03 12:00:00', 'unit-a');
        $this->insertInterval($connection, $both, $seed, $seed['specialityA'], $seed['departmentA'], '2026-05-04 08:00:00', '2026-05-04 10:00:00', 'unit-a');
        $this->insertInterval($connection, $both, $seed, $seed['specialityB'], $seed['departmentB'], '2026-05-04 08:00:00', '2026-05-04 09:00:00', 'unit-a');
        $this->insertInterval($connection, $outside, $seed, $seed['specialityA'], $seed['departmentA'], '2025-03-01 10:00:00', '2025-03-01 11:00:00', 'unit-a');

        $this->rebuildProjection((int) $seed['importId']);
        $profiles = self::getContainer()->get(ClosureProfileQuery::class);
        $lists = self::getContainer()->get(ClosureProfileListQuery::class);
        $same = $lists->linksForEvent($short, $seed['hospitalId']);
        $sameOtherUnit = $lists->linksForEvent($long, $seed['hospitalId']);
        $different = $lists->linksForEvent($otherDepartment, $seed['hospitalId']);
        $twoSpecialities = $lists->linksForEvent($both, $seed['hospitalId']);

        self::assertNotNull($same->groupKey);
        self::assertSame($same->groupKey, $sameOtherUnit->groupKey);
        self::assertNotSame($same->groupKey, $different->groupKey);
        self::assertNotSame($same->groupKey, $twoSpecialities->groupKey);
        self::assertCount(2, $twoSpecialities->specialities);

        $criteria = $this->criteria($seed['hospitalId'], '2026-01-01', '2027-01-01');
        $group = $profiles->view($criteria->withProfile(ClosureProfileRef::group($seed['hospitalId'], (string) $same->groupKey)), ClosureVolumeStratum::All);
        $other = $profiles->view($criteria->withProfile(ClosureProfileRef::group($seed['hospitalId'], (string) $different->groupKey)), ClosureVolumeStratum::All);
        $specialityA = $profiles->view($criteria->withProfile(ClosureProfileRef::speciality($seed['hospitalId'], $seed['specialityA'])), ClosureVolumeStratum::All);
        $specialityB = $profiles->view($criteria->withProfile(ClosureProfileRef::speciality($seed['hospitalId'], $seed['specialityB'])), ClosureVolumeStratum::All);
        self::assertInstanceOf(ClosureProfileView::class, $group);
        self::assertInstanceOf(ClosureProfileView::class, $other);
        self::assertInstanceOf(ClosureProfileView::class, $specialityA);
        self::assertInstanceOf(ClosureProfileView::class, $specialityB);

        self::assertSame(2, $group->eventCount);
        self::assertTrue($group->showIndividuals);
        self::assertEqualsWithDelta(120.0, (float) $group->medianMinutes, 0.01);
        self::assertEqualsWithDelta(120.0, (float) $group->meanMinutes, 0.01);
        self::assertCount(2, $group->individualMinutes);
        self::assertEqualsWithDelta(60.0, $group->individualMinutes[0], 0.01);
        self::assertEqualsWithDelta(180.0, $group->individualMinutes[1], 0.01);
        self::assertSame(1, $other->eventCount);
        self::assertSame(4, $specialityA->eventCount);
        self::assertSame(1, $specialityB->eventCount);
        self::assertSame(
            $specialityA->eventCount,
            self::getContainer()->get(ClosureEventQuery::class)->countEvents($criteria->withProfile(ClosureProfileRef::speciality($seed['hospitalId'], $seed['specialityA']))),
        );

        $open = $this->department($specialityA, 'Open Profile Department');
        $closed = $this->department($specialityA, 'Closed Profile Department');
        self::assertTrue($open->fromAssignment);
        self::assertFalse($open->fromClosure);
        self::assertTrue($closed->fromClosure);
        self::assertTrue($closed->fromAssignment);
        self::assertSame(4, $this->yearCount($specialityA, 2026));
        self::assertSame(0, $this->yearCount($specialityA, 2025));
        self::assertStringContainsString('Closed Profile Department', $group->title);
        self::assertStringContainsString('SC1', $group->title);
        self::assertStringContainsString('No bed capacity', $group->title);
        self::assertStringContainsString('Other Profile Department', $other->title);

        $rows = array_column($lists->recurringGroupRows($criteria, new ClosureRecurringProfileTableQuery('eventCount', 'desc', '')), null, 'profileKey');
        self::assertSame($same->groupKey, array_key_first($rows));
        $repeated = $rows[$same->groupKey];
        $once = $rows[$different->groupKey];
        self::assertSame(2, $repeated->eventCount);
        self::assertSame(['Closed Profile Department'], $repeated->departments);
        self::assertSame(['Other Profile Department'], $once->departments);
        self::assertFalse($repeated->once());
        self::assertTrue($once->once());
    }

    /**
     * #2080: "now" is 2026-06-01. One closure in 2026 and two with wrong dates in 2027, which the heatmap shows as
     * future and empty. The 2027 counts must not set the scale, so 2026 is the peak (intensity 1.0, not 0.5).
     */
    public function testFutureYearsDoNotSetTheCoverageHeatmapScale(): void
    {
        self::mockTime('2026-06-01 12:00:00');
        self::bootKernel();
        $seed = $this->seedHospital();
        $connection = self::getContainer()->get(Connection::class);
        foreach (['2026-05-01', '2027-02-01', '2027-03-01'] as $index => $day) {
            $event = $this->insertEvent($connection, $seed['hospitalId'], $day.' 10:00:00', $day.' 11:00:00');
            $this->insertInterval($connection, $event, $seed, $seed['specialityA'], $seed['departmentA'], $day.' 10:00:00', $day.' 11:00:00', 'unit-'.$index);
        }
        $this->rebuildProjection((int) $seed['importId']);
        $criteria = $this->criteria($seed['hospitalId'], '2026-01-01', '2028-01-01');

        $view = self::getContainer()->get(ClosureProfileQuery::class)
            ->view($criteria->withProfile(ClosureProfileRef::speciality($seed['hospitalId'], $seed['specialityA'])), ClosureVolumeStratum::All);

        self::assertInstanceOf(ClosureProfileView::class, $view);
        $cells = array_column(array_merge(...$view->coverage->yearHeatmap), null, 'year');
        self::assertSame([1, 1.0], [$cells[2026]['count'], $cells[2026]['intensity']]);
        self::assertSame([true, 0, 0.0], [$cells[2027]['future'], $cells[2027]['count'], $cells[2027]['intensity']]);
    }

    public function testBidirectionalUnitMatchHidesGroupFromRecurringProfilesAndEventLinksWithCriteria(): void
    {
        self::bootKernel();
        $seed = $this->seedHospital();
        $connection = self::getContainer()->get(Connection::class);
        $first = $this->insertEvent($connection, $seed['hospitalId'], '2026-07-01 10:00:00', '2026-07-01 11:00:00');
        $second = $this->insertEvent($connection, $seed['hospitalId'], '2026-07-02 10:00:00', '2026-07-02 11:00:00');
        $mixedUnit = $this->insertEvent($connection, $seed['hospitalId'], '2026-07-03 10:00:00', '2026-07-03 11:00:00');

        $this->insertInterval($connection, $first, $seed, $seed['specialityA'], $seed['departmentA'], '2026-07-01 10:00:00', '2026-07-01 11:00:00', 'unit-only');
        $this->insertInterval($connection, $second, $seed, $seed['specialityA'], $seed['departmentA'], '2026-07-02 10:00:00', '2026-07-02 11:00:00', 'unit-only');
        $this->insertInterval($connection, $mixedUnit, $seed, $seed['specialityA'], $seed['departmentA'], '2026-07-03 10:00:00', '2026-07-03 11:00:00', 'unit-only');
        $this->insertInterval($connection, $mixedUnit, $seed, $seed['specialityB'], $seed['departmentB'], '2026-07-03 10:00:00', '2026-07-03 10:30:00', 'unit-other');

        $this->rebuildProjection((int) $seed['importId']);
        $lists = self::getContainer()->get(ClosureProfileListQuery::class);
        $criteria = $this->criteria($seed['hospitalId'], '2026-01-01', '2027-01-01');
        $homogeneousKey = $lists->linksForEvent($first, $seed['hospitalId'])->groupKey;
        self::assertNotNull($homogeneousKey);
        self::assertSame($homogeneousKey, $lists->linksForEvent($second, $seed['hospitalId'])->groupKey);
        self::assertNull($lists->linksForEvent($first, $seed['hospitalId'], $criteria)->groupKey);
        self::assertNotNull($lists->linksForEvent($first, $seed['hospitalId'])->groupKey);

        $listedKeys = array_column($lists->recurringGroupRows($criteria, new ClosureRecurringProfileTableQuery('eventCount', 'desc', '')), 'profileKey');
        $otherKey = $lists->linksForEvent($mixedUnit, $seed['hospitalId'])->groupKey;
        self::assertNotSame($homogeneousKey, $otherKey);
        self::assertSame([$otherKey], $listedKeys);
    }

    public function testRecurringGroupPageFiltersRedundantRowsAndSearch(): void
    {
        self::bootKernel();
        $seed = $this->seedHospital();
        $connection = self::getContainer()->get(Connection::class);
        $first = $this->insertEvent($connection, $seed['hospitalId'], '2026-08-01 10:00:00', '2026-08-01 11:00:00');
        $second = $this->insertEvent($connection, $seed['hospitalId'], '2026-08-02 10:00:00', '2026-08-02 11:00:00');
        $this->insertInterval($connection, $first, $seed, $seed['specialityA'], $seed['departmentA'], '2026-08-01 10:00:00', '2026-08-01 11:00:00', 'unit-a');
        $this->insertInterval($connection, $second, $seed, $seed['specialityA'], $seed['departmentA'], '2026-08-02 10:00:00', '2026-08-02 11:00:00', 'unit-b');
        $hidden = $this->insertEvent($connection, $seed['hospitalId'], '2026-08-03 10:00:00', '2026-08-03 11:00:00');
        $this->insertInterval($connection, $hidden, $seed, $seed['specialityA'], $seed['departmentA'], '2026-08-03 10:00:00', '2026-08-03 11:00:00', 'unit-only');
        $this->insertInterval($connection, $hidden, $seed, $seed['specialityB'], $seed['departmentB'], '2026-08-03 10:00:00', '2026-08-03 10:30:00', 'unit-only');

        $this->rebuildProjection((int) $seed['importId']);
        $lists = self::getContainer()->get(ClosureProfileListQuery::class);
        $criteria = $this->criteria($seed['hospitalId'], '2026-01-01', '2027-01-01');
        $rows = $lists->recurringGroupRows($criteria, new ClosureRecurringProfileTableQuery('eventCount', 'desc', ''));
        self::assertNotEmpty($rows);
        self::assertSame('Profile Speciality A', $rows[0]->specialities[0]);

        $filtered = $lists->recurringGroupRows($criteria, new ClosureRecurringProfileTableQuery('eventCount', 'desc', 'Closed Profile Department'));
        self::assertNotEmpty($filtered);

        $missing = $lists->recurringGroupRows($criteria, new ClosureRecurringProfileTableQuery('eventCount', 'desc', 'Does Not Exist'));
        self::assertSame([], $missing);

        $withoutHospitals = new ClosureAnalyticsCriteria(
            new StatisticsScopeCriteria([]),
            $criteria->period,
            $criteria->timeSeriesGrain,
            $criteria->filter,
        );
        self::assertSame([], $lists->recurringGroupRows($withoutHospitals, new ClosureRecurringProfileTableQuery('eventCount', 'desc', '')));
    }

    /**
     * Two closures of speciality A and one of speciality B.
     */
    public function testRecurringProfilesAreSortedByConfigurationOrNumberOfEvents(): void
    {
        self::bootKernel();
        $seed = $this->seedHospital();
        $connection = self::getContainer()->get(Connection::class);
        foreach ([['2026-08-01', 'A', 'unit-a'], ['2026-08-02', 'A', 'unit-b'], ['2026-08-03', 'B', 'unit-a']] as [$day, $name, $unit]) {
            $event = $this->insertEvent($connection, $seed['hospitalId'], $day.' 10:00:00', $day.' 11:00:00');
            $this->insertInterval($connection, $event, $seed, $seed['speciality'.$name], $seed['department'.$name], $day.' 10:00:00', $day.' 11:00:00', $unit);
        }
        $this->rebuildProjection((int) $seed['importId']);
        $lists = self::getContainer()->get(ClosureProfileListQuery::class);
        $criteria = $this->criteria($seed['hospitalId'], '2026-01-01', '2027-01-01');
        $specialities = static fn (string $sortBy, string $orderBy): array => array_map(
            static fn (ClosureRecurringProfileRow $row): string => implode(', ', $row->specialities),
            $lists->recurringGroupRows($criteria, new ClosureRecurringProfileTableQuery($sortBy, $orderBy, '')),
        );

        $a = 'Profile Speciality A';
        $b = 'Profile Speciality B';
        self::assertSame([$a, $b], $specialities('configuration', 'asc'));
        self::assertSame([$b, $a], $specialities('configuration', 'desc'));
        self::assertSame([$b, $a], $specialities('eventCount', 'asc'));
        self::assertSame([$a, $b], $specialities('eventCount', 'desc'));
    }

    public function testCourseWeightsEventsExcludesMissingValuesAndDedupesOverlap(): void
    {
        self::bootKernel();
        $seed = $this->seedHospital();
        $connection = self::getContainer()->get(Connection::class);
        $rates = [];
        foreach ([1, 2, 3, 4] as $index => $rate) {
            $day = sprintf('2026-06-%02d', $index + 1);
            $eventId = $this->insertEvent($connection, $seed['hospitalId'], $day.' 10:00:00', $day.' 11:00:00');
            $this->insertInterval($connection, $eventId, $seed, $seed['specialityA'], $seed['departmentA'], $day.' 10:00:00', $day.' 11:00:00', 'unit-rate');
            $this->insertVolume($connection, $eventId, $seed, $seed['specialityA'], $day.' 10:00:00', $day.' 11:00:00', $rate, 1, 'reliable', $day.' 08:00:00', true);
            $rates[] = $eventId;
        }
        $ignored = $this->insertEvent($connection, $seed['hospitalId'], '2026-06-05 10:00:00', '2026-06-05 11:00:00');
        $this->insertInterval($connection, $ignored, $seed, $seed['specialityA'], $seed['departmentA'], '2026-06-05 10:00:00', '2026-06-05 11:00:00', 'unit-rate');
        $this->insertVolume($connection, $ignored, $seed, $seed['specialityA'], '2026-06-05 10:00:00', '2026-06-05 11:00:00', 0, 1, 'insufficient', '2026-06-05 08:00:00', true);

        $partial = $this->insertEvent($connection, $seed['hospitalId'], '2026-06-10 10:30:00', '2026-06-10 16:30:00');
        $this->insertInterval($connection, $partial, $seed, $seed['specialityA'], $seed['departmentB'], '2026-06-10 10:30:00', '2026-06-10 16:30:00', 'unit-partial');
        $this->insertVolume($connection, $partial, $seed, $seed['specialityA'], '2026-06-10 10:00:00', '2026-06-10 11:00:00', 2, 1, 'reliable', '2026-06-10 08:00:00', true);
        $this->insertVolume($connection, $partial, $seed, $seed['specialityA'], '2026-06-10 11:00:00', '2026-06-10 12:00:00', 4, 2, 'reliable', '2026-06-10 08:00:00', true);
        $this->insertVolume($connection, $partial, $seed, $seed['specialityA'], '2026-06-10 10:30:00', '2026-06-10 11:30:00', 0, 1, 'insufficient', '2026-06-10 08:00:00', true);

        $overlapA = $this->insertEvent($connection, $seed['hospitalId'], '2026-06-20 10:00:00', '2026-06-20 11:00:00');
        $overlapB = $this->insertEvent($connection, $seed['hospitalId'], '2026-06-20 10:00:00', '2026-06-20 11:00:00');
        $this->insertInterval($connection, $overlapA, $seed, $seed['specialityB'], $seed['departmentB'], '2026-06-20 10:00:00', '2026-06-20 11:00:00', 'unit-overlap');
        $this->insertInterval($connection, $overlapB, $seed, $seed['specialityB'], $seed['departmentB'], '2026-06-20 10:00:00', '2026-06-20 11:00:00', 'unit-overlap');
        $this->insertVolume($connection, $overlapA, $seed, $seed['specialityB'], '2026-06-20 10:00:00', '2026-06-20 11:00:00', 2, 1, 'reliable', '2026-06-20 08:00:00', true);
        $this->insertVolume($connection, $overlapB, $seed, $seed['specialityB'], '2026-06-20 10:00:00', '2026-06-20 11:00:00', 8, 1, 'reliable', '2026-06-20 09:00:00', true);

        $this->rebuildProjection((int) $seed['importId']);
        $profiles = self::getContainer()->get(ClosureProfileQuery::class);
        $lists = self::getContainer()->get(ClosureProfileListQuery::class);
        $courses = self::getContainer()->get(ClosureProfileCourseQuery::class);
        $phases = self::getContainer()->get(ClosureProfilePhaseQuery::class);
        $criteria = $this->criteria($seed['hospitalId'], '2026-01-01', '2027-01-01');
        $rateKey = (string) $lists->linksForEvent($rates[0], $seed['hospitalId'])->groupKey;
        $partialKey = (string) $lists->linksForEvent($partial, $seed['hospitalId'])->groupKey;
        $overlapKey = (string) $lists->linksForEvent($overlapA, $seed['hospitalId'])->groupKey;

        $rated = $profiles->view($criteria->withProfile(ClosureProfileRef::group($seed['hospitalId'], $rateKey)), ClosureVolumeStratum::Sk1);
        $partialView = $profiles->view($criteria->withProfile(ClosureProfileRef::group($seed['hospitalId'], $partialKey)), ClosureVolumeStratum::Sk1);
        $overlap = $profiles->view($criteria->withProfile(ClosureProfileRef::group($seed['hospitalId'], $overlapKey)), ClosureVolumeStratum::Sk1);
        self::assertInstanceOf(ClosureProfileView::class, $rated);
        self::assertInstanceOf(ClosureProfileView::class, $partialView);
        self::assertInstanceOf(ClosureProfileView::class, $overlap);

        $typical = $this->point($rated, 0);
        self::assertSame(4, $typical->eventCount);
        self::assertFalse($typical->lineSuppressed);
        self::assertEqualsWithDelta(2.5, (float) $typical->observedMean, 0.01);
        self::assertSame(4, $rated->usableEventCount);

        $slice = $this->point($partialView, 0);
        self::assertSame(1, $slice->eventCount);
        self::assertTrue($slice->lineSuppressed);
        self::assertEqualsWithDelta(3.0, (float) $slice->observedMean, 0.01);
        self::assertTrue($slice->memberBoundary);

        self::assertTrue($overlap->phase->hoursReused);
        self::assertEqualsWithDelta(2.0, (float) $overlap->phase->dedupedObserved, 0.01);
        self::assertSame(2, $overlap->phase->contributingEvents);
        self::assertTrue($overlap->phase->lineSuppressed);
        self::assertSame(
            $overlap->eventCount,
            self::getContainer()->get(ClosureEventQuery::class)->countEvents($criteria->withProfile(ClosureProfileRef::group($seed['hospitalId'], $overlapKey))),
        );

        $profile = ClosureProfileRef::group($seed['hospitalId'], $rateKey);
        $eventIds = $this->eventIds($criteria->withProfile($profile));
        $barSeries = $courses->courseBarSeries($profile, $eventIds, false, [0])[0];
        self::assertArrayHasKey('sk1', $barSeries);
        self::assertCount(9, $barSeries['sk1']);
        self::assertCount(9, $courses->courseBarSeries($profile, $eventIds, true, [0])[0]['sk1']);
        $phaseBreakdown = $phases->assignmentPhaseBreakdown($profile, $eventIds);
        self::assertCount(\count(ClosureVolumeStratum::choices()), $phaseBreakdown);
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: string, 3: list<string>, 4: array{int, int, int}}>
     */
    public static function oneEventPhases(): iterable
    {
        // Allocations 30 minutes on either side of each bound. Before #1020 the profile read created_at as UTC
        // against the wall-clock bounds, which moved every allocation by the UTC offset into an earlier phase.
        yield 'summer (UTC+2)' => ['2026-06-15 10:00:00', '2026-06-15 12:00:00', '2026-06', ['03:30', '09:30', '10:30', '11:30', '12:30', '13:30'], [1, 2, 2]];
        yield 'winter (UTC+1)' => ['2026-01-15 10:00:00', '2026-01-15 12:00:00', '2026-01', ['09:30', '10:30', '11:30', '12:30', '18:30'], [1, 2, 1]];
    }

    /**
     * @param list<string>         $times
     * @param array{int, int, int} $expected before, during, after
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('oneEventPhases')]
    public function testOneEventProfilePhaseBreakdownMatchesTheEventPage(string $start, string $end, string $month, array $times, array $expected): void
    {
        self::bootKernel();
        $seed = $this->seedHospital();
        $connection = self::getContainer()->get(Connection::class);
        $eventId = $this->insertEvent($connection, $seed['hospitalId'], $start, $end);
        $this->insertInterval($connection, $eventId, $seed, $seed['specialityA'], $seed['departmentA'], $start, $end, 'unit-phase');
        $day = substr($start, 0, 10);
        foreach ($times as $time) {
            $this->insertAllocation($seed, $day.' '.$time.':00');
        }

        $this->rebuildProjection((int) $seed['importId']);
        $lists = self::getContainer()->get(ClosureProfileListQuery::class);
        $phases = self::getContainer()->get(ClosureProfilePhaseQuery::class);
        $key = (string) $lists->linksForEvent($eventId, $seed['hospitalId'])->groupKey;
        $from = new \DateTimeImmutable($month.'-01');
        $ref = ClosureProfileRef::group($seed['hospitalId'], $key);
        $criteria = $this->criteria($seed['hospitalId'], $from->format('Y-m-d'), $from->modify('+1 month')->format('Y-m-d'));
        $profile = $phases->assignmentPhaseBreakdown($ref, $this->eventIds($criteria->withProfile($ref)))[0];

        $berlin = new \DateTimeZone('Europe/Berlin');
        $event = self::getContainer()->get(ClosureEventAllocationQuery::class)->phaseBreakdown(
            $eventId,
            $seed['hospitalId'],
            new \DateTimeImmutable($start, $berlin),
            new \DateTimeImmutable($end, $berlin),
            ClosureEventAssignmentPopulation::Speciality,
        )[0];

        self::assertSame(ClosureVolumeStratum::All, $profile->stratum);
        self::assertSame(1, $profile->evaluableEvents);
        self::assertSame($expected, [$event->before, $event->during, $event->after]);
        self::assertSame($expected, [$profile->beforeTotal, $profile->duringTotal, $profile->afterTotal]);
    }

    /**
     * #1842: June is covered by an allocation import. Event 1 (10 June) has 2 / 4 / 2 allocations before, during and
     * after; event 2 (20 June) has none, a real 0 / 0 / 0; event 3 (15 July, not covered) has one allocation and is
     * missing data. Evaluable: 2 events, totals 2 / 4 / 2, means 1 / 2 / 1.
     * Without a derived export period the old rule applies: events with at least one allocation (1 and 3).
     *
     * @return iterable<string, array{?string, int, array{int, int, int}, array{float, float, float}}>
     */
    public static function coveredPhaseEvents(): iterable
    {
        yield 'export period covers June' => ['derived', 2, [2, 4, 2], [1.0, 2.0, 1.0]];
        yield 'no export period' => [null, 2, [2, 5, 2], [1.0, 2.5, 1.0]];
    }

    /**
     * @param array{int, int, int}       $totals
     * @param array{float, float, float} $means
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('coveredPhaseEvents')]
    public function testPhaseBreakdownCountsCoveredEventsWithoutAllocations(?string $periodSource, int $evaluable, array $totals, array $means): void
    {
        self::bootKernel();
        $seed = $this->seedHospital();
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement(
            "UPDATE import SET type = 'Allocation', status = 'Completed', export_starts_at = '2026-06-01 00:00:00', export_ends_at = '2026-07-01 00:00:00', export_period_source = :source WHERE id = :id",
            ['source' => $periodSource, 'id' => $seed['importId']],
        );
        $events = [];
        foreach (['2026-06-10', '2026-06-20', '2026-07-15'] as $day) {
            $events[] = $eventId = $this->insertEvent($connection, $seed['hospitalId'], $day.' 10:00:00', $day.' 12:00:00');
            $this->insertInterval($connection, $eventId, $seed, $seed['specialityA'], $seed['departmentA'], $day.' 10:00:00', $day.' 12:00:00', 'unit-covered');
        }
        foreach (['08:00', '09:30', '10:15', '10:30', '11:00', '11:30', '12:15', '13:00'] as $time) {
            $this->insertAllocation($seed, '2026-06-10 '.$time.':00');
        }
        $this->insertAllocation($seed, '2026-07-15 11:00:00');

        $this->rebuildProjection((int) $seed['importId']);
        $lists = self::getContainer()->get(ClosureProfileListQuery::class);
        $phases = self::getContainer()->get(ClosureProfilePhaseQuery::class);
        $key = (string) $lists->linksForEvent($events[0], $seed['hospitalId'])->groupKey;
        $ref = ClosureProfileRef::group($seed['hospitalId'], $key);
        $criteria = $this->criteria($seed['hospitalId'], '2026-06-01', '2026-08-01')->withProfile($ref);
        $all = $phases->assignmentPhaseBreakdown($ref, $this->eventIds($criteria))[0];

        self::assertSame(
            [$evaluable, $totals, $means],
            [$all->evaluableEvents, [$all->beforeTotal, $all->duringTotal, $all->afterTotal], [$all->beforeMean, $all->duringMean, $all->afterMean]],
        );
    }

    /**
     * #3517: the closures of a profile are resolved once and passed on as ids. Speciality A has one closure in the
     * period (10 to 12) and one before it; speciality B has one in the period.
     */
    public function testPhaseBreakdownCountsTheAllocationsOfTheProfilePerStratum(): void
    {
        self::bootKernel();
        $seed = $this->seedHospital();
        $connection = self::getContainer()->get(Connection::class);
        $events = [];
        foreach ([['2026-06-10', 'A'], ['2026-05-20', 'A'], ['2026-06-20', 'B']] as [$day, $name]) {
            $events[] = $event = $this->insertEvent($connection, $seed['hospitalId'], $day.' 10:00:00', $day.' 12:00:00');
            $this->insertInterval($connection, $event, $seed, $seed['speciality'.$name], $seed['department'.$name], $day.' 10:00:00', $day.' 12:00:00', 'unit-strata');
        }
        $flags = ['requiresResus' => false, 'requiresCathlab' => false];
        $this->insertAllocation($seed, '2026-06-10 09:30:00', ['urgency' => AllocationUrgency::OUTPATIENT] + $flags);
        $this->insertAllocation($seed, '2026-06-10 10:30:00', ['requiresResus' => true] + $flags);
        $this->insertAllocation($seed, '2026-06-10 11:30:00', ['urgency' => AllocationUrgency::INPATIENT, 'requiresCathlab' => true] + $flags);
        $this->insertAllocation($seed, '2026-06-10 12:30:00', $flags);
        $this->insertAllocation($seed, '2026-06-10 11:00:00', ['speciality' => SpecialityFactory::find($seed['specialityB'])] + $flags);
        $this->insertAllocation($seed, '2026-05-20 11:00:00', $flags);
        $this->rebuildProjection($seed['importId']);
        $profile = ClosureProfileRef::speciality($seed['hospitalId'], $seed['specialityA']);

        $eventIds = $this->eventIds($this->criteria($seed['hospitalId'], '2026-06-01', '2026-07-01')->withProfile($profile));
        self::assertSame([$events[0]], $eventIds);

        $phases = self::getContainer()->get(ClosureProfilePhaseQuery::class);
        $counts = [];
        foreach ($phases->assignmentPhaseBreakdown($profile, $eventIds) as $row) {
            $counts[$row->stratum->value] = [$row->beforeTotal, $row->duringTotal, $row->afterTotal];
        }
        self::assertSame([
            ClosureVolumeStratum::All->value => [1, 2, 1],
            ClosureVolumeStratum::Sk1->value => [0, 1, 1],
            ClosureVolumeStratum::Sk2->value => [0, 1, 0],
            ClosureVolumeStratum::Sk3->value => [1, 0, 0],
            ClosureVolumeStratum::Resus->value => [0, 1, 0],
            ClosureVolumeStratum::Cathlab->value => [0, 1, 0],
        ], $counts);
        self::assertNull($phases->assignmentPhaseBreakdown($profile, [])[0]->duringTotal);
    }

    public function testCombinedSeriesCountsAssignmentsOncePerEventSlice(): void
    {
        self::bootKernel();
        $seed = $this->seedHospital();
        $connection = self::getContainer()->get(Connection::class);
        $eventId = $this->insertEvent($connection, $seed['hospitalId'], '2026-07-01 10:00:00', '2026-07-01 11:00:00');
        $this->insertInterval($connection, $eventId, $seed, $seed['specialityA'], $seed['departmentA'], '2026-07-01 10:00:00', '2026-07-01 11:00:00', 'unit-combined');
        $this->insertInterval($connection, $eventId, $seed, $seed['specialityB'], $seed['departmentB'], '2026-07-01 10:00:00', '2026-07-01 11:00:00', 'unit-combined');
        $this->insertVolume($connection, $eventId, $seed, $seed['specialityA'], '2026-07-01 10:00:00', '2026-07-01 11:00:00', 2, 1, 'reliable', '2026-07-01 08:00:00', true);
        $this->insertVolume($connection, $eventId, $seed, $seed['specialityB'], '2026-07-01 10:00:00', '2026-07-01 11:00:00', 2, 1, 'reliable', '2026-07-01 08:00:00', true);

        $this->rebuildProjection((int) $seed['importId']);
        $profiles = self::getContainer()->get(ClosureProfileQuery::class);
        $lists = self::getContainer()->get(ClosureProfileListQuery::class);
        $key = (string) $lists->linksForEvent($eventId, $seed['hospitalId'])->groupKey;
        $view = $profiles->view(
            $this->criteria($seed['hospitalId'], '2026-01-01', '2027-01-01')->withProfile(ClosureProfileRef::group($seed['hospitalId'], $key)),
            ClosureVolumeStratum::Sk1,
        );
        self::assertInstanceOf(ClosureProfileView::class, $view);
        $combined = null;
        foreach ($view->startCourse as $series) {
            if ($series->combined) {
                $combined = $series;
            }
        }
        self::assertNotNull($combined);
        self::assertEqualsWithDelta(4.0, (float) $this->pointFrom($combined->points, 0)->observedMean, 0.01);
        self::assertSame(1, $view->eventCount);
    }

    public function testCourseShowsSixHoursOutsideAndThreeHoursInsideTheClosure(): void
    {
        self::bootKernel();
        $seed = $this->seedHospital();
        $connection = self::getContainer()->get(Connection::class);
        $eventId = $this->insertEvent($connection, $seed['hospitalId'], '2026-07-01 10:00:00', '2026-07-01 11:00:00');
        $this->insertInterval($connection, $eventId, $seed, $seed['specialityA'], $seed['departmentA'], '2026-07-01 10:00:00', '2026-07-01 11:00:00', 'unit-window');
        $this->insertVolume($connection, $eventId, $seed, $seed['specialityA'], '2026-07-01 10:00:00', '2026-07-01 11:00:00', 2, 1, 'reliable', '2026-07-01 08:00:00', true);

        $this->rebuildProjection((int) $seed['importId']);
        $profiles = self::getContainer()->get(ClosureProfileQuery::class);
        $lists = self::getContainer()->get(ClosureProfileListQuery::class);
        $key = (string) $lists->linksForEvent($eventId, $seed['hospitalId'])->groupKey;
        $view = $profiles->view(
            $this->criteria($seed['hospitalId'], '2026-01-01', '2027-01-01')->withProfile(ClosureProfileRef::group($seed['hospitalId'], $key)),
            ClosureVolumeStratum::Sk1,
        );
        self::assertInstanceOf(ClosureProfileView::class, $view);
        self::assertNotEmpty($view->startCourse);
        self::assertNotEmpty($view->endCourse);

        $offsets = static fn (array $points): array => array_map(static fn (ClosureProfileCoursePoint $point): int => $point->offset, $points);
        self::assertSame(range(-6, 2), $offsets($view->startCourse[0]->points));
        self::assertSame(range(-3, 5), $offsets($view->endCourse[0]->points));
    }

    /**
     * #3512: two events that start together have the same reference cutoff, but another reference once they end at
     * different times. The hour both share counts with the values of the first event, whatever order the rows are read in.
     */
    public function testAnHourSharedByEventsWithTheSameStartCountsWithTheFirstEvent(): void
    {
        self::bootKernel();
        $seed = $this->seedHospital();
        $connection = self::getContainer()->get(Connection::class);
        $first = $this->insertEvent($connection, $seed['hospitalId'], '2026-06-20 10:00:00', '2026-06-20 11:00:00');
        $second = $this->insertEvent($connection, $seed['hospitalId'], '2026-06-20 10:00:00', '2026-06-20 12:00:00');
        $this->insertInterval($connection, $first, $seed, $seed['specialityB'], $seed['departmentB'], '2026-06-20 10:00:00', '2026-06-20 11:00:00', 'unit-tie');
        $this->insertInterval($connection, $second, $seed, $seed['specialityB'], $seed['departmentB'], '2026-06-20 10:00:00', '2026-06-20 12:00:00', 'unit-tie');
        $this->insertVolume($connection, $second, $seed, $seed['specialityB'], '2026-06-20 10:00:00', '2026-06-20 11:00:00', 2, 5, 'reliable', '2026-06-20 10:00:00', true);
        $this->insertVolume($connection, $first, $seed, $seed['specialityB'], '2026-06-20 10:00:00', '2026-06-20 11:00:00', 2, 3, 'reliable', '2026-06-20 10:00:00', true);
        $this->rebuildProjection((int) $seed['importId']);
        $profile = ClosureProfileRef::speciality($seed['hospitalId'], $seed['specialityB']);

        $phase = self::getContainer()->get(ClosureProfilePhaseQuery::class)->phase(
            $profile,
            $this->eventIds($this->criteria($seed['hospitalId'], '2026-01-01', '2027-01-01')->withProfile($profile)),
            ClosureVolumeStratum::Sk1,
        );

        self::assertEqualsWithDelta(3.0, (float) $phase->dedupedExpected, 0.0001);
    }

    /** #3517: one query returns the bars of every speciality and of all specialities together. */
    public function testBarSeriesAreCountedPerSpecialityAndTogetherAroundStartAndEnd(): void
    {
        self::bootKernel();
        $seed = $this->seedHospital();
        $connection = self::getContainer()->get(Connection::class);
        $event = $this->insertEvent($connection, $seed['hospitalId'], '2026-06-20 10:00:00', '2026-06-20 12:00:00');
        foreach ([[$seed['specialityA'], $seed['departmentA']], [$seed['specialityB'], $seed['departmentB']]] as [$speciality, $department]) {
            $this->insertInterval($connection, $event, $seed, $speciality, $department, '2026-06-20 10:00:00', '2026-06-20 12:00:00', 'unit-bars');
        }
        // Speciality, hour, observed allocations, urgency.
        foreach ([
            [$seed['specialityA'], 10, 2, 1],
            [$seed['specialityA'], 11, 3, 1],
            [$seed['specialityB'], 10, 5, 1],
            [$seed['specialityB'], 10, 1, 2],
        ] as [$speciality, $hour, $observed, $urgency]) {
            $this->insertVolume($connection, $event, $seed, $speciality, sprintf('2026-06-20 %d:00:00', $hour), sprintf('2026-06-20 %d:00:00', $hour + 1), $observed, 1, 'reliable', '2026-06-20 10:00:00', true, $urgency);
        }
        $this->rebuildProjection($seed['importId']);
        $profile = ClosureProfileRef::hospital($seed['hospitalId']);
        $eventIds = $this->eventIds($this->criteria($seed['hospitalId'], '2026-01-01', '2027-01-01')->withProfile($profile));
        $courses = self::getContainer()->get(ClosureProfileCourseQuery::class);
        $seriesIds = [0, $seed['specialityA'], $seed['specialityB'], 999_999];

        // Hours -6 to +2 from the start at 10:00: the hour from 10 to 11 is at index 6, the hour from 11 to 12 at 7.
        $start = $courses->courseBarSeries($profile, $eventIds, false, $seriesIds);
        self::assertSame([null, null, null, null, null, null, 7, 3, null], $start[0]['sk1']);
        self::assertSame([null, null, null, null, null, null, 2, 3, null], $start[$seed['specialityA']]['sk1']);
        self::assertSame([null, null, null, null, null, null, 5, null, null], $start[$seed['specialityB']]['sk1']);
        self::assertSame([null, null, null, null, null, null, 1, null, null], $start[$seed['specialityB']]['sk2']);
        self::assertSame(array_fill(0, 9, null), $start[999_999]['sk1']);

        // Hours -3 to +5 from the end at 12:00: the hour from 10 to 11 is at index 1, the hour from 11 to 12 at 2.
        $end = $courses->courseBarSeries($profile, $eventIds, true, $seriesIds);
        self::assertSame([null, 7, 3, null, null, null, null, null, null], $end[0]['sk1']);
        self::assertSame([null, 2, 3, null, null, null, null, null, null], $end[$seed['specialityA']]['sk1']);
        self::assertSame([null, 5, null, null, null, null, null, null, null], $end[$seed['specialityB']]['sk1']);
    }

    /** #3515: the same hour of two hospitals is two hours, not an hour shared by two events. */
    public function testTheSameHourOfTwoHospitalsCountsForBoth(): void
    {
        self::bootKernel();
        $first = $this->seedHospital();
        $second = [...$first, 'hospitalId' => (int) HospitalFactory::createOne([
            'state' => StateFactory::first(),
            'dispatchArea' => DispatchAreaFactory::first(),
        ])->getId()];
        $connection = self::getContainer()->get(Connection::class);
        foreach ([[$first, 2, 3], [$second, 4, 5]] as [$seed, $observed, $expected]) {
            $event = $this->insertEvent($connection, $seed['hospitalId'], '2026-06-20 10:00:00', '2026-06-20 11:00:00');
            $this->insertInterval($connection, $event, $seed, $seed['specialityB'], $seed['departmentB'], '2026-06-20 10:00:00', '2026-06-20 11:00:00', 'unit-shared');
            $this->insertVolume($connection, $event, $seed, $seed['specialityB'], '2026-06-20 10:00:00', '2026-06-20 11:00:00', $observed, $expected, 'reliable', '2026-06-20 10:00:00', true);
        }
        $this->rebuildProjection($first['importId']);
        $profile = ClosureProfileRef::speciality(0, $first['specialityB']);

        $phase = self::getContainer()->get(ClosureProfilePhaseQuery::class)->phase(
            $profile,
            $this->eventIds($this->criteria([$first['hospitalId'], $second['hospitalId']], '2026-01-01', '2027-01-01')->withProfile($profile)),
            ClosureVolumeStratum::Sk1,
        );

        self::assertSame(2, $phase->contributingEvents);
        self::assertEqualsWithDelta(6.0, (float) $phase->dedupedObserved, 0.0001);
        self::assertEqualsWithDelta(8.0, (float) $phase->dedupedExpected, 0.0001);
        self::assertFalse($phase->hoursReused);
    }

    /**
     * @return array{hospitalId: int, importId: int, specialityA: int, specialityB: int, departmentA: int, departmentB: int}
     */
    private function seedHospital(): array
    {
        $user = UserFactory::createOne(['username' => 'closure-profile-'.bin2hex(random_bytes(4))]);
        $state = StateFactory::createOne();
        $dispatch = DispatchAreaFactory::createOne(['state' => $state]);
        $hospital = HospitalFactory::createOne(['name' => 'Profile Hospital', 'state' => $state, 'dispatchArea' => $dispatch, 'owner' => $user]);
        $specialityA = SpecialityFactory::createOne(['name' => 'Profile Speciality A']);
        $specialityB = SpecialityFactory::createOne(['name' => 'Profile Speciality B']);
        $departmentA = DepartmentFactory::createOne(['name' => 'Closed Profile Department']);
        $departmentB = DepartmentFactory::createOne(['name' => 'Other Profile Department']);
        $open = DepartmentFactory::createOne(['name' => 'Open Profile Department']);
        AssignmentFactory::createOne(['name' => 'Profile Assignment']);
        IndicationRawFactory::createOne(['name' => 'Profile Raw', 'code' => random_int(1000, 9999)]);
        IndicationNormalizedFactory::createOne(['name' => 'Profile Indication '.bin2hex(random_bytes(3))]);
        $import = ImportFactory::createOne(['hospital' => $hospital, 'createdBy' => $user]);
        AllocationFactory::createOne([
            'state' => $state,
            'dispatchArea' => $dispatch,
            'urgency' => AllocationUrgency::EMERGENCY,
            'arrivalAt' => new \DateTimeImmutable('2026-05-01 10:30:00'),
            'departmentWasClosed' => true,
            'import' => $import,
            'hospital' => $hospital,
            'speciality' => $specialityA,
            'department' => $departmentA,
            'createdAt' => new \DateTimeImmutable('2026-05-01 10:30:00'),
            'indicationNormalized' => IndicationNormalizedFactory::random(),
        ]);
        AllocationFactory::createOne([
            'state' => $state,
            'dispatchArea' => $dispatch,
            'urgency' => AllocationUrgency::EMERGENCY,
            'arrivalAt' => new \DateTimeImmutable('2026-05-01 10:45:00'),
            'departmentWasClosed' => false,
            'import' => $import,
            'hospital' => $hospital,
            'speciality' => $specialityA,
            'department' => $open,
            'createdAt' => new \DateTimeImmutable('2026-05-01 10:45:00'),
            'indicationNormalized' => IndicationNormalizedFactory::random(),
        ]);

        return [
            'hospitalId' => (int) $hospital->getId(),
            'importId' => (int) $import->getId(),
            'specialityA' => (int) $specialityA->getId(),
            'specialityB' => (int) $specialityB->getId(),
            'departmentA' => (int) $departmentA->getId(),
            'departmentB' => (int) $departmentB->getId(),
        ];
    }

    /**
     * @param array{hospitalId: int, specialityA: int, specialityB: int, departmentA: int, departmentB: int} $seed
     */
    private function insertInterval(
        Connection $connection,
        int $eventId,
        array $seed,
        int $specialityId,
        int $departmentId,
        string $start,
        string $end,
        string $unit,
    ): void {
        $intervalId = (int) $connection->fetchOne(<<<'SQL'
INSERT INTO closure_analysis_interval (
    event_id, hospital_id, speciality_id, department_id, starts_at, ends_at, reason, facility_kind, closure_unit, fingerprint
) VALUES (
    :event, :hospital, :speciality, :department, :start, :end, 'no_bed_capacity', 'clinic', :unit, :fingerprint
) RETURNING id
SQL, [
            'event' => $eventId,
            'hospital' => $seed['hospitalId'],
            'speciality' => $specialityId,
            'department' => $departmentId,
            'start' => $start,
            'end' => $end,
            'unit' => $unit,
            'fingerprint' => 'profile-'.$eventId.'-'.$specialityId.'-'.$departmentId.'-'.$start,
        ]);
        $connection->insert('closure_analysis_care_level', [
            'analysis_interval_id' => $intervalId,
            'care_level' => 'emergency',
        ]);
    }

    /**
     * @param array{hospitalId: int, importId: int, specialityA: int, departmentA: int} $seed
     * @param array<string, mixed>                                                      $attributes
     */
    private function insertAllocation(array $seed, string $createdAt, array $attributes = []): void
    {
        $hospital = HospitalFactory::find($seed['hospitalId']);
        AllocationFactory::createOne($attributes + [
            'state' => $hospital->getState(),
            'dispatchArea' => $hospital->getDispatchArea(),
            'urgency' => AllocationUrgency::EMERGENCY,
            'arrivalAt' => new \DateTimeImmutable($createdAt),
            'departmentWasClosed' => false,
            'import' => ImportFactory::find($seed['importId']),
            'hospital' => $hospital,
            'speciality' => SpecialityFactory::find($seed['specialityA']),
            'department' => DepartmentFactory::find($seed['departmentA']),
            'createdAt' => new \DateTimeImmutable($createdAt),
            'indicationNormalized' => IndicationNormalizedFactory::random(),
        ]);
    }

    private function insertEvent(Connection $connection, int $hospitalId, string $start, string $end): int
    {
        return (int) $connection->fetchOne(<<<'SQL'
INSERT INTO closure_event (hospital_id, event_type, grouping_key, grouping_rule, starts_at, ends_at)
VALUES (:hospital, 'single', :grouping_key, 'test', :start, :end)
RETURNING id
SQL, [
            'hospital' => $hospitalId,
            'grouping_key' => 'profile-event-'.$hospitalId.'-'.$start.'-'.bin2hex(random_bytes(3)),
            'start' => $start,
            'end' => $end,
        ]);
    }

    /**
     * @param array{hospitalId: int} $seed
     */
    private function insertVolume(
        Connection $connection,
        int $eventId,
        array $seed,
        int $specialityId,
        string $bucketStart,
        string $bucketEnd,
        float $observed,
        float $expected,
        string $quality,
        string $cutoff,
        bool $inClosure,
        int $urgency = 1,
    ): void {
        ClosureVolumeHourRows::insert($connection, [
            'event_id' => $eventId,
            'scope' => 'speciality',
            'hospital_id' => $seed['hospitalId'],
            'speciality_id' => $specialityId,
            'department_id' => 0,
            'metric_kind' => ClosureVolumeMetricKind::forUrgency($urgency)->value,
            'bucket_start' => $bucketStart,
            'bucket_end' => $bucketEnd,
            'in_closure' => $inClosure,
            'observed_area' => $observed,
            'expected_area' => 'insufficient' === $quality ? null : $expected,
            'reference_cutoff' => $cutoff,
        ]);
    }

    /**
     * @param int|list<int> $hospitalIds
     */
    private function criteria(int|array $hospitalIds, string $from, string $to): ClosureAnalyticsCriteria
    {
        $hospitalIds = (array) $hospitalIds;

        return new ClosureAnalyticsCriteria(
            new StatisticsScopeCriteria($hospitalIds),
            new StatisticsPeriodBounds(new \DateTimeImmutable($from), new \DateTimeImmutable($to)),
            TimeSeriesGrain::Month,
            new StatisticsFilter(StatisticsFilterScope::Hospital, $hospitalIds[0], null, StatisticsFilterPeriod::AllTime, null),
        );
    }

    /**
     * @return list<int>
     */
    private function eventIds(ClosureAnalyticsCriteria $criteria): array
    {
        return self::getContainer()->get(ClosureProfileQuery::class)->eventIds($criteria);
    }

    private function department(ClosureProfileView $view, string $name): ClosureProfileDepartment
    {
        foreach ($view->departments as $department) {
            if ($department->name === $name) {
                return $department;
            }
        }
        self::fail('Missing department '.$name);
    }

    private function yearCount(ClosureProfileView $view, int $year): int
    {
        foreach ($view->coverage->yearHeatmap as $row) {
            foreach ($row as $cell) {
                if ($cell['year'] === $year) {
                    return $cell['count'];
                }
            }
        }
        self::fail('Missing coverage year '.$year);
    }

    private function point(ClosureProfileView $view, int $offset): ClosureProfileCoursePoint
    {
        self::assertNotEmpty($view->startCourse);

        return $this->pointFrom($view->startCourse[0]->points, $offset);
    }

    /**
     * @param list<ClosureProfileCoursePoint> $points
     */
    private function pointFrom(array $points, int $offset): ClosureProfileCoursePoint
    {
        foreach ($points as $point) {
            if ($point->offset === $offset) {
                return $point;
            }
        }
        self::fail('Missing course offset '.$offset);
    }

    /**
     * Closure Analytics counts only allocations in the projection (#1790).
     */
    private function rebuildProjection(int ...$importIds): void
    {
        $rebuilder = self::getContainer()->get(\App\Statistics\Application\Contract\AllocationStatsProjectionRebuildInterface::class);
        foreach ($importIds as $importId) {
            $rebuilder->rebuildForImport($importId);
        }
    }
}
