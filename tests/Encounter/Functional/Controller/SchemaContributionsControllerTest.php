<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Functional\Controller;

use App\Allocation\Domain\Entity\Allocation;
use App\Allocation\Domain\Entity\Hospital;
use App\Encounter\Contract\Assignment\AssignmentRequest;
use App\Encounter\Contract\Assignment\EncounterAssignmentsInterface;
use App\Encounter\Contract\Import\SchemaWriteContext;
use App\Encounter\Domain\Enum\EncounterGrantAction;
use App\Encounter\Domain\Enum\Sex;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Enum\ImportType;
use App\Tests\Support\Encounter\AttachedRecordFixtures;
use App\Tests\Support\Encounter\EdVisitFileBuilder;
use App\Tests\Support\Encounter\EncounterDataFixtures;
use App\Tests\Support\Encounter\EncounterFileBuilder;
use App\Tests\Support\Encounter\EncounterTestFixtures;
use App\Tests\Support\Encounter\MatchingDataFixtures;
use App\Tests\Support\Encounter\Probe\ProbeDimension;
use App\User\Domain\Entity\User;
use Cois\Plugin\EdVisit\Domain\Entity\EdVisit;
use Cois\Plugin\EdVisit\Domain\Entity\EncounterTimes;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Where a schema appears (ADR 037): the tile of the test bundle `inpatient_stay` on the Explore overview, its
 * record section in the hospital course card of the case file, and assignment conflicts (of the probe
 * schema) on the read-only conflict page.
 *
 * Hospital H: allocation X linked to visit a (case `A`), allocation Y linked to visit b; visits y and z share
 * case 5, so a probe record of case 5 is an ambiguous conflict. Reviewer R (review grant), case
 * viewer V (view-cases grant), beta user N without grant. The visits, the stay and the pending probe record are
 * written as their import handlers write them.
 *
 * Moved/covered:
 * - the uploads that wrote the visits, the stay and the pending probe record →
 *   SchemaHandlerSelectionTest::testAttachingSchemaCountsAssignmentsAndKeepsUnassignedRecords (probe conflict) and
 *   tests/Encounter/Integration/Infrastructure/Import/EncounterReprocessTest::testAKeptVisitWithAnAttachedStayKeepsEncounterStayAssignmentAndUrl
 *   (the uploaded stay is attached to the encounter of its case).
 */
#[ResetDatabase]
final class SchemaContributionsControllerTest extends WebTestCase
{
    use ClockSensitiveTrait;
    use AttachedRecordFixtures;
    use EncounterDataFixtures;
    use EncounterTestFixtures;
    use Factories;
    use MatchingDataFixtures;

    private KernelBrowser $client;

    private Hospital $hospital;

    /** @var array<string, User> */
    private array $users = [];

    private Allocation $allocationX;

    private Allocation $allocationY;

    /** @var array<string, int> */
    private array $visits = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->hospital = $this->hospital($this->user());
        $this->users = ['reviewer' => $this->user(), 'viewer' => $this->user(), 'without grant' => $this->user(), 'administrator' => $this->admin()];
        $this->encounterGrant($this->hospital, $this->users['reviewer'], [EncounterGrantAction::Upload, EncounterGrantAction::Review]);
        $this->encounterGrant($this->hospital, $this->users['viewer'], [EncounterGrantAction::ViewCases]);
        // The case file in Explore needs access to the hospital (#1566); the encounter grants decide the rest.
        foreach (['reviewer', 'viewer', 'without grant'] as $user) {
            $this->hospitalGrant($this->hospital, $this->users[$user]);
        }
        $allocations = $this->encounterImport($this->hospital, 'allocations', ImportType::ALLOCATION);
        $this->allocationX = $this->allocationAt($this->hospital, $allocations, '08:30');
        $this->allocationY = $this->allocationAt($this->hospital, $allocations, '09:30');

        $visitImport = $this->encounterImport($this->hospital, 'ed visits');
        foreach (['a' => ['08:15', 'A'], 'b' => ['09:15', 'b'], 'y' => ['10:15', '5'], 'z' => ['11:15', '5']] as $label => [$time, $case]) {
            $this->visits[$label] = $this->visit($visitImport, $label, $time, $case);
        }
        $this->linkVisit((int) $this->allocationX->getId(), $this->visits['a']);
        $this->linkVisit((int) $this->allocationY->getId(), $this->visits['b']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function usersWhoMayViewCases(): iterable
    {
        yield 'case viewer' => ['viewer'];
        yield 'reviewer' => ['reviewer'];
        yield 'administrator' => ['administrator'];
    }

    #[DataProvider('usersWhoMayViewCases')]
    public function testExploreShowsTheSchemaTileAfterTheVisitListToUsersWhoMayViewCasesSomewhere(string $user): void
    {
        $crawler = $this->explore($this->users[$user]);

        // The ED visit list comes first, then the tiles of schema bundles.
        self::assertSame(
            ['explore-tile-ed-visits', 'explore-tile-inpatient-stays'],
            $crawler->filter('[data-testid="explore-group-cases"] [data-testid^="explore-tile-"]')->each(static fn ($tile): string => (string) $tile->attr('data-testid')),
        );
    }

    public function testExploreShowsABetaUserWithoutGrantOnlyTheVisitList(): void
    {
        $crawler = $this->explore($this->users['without grant']);

        self::assertCount(1, $crawler->filter('[data-testid="explore-tile-ed-visits"]'), 'The ED visit list keeps its rule: the beta role.');
        self::assertCount(0, $crawler->filter('[data-testid="explore-tile-inpatient-stays"]'));
    }

    public function testExploreShowsNoCaseTileWithoutTheBetaRole(): void
    {
        $crawler = $this->explore($this->user(['ROLE_USER', 'ROLE_PARTICIPANT']));

        self::assertCount(0, $crawler->filter('[data-testid^="explore-tile-"]'));
    }

    public function testCaseFileShowsTheRecordSectionOfTheLinkedEncounter(): void
    {
        // A stay of the test bundle attached to visit a, which is linked to allocation X.
        $this->stayOf($this->visits['a'], '2026-10-12 10:05:00');
        $this->client->loginUser($this->users['viewer']);

        $crawler = $this->client->request(Request::METHOD_GET, '/explore/allocation/'.$this->allocationX->getPublicId());

        self::assertResponseIsSuccessful();
        self::assertSame(
            '2026-10-12 10:05',
            trim($crawler->filter('[data-testid="encounter-hospital-course"] [data-record-section="inpatient_stay"] [data-testid="inpatient-stay-admitted"]')->text()),
        );
    }

    public function testCaseFileWithoutRecordsShowsNoRecordSection(): void
    {
        $this->stayOf($this->visits['a'], '2026-10-12 10:05:00');
        $this->client->loginUser($this->users['viewer']);

        $this->client->request(Request::METHOD_GET, '/explore/allocation/'.$this->allocationY->getPublicId());

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="encounter-hospital-course"]');
        self::assertSelectorNotExists('[data-record-section]');
    }

    public function testAReviewerOfOneHospitalSeesItsConflictsInTheDataPool(): void
    {
        self::mockTime('2026-11-12 09:00:00');
        $this->pendingProbeRecord();
        $this->client->loginUser($this->users['reviewer']);

        $crawler = $this->client->request(Request::METHOD_GET, '/tools/encounter-assignments');

        self::assertResponseIsSuccessful('One hospital also gets the table, no redirect (#1402).');
        // Hospital with its newest open conflict, open conflicts (the probe record), left unassigned for now.
        self::assertSame([[$this->hospital->getName().' Newest conflict 12.11.2026', '1', '0']], $this->poolRows($crawler));
        self::assertSame('1', trim($crawler->filter('[data-test="encounter-assignment-pool-status-open"] .fw-medium')->text()));
        self::assertSame('0', trim($crawler->filter('[data-test="encounter-assignment-pool-status-deferred"] .fw-medium')->text()));
        self::assertSame(
            '/tools/encounter-assignments/'.$this->hospital->getId(),
            $crawler->filter('[data-testid="encounter-pool-row"] a')->attr('href'),
        );
        // The related tools are the other encounter tools of the reviewer, not this one.
        $related = $crawler->filter('[data-test="encounter-assignment-pool-related"] [data-tool-key]')->each(static fn (Crawler $link): string => (string) $link->attr('data-tool-key'));
        self::assertContains('encounter_review', $related);
        self::assertNotContains('encounter_assignments', $related);
    }

    public function testReviewerSeesTheConflictWithItsCandidates(): void
    {
        $this->pendingProbeRecord();
        $this->client->loginUser($this->users['reviewer']);

        $crawler = $this->client->request(Request::METHOD_GET, '/tools/encounter-assignments/'.$this->hospital->getId());

        self::assertResponseIsSuccessful();
        $row = $crawler->filter('[data-testid="encounter-assignment-conflict"]');
        self::assertCount(1, $row);
        self::assertSame(hash('sha256', 'probe|d'), $row->filter('[data-record]')->attr('data-record'));
        self::assertStringContainsString('Probe records (test)', $row->text());
        self::assertSame('Several encounters with the same case number', trim($row->filter('[data-test="encounter-assignment-kind"]')->text()));
        self::assertCount(2, $row->filter('[data-test="encounter-assignment-candidate"] a[href^="/explore/ed-visits/visit/"]'));
    }

    public function testReviewerWithoutConflictsSeesAnEmptyList(): void
    {
        $this->client->loginUser($this->users['reviewer']);

        $this->client->request(Request::METHOD_GET, '/tools/encounter-assignments/'.$this->hospital->getId());

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-test="encounter-assignment-conflicts"] .empty-title', 'There are no open assignment conflicts.');
        self::assertSelectorNotExists('[data-testid="encounter-assignment-conflict"]');
    }

    public function testCaseViewerIsOfferedNoHospitalWithConflicts(): void
    {
        $this->pendingProbeRecord();
        $this->client->loginUser($this->users['viewer']);

        $crawler = $this->client->request(Request::METHOD_GET, '/tools/encounter-assignments');

        self::assertResponseIsSuccessful();
        self::assertSame([], $this->poolRows($crawler));
        self::assertSelectorTextContains('[data-test="encounter-assignment-pool"] .empty-title', 'You may not review the encounter data of any hospital.');
    }

    public function testCaseViewerCannotOpenTheConflicts(): void
    {
        $this->pendingProbeRecord();
        $this->client->loginUser($this->users['viewer']);

        $this->client->request(Request::METHOD_GET, '/tools/encounter-assignments/'.$this->hospital->getId());

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testAdministratorSeesEveryHospitalWithConflicts(): void
    {
        self::mockTime('2026-11-12 09:00:00');
        $this->pendingProbeRecord();
        $this->client->loginUser($this->users['administrator']);

        $crawler = $this->client->request(Request::METHOD_GET, '/tools/encounter-assignments');

        self::assertResponseIsSuccessful();
        self::assertSame([[$this->hospital->getName().' Newest conflict 12.11.2026', '1', '0']], $this->poolRows($crawler));
    }

    /**
     * Cell texts of the data pool table, row by row.
     *
     * @return list<list<string>>
     */
    private function poolRows(Crawler $crawler): array
    {
        return array_values($crawler->filter('[data-testid="encounter-pool-row"]')->each(
            static fn (Crawler $row): array => array_values($row->filter('td .data-table-cell__value')->each(static fn (Crawler $cell): string => trim($cell->text()))),
        ));
    }

    /** An ED visit with its encounter, as the ED import writes it. */
    private function visit(Import $import, string $label, string $time, string $case): int
    {
        $id = $this->encounterRepository()->insertIfNewReturningId(new EdVisit(
            hospital: $this->hospital,
            import: $import,
            keyGeneration: 1,
            visitFingerprint: EdVisitFileBuilder::fingerprint($label),
            caseKey: EncounterFileBuilder::caseKey($case),
            age: 54,
            sex: Sex::Female,
            times: new EncounterTimes(edAdmissionAt: new \DateTimeImmutable('2026-10-12 '.$time)),
        ));
        self::assertIsInt($id);

        return $id;
    }

    /** A stay of the test bundle attached to the encounter, as the bundle's handler writes it. */
    private function stayOf(int $encounterId, string $admittedAt): void
    {
        $import = $this->encounterImport($this->hospital, 'stays');
        $this->connection()->executeStatement(
            'INSERT INTO test_inpatient_stay (hospital_id, key_generation, import_id, encounter_id, stay_fingerprint, case_key, admitted_at, discharge_diagnosis, discharged_at)
             VALUES (?, 1, ?, ?, ?, ?, ?, ?, NULL)',
            [$this->hospital->getId(), $import->getId(), $encounterId, hash('sha256', 'stay|a'), EncounterFileBuilder::caseKey('A'), $admittedAt, 'I21.4'],
        );
    }

    /** The pending record of a probe row of case 5 (candidates y and z), as the probe handler records it. */
    private function pendingProbeRecord(): void
    {
        $hospitalId = (int) $this->hospital->getId();
        $import = $this->encounterImport($this->hospital, 'probe records');
        $request = new AssignmentRequest($hospitalId, 1, null, EncounterFileBuilder::caseKey('5'), new \DateTimeImmutable('2026-10-12 12:00'));
        $assignments = self::getContainer()->get(EncounterAssignmentsInterface::class);
        self::assertInstanceOf(EncounterAssignmentsInterface::class, $assignments);
        $assignments->recordPending(new SchemaWriteContext($hospitalId, (int) $import->getId(), 1), ProbeDimension::SCHEMA, hash('sha256', 'probe|d'), $request, $assignments->find($request));
        $this->encounterEntityManager()->flush();
    }

    private function explore(User $user): Crawler
    {
        $this->client->loginUser($user);
        $crawler = $this->client->request(Request::METHOD_GET, '/explore', server: ['HTTP_Accept-Language' => 'en']);
        self::assertResponseIsSuccessful();

        return $crawler;
    }

    private function connection(): Connection
    {
        return $this->encounterEntityManager()->getConnection();
    }
}
