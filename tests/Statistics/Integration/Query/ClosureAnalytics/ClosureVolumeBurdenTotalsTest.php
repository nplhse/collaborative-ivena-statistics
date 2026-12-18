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
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeStratum;
use App\Statistics\ClosureAnalytics\Infrastructure\Query\ClosureVolumeProjectionQuery;
use App\Tests\Statistics\Support\RebuildsClosureAnalysis;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * The overview burden sums the closure hours in SQL (#2740). The hours are written straight into the projection, so
 * every value below can be followed by hand.
 */
#[CoversClass(ClosureVolumeProjectionQuery::class)]
#[ResetDatabase]
final class ClosureVolumeBurdenTotalsTest extends KernelTestCase
{
    use Factories;
    use RebuildsClosureAnalysis;

    private int $hospitalId;

    private int $specialityId;

    public function testCountsEachPopulationHourOnceWithTheEarliestOverlappingCutoffAndItsShareOfThePeriod(): void
    {
        [$first, $second] = $this->events([
            'first' => ['2026-06-02 10:00:00', '2026-06-02 12:00:00'],
            'second' => ['2026-06-02 20:00:00', '2026-06-02 21:00:00'],
        ]);
        $departmentA = (int) DepartmentFactory::createOne()->getId();
        $departmentB = (int) DepartmentFactory::createOne()->getId();

        // 11:00 of department A from both events: the earlier cutoff wins, so 2 and 4 count, not 9 and 9.
        $this->hour($first, $departmentA, '2026-06-02 11:00:00', '2026-06-02 12:00:00', 9, 9, '2026-06-01 12:00:00');
        $this->hour($second, $departmentA, '2026-06-02 11:00:00', '2026-06-02 12:00:00', 2, 4, '2026-06-01 11:00:00');
        // 10:00 of department A: the period starts at 10:30, so half of 6 and 8 counts. The row with the earlier
        // cutoff ends at 10:20, before the period, and does not take part.
        $this->hour($first, $departmentA, '2026-06-02 10:00:00', '2026-06-02 11:00:00', 6, 8, '2026-06-01 12:00:00');
        $this->hour($second, $departmentA, '2026-06-02 10:00:00', '2026-06-02 10:20:00', 100, 100, '2026-06-01 10:00:00', 1200);
        // 12:00 of department B has no expectation: 1 counts as observed, the reference is partial.
        $this->hour($first, $departmentB, '2026-06-02 12:00:00', '2026-06-02 13:00:00', 1, null, '2026-06-01 12:00:00');
        // Not part of the burden: an hour without closure relevance and an hour after the period.
        $this->hour($first, $departmentB, '2026-06-02 13:00:00', '2026-06-02 14:00:00', 50, 50, '2026-06-01 12:00:00', relevance: 'none');
        $this->hour($second, $departmentB, '2026-06-03 00:00:00', '2026-06-03 01:00:00', 70, 70, '2026-06-01 12:00:00');

        $totals = $this->query()->burdenTotals(
            $this->criteria(new \DateTimeImmutable('2026-06-02 10:30:00'), new \DateTimeImmutable('2026-06-03 00:00:00')),
            ClosureVolumeStratum::All,
            new \DateTimeImmutable('2026-06-03 00:00:00'),
        );

        self::assertEqualsWithDelta(2.0 + 3.0 + 1.0, $totals->observedArea ?? -1, 0.0001);
        self::assertEqualsWithDelta(4.0 + 4.0, $totals->expectedArea ?? -1, 0.0001);
        self::assertEqualsWithDelta(-2.0, $totals->absoluteDeviation ?? 0, 0.0001);
        self::assertEqualsWithDelta(-0.25, $totals->relativeDeviation ?? 0, 0.0001);
        self::assertTrue($totals->partialReference);
        self::assertFalse($totals->partialObservation);
        self::assertSame(3, $totals->sliceCount);
    }

    public function testReadsBucketsOnTheBerlinClockAndHasNoLowerBoundForAllTime(): void
    {
        [$event] = $this->events(['fall-back' => ['2026-10-25 01:00:00', '2026-10-25 04:00:00']]);
        $department = (int) DepartmentFactory::createOne()->getId();
        // Naive bucket times are read on the Berlin clock, and a time in the repeated hour as CET. This is the
        // behaviour of the former PHP aggregation, see #2772: 01:00 (CEST) to 02:00 (CET) gives 7200 seconds, twice the
        // bucket, and the repeated hour 02:00 to 03:00 (one bucket of 7200 seconds) gives 3600 seconds, half of it.
        $this->hour($event, $department, '2026-10-25 01:00:00', '2026-10-25 02:00:00', 3, 3, '2026-10-20 00:00:00');
        $this->hour($event, $department, '2026-10-25 02:00:00', '2026-10-25 03:00:00', 4, 4, '2026-10-20 00:00:00', 7200);
        $this->hour($event, $department, '2026-10-25 03:00:00', '2026-10-25 04:00:00', 5, null, '2026-10-20 00:00:00');

        $totals = $this->query()->burdenTotals(
            $this->criteria(null, null),
            ClosureVolumeStratum::All,
            new \DateTimeImmutable('2026-11-01 00:00:00'),
        );

        self::assertEqualsWithDelta(3.0 * 2 + 4.0 / 2 + 5.0, $totals->observedArea ?? -1, 0.0001);
        self::assertEqualsWithDelta(3.0 * 2 + 4.0 / 2, $totals->expectedArea ?? -1, 0.0001);
        self::assertTrue($totals->partialReference);
        self::assertSame(3, $totals->sliceCount);
    }

    public function testAnEmptyScopeHasNoTotals(): void
    {
        $this->events(['only' => ['2026-06-02 10:00:00', '2026-06-02 11:00:00']]);

        $totals = $this->query()->burdenTotals(
            $this->criteria(new \DateTimeImmutable('2026-06-01'), new \DateTimeImmutable('2026-07-01')),
            ClosureVolumeStratum::All,
            new \DateTimeImmutable('2026-07-01'),
        );

        self::assertNull($totals->observedArea);
        self::assertNull($totals->expectedArea);
        self::assertNull($totals->absoluteDeviation);
        self::assertFalse($totals->partialReference);
        self::assertFalse($totals->partialObservation);
        self::assertSame(0, $totals->sliceCount);
    }

    public function testAScopeWithoutHospitalsHasNoTotals(): void
    {
        self::bootKernel();
        $criteria = new ClosureAnalyticsCriteria(
            new StatisticsScopeCriteria([]),
            new StatisticsPeriodBounds(new \DateTimeImmutable('2026-06-01'), new \DateTimeImmutable('2026-07-01')),
            TimeSeriesGrain::Month,
            new StatisticsFilter(StatisticsFilterScope::MyHospitals, null, null, StatisticsFilterPeriod::AllTime),
        );

        $totals = $this->query()->burdenTotals($criteria, ClosureVolumeStratum::All, new \DateTimeImmutable('2026-07-01'));

        self::assertNull($totals->observedArea);
        self::assertNull($totals->expectedArea);
        self::assertSame(0, $totals->sliceCount);
    }

    /**
     * @param array<string, array{string, string}> $closures
     *
     * @return list<int> the event id of each closure, in the given order
     */
    private function events(array $closures): array
    {
        self::bootKernel();
        $user = UserFactory::createOne();
        $hospital = HospitalFactory::createOne();
        $import = ImportFactory::createOne(['hospital' => $hospital, 'createdBy' => $user]);
        $this->hospitalId = (int) $hospital->getId();
        $this->specialityId = (int) SpecialityFactory::createOne()->getId();
        $departmentId = (int) DepartmentFactory::createOne()->getId();
        $connection = self::getContainer()->get(Connection::class);
        foreach ($closures as $groupId => [$startsAt, $endsAt]) {
            $connection->insert('closure_interval', [
                'hospital_id' => $this->hospitalId,
                'import_id' => $import->getId(),
                'speciality_id' => $this->specialityId,
                'department_id' => $departmentId,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'care_level' => 'emergency',
                'reason' => 'no_bed_capacity',
                'facility_kind' => 'clinic',
                'closure_unit' => 'Unit A',
                'source_group_id' => $groupId,
                'source_recorded_at' => $startsAt,
                'source_changed_at' => $startsAt,
            ]);
        }
        $this->rebuildClosureAnalysis();

        return array_map(fn (string $groupId): int => $this->closureEventId($this->hospitalId, $groupId), array_map(strval(...), array_keys($closures)));
    }

    private function hour(
        int $eventId,
        int $departmentId,
        string $start,
        string $end,
        ?float $observed,
        ?float $expected,
        string $referenceCutoff,
        int $bucketSeconds = 3600,
        string $relevance = 'closed',
    ): void {
        self::getContainer()->get(Connection::class)->insert('closure_volume_population_hour', [
            'event_id' => $eventId,
            'scope' => 'department',
            'hospital_id' => $this->hospitalId,
            'speciality_id' => $this->specialityId,
            'department_id' => $departmentId,
            'bucket_start' => $start,
            'emergency_bucket_end' => $end,
            'emergency_in_closure' => 'true',
            'emergency_observed_area' => $observed,
            'emergency_expected_area' => $expected,
            'emergency_bucket_seconds' => $bucketSeconds,
            'emergency_closure_relevance' => $relevance,
            'emergency_reference_cutoff' => $referenceCutoff,
        ]);
    }

    private function criteria(?\DateTimeImmutable $from, ?\DateTimeImmutable $toExclusive): ClosureAnalyticsCriteria
    {
        return new ClosureAnalyticsCriteria(
            new StatisticsScopeCriteria([$this->hospitalId]),
            new StatisticsPeriodBounds($from, $toExclusive),
            TimeSeriesGrain::Month,
            new StatisticsFilter(StatisticsFilterScope::Hospital, $this->hospitalId, null, StatisticsFilterPeriod::AllTime),
        );
    }

    private function query(): ClosureVolumeProjectionQuery
    {
        return self::getContainer()->get(ClosureVolumeProjectionQuery::class);
    }
}
