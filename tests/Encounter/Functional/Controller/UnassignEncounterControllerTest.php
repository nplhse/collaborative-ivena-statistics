<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Functional\Controller;

use App\Allocation\Domain\Entity\Allocation;
use App\Allocation\Domain\Entity\Hospital;
use App\Encounter\Domain\Enum\EncounterGrantAction;
use App\Import\Domain\Enum\ImportType;
use App\Tests\Support\Encounter\EncounterAllocationFixtures;
use App\Tests\Support\Encounter\EncounterDataFixtures;
use App\Tests\Support\Encounter\EncounterFileBuilder;
use App\Tests\Support\Encounter\EncounterTestFixtures;
use App\User\Domain\Entity\User;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Removing an assignment by hand in the case file (#1300, #1375) with the ED visit plugin installed: encounter A
 * has no ED visit (as after its ED import was deleted), only a stay of the test bundle `inpatient_stay`, and is
 * assigned to allocation X. No schema returns a course for A, so a reviewer R may remove the assignment; a case
 * viewer V may not. Both have access to the hospital (#1566). An assignment the ED visit decides cannot be removed:
 * plugins/ed-visit/tests/Functional/Controller/HospitalCourseCardTest::testAnAssignmentTheEdVisitDecidesCannotBeRemovedByHand;
 * without the plugin: EdVisitBundleDisabledTest::testAReviewerRemovesAnAssignmentByHand.
 *
 * Moved/covered (from InpatientStayImportTest::testUploadReportCaseFileConflictsExploreReprocessingAndDeletion):
 * - offering the schema in the upload form under its label, and no encounter upload without grant →
 *   EncounterImportUploadTest::testFormOffersTheToolLinkAndEncounterFields and
 *   ::testHospitalMemberWithoutUploadGrantIsNotOfferedEncounterUploads;
 * - the upload through the form and the report (schema label, 3 inserted, 1 deduplicated) → tests/Acceptance/Data/
 *   UploadEncounterDataStoryTest::testAnOwnerUploadsInpatientStaysAndFindsThemInExplore; the assignment counts and the
 *   pending kinds of an attaching schema → tests/Encounter/Integration/Infrastructure/Import/SchemaHandlerSelectionTest
 *   ::testAttachingSchemaCountsAssignmentsAndKeepsUnassignedRecords; the count fields on the page →
 *   EncounterImportDetailPageTest::testDetailPageOfAnAttachingSchemaShowsItsAssignmentCounts;
 * - the stay in the case file, none at another allocation → SchemaContributionsControllerTest
 *   ::testCaseFileShowsTheRecordSectionOfTheLinkedEncounter and ::testCaseFileWithoutRecordsShowsNoRecordSection;
 * - the conflict for the reviewer, 403 for the case viewer → SchemaContributionsControllerTest
 *   ::testReviewerSeesTheConflictWithItsCandidates and ::testCaseViewerCannotOpenTheConflicts;
 * - the Explore tile for users with view cases, none without grant → SchemaContributionsControllerTest
 *   ::testExploreShowsTheSchemaTileAfterTheVisitListToUsersWhoMayViewCasesSomewhere and
 *   ::testExploreShowsABetaUserWithoutGrantOnlyTheVisitList; the stay list of the bundle → the acceptance story;
 * - reprocessing the stays → tests/Encounter/Integration/Infrastructure/Import/EncounterReprocessTest
 *   ::testAReprocessOfAStayImportRemovesItsDecisionsAndOpensTheConflictAgain and SchemaHandlerSelectionTest
 *   ::testReprocessingAnAttachingSchemaKeepsItsPendingRecordsAgain; the reprocess action → EncounterImportControllerTest
 *   ::testUploaderReprocessesAnImport;
 * - deleting the ED import: visits and matching history go, an encounter with a record of another import keeps its
 *   assignment → plugins/ed-visit/tests/Integration/Infrastructure/Import/EdVisitImportDeletionTest
 *   ::testDeletingAnImportRemovesOnlyItsOwnVisitsAndKeepsAllocations, plugins/ed-visit/tests/Integration/
 *   Infrastructure/Matching/EncounterMatcherTest::testDeletingTheEncounterImportRemovesItsLinksAndDecisions and
 *   tests/Encounter/Integration/Infrastructure/Import/EncounterImportDeletionCleanupTest
 *   ::testAnEncounterWithARecordOfAnotherImportStaysWithItsAssignment; the delete action →
 *   EncounterImportControllerTest::testUploaderDeletesAnImport;
 * - deleting the stay import removes its pending records and the encounters left without records →
 *   tests/Encounter/Integration/Infrastructure/Import/EncounterImportDataRemoverTest
 *   ::testDeletingAStayImportRemovesItsPendingRecordsAndTheDecisionsOnThem and EncounterImportDeletionCleanupTest
 *   ::testTheEmptyEncountersOfTheHospitalGoRightAway;
 * - the matcher runs after stay and visit imports → plugins/ed-visit/tests/Integration/Infrastructure/Matching/
 *   MatchAfterAttachingImportTest; the bundle registration → tests/Encounter/Integration/Fixtures/Plugin/InpatientStay/
 *   InpatientStayTestBundleTest; the checked-in CSV → tests/Encounter/Unit/Fixtures/Plugin/InpatientStay/InpatientStayPocCsvTest.
 */
#[ResetDatabase]
final class UnassignEncounterControllerTest extends WebTestCase
{
    use EncounterAllocationFixtures;
    use EncounterDataFixtures;
    use EncounterTestFixtures;
    use Factories;

    private KernelBrowser $client;

    private Hospital $hospital;

    private Allocation $allocationX;

    private int $encounterA;

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->hospital = $this->hospital($this->user());
        $this->allocationX = $this->allocationAt($this->hospital, $this->encounterImport($this->hospital, 'allocations', ImportType::ALLOCATION), '08:30');
        $this->encounterA = (int) $this->connection()->fetchOne(
            "INSERT INTO encounter (hospital_id, key_generation, case_key, anchor_at, age, sex, created_at, allocation_id) VALUES (?, 1, ?, '2026-10-12 08:15:00', 70, 'F', '2026-10-12 20:00:00', ?) RETURNING id",
            [$this->hospital->getId(), EncounterFileBuilder::caseKey('A'), $this->allocationX->getId()],
        );
        $this->connection()->executeStatement(
            'INSERT INTO test_inpatient_stay (hospital_id, key_generation, import_id, encounter_id, stay_fingerprint, case_key, admitted_at, discharge_diagnosis, discharged_at)
             VALUES (?, 1, ?, ?, ?, ?, ?, ?, ?)',
            [$this->hospital->getId(), $this->encounterImport($this->hospital, 'stays')->getId(), $this->encounterA, hash('sha256', 'stay|1'), EncounterFileBuilder::caseKey('A'), '2026-10-12 10:05:00', 'I21.4', '2026-10-19 11:00:00'],
        );
    }

    public function testACaseViewerIsNotOfferedTheRemoval(): void
    {
        $this->client->loginUser($this->userWith(EncounterGrantAction::ViewCases));

        $crawler = $this->client->request(Request::METHOD_GET, $this->caseFile());

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-record-section="inpatient_stay"]'));
        self::assertCount(0, $crawler->filter('[data-testid="encounter-course-unassign"]'));
    }

    public function testAReviewerRemovesTheAssignmentAndTheStayKeepsItsEncounter(): void
    {
        $this->client->loginUser($this->userWith(EncounterGrantAction::Review));
        $crawler = $this->client->request(Request::METHOD_GET, $this->caseFile());

        $this->client->submit($crawler->filter('[data-testid="encounter-course-unassign"] form')->form());

        self::assertResponseRedirects($this->caseFile());
        self::assertNull($this->connection()->fetchOne('SELECT allocation_id FROM encounter WHERE id = ?', [$this->encounterA]));
        self::assertSame($this->encounterA, (int) $this->connection()->fetchOne('SELECT encounter_id FROM test_inpatient_stay WHERE discharge_diagnosis = ?', ['I21.4']));
    }

    public function testAfterTheRemovalTheCaseFileConfirmsItAndShowsNoStay(): void
    {
        $this->client->loginUser($this->userWith(EncounterGrantAction::Review));
        $crawler = $this->client->request(Request::METHOD_GET, $this->caseFile());
        $this->client->submit($crawler->filter('[data-testid="encounter-course-unassign"] form')->form());

        $crawler = $this->client->followRedirect();

        self::assertSelectorTextContains('.alert-success', 'The assignment was removed.');
        self::assertCount(0, $crawler->filter('[data-record-section="inpatient_stay"]'));
    }

    /** A user with the encounter grant and access to hospital H. */
    private function userWith(EncounterGrantAction $action): User
    {
        $user = $this->user();
        $this->encounterGrant($this->hospital, $user, [$action]);
        $this->hospitalGrant($this->hospital, $user);

        return $user;
    }

    private function caseFile(): string
    {
        return '/explore/allocation/'.$this->allocationX->getPublicId();
    }

    private function connection(): Connection
    {
        return $this->encounterEntityManager()->getConnection();
    }
}
