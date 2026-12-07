<?php

declare(strict_types=1);

namespace App\Tests\Import\Functional\Controller;

use App\Allocation\Domain\Enum\HospitalPermission;
use App\Allocation\Domain\HospitalPermissionMask;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalAccessGrantFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Application\Service\ImportSourceDownloadAuditLogger;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Domain\Enum\ImportType;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Shared\Infrastructure\Audit\Entity\AuditEntry;
use App\Tests\Support\Import\TestImportStorage;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Download of the original file of an import. Who may download it is covered by `ImportVoterTest` (DOWNLOAD_SOURCE),
 * the response by `ImportSourceFileDownloadServiceTest` and the audit entry by `ImportSourceDownloadAuditLoggerTest`.
 */
#[ResetDatabase]
final class DownloadImportSourceFileControllerTest extends WebTestCase
{
    use Factories;

    private const string CONTENT = "col1;col2\nvalue1;value2\n";

    /** @var list<string> */
    private array $writtenFiles = [];

    #[\Override]
    protected function tearDown(): void
    {
        new Filesystem()->remove($this->writtenFiles);
        $this->writtenFiles = [];

        parent::tearDown();
    }

    /**
     * @param \Closure(User): User $downloader
     */
    #[DataProvider('usersAllowedToDownload')]
    public function testTheSourceFileIsDownloadedAndTheDownloadIsAudited(\Closure $downloader): void
    {
        $client = self::createClient();
        [$owner, $import, $relativePath] = $this->import();
        $this->writeSourceFile($relativePath);
        $user = $downloader($owner);
        $client->loginUser($user);

        $client->request(Request::METHOD_GET, '/import/'.$import->getId().'/source-file');

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('attachment', (string) $client->getResponse()->headers->get('Content-Disposition'));
        self::assertStringContainsString('Test Allocations.csv', (string) $client->getResponse()->headers->get('Content-Disposition'));
        self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'), 'Cache-Control: no-store (#1814)');
        self::assertSame(\strlen(self::CONTENT), (int) $client->getResponse()->headers->get('Content-Length'));
        self::assertSame(self::CONTENT, file_get_contents($this->absolutePath($relativePath)), 'The stored file stays.');

        $auditEntry = $this->findLatestDownloadAudit($import);
        self::assertNotNull($auditEntry);
        self::assertSame($user->getId(), $auditEntry->getActor()?->getId());
        self::assertSame(Import::class, $auditEntry->getEntityClass());
        self::assertSame(ImportSourceDownloadAuditLogger::INTENT, $auditEntry->getMetadata()['intent'] ?? null);
        self::assertSame($import->getId(), $auditEntry->getMetadata()['import_id'] ?? null);
    }

    /**
     * @return iterable<string, array{\Closure(User): User}>
     */
    public static function usersAllowedToDownload(): iterable
    {
        yield 'administrator' => [static fn (User $owner): User => UserFactory::new()->asAdmin()->create()];
        yield 'owner of the hospital' => [static fn (User $owner): User => $owner];
    }

    /**
     * One check that the route asks the voter; the other denied users are covered by `ImportVoterTest`.
     */
    public function testCreatorWithImportGrantButWithoutOwnerRoleCannotDownloadSourceFile(): void
    {
        $client = self::createClient();
        [$owner, $import, $relativePath, $creator] = $this->import();
        $this->writeSourceFile($relativePath);
        $this->grantImport($import, $creator, $owner);
        $client->loginUser($creator);

        $client->request(Request::METHOD_GET, '/import/'.$import->getId().'/source-file');

        self::assertResponseStatusCodeSame(403);
        self::assertNull($this->findLatestDownloadAudit($import));
    }

    /**
     * @param \Closure(User): User $downloader
     */
    #[DataProvider('usersAllowedToDownload')]
    public function testMissingSourceFileRedirectsToTheImportWithAMessage(\Closure $downloader): void
    {
        $client = self::createClient();
        [$owner, $import] = $this->import();
        $client->loginUser($downloader($owner));

        $client->request(Request::METHOD_GET, '/import/'.$import->getId().'/source-file');

        self::assertResponseRedirects('/import/'.$import->getId());
        $client->followRedirect();
        self::assertSelectorTextContains('.alert', 'The original file of this import is no longer stored.');
        self::assertNull($this->findLatestDownloadAudit($import));
    }

    /**
     * @param \Closure(User): User $downloader
     */
    #[DataProvider('usersAllowedToDownload')]
    public function testShowPageOffersTheDownload(\Closure $downloader): void
    {
        $client = self::createClient();
        [$owner, $import, $relativePath] = $this->import();
        $this->writeSourceFile($relativePath);
        $client->loginUser($downloader($owner));

        $client->request(Request::METHOD_GET, '/import/'.$import->getId());

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('a[href="/import/'.$import->getId().'/source-file"]', 'Download original file');
        self::assertSelectorNotExists('[data-testid="import-source-file-missing"]');
    }

    public function testShowPageSaysTheFileIsGoneInsteadOfOfferingTheDownload(): void
    {
        $client = self::createClient();
        [$owner, $import] = $this->import();
        $client->loginUser($owner);

        $client->request(Request::METHOD_GET, '/import/'.$import->getId());

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('a[href="/import/'.$import->getId().'/source-file"]');
        self::assertSelectorTextContains('[data-testid="import-source-file-missing"]', 'The original file of this import is no longer stored.');
    }

    public function testShowPageHidesDownloadLinkForCreatorWithImportGrant(): void
    {
        $client = self::createClient();
        [$owner, $import, $relativePath, $creator] = $this->import();
        $this->writeSourceFile($relativePath);
        $this->grantImport($import, $creator, $owner);
        $client->loginUser($creator);

        $client->request(Request::METHOD_GET, '/import/'.$import->getId());

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('a[href="/import/'.$import->getId().'/source-file"]');
        self::assertSelectorNotExists('[data-testid="import-source-file-missing"]');
    }

    /**
     * An import of the owner's hospital, created by another participant. Its source file is not written yet.
     *
     * @return array{0: User, 1: Import, 2: string, 3: User} owner, import, stored path, creator
     */
    private function import(): array
    {
        $owner = UserFactory::createOne(['username' => 'owner-'.bin2hex(random_bytes(4)), 'roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $creator = UserFactory::createOne(['username' => 'creator-'.bin2hex(random_bytes(4)), 'roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $hospital = HospitalFactory::createOne([
            'owner' => $owner,
            'createdBy' => $creator,
            'state' => StateFactory::createOne(),
            'dispatchArea' => DispatchAreaFactory::createOne(),
        ]);
        $relativePath = TestImportStorage::storedPath(self::getContainer(), 'functional/'.bin2hex(random_bytes(4)).'.csv');

        $import = ImportFactory::createOne([
            'name' => 'Test Allocations',
            'hospital' => $hospital,
            'createdBy' => $creator,
            'type' => ImportType::ALLOCATION,
            'status' => ImportStatus::PENDING,
            'filePath' => $relativePath,
            'fileExtension' => 'csv',
            'fileMimeType' => 'text/csv',
            'fileSize' => \strlen(self::CONTENT),
            'rowCount' => 1,
            'rowsPassed' => 1,
            'rowsRejected' => 0,
            'runCount' => 0,
            'runTime' => 0,
        ]);

        return [$owner, $import, $relativePath, $creator];
    }

    private function writeSourceFile(string $relativePath): void
    {
        $absolutePath = $this->absolutePath($relativePath);
        new Filesystem()->dumpFile($absolutePath, self::CONTENT);
        $this->writtenFiles[] = $absolutePath;
    }

    private function grantImport(Import $import, User $user, User $owner): void
    {
        HospitalAccessGrantFactory::createOne([
            'hospital' => $import->getHospital(),
            'user' => $user,
            'permissions' => HospitalPermissionMask::fromPermissions([HospitalPermission::Import]),
            'createdBy' => $owner,
        ]);
    }

    private function absolutePath(string $relativePath): string
    {
        return Path::join((string) self::getContainer()->getParameter('kernel.project_dir'), $relativePath);
    }

    private function findLatestDownloadAudit(Import $import): ?AuditEntry
    {
        return self::getContainer()->get(EntityManagerInterface::class)->getRepository(AuditEntry::class)->findOneBy(
            [
                'action' => ImportSourceDownloadAuditLogger::ACTION,
                'entityClass' => Import::class,
                'entityId' => (string) $import->getId(),
            ],
            ['id' => 'DESC'],
        );
    }
}
