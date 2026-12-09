<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Functional\Controller;

use App\Allocation\Domain\Entity\Hospital;
use App\Encounter\Contract\Assignment\AssignmentRequest;
use App\Encounter\Contract\Assignment\EncounterAssignmentsInterface;
use App\Encounter\Contract\Import\SchemaWriteContext;
use App\Encounter\Domain\Enum\EncounterGrantAction;
use App\Encounter\Domain\Enum\Sex;
use App\Import\Domain\Entity\Import;
use App\Tests\Fixtures\Plugin\InpatientStay\InpatientStayDimension;
use App\Tests\Support\Encounter\EncounterDataFixtures;
use App\Tests\Support\Encounter\EncounterFileBuilder;
use App\Tests\Support\Encounter\EncounterTestFixtures;
use App\User\Domain\Entity\User;
use Cois\Plugin\EdVisit\Domain\Entity\EdVisit;
use Cois\Plugin\EdVisit\Domain\Entity\EncounterTimes;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Form;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * The decision forms on the conflict page (#1307): access, CSRF, redirect, flash and the persisted decision.
 * Visits B and C share one case; the stay of the test bundle with that case is an ambiguous conflict. Reviewer R
 * (upload, review), case viewer V, beta user N without grant; all three have access to the hospital.
 *
 * Moved/covered:
 * - a decision re-checks the conflict, for assign and defer, and stores the fresh state →
 *   AssignmentDeciderTest::testANewCandidateAfterTheFormWasLoadedPreventsTheDecision; when an import's retry
 *   already stored the new candidate (the old setup uploaded visit F) →
 *   AssignmentDeciderTest::testAFormOlderThanTheStoredConflictDecidesNothing;
 * - the stay assigned to B in the case file of the allocation linked to B →
 *   SchemaContributionsControllerTest::testCaseFileShowsTheRecordSectionOfTheLinkedEncounter (attached stay in
 *   the case file) and AssignmentDeciderTest::testAssignAttachesTheRecordAndKeepsTheDecision (the stay is B's);
 * - reprocessing a stay import removes its decisions and the conflict returns open →
 *   EncounterReprocessTest::testAReprocessOfAStayImportRemovesItsDecisionsAndOpensTheConflictAgain;
 * - deleting a stay import removes its decisions and pending records →
 *   EncounterImportDataRemoverTest::testDeletingAStayImportRemovesItsPendingRecordsAndTheDecisionsOnThem;
 * - an ED import reopens a deferred conflict and attaches a late candidate →
 *   RetryAssignmentsAfterImportListenerTest::testAnEdImportReopensADeferredConflictWithANewCandidate and
 *   ::testAnEdImportAttachesARecordWhoseOnlyCandidateArrivesLate.
 */
#[ResetDatabase]
final class AssignmentConflictDecisionControllerTest extends WebTestCase
{
    use EncounterDataFixtures;
    use EncounterTestFixtures;
    use Factories;

    private KernelBrowser $client;

    private Hospital $hospital;

    private Import $visitImport;

    private User $reviewer;

    /** @var array<string, User> */
    private array $users = [];

    /** @var array<string, int> encounter id by label */
    private array $encounters = [];

    private int $stayId;

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->hospital = $this->hospital($this->user());
        $this->reviewer = $this->user();
        $this->users = ['viewer' => $this->user(), 'without grant' => $this->user()];
        $this->encounterGrant($this->hospital, $this->reviewer, [EncounterGrantAction::Upload, EncounterGrantAction::Review]);
        $this->encounterGrant($this->hospital, $this->users['viewer'], [EncounterGrantAction::ViewCases]);
        foreach ([$this->reviewer, ...array_values($this->users)] as $user) {
            $this->hospitalGrant($this->hospital, $user);
        }
        $this->visitImport = $this->encounterImport($this->hospital, 'ed visits');
        $this->encounters['B'] = $this->encounter('B', 'BC');
        $this->encounters['C'] = $this->encounter('C', 'BC');
        $this->stayId = $this->pendingStay('BC');
    }

    public function testAssigningAttachesTheRecordAndRedirectsWithASuccessMessage(): void
    {
        $form = $this->assignForm($this->conflictPage(), 'B');

        $this->client->submit($form);

        $crawler = $this->followToConflictPage();
        self::assertSelectorTextContains('.alert-success', 'The record was assigned.');
        self::assertCount(0, $crawler->filter('[data-testid="encounter-assignment-conflict"]'));
        self::assertSame(1, $this->decisionCount());
        self::assertSame($this->encounters['B'], $this->stayEncounter());
    }

    public function testLeavingUnassignedMovesTheRecordToTheDeferredSection(): void
    {
        $crawler = $this->conflictPage();
        // Two tabs (#1402): open conflicts and the records left unassigned for now.
        self::assertSame(['Open (1)', 'Left unassigned for now (0)'], $crawler->filter('ul.nav-tabs .nav-link')->each(static fn (Crawler $tab): string => trim($tab->text())));

        $this->client->submit($this->deferForm($crawler));

        $crawler = $this->followToConflictPage();
        self::assertSelectorTextContains('.alert-success', 'The record was left unassigned for now.');
        self::assertCount(0, $crawler->filter('[data-testid="encounter-assignment-conflict"]'));
        self::assertSelectorTextContains('[data-test="encounter-assignment-conflicts"] .empty-title', 'There are no open assignment conflicts.');
        $crawler = $this->client->click($crawler->filter('ul.nav-tabs .nav-link')->eq(1)->link());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('ul.nav-tabs .nav-link.active', 'Left unassigned for now (1)');
        $deferred = $crawler->filter('[data-testid="encounter-assignment-deferred-record"]');
        self::assertCount(1, $deferred);
        self::assertStringContainsString((string) $this->reviewer->getUsername(), $deferred->filter('[data-test="encounter-assignment-deferred-decision"]')->text());
        self::assertNull($this->stayEncounter());
    }

    /**
     * @return iterable<string, array{'assign'|'defer'}>
     */
    public static function decisionForms(): iterable
    {
        yield 'assign' => ['assign'];
        yield 'defer' => ['defer'];
    }

    /**
     * @param 'assign'|'defer' $decision
     */
    #[DataProvider('decisionForms')]
    public function testANewCandidateAfterLoadingThePageDecidesNothing(string $decision): void
    {
        $crawler = $this->conflictPage();
        $form = 'assign' === $decision ? $this->assignForm($crawler, 'B') : $this->deferForm($crawler);
        $this->encounter('F', 'BC');

        $this->client->submit($form);

        $crawler = $this->followToConflictPage();
        self::assertSelectorTextContains('.alert-warning', 'The assignment has changed since the page was loaded.');
        self::assertCount(3, $crawler->filter('[data-testid="encounter-assignment-conflict"] [data-test="encounter-assignment-candidate"]'), 'The page shows the fresh conflict with B, C and F.');
        self::assertSame(0, $this->decisionCount());
        self::assertNull($this->stayEncounter());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function usersWithoutReviewGrant(): iterable
    {
        yield 'case viewer' => ['viewer'];
        yield 'beta user without grant' => ['without grant'];
    }

    #[DataProvider('usersWithoutReviewGrant')]
    public function testOnlyReviewersOfTheHospitalCanDecide(string $user): void
    {
        $form = $this->assignForm($this->conflictPage(), 'B');
        $this->client->loginUser($this->users[$user]);

        $this->client->request(Request::METHOD_POST, $form->getUri(), $form->getValues());

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertSame(0, $this->decisionCount());
        self::assertNull($this->stayEncounter());
    }

    public function testAReviewerCannotDecideThroughTheUrlOfAnotherHospital(): void
    {
        $form = $this->assignForm($this->conflictPage(), 'B');
        $other = $this->hospital($this->user());

        $this->client->request(Request::METHOD_POST, str_replace('/encounter-assignments/'.$this->hospital->getId().'/', '/encounter-assignments/'.$other->getId().'/', $form->getUri()), $form->getValues());

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN, 'R has no review grant for the other hospital.');
        self::assertSame(0, $this->decisionCount());
    }

    public function testAnInvalidTokenDecidesNothing(): void
    {
        $form = $this->assignForm($this->conflictPage(), 'B');

        $this->client->request(Request::METHOD_POST, $form->getUri(), ['_token' => 'invalid'] + $form->getValues());

        $this->followToConflictPage();
        self::assertSelectorTextContains('.alert-danger', 'The form has expired.');
        self::assertSame(0, $this->decisionCount());
        self::assertNull($this->stayEncounter());
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function malformedConflictStates(): iterable
    {
        yield 'unknown kind' => [['kind' => 'unknown']];
        yield 'candidate id not a number' => [['candidates' => '4,x']];
    }

    /**
     * A form whose conflict state cannot be read (#1941); which values `AssignmentState::fromForm()` rejects is in
     * `AssignmentStateTest`.
     *
     * @param array<string, string> $malformed
     */
    #[DataProvider('malformedConflictStates')]
    public function testAMalformedConflictStateDecidesNothing(array $malformed): void
    {
        $form = $this->assignForm($this->conflictPage(), 'B');

        $this->client->request(Request::METHOD_POST, $form->getUri(), $malformed + $form->getValues());

        $this->followToConflictPage();
        self::assertSelectorTextContains('.alert-danger', 'The assignment has changed since the page was loaded.');
        self::assertSame(0, $this->decisionCount());
        self::assertNull($this->stayEncounter());
    }

    public function testACandidateThatDisappearsAfterLoadingThePageIsAssignedByTheTargetedRetry(): void
    {
        $form = $this->assignForm($this->conflictPage(), 'C');
        $this->connection()->executeStatement('UPDATE encounter SET case_key = ? WHERE id = ?', [EncounterFileBuilder::caseKey('other'), $this->encounters['C']]);

        $this->client->submit($form);

        $crawler = $this->followToConflictPage();
        self::assertSelectorTextContains('.alert-warning', 'The assignment has changed since the page was loaded.');
        self::assertSame(0, $this->decisionCount(), 'The old form decides nothing.');
        self::assertSame($this->encounters['B'], $this->stayEncounter(), 'The targeted retry attached the stay to B, its only candidate now.');
        self::assertCount(0, $crawler->filter('[data-testid="encounter-assignment-conflict"]'), 'The conflict cannot stay open.');
    }

    private function conflictPage(): Crawler
    {
        $this->client->loginUser($this->reviewer);
        $crawler = $this->client->request(Request::METHOD_GET, '/tools/encounter-assignments/'.$this->hospital->getId());
        self::assertResponseIsSuccessful();

        return $crawler;
    }

    private function followToConflictPage(): Crawler
    {
        self::assertResponseRedirects('/tools/encounter-assignments/'.$this->hospital->getId());

        return $this->client->followRedirect();
    }

    private function assignForm(Crawler $crawler, string $label): Form
    {
        $candidate = $crawler->filter('[data-test="encounter-assignment-candidate"][data-encounter="'.$this->encounters[$label].'"]');
        self::assertCount(1, $candidate);

        return $candidate->filter('[data-test="encounter-assignment-assign-form"]')->form();
    }

    private function deferForm(Crawler $crawler): Form
    {
        return $crawler->filter('[data-test="encounter-assignment-defer-form"]')->form();
    }

    /** An ED visit with its encounter, as the ED import writes it. */
    private function encounter(string $label, string $case): int
    {
        $id = $this->encounterRepository()->insertIfNewReturningId(new EdVisit(
            hospital: $this->hospital,
            import: $this->visitImport,
            keyGeneration: 1,
            visitFingerprint: hash('sha256', 'visit|'.$label),
            caseKey: EncounterFileBuilder::caseKey($case),
            age: 54,
            sex: Sex::Female,
            times: new EncounterTimes(firstAssessmentContactAt: new \DateTimeImmutable('2026-10-12 08:15')),
        ));
        self::assertIsInt($id);

        return $id;
    }

    /** A stay of the test bundle without encounter and its pending record, as the bundle's handler writes them. */
    private function pendingStay(string $case): int
    {
        $hospitalId = (int) $this->hospital->getId();
        $stayImport = $this->encounterImport($this->hospital, 'inpatient stays');
        $stayId = (int) $this->connection()->fetchOne(
            'INSERT INTO test_inpatient_stay (hospital_id, key_generation, import_id, encounter_id, stay_fingerprint, case_key, admitted_at, discharge_diagnosis, discharged_at)
             VALUES (?, 1, ?, NULL, ?, ?, ?, ?, NULL) RETURNING id',
            [$hospitalId, $stayImport->getId(), hash('sha256', 'stay|3'), EncounterFileBuilder::caseKey($case), '2026-10-12 17:20:00', 'J18.9'],
        );
        $request = new AssignmentRequest($hospitalId, 1, null, EncounterFileBuilder::caseKey($case), new \DateTimeImmutable('2026-10-12 17:20'));
        $assignments = self::getContainer()->get(EncounterAssignmentsInterface::class);
        self::assertInstanceOf(EncounterAssignmentsInterface::class, $assignments);
        $assignments->recordPending(new SchemaWriteContext($hospitalId, (int) $stayImport->getId(), 1), InpatientStayDimension::SCHEMA, (string) $stayId, $request, $assignments->find($request));
        $this->encounterEntityManager()->flush();

        return $stayId;
    }

    private function stayEncounter(): ?int
    {
        $id = $this->connection()->fetchOne('SELECT encounter_id FROM test_inpatient_stay WHERE id = ?', [$this->stayId]);

        return null === $id ? null : (int) $id;
    }

    private function decisionCount(): int
    {
        return (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM encounter_assignment_decision');
    }

    private function connection(): Connection
    {
        return $this->encounterEntityManager()->getConnection();
    }
}
