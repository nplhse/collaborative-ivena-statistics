<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Functional\Controller;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Enum\HospitalPermission;
use App\Allocation\Domain\HospitalPermissionMask;
use App\Allocation\Infrastructure\Factory\HospitalAccessGrantFactory;
use App\Encounter\Domain\Entity\EncounterImport;
use App\Encounter\Domain\Enum\EncounterGrantAction;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Domain\Enum\ImportType;
use App\Tests\Fixtures\Plugin\InpatientStay\TestVisitDimension;
use App\Tests\Support\Encounter\EncounterImportRunner;
use App\Tests\Support\Encounter\EncounterTestFixtures;
use App\Tests\Support\Encounter\TestVisitFileBuilder;
use App\User\Application\Terms\TermsVersion;
use App\User\Domain\Entity\TermsAcceptance;
use App\User\Domain\Entity\User;
use App\User\Domain\Enum\TermsAcceptanceKind;
use App\User\Domain\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\DomCrawler\Field\FileFormField;
use Symfony\Component\DomCrawler\Form;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Encounter uploads with the generic import form (#1048, ADR 028): who is offered the type, what an upload
 * stores and when it is refused. The detail and admin pages are tested in EncounterImportDetailPageTest, the
 * list and the actions in EncounterImportControllerTest.
 *
 * Moved/covered:
 * - detail page after the upload (inserted count, no rejected/duplicate counts, no confirmation) →
 *   EncounterImportDetailPageTest::testDetailPageShowsTheInsertedCountButNoRunDetails and
 *   ::testDetailPageShowsCodesButNoCellValues (arranged import);
 * - admin backend fields of an upload with terms version (who, when, data protection, terms) →
 *   EncounterImportDetailPageTest::testAdminBackendShowsTheUploadConfirmation;
 * - the import page of an administrator does not show "Upload confirmed by" →
 *   EncounterImportDetailPageTest::testDetailPageShowsCodesButNoCellValues (admin case).
 */
#[ResetDatabase]
final class EncounterImportUploadTest extends WebTestCase
{
    use ClockSensitiveTrait;
    use EncounterImportRunner;
    use EncounterTestFixtures;
    use Factories;

    private KernelBrowser $client;

    private Hospital $hospital;

    private User $uploader;

    /** @var list<string> */
    private array $uploads = [];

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
        $filesystem = new Filesystem();
        $filesystem->remove($this->uploads);
        // Files the form stored; an import without a path must not remove the project directory (#1881).
        foreach ($this->entityManager()->getRepository(Import::class)->findAll() as $import) {
            $filePath = $import->getFilePath();
            if (null !== $filePath && str_starts_with($filePath, 'var/imports/')) {
                $filesystem->remove($this->projectDir().'/'.$filePath);
            }
        }

        parent::tearDown();
    }

    public function testFormOffersTheToolLinkAndEncounterFields(): void
    {
        $this->client->loginUser($this->uploader);

        $crawler = $this->client->request(Request::METHOD_GET, '/import/new');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('select[name="import_create[type]"]', 'Encounter data (beta)');
        self::assertSelectorExists('[data-test="import-type-extension-fields"] a[href="/tools/data-prep"]');
        // The encounter fields are shown only while the encounter type is selected (import-type-fields controller).
        self::assertSelectorExists('[data-test="import-type-extension-fields"][data-import-type-fields-target="section"]');
        $encounterOption = $crawler->filter('select[name="import_create[type]"] option')
            ->reduce(static fn ($option): bool => str_contains($option->text(), 'Encounter data'))
            ->attr('value');
        self::assertSame(json_encode([$encounterOption]), $crawler->filter('form[name="import_create"]')->attr('data-import-type-fields-types-value'));
        self::assertCount(1, $crawler->filter('select[name="import_create[hospital]"] option[value="'.$this->hospital->getId().'"]'));
        // Every schema with a field contract and a handler, ordered by schema and labelled by it (ADR 037). The test
        // environment registers `inpatient_stay` and `test_visit` (test bundle) and `probe`, next to the installed plugins.
        $labels = [];
        $crawler->filter('select[name="import_create[encounterSchema]"] option')->each(static function ($option) use (&$labels): void {
            $labels[(string) $option->attr('value')] = trim($option->text());
        });
        $sorted = array_keys($labels);
        sort($sorted);
        self::assertSame($sorted, array_keys($labels));
        self::assertSame(
            ['inpatient_stay' => 'Inpatient stays (test)', 'probe' => 'Probe records (test)', 'test_visit' => 'Visits (test)'],
            array_intersect_key($labels, array_flip(['inpatient_stay', 'probe', 'test_visit'])),
        );
    }

    public function testUploadStoresTheImportRunsItAndRedirectsToTheProcessingPage(): void
    {
        $this->submitUpload('October visits', TestVisitFileBuilder::create()->visit('a', '2026-10-01T08:15')->visit('b', '2026-10-01T09:15')->build());

        $import = $this->importNamed('October visits');
        self::assertResponseRedirects('/import/'.$import->getId().'/processing');
        self::assertSame(ImportType::ENCOUNTER, $import->getType());
        self::assertSame(ImportStatus::COMPLETED, $import->getStatus());
        self::assertSame(2, $this->encounterImportOf((int) $import->getId())->getInserted());
    }

    public function testUploadStoresTheConfirmationOfTheUploader(): void
    {
        self::mockTime('2026-12-02 09:30:00');

        $this->submitUpload('October visits', TestVisitFileBuilder::create()->visit('a', '2026-10-01T08:15')->build());

        $encounterImport = $this->encounterImportOf((int) $this->importNamed('October visits')->getId());
        self::assertSame($this->uploader->getId(), $encounterImport->getConfirmedBy()?->getId());
        self::assertEquals(new \DateTimeImmutable('2026-12-02 09:30:00'), $encounterImport->getConfirmedAt());
        // One checkbox covers the tool, the identifiers and the data protection agreement (#1563).
        self::assertTrue($encounterImport->isDataProtectionConfirmed());
        self::assertNull($encounterImport->getTermsVersion(), 'no terms version configured in test');
        self::assertSame(1, $encounterImport->getKeyGeneration());
    }

    public function testUploadStoresTheTermsVersionInForce(): void
    {
        // The replaced service lives in the kernel; the form page and the submit are two requests.
        $this->client->disableReboot();
        self::getContainer()->set(TermsVersion::class, new TermsVersion('2026-12'));
        // With a version configured, the login prompt asks first (ADR 043); the uploader accepted already.
        $this->entityManager()->persist(new TermsAcceptance($this->uploader, TermsAcceptanceKind::Terms, '2026-12', 'en', null));
        $this->entityManager()->flush();

        $this->submitUpload('December visits', TestVisitFileBuilder::create()->visit('a', '2026-10-01T08:15')->build());

        self::assertSame('2026-12', $this->encounterImportOf((int) $this->importNamed('December visits')->getId())->getTermsVersion());
    }

    public function testUploadAuditsTheConfirmation(): void
    {
        $this->submitUpload('October visits', TestVisitFileBuilder::create()->visit('a', '2026-10-01T08:15')->build());

        $audit = $this->connection()->fetchOne(
            "SELECT metadata FROM audit_log WHERE entity_class = ? AND action = 'create'",
            [EncounterImport::class],
        );
        self::assertIsString($audit, 'The confirmation is audited.');
        self::assertStringContainsString('import.created', $audit);
    }

    public function testUploadWithoutConfirmationIsRefused(): void
    {
        $this->submitUpload('Unconfirmed', TestVisitFileBuilder::create()->visit('a', '2026-10-01T08:15')->build(), confirm: false);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#import_create_encounterConfirmation_error1', 'Confirm that the file comes from the data preparation tool');
        self::assertCount(0, $this->entityManager()->getRepository(Import::class)->findAll());
    }

    public function testUploadIsRefusedWhileTheKeyChangeIsInProgress(): void
    {
        $this->connection()->executeStatement(
            "INSERT INTO encounter_key_state (hospital_id, key_change_in_progress, created_at) VALUES (?, true, '2026-11-01 10:00:00')",
            [$this->hospital->getId()],
        );

        $this->submitUpload('During key change', TestVisitFileBuilder::create()->visit('a', '2026-10-01T08:15')->build());

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#import_create_hospital_error1', 'A key change is in progress for this hospital.');
        self::assertCount(0, $this->entityManager()->getRepository(Import::class)->findAll());
    }

    public function testHospitalMemberWithoutUploadGrantIsNotOfferedEncounterUploads(): void
    {
        $viewer = $this->user();
        $this->hospitalGrant($this->hospital, $viewer);
        $this->encounterGrant($this->hospital, $viewer, [EncounterGrantAction::ViewCases]);
        $this->client->loginUser($viewer);

        $this->client->request(Request::METHOD_GET, '/import/new');

        // Without an upload right for any type the form is not offered at all (#1351).
        self::assertResponseRedirects('/import');
    }

    public function testUploaderWithoutImportPermissionIsOfferedOnlyEncounterUploads(): void
    {
        $this->client->loginUser($this->uploader);

        $crawler = $this->client->request(Request::METHOD_GET, '/import/new');

        self::assertResponseIsSuccessful();
        $types = $crawler->filter('select[name="import_create[type]"] option');
        self::assertSame([ImportType::ENCOUNTER->value], $types->each(static fn ($option): string => (string) $option->attr('data-import-type')));
        self::assertSame(
            json_encode([ImportType::ENCOUNTER->value]),
            $crawler->filter('select[name="import_create[hospital]"] option[value="'.$this->hospital->getId().'"]')->attr('data-import-types'),
        );
    }

    public function testAHospitalWithOnlyTheImportPermissionIsOfferedWithoutTheEncounterType(): void
    {
        $importOnly = $this->hospitalWithOnlyTheImportPermission();
        $this->client->loginUser($this->uploader);

        $crawler = $this->client->request(Request::METHOD_GET, '/import/new');

        self::assertSame(
            json_encode([ImportType::ALLOCATION->value, ImportType::CLOSURE->value]),
            $crawler->filter('select[name="import_create[hospital]"] option[value="'.$importOnly->getId().'"]')->attr('data-import-types'),
        );
    }

    public function testEncounterUploadToAHospitalWithOnlyTheImportPermissionIsRejected(): void
    {
        $importOnly = $this->hospitalWithOnlyTheImportPermission();

        $this->submitUpload('Wrong hospital', TestVisitFileBuilder::create()->visit('a', '2026-10-01T08:15')->build(), hospital: $importOnly);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#import_create_hospital_error1', 'You may not upload this import type for this hospital.');
        self::assertCount(0, $this->entityManager()->getRepository(Import::class)->findAll());
    }

    /**
     * Opens the form as the uploader and submits it (one act: the form page belongs to the submit).
     */
    private function submitUpload(string $name, string $content, bool $confirm = true, ?Hospital $hospital = null): void
    {
        $this->client->loginUser($this->uploader);
        $crawler = $this->client->request(Request::METHOD_GET, '/import/new');
        $form = $crawler->filter('form[name="import_create"]')->form();
        $form['import_create[name]'] = $name;
        $form['import_create[hospital]'] = (string) ($hospital ?? $this->hospital)->getId();
        $form['import_create[type]'] = $crawler->filter('select[name="import_create[type]"] option')
            ->reduce(static fn ($option): bool => str_contains($option->text(), 'Encounter data'))
            ->attr('value') ?? '';
        $form['import_create[encounterSchema]'] = TestVisitDimension::SCHEMA;
        if ($confirm) {
            $this->checkbox($form, 'import_create[encounterConfirmation]')->tick();
        }
        // Every uploader here is new, so the first upload confirms the authority to upload (#1565).
        $this->checkbox($form, 'import_create[uploadAuthority]')->tick();
        $this->fileField($form, 'import_create[file]')->upload($this->file($content));

        $this->client->submit($form);
    }

    private function hospitalWithOnlyTheImportPermission(): Hospital
    {
        $importOnly = $this->hospital($this->user());
        HospitalAccessGrantFactory::createOne([
            'hospital' => $importOnly,
            'user' => $this->uploader,
            'permissions' => HospitalPermissionMask::fromPermissions([HospitalPermission::View, HospitalPermission::Import]),
            'createdBy' => $importOnly->getOwner(),
        ]);

        return $importOnly;
    }

    private function importNamed(string $name): Import
    {
        $import = $this->entityManager()->getRepository(Import::class)->findOneBy(['name' => $name]);
        self::assertInstanceOf(Import::class, $import);

        return $import;
    }

    private function checkbox(Form $form, string $name): ChoiceFormField
    {
        $field = $form[$name];
        self::assertInstanceOf(ChoiceFormField::class, $field);

        return $field;
    }

    private function fileField(Form $form, string $name): FileFormField
    {
        $field = $form[$name];
        self::assertInstanceOf(FileFormField::class, $field);

        return $field;
    }

    private function file(string $content): string
    {
        $path = sys_get_temp_dir().'/encounter-upload-'.bin2hex(random_bytes(6)).'.csv';
        file_put_contents($path, $content);
        $this->uploads[] = $path;

        return $path;
    }
}
