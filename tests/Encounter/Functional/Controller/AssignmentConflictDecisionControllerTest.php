<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Functional\Controller;

use App\Allocation\Domain\Entity\Hospital;
use App\Encounter\Contract\Assignment\AssignmentRequest;
use App\Encounter\Contract\Assignment\EncounterAssignmentsInterface;
use App\Encounter\Contract\Import\SchemaWriteContext;
use App\Encounter\Domain\Enum\EncounterGrantAction;
use App\Encounter\Domain\Enum\Gender;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Enum\ImportType;
use App\Tests\Fixtures\Plugin\InpatientStay\InpatientStayDimension;
use App\Tests\Support\Encounter\EncounterAllocationFixtures;
use App\Tests\Support\Encounter\EncounterDataFixtures;
use App\Tests\Support\Encounter\EncounterFileBuilder;
use App\Tests\Support\Encounter\EncounterTestFixtures;
use App\User\Domain\Entity\User;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Form;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * The decision forms on the detail page of a conflict (#1307, #1402): access, CSRF, redirect, flash and the persisted
 * decision.
 * Visits B and C (test schema `test_visit`) share one case; the stay of the test bundle with that case is an ambiguous conflict. Reviewer R
 * (upload, review), case viewer V, beta user N without grant; all three have access to the hospital. Reviewers with a
 * grant for one plugin show which plugin's REVIEW a decision needs (#2900).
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
 * - a visit import reopens a deferred conflict and attaches a late candidate →
 *   RetryAssignmentsAfterImportListenerTest::testAVisitImportReopensADeferredConflictWithANewCandidate and
 *   ::testAVisitImportAttachesARecordWhoseOnlyCandidateArrivesLate.
 */
#[ResetDatabase]
final class AssignmentConflictDecisionControllerTest extends WebTestCase
{
    use EncounterAllocationFixtures;
    use EncounterDataFixtures;
    use EncounterTestFixtures;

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
        $this->visitImport = $this->encounterImport($this->hospital, 'visits');
        $this->encounters['B'] = $this->encounter('B', 'BC');
        $this->encounters['C'] = $this->encounter('C', 'BC');
        $this->stayId = $this->pendingStay('BC');
    }

    public function testAssigningAttachesTheRecordAndRedirectsWithASuccessMessage(): void
    {
        $form = $this->assignForm($this->conflictPage(), 'B');

        $this->client->submit($form);

        // The only open conflict is decided: back to the list.
        $crawler = $this->followToConflictPage();
        self::assertSelectorTextContains('.alert-success', 'The record was assigned.');
        self::assertCount(0, $crawler->filter('[data-testid="encounter-assignment-conflict"]'));
        self::assertSame(1, $this->decisionCount());
        self::assertSame($this->encounters['B'], $this->stayEncounter());
    }

    public function testLeavingUnassignedMovesTheRecordToTheDeferredSection(): void
    {
        $crawler = $this->listPage();
        // Two tabs (#1402): open conflicts and the records left unassigned for now.
        self::assertSame(['Open (1)', 'Left unassigned for now (0)'], $crawler->filter('ul.nav-tabs .nav-link')->each(static fn (Crawler $tab): string => trim($tab->text())));

        $this->client->submit($this->deferForm($this->conflictPage()));

        $crawler = $this->followToConflictPage();
        self::assertSelectorTextContains('.alert-success', 'The record was left unassigned for now.');
        self::assertCount(0, $crawler->filter('[data-testid="encounter-assignment-conflict"]'));
        self::assertSelectorTextContains('[data-test="encounter-assignment-conflicts"] .empty-title', 'There are no open assignment conflicts.');
        self::assertSelectorExists('[data-test="encounter-assignment-conflicts"] .empty-action a[href="/tools/encounter-assignments"]');
        $crawler = $this->client->click($crawler->filter('ul.nav-tabs .nav-link')->eq(1)->link());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('ul.nav-tabs .nav-link.active', 'Left unassigned for now (1)');
        $deferred = $crawler->filter('[data-testid="encounter-assignment-deferred-record"]');
        self::assertCount(1, $deferred);
        self::assertStringContainsString((string) $this->reviewer->getUsername(), $deferred->filter('[data-test="encounter-assignment-deferred-decision"]')->text());
        self::assertNull($this->stayEncounter());
    }

    /**
     * Progress of the list (#1402): open conflicts plus the records decided in the decision log. Two open
     * conflicts: 0 of 2; one assigned: 1 of 2 (50 %); the other left unassigned for now: 2 of 2 (100 %).
     */
    public function testTheListShowsHowManyConflictsAreDecided(): void
    {
        $this->pendingStay('BC', 'stay|4');
        $this->assertProgress($this->listPage(), 0, 2, '0%');

        $this->client->submit($this->assignForm($this->conflictPage(), 'B'));
        $this->assertProgress($this->listPage(), 1, 2, '50%');

        $this->client->submit($this->deferForm($this->conflictPage()));
        $this->assertProgress($this->listPage(), 2, 2, '100%');
    }

    /**
     * The detail page (#1402): the stay compared with the chosen case B, the stay's own fields from the test bundle
     * (extension point `encounter.pending_record_details`), the candidates on the right, the decisions in the bar.
     */
    public function testTheDetailPageComparesTheRecordWithTheChosenCase(): void
    {
        $allocation = $this->allocationAt($this->hospital, $this->encounterImport($this->hospital, 'IVENA', ImportType::ALLOCATION), '08:05');
        $this->connection()->executeStatement('UPDATE encounter SET allocation_id = ? WHERE id = ?', [$allocation->getId(), $this->encounters['C']]);

        $crawler = $this->conflictPage();

        self::assertSelectorTextContains('h1.page-title', 'Assign Record '.$this->stayId);
        self::assertSelectorTextContains('[data-test="encounter-assignment-kind"]', 'Several encounters with the same case number');
        // One panel per candidate, B (the first) shown.
        $panels = $crawler->filter('[data-test="encounter-assignment-panel"]');
        self::assertSame([(string) $this->encounters['B'], (string) $this->encounters['C']], $panels->each(static fn (Crawler $panel): string => (string) $panel->attr('data-encounter')));
        self::assertStringNotContainsString('d-none', (string) $panels->eq(0)->attr('class'));
        self::assertStringContainsString('d-none', (string) $panels->eq(1)->attr('class'));
        // Stay admitted 17:20, B assessed 08:15: 9 hours apart; same case key; the stay has no allocation, age or gender.
        $verdicts = [];
        $panels->eq(0)->filter('[data-test^="conflict-row-"]')->each(static function (Crawler $row) use (&$verdicts): void {
            $verdicts[substr((string) $row->attr('data-test'), \strlen('conflict-row-'))] = (string) $row->attr('data-verdict');
        });
        self::assertSame(['time' => 'info', 'case_key' => 'same', 'allocation' => 'missing', 'age' => 'missing', 'gender' => 'missing'], $verdicts);
        self::assertSame('9 hours apart', trim($panels->eq(0)->filter('[data-test="conflict-distance"]')->text()));
        self::assertStringContainsString('54', $panels->eq(0)->filter('[data-test="conflict-row-age"]')->text());
        // C is linked to an allocation, with a link to its case file.
        self::assertSame('/explore/allocation/'.$allocation->getPublicIdString(), $panels->eq(1)->filter('[data-test="conflict-row-allocation"] a')->attr('href'));
        self::assertCount(1, $crawler->filter('[data-test="encounter-assignment-candidate"][data-encounter="'.$this->encounters['C'].'"] [data-test="encounter-assignment-linked"]'));
        // The stay's own fields, below the comparison.
        self::assertStringContainsString('J18.9', $crawler->filter('[data-test="encounter-assignment-record"]')->text());
        self::assertCount(0, $crawler->filter('[data-test="encounter-assignment-no-details"]'));
        // B is chosen; leave unassigned in grey, assign in green on the right; skip goes back to the list, as no other
        // conflict is open.
        self::assertNotNull($crawler->filter('[data-test="encounter-assignment-candidate"] input[value="'.$this->encounters['B'].'"]')->attr('checked'));
        self::assertSame(
            ['btn-outline-secondary', 'btn-success'],
            $crawler->filter('[data-test="encounter-assignment-actions"] button.btn')->each(static fn (Crawler $button): string => (string) preg_replace('/^btn (\S+).*$/', '$1', (string) $button->attr('class'))),
        );
        self::assertSame('/tools/encounter-assignments/'.$this->hospital->getId(), $crawler->filter('[data-test="encounter-assignment-skip"]')->attr('href'));
    }

    public function testAfterADecisionTheNextOpenConflictOpens(): void
    {
        $second = $this->pendingStay('BC', 'stay|4', '2026-10-13 09:05:00');
        $secondPending = (int) $this->connection()->fetchOne('SELECT id FROM encounter_pending_assignment WHERE record_id = ?', [(string) $second]);
        $this->client->loginUser($this->reviewer);
        $crawler = $this->client->request(Request::METHOD_GET, '/tools/encounter-assignments/'.$this->hospital->getId().'/conflicts/'.$this->pendingId());
        self::assertResponseIsSuccessful();
        $nextUrl = '/tools/encounter-assignments/'.$this->hospital->getId().'/conflicts/'.$secondPending;
        self::assertSame($nextUrl, $crawler->filter('[data-test="encounter-assignment-skip"]')->attr('href'), 'Skip opens the other conflict without deciding.');

        $this->client->submit($this->assignForm($crawler, 'B'));

        self::assertResponseRedirects($nextUrl);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.alert-success', 'The record was assigned.');
        self::assertSame($this->encounters['B'], $this->stayEncounter());
    }

    public function testAConflictThatIsNoLongerOpenLeadsBackToTheList(): void
    {
        $this->client->submit($this->deferForm($this->conflictPage()));
        $this->client->followRedirect();

        $this->client->request(Request::METHOD_GET, '/tools/encounter-assignments/'.$this->hospital->getId().'/conflicts/'.$this->pendingId());

        $this->followToConflictPage();
        self::assertSelectorTextContains('.alert-warning', 'no longer open');
    }

    public function testOnlyReviewersOfTheHospitalSeeTheDetailPage(): void
    {
        $this->client->loginUser($this->users['viewer']);
        $this->client->request(Request::METHOD_GET, '/tools/encounter-assignments/'.$this->hospital->getId().'/conflicts/'.$this->pendingId());

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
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

        // The conflict is still open: its detail page shows the fresh state.
        $crawler = $this->followToDetailPage();
        self::assertSelectorTextContains('.alert-warning', 'The assignment has changed since the page was loaded.');
        self::assertCount(3, $crawler->filter('[data-test="encounter-assignment-candidates"] [data-test="encounter-assignment-candidate"]'), 'The page shows the fresh conflict with B, C and F.');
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

    public function testAReviewerOfTheProposingPluginDecidesForTheWholeEncounter(): void
    {
        // The stay of the test bundle (plugin `inpatient_stay`) proposed the assignment; REVIEW for that plugin is
        // enough, the decision applies to the encounter and is kept with its reviewer (#2900).
        $pluginReviewer = $this->pluginReviewer('inpatient_stay');
        $form = $this->assignForm($this->conflictPage(), 'B');
        $this->client->loginUser($pluginReviewer);

        $this->client->request(Request::METHOD_POST, $form->getUri(), $form->getValues());

        self::assertResponseRedirects('/tools/encounter-assignments/'.$this->hospital->getId());
        self::assertSame($this->encounters['B'], $this->stayEncounter());
        self::assertSame($pluginReviewer->getId(), (int) $this->connection()->fetchOne('SELECT decided_by_id FROM encounter_assignment_decision'));
    }

    public function testAReviewerOfAnotherPluginNeitherSeesNorDecidesTheConflict(): void
    {
        $form = $this->assignForm($this->conflictPage(), 'B');
        $this->client->loginUser($this->pluginReviewer('ed_visit'));

        $list = $this->client->request(Request::METHOD_GET, '/tools/encounter-assignments/'.$this->hospital->getId());
        self::assertResponseIsSuccessful();
        self::assertCount(0, $list->filter('[data-testid="encounter-assignment-conflict"]'));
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

        $this->followToDetailPage();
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

        $this->followToDetailPage();
        self::assertSelectorTextContains('.alert-danger', 'The assignment has changed since the page was loaded.');
        self::assertSame(0, $this->decisionCount());
        self::assertNull($this->stayEncounter());
    }

    public function testACandidateThatDisappearsAfterLoadingThePageIsAssignedByTheTargetedRetry(): void
    {
        $form = $this->assignForm($this->conflictPage(), 'C');
        $this->connection()->executeStatement('UPDATE encounter SET case_key = ? WHERE id = ?', [EncounterFileBuilder::caseKey('other'), $this->encounters['C']]);

        $this->client->submit($form);

        // No longer open after the targeted retry: straight back to the list.
        $crawler = $this->followToConflictPage();
        self::assertSelectorTextContains('.alert-warning', 'The assignment has changed since the page was loaded.');
        self::assertSame(0, $this->decisionCount(), 'The old form decides nothing.');
        self::assertSame($this->encounters['B'], $this->stayEncounter(), 'The targeted retry attached the stay to B, its only candidate now.');
        self::assertCount(0, $crawler->filter('[data-testid="encounter-assignment-conflict"]'), 'The conflict cannot stay open.');
    }

    private function assertProgress(Crawler $crawler, int $decided, int $conflicts, string $share): void
    {
        $progress = $crawler->filter('[data-test="encounter-assignment-progress"]');
        self::assertSame([(string) $decided, (string) $conflicts], [$progress->attr('data-done'), $progress->attr('data-total')]);
        self::assertStringContainsString(\sprintf('%d of %d conflicts decided', $decided, $conflicts), $progress->text());
        self::assertSame($share, trim($progress->filter('[data-test="encounter-assignment-progress-share"]')->text()));
        // What counts as decided shows on mouseover only, not as text on the card.
        self::assertStringStartsWith('Decided: assigned to a case', (string) $progress->filter('[data-test="encounter-assignment-progress-help"]')->attr('title'));
        self::assertStringNotContainsString('Decided:', $progress->text());
    }

    private function listPage(): Crawler
    {
        $this->client->loginUser($this->reviewer);
        $crawler = $this->client->request(Request::METHOD_GET, '/tools/encounter-assignments/'.$this->hospital->getId());
        self::assertResponseIsSuccessful();

        return $crawler;
    }

    /** The detail page of the stay's conflict, opened from its row in the list (#1402). */
    private function conflictPage(): Crawler
    {
        $crawler = $this->client->click($this->listPage()->filter('[data-testid="encounter-assignment-conflict"] [data-test="encounter-assignment-open-link"]')->link());
        self::assertResponseIsSuccessful();

        return $crawler;
    }

    private function followToConflictPage(): Crawler
    {
        self::assertResponseRedirects('/tools/encounter-assignments/'.$this->hospital->getId());

        return $this->client->followRedirect();
    }

    private function followToDetailPage(): Crawler
    {
        self::assertResponseRedirects('/tools/encounter-assignments/'.$this->hospital->getId().'/conflicts/'.$this->pendingId());

        return $this->client->followRedirect();
    }

    /** "Assign to this case" with the candidate chosen on the right. */
    private function assignForm(Crawler $crawler, string $label): Form
    {
        self::assertCount(1, $crawler->filter('[data-test="encounter-assignment-candidate"][data-encounter="'.$this->encounters[$label].'"]'));
        $form = $crawler->filter('[data-test="encounter-assignment-assign"]')->form();
        $form->setValues(['encounter' => (string) $this->encounters[$label]]);

        return $form;
    }

    private function deferForm(Crawler $crawler): Form
    {
        return $crawler->filter('[data-test="encounter-assignment-defer"]')->form();
    }

    /** A reviewer with an encounter grant for one plugin only. */
    private function pluginReviewer(string $pluginKey): User
    {
        $user = $this->user();
        $this->hospitalGrant($this->hospital, $user);
        $this->encounterGrant($this->hospital, $user, [EncounterGrantAction::Review], $pluginKey);

        return $user;
    }

    private function pendingId(): int
    {
        return (int) $this->connection()->fetchOne('SELECT id FROM encounter_pending_assignment WHERE record_id = ?', [(string) $this->stayId]);
    }

    /** A visit of the test schema `test_visit` with its encounter. */
    private function encounter(string $label, string $case): int
    {
        return $this->insertTestVisit($this->hospital, $this->visitImport, $label, $case, '2026-10-12 08:15');
    }

    /** A stay of the test bundle without encounter and its pending record, as the bundle's handler writes them. */
    private function pendingStay(string $case, string $fingerprint = 'stay|3', string $admittedAt = '2026-10-12 17:20:00'): int
    {
        $hospitalId = (int) $this->hospital->getId();
        $stayImport = $this->encounterImport($this->hospital, 'inpatient stays');
        $stayId = (int) $this->connection()->fetchOne(
            'INSERT INTO test_inpatient_stay (hospital_id, key_generation, import_id, encounter_id, stay_fingerprint, case_key, admitted_at, discharge_diagnosis, discharged_at)
             VALUES (?, 1, ?, NULL, ?, ?, ?, ?, NULL) RETURNING id',
            [$hospitalId, $stayImport->getId(), hash('sha256', $fingerprint), EncounterFileBuilder::caseKey($case), $admittedAt, 'J18.9'],
        );
        $request = new AssignmentRequest($hospitalId, 1, null, EncounterFileBuilder::caseKey($case), new \DateTimeImmutable($admittedAt));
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
