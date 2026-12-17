<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Functional\Controller;

use App\Allocation\Domain\Entity\Hospital;
use App\Encounter\Domain\Enum\EncounterGrantAction;
use App\Import\Domain\Entity\Import;
use App\Tests\Support\Encounter\EncounterImportRunner;
use App\Tests\Support\Encounter\EncounterTestFixtures;
use App\Tests\Support\Encounter\TestVisitFileBuilder;
use App\Tests\Support\Security\PasswordLogin;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Encounter imports in the import list and their actions (#1048, ADR 028): reprocess, download and delete, all
 * with the encounter grant UPLOAD; reprocess and download only while the upload file is kept (#1049). The upload
 * form is tested in EncounterImportUploadTest, the detail page and its modals in EncounterImportDetailPageTest.
 *
 * Moved/covered:
 * - the modal texts before reprocess and delete → EncounterImportDetailPageTest::testReprocessModalWarnsAboutTheReviewDecisions
 *   and ::testDeleteModalSaysWhatStaysAfterTheDeletion;
 * - the detail page while the file is kept and after it is deleted → EncounterImportDetailPageTest
 *   ::testWhileTheFileIsKeptThePageOffersDownloadAndReprocess and ::testOnceTheFileIsDeletedThePageShowsTheDateAndKeepsTheCounts;
 * - the retention run itself → tests/Encounter/Integration/Application/Import/EncounterSourceFileRetentionTest
 *   ::testADeletedFileKeepsItsDateItsEncountersAndItsImport; here the deleted state is arranged as the run leaves it;
 * - a deletion removes only the visits of the deleted import → plugins/ed-visit/tests/Integration/Infrastructure/Import/
 *   EdVisitImportDeletionTest::testDeletingAnImportRemovesOnlyItsOwnVisitsAndKeepsAllocations, the cleanup of empty
 *   encounters → tests/Encounter/Integration/Infrastructure/Import/EncounterImportDeletionCleanupTest;
 * - a deletion removes the stored file → tests/Import/Integration/Service/ImportDeletionServiceTest::testDeleteRemovesRelativeImportFilePath.
 */
#[ResetDatabase]
final class EncounterImportControllerTest extends WebTestCase
{
    use EncounterImportRunner;
    use EncounterTestFixtures;
    use Factories;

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

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function listViewers(): iterable
    {
        yield 'hospital owner without encounter grant' => ['owner', false];
        yield 'uploader' => ['uploader', true];
    }

    #[DataProvider('listViewers')]
    public function testImportListShowsEncounterImportsOnlyToUploaders(string $who, bool $listed): void
    {
        $this->uploadVisit('listed encounter import');
        PasswordLogin::loginUser($this->client, $this->userCalled($who));

        $this->client->request(Request::METHOD_GET, '/import');

        self::assertResponseIsSuccessful();
        self::assertSame($listed, str_contains($this->content(), 'listed encounter import'));
        // An encounter-only uploader is offered the upload form as well (#1351).
        self::assertSelectorExists('a[href="/import/new"]');
    }

    public function testUploaderReprocessesAnImport(): void
    {
        $importId = $this->uploadVisit('reprocess me');
        PasswordLogin::loginUser($this->client, $this->uploader);
        $token = $this->modalToken($importId, '#import-reprocess-modal');

        $this->client->request(Request::METHOD_POST, '/import/'.$importId.'/reprocess', ['_token' => $token]);

        self::assertResponseRedirects('/import/'.$importId.'/processing');
        $this->entityManager()->clear();
        self::assertSame(2, $this->entityManager()->find(Import::class, $importId)?->getRunCount());
        self::assertSame(1, $this->encounterCount($importId));
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function downloaders(): iterable
    {
        yield 'uploader' => ['uploader', Response::HTTP_OK];
        yield 'administrator' => ['admin', Response::HTTP_OK];
        yield 'case viewer and reviewer without UPLOAD' => ['case viewer', Response::HTTP_FORBIDDEN];
        yield 'hospital owner without encounter grant' => ['owner', Response::HTTP_FORBIDDEN];
    }

    #[DataProvider('downloaders')]
    public function testOnlyUploadersAndAdministratorsDownloadTheKeptFile(string $who, int $status): void
    {
        $importId = $this->uploadVisit('download rights');
        PasswordLogin::loginUser($this->client, $this->userCalled($who));

        $this->client->request(Request::METHOD_GET, '/import/'.$importId.'/source-file');

        self::assertResponseStatusCodeSame($status);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function actionsThatNeedTheFile(): iterable
    {
        yield 'download' => [Request::METHOD_GET, 'source-file'];
        yield 'reprocess' => [Request::METHOD_POST, 'reprocess'];
    }

    #[DataProvider('actionsThatNeedTheFile')]
    public function testOnceTheFileIsDeletedItCanNeitherBeDownloadedNorReprocessed(string $method, string $action): void
    {
        $importId = $this->uploadVisit('retained');
        PasswordLogin::loginUser($this->client, $this->uploader);
        // A valid token, read while the file is kept, so only the deleted file can refuse the request.
        $token = $this->modalToken($importId, '#import-reprocess-modal');
        $this->deleteSourceFileLikeTheRetention($importId, new \DateTimeImmutable('2026-11-01 10:00:00'));

        $this->client->request($method, '/import/'.$importId.'/'.$action, ['_token' => $token]);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertSame(1, $this->encounterCount($importId), 'Imported encounters stay.');
    }

    public function testUploaderDeletesAnImport(): void
    {
        $importId = $this->uploadVisit('to delete');
        PasswordLogin::loginUser($this->client, $this->uploader);
        $token = $this->modalToken($importId, '#import-delete-modal');

        $this->client->request(Request::METHOD_POST, '/import/'.$importId.'/delete', ['_token' => $token]);

        self::assertResponseRedirects('/import');
        $this->entityManager()->clear();
        self::assertNull($this->entityManager()->find(Import::class, $importId));
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM encounter_import WHERE import_id = ?', [$importId]));
        self::assertSame(1, (int) $this->connection()->fetchOne(
            "SELECT COUNT(*) FROM audit_log WHERE entity_class = ? AND entity_id = ? AND action = 'delete'",
            [Import::class, (string) $importId],
        ));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function usersWhoMayNotDelete(): iterable
    {
        yield 'case viewer without UPLOAD' => ['case viewer'];
        yield 'hospital owner without encounter grant' => ['owner'];
    }

    #[DataProvider('usersWhoMayNotDelete')]
    public function testUsersWithoutUploadGrantCannotDelete(string $who): void
    {
        $importId = $this->uploadVisit('protected');
        PasswordLogin::loginUser($this->client, $this->userCalled($who));

        $this->client->request(Request::METHOD_POST, '/import/'.$importId.'/delete', ['_token' => 'irrelevant']);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertSame(1, $this->encounterCount($importId));
    }

    private function uploadVisit(string $name): int
    {
        return $this->uploadEncounterFile($this->hospital, $this->uploader, TestVisitFileBuilder::create()->visit('a', '2026-10-01T08:15')->build(), $name);
    }

    /**
     * The CSRF token of the form in this modal of the detail page (arrange: one request to read it).
     */
    private function modalToken(int $importId, string $modal): string
    {
        return (string) $this->client->request(Request::METHOD_GET, '/import/'.$importId)
            ->filter($modal.' input[name="_token"]')->attr('value');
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
            'owner' => $this->owner(),
            'case viewer' => $this->caseViewer(),
            default => throw new \InvalidArgumentException('Unknown case '.$who),
        };
    }

    /** Hospital access and the encounter grants VIEW_CASES and REVIEW, but not UPLOAD. */
    private function caseViewer(): User
    {
        $viewer = $this->user();
        $this->hospitalGrant($this->hospital, $viewer);
        $this->encounterGrant($this->hospital, $viewer, [EncounterGrantAction::ViewCases, EncounterGrantAction::Review]);

        return $viewer;
    }

    private function owner(): User
    {
        $owner = $this->hospital->getOwner();
        self::assertInstanceOf(User::class, $owner);

        return $owner;
    }

    private function content(): string
    {
        return (string) $this->client->getResponse()->getContent();
    }
}
