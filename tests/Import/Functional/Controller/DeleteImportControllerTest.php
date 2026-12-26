<?php

declare(strict_types=1);

namespace App\Tests\Import\Functional\Controller;

use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Domain\Enum\ImportType;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Import\Infrastructure\Repository\ImportRepository;
use App\Tests\Support\Import\RefusingImportDataRemover;
use App\Tests\Support\Security\CsrfTokens;
use App\Tests\Support\Security\PasswordLogin;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * Deleting a single import. The owner deleting an import from its page is told by `DeleteImportStoryTest`.
 */
#[ResetDatabase]
final class DeleteImportControllerTest extends WebTestCase
{
    use CsrfTokens;

    protected function tearDown(): void
    {
        RefusingImportDataRemover::reset();
        parent::tearDown();
    }

    /**
     * DeleteImportStoryTest walks the same flow; this keeps the controller's success branch covered by tests/Import.
     */
    public function testOwnerDeletesTheImportAndReturnsToTheList(): void
    {
        $client = self::createClient();
        [$owner, $importId] = $this->createImportForOwner();
        PasswordLogin::loginUser($client, $owner);
        $crawler = $client->request(Request::METHOD_GET, '/import/'.$importId);

        $client->submit($crawler->filter('#import-delete-modal form')->form());

        self::assertResponseRedirects('/import');
        self::assertNull(self::getContainer()->get(ImportRepository::class)->find($importId));
    }

    /**
     * #2037: a data remover refuses the deletion; the owner returns to the import page with the reason.
     */
    public function testARefusedDeletionKeepsTheImportAndShowsTheReason(): void
    {
        $client = self::createClient();
        [$owner, $importId] = $this->createImportForOwner();
        RefusingImportDataRemover::refuse($importId);
        PasswordLogin::loginUser($client, $owner);
        $crawler = $client->request(Request::METHOD_GET, '/import/'.$importId);

        $client->submit($crawler->filter('#import-delete-modal form')->form());

        self::assertResponseRedirects('/import/'.$importId);
        $client->followRedirect();
        self::assertSelectorTextContains('.alert-danger, .alert-error, [role="alert"]', RefusingImportDataRemover::REASON);
        self::assertNotNull(self::getContainer()->get(ImportRepository::class)->find($importId));
    }

    /** #2455: deleting needs a recent sign-in; an older one confirms the password on the login page first. */
    public function testAnOlderSignInConfirmsThePasswordBeforeTheDeletion(): void
    {
        $client = self::createClient();
        [$owner, $importId] = $this->createImportForOwner();
        PasswordLogin::loginUser($client, $owner, Clock::get()->now()->modify('-2 hours -1 second'));
        $crawler = $client->request(Request::METHOD_GET, '/import/'.$importId);

        $client->submit($crawler->filter('#import-delete-modal form')->form());

        self::assertResponseRedirects('/login');
        self::assertNotNull(self::getContainer()->get(ImportRepository::class)->find($importId));
    }

    public function testForeignParticipantCannotDeleteImport(): void
    {
        $client = self::createClient();
        [, $importId] = $this->createImportForOwner();

        $intruder = UserFactory::createOne([
            'username' => 'delete-intruder-'.bin2hex(random_bytes(4)),
            'roles' => ['ROLE_USER', 'ROLE_PARTICIPANT'],
        ]);

        PasswordLogin::loginUser($client, $intruder);
        $client->request(
            Request::METHOD_POST,
            '/import/'.$importId.'/delete',
            ['_token' => $this->csrfToken($client, 'import_delete_'.$importId)],
        );

        self::assertResponseStatusCodeSame(403);
        self::assertNotNull(self::getContainer()->get(ImportRepository::class)->find($importId));
    }

    public function testDeleteRequiresValidCsrfToken(): void
    {
        $client = self::createClient();
        [$owner, $importId] = $this->createImportForOwner();

        PasswordLogin::loginUser($client, $owner);

        $client->request(
            Request::METHOD_POST,
            '/import/'.$importId.'/delete',
            ['_token' => 'invalid-token'],
        );

        self::assertResponseStatusCodeSame(403);
        self::assertNotNull(self::getContainer()->get(ImportRepository::class)->find($importId));
    }

    public function testRunningImportShowsDisabledDeleteButton(): void
    {
        $client = self::createClient();
        [$owner, $importId] = $this->createImportForOwner(ImportStatus::RUNNING);

        PasswordLogin::loginUser($client, $owner);
        $client->request(Request::METHOD_GET, '/import/'.$importId);

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('button.btn-outline-danger[disabled]');
        self::assertSelectorNotExists('#import-delete-modal');
    }

    /**
     * @return array{0: User, 1: int}
     */
    private function createImportForOwner(ImportStatus $status = ImportStatus::COMPLETED): array
    {
        $owner = UserFactory::createOne([
            'username' => 'delete-owner-'.bin2hex(random_bytes(4)),
            'roles' => ['ROLE_USER', 'ROLE_PARTICIPANT'],
        ]);
        $createdBy = UserFactory::createOne();
        $state = StateFactory::createOne();
        $dispatch = DispatchAreaFactory::createOne();
        $hospital = HospitalFactory::createOne([
            'owner' => $owner,
            'createdBy' => $createdBy,
            'state' => $state,
            'dispatchArea' => $dispatch,
        ]);

        $import = ImportFactory::createOne([
            'name' => 'Delete Me Import',
            'hospital' => $hospital,
            'createdBy' => $createdBy,
            'type' => ImportType::ALLOCATION,
            'status' => $status,
            'filePath' => '/tmp/delete-me.csv',
            'fileExtension' => 'csv',
            'fileMimeType' => 'text/csv',
            'fileSize' => 12,
            'rowCount' => 1,
            'rowsPassed' => 1,
            'rowsRejected' => 0,
            'runCount' => 1,
            'runTime' => 100,
        ]);

        return [$owner, (int) $import->getId()];
    }
}
