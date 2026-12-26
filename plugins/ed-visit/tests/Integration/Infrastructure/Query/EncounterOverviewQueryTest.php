<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Tests\Integration\Infrastructure\Query;

use App\Allocation\Domain\Entity\Hospital;
use App\Tests\Support\Encounter\EncounterDataFixtures;
use App\Tests\Support\Encounter\EncounterTestFixtures;
use Cois\Plugin\EdVisit\Application\Overview\EncounterOverview;
use Cois\Plugin\EdVisit\Application\Overview\EncounterOverviewFactory;
use Cois\Plugin\EdVisit\Application\Overview\EncounterPeriod;
use Cois\Plugin\EdVisit\Application\Overview\OverviewCount;
use Cois\Plugin\EdVisit\Application\Overview\ProcessInterval;
use Cois\Plugin\EdVisit\Application\Overview\ProcessTimeRow;
use Cois\Plugin\EdVisit\Application\Overview\RouteLinkRow;
use Cois\Plugin\EdVisit\Application\Overview\TimeBucket;
use Cois\Plugin\EdVisit\Application\Overview\TimeGrain;
use Cois\Plugin\EdVisit\Infrastructure\Query\EncounterOverviewQuery;
use Cois\Plugin\EdVisit\Tests\Support\MatchingDataFixtures;
use Cois\Plugin\EdVisit\Tests\Support\OverviewDataFixtures;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * Figures of the encounter overview (#1055) on the hand-made data of OverviewDataFixtures: period
 * 10–12 October 2026 holds V1–V7, B2 (10 Oct 00:00) and B3 (12 Oct 23:59) = 9 visits; B1 (9 Oct
 * 23:59) and B4 (13 Oct 00:00) lie outside. The other hospital is never counted.
 */
#[ResetDatabase]
final class EncounterOverviewQueryTest extends KernelTestCase
{
    use EncounterDataFixtures;
    use EncounterTestFixtures;
    use MatchingDataFixtures;
    use OverviewDataFixtures;

    private Hospital $hospital;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->hospital = $this->encounterHospital();
        $this->loadOverviewData($this->hospital, $this->encounterHospital(), $this->user());
    }

    public function testCoverageCountsVisitsImportsAndDaysOfThePeriodByTheirAnchor(): void
    {
        $coverage = $this->query()->coverage($this->hospitalId(), $this->period());

        self::assertSame(9, $coverage->visits, 'V1–V7, B2 at 00:00 of the first day and B3 at 23:59 of the last day.');
        self::assertSame(2, $coverage->imports);
        self::assertSame(3, $coverage->days);
        self::assertSame('2026-10-10 00:00', $coverage->firstAnchor?->format('Y-m-d H:i'));
        self::assertSame('2026-10-12 23:59', $coverage->lastAnchor?->format('Y-m-d H:i'));

        $allTime = $this->query()->coverage($this->hospitalId(), EncounterPeriod::allTime());
        self::assertSame(11, $allTime->visits, 'B1 and B4 just outside the period count without a period.');
        self::assertSame(5, $allTime->days);
        self::assertSame('2026-10-09 23:59', $allTime->firstAnchor?->format('Y-m-d H:i'));
        self::assertSame('2026-10-13 00:00', $allTime->lastAnchor?->format('Y-m-d H:i'));
    }

    public function testVisitsByArrivalRouteAndLinkStatus(): void
    {
        self::assertSame([
            'ems' => ['auto_accepted' => 3, 'confirmed' => 1, 'not_linked' => 1],
            'self' => ['not_linked' => 2],
            'unknown' => ['not_linked' => 2],
        ], $this->query()->visitsByRouteAndLink($this->hospitalId(), $this->period()), 'EMS: V1, V4, B3 automatic, V2 confirmed, V3 only proposed; self: V5, V6 rejected; unknown: V7 other, B2 empty.');
    }

    /**
     * Automatic links the plausibility bonus decided (#1156): V1 and B3 (EMS, automatic) and V2 (EMS, confirmed) carry
     * the flag; only V1 and B3 count, confirmed links never. 2 of 3 automatic EMS links, 2 × 100 / 3 = 66.7 %.
     * All 6 automatic links of the other hospital carry it too: 6 of 6, 100 %, counted only there.
     */
    public function testAutomaticLinksDecidedByThePlausibilityBonusPerRoute(): void
    {
        $connection = $this->encounterEntityManager()->getConnection();
        $ids = $connection->fetchFirstColumn('SELECT id FROM encounter WHERE hospital_id = ? ORDER BY id', [$this->hospitalId()]);
        // Visits in insertion order: V1, V2, V3, V4, V5, V6, V7, B2, B3, B1, B4.
        $connection->executeStatement(
            'UPDATE encounter_match SET plausibility_decisive = true WHERE encounter_id IN (?, ?, ?) OR hospital_id <> ?',
            [$ids[0], $ids[1], $ids[8], $this->hospitalId()],
        );

        self::assertSame(['ems' => 2], $this->query()->bonusDecidedLinksByRoute($this->hospitalId(), $this->period()));

        $total = $this->overview($this->period())->routeLink[3];
        self::assertSame(['total', 2], [$total->route, $total->bonusDecided->count]);
        self::assertEqualsWithDelta(2 * 100 / 3, $total->bonusDecided->share, 0.0001);

        $other = array_first(array_filter(array_keys($this->query()->hospitalsWithVisits()), fn (int $id): bool => $id !== $this->hospitalId()));
        self::assertSame(['ems' => 6], $this->query()->bonusDecidedLinksByRoute($other, $this->period()));
        $factory = self::getContainer()->get(EncounterOverviewFactory::class);
        self::assertInstanceOf(EncounterOverviewFactory::class, $factory);
        $otherTotal = $factory->create($other, $this->period())->routeLink[3];
        self::assertSame([6, 100.0], [$otherTotal->bonusDecided->count, $otherTotal->bonusDecided->share]);
    }

    public function testCountsOfTriageDispositionAndCareLevel(): void
    {
        $query = $this->query();
        $hospital = $this->hospitalId();
        $period = $this->period();

        self::assertSame(['' => 1, 'blue' => 1, 'green' => 2, 'orange' => 2, 'red' => 1, 'yellow' => 2], $query->visitsByCategory($hospital, $period));
        self::assertSame(['' => 3, 'kopfschmerz' => 2, 'thoraxschmerz' => 3, 'wunden' => 1], $query->visitsByDiagram($hospital, $period));
        self::assertSame(['' => 1, 'admitted' => 3, 'died' => 1, 'home' => 2, 'left_before_completion' => 1, 'transferred_external' => 1], $query->visitsByDisposition($hospital, $period));
        self::assertSame(['' => 1, 'icu' => 1, 'monitoring' => 1, 'ward' => 1], $query->visitsByCareLevel($hospital, $period), 'Only V1, V2, V4 (admitted) and V3 (transferred, no care level).');
    }

    /**
     * Valid durations and continuous percentiles (position p × (n − 1), linear interpolation):
     * assessment 5, 10, 15, 20, 25, 30 → Q1 10 + 0.25 × 5 = 11.25, median (15 + 20) / 2 = 17.5, Q3 20 + 0.75 × 5 = 23.75;
     * physician 20, 40, 45, 60, 120 (V5 −10 negative) → 40, 45, 60;
     * discharge 0, 120, 180, 240, 1440 (V4 1560 implausible) → 120, 180, 240.
     * Means of the same durations: 105 / 6 = 17.5; 285 / 5 = 57; 1980 / 5 = 396.
     * V6, B2 and B3 have no ED admission and are missing in all three.
     */
    public function testProcessTimesRecomputedFromTimestamps(): void
    {
        $query = $this->query();

        $assessment = $query->processTime($this->hospitalId(), $this->period(), ProcessInterval::AdmissionToAssessment);
        self::assertSame([6, 3, 0, 0], [$assessment->valid, $assessment->missing, $assessment->negative, $assessment->implausible]);
        self::assertSame([11.25, 17.5, 23.75], [$assessment->q1, $assessment->median, $assessment->q3]);
        self::assertSame(17.5, $assessment->mean);

        $physician = $query->processTime($this->hospitalId(), $this->period(), ProcessInterval::AdmissionToPhysician);
        self::assertSame([5, 3, 1, 0], [$physician->valid, $physician->missing, $physician->negative, $physician->implausible]);
        self::assertSame([40.0, 45.0, 60.0], [$physician->q1, $physician->median, $physician->q3]);
        self::assertSame(57.0, $physician->mean);

        $discharge = $query->processTime($this->hospitalId(), $this->period(), ProcessInterval::AdmissionToDischarge);
        self::assertSame([5, 3, 0, 1], [$discharge->valid, $discharge->missing, $discharge->negative, $discharge->implausible], '0 and exactly 1440 minutes count, 1560 does not.');
        self::assertSame([120.0, 180.0, 240.0], [$discharge->q1, $discharge->median, $discharge->q3]);
        self::assertSame(396.0, $discharge->mean);
    }

    /**
     * Days: B2 on 10 October (unknown), V1–V7 on 11 October (EMS V1–V4, self V5, V6, unknown V7), B3 on
     * 12 October (EMS). Month: all nine in October. Without an axis from the statistics page, the
     * series runs from the first to the last bucket with visits, empty ones as 0.
     */
    public function testVisitsPerDayAndMonthByArrivalRoute(): void
    {
        self::assertSame([
            '2026-10-10' => ['unknown' => 1],
            '2026-10-11' => ['ems' => 4, 'self' => 2, 'unknown' => 1],
            '2026-10-12' => ['ems' => 1],
        ], $this->query()->visitsByBucket($this->hospitalId(), $this->period(), TimeGrain::Day));
        self::assertSame([
            '2026-10-01' => ['ems' => 5, 'self' => 2, 'unknown' => 2],
        ], $this->query()->visitsByBucket($this->hospitalId(), $this->period(), TimeGrain::Month));

        $days = $this->overview($this->period(), TimeGrain::Day)->timeSeries;
        self::assertSame(
            ['2026-10-10 1', '2026-10-11 7', '2026-10-12 1'],
            array_map(static fn (TimeBucket $bucket): string => $bucket->start->format('Y-m-d').' '.$bucket->total->count, $days),
            'Single visits on the 10th and 12th are shown.',
        );

        $allTime = $this->overview(EncounterPeriod::allTime(), TimeGrain::Day)->timeSeries;
        self::assertSame(['2026-10-09', '2026-10-10', '2026-10-11', '2026-10-12', '2026-10-13'], array_map(static fn (TimeBucket $bucket): string => $bucket->start->format('Y-m-d'), $allTime));

        $axis = $this->overview($this->period(), TimeGrain::Month, static fn (array $visits): array => ['2026-09', ...array_keys($visits), '2026-11'])->timeSeries;
        self::assertSame(['2026-09-01 0', '2026-10-01 9', '2026-11-01 0'], array_map(static fn (TimeBucket $bucket): string => $bucket->start->format('Y-m-d').' '.$bucket->total->count, $axis), 'The statistics axis decides the buckets; it receives the visits per key.');
    }

    /**
     * Admission → first assessment per category: red 5 (V1), orange 10 and 15 (V2, V3), yellow 20 (V4),
     * green 25 (V5), blue 30 (V7). Orange: P10 = 10 + 0.1 × 5 = 10.5, Q1 11.25, median 12.5, Q3 13.75,
     * P90 14.5. Every category has a box, a single duration as a flat box.
     */
    public function testProcessTimesPerMtsCategory(): void
    {
        $rows = [];
        foreach ($this->query()->processTimeByCategory($this->hospitalId(), $this->period(), ProcessInterval::AdmissionToAssessment) as $row) {
            $rows[$row->category] = [$row->valid, $row->p10, $row->q1, $row->median, $row->q3, $row->p90];
        }

        self::assertSame([
            'blue' => [1, 30.0, 30.0, 30.0, 30.0, 30.0],
            'green' => [1, 25.0, 25.0, 25.0, 25.0, 25.0],
            'orange' => [2, 10.5, 11.25, 12.5, 13.75, 14.5],
            'red' => [1, 5.0, 5.0, 5.0, 5.0, 5.0],
            'yellow' => [1, 20.0, 20.0, 20.0, 20.0, 20.0],
        ], $rows);

        $boxes = $this->overview($this->period())->processBoxes['admission_to_assessment'];
        self::assertSame(['red', 'orange', 'yellow', 'green', 'blue'], array_map(static fn (\Cois\Plugin\EdVisit\Application\Overview\ProcessTimeBox $box): string => $box->category, $boxes));
        self::assertSame([10.5, 11.25, 12.5, 13.75, 14.5], $boxes[1]->values, 'Orange from two durations.');
        self::assertSame([5.0, 5.0, 5.0, 5.0, 5.0], $boxes[0]->values, 'Red from one duration.');
    }

    /**
     * Route × link: EMS 3 automatic (V1, V4, B3), 1 confirmed (V2), 1 not linked (V3); self 2 and unknown 2 not
     * linked; 9 visits. Categories: red 1, orange 2, yellow 2, green 2, blue 1, not documented 1.
     */
    public function testOverviewShowsSmallCountsExactlyAndStatesDenominators(): void
    {
        $overview = $this->overview($this->period());

        self::assertSame([
            'ems' => [3, 1, 4, 1, 5],
            'self' => [0, 0, 0, 2, 2],
            'unknown' => [0, 0, 0, 2, 2],
            'total' => [3, 1, 4, 5, 9],
        ], $this->routeLinkTable($overview), 'Automatic, confirmed, linked, not linked, total.');
        self::assertEqualsWithDelta(5 * 100 / 9, $overview->routeLink[3]->notLinked->share, 0.0001, 'Not linked: 5 of 9 visits.');
        self::assertSame(80.0, $overview->routeLink[0]->linked->share, 'EMS linked: 4 of 5 visits.');
        self::assertNull($overview->routeLink[1]->automatic->share, 'A count of 0 has no share.');

        self::assertSame(['red' => 1, 'orange' => 2, 'yellow' => 2, 'green' => 2, 'blue' => 1, '' => 1], $this->shown($overview->categories));
        self::assertSame(['thoraxschmerz' => 3, 'kopfschmerz' => 2, 'wunden' => 1, 'other' => 0, '' => 3], $this->shown($overview->diagrams));
        self::assertSame(3, $overview->diagramsShown);
        self::assertSame(4, $overview->careLevelDenominator);

        $rows = array_map(static fn (ProcessTimeRow $row): array => [$row->median, $row->valid, $row->missing], $overview->processTimes);
        self::assertSame([
            [17.5, 6, 3],
            [45.0, 5, 3],
            [180.0, 5, 3],
        ], $rows);
    }

    public function testMedianNeedsOneValidDuration(): void
    {
        $overview = $this->overview(EncounterPeriod::fromBounds(new \DateTimeImmutable('2026-10-11'), new \DateTimeImmutable('2026-10-12')));

        self::assertSame(7, $overview->coverage->visits, 'Only V1–V7.');
        $physician = $overview->processTimes[1];
        self::assertSame(ProcessInterval::AdmissionToPhysician, $physician->interval);
        self::assertSame(45.0, $physician->median);

        $first = $this->overview(EncounterPeriod::fromBounds(new \DateTimeImmutable('2026-10-10'), new \DateTimeImmutable('2026-10-11')));
        self::assertSame(1, $first->coverage->visits, 'Only B2 at 00:00.');
        self::assertSame([0, null], [$first->processTimes[0]->valid, $first->processTimes[0]->median], 'B2 has no ED admission.');
        self::assertSame(11, $first->allTimeCoverage->visits);
    }

    public function testOtherHospitalHasItsOwnFiguresOnly(): void
    {
        $other = $this->query()->hospitalsWithVisits();
        self::assertCount(2, $other);

        foreach (array_keys($other) as $hospitalId) {
            if ($hospitalId === $this->hospitalId()) {
                continue;
            }

            self::assertSame(['ems' => ['auto_accepted' => 6]], $this->query()->visitsByRouteAndLink($hospitalId, $this->period()));
            self::assertSame(['red' => 6], $this->query()->visitsByCategory($hospitalId, $this->period()));
        }
    }

    /**
     * @return array<string, list<int>>
     */
    private function routeLinkTable(EncounterOverview $overview): array
    {
        $table = [];
        foreach ($overview->routeLink as $row) {
            self::assertInstanceOf(RouteLinkRow::class, $row);
            $table[$row->route] = [
                $row->automatic->count,
                $row->confirmed->count,
                $row->linked->count,
                $row->notLinked->count,
                $row->total->count,
            ];
        }

        return $table;
    }

    /**
     * @param list<OverviewCount> $rows
     *
     * @return array<string, int>
     */
    private function shown(array $rows): array
    {
        $shown = [];
        foreach ($rows as $row) {
            $shown[$row->key] = $row->count;
        }

        return $shown;
    }

    /**
     * @param \Closure(array<string, int>): list<string>|null $axis
     */
    private function overview(EncounterPeriod $period, TimeGrain $grain = TimeGrain::Month, ?\Closure $axis = null): EncounterOverview
    {
        $factory = self::getContainer()->get(EncounterOverviewFactory::class);
        self::assertInstanceOf(EncounterOverviewFactory::class, $factory);

        return $factory->create($this->hospitalId(), $period, $grain, $axis);
    }

    private function query(): EncounterOverviewQuery
    {
        $query = self::getContainer()->get(EncounterOverviewQuery::class);
        self::assertInstanceOf(EncounterOverviewQuery::class, $query);

        return $query;
    }

    private function period(): EncounterPeriod
    {
        return EncounterPeriod::fromBounds(new \DateTimeImmutable('2026-10-10'), new \DateTimeImmutable('2026-10-13'));
    }

    private function hospitalId(): int
    {
        return (int) $this->hospital->getId();
    }
}
