<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Tests\Unit\DataFixtures\Application;

use App\DataFixtures\Generator\Infrastructure\Random\RandomStreams;
use Cois\Plugin\EdVisit\DataFixtures\Application\AllocationSnapshot;
use Cois\Plugin\EdVisit\DataFixtures\Application\EncounterShares;
use Cois\Plugin\EdVisit\DataFixtures\Application\GeneratedEncounters;
use Cois\Plugin\EdVisit\DataFixtures\Application\SyntheticEncounterGenerator;
use Cois\Plugin\EdVisit\DataFixtures\Application\SyntheticVisit;
use Cois\Plugin\EdVisit\DataFixtures\Application\SyntheticVisitKind;
use Cois\Plugin\EdVisit\Tests\Support\HandMadeAllocations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Synthetic encounters of the 100 hand-made allocations of HandMadeAllocations (#1052).
 *
 * With the default shares: 85 linked visits (15 allocations without visit), 13 EMS arrivals without
 * allocation (85 × 0.15 = 12.75), 128 self-presenters (127.5), 4 unknown routes (4.25), 230 visits so
 * far and 7 repeat visits (6.9): 237 visits. Of the linked visits 4 are time outliers (4.25) and 17 have
 * an age off by 1–5 years; of all visits 12 have no ED admission (11.85) and 5 a late assessment (4.74).
 */
final class SyntheticEncounterGeneratorTest extends TestCase
{
    private const string HOSPITAL = '0193f0a6-1111-7000-8000-000000000001';

    public function testCountsPerGroupFollowTheSharesExactly(): void
    {
        $generated = $this->generate();

        self::assertCount(237, $generated->visits);
        self::assertSame([
            'linked' => 85,
            'ems_without_allocation' => 13,
            'self_presenter' => 128,
            'unknown_route' => 4,
            'repeat_visit' => 7,
        ], $generated->countsByKind());
        self::assertCount(15, $generated->allocationsWithoutVisit);
        self::assertSame(4, $generated->count(static fn (SyntheticVisit $visit): bool => $visit->timeOutlier));
        self::assertSame(17, $generated->count(static fn (SyntheticVisit $visit): bool => 0 !== $visit->ageDifference));
        self::assertSame(12, $generated->count(static fn (SyntheticVisit $visit): bool => '' === $visit->cells['ed_admission_at']));
        self::assertSame(5, $generated->count(static fn (SyntheticVisit $visit): bool => $visit->lateAssessment));
    }

    public function testEveryAllocationHasAtMostOneTrueVisit(): void
    {
        $generated = $this->generate();

        $linked = array_values($generated->trueLinks());
        self::assertCount(85, $linked);
        self::assertSame($linked, array_values(array_unique($linked)));
        $all = [...$linked, ...$generated->allocationsWithoutVisit];
        sort($all);
        self::assertSame(range(1, 100), $all, 'Every allocation is linked or listed without visit.');
        self::assertSame(0.85, \count($linked) / 100);
    }

    public function testALinkedVisitCarriesTheAgeOfItsAllocationWithUpToFiveYearsNoise(): void
    {
        foreach ($this->linkedVisits() as [$visit, $allocation]) {
            self::assertSame($allocation->age + $visit->ageDifference, (int) $visit->cells['age']);
            self::assertLessThanOrEqual(5, abs($visit->ageDifference));
        }
    }

    public function testALinkedVisitCarriesTheGenderAndWorkAccidentOfItsAllocation(): void
    {
        foreach ($this->linkedVisits() as [$visit, $allocation]) {
            self::assertSame($allocation->gender, $visit->cells['gender']);
            self::assertSame($allocation->isWorkAccident ? '1' : '', $visit->cells['work_accident']);
        }
    }

    /**
     * With a physician the patient comes in a physician vehicle, otherwise by ambulance or patient transport.
     */
    public function testALinkedVisitArrivesAsItsAllocationSays(): void
    {
        foreach ($this->linkedVisits() as [$visit, $allocation]) {
            self::assertContains($visit->cells['arrival_mode'], $allocation->isWithPhysician ? ['physician_vehicle'] : ['ambulance', 'patient_transport']);
        }
    }

    public function testAnAdmittedPatientGoesToTheDepartmentOfTheAllocation(): void
    {
        $admitted = array_filter($this->linkedVisits(), static fn (array $pair): bool => 'admitted' === $pair[0]->cells['disposition']);

        self::assertNotSame([], $admitted);
        foreach ($admitted as [$visit, $allocation]) {
            self::assertSame($allocation->departmentName, $visit->cells['admitting_department']);
        }
    }

    public function testTheEdAdmissionIsFiveMinutesBeforeToFifteenMinutesAfterTheIvenaArrival(): void
    {
        foreach ($this->admissionOffsets(outliers: false) as $offset) {
            self::assertGreaterThanOrEqual(-5, $offset);
            self::assertLessThanOrEqual(15, $offset);
        }
    }

    public function testATimeOutlierIsAdmittedFarFromTheIvenaArrival(): void
    {
        $offsets = $this->admissionOffsets(outliers: true);

        self::assertNotSame([], $offsets);
        foreach ($offsets as $offset) {
            self::assertTrue(($offset >= -60 && $offset <= -21) || ($offset >= 46 && $offset <= 120), (string) $offset);
        }
    }

    public function testTheEdAdmissionIsMostlyAFewMinutesAfterTheIvenaArrival(): void
    {
        $offsets = [...$this->admissionOffsets(outliers: false), ...$this->admissionOffsets(outliers: true)];

        self::assertGreaterThan(0.75 * \count($offsets), \count(array_filter($offsets, static fn (int $offset): bool => $offset >= 0 && $offset <= 15)));
    }

    /**
     * @param list<string> $modes
     */
    #[DataProvider('arrivalModes')]
    public function testArrivalModesFollowTheDocumentedMapping(string $kind, array $modes, bool $all): void
    {
        $used = [];
        foreach ($this->generate()->visits as $visit) {
            if ($kind === $visit->kind->value) {
                $used[$visit->cells['arrival_mode']] = true;
            }
        }
        $used = $this->sortedKeys($used);

        self::assertSame([], array_values(array_diff($used, $modes)));
        self::assertTrue(!$all || $used === $modes, 'every mode occurs');
    }

    public function testRepeatVisitsShareTheCaseNumberOfAnEarlierVisitHoursLater(): void
    {
        $byCase = [];
        foreach ($this->generate()->visits as $visit) {
            $byCase[$visit->caseNumber][] = $visit;
        }

        $repeated = array_filter($byCase, static fn (array $visits): bool => \count($visits) > 1);
        self::assertCount(7, $repeated, 'Seven case numbers with two visits.');
        foreach ($repeated as $visits) {
            self::assertCount(2, $visits);
            self::assertSame(SyntheticVisitKind::RepeatVisit, $visits[1]->kind);
            $hours = ($visits[1]->edAdmissionAt() ?? $visits[1]->firstAssessmentContactAt())->getTimestamp() - $visits[0]->matchingAnchor()->getTimestamp();
            self::assertGreaterThanOrEqual(2 * 3600, $hours, 'Far outside the 15-minute window of suspected duplicates.');
        }
    }

    public function testEveryVisitHasAFirstAssessmentContact(): void
    {
        self::assertSame([], array_filter($this->generate()->visits, static fn (SyntheticVisit $visit): bool => '' === $visit->cells['first_assessment_contact_at']));
    }

    /**
     * Before the assessment is documented, a late visit is exported with its admission only.
     */
    public function testALateAssessmentIsExportedFirstWithoutAssessmentAndTriage(): void
    {
        foreach ($this->lateAssessments() as $visit) {
            $before = $visit->cellsAsExported(false);

            self::assertSame('', $before['first_assessment_contact_at']);
            self::assertSame('', $before['mts_category']);
            self::assertNotSame('', $before['ed_admission_at']);
        }
    }

    public function testALateAssessmentStaysWithinTheSuspectedDuplicateWindow(): void
    {
        foreach ($this->lateAssessments() as $visit) {
            $minutes = ($visit->firstAssessmentContactAt()?->getTimestamp() - $visit->edAdmissionAt()?->getTimestamp()) / 60;

            self::assertGreaterThanOrEqual(1, $minutes);
            self::assertLessThanOrEqual(15, $minutes);
        }
    }

    public function testSameSeedGivesTheSameVisitsWhateverTheOrderOfAllocations(): void
    {
        self::assertSame($this->fingerprint($this->generate()), $this->fingerprint($this->generate(array_reverse($this->allocations()))));
    }

    public function testAnotherSeedGivesOtherVisits(): void
    {
        self::assertNotSame($this->fingerprint($this->generate()), $this->fingerprint($this->generate(seed: 741)));
    }

    public function testWithoutAllocationsThereAreNoVisits(): void
    {
        self::assertSame([], $this->generate([], shares: new EncounterShares(selfPresenters: 2.0))->visits, 'Other groups are sized by the linked visits.');
    }

    public function testCustomSharesSizeTheGroups(): void
    {
        $generated = $this->generate(shares: new EncounterShares(linked: 1.0, emsWithoutAllocation: 0.0, selfPresenters: 0.0, unknownRoute: 0.0, repeatVisits: 0.0, timeOutliers: 0.0, ageNoise: 0.0, missingAdmission: 0.0, lateAssessment: 0.0));

        self::assertSame(['linked' => 100, 'ems_without_allocation' => 0, 'self_presenter' => 0, 'unknown_route' => 0, 'repeat_visit' => 0], $generated->countsByKind());
        self::assertSame(0, $generated->count(static fn (SyntheticVisit $visit): bool => 0 !== $visit->ageDifference || $visit->timeOutlier));
    }

    public function testInvalidSharesAreRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new EncounterShares(linked: 1.2);
    }

    /**
     * @return iterable<string, array{string, list<string>, bool}>
     */
    public static function arrivalModes(): iterable
    {
        yield 'linked: every EMS mode' => ['linked', ['ambulance', 'patient_transport', 'physician_vehicle'], true];
        yield 'EMS without allocation' => ['ems_without_allocation', ['ambulance', 'patient_transport', 'physician_vehicle'], false];
        yield 'self-presenters' => ['self_presenter', ['self'], true];
        yield 'repeat visits' => ['repeat_visit', ['self'], true];
        yield 'unknown route' => ['unknown_route', ['', 'other'], false];
    }

    /**
     * @return list<array{SyntheticVisit, AllocationSnapshot}>
     */
    private function linkedVisits(): array
    {
        $allocations = array_column(array_map(static fn (AllocationSnapshot $allocation): array => ['id' => $allocation->id, 'allocation' => $allocation], $this->allocations()), 'allocation', 'id');
        $linked = array_filter($this->generate()->visits, static fn (SyntheticVisit $visit): bool => null !== $visit->allocationId);

        return array_values(array_map(static fn (SyntheticVisit $visit): array => [$visit, $allocations[$visit->allocationId]], $linked));
    }

    /**
     * Minutes from the IVENA arrival to the ED admission of linked visits that have one.
     *
     * @return list<int>
     */
    private function admissionOffsets(bool $outliers): array
    {
        $offsets = [];
        foreach ($this->linkedVisits() as [$visit, $allocation]) {
            $admission = $visit->edAdmissionAt();
            if (null !== $admission && $outliers === $visit->timeOutlier) {
                $offsets[] = (int) (($admission->getTimestamp() - $allocation->arrivalAt->getTimestamp()) / 60);
            }
        }

        return $offsets;
    }

    /**
     * @return list<SyntheticVisit>
     */
    private function lateAssessments(): array
    {
        $late = array_values(array_filter($this->generate()->visits, static fn (SyntheticVisit $visit): bool => $visit->lateAssessment));
        self::assertNotSame([], $late);

        return $late;
    }

    /**
     * @return list<AllocationSnapshot>
     */
    private function allocations(): array
    {
        return HandMadeAllocations::october2026();
    }

    /**
     * @param list<AllocationSnapshot>|null $allocations
     */
    private function generate(?array $allocations = null, int $seed = 740, EncounterShares $shares = new EncounterShares()): GeneratedEncounters
    {
        return new SyntheticEncounterGenerator(new RandomStreams())->generate(
            $seed,
            self::HOSPITAL,
            new \DateTimeImmutable('2026-10-01'),
            new \DateTimeImmutable('2026-10-31'),
            $allocations ?? $this->allocations(),
            $shares,
        );
    }

    private function fingerprint(GeneratedEncounters $generated): string
    {
        return hash('sha256', serialize(array_map(static fn (SyntheticVisit $visit): array => [$visit->caseNumber, $visit->kind->value, $visit->allocationId, $visit->cells, $visit->lateAssessment], $generated->visits)));
    }

    /**
     * @param array<string, true> $set
     *
     * @return list<string>
     */
    private function sortedKeys(array $set): array
    {
        $keys = array_map(strval(...), array_keys($set));
        sort($keys);

        return $keys;
    }
}
