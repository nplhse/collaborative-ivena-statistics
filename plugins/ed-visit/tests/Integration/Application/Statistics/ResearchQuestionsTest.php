<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Tests\Integration\Application\Statistics;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Enum\AllocationUrgency;
use App\Encounter\Domain\Enum\EncounterGrantAction;
use App\Encounter\Domain\Enum\Gender;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Enum\ImportType;
use App\Tests\Support\Encounter\EncounterDataFixtures;
use App\Tests\Support\Encounter\EncounterTestFixtures;
use App\Tests\Support\Statistics\PluginAnalysisSupport;
use Cois\Plugin\EdVisit\Domain\Entity\EdVisit;
use Cois\Plugin\EdVisit\Domain\Entity\EncounterDisposition;
use Cois\Plugin\EdVisit\Domain\Entity\EncounterTimes;
use Cois\Plugin\EdVisit\Domain\Entity\Triage;
use Cois\Plugin\EdVisit\Domain\Enum\Disposition;
use Cois\Plugin\EdVisit\Domain\Enum\MtsCategory;
use Cois\Plugin\EdVisit\Tests\Support\MatchingDataFixtures;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * The six research questions of ADR 059, section 12 (#2845), over ten allocations of one hospital. "Physician" is the
 * time from admission to physician contact in minutes, "stay" the length of the inpatient stay in days (test plugin).
 *
 * | No. | Urgency | Age | MTS    | Disposition | Physician | Stay |
 * |-----|---------|-----|--------|-------------|-----------|------|
 * | 1   | 1       | 82  | red    | admitted    | 5         | 10   |
 * | 2   | 1       | 75  | orange | admitted    | 8         | 5    |
 * | 3   | 1       | 75  | orange | home        | 25        |      |
 * | 4   | 2       | 82  | orange | admitted    | 40        | 2    |
 * | 5   | 2       | 75  | yellow | admitted    | 25        | 5    |
 * | 6   | 2       | 45  | yellow | home        | 90        |      |
 * | 7   | 2       | 16  | yellow |             |           |      |
 * | 8   | 3       | 45  | green  | home        | 130       |      |
 * | 9   | 3       | 75  | encounter without an ED visit    ||| 2    |
 * | 10  | 3       | 16  | no encounter                     ||||
 */
#[ResetDatabase]
final class ResearchQuestionsTest extends KernelTestCase
{
    use EncounterDataFixtures;
    use EncounterTestFixtures;
    use MatchingDataFixtures;
    use PluginAnalysisSupport;

    private Hospital $hospital;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->hospital = $this->encounterHospital();
    }

    public function testMtsCategoryByUrgency(): void
    {
        $this->seedAllocations();

        self::assertEquals([
            'red' => ['1' => 1],
            'orange' => ['1' => 2, '2' => 1],
            'yellow' => ['2' => 3],
            'green' => ['3' => 1],
        ], $this->countAllocationsByTwo($this->hospital, 'ed_visit.mts_category', 'urgency'));
        self::assertSame(['total' => 10, 'included' => 8], $this->dataBasisOf($this->hospital, 'ed_visit.mts_category', 'urgency'));
    }

    public function testAdmissionByAgeGroup(): void
    {
        $this->seedAllocations();

        self::assertEquals([
            '40_49' => ['home' => 2],
            '70_79' => ['admitted' => 2, 'home' => 1],
            '80_89' => ['admitted' => 2],
        ], $this->countAllocationsByTwo($this->hospital, 'age_group', 'ed_visit.disposition'));
        self::assertSame(['total' => 10, 'included' => 7], $this->dataBasisOf($this->hospital, 'age_group', 'ed_visit.disposition'));
    }

    public function testTimeToPhysicianByMtsCategory(): void
    {
        $this->seedAllocations();

        self::assertEquals([
            'up_to_10' => ['red' => 1, 'orange' => 1],
            '11_to_30' => ['orange' => 1, 'yellow' => 1],
            '31_to_60' => ['orange' => 1],
            '61_to_120' => ['yellow' => 1],
            '121_to_240' => ['green' => 1],
        ], $this->countAllocationsByTwo($this->hospital, 'ed_visit.time_to_physician_class', 'ed_visit.mts_category'));
        self::assertSame(['total' => 10, 'included' => 7], $this->dataBasisOf($this->hospital, 'ed_visit.time_to_physician_class', 'ed_visit.mts_category'));
    }

    public function testUrgencyOfAdmittedPatientsThroughAFilter(): void
    {
        $this->seedAllocations();

        self::assertEquals(['1' => 2, '2' => 2], $this->countAllocationsBy($this->hospital, 'urgency', ['ed_visit.disposition' => 'admitted']));
    }

    /**
     * 8 of 10 allocations are linked (80 %). The table of both plugins holds the four cases of ADR 059, section 5.
     */
    public function testLinkageCoverageCountsAllocationsThatAreNotLinked(): void
    {
        $this->seedAllocations();

        self::assertEquals(['linked' => 8, 'not_linked' => 2], $this->countAllocationsBy($this->hospital, 'ed_visit.linkage'));
        self::assertEquals([
            'linked' => ['linked' => 4, 'not_linked' => 4],
            'not_linked' => ['linked' => 1, 'not_linked' => 1],
        ], $this->countAllocationsByTwo($this->hospital, 'ed_visit.linkage', 'inpatient_stay.linkage'));
        self::assertSame(['total' => 10, 'included' => 10], $this->dataBasisOf($this->hospital, 'ed_visit.linkage', 'inpatient_stay.linkage'));
    }

    public function testMtsCategoryByLengthOfStayAcrossTwoPlugins(): void
    {
        $this->seedAllocations();

        self::assertEquals([
            'red' => ['from_7_days' => 1],
            'orange' => ['3_to_7_days' => 1, 'under_3_days' => 1],
            'yellow' => ['3_to_7_days' => 1],
        ], $this->countAllocationsByTwo($this->hospital, 'ed_visit.mts_category', 'inpatient_stay.length_of_stay_class'));
        self::assertSame(['total' => 10, 'included' => 4], $this->dataBasisOf($this->hospital, 'ed_visit.mts_category', 'inpatient_stay.length_of_stay_class'));
    }

    public function testAnAnalysisAcrossTwoPluginsNeedsTheGrantOfBoth(): void
    {
        $viewer = $this->user();
        $hospital = $this->hospital($viewer);
        $allowed = fn (): bool => $this->maySeeSavedAnalysis($viewer, $hospital, 'ed_visit.mts_category', 'inpatient_stay.length_of_stay_class');

        self::assertFalse($allowed());
        $this->encounterGrant($hospital, $viewer, [EncounterGrantAction::ViewCases], 'ed_visit');
        self::assertFalse($allowed());
        $this->encounterGrant($hospital, $viewer, [EncounterGrantAction::ViewCases], 'inpatient_stay');
        self::assertTrue($allowed());
    }

    private function seedAllocations(): void
    {
        $visits = $this->encounterImport($this->hospital, 'visits');
        $stays = $this->encounterImport($this->hospital, 'stays');
        $allocations = $this->encounterImport($this->hospital, 'allocations', ImportType::ALLOCATION);

        foreach ([
            [1, 82, MtsCategory::Red, Disposition::Admitted, 5, 10],
            [1, 75, MtsCategory::Orange, Disposition::Admitted, 8, 5],
            [1, 75, MtsCategory::Orange, Disposition::Home, 25, null],
            [2, 82, MtsCategory::Orange, Disposition::Admitted, 40, 2],
            [2, 75, MtsCategory::Yellow, Disposition::Admitted, 25, 5],
            [2, 45, MtsCategory::Yellow, Disposition::Home, 90, null],
            [2, 16, MtsCategory::Yellow, null, null, null],
            [3, 45, MtsCategory::Green, Disposition::Home, 130, null],
        ] as $index => [$urgency, $age, $category, $disposition, $physician, $days]) {
            $encounterId = $this->visit($visits, $index, $age, $category, $disposition, $physician);
            $this->linkVisit($this->allocation($allocations, $urgency, $age), $encounterId);
            if (null !== $days) {
                $this->stay($stays, $encounterId, $days);
            }
        }

        $withoutVisit = $this->insertTestVisit($this->hospital, $visits, 'stay only', 'stay only');
        $this->stay($stays, $withoutVisit, 2);
        $this->assignAllocation($this->allocation($allocations, 3, 75), $withoutVisit);
        $this->allocation($allocations, 3, 16);

        $this->projectAllocations($allocations);
    }

    private function allocation(Import $import, int $urgency, int $age): int
    {
        $allocation = $this->allocationAt($this->hospital, $import, '10:00', age: $age);
        $allocation->setUrgency(AllocationUrgency::from($urgency));
        $this->encounterEntityManager()->flush();

        return (int) $allocation->getId();
    }

    private function visit(Import $import, int $index, int $age, MtsCategory $category, ?Disposition $disposition, ?int $physician): int
    {
        $admission = new \DateTimeImmutable('2026-10-12 10:00');
        $id = $this->encounterRepository()->insertIfNewReturningId(new EdVisit(
            hospital: $this->hospital,
            import: $import,
            keyGeneration: 1,
            visitFingerprint: hash('sha256', 'question|'.$index),
            caseKey: hash('sha256', 'question-case|'.$index),
            age: $age,
            gender: Gender::Female,
            times: new EncounterTimes(
                edAdmissionAt: $admission,
                firstAssessmentContactAt: $admission,
                firstPhysicianAt: null === $physician ? null : $admission->modify(\sprintf('+%d minutes', $physician)),
            ),
            triage: new Triage($category),
            disposition: new EncounterDisposition($disposition),
        ));
        self::assertNotNull($id);

        return $id;
    }

    private function stay(Import $import, int $encounterId, int $days): void
    {
        $admission = new \DateTimeImmutable('2026-10-12 12:00');
        $this->encounterEntityManager()->getConnection()->executeStatement(
            'INSERT INTO test_inpatient_stay (hospital_id, key_generation, import_id, encounter_id, stay_fingerprint, case_key, admitted_at, discharged_at)
             VALUES (?, 1, ?, ?, ?, ?, ?, ?)',
            [
                $this->hospital->getId(),
                $import->getId(),
                $encounterId,
                hash('sha256', 'stay|'.$encounterId),
                hash('sha256', 'stay-case|'.$encounterId),
                $admission->format('Y-m-d H:i'),
                $admission->modify(\sprintf('+%d days', $days))->format('Y-m-d H:i'),
            ],
        );
    }
}
