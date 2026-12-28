<?php

declare(strict_types=1);

namespace App\Tests\Import\Functional\Controller;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Infrastructure\Factory\AssignmentFactory;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Allocation\Infrastructure\Factory\InfectionFactory;
use App\Allocation\Infrastructure\Factory\OccasionFactory;
use App\Allocation\Infrastructure\Factory\SecondaryTransportFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Application\Service\FileUploader;
use App\Import\Application\Service\ImportFileSharing;
use App\Import\Application\Service\ImportFileStorage;
use App\Import\Application\Service\ImportHospitalOverride;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Enum\ImportRunTrigger;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Domain\Enum\ImportType;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Import\Infrastructure\Repository\ImportRepository;
use App\Import\Infrastructure\Repository\ImportRunRepository;
use App\Tests\Support\Browser\CookieConsentTestHelper;
use App\Tests\Support\Import\ObservedLockStore;
use App\Tests\Support\RateLimit\DeniesRateLimiter;
use App\User\Domain\Entity\TermsAcceptance;
use App\User\Domain\Entity\User;
use App\User\Domain\Enum\TermsAcceptanceKind;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Lock\LockFactory;
use Zenstruck\Foundry\Attribute\ResetDatabase;

use function Zenstruck\Foundry\Persistence\flush_after;

/**
 * The upload form `/import/new`: access, the form, the upload authority, the options and the background upload.
 * The whole upload of allocations and closures is told by `UploadAllocationsStoryTest` and `UploadClosuresStoryTest`.
 */
#[ResetDatabase]
final class NewImportControllerTest extends WebTestCase
{
    use CookieConsentTestHelper;
    use DeniesRateLimiter;

    private const string SAMPLE_CSV = __DIR__.'/../../Fixtures/allocation_import_sample.csv';

    /** Upload directory that a test made read-only; restored and removed after the test. */
    private ?string $readOnlyUploadBase = null;

    /** @var list<string> tokens of the background uploads of this test; their pending files are removed afterwards */
    private array $uploadTokens = [];

    #[\Override]
    protected function tearDown(): void
    {
        // Uploads are stored like in production; remove the stored files of the imports this test created.
        $storage = self::getContainer()->get(ImportFileStorage::class);
        foreach (self::getContainer()->get(EntityManagerInterface::class)->getRepository(Import::class)->findAll() as $import) {
            $storage->delete($import->getFilePath(), 'test.cleanup', (int) $import->getId());
        }

        // Background uploads that no import used stay pending until the hourly job; remove those of this test.
        foreach ($this->uploadTokens as $token) {
            new Filesystem()->remove(glob($this->pendingDir().'/*/'.$token.'.{upload,json}', \GLOB_BRACE) ?: []);
        }

        if (null !== $this->readOnlyUploadBase) {
            $filesystem = new Filesystem();
            $filesystem->chmod($this->readOnlyUploadBase, 0775, 0000, true);
            $filesystem->remove($this->readOnlyUploadBase);
        }

        parent::tearDown();
    }

    /**
     * Name, hospital and file had no label key, so the German form showed "Name", "Hospital" and "File" (#1412).
     */
    #[DataProvider('formLabelsByLocale')]
    public function testTheFormRendersWithLabelsInTheLanguageOfTheUser(string $locale, string $name, string $hospital, string $file): void
    {
        $client = self::createClient();
        [$owner] = $this->ownerWithHospital(locale: $locale);
        $client->loginUser($owner);

        $client->request(Request::METHOD_GET, '/import/new');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('label[for="import_create_name"]', $name);
        self::assertSelectorTextSame('label[for="import_create_hospital"]', $hospital);
        self::assertSelectorTextSame('label[for="import_create_file"]', $file);
        self::assertSelectorExists('input[name="import_create[name]"]');
        self::assertSelectorExists('select[name="import_create[hospital]"]');
        self::assertSelectorExists('input[type="file"][name="import_create[file]"]');
    }

    /**
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function formLabelsByLocale(): iterable
    {
        yield 'de' => ['de', 'Name', 'Krankenhaus', 'Datei'];
    }

    public function testParticipantWithoutUploadRightIsRedirectedToTheImportList(): void
    {
        $client = self::createClient();
        $this->ownerWithHospital();
        $participant = UserFactory::createOne(['username' => 'no-upload-user', 'roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $client->loginUser($participant);

        $client->request(Request::METHOD_GET, '/import/new');

        self::assertResponseRedirects('/import');
        $client->followRedirect();
        self::assertSelectorTextContains('.messages', 'You cannot start an import yet');
    }

    public function testOwnerIsOfferedAllocationAndClosureImportsForTheHospital(): void
    {
        // Closure lists left the beta (#1350): the import permission is enough.
        $client = self::createClient();
        [$owner, $hospitalId] = $this->ownerWithHospital();
        $client->loginUser($owner);

        $client->request(Request::METHOD_GET, '/import/new');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('select[name="import_create[type]"] option[data-import-type="Allocation"]');
        self::assertSelectorExists('select[name="import_create[type]"] option[data-import-type="Closure"]');
        self::assertSelectorExists(\sprintf('select[name="import_create[hospital]"] option[value="%d"][data-import-types=\'["Allocation","Closure"]\']', $hospitalId));
    }

    public function testAnUploadIsStoredRunOnceAndAnnouncedToItsCreator(): void
    {
        $client = self::createClient();
        [$owner, $hospitalId] = $this->ownerWithHospital();
        $client->loginUser($owner);
        $crawler = $client->request(Request::METHOD_GET, '/import/new');

        $this->postAllocationUpload($client, $crawler, 'Test Allocations', $hospitalId);

        $import = $this->importNamed('Test Allocations');
        self::assertResponseRedirects('/import/'.$import->getId().'/processing');
        self::assertTrue($import->isFinalStatus(), 'Import is processed synchronously in the test environment.');
        self::assertSame(1, $import->getRunCount());
        self::assertTrue(str_contains((string) $import->getFileMimeType(), 'csv') || 'application/octet-stream' === $import->getFileMimeType());
        self::assertGreaterThan(0, $import->getFileSize());
        self::assertNotSame('', (string) $import->getFileChecksum());
        self::assertSame('import.created', $this->creationAuditMetadata($import)['intent'] ?? null);

        $runs = self::getContainer()->get(ImportRunRepository::class)->findByImportId((int) $import->getId());
        self::assertCount(1, $runs, 'The upload registers exactly one run.');
        self::assertTrue($runs[0]->isFinished());
        self::assertSame(ImportRunTrigger::Upload, $runs[0]->getTrigger());
        self::assertEquals($runs[0]->getId(), $import->getCurrentRunId());
        self::assertSame($owner->getId(), $runs[0]->getInitiatedBy()?->getId());

        $types = self::getContainer()->get(Connection::class)->fetchFirstColumn(
            "SELECT type FROM notification WHERE recipient_id = ? AND type IN ('import.completed', 'import.failed')",
            [$owner->getId()],
        );
        self::assertCount(1, $types, 'The finished run is announced once to its creator (ADR 016).');
    }

    public function testAFileUploadedAgainUsesTheStoredFile(): void
    {
        $client = self::createClient();
        [$owner, $hospitalId] = $this->ownerWithHospital();
        $client->loginUser($owner);

        $this->postAllocationUpload($client, $client->request(Request::METHOD_GET, '/import/new'), 'First upload', $hospitalId);
        $this->postAllocationUpload($client, $client->request(Request::METHOD_GET, '/import/new'), 'Same file again', $hospitalId);

        $first = $this->importNamed('First upload');
        $again = $this->importNamed('Same file again');
        self::assertNotSame($first->getId(), $again->getId(), 'The upload still creates an import of its own.');
        self::assertSame($first->getFilePath(), $again->getFilePath(), 'Both imports use the stored file (#2648).');
        self::assertSame($first->getFileChecksum(), $again->getFileChecksum());
    }

    /** Messenger is synchronous in tests, so the run of the worker follows within the request. */
    public function testTheImportIsSavedBeforeItsRunWaitsForTheLockOfTheSourceFiles(): void
    {
        $client = self::createClient();
        [$owner, $hospitalId] = $this->ownerWithHospital();
        $client->loginUser($owner);
        $crawler = $client->request(Request::METHOD_GET, '/import/new');
        $client->disableReboot();
        $container = self::getContainer();
        $imports = $container->get(ImportRepository::class);
        $savedImports = [];
        $store = new ObservedLockStore(static function () use ($imports, &$savedImports): void {
            $savedImports[] = $imports->count(['name' => 'Saved at once']);
        });
        $container->set(ImportFileSharing::class, new ImportFileSharing($imports, $container->get(ImportFileStorage::class), new LockFactory($store)));

        $this->postAllocationUpload($client, $crawler, 'Saved at once', $hospitalId);

        self::assertSame(1, $savedImports[0] ?? null);
    }

    /**
     * UploadClosuresStoryTest checks the stored closures; this keeps the closure dispatch of the controller covered by
     * tests/Import.
     */
    public function testAClosureUploadStartsAClosureImport(): void
    {
        $client = self::createClient();
        [$owner, $hospitalId] = $this->ownerWithHospital();
        $client->loginUser($owner);
        $crawler = $client->request(Request::METHOD_GET, '/import/new');
        $closureType = (string) $crawler->filter('select[name="import_create[type]"] option[data-import-type="Closure"]')->attr('value');
        $csv = "Krankenhaus-Kurzname;Fachgebiet;Fachbereich;Behandlungsdringlichkeit;Datum (Schließungs-Beginn);Uhrzeit (Schließungs-Beginn);Schließungs-Dauer (Minuten);Datum (Schließungs-Ende);Uhrzeit (Schließungs-Ende);Grund;Eingetragen am;Geändert am;Typ\n"
            ."St. Test Hospital;Innere Medizin;Kardiologie;Notfallversorgung;01.01.2026;00:10:00;60;01.01.2026;01:10:00;Überlastung der Notaufnahme;01.01.2026 00:20:22;01.01.2026 00:20:22;Klinik\n";

        $this->postAllocationUpload($client, $crawler, 'Test Closure List', $hospitalId, ['type' => $closureType], $this->uploadedFile('closures.csv', $csv, 'text/csv'));

        $import = $this->importNamed('Test Closure List');
        self::assertResponseRedirects('/import/'.$import->getId().'/processing');
        self::assertSame(ImportType::CLOSURE, $import->getType());
        self::assertTrue($import->isFinalStatus(), 'The closure import ran synchronously.');
    }

    /**
     * Remember-me sessions are enough to start an import; no password confirmation in between (#568).
     */
    public function testRememberMeParticipantCanCreateImportWithoutPasswordConfirmation(): void
    {
        $client = self::createClient();
        $client->followRedirects(false);
        [$owner, $hospitalId] = $this->ownerWithHospital();
        $this->loginWithRememberMe($client, (string) $owner->getUsername());
        $cookies = $this->extractRememberMeSessionCookies($client);
        $this->useRememberMeSessionOnly($client, $cookies['rememberMe'], $cookies['consentSubject']);
        $crawler = $client->request(Request::METHOD_GET, '/import/new');

        $this->postAllocationUpload($client, $crawler, 'Remember Me Import', $hospitalId);

        self::assertResponseRedirects('/import/'.$this->importNamed('Remember Me Import')->getId().'/processing');
    }

    /**
     * Owners need it too (#1565); the hospital option tells the form whether to show the checkbox.
     */
    #[DataProvider('uploadAuthorityStates')]
    public function testTheFormAsksForTheUploadAuthorityUntilItIsConfirmed(bool $confirmed, int $checkboxes, string $needsAuthority): void
    {
        $client = self::createClient();
        [$owner, $hospitalId] = $this->ownerWithHospital(confirmUploadAuthority: $confirmed);
        $client->loginUser($owner);

        $crawler = $client->request(Request::METHOD_GET, '/import/new');

        self::assertResponseIsSuccessful();
        self::assertCount($checkboxes, $crawler->filter('input[name="import_create[uploadAuthority]"]'));
        self::assertSame($needsAuthority, $crawler->filter('select[name="import_create[hospital]"] option[value="'.$hospitalId.'"]')->attr('data-needs-upload-authority'));
    }

    /**
     * @return iterable<string, array{bool, int, string}>
     */
    public static function uploadAuthorityStates(): iterable
    {
        yield 'not confirmed for the hospital yet' => [false, 1, '1'];
        yield 'confirmed for the hospital' => [true, 0, '0'];
    }

    public function testAnUploadWithoutConfirmingTheUploadAuthorityIsRejected(): void
    {
        $client = self::createClient();
        [$owner, $hospitalId] = $this->ownerWithHospital(confirmUploadAuthority: false);
        $client->loginUser($owner);
        $crawler = $client->request(Request::METHOD_GET, '/import/new');

        $this->postAllocationUpload($client, $crawler, 'Without authority', $hospitalId);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('form[name="import_create"]', 'Confirm that you are authorised to upload data for this hospital.');
        self::assertNull($this->findImportNamed('Without authority'));
    }

    public function testAnUploadWithTheUploadAuthorityStoresTheConfirmationForTheHospital(): void
    {
        $client = self::createClient();
        [$owner, $hospitalId] = $this->ownerWithHospital(confirmUploadAuthority: false);
        $client->loginUser($owner);
        $crawler = $client->request(Request::METHOD_GET, '/import/new');

        $this->postAllocationUpload($client, $crawler, 'With authority', $hospitalId, ['uploadAuthority' => '1']);

        self::assertResponseRedirects('/import/'.$this->importNamed('With authority')->getId().'/processing');
        $acceptances = self::getContainer()->get(EntityManagerInterface::class)->getRepository(TermsAcceptance::class)
            ->findBy(['user' => $owner->getId(), 'kind' => TermsAcceptanceKind::UploadAuthority]);
        self::assertCount(1, $acceptances);
        self::assertSame($hospitalId, $acceptances[0]->getHospital()?->getId());
        self::assertNull($acceptances[0]->getTermsVersion(), 'no terms version configured in test');
    }

    public function testAdministratorsUploadWithoutConfirmingTheUploadAuthority(): void
    {
        $client = self::createClient();
        [, $hospitalId] = $this->ownerWithHospital(confirmUploadAuthority: false);
        $client->loginUser(UserFactory::createOne(['username' => 'upload-admin', 'roles' => ['ROLE_USER', 'ROLE_PARTICIPANT', 'ROLE_ADMIN']]));

        $crawler = $client->request(Request::METHOD_GET, '/import/new');

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('input[name="import_create[uploadAuthority]"]');
        self::assertSame('0', $crawler->filter('select[name="import_create[hospital]"] option[value="'.$hospitalId.'"]')->attr('data-needs-upload-authority'));
    }

    public function testSubmitIsRateLimited(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        [$owner, $hospitalId] = $this->ownerWithHospital();
        $client->loginUser($owner);
        $this->denyRateLimiter('limiter.import_create', $this->userAndIpRateLimitKey('import_create', (int) $owner->getId()));
        $crawler = $client->request(Request::METHOD_GET, '/import/new');

        $this->postAllocationUpload($client, $crawler, 'Rate Limited Import', $hospitalId);

        self::assertResponseRedirects('/import/new');
        $client->followRedirect();
        self::assertSelectorTextContains('body', 'Too many import attempts');
        self::assertNull($this->findImportNamed('Rate Limited Import'));
    }

    public function testTheFormOffersNoHospitalOverrideOutsideDevelopment(): void
    {
        $client = self::createClient();
        [$owner] = $this->ownerWithHospital();
        $client->loginUser($owner);

        $client->request(Request::METHOD_GET, '/import/new');

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[name="import_create[hospitalOverride]"]');
        self::assertSelectorNotExists('[data-test="import-options"]', 'Without any available option there is no Options section.');
    }

    public function testAForgedHospitalOverrideIsRejectedOutsideDevelopment(): void
    {
        $client = self::createClient();
        [$owner, $hospitalId] = $this->ownerWithHospital();
        $client->loginUser($owner);
        $crawler = $client->request(Request::METHOD_GET, '/import/new');

        $this->postAllocationUpload($client, $crawler, 'Forged Override Import', $hospitalId, ['hospitalOverride' => '1']);

        // The field does not exist outside dev, so the posted value is an extra field and the form is invalid.
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('form[name="import_create"]');
        self::assertNull($this->findImportNamed('Forged Override Import'));
    }

    public function testTheFormOffersTheHospitalOverrideCollapsedInDevelopment(): void
    {
        $client = self::createClient();
        self::getContainer()->set(ImportHospitalOverride::class, new ImportHospitalOverride('dev'));
        [$owner] = $this->ownerWithHospital();
        $client->loginUser($owner);

        $client->request(Request::METHOD_GET, '/import/new');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-test="import-options"] input[type="checkbox"][name="import_create[hospitalOverride]"]');
        self::assertSelectorTextContains('[data-test="import-options"] label', 'Override target hospital');
        self::assertSelectorTextNotContains('[data-test="import-options"] label', 'development only');
        self::assertSelectorNotExists('#import-options-body.show', 'The Options section starts collapsed.');
    }

    /**
     * @param array<string, string> $option
     */
    #[DataProvider('hospitalOverrideChoices')]
    public function testTheHospitalOverrideIsRecordedOnlyWhenTicked(array $option, bool $recorded): void
    {
        $client = self::createClient();
        $client->disableReboot();
        self::getContainer()->set(ImportHospitalOverride::class, new ImportHospitalOverride('dev'));
        [$owner, $hospitalId] = $this->ownerWithHospital();
        $this->catalogOfTheSample();
        $client->loginUser($owner);
        $crawler = $client->request(Request::METHOD_GET, '/import/new');

        $this->postAllocationUpload($client, $crawler, 'Override Import', $hospitalId, $option);

        self::assertResponseRedirects();
        $import = $this->importNamed('Override Import');
        self::assertSame($recorded, $import->isHospitalOverride());
        self::assertSame($hospitalId, $import->getHospital()?->getId(), 'The selected hospital stays the target.');
        self::assertGreaterThan(0, (int) $import->getRowsPassed(), 'Allocation rows are stored on the selected hospital.');
    }

    /**
     * @return iterable<string, array{array<string, string>, bool}>
     */
    public static function hospitalOverrideChoices(): iterable
    {
        yield 'ticked' => [['hospitalOverride' => '1'], true];
        yield 'not ticked' => [[], false];
    }

    public function testTheImportPageMarksAnImportWithTheHospitalOverride(): void
    {
        $client = self::createClient();
        [$owner, $hospitalId] = $this->ownerWithHospital();
        $import = ImportFactory::createOne([
            'hospital' => self::getContainer()->get(EntityManagerInterface::class)->find(Hospital::class, $hospitalId),
            'createdBy' => $owner,
            'type' => ImportType::ALLOCATION,
            'status' => ImportStatus::COMPLETED,
            'hospitalOverride' => true,
        ]);
        $client->loginUser($owner);

        $client->request(Request::METHOD_GET, '/import/'.$import->getId());

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Imported with the target hospital override.');
    }

    /**
     * The rules themselves are covered by `ImportUploadGuardTest`; this checks that the form shows them.
     */
    #[DataProvider('unsupportedFiles')]
    public function testAnUnsupportedFileIsRejectedWithoutAnImport(string $fileName, string $content, string $message): void
    {
        $client = self::createClient();
        [$owner, $hospitalId] = $this->ownerWithHospital();
        $client->loginUser($owner);
        $crawler = $client->request(Request::METHOD_GET, '/import/new');

        $this->postAllocationUpload($client, $crawler, 'Unsupported File Attempt', $hospitalId, file: $this->uploadedFile($fileName, $content));

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', $message);
        self::assertSelectorExists('.is-invalid[name="import_create[file]"]');
        self::assertNull($this->findImportNamed('Unsupported File Attempt'));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function unsupportedFiles(): iterable
    {
        $excel = (string) file_get_contents(__DIR__.'/../../Fixtures/sample.xlsx');

        yield 'xlsx' => ['sample.xlsx', $excel, 'Excel files (.xls, .xlsx) are not supported. Please export your data as CSV.'];
        yield 'pdf' => ['import_report.pdf', '%PDF-1.4', 'Only files with the extension .csv or .txt are allowed.'];
    }

    public function testSubmitWithoutFileShowsValidationError(): void
    {
        $client = self::createClient();
        [$owner, $hospitalId] = $this->ownerWithHospital();
        $client->loginUser($owner);
        $crawler = $client->request(Request::METHOD_GET, '/import/new');

        $this->postWithUploadToken($client, $crawler, 'Missing File Attempt', $hospitalId, '');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.is-invalid[name="import_create[file]"]');
        self::assertNull($this->findImportNamed('Missing File Attempt'));
    }

    public function testSubmitShowsFieldErrorWhenUploadMoveFails(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        [$owner, $hospitalId] = $this->ownerWithHospital();
        $this->useUploaderWithReadOnlyDirectory();
        $client->loginUser($owner);
        $crawler = $client->request(Request::METHOD_GET, '/import/new');

        $this->postAllocationUpload($client, $crawler, 'Upload Failure Attempt', $hospitalId);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Excel files (.xls, .xlsx) are not supported. Please export your data as CSV.');
        self::assertSelectorExists('.is-invalid[name="import_create[file]"]');
        self::assertNull($this->findImportNamed('Upload Failure Attempt'));
    }

    public function testOptionsSectionOpensWhenAnOptionIsSetAndTheFormIsShownAgain(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        self::getContainer()->set(ImportHospitalOverride::class, new ImportHospitalOverride('demo'));
        [$owner, $hospitalId] = $this->ownerWithHospital();
        $client->loginUser($owner);
        $crawler = $client->request(Request::METHOD_GET, '/import/new');

        // An empty name makes the form invalid; the ticked option keeps the section open.
        $this->postAllocationUpload($client, $crawler, '', $hospitalId, ['hospitalOverride' => '1']);

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#import-options-body.show');
        self::assertCheckboxChecked('import_create[hospitalOverride]');
    }

    public function testSubmitWithAnUploadTokenImportsTheBackgroundUpload(): void
    {
        $client = self::createClient();
        [$owner, $hospitalId] = $this->ownerWithHospital();
        $client->loginUser($owner);
        $crawler = $client->request(Request::METHOD_GET, '/import/new');
        $token = $this->uploadInBackground($client, $crawler);

        $this->postWithUploadToken($client, $crawler, 'Background Upload', $hospitalId, $token);

        self::assertResponseRedirects();
        $import = $this->importNamed('Background Upload');
        self::assertSame('csv', $import->getFileExtension());
        self::assertGreaterThan(0, $import->getFileSize());
        self::assertFileDoesNotExist($this->pendingDir().'/'.$owner->getId().'/'.$token.'.upload', 'The pending file moved into the import storage.');
        self::assertFileDoesNotExist($this->pendingDir().'/'.$owner->getId().'/'.$token.'.json');
    }

    public function testASecondSubmitOfTheSameUploadTokenCreatesNoSecondImport(): void
    {
        // A double click or the back button sends the token again; the file is gone by then.
        $client = self::createClient();
        [$owner, $hospitalId] = $this->ownerWithHospital();
        $client->loginUser($owner);
        $crawler = $client->request(Request::METHOD_GET, '/import/new');
        $token = $this->uploadInBackground($client, $crawler);
        $this->postWithUploadToken($client, $crawler, 'Background Upload', $hospitalId, $token);

        $this->postWithUploadToken($client, $crawler, 'Background Upload', $hospitalId, $token);

        self::assertResponseIsSuccessful();
        self::assertCount(1, self::getContainer()->get(EntityManagerInterface::class)->getRepository(Import::class)->findBy(['name' => 'Background Upload']));
    }

    public function testAnUploadTokenOfAnotherUserIsNotUsed(): void
    {
        $client = self::createClient();
        [$owner, $hospitalId] = $this->ownerWithHospital();
        $otherOwner = UserFactory::createOne(['username' => 'other-owner', 'roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        HospitalFactory::createOne(['name' => 'Other Hospital', 'owner' => $otherOwner]);
        $client->loginUser($otherOwner);
        $foreignToken = $this->uploadInBackground($client, $client->request(Request::METHOD_GET, '/import/new'));
        $client->loginUser($owner);
        $crawler = $client->request(Request::METHOD_GET, '/import/new');

        $this->postWithUploadToken($client, $crawler, 'Foreign Upload', $hospitalId, $foreignToken);

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#import_create_file.is-invalid');
        self::assertSame('', $client->getCrawler()->filter('form:not([action="/logout"])')->attr('data-import-upload-pending-name-value'));
        self::assertNull($this->findImportNamed('Foreign Upload'));
        self::assertFileExists($this->pendingDir().'/'.$otherOwner->getId().'/'.$foreignToken.'.upload', 'The other user keeps the file.');
    }

    public function testAFileSentWithTheFormWinsOverAnUploadToken(): void
    {
        $client = self::createClient();
        [$owner, $hospitalId] = $this->ownerWithHospital();
        $client->loginUser($owner);
        $crawler = $client->request(Request::METHOD_GET, '/import/new');
        $token = $this->uploadInBackground($client, $crawler);

        $this->postAllocationUpload($client, $crawler, 'Direct Upload', $hospitalId, ['uploadToken' => $token]);

        self::assertResponseRedirects();
        self::assertNotNull($this->findImportNamed('Direct Upload'));
        self::assertFileExists($this->pendingDir().'/'.$owner->getId().'/'.$token.'.upload', 'The background upload was not used; the hourly job removes it.');
    }

    public function testTheBackgroundUploadSurvivesAnErrorInAnotherField(): void
    {
        $client = self::createClient();
        [$owner, $hospitalId] = $this->ownerWithHospital();
        $client->loginUser($owner);
        $crawler = $client->request(Request::METHOD_GET, '/import/new');
        $token = $this->uploadInBackground($client, $crawler);

        $this->postWithUploadToken($client, $crawler, '', $hospitalId, $token);

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#import_create_name.is-invalid');
        self::assertSelectorNotExists('#import_create_file.is-invalid');
        self::assertSame($token, $client->getCrawler()->filter('#import_create_uploadToken')->attr('value'));
        self::assertSame('allocation_import_sample.csv', $client->getCrawler()->filter('form:not([action="/logout"])')->attr('data-import-upload-pending-name-value'));
        self::assertFileExists($this->pendingDir().'/'.$owner->getId().'/'.$token.'.upload');
    }

    /**
     * An owner with the import permission for one hospital. The upload authority (#1565) is stored, so tests of
     * other behaviour upload without the checkbox.
     *
     * @return array{0: User, 1: int} owner and hospital id
     */
    private function ownerWithHospital(bool $confirmUploadAuthority = true, string $locale = 'en'): array
    {
        $owner = UserFactory::createOne(['username' => 'owner-user', 'roles' => ['ROLE_USER', 'ROLE_PARTICIPANT'], 'locale' => $locale]);
        $state = StateFactory::createOne(['name' => 'Hessen']);
        $hospital = HospitalFactory::createOne([
            'name' => 'St. Test Hospital',
            'owner' => $owner,
            'createdBy' => $owner,
            'state' => $state,
            'dispatchArea' => DispatchAreaFactory::createOne(['name' => 'Test Area', 'state' => $state]),
        ]);

        if ($confirmUploadAuthority) {
            $em = self::getContainer()->get(EntityManagerInterface::class);
            $em->persist(new TermsAcceptance($owner, TermsAcceptanceKind::UploadAuthority, null, 'en', null, null, $hospital));
            $em->flush();
        }

        return [$owner, (int) $hospital->getId()];
    }

    /**
     * The catalog entries the rows of `allocation_import_sample.csv` use, for tests that need stored rows.
     */
    private function catalogOfTheSample(): void
    {
        flush_after(static function (): void {
            SpecialityFactory::createOne(['name' => 'Innere Medizin']);
            DepartmentFactory::createOne(['name' => 'Kardiologie']);
            AssignmentFactory::createSequence([['name' => 'Patient'], ['name' => 'RD'], ['name' => 'ZLST']]);
            OccasionFactory::createSequence([['name' => 'aus Arztpraxis'], ['name' => 'Häuslicher Einsatz'], ['name' => 'Öffentlicher Raum'], ['name' => 'Sonstiger Einsatz']]);
            SecondaryTransportFactory::createOne(['name' => 'Kapazitätsengpass']);
            InfectionFactory::createSequence([['name' => 'Noro'], ['name' => 'V.a. COVID']]);
            IndicationRawFactory::createOne(['name' => 'Test Indication', 'code' => 123, 'hash' => '070f5e78cc3ce4b3c3378aeaa0a304a4']);
        });
    }

    /**
     * Replaces the uploader with one whose target directory for the fixed date is read-only, so moving the file fails.
     */
    private function useUploaderWithReadOnlyDirectory(): void
    {
        /** @var string $importsBaseDir */
        $importsBaseDir = self::getContainer()->getParameter('app.imports_base_dir');
        $this->readOnlyUploadBase = Path::join($importsBaseDir, '_chmod_'.bin2hex(random_bytes(4)));
        $uploadDir = Path::join($this->readOnlyUploadBase, '2026', '03');
        $filesystem = new Filesystem();
        $filesystem->mkdir($uploadDir, 0775);
        $filesystem->chmod($uploadDir, 0555);
        if (is_writable($uploadDir)) {
            // Root (for example in a container) writes to directories regardless of their mode (#1464).
            self::markTestSkipped('Directory permissions are not enforced for this user.');
        }

        self::getContainer()->set(FileUploader::class, new FileUploader(
            $this->readOnlyUploadBase,
            self::getContainer()->get(ImportFileStorage::class),
            self::getContainer()->get('monolog.logger'),
            $filesystem,
            new MockClock('2026-03-15 10:00:00'),
        ));
    }

    private function uploadInBackground(KernelBrowser $client, Crawler $crawler): string
    {
        $client->request(
            Request::METHOD_POST,
            '/import/upload',
            ['_token' => (string) $crawler->filter('form:not([action="/logout"])')->attr('data-import-upload-csrf-value')],
            ['file' => $this->sampleUpload()],
        );
        self::assertResponseStatusCodeSame(201);

        /** @var array{token: string} $answer */
        $answer = json_decode((string) $client->getResponse()->getContent(), true, 4, \JSON_THROW_ON_ERROR);
        $this->uploadTokens[] = $answer['token'];

        return $answer['token'];
    }

    private function postWithUploadToken(KernelBrowser $client, Crawler $crawler, string $name, int $hospitalId, string $uploadToken): void
    {
        $client->request(Request::METHOD_POST, '/import/new', ['import_create' => [
            'name' => $name,
            'hospital' => (string) $hospitalId,
            'type' => $this->allocationType($crawler),
            'uploadToken' => $uploadToken,
            '_token' => $crawler->filter('form:not([action="/logout"])')->form()['import_create[_token]']->getValue(),
        ]]);
    }

    /**
     * Sends the upload form with the allocation sample, or the given file.
     *
     * @param array<string, string> $extra additional form fields
     */
    private function postAllocationUpload(KernelBrowser $client, Crawler $crawler, string $name, int $hospitalId, array $extra = [], ?UploadedFile $file = null): void
    {
        $token = $crawler->filter('form:not([action="/logout"])')->form()['import_create[_token]']->getValue();

        $client->request(
            Request::METHOD_POST,
            '/import/new',
            ['import_create' => ['name' => $name, 'hospital' => (string) $hospitalId, 'type' => $this->allocationType($crawler), '_token' => $token, ...$extra]],
            ['import_create' => ['file' => $file ?? $this->sampleUpload()]],
        );
    }

    /**
     * Value of the allocation option in the type field; every user with the import permission chooses
     * between allocation and closure lists (#1350).
     */
    private function allocationType(Crawler $crawler): string
    {
        return (string) $crawler->filter('select[name="import_create[type]"] option[data-import-type="Allocation"]')->attr('value');
    }

    /**
     * A temporary copy of the sample: a successful upload moves the file, which must never be a tracked fixture (#1464).
     */
    private function sampleUpload(): UploadedFile
    {
        return $this->uploadedFile('allocation_import_sample.csv', (string) file_get_contents(self::SAMPLE_CSV), 'text/csv');
    }

    private function uploadedFile(string $originalName, string $content, ?string $mimeType = null): UploadedFile
    {
        $path = Path::join(sys_get_temp_dir(), bin2hex(random_bytes(4)).'_'.$originalName);
        new Filesystem()->dumpFile($path, $content);

        return new UploadedFile($path, $originalName, $mimeType, null, true);
    }

    private function pendingDir(): string
    {
        $baseDir = self::getContainer()->getParameter('app.imports_base_dir');
        self::assertIsString($baseDir);

        return $baseDir.'/pending';
    }

    /** @return array<string, mixed> */
    private function creationAuditMetadata(Import $import): array
    {
        $metadata = self::getContainer()->get(Connection::class)->fetchOne(
            "SELECT metadata FROM audit_log WHERE entity_class = ? AND entity_id = ? AND action = 'create'",
            [Import::class, (string) $import->getId()],
        );
        self::assertIsString($metadata);

        return json_decode($metadata, true, flags: \JSON_THROW_ON_ERROR);
    }

    private function findImportNamed(string $name): ?Import
    {
        return self::getContainer()->get(EntityManagerInterface::class)->getRepository(Import::class)->findOneBy(['name' => $name]);
    }

    private function importNamed(string $name): Import
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        $import = $em->getRepository(Import::class)->findOneBy(['name' => $name]);
        self::assertInstanceOf(Import::class, $import);

        return $import;
    }
}
