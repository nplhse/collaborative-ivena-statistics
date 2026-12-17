<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Functional\Controller;

use App\Allocation\Domain\Entity\Hospital;
use App\Encounter\Domain\Enum\EncounterGrantAction;
use App\Tests\Fixtures\Plugin\InpatientStay\TestVisitDimension;
use App\Tests\Support\Encounter\EncounterFileBuilder;
use App\Tests\Support\Encounter\EncounterImportRunner;
use App\Tests\Support\Encounter\EncounterTestFixtures;
use App\Tests\Support\Encounter\Probe\ProbeDimension;
use App\Tests\Support\Encounter\TestVisitFileBuilder;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * The detail page of an encounter import (#1048, ADR 028) and its upload confirmation in the admin backend
 * (#1563). Every import here is arranged with EncounterImportRunner; the upload form is tested in
 * EncounterImportUploadTest, the actions behind the modals in EncounterImportControllerTest.
 *
 * Moved/covered:
 * - "0 Encounters imported" for a file of known visits → tests/Import/Unit/UI/Http/Presenter/ImportDetailViewFactoryTest
 *   ::testEncounterProfileCountsTheInsertedVisitsAsImported and tests/Encounter/Integration/Infrastructure/Import/
 *   EncounterImportRunTest::testFileMixingKnownAndNewVisitsImportsOnlyTheNewOnes; one import with its count stays here;
 * - the values of the assignment counts (1 assigned, 1 unassigned, 0 conflicts) → tests/Encounter/Integration/
 *   Infrastructure/Import/SchemaHandlerSelectionTest::testAttachingSchemaCountsAssignmentsAndKeepsUnassignedRecords;
 * - the rejected row in the admin reject list → EncounterImportRunTest::testRowRejectsRecordLineFieldCodeAndProfileVersionButNoCellValue
 *   (the reject is stored) and tests/Admin/Functional/Controller/ImportRejectCrudControllerTest
 *   ::testTheSearchMatchesTheImportNameAndTheMessages (the list finds it by import name);
 * - following the link to the visits lists one row → plugins/ed-visit/tests/Functional/Controller/ListVisitsControllerTest
 *   ::testImportFilterListsTheVisitsOfOneImportWhateverThePeriod;
 * - the retention run that deletes the file → tests/Encounter/Integration/Application/Import/EncounterSourceFileRetentionTest;
 *   here the deleted state is arranged as the run leaves it.
 */
#[ResetDatabase]
final class EncounterImportDetailPageTest extends WebTestCase
{
    use ClockSensitiveTrait;
    use EncounterImportRunner;
    use EncounterTestFixtures;
    use Factories;

    private const string VISITS_LINK = 'a[href^="/explore/inpatient-stays"]';

    private KernelBrowser $client;

    private Hospital $hospital;

    private User $uploader;

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->hospital = $this->hospital($this->user());
        $this->uploader = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT', 'ROLE_ENCOUNTER_BETA'], 'displayName' => 'Uwe Upload']);
        $this->encounterGrant($this->hospital, $this->uploader, [EncounterGrantAction::Upload]);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->removeEncounterFiles();

        parent::tearDown();
    }

    public function testDetailPageShowsTheInsertedCountButNoRunDetails(): void
    {
        $importId = $this->uploadEncounterFile($this->hospital, $this->uploader, TestVisitFileBuilder::create()->visit('a', '2026-10-01T08:15')->visit('b', '2026-10-01T09:15')->build(), 'October visits');
        $this->client->loginUser($this->uploader);

        $this->client->request(Request::METHOD_GET, '/import/'.$importId);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('[data-test="count-inserted"]', '2');
        self::assertSelectorTextSame('#import-imported-records', '2 Encounters imported');
        // Rejected rows and known visits are in the run card only (#1413).
        self::assertSelectorNotExists('[data-test="count-rejected"]');
        self::assertSelectorNotExists('[data-test="count-duplicates"]');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function usersWhoSeeTheImport(): iterable
    {
        yield 'uploader' => ['uploader'];
        yield 'administrator' => ['admin'];
    }

    #[DataProvider('usersWhoSeeTheImport')]
    public function testDetailPageShowsCodesButNoCellValues(string $who): void
    {
        // The rejected cell value is a sentinel that cannot occur on the page by chance (#2427): no digits or
        // hex letters, so it never matches a generated username, id or UUID, and long enough for random tokens.
        // Numbers did match: 377 a CSRF token, 98765 a username. It is rejected as an invalid number.
        $importId = $this->uploadEncounterFile($this->hospital, $this->uploader, TestVisitFileBuilder::create()
            ->visit('a', '2026-10-01T08:15')
            ->visit('b', '2026-10-01T09:15', overrides: ['age' => 'qzxwvkt'])
            ->build(), 'with reject');
        $this->client->loginUser($this->userCalled($who));

        $this->client->request(Request::METHOD_GET, '/import/'.$importId);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('[data-test="encounter-schema"]', 'Visits (test)');
        self::assertSame(
            ['["age: invalid_format"]'],
            self::getContainer()->get(Connection::class)->fetchFirstColumn('SELECT messages FROM import_reject WHERE import_id = ?', [$importId]),
            'the row with the sentinel is rejected',
        );
        // test_visit does not assign records to encounters, so the report has no assignment counts (ADR 037).
        self::assertSelectorNotExists('[data-test="count-assigned"]');
        // Suspected duplicates are a count for everyone, like the deduplication counts of other imports; no
        // list of suspected duplicates or rejected rows on the page (#1622).
        self::assertSelectorTextSame('[data-test="count-suspectedDuplicates"]', '0');
        self::assertSelectorNotExists('[data-test="encounter-rejects"]');
        self::assertSelectorNotExists('[data-test="encounter-suspected-duplicates"]');
        self::assertStringNotContainsString('qzxwvkt', $this->content());
        // The upload confirmation is operator information for the admin backend only (#1563).
        self::assertSelectorNotExists('[data-test="encounter-confirmation"]');
        self::assertStringNotContainsString('Upload confirmed by', $this->content());
    }

    public function testHospitalOwnerWithoutEncounterGrantCannotOpenTheImport(): void
    {
        $importId = $this->uploadVisit('hidden');
        // The hospital owner has hospital access but no encounter grant (ADR 028).
        $this->client->loginUser($this->owner());

        $this->client->request(Request::METHOD_GET, '/import/'.$importId);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testDetailPageOfAnAttachingSchemaShowsItsAssignmentCounts(): void
    {
        $importId = $this->uploadProbeRecords();
        $this->client->loginUser($this->uploader);

        $this->client->request(Request::METHOD_GET, '/import/'.$importId);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('[data-test="encounter-schema"]', 'Probe records (test)');
        self::assertSelectorExists('[data-test="count-assigned"]');
        self::assertSelectorExists('[data-test="count-unassigned"]');
        self::assertSelectorExists('[data-test="count-conflicts"]');
    }

    public function testAVisitImportLinksToItsRecordsWithViewCases(): void
    {
        $importId = $this->uploadVisit('linked visits');
        $this->client->loginUser($this->userCalled('case viewer'));

        $crawler = $this->client->request(Request::METHOD_GET, '/import/'.$importId);

        self::assertResponseIsSuccessful();
        self::assertSame(
            '/explore/inpatient-stays?importId='.$importId,
            $crawler->filter(self::VISITS_LINK)->attr('href'),
        );
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function importsWithoutARecordsLink(): iterable
    {
        // UPLOAD alone does not show cases.
        yield 'visits for the uploader without VIEW_CASES' => ['uploader', TestVisitDimension::SCHEMA];
        // The probe schema contributes no link to its records.
        yield 'probe records for a case viewer' => ['case viewer', ProbeDimension::SCHEMA];
    }

    #[DataProvider('importsWithoutARecordsLink')]
    public function testDetailPageHasNoLinkToTheRecords(string $who, string $schema): void
    {
        $importId = $this->uploadOfSchema($schema);
        $this->client->loginUser($this->userCalled($who));

        $this->client->request(Request::METHOD_GET, '/import/'.$importId);

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists(self::VISITS_LINK);
    }

    public function testRejectedRawExportShowsTheReasonAndCannotBeReprocessed(): void
    {
        $importId = $this->uploadEncounterFile($this->hospital, $this->uploader, EncounterFileBuilder::rawVendorExport(), 'raw');
        $this->client->loginUser($this->uploader);

        $this->client->request(Request::METHOD_GET, '/import/'.$importId);

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-test="encounter-file-rejection"]');
        self::assertSelectorExists('[data-test="encounter-source-deleted"]');
        self::assertSelectorNotExists('#import-reprocess-modal');
        self::assertStringNotContainsString('Muster', $this->content());
    }

    public function testReprocessModalWarnsAboutTheReviewDecisions(): void
    {
        $importId = $this->uploadVisit('reprocess me');
        $this->client->loginUser($this->uploader);

        $crawler = $this->client->request(Request::METHOD_GET, '/import/'.$importId);

        self::assertStringContainsString('review decisions', $crawler->filter('#import-reprocess-modal')->text());
    }

    public function testDeleteModalSaysWhatStaysAfterTheDeletion(): void
    {
        $importId = $this->uploadVisit('to delete');
        $this->client->loginUser($this->uploader);

        $crawler = $this->client->request(Request::METHOD_GET, '/import/'.$importId);

        $modal = $crawler->filter('#import-delete-modal')->text();
        self::assertStringContainsString('Visits of other imports stay', $modal);
        self::assertStringContainsString('The encounters keep their IVENA assignment', $modal);
    }

    public function testWhileTheFileIsKeptThePageOffersDownloadAndReprocess(): void
    {
        self::mockTime('2026-10-01 10:00:00');
        $importId = $this->uploadVisit('retained');
        $this->client->loginUser($this->uploader);

        $this->client->request(Request::METHOD_GET, '/import/'.$importId);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-test="encounter-source-file"]', 'Kept until Oct 31, 2026 (30 days after upload)');
        self::assertSelectorExists('a[href="/import/'.$importId.'/source-file"]');
        self::assertSelectorExists('#import-reprocess-modal');
    }

    public function testOnceTheFileIsDeletedThePageShowsTheDateAndKeepsTheCounts(): void
    {
        $importId = $this->uploadVisit('retained');
        $this->deleteSourceFileLikeTheRetention($importId, new \DateTimeImmutable('2026-11-01 10:00:00'));
        $this->client->loginUser($this->uploader);

        $this->client->request(Request::METHOD_GET, '/import/'.$importId);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-test="encounter-source-file"]', 'File deleted on Nov 1, 2026');
        self::assertSelectorNotExists('a[href="/import/'.$importId.'/source-file"]');
        self::assertSelectorNotExists('#import-reprocess-modal');
        self::assertSelectorNotExists('[data-test="encounter-source-deleted"]', 'The immediate-deletion notice is only for identifying content.');
        self::assertSelectorTextContains('[data-test="count-inserted"]', '1');
    }

    /**
     * @return iterable<string, array{bool, ?string, string, string}>
     */
    public static function uploadConfirmations(): iterable
    {
        yield 'upload with data protection and terms version' => [true, '2026-12', 'Yes', '2026-12'];
        // Uploads before #1563 confirmed only the tool and the identifiers; the migration keeps them at false.
        yield 'upload before the data protection confirmation' => [false, null, 'No (upload before this confirmation existed)', 'Not recorded'];
    }

    #[DataProvider('uploadConfirmations')]
    public function testAdminBackendShowsTheUploadConfirmation(bool $dataProtectionConfirmed, ?string $termsVersion, string $expectedDataProtection, string $expectedTerms): void
    {
        // EncounterImportRunner confirms every upload on 1 November 2026 at 10:00.
        $importId = $this->storeEncounterFile($this->hospital, $this->uploader, TestVisitFileBuilder::create()->visit('a', '2026-10-01T08:15')->build(), 'confirmed');
        $this->connection()->executeStatement(
            'UPDATE encounter_import SET data_protection_confirmed = ?, terms_version = ? WHERE import_id = ?',
            [$dataProtectionConfirmed, $termsVersion, $importId],
            [ParameterType::BOOLEAN],
        );
        $this->entityManager()->clear();
        $this->client->loginUser($this->admin());

        $crawler = $this->client->request(Request::METHOD_GET, '/admin/import/'.$importId);

        self::assertResponseIsSuccessful();
        self::assertSame((string) $this->uploader->getUsername(), $this->adminDetail($crawler, 'Upload confirmed by'));
        self::assertSame('01.11.2026 10:00', $this->adminDetail($crawler, 'Upload confirmed at'));
        self::assertSame($expectedDataProtection, $this->adminDetail($crawler, 'Data protection agreed'));
        self::assertSame($expectedTerms, $this->adminDetail($crawler, 'Terms of use'));
    }

    private function uploadVisit(string $name): int
    {
        return $this->uploadEncounterFile($this->hospital, $this->uploader, TestVisitFileBuilder::create()->visit('a', '2026-10-01T08:15')->build(), $name);
    }

    private function uploadOfSchema(string $schema): int
    {
        return match ($schema) {
            TestVisitDimension::SCHEMA => $this->uploadVisit('visits'),
            ProbeDimension::SCHEMA => $this->uploadProbeRecords(),
            default => throw new \InvalidArgumentException('Unknown case '.$schema),
        };
    }

    /** Two probe records whose cases have no encounter, so both are kept without one. */
    private function uploadProbeRecords(): int
    {
        return $this->uploadEncounterFile($this->hospital, $this->uploader, EncounterFileBuilder::for(ProbeDimension::SCHEMA, ProbeDimension::header(), ProbeDimension::FINGERPRINT_RULE)
            ->row(['record_fingerprint' => hash('sha256', 'probe|1'), 'case_key' => EncounterFileBuilder::caseKey('1'), 'recorded_at' => '2026-10-01T12:00'])
            ->row(['record_fingerprint' => hash('sha256', 'probe|2'), 'case_key' => EncounterFileBuilder::caseKey('2'), 'recorded_at' => '2026-10-01T12:00'])
            ->build(), 'probe records', schema: ProbeDimension::SCHEMA);
    }

    /**
     * The state EncounterSourceFileRetention leaves behind: the file is gone and the deletion date is stored.
     */
    private function deleteSourceFileLikeTheRetention(int $importId, \DateTimeImmutable $deletedAt): void
    {
        $encounterImport = $this->encounterImportOf($importId);
        new Filesystem()->remove($this->projectDir().'/'.$encounterImport->getImport()->getFilePath());
        $encounterImport->markSourceFileDeleted($deletedAt);
        $this->entityManager()->flush();
    }

    private function userCalled(string $who): User
    {
        return match ($who) {
            'uploader' => $this->uploader,
            'admin' => $this->admin(),
            'case viewer' => $this->caseViewer(),
            default => throw new \InvalidArgumentException('Unknown case '.$who),
        };
    }

    private function caseViewer(): User
    {
        $viewer = $this->user();
        $this->encounterGrant($this->hospital, $viewer, [EncounterGrantAction::Upload, EncounterGrantAction::ViewCases]);

        return $viewer;
    }

    private function owner(): User
    {
        $owner = $this->hospital->getOwner();
        self::assertInstanceOf(User::class, $owner);

        return $owner;
    }

    /** Value of the admin detail field with this label (EasyAdmin detail page). */
    private function adminDetail(Crawler $crawler, string $label): string
    {
        $field = $crawler->filter('.field-group')->reduce(static fn (Crawler $group): bool => 1 === $group->filter('.field-label')->count() && $label === trim($group->filter('.field-label')->text()));
        self::assertCount(1, $field, $label);

        return trim($field->filter('.field-value')->text());
    }

    private function content(): string
    {
        return (string) $this->client->getResponse()->getContent();
    }
}
