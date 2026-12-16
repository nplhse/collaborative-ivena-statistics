<?php

declare(strict_types=1);

namespace App\Tests\Admin\Functional\Controller;

use App\Admin\UI\Http\Controller\Import\ImportCrudController;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Entity\ImportBatchRun;
use App\Import\Domain\Entity\ImportBatchRunItem;
use App\Import\Domain\Enum\ImportBatchRunItemStatus;
use App\Import\Domain\Enum\ImportBatchRunStatus;
use App\Import\Domain\Enum\ImportExportPeriodSource;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Domain\Enum\ImportType;
use App\Import\Domain\ValueObject\ImportFileFormatProfile;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Import\Infrastructure\Repository\ImportRepository;
use App\Tests\Support\Import\RefusingImportDataRemover;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

#[ResetDatabase]
final class ImportCrudControllerTest extends WebTestCase
{
    use Factories;

    protected function tearDown(): void
    {
        RefusingImportDataRemover::reset();
        parent::tearDown();
    }

    public function testDeleteEntityRemovesImportViaDeletionService(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $owner = UserFactory::createOne();
        $state = StateFactory::createOne();
        $dispatch = DispatchAreaFactory::createOne();
        $hospital = HospitalFactory::createOne([
            'owner' => $owner,
            'state' => $state,
            'dispatchArea' => $dispatch,
        ]);

        $import = ImportFactory::createOne([
            'name' => 'Admin Delete Import',
            'hospital' => $hospital,
            'createdBy' => $owner,
            'type' => ImportType::ALLOCATION,
            'status' => ImportStatus::COMPLETED,
            'filePath' => '/tmp/admin-delete.csv',
        ]);

        $importId = (int) $import->getId();
        $em = $container->get(EntityManagerInterface::class);
        $entity = $em->find(Import::class, $importId);
        self::assertInstanceOf(Import::class, $entity);

        $controller = $container->get(ImportCrudController::class);
        $controller->deleteEntity($em, $entity);

        self::assertNull($container->get(ImportRepository::class)->find($importId));
    }

    /**
     * #2037: a data remover refuses the deletion; the administration shows the reason and keeps the import.
     */
    public function testARefusedDeletionKeepsTheImportAndShowsTheReason(): void
    {
        $client = $this->createAdminClient();
        $importId = (int) $this->importOfAnOwner()->getId();
        RefusingImportDataRemover::refuse($importId);
        $token = (string) $client->request(Request::METHOD_GET, '/admin/import')
            ->filter('#action-confirmation-form input[name="token"]')->attr('value');

        $client->request(Request::METHOD_POST, '/admin/import/'.$importId.'/delete', ['token' => $token]);

        self::assertResponseRedirects();
        $client->followRedirect();
        self::assertSelectorTextContains('.alert-danger', RefusingImportDataRemover::REASON);
        self::assertSame($importId, $this->storedImport($importId)->getId());
    }

    public function testImportIndexDoesNotOfferNewAction(): void
    {
        $client = $this->createAdminClient();

        $crawler = $client->request(Request::METHOD_GET, '/admin/import');

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('a.action-new'));
    }

    public function testTheNewFormIsForbidden(): void
    {
        $client = $this->createAdminClient();

        $client->request(Request::METHOD_GET, '/admin/import/new');

        self::assertResponseStatusCodeSame(403);
    }

    public function testImportIndexShowsTheStatusAsColouredDotAndTheTypeAsPlainBadge(): void
    {
        $client = $this->createAdminClient();
        $hospital = HospitalFactory::createOne();
        ImportFactory::createOne(['hospital' => $hospital, 'name' => 'Failed run', 'type' => ImportType::ALLOCATION, 'status' => ImportStatus::FAILED, 'rowCount' => 0, 'rowsRejected' => 0]);
        ImportFactory::createOne(['hospital' => $hospital, 'name' => 'Partial run', 'type' => ImportType::ALLOCATION, 'status' => ImportStatus::PARTIAL, 'rowCount' => 100, 'rowsRejected' => 10]);
        ImportFactory::createOne(['hospital' => $hospital, 'name' => 'Completed run', 'type' => ImportType::ALLOCATION, 'status' => ImportStatus::COMPLETED, 'rowCount' => 200, 'rowsRejected' => 2]);

        $crawler = $client->request(Request::METHOD_GET, '/admin/import');

        self::assertResponseIsSuccessful();
        $badges = array_merge(...$crawler->filter('tbody tr')->each(static fn (Crawler $row): array => [
            trim($row->filter('td.field-text')->first()->text()) => [
                (string) $row->filter('.badge')->eq(0)->attr('class'),
                (string) $row->filter('.badge')->eq(1)->attr('class'),
                $row->filter('.badge')->eq(2)->count() > 0 ? (string) $row->filter('.badge')->eq(2)->attr('class').' '.trim($row->filter('.badge')->eq(2)->text()) : null,
            ],
        ]));
        ksort($badges);

        // Status: coloured dot per outcome; type: the default light badge without a variant class;
        // rejection rate (#2661): green up to 1 %, red above 5 %, no badge without rows read.
        self::assertSame([
            'Completed run' => ['badge badge-success badge-variant-dot', 'badge badge-secondary', 'badge badge-success 1.0 %'],
            'Failed run' => ['badge badge-danger badge-variant-dot', 'badge badge-secondary', null],
            'Partial run' => ['badge badge-warning badge-variant-dot', 'badge badge-secondary', 'badge badge-danger 10.0 %'],
        ], $badges);
    }

    public function testImportDetailShowsCreatedByAndTheRelatedActions(): void
    {
        $client = $this->createAdminClient();
        $import = $this->importOfAnOwner();

        $crawler = $client->request(Request::METHOD_GET, '/admin/import/'.$import->getId());

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Created by', $crawler->text());
        self::assertStringContainsString('import-owner', $crawler->text());
        self::assertSelectorExists('a.action-importRejects');
        self::assertSelectorExists('a.action-importBatchItems');
    }

    public function testTheJobRunActionOpensTheJobRunsOfThisImport(): void
    {
        $client = $this->createAdminClient();
        $import = $this->importOfAnOwner();

        $crawler = $client->request(Request::METHOD_GET, '/admin/import/'.$import->getId());

        $jobRuns = $crawler->filter('a.action-importJobRuns');
        self::assertCount(1, $jobRuns);
        $href = urldecode((string) $jobRuns->attr('href'));
        self::assertStringContainsString('/admin/job-run', $href);
        self::assertStringContainsString('filters[importId][value]='.$import->getId(), $href);
    }

    /**
     * #1993: the format profile of the source file in its own fieldset.
     */
    public function testDetailShowsTheFormatProfileOfAClosureImport(): void
    {
        $client = $this->createAdminClient();
        $importId = $this->importWithFormatProfile();

        $crawler = $client->request(Request::METHOD_GET, '/admin/import/'.$importId);

        self::assertResponseIsSuccessful();
        $text = $crawler->text();
        self::assertStringContainsString('File format', $text);
        self::assertStringContainsString('ISO-8859-1 without byte order mark', $text);
        self::assertStringContainsString('Mixed (records ending with CRLF: 4, LF: 1, CR: 0); line breaks inside fields: 6', $text);
        self::assertStringContainsString('Partly quoted (2 of 52 fields)', $text);
        self::assertStringContainsString('4 records, 2 of them over several lines (up to 3 lines); longest: record 3 with 180 bytes', $text);
        self::assertStringContainsString('Grouped: 1 record lists several departments', $text);
        self::assertStringContainsString('13 columns; 1 record with another column count', $text);
        self::assertStringContainsString('gruppen_tag, <b>x</b>', $text, 'Column names are escaped.');
    }

    public function testDetailShowsTheFormatProfileForAGermanAdmin(): void
    {
        $client = $this->createAdminClient('de');
        $importId = $this->importWithFormatProfile();

        $crawler = $client->request(Request::METHOD_GET, '/admin/import/'.$importId);

        self::assertResponseIsSuccessful();
        $text = $crawler->text();
        self::assertStringContainsString('Dateiformat', $text);
        self::assertStringContainsString('Teilweise in Anführungszeichen (2 von 52 Feldern)', $text);
        self::assertStringContainsString('Gruppiert: 1 Datensatz nennt mehrere Abteilungen', $text);
    }

    public function testDetailUsesTheSingularForOneLinePerRecord(): void
    {
        $client = $this->createAdminClient();
        $importId = $this->importWithFormatProfile(0, 1, []);

        $crawler = $client->request(Request::METHOD_GET, '/admin/import/'.$importId);
        self::assertStringContainsString('4 records, 0 of them over several lines (up to 1 line);', $crawler->text());
        self::assertSame('None', trim($crawler->filter('dt:contains("Unknown columns") + dd, th:contains("Unknown columns") + td, .field-label:contains("Unknown columns") ~ *')->last()->text()));
    }

    public function testDetailUsesTheGermanSingularForOneLinePerRecord(): void
    {
        $client = $this->createAdminClient('de');
        $importId = $this->importWithFormatProfile(0, 1);

        $text = $client->request(Request::METHOD_GET, '/admin/import/'.$importId)->text();
        self::assertStringContainsString('4 Datensätze, davon 0 über mehrere Zeilen (bis zu 1 Zeile);', $text);
    }

    public function testDetailSaysWhenNoFormatProfileWasRecorded(): void
    {
        $client = $this->createAdminClient();
        $import = $this->importOfAnOwner();

        $crawler = $client->request(Request::METHOD_GET, '/admin/import/'.$import->getId());

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Not recorded yet; the next run of this import records it', $crawler->text());
        self::assertStringNotContainsString('Unknown columns', $crawler->text());
    }

    public function testTheDetailPageWithTheFormatProfileIsForAdministratorsOnly(): void
    {
        $client = self::createClient();
        $importId = $this->importWithFormatProfile();
        $client->loginUser(UserFactory::createOne(['username' => 'not-an-admin']));

        $client->request(Request::METHOD_GET, '/admin/import/'.$importId);

        self::assertResponseStatusCodeSame(403);
    }

    public function testDetailShowsTheTranslatedExportPeriodSource(): void
    {
        $client = $this->createAdminClient('de');
        $import = ImportFactory::createOne([
            'hospital' => HospitalFactory::createOne(),
            'exportPeriodSource' => ImportExportPeriodSource::MANUAL,
        ]);

        $crawler = $client->request(Request::METHOD_GET, '/admin/import/'.$import->getId());

        self::assertResponseIsSuccessful();
        $values = $crawler->filter('.field-value')->each(static fn (Crawler $node): string => trim($node->text()));
        self::assertSame(['Manuell'], array_values(array_intersect(['Manuell', 'MANUAL'], $values)));
    }

    public function testEditFormOffersTranslatedExportPeriodSources(): void
    {
        $client = $this->createAdminClient('de');
        $import = ImportFactory::createOne(['hospital' => HospitalFactory::createOne()]);

        $crawler = $client->request(Request::METHOD_GET, '/admin/import/'.$import->getId().'/edit');

        self::assertResponseIsSuccessful();
        $options = $crawler->filter('select[name="Import[exportPeriodSource]"] option')
            ->each(static fn (Crawler $node): string => trim($node->text()));
        self::assertSame(['Abgeleitet', 'Manuell'], array_values(array_filter($options)));
    }

    public function testEditFormStoresTheSelectedExportPeriodSource(): void
    {
        $client = $this->createAdminClient();
        $import = ImportFactory::createOne([
            'hospital' => HospitalFactory::createOne(),
            'exportPeriodSource' => ImportExportPeriodSource::MANUAL,
        ]);

        $crawler = $client->request(Request::METHOD_GET, '/admin/import/'.$import->getId().'/edit');
        $form = $crawler->selectButton('Save changes')->form();
        $form['Import[exportPeriodSource]'] = 'derived';
        $client->submit($form);

        self::assertResponseRedirects();
        self::assertSame(ImportExportPeriodSource::DERIVED, $this->storedImport((int) $import->getId())->getExportPeriodSource());
    }

    public function testEditingTheExportPeriodMakesADerivedPeriodManual(): void
    {
        $client = $this->createAdminClient();
        $import = ImportFactory::createOne([
            'hospital' => HospitalFactory::createOne(),
            'exportStartsAt' => new \DateTimeImmutable('2026-10-01 00:00'),
            'exportEndsAt' => new \DateTimeImmutable('2026-10-31 23:59'),
            'exportPeriodSource' => ImportExportPeriodSource::DERIVED,
        ]);
        $form = $client->request(Request::METHOD_GET, '/admin/import/'.$import->getId().'/edit')
            ->selectButton('Save changes')->form();
        $form['Import[exportStartsAt]'] = '2026-09-01T00:00';

        $client->submit($form);

        self::assertResponseRedirects();
        self::assertSame(ImportExportPeriodSource::MANUAL, $this->storedImport((int) $import->getId())->getExportPeriodSource());
    }

    public function testIndexShowsTranslatedStatusAndTypeForAGermanAdmin(): void
    {
        $client = $this->createAdminClient('de');
        ImportFactory::createOne(['hospital' => HospitalFactory::createOne(), 'type' => ImportType::CLOSURE, 'status' => ImportStatus::FAILED]);

        $crawler = $client->request(Request::METHOD_GET, '/admin/import');

        self::assertResponseIsSuccessful();
        $badges = $crawler->filter('tbody tr .badge')->each(static fn (Crawler $node): string => trim($node->text()));
        // Status, type and the rejection rate (#2661) in German number format.
        self::assertSame(['Fehlgeschlagen', 'Schließung', '0,0 %'], $badges);
    }

    public function testDetailShowsTranslatedStatusAndTypeForAGermanAdmin(): void
    {
        $client = $this->createAdminClient('de');
        $import = ImportFactory::createOne(['hospital' => HospitalFactory::createOne(), 'type' => ImportType::ALLOCATION, 'status' => ImportStatus::COMPLETED]);

        $crawler = $client->request(Request::METHOD_GET, '/admin/import/'.$import->getId());

        self::assertResponseIsSuccessful();
        $values = $crawler->filter('.field-value')->each(static fn (Crawler $node): string => trim($node->text()));
        self::assertSame(
            ['Abgeschlossen', 'Zuweisung'],
            array_values(array_intersect(['Abgeschlossen', 'Zuweisung', 'Completed', 'Allocation'], $values)),
        );
    }

    public function testStatusFilterOffersTranslatedChoicesAndMatchesByValue(): void
    {
        $client = $this->createAdminClient('de');
        $hospital = HospitalFactory::createOne();
        ImportFactory::createOne(['hospital' => $hospital, 'name' => 'Failed run', 'status' => ImportStatus::FAILED]);
        ImportFactory::createOne(['hospital' => $hospital, 'name' => 'Completed run', 'status' => ImportStatus::COMPLETED]);

        $crawler = $client->request(Request::METHOD_GET, '/admin/import?filters[status][comparison]=%3D&filters[status][value]=Failed');

        self::assertResponseIsSuccessful();
        $names = $crawler->filter('tbody tr td.field-text')->each(static fn (Crawler $node): string => trim($node->text()));
        self::assertSame(['Failed run'], $names);
    }

    public function testFilterFormOffersTranslatedStatusAndTypeChoices(): void
    {
        $client = $this->createAdminClient('de');

        $crawler = $client->request(Request::METHOD_GET, '/admin/import/render-filters');

        self::assertResponseIsSuccessful();
        $status = $crawler->filter('select[name="filters[status][value]"] option')->each(static fn (Crawler $node): string => trim($node->text()));
        $type = $crawler->filter('select[name="filters[type][value]"] option')->each(static fn (Crawler $node): string => trim($node->text()));
        self::assertSame(['Ausstehend', 'Läuft', 'Abgeschlossen', 'Fehlgeschlagen', 'Abgebrochen', 'Teilweise'], array_values(array_filter($status)));
        self::assertSame(['Zuweisung', 'Schließung', 'Behandlungsdaten'], array_values(array_filter($type)));
    }

    public function testBatchRunIndexShowsTheTranslatedStatusForAGermanAdmin(): void
    {
        $client = $this->createAdminClient('de');
        $run = new ImportBatchRun(['dry_run' => false])->setStatus(ImportBatchRunStatus::Interrupted);
        $this->persistBatchRun($run);

        $crawler = $client->request(Request::METHOD_GET, '/admin/import-batch-run');

        self::assertResponseIsSuccessful();
        self::assertSame('Unterbrochen', trim($crawler->filter('tbody tr .badge')->first()->text()));
    }

    public function testBatchRunItemIndexShowsTheTranslatedStatusForAGermanAdmin(): void
    {
        $client = $this->createAdminClient('de');
        $run = new ImportBatchRun(['dry_run' => false]);
        $item = new ImportBatchRunItem(1, 'Import 1')->setStatus(ImportBatchRunItemStatus::DispatchFailed);
        $run->addItem($item);
        $this->persistBatchRun($run, $item);

        $crawler = $client->request(Request::METHOD_GET, '/admin/import-batch-run-item');

        self::assertResponseIsSuccessful();
        self::assertSame(['Übergabe fehlgeschlagen'], $crawler->filter('tbody tr .badge')->each(static fn (Crawler $node): string => trim($node->text())));
    }

    private function createAdminClient(string $locale = 'en'): KernelBrowser
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::new()->asAdmin()->create(['username' => 'import-admin', 'locale' => $locale]));

        return $client;
    }

    private function importOfAnOwner(): Import
    {
        $owner = UserFactory::createOne(['username' => 'import-owner']);

        return ImportFactory::createOne([
            'name' => 'Admin Detail Import',
            'hospital' => HospitalFactory::createOne(['owner' => $owner]),
            'createdBy' => $owner,
            'type' => ImportType::ALLOCATION,
            'status' => ImportStatus::COMPLETED,
            'filePath' => '/tmp/admin-detail.csv',
        ]);
    }

    /**
     * @param list<string> $unknownColumns
     */
    private function importWithFormatProfile(int $multiLineRecords = 2, int $maxLinesPerRecord = 3, array $unknownColumns = ['gruppen_tag', '<b>x</b>']): int
    {
        $importId = (int) ImportFactory::createOne(['hospital' => HospitalFactory::createOne(), 'type' => ImportType::CLOSURE])->getId();
        $import = $this->storedImport($importId);
        $import->applyFormatProfile(new ImportFileFormatProfile('ISO-8859-1', false, ['crlf' => 4, 'lf' => 1, 'cr' => 0], 6, 2, 50, 4, $multiLineRecords, $maxLinesPerRecord, 180, 3, 13, 1, $unknownColumns, 1));
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        return $importId;
    }

    private function storedImport(int $id): Import
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        $stored = $entityManager->find(Import::class, $id);
        self::assertInstanceOf(Import::class, $stored);

        return $stored;
    }

    private function persistBatchRun(object ...$entities): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        foreach ($entities as $entity) {
            $entityManager->persist($entity);
        }

        $entityManager->flush();
    }
}
