<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Integration\Infrastructure\Assignment;

use App\Allocation\Domain\Entity\Allocation;
use App\Allocation\Domain\Entity\Hospital;
use App\Encounter\Contract\Assignment\AssignmentCandidate;
use App\Encounter\Contract\Assignment\AssignmentRequest;
use App\Encounter\Contract\Assignment\AssignmentResult;
use App\Encounter\Contract\Assignment\CandidateReason;
use App\Encounter\Contract\Assignment\EncounterAssignmentsInterface;
use App\Encounter\Contract\Import\SchemaWriteContext;
use App\Encounter\Domain\Entity\Encounter;
use App\Encounter\Domain\Enum\AnchorSource;
use App\Encounter\Domain\Enum\Sex;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Enum\ImportType;
use App\Tests\Support\Encounter\EffectiveAssignments;
use App\Tests\Support\Encounter\EncounterDataFixtures;
use App\Tests\Support\Encounter\EncounterFileBuilder;
use App\Tests\Support\Encounter\MatchingDataFixtures;
use Cois\Plugin\EdVisit\Domain\Entity\EdVisit;
use Cois\Plugin\EdVisit\Domain\Entity\EncounterMatch;
use Cois\Plugin\EdVisit\Domain\Entity\EncounterTimes;
use Cois\Plugin\EdVisit\Domain\Enum\MatchStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

use function Zenstruck\Foundry\Persistence\flush_after;

/**
 * Which encounters EncounterAssignments::find() takes as candidates (ADR 037), and the pending records it keeps.
 * Hand-made encounters of hospital H, key generation 1:
 *
 * - A (case 1), linked to allocation X;
 * - B and C (both case 2: one administrative case, two ED visits);
 * - D (case 3), linked to allocation Y only by a proposal, which is not effective;
 * - E of another hospital (case 4), linked to that hospital's allocation Z; F of H in generation 2 (case 5),
 *   linked to allocation W.
 *
 * The rule applied to the candidates (agreeing, contradictory, ambiguous; candidate order and reasons) is
 * covered by AssignmentClassifierTest.
 */
#[ResetDatabase]
final class EncounterAssignmentsTest extends KernelTestCase
{
    use EncounterDataFixtures;
    use Factories;
    use MatchingDataFixtures;

    private Hospital $hospital;

    /** @var array<string, int> encounter id by label */
    private array $encounters = [];

    /** @var array<string, int> allocation id by label */
    private array $allocations = [];

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        [$this->hospital, $other, $import, $otherImport, $allocationImport, $otherAllocationImport] = flush_after(function (): array {
            $hospital = $this->encounterHospital();
            $other = $this->encounterHospital();

            return [
                $hospital,
                $other,
                $this->encounterImport($hospital, 'ed visits'),
                $this->encounterImport($other, 'other ed visits'),
                $this->encounterImport($hospital, 'allocations', ImportType::ALLOCATION),
                $this->encounterImport($other, 'other allocations', ImportType::ALLOCATION),
            ];
        });
        // A second batch: the allocation factories pick among users that are already stored.
        $allocations = flush_after(fn (): array => [
            'X' => $this->allocationAt($this->hospital, $allocationImport, '08:30'),
            'Y' => $this->allocationAt($this->hospital, $allocationImport, '08:30'),
            'Z' => $this->allocationAt($other, $otherAllocationImport, '08:30'),
            'W' => $this->allocationAt($this->hospital, $allocationImport, '08:30'),
        ]);
        $this->allocations = array_map(static fn (Allocation $allocation): int => (int) $allocation->getId(), $allocations);

        $this->encounters = [
            'A' => $this->encounter($this->hospital, $import, 'A', '1'),
            'B' => $this->encounter($this->hospital, $import, 'B', '2'),
            'C' => $this->encounter($this->hospital, $import, 'C', '2'),
            'D' => $this->encounter($this->hospital, $import, 'D', '3'),
            'E' => $this->encounter($other, $otherImport, 'E', '4'),
            'F' => $this->encounter($this->hospital, $import, 'F', '5', keyGeneration: 2),
        ];

        $this->link('X', 'A', MatchStatus::AutoAccepted);
        $this->link('Y', 'D', MatchStatus::Proposed);
        $this->link('Z', 'E', MatchStatus::AutoAccepted);
        $this->link('W', 'F', MatchStatus::AutoAccepted);
        $this->encounterEntityManager()->flush();
        EffectiveAssignments::syncFromMatches($this->encounterEntityManager()->getConnection());
    }

    public function testACasePseudonymFindsItsEncounter(): void
    {
        $result = $this->find(caseKey: '1');

        self::assertEquals(AssignmentResult::assigned(new AssignmentCandidate($this->encounters['A'], CandidateReason::CaseKey)), $result);
    }

    public function testEveryEncounterWithThePseudonymIsACandidateInIdOrder(): void
    {
        $result = $this->find(caseKey: '2');

        self::assertEquals(AssignmentResult::ambiguous([
            new AssignmentCandidate($this->encounters['B'], CandidateReason::CaseKey),
            new AssignmentCandidate($this->encounters['C'], CandidateReason::CaseKey),
        ]), $result);
    }

    public function testTheEncounterTheAllocationIsEffectivelyAssignedToIsFound(): void
    {
        $result = $this->find(allocation: 'X');

        self::assertEquals(AssignmentResult::assigned(new AssignmentCandidate($this->encounters['A'], CandidateReason::Allocation)), $result);
    }

    #[DataProvider('requestsWithoutCandidate')]
    public function testEncountersOutsideTheRequestOrWithoutEffectiveLinkAreNoCandidates(?string $allocation, ?string $caseKey): void
    {
        $result = $this->find($allocation, $caseKey);

        self::assertEquals(AssignmentResult::noCandidate(), $result);
    }

    /**
     * @return iterable<string, array{?string, ?string}>
     */
    public static function requestsWithoutCandidate(): iterable
    {
        yield 'unknown case pseudonym' => [null, 'unknown'];
        yield 'a proposal is no link' => ['Y', null];
        yield 'allocation of another hospital' => ['Z', null];
        yield 'allocation linked to an encounter of another key generation' => ['W', null];
        yield 'pseudonym of an encounter of another key generation' => [null, '5'];
    }

    public function testALinkOutsideTheKeyGenerationLeavesThePseudonymToDecide(): void
    {
        $result = $this->find(allocation: 'W', caseKey: '1');

        self::assertEquals(AssignmentResult::assigned(new AssignmentCandidate($this->encounters['A'], CandidateReason::CaseKey)), $result);
    }

    public function testAPseudonymIsFoundWithinTheRequestedKeyGeneration(): void
    {
        $result = $this->find(caseKey: '5', keyGeneration: 2);

        self::assertEquals(AssignmentResult::assigned(new AssignmentCandidate($this->encounters['F'], CandidateReason::CaseKey)), $result);
    }

    public function testAPendingRecordKeepsRequestAndCandidates(): void
    {
        $import = $this->encounterImport($this->hospital, 'stays');
        $request = new AssignmentRequest((int) $this->hospital->getId(), 1, caseKey: EncounterFileBuilder::caseKey('2'), at: new \DateTimeImmutable('2026-10-12 11:00'));
        $result = AssignmentResult::ambiguous([
            new AssignmentCandidate($this->encounters['B'], CandidateReason::CaseKey),
            new AssignmentCandidate($this->encounters['C'], CandidateReason::CaseKey),
        ]);

        $this->assignments()->recordPending($this->context($import), 'probe', 'r1', $request, $result);

        // jsonb keeps no key order, so the candidates are compared decoded.
        self::assertEquals([[
            'exchange_schema' => 'probe',
            'record_id' => 'r1',
            'kind' => 'ambiguous',
            'key_generation' => 1,
            'allocation_id' => null,
            'case_key' => EncounterFileBuilder::caseKey('2'),
            'requested_at' => '2026-10-12 11:00:00',
            'candidates' => [['encounter_id' => $this->encounters['B'], 'reason' => 'case_key'], ['encounter_id' => $this->encounters['C'], 'reason' => 'case_key']],
        ]], $this->pendingRows($import));
    }

    public function testAnAssignedResultIsNotKeptAsPending(): void
    {
        $import = $this->encounterImport($this->hospital, 'stays');
        $request = new AssignmentRequest((int) $this->hospital->getId(), 1, caseKey: EncounterFileBuilder::caseKey('1'));

        $this->assignments()->recordPending($this->context($import), 'probe', 'r2', $request, AssignmentResult::assigned(new AssignmentCandidate($this->encounters['A'], CandidateReason::CaseKey)));

        self::assertSame([], $this->pendingRows($import));
    }

    private function find(?string $allocation = null, ?string $caseKey = null, int $keyGeneration = 1): AssignmentResult
    {
        return $this->assignments()->find(new AssignmentRequest(
            (int) $this->hospital->getId(),
            $keyGeneration,
            null === $allocation ? null : $this->allocations[$allocation],
            null === $caseKey ? null : EncounterFileBuilder::caseKey($caseKey),
        ));
    }

    private function context(Import $import): SchemaWriteContext
    {
        return new SchemaWriteContext((int) $this->hospital->getId(), (int) $import->getId(), 1);
    }

    /**
     * Pending rows of the import after a flush, with decoded candidates.
     *
     * @return list<array<string, mixed>>
     */
    private function pendingRows(Import $import): array
    {
        $this->encounterEntityManager()->flush();
        $rows = $this->encounterEntityManager()->getConnection()->fetchAllAssociative('SELECT exchange_schema, record_id, kind, key_generation, allocation_id, case_key, requested_at, candidates FROM encounter_pending_assignment WHERE import_id = ?', [$import->getId()]);

        return array_map(static fn (array $row): array => ['candidates' => json_decode((string) $row['candidates'], true)] + $row, $rows);
    }

    private function encounter(Hospital $hospital, Import $import, string $label, string $case, int $keyGeneration = 1): int
    {
        $id = $this->encounterRepository()->insertIfNewReturningId(new EdVisit(
            hospital: $hospital,
            import: $import,
            keyGeneration: $keyGeneration,
            visitFingerprint: hash('sha256', 'visit|'.$label),
            caseKey: EncounterFileBuilder::caseKey($case),
            age: 54,
            sex: Sex::Female,
            times: new EncounterTimes(firstAssessmentContactAt: new \DateTimeImmutable('2026-10-12 08:15')),
        ));
        self::assertIsInt($id);

        return $id;
    }

    /**
     * Persists the match; setUp() flushes all matches at once.
     */
    private function link(string $allocation, string $encounter, MatchStatus $status): void
    {
        $em = $this->encounterEntityManager();
        $encounterEntity = $em->find(Encounter::class, $this->encounters[$encounter]);
        $allocationEntity = $em->find(Allocation::class, $this->allocations[$allocation]);
        self::assertInstanceOf(Encounter::class, $encounterEntity);
        self::assertInstanceOf(Allocation::class, $allocationEntity);

        $em->persist(new EncounterMatch($allocationEntity, $encounterEntity, $status, AnchorSource::Assessment, 7, new \DateTimeImmutable('2026-10-12 09:00'), 0.9697, 9, ['time' => 4], 1, '1.0.0'));
    }

    private function assignments(): EncounterAssignmentsInterface
    {
        $service = self::getContainer()->get(EncounterAssignmentsInterface::class);
        self::assertInstanceOf(EncounterAssignmentsInterface::class, $service);

        return $service;
    }
}
