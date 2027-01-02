<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Functional\Plugin;

use App\Allocation\Domain\Entity\Allocation;
use App\Allocation\Domain\Entity\Hospital;
use App\Encounter\Contract\Assignment\AssignmentCounts;
use App\Encounter\Contract\Assignment\AssignmentRequest;
use App\Encounter\Contract\Assignment\EncounterAssignmentsInterface;
use App\Encounter\Contract\Import\SchemaWriteContext;
use App\Encounter\Domain\Enum\EncounterGrantAction;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Domain\Enum\ImportType;
use App\Tests\Fixtures\Plugin\InpatientStay\InpatientStayDimension;
use App\Tests\Fixtures\Plugin\InpatientStay\TestVisitDimension;
use App\Tests\Support\Encounter\EncounterAllocationFixtures;
use App\Tests\Support\Encounter\EncounterDataFixtures;
use App\Tests\Support\Encounter\EncounterFileBuilder;
use App\Tests\Support\Encounter\EncounterImportRunner;
use App\Tests\Support\Encounter\EncounterTestFixtures;
use App\Tests\Support\Encounter\Poc\InpatientStayPoc;
use App\User\Domain\Entity\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\DomCrawler\Field\FileFormField;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * The work with encounter data, with the schemas of the test bundle (`inpatient_stay`, `test_visit`) and `probe`: upload,
 * case file, conflicts, tools, explore, grants and key. Encounters are A (case `A`, 08:15), B and C (one case `BC`, 09:15
 * and 15:40), as in InpatientStayPoc. Each test arranges only what it needs; reviewer R has the grants upload, review
 * and view cases on hospital H.
 */
#[ResetDatabase]
final class InpatientStayWorkflowTest extends WebTestCase
{
    use EncounterDataFixtures;
    use EncounterImportRunner;
    use EncounterTestFixtures;
    use EncounterAllocationFixtures;
    use NoMissingRouteLinks;

    private KernelBrowser $client;

    private Hospital $hospital;

    /** @var list<string> */
    private array $uploads = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->removeEncounterFiles();
        $filesystem = new Filesystem();
        $filesystem->remove($this->uploads);
        foreach ($this->entityManager()->getRepository(Import::class)->findAll() as $import) {
            if (null !== $import->getFilePath() && str_starts_with($import->getFilePath(), 'var/imports/')) {
                $filesystem->remove($this->projectDir().'/'.$import->getFilePath());
            }
        }

        parent::tearDown();
    }

    public function testTheImportFormOffersTheRegisteredSchemas(): void
    {
        $this->client->loginUser($this->reviewer());

        $crawler = $this->client->request(Request::METHOD_GET, '/import/new');

        self::assertResponseIsSuccessful();
        self::assertSame(
            [InpatientStayDimension::SCHEMA, 'probe', TestVisitDimension::SCHEMA],
            $crawler->filter('select[name="import_create[encounterSchema]"] option')->each(static fn (Crawler $option): string => (string) $option->attr('value')),
        );
    }

    public function testAStayFileIsImportedAndAssigned(): void
    {
        $reviewer = $this->reviewer();
        $this->encounter('A', '08:15', (int) $this->allocationX()->getId());
        $this->encounter('BC', '09:15');
        $this->encounter('BC', '15:40');
        $this->client->loginUser($reviewer);

        $import = $this->uploadStays();

        // Row 1 to A, row 2 a duplicate, row 3 a conflict between B and C, row 4 without candidate.
        self::assertSame(ImportStatus::COMPLETED, $import->getStatus());
        self::assertSame(1, $import->getRowsDeduplicated());
        $counts = $this->encounterImportOf((int) $import->getId());
        self::assertSame(
            ['inserted' => 3, 'assigned' => 1, 'conflicts' => 1, 'unassigned' => 1],
            ['inserted' => $counts->getInserted(), 'assigned' => $counts->getAssigned(), 'conflicts' => $counts->getConflicts(), 'unassigned' => $counts->getUnassigned()],
        );
    }

    public function testTheImportPageShowsTheCountsOfAStayImport(): void
    {
        $reviewer = $this->reviewer();
        $importId = $this->storeEncounterFile($this->hospital, $reviewer, InpatientStayPoc::stays(), 'inpatient stays', schema: InpatientStayDimension::SCHEMA);
        $this->completeWithCounts($importId, inserted: 3, assignments: new AssignmentCounts(assigned: 1, unassigned: 1, conflicts: 1));
        $this->client->loginUser($reviewer);

        $crawler = $this->client->request(Request::METHOD_GET, '/import/'.$importId);

        self::assertResponseIsSuccessful();
        $count = static fn (string $key): string => trim($crawler->filter('[data-test="count-'.$key.'"]')->text());
        self::assertSame(
            ['inserted' => '3', 'assigned' => '1', 'conflicts' => '1', 'unassigned' => '1'],
            ['inserted' => $count('inserted'), 'assigned' => $count('assigned'), 'conflicts' => $count('conflicts'), 'unassigned' => $count('unassigned')],
        );
    }

    public function testTheCaseFileShowsTheStayOfTheAssignedEncounter(): void
    {
        $reviewer = $this->reviewer();
        $allocation = $this->allocationX();
        $this->stay($this->encounter('A', '08:15', (int) $allocation->getId()), 'A', 'I21.4');
        $this->client->loginUser($reviewer);

        $crawler = $this->client->request(Request::METHOD_GET, '/explore/allocation/'.$allocation->getPublicId());

        self::assertResponseIsSuccessful();
        self::assertSame('I21.4', trim($crawler->filter('[data-record-section="inpatient_stay"] [data-testid="inpatient-stay-diagnosis"]')->text()));
    }

    public function testTheConflictListsBothEncountersWithoutALink(): void
    {
        // No schema offers a record page for the encounters, so the candidates carry no link but can be chosen.
        $reviewer = $this->reviewer();
        $this->encounter('BC', '09:15');
        $this->encounter('BC', '15:40');
        $this->pendingStay('BC', '2026-10-12 17:20');
        $this->client->loginUser($reviewer);

        $crawler = $this->client->request(Request::METHOD_GET, '/tools/encounter-assignments/'.$this->hospital->getId());

        self::assertResponseIsSuccessful();
        $candidates = $crawler->filter('[data-testid="encounter-assignment-conflict"] [data-test="encounter-assignment-candidate"]');
        self::assertCount(2, $candidates);
        self::assertCount(0, $candidates->filter('a'));
        self::assertStringContainsString('9:15', $candidates->first()->text());

        // On the detail page both can be chosen; there is no case page to open (#1402).
        $crawler = $this->client->click($crawler->filter('[data-test="encounter-assignment-open-link"]')->link());
        self::assertResponseIsSuccessful();
        self::assertCount(2, $crawler->filter('[data-test="encounter-assignment-candidates"] input[name="encounter"]:not([disabled])'));
        self::assertCount(0, $crawler->filter('[data-test="encounter-assignment-panel"] a[target="_blank"]'));
    }

    public function testTheDataPrepToolShowsSchemasWithoutALocalMap(): void
    {
        $this->client->loginUser($this->reviewer());

        $crawler = $this->client->request(Request::METHOD_GET, '/tools/data-prep');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('a[href="/import/new"]'));
        // The schemas define no local map, so the guide keeps the step as not needed and links no page (#2737, #2743).
        self::assertSelectorExists('[data-test="data-prep-step-map"]');
        self::assertSelectorExists('[data-test="data-prep-map-not-needed"]');
        self::assertCount(0, $crawler->filter('[data-test="data-prep-step-map"] a'));
        self::assertSelectorNotExists('[data-test="data-prep-local-map-summary"]');
    }

    public function testExploreShowsTheTileOfTheSchema(): void
    {
        $this->client->loginUser($this->reviewer());

        $crawler = $this->client->request(Request::METHOD_GET, '/explore');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-testid="explore-tile-inpatient-stays"] a[href="/explore/inpatient-stays"]'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function hospitalEncounterPages(): iterable
    {
        yield 'grants' => ['encounter-access'];
        yield 'new grant' => ['encounter-access/new'];
        yield 'key' => ['encounter-key'];
    }

    #[DataProvider('hospitalEncounterPages')]
    public function testTheGrantAndKeyPagesOpen(string $page): void
    {
        $owner = $this->user();
        $hospital = $this->hospital($owner);
        $this->client->loginUser($owner);

        $this->client->request(Request::METHOD_GET, '/hospitals/'.$hospital->getId().'/edit/'.$page);

        self::assertResponseIsSuccessful();
    }

    public function testTheKeyChangePageCountsTheEncountersOfTheCore(): void
    {
        // Encounters come from the core table, links and decisions only from schemas that have them (#1375).
        $reviewer = $this->reviewer();
        $this->encounter('A', '08:15');
        $this->encounter('BC', '09:15');
        $this->encounter('BC', '15:40');
        $this->client->loginUser($reviewer);

        $crawler = $this->client->request(Request::METHOD_GET, '/hospitals/'.$this->hospital->getId().'/edit/encounter-key');

        self::assertResponseIsSuccessful();
        $message = (string) $crawler->filter('[data-encounter-key-change-delete-message-value]')->attr('data-encounter-key-change-delete-message-value');
        self::assertStringContainsString('3 encounters', $message);
        self::assertStringNotContainsString('link', $message);
    }

    public function testAReviewerRemovesAnAssignmentByHand(): void
    {
        // No schema returns a course for the encounter, so the case file offers the removal (#1375).
        $reviewer = $this->reviewer();
        $allocation = $this->allocationX();
        $this->encounter('A', '08:15', (int) $allocation->getId());
        $this->client->loginUser($reviewer);
        $crawler = $this->client->request(Request::METHOD_GET, '/explore/allocation/'.$allocation->getPublicId());

        $this->client->submit($crawler->filter('[data-testid="encounter-course-unassign"] form')->form());

        self::assertResponseRedirects('/explore/allocation/'.$allocation->getPublicId());
        self::assertFalse($this->connection()->fetchOne('SELECT id FROM encounter WHERE allocation_id = ?', [$allocation->getId()]));
    }

    public function testNoMenuEntryPointsToAMissingRoute(): void
    {
        $this->client->loginUser($this->menuUser());

        $this->assertNoLinkToAMissingRoute($this->client, ['/', '/tools', '/explore', '/hospitals', '/admin', '/tools/data-prep', '/import/new']);
    }

    /** Reviewer R of hospital H, which R owns. */
    private function reviewer(): User
    {
        $reviewer = $this->user();
        $this->hospital = $this->hospital($reviewer);
        $this->encounterGrant($this->hospital, $reviewer, [EncounterGrantAction::Upload, EncounterGrantAction::Review, EncounterGrantAction::ViewCases]);

        return $reviewer;
    }

    /** An administrator with every role that adds menu entries, and a hospital. */
    private function menuUser(): User
    {
        $admin = $this->user(['ROLE_USER', 'ROLE_ADMIN', 'ROLE_PARTICIPANT', 'ROLE_ENCOUNTER_BETA', 'ROLE_ENCOUNTER_CATALOG_REVIEWER']);
        $this->hospital($admin);

        return $admin;
    }

    /** IVENA allocation X at 08:30 in hospital H. */
    private function allocationX(): Allocation
    {
        return $this->allocationAt($this->hospital, $this->encounterImport($this->hospital, 'allocations', ImportType::ALLOCATION), '08:30');
    }

    /** An encounter of hospital H. */
    private function encounter(string $case, string $anchor, ?int $allocationId = null): int
    {
        return (int) $this->connection()->fetchOne(
            "INSERT INTO encounter (hospital_id, key_generation, case_key, anchor_at, age, gender, created_at, allocation_id) VALUES (?, 1, ?, ?, 70, 'F', '2026-10-12 20:00:00', ?) RETURNING id",
            [$this->hospital->getId(), EncounterFileBuilder::caseKey($case), '2026-10-12 '.$anchor.':00', $allocationId],
        );
    }

    /** A stay of the test bundle attached to the encounter, as the bundle's handler writes it. */
    private function stay(int $encounterId, string $case, string $diagnosis): void
    {
        $this->connection()->executeStatement(
            'INSERT INTO test_inpatient_stay (hospital_id, key_generation, import_id, encounter_id, stay_fingerprint, case_key, admitted_at, discharge_diagnosis, discharged_at)
             VALUES (?, 1, ?, ?, ?, ?, ?, ?, NULL)',
            [$this->hospital->getId(), $this->encounterImport($this->hospital, 'stays')->getId(), $encounterId, hash('sha256', 'stay|'.$case), EncounterFileBuilder::caseKey($case), '2026-10-12 10:05:00', $diagnosis],
        );
    }

    /** A stay without encounter and its pending record with the candidates of the case, as the bundle's handler records them. */
    private function pendingStay(string $case, string $admittedAt): void
    {
        $hospitalId = (int) $this->hospital->getId();
        $importId = (int) $this->encounterImport($this->hospital, 'stays')->getId();
        $stayId = (int) $this->connection()->fetchOne(
            'INSERT INTO test_inpatient_stay (hospital_id, key_generation, import_id, encounter_id, stay_fingerprint, case_key, admitted_at, discharge_diagnosis, discharged_at)
             VALUES (?, 1, ?, NULL, ?, ?, ?, ?, NULL) RETURNING id',
            [$hospitalId, $importId, hash('sha256', 'stay|'.$case), EncounterFileBuilder::caseKey($case), $admittedAt, 'J18.9'],
        );
        $request = new AssignmentRequest($hospitalId, 1, caseKey: EncounterFileBuilder::caseKey($case), at: new \DateTimeImmutable($admittedAt));
        $assignments = self::getContainer()->get(EncounterAssignmentsInterface::class);
        self::assertInstanceOf(EncounterAssignmentsInterface::class, $assignments);
        $assignments->recordPending(new SchemaWriteContext($hospitalId, $importId, 1), InpatientStayDimension::SCHEMA, (string) $stayId, $request, $assignments->find($request));
        $this->encounterEntityManager()->flush();
    }

    /** The state a completed run leaves behind. */
    private function completeWithCounts(int $importId, int $inserted, AssignmentCounts $assignments): void
    {
        $encounterImport = $this->encounterImportOf($importId);
        $encounterImport->recordCounts($inserted, duplicates: 1, skipped: 0, rejected: 0, suspectedDuplicates: 0, assignments: $assignments);
        $encounterImport->getImport()->setStatus(ImportStatus::COMPLETED);
        $this->entityManager()->flush();
    }

    private function uploadStays(): Import
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/import/new');
        $form = $crawler->filter('form[name="import_create"]')->form();
        $form['import_create[name]'] = 'inpatient stays';
        $form['import_create[hospital]'] = (string) $this->hospital->getId();
        $form['import_create[type]'] = (string) $crawler->filter('select[name="import_create[type]"] option')
            ->reduce(static fn (Crawler $option): bool => str_contains($option->text(), 'Encounter data'))
            ->attr('value');
        $form['import_create[encounterSchema]'] = InpatientStayDimension::SCHEMA;
        $confirmation = $form['import_create[encounterConfirmation]'];
        self::assertInstanceOf(ChoiceFormField::class, $confirmation);
        $confirmation->tick();
        // The first upload for a hospital confirms the authority to upload (#1565).
        $authority = $form['import_create[uploadAuthority]'];
        self::assertInstanceOf(ChoiceFormField::class, $authority);
        $authority->tick();
        $path = sys_get_temp_dir().'/inpatient-stays-'.bin2hex(random_bytes(6)).'.csv';
        file_put_contents($path, InpatientStayPoc::stays());
        $this->uploads[] = $path;
        $file = $form['import_create[file]'];
        self::assertInstanceOf(FileFormField::class, $file);
        $file->upload($path);
        $this->client->submit($form);

        $this->entityManager()->clear();
        $import = $this->entityManager()->getRepository(Import::class)->findOneBy(['name' => 'inpatient stays']);
        self::assertInstanceOf(Import::class, $import);
        self::assertResponseRedirects('/import/'.$import->getId().'/processing');

        return $import;
    }
}
