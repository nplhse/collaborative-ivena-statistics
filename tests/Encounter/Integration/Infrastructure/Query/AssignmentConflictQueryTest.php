<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Integration\Infrastructure\Query;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Encounter\Application\Assignment\AssignmentCandidateDetail;
use App\Encounter\Application\Assignment\AssignmentConflict;
use App\Encounter\Application\Assignment\AssignmentConflictCandidate;
use App\Encounter\Application\Assignment\AssignmentConflictDetail;
use App\Encounter\Application\Assignment\DeferredAssignment;
use App\Encounter\Application\Contract\AssignmentConflictReaderInterface;
use App\Encounter\Contract\Assignment\AssignmentKind;
use App\Encounter\Contract\Assignment\CandidateReason;
use App\Import\Domain\Entity\Import;
use App\Tests\Support\Encounter\EncounterDataFixtures;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

use function Zenstruck\Foundry\Persistence\flush_after;

/**
 * Open assignment conflicts and deferred records of a hospital (#1307), on hand-written pending rows:
 *
 * - Alpha: visits A and B of the test schema `test_visit` (anchored 2026-10-12 08:15, linked by the test bundle); open conflicts r1 (ambiguous A and B, created 10:00) and
 *   r2 (contradictory: A by allocation, a deleted encounter by case key, 11:00); r3 without candidate (12:00);
 *   deferred r4 (decided by "reviewer" at 13:00) and r5 (reviewer deleted, 14:00).
 * - Beta: one open conflict; Gamma: only a record without candidate.
 */
#[ResetDatabase]
final class AssignmentConflictQueryTest extends KernelTestCase
{
    use EncounterDataFixtures;

    private const int GONE = 2_000_000_000;

    private Hospital $alpha;

    private Hospital $beta;

    private Hospital $gamma;

    private Import $import;

    private int $a;

    private int $b;

    /** @var array<string, int> pending id by record id */
    private array $pending = [];

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        [$this->alpha, $this->beta, $this->gamma, $reviewer] = flush_after(fn (): array => [
            $this->hospitalNamed('Alpha'),
            $this->hospitalNamed('Beta'),
            $this->hospitalNamed('Gamma'),
            UserFactory::createOne(['username' => 'reviewer']),
        ]);
        [$this->import, $betaImport, $gammaImport, $visits] = flush_after(fn (): array => [
            $this->encounterImport($this->alpha, 'stays'),
            $this->encounterImport($this->beta, 'beta stays'),
            $this->encounterImport($this->gamma, 'gamma stays'),
            $this->encounterImport($this->alpha, 'visits'),
        ]);
        $this->a = $this->visit($visits, 'A');
        $this->b = $this->visit($visits, 'B');

        $this->pending = [
            'r1' => $this->pendingRow($this->alpha, $this->import, 'r1', 'open', 'ambiguous', [[$this->a, 'case_key'], [$this->b, 'case_key']], '2026-10-12 10:00:00'),
            'r2' => $this->pendingRow($this->alpha, $this->import, 'r2', 'open', 'contradictory', [[$this->a, 'allocation'], [self::GONE, 'case_key']], '2026-10-12 11:00:00'),
            'r3' => $this->pendingRow($this->alpha, $this->import, 'r3', 'open', 'no_candidate', [], '2026-10-12 12:00:00'),
            'r4' => $this->pendingRow($this->alpha, $this->import, 'r4', 'deferred', 'ambiguous', [[$this->a, 'case_key']], '2026-10-12 09:00:00', [[$this->b, 'case_key'], [$this->a, 'case_key']], $reviewer, '2026-10-12 13:00:00'),
            'r5' => $this->pendingRow($this->alpha, $this->import, 'r5', 'deferred', 'ambiguous', [[$this->a, 'case_key']], '2026-10-12 09:00:00', [[$this->a, 'case_key'], [$this->b, 'case_key']], null, '2026-10-12 14:00:00'),
            'b1' => $this->pendingRow($this->beta, $betaImport, 'b1', 'open', 'ambiguous', [[$this->a, 'case_key'], [$this->b, 'case_key']], '2026-10-12 10:00:00'),
            'g1' => $this->pendingRow($this->gamma, $gammaImport, 'g1', 'open', 'no_candidate', [], '2026-10-12 10:00:00'),
        ];
    }

    public function testHospitalsWithAnOpenConflictAreListedByName(): void
    {
        $hospitals = $this->reader()->hospitalsWithConflicts();

        self::assertSame([
            ['id' => (int) $this->alpha->getId(), 'name' => 'Alpha'],
            ['id' => (int) $this->beta->getId(), 'name' => 'Beta'],
        ], $hospitals);
    }

    public function testOnlyOpenAmbiguousAndContradictoryRecordsAreCounted(): void
    {
        $count = $this->reader()->countOf((int) $this->alpha->getId());

        self::assertSame(2, $count, 'r1 and r2; r3 has no candidate, r4 and r5 are deferred.');
    }

    public function testARecordWithoutCandidateIsNoConflict(): void
    {
        $conflicts = $this->reader()->conflictsOf((int) $this->gamma->getId(), 10);

        self::assertSame([], $conflicts);
    }

    public function testConflictsAreListedNewestFirst(): void
    {
        $conflicts = $this->reader()->conflictsOf((int) $this->alpha->getId(), 10);

        self::assertSame([$this->pending['r2'], $this->pending['r1']], array_map(static fn (AssignmentConflict $conflict): int => $conflict->id, $conflicts));
    }

    public function testTheLimitKeepsTheNewestConflicts(): void
    {
        $conflicts = $this->reader()->conflictsOf((int) $this->alpha->getId(), 1);

        self::assertSame([$this->pending['r2']], array_map(static fn (AssignmentConflict $conflict): int => $conflict->id, $conflicts));
    }

    public function testAConflictCarriesItsRecordImportAndCandidatesWithAnchorAndLink(): void
    {
        $conflicts = $this->reader()->conflictsOf((int) $this->alpha->getId(), 10);

        self::assertEquals(new AssignmentConflict(
            id: $this->pending['r1'],
            schema: 'probe',
            recordId: 'r1',
            kind: AssignmentKind::Ambiguous,
            importId: (int) $this->import->getId(),
            importName: 'stays',
            createdAt: new \DateTimeImmutable('2026-10-12 10:00:00'),
            candidates: [
                new AssignmentConflictCandidate($this->a, CandidateReason::CaseKey, $this->link($this->a), new \DateTimeImmutable('2026-10-12 08:15:00')),
                new AssignmentConflictCandidate($this->b, CandidateReason::CaseKey, $this->link($this->b), new \DateTimeImmutable('2026-10-12 08:15:00')),
            ],
        ), $conflicts[1]);
    }

    public function testACandidateWhoseEncounterIsGoneHasNeitherAnchorNorLink(): void
    {
        $conflicts = $this->reader()->conflictsOf((int) $this->alpha->getId(), 10);

        self::assertEquals([
            new AssignmentConflictCandidate($this->a, CandidateReason::Allocation, $this->link($this->a), new \DateTimeImmutable('2026-10-12 08:15:00')),
            new AssignmentConflictCandidate(self::GONE, CandidateReason::CaseKey, null, null),
        ], $conflicts[0]->candidates);
    }

    /**
     * The detail page reads one open conflict with what its import asked for and the candidates' core data (#1402).
     */
    public function testOneConflictCarriesTheRequestAndTheCandidatesCoreData(): void
    {
        $this->connection()->executeStatement(
            'UPDATE encounter_pending_assignment SET case_key = ?, requested_at = ? WHERE id = ?',
            [hash('sha256', 'case|A'), '2026-10-12 08:30:00', $this->pending['r2']],
        );

        $conflict = $this->reader()->conflict((int) $this->alpha->getId(), $this->pending['r2']);

        self::assertInstanceOf(AssignmentConflictDetail::class, $conflict);
        self::assertSame(['r2', AssignmentKind::Contradictory, 'stays'], [$conflict->recordId, $conflict->kind, $conflict->importName]);
        self::assertSame(hash('sha256', 'case|A'), $conflict->caseKey);
        self::assertEquals(new \DateTimeImmutable('2026-10-12 08:30:00'), $conflict->requestedAt);
        self::assertNull($conflict->requestedAllocation);
        self::assertEquals([
            new AssignmentCandidateDetail($this->a, CandidateReason::Allocation, $this->link($this->a), new \DateTimeImmutable('2026-10-12 08:15:00'), 54, 'F', hash('sha256', 'case|A'), null),
            new AssignmentCandidateDetail(self::GONE, CandidateReason::CaseKey, null, null, null, null, null, null),
        ], $conflict->candidates);
        self::assertFalse($conflict->candidates[1]->exists());
        self::assertSame([$this->a, self::GONE], $conflict->state()->encounterIds);
    }

    public function testOnlyAnOpenConflictOfTheHospitalIsRead(): void
    {
        $alpha = (int) $this->alpha->getId();

        self::assertNull($this->reader()->conflict($alpha, $this->pending['r3']), 'no candidate');
        self::assertNull($this->reader()->conflict($alpha, $this->pending['r4']), 'deferred');
        self::assertNull($this->reader()->conflict($alpha, $this->pending['b1']), 'of Beta');
    }

    public function testTheNextOpenConflictFollowsTheListOrderAndWrapsAround(): void
    {
        $alpha = (int) $this->alpha->getId();

        // List order: r2 (11:00), r1 (10:00).
        self::assertSame($this->pending['r1'], $this->reader()->nextOpenAfter($alpha, $this->pending['r2']));
        self::assertSame($this->pending['r2'], $this->reader()->nextOpenAfter($alpha, $this->pending['r1']), 'after the last one, the first');
        self::assertSame($this->pending['r2'], $this->reader()->nextOpenAfter($alpha, $this->pending['r4']), 'from a conflict no longer open, the first');
        self::assertNull($this->reader()->nextOpenAfter((int) $this->beta->getId(), $this->pending['b1']), 'no other open conflict');
    }

    public function testOnlyDeferredRecordsAreCountedAsDeferred(): void
    {
        $count = $this->reader()->countDeferredOf((int) $this->alpha->getId());

        self::assertSame(2, $count);
    }

    public function testThePoolCountsOpenConflictsAndDeferredRecordsPerHospital(): void
    {
        $pool = $this->reader()->poolOf([(int) $this->alpha->getId(), (int) $this->beta->getId(), (int) $this->gamma->getId()]);

        self::assertEquals([
            // r1 and r2 open (r3 has no candidate), r4 and r5 deferred; the newest open conflict is r2.
            (int) $this->alpha->getId() => ['open' => 2, 'deferred' => 2, 'newest_open' => new \DateTimeImmutable('2026-10-12 11:00:00')],
            (int) $this->beta->getId() => ['open' => 1, 'deferred' => 0, 'newest_open' => new \DateTimeImmutable('2026-10-12 10:00:00')],
        ], $pool, 'Gamma only has a record without candidate and is missing.');
    }

    public function testThePoolOnlyReadsTheGivenHospitals(): void
    {
        self::assertSame([(int) $this->beta->getId()], array_keys($this->reader()->poolOf([(int) $this->beta->getId()])));
        self::assertSame([], $this->reader()->poolOf([]));
    }

    public function testDeferredRecordsAreListedByDecisionNewestFirst(): void
    {
        $deferred = $this->reader()->deferredOf((int) $this->alpha->getId(), 10);

        self::assertSame([$this->pending['r5'], $this->pending['r4']], array_map(static fn (DeferredAssignment $record): int => $record->id, $deferred));
    }

    public function testADeferredRecordShowsWhatTheReviewerSawAndWhoDecided(): void
    {
        $deferred = $this->reader()->deferredOf((int) $this->alpha->getId(), 10);

        self::assertEquals(new DeferredAssignment(
            id: $this->pending['r4'],
            schema: 'probe',
            recordId: 'r4',
            kind: AssignmentKind::Ambiguous,
            importId: (int) $this->import->getId(),
            importName: 'stays',
            candidates: [
                new AssignmentConflictCandidate($this->b, CandidateReason::CaseKey, $this->link($this->b), new \DateTimeImmutable('2026-10-12 08:15:00')),
                new AssignmentConflictCandidate($this->a, CandidateReason::CaseKey, $this->link($this->a), new \DateTimeImmutable('2026-10-12 08:15:00')),
            ],
            decidedBy: 'reviewer',
            decidedAt: new \DateTimeImmutable('2026-10-12 13:00:00'),
        ), $deferred[1]);
    }

    public function testADeferredRecordOfADeletedReviewerHasNoReviewer(): void
    {
        $deferred = $this->reader()->deferredOf((int) $this->alpha->getId(), 1);

        self::assertNull($deferred[0]->decidedBy);
    }

    public function testOnlyTheRecordsOfTheGivenSchemasAreRead(): void
    {
        // A reviewer of one plugin sees the conflicts of its schemas only (#2900).
        $alpha = (int) $this->alpha->getId();
        $other = $this->pendingRow($this->alpha, $this->import, 'o1', 'open', 'ambiguous', [[$this->a, 'case_key'], [$this->b, 'case_key']], '2026-10-12 15:00:00', schema: 'other');
        $reader = $this->reader();

        self::assertSame([1, 0], [$reader->countOf($alpha, ['other']), $reader->countDeferredOf($alpha, ['other'])]);
        self::assertSame([$other], array_map(static fn (AssignmentConflict $conflict): int => $conflict->id, $reader->conflictsOf($alpha, 10, ['other'])));
        self::assertNull($reader->conflict($alpha, $this->pending['r1'], ['other']), 'a conflict of another schema');
        self::assertNull($reader->nextOpenAfter($alpha, $other, ['other']), 'no other open conflict of the schema');
        self::assertSame([], $reader->deferredOf($alpha, 10, ['other']));
        self::assertSame(['conflicts' => 1, 'decided' => 0], $reader->progressOf($alpha, ['other']));
        self::assertSame(1, $reader->poolOf([$alpha], ['other'])[$alpha]['open']);
        self::assertSame([0, []], [$reader->countOf($alpha, []), $reader->poolOf([$alpha], [])], 'no schema to review');
        self::assertSame(3, $reader->countOf($alpha), 'every schema');
    }

    private function hospitalNamed(string $name): Hospital
    {
        $state = StateFactory::createOne();

        return HospitalFactory::createOne([
            'name' => $name,
            'owner' => UserFactory::createOne(),
            'createdBy' => UserFactory::createOne(),
            'state' => $state,
            'dispatchArea' => DispatchAreaFactory::createOne(['state' => $state]),
        ]);
    }

    private function visit(Import $import, string $label): int
    {
        return $this->insertTestVisit($this->alpha, $import, $label, $label, '2026-10-12 08:15');
    }

    /**
     * @param list<array{int, string}>      $candidates     encounter id and reason
     * @param list<array{int, string}>|null $seenCandidates encounter id and reason
     */
    private function pendingRow(Hospital $hospital, Import $import, string $recordId, string $status, string $kind, array $candidates, string $createdAt, ?array $seenCandidates = null, ?User $decidedBy = null, ?string $decidedAt = null, string $schema = 'probe'): int
    {
        $json = static fn (array $list): string => json_encode(array_map(static fn (array $candidate): array => ['encounter_id' => $candidate[0], 'reason' => $candidate[1]], $list), \JSON_THROW_ON_ERROR);

        return (int) $this->connection()->fetchOne(
            'INSERT INTO encounter_pending_assignment (hospital_id, key_generation, import_id, exchange_schema, record_id, kind, candidates, created_at, status, seen_kind, seen_candidates, decided_by_id, decided_at)
             VALUES (?, 1, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?) RETURNING id',
            [
                $hospital->getId(), $import->getId(), $schema, $recordId, $kind, $json($candidates), $createdAt, $status,
                null === $seenCandidates ? null : $kind, null === $seenCandidates ? null : $json($seenCandidates), $decidedBy?->getId(), $decidedAt,
            ],
        );
    }

    private function link(int $encounterId): string
    {
        return '/explore/inpatient-stays?encounterId='.$encounterId;
    }

    private function reader(): AssignmentConflictReaderInterface
    {
        $reader = self::getContainer()->get(AssignmentConflictReaderInterface::class);
        self::assertInstanceOf(AssignmentConflictReaderInterface::class, $reader);

        return $reader;
    }

    private function connection(): Connection
    {
        return $this->encounterEntityManager()->getConnection();
    }
}
