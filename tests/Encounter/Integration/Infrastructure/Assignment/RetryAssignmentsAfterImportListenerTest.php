<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Integration\Infrastructure\Assignment;

use App\Allocation\Domain\Entity\Hospital;
use App\Encounter\Application\Assignment\AssignmentDecisionOutcome;
use App\Encounter\Application\Assignment\AssignmentState;
use App\Encounter\Application\Contract\AssignmentDeciderInterface;
use App\Encounter\Contract\Assignment\AssignmentKind;
use App\Encounter\Domain\Enum\EncounterGrantAction;
use App\Tests\Fixtures\Plugin\InpatientStay\InpatientStayDimension;
use App\Tests\Support\Encounter\EncounterImportRunner;
use App\Tests\Support\Encounter\EncounterTestFixtures;
use App\Tests\Support\Encounter\Poc\InpatientStayPoc;
use App\Tests\Support\Encounter\TestVisitFileBuilder;
use App\User\Domain\Entity\User;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * A later import that creates encounters retries the waiting records of its hospital (#1307): RetryAssignmentsAfterImportListener
 * dispatches the retry after the run. Data of the #1274 proof (InpatientStayPoc, schema `test_visit`): visits A, B and C, where B and C
 * share one case; stay row 3 has the case of B and C (conflict), row 4 a case without visit. The transitions
 * themselves are covered by AssignmentRetrierTest.
 */
#[ResetDatabase]
final class RetryAssignmentsAfterImportListenerTest extends KernelTestCase
{
    use EncounterImportRunner;
    use EncounterTestFixtures;
    use Factories;

    private Hospital $hospital;

    private User $reviewer;

    /** @var array<string, int> */
    private array $visits;

    private int $stayImportId;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->hospital = $this->hospital($this->user());
        $this->reviewer = $this->user();
        $this->encounterGrant($this->hospital, $this->reviewer, [EncounterGrantAction::Upload, EncounterGrantAction::Review]);
        $visitImportId = $this->uploadEncounterFile($this->hospital, $this->reviewer, InpatientStayPoc::visits(), 'visits');
        $this->visits = $this->visitIdsOfImport($visitImportId, 'B', 'C');
        $this->stayImportId = $this->uploadEncounterFile($this->hospital, $this->reviewer, InpatientStayPoc::stays(), 'stays', schema: InpatientStayDimension::SCHEMA);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->removeEncounterFiles();

        parent::tearDown();
    }

    public function testAVisitImportReopensADeferredConflictWithANewCandidate(): void
    {
        $this->deferRow3();

        $this->uploadEncounterFile($this->hospital, $this->reviewer, TestVisitFileBuilder::create()->visit('F', '2026-10-12T20:10', 'BC')->build(), 'more visits');

        /** @var array{status: string, candidates: string} $row */
        $row = $this->connection()->fetchAssociative("SELECT status, candidates FROM encounter_pending_assignment WHERE import_id = ? AND kind = 'ambiguous'", [$this->stayImportId]);
        self::assertSame('open', $row['status'], 'Visit F reopens the deferred conflict.');
        self::assertCount(3, json_decode($row['candidates'], true, flags: \JSON_THROW_ON_ERROR), 'B, C and F.');
    }

    public function testAVisitImportAttachesARecordWhoseOnlyCandidateArrivesLate(): void
    {
        $importId = $this->uploadEncounterFile($this->hospital, $this->reviewer, TestVisitFileBuilder::create()->visit('D', '2026-10-13T07:40', 'none')->build(), 'more visits');

        self::assertSame(
            $this->visitIdsOfImport($importId, 'D')['D'],
            (int) $this->connection()->fetchOne('SELECT encounter_id FROM test_inpatient_stay WHERE import_id = ? AND discharge_diagnosis = ?', [$this->stayImportId, 'S72.0']),
            'The stay of row 4 is attached to D without a new upload.',
        );
    }

    private function deferRow3(): void
    {
        $pendingId = (int) $this->connection()->fetchOne("SELECT id FROM encounter_pending_assignment WHERE import_id = ? AND kind = 'ambiguous'", [$this->stayImportId]);
        $decider = self::getContainer()->get(AssignmentDeciderInterface::class);
        self::assertInstanceOf(AssignmentDeciderInterface::class, $decider);
        $seen = new AssignmentState(AssignmentKind::Ambiguous, [$this->visits['B'], $this->visits['C']]);

        self::assertSame(AssignmentDecisionOutcome::Decided, $decider->defer((int) $this->hospital->getId(), $pendingId, $seen, $this->reviewer));
    }
}
