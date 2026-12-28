<?php

declare(strict_types=1);

namespace App\Tests\Import\Functional\Controller;

use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Domain\Enum\ImportType;
use App\Import\Domain\ValueObject\ImportDataCoverage;
use App\Import\Domain\ValueObject\ImportFileFormatProfile;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Tests\Support\Content\HelpPages;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class ShowImportControllerTest extends WebTestCase
{
    public function testShowDisplaysImportDetails(): void
    {
        $client = self::createClient();
        [$owner, $importId, $name, $hospitalName] = $this->createImportWithRelations();

        $client->loginUser($owner);
        $client->request(Request::METHOD_GET, \sprintf('/import/%d', $importId));

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', '#'.$importId);
        self::assertSelectorTextContains('body', $name);
        self::assertSelectorTextContains('body', $hospitalName);
        self::assertSelectorTextContains('.datagrid', 'CSV');
        self::assertSelectorTextContains('.datagrid', 'Mime Type');
        self::assertSelectorTextContains('.datagrid', 'KB');
        self::assertSelectorTextSame('[data-testid="import-status-badge"]', 'Pending');
        $statusField = $client->getCrawler()->filter('.datagrid-item')
            ->reduce(static fn ($item): bool => 'Status' === trim($item->filter('.datagrid-title')->text()));
        self::assertSame('Pending', trim($statusField->filter('.datagrid-content')->text()), 'Header badge and status field show the same label.');
        self::assertSelectorTextContains('body', 'Allocations');
        self::assertSelectorTextContains('#import-imported-records', '4 Allocations imported');
        self::assertSelectorTextContains('body', 'Deduplicated rows (total)');
        self::assertSelectorTextContains('body', '0 ms');
        self::assertSelectorTextContains('body', '1');
        self::assertSelectorTextContains('body', 'All allocations, projections, and related data will be removed.');
        self::assertSelectorTextContains('[data-testid="import-data-coverage-fallback"]', 'calculated once the import has finished');

        $allocationHref = $client->getCrawler()->filter('a[href*="/explore/allocation"]')->attr('href');
        $mciHref = $client->getCrawler()->filter('a[href*="/explore/mci_case"]')->attr('href');
        self::assertIsString($allocationHref);
        self::assertIsString($mciHref);
        self::assertStringContainsString('importId='.$importId, $allocationHref);
        self::assertStringContainsString('importId='.$importId, $mciHref);
    }

    /**
     * @return iterable<string, array{ImportStatus, string}>
     */
    public static function helpLinks(): iterable
    {
        yield 'completed import' => [ImportStatus::COMPLETED, '/help/import-status'];
        yield 'partial import' => [ImportStatus::PARTIAL, '/help/rejected-rows'];
    }

    #[DataProvider('helpLinks')]
    public function testHelpLinkPointsToTheArticleForTheStatus(ImportStatus $status, string $expectedHref): void
    {
        $client = self::createClient();
        $this->createHelpArticles();
        [$owner, $importId] = $this->createImportWithRelations(status: $status);

        $client->loginUser($owner);
        $client->request(Request::METHOD_GET, \sprintf('/import/%d', $importId));

        self::assertResponseIsSuccessful();
        self::assertSelectorExists(\sprintf('[data-testid="help-link"][href="%s"]', $expectedHref));
    }

    public function testClosureImportHidesAllocationLinks(): void
    {
        $client = self::createClient();
        [$owner, $importId, , , $hospitalId] = $this->createImportWithRelations(
            ImportType::CLOSURE,
            ['ROLE_USER', 'ROLE_PARTICIPANT'],
            382,
            'Closure upload',
        );
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->find(Import::class, $importId)?->applyFormatProfile(new ImportFileFormatProfile('UTF-8', false, ['crlf' => 0, 'lf' => 0, 'cr' => 0], 0, 0, 0, 382, 0, 1, 1, null, 13, 0, [], 0, 43));
        $em->flush();

        $client->loginUser($owner);
        $client->request(Request::METHOD_GET, \sprintf('/import/%d', $importId));

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Closure list');
        self::assertSelectorTextContains('#import-imported-records', '382 Closures imported');
        self::assertSelectorTextSame('#import-repaired-records', '43');
        self::assertSelectorTextNotContains('body', 'Deduplicated');
        self::assertSelectorTextContains('body', 'All closure intervals and related data will be removed.');
        self::assertSelectorNotExists('a[href*="/explore/allocation"]');
        self::assertSelectorNotExists('a[href*="/explore/mci_case"]');

        $analyticsHref = $client->getCrawler()->filter('a[href*="/statistics/closure-analytics"]')->attr('href');
        self::assertIsString($analyticsHref);
        self::assertStringContainsString('closureHospitals', $analyticsHref);
        self::assertStringContainsString((string) $hospitalId, $analyticsHref);
    }

    /**
     * Values, gaps and the calendar are covered by ImportCoverageViewFactoryTest; this checks that the block renders.
     */
    public function testCompletedImportShowsTheCoverageBlock(): void
    {
        $client = self::createClient();
        [$owner, $importId] = $this->createImportWithRelations(
            status: ImportStatus::COMPLETED,
            coverage: new ImportDataCoverage(
                10,
                new \DateTimeImmutable('2026-09-01 00:05:00'),
                new \DateTimeImmutable('2026-09-07 23:55:00'),
                ['2026-09-01' => 4, '2026-09-02' => 3, '2026-09-05' => 2, '2026-09-07' => 1],
            ),
        );

        $client->loginUser($owner);
        $client->request(Request::METHOD_GET, \sprintf('/import/%d', $importId));

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-testid="import-data-coverage-period"]', '01.09.2026 – 07.09.2026');
        self::assertSelectorTextContains('[data-testid="import-data-coverage-days"]', '4 of 7 days');
        self::assertCount(2, $client->getCrawler()->filter('[data-testid="coverage-gap"]'));
        self::assertSelectorExists('[data-testid="import-data-coverage-heatmap"]');
        self::assertSelectorExists('.import-coverage-calendar [title="03.09.2026: no records"]');
        self::assertSelectorNotExists('[data-testid="import-data-coverage-fallback"]');
    }

    public function testImportWithRemovedRawDataSaysWhenAndWhy(): void
    {
        $client = self::createClient();
        [$owner, $importId] = $this->createImportWithRelations(status: ImportStatus::COMPLETED);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $import = $em->find(Import::class, $importId);
        self::assertInstanceOf(Import::class, $import);
        $import->markRawDataRemoved(new \DateTimeImmutable('2028-03-01 04:45:00'), ['reasons' => [], 'values' => []]);
        $em->flush();

        $client->loginUser($owner);
        $client->request(Request::METHOD_GET, \sprintf('/import/%d', $importId));

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-testid="import-raw-data-removed"]', 'Source file and rejected rows removed on Mar 1, 2028 (kept for 12 months).');
        self::assertSelectorNotExists('[data-testid="import-source-file-missing"]');
    }

    public function testForeignImportIsNotAccessible(): void
    {
        $client = self::createClient();

        $owner = UserFactory::createOne([
            'username' => 'owner-'.bin2hex(random_bytes(4)),
            'roles' => ['ROLE_USER', 'ROLE_PARTICIPANT'],
        ]);
        $intruder = UserFactory::createOne([
            'username' => 'intruder-'.bin2hex(random_bytes(4)),
            'roles' => ['ROLE_USER', 'ROLE_PARTICIPANT'],
        ]);
        $createdBy = UserFactory::createOne(['username' => 'creator-'.bin2hex(random_bytes(4))]);
        $state = StateFactory::createOne();
        $dispatch = DispatchAreaFactory::createOne();

        $hospital = HospitalFactory::createOne([
            'owner' => $owner,
            'createdBy' => $createdBy,
            'state' => $state,
            'dispatchArea' => $dispatch,
        ]);

        $import = ImportFactory::createOne([
            'name' => 'Protected Import',
            'hospital' => $hospital,
            'type' => ImportType::ALLOCATION,
            'status' => ImportStatus::PENDING,
            'filePath' => '/tmp/protected.csv',
            'fileExtension' => 'csv',
            'fileMimeType' => 'text/csv',
            'fileSize' => 12,
            'rowCount' => 5,
            'rowsPassed' => 4,
            'rowsRejected' => 1,
            'runCount' => 0,
            'runTime' => 0,
            'createdBy' => $createdBy,
        ]);

        $client->loginUser($intruder);
        $client->request(Request::METHOD_GET, \sprintf('/import/%d', $import->getId()));

        self::assertResponseStatusCodeSame(403);
    }

    private function createHelpArticles(): void
    {
        $root = HelpPages::root();
        HelpPages::article($root, 'Import status', '/help/import-status', '<p>Text</p>', 0, ['helpKey' => 'import.status']);
        HelpPages::article($root, 'Rejected rows', '/help/rejected-rows', '<p>Text</p>', 1, ['helpKey' => 'import.rejects']);
    }

    /**
     * @param list<string> $roles
     *
     * @return array{0: User, 1: int, 2: string, 3: string, 4: int}
     */
    private function createImportWithRelations(
        ImportType $type = ImportType::ALLOCATION,
        array $roles = ['ROLE_USER', 'ROLE_PARTICIPANT'],
        int $rowsPassed = 4,
        string $name = 'Test Allocations',
        ImportStatus $status = ImportStatus::PENDING,
        ?ImportDataCoverage $coverage = null,
    ): array {
        $owner = UserFactory::createOne([
            'username' => 'owner-user',
            'roles' => $roles,
        ]);
        $createdBy = UserFactory::createOne(['username' => 'area-user']);
        $state = StateFactory::createOne(['name' => 'Hessen']);
        $dispatch = DispatchAreaFactory::createOne(['name' => 'Dispatch Area']);

        $hospital = HospitalFactory::createOne([
            'name' => 'St. Test Hospital',
            'owner' => $owner,
            'createdBy' => $createdBy,
            'state' => $state,
            'dispatchArea' => $dispatch,
        ]);

        $hospitalName = $hospital->getName();
        $hospitalId = $hospital->getId();
        self::assertNotNull($hospitalId);
        $target = 'dummy/path';

        /** @var EntityManagerInterface $em */
        $em = self::getContainer()->get(EntityManagerInterface::class);

        /** @var User $freshOwner */
        $freshOwner = $em->getRepository(User::class)->find($owner->getId());
        self::assertNotNull($freshOwner);

        $import = new Import()
            ->setName($name)
            ->setHospital($hospital)
            ->setCreatedBy($freshOwner)
            ->setType($type)
            ->setStatus($status)
            ->setFilePath($target)
            ->setFileExtension('csv')
            ->setFileMimeType('text/csv')
            ->setFileSize(\filesize($target) ?: 0)
            ->setFileChecksum('abc123checksum')
            ->setRunCount(0)
            ->setRunTime(0)
            ->setRowCount(5)
            ->setRowsPassed($rowsPassed)
            ->setRowsRejected(1);
        $import->applyDataCoverage($coverage);

        $em->persist($import);
        $em->flush();

        return [$freshOwner, (int) $import->getId(), $name, $hospitalName, $hospitalId];
    }

    #[DataProvider('pathsWithoutAnImport')]
    public function testAnIdThatCannotExistIsNotFound(string $path): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]));

        $client->request(Request::METHOD_GET, $path);

        self::assertResponseStatusCodeSame(404);
    }

    /** @return iterable<string, array{string}> */
    public static function pathsWithoutAnImport(): iterable
    {
        yield 'above the range of the database' => ['/import/99999999999'];
        yield 'no number' => ['/import/abc'];
    }
}
