<?php

declare(strict_types=1);

namespace App\Tests\Import\Functional\Controller;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Entity\HospitalShortName;
use App\Allocation\Infrastructure\Factory\AllocationFactory;
use App\Allocation\Infrastructure\Factory\AssignmentFactory;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Allocation\Infrastructure\Factory\MciCaseFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Application\Service\ImportFileStorage;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Enum\ImportRunTrigger;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Domain\Enum\ImportType;
use App\Import\Domain\ValueObject\ImportShortNameReport;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Import\Infrastructure\Repository\ImportRunRepository;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * #2647, #2669: the import page names the hospitals whose rows the file held, and the file can be imported for them.
 */
#[ResetDatabase]
final class ImportForOtherHospitalControllerTest extends WebTestCase
{
    use ClockSensitiveTrait;

    private const string CHECKSUM = 'c0ffee';

    /** @var list<string> */
    private array $storedFiles = [];

    #[\Override]
    protected function tearDown(): void
    {
        foreach ($this->storedFiles as $file) {
            @unlink($file);
            @rmdir(\dirname($file));
        }
        $this->storedFiles = [];

        parent::tearDown();
    }

    public function testTheOwnerOfBothHospitalsImportsTheFileForTheOtherHospital(): void
    {
        $client = self::createClient();
        [$owner, $nord, $sued] = $this->arrangeHospitals();
        $import = $this->arrangeImport($owner, $nord, $sued);
        $client->loginUser($owner);

        $client->request(Request::METHOD_GET, \sprintf('/import/%d', $import->getId()));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-test="import-not-imported-rows"]', '243 rows were not imported');
        self::assertSelectorTextContains('[data-test="import-other-hospital"]', 'Kreiskrankenhaus Süd');
        self::assertSelectorTextContains('[data-test="import-other-hospital"] td:nth-child(2)', '240');
        self::assertSelectorTextContains('[data-test="import-unknown-short-name"]', 'Praxis Ost');
        self::assertSelectorTextContains('[data-test="import-unknown-short-name"] td:nth-child(2)', '3');
        self::assertSelectorExists(\sprintf('[data-test="import-unknown-short-name"] a[href="/hospitals/%d/edit/short-names"]', $nord->getId()));
        $link = $client->getCrawler()->filter(\sprintf('[data-test="import-other-hospital"] a[href="/import/%d/for-hospital/%d"]', $import->getId(), $sued->getId()));
        self::assertSame('Create import', trim($link->text()));

        $crawler = $client->click($link->link());
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form[name="import_for_other_hospital"]')->form();
        self::assertSame('Kreiskrankenhaus Süd 2026-11', $form['import_for_other_hospital[name]']->getValue());
        if ($form->has('import_for_other_hospital[uploadAuthority]')) {
            $authority = $form->get('import_for_other_hospital[uploadAuthority]');
            self::assertInstanceOf(ChoiceFormField::class, $authority);
            $authority->tick();
        }
        $client->submit($form);

        $copy = $this->importsOf($sued)[0] ?? null;
        self::assertInstanceOf(Import::class, $copy);
        self::assertResponseRedirects(\sprintf('/import/%d/processing', $copy->getId()));
        self::assertSame('Kreiskrankenhaus Süd 2026-11', $copy->getName());
        self::assertSame(ImportType::ALLOCATION, $copy->getType());
        self::assertSame(self::CHECKSUM, $copy->getFileChecksum());
        self::assertSame($import->getFilePath(), $copy->getFilePath(), 'Both imports use the same stored file (#2648).');
        self::assertTrue($copy->isCopiedFromOtherHospital(), 'Later owners of the hospital get no access to the file (#3287).');
        $audit = $this->creationAuditMetadata($copy);
        self::assertSame('import.created', $audit['intent'] ?? null);
        self::assertSame(['source_import_id' => $import->getId()], $audit['intent_metadata'] ?? null);
        $runs = self::getContainer()->get(ImportRunRepository::class)->findByImportId((int) $copy->getId());
        self::assertCount(1, $runs, 'The import registers exactly one run.');
        self::assertSame(ImportRunTrigger::Upload, $runs[0]->getTrigger());
        self::assertSame($owner->getId(), $runs[0]->getInitiatedBy()?->getId());

        $client->request(Request::METHOD_GET, \sprintf('/import/%d', $import->getId()));
        self::assertSelectorTextContains('[data-testid="import-shared-file"]', 'This file is also used by one other import: Kreiskrankenhaus Süd 2026-11');
        self::assertSelectorTextContains('#import-delete-modal', 'The file is kept as long as other imports use it.');
    }

    /** A closure file holds rows of other hospitals as well (#2669): the import for them is a closure import. */
    public function testAClosureFileIsImportedForTheOtherHospitalAsAClosureImport(): void
    {
        $client = self::createClient();
        [$owner, $nord, $sued] = $this->arrangeHospitals();
        $import = $this->arrangeImport($owner, $nord, $sued, ImportType::CLOSURE);
        $client->loginUser($owner);

        $client->request(Request::METHOD_GET, \sprintf('/import/%d', $import->getId()));
        self::assertSelectorTextContains('[data-test="import-other-hospital"] td:nth-child(2)', '240');

        $crawler = $client->request(Request::METHOD_GET, \sprintf('/import/%d/for-hospital/%d', $import->getId(), $sued->getId()));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#import-for-other-hospital-type', 'Closure');
        $form = $crawler->filter('form[name="import_for_other_hospital"]')->form();
        if ($form->has('import_for_other_hospital[uploadAuthority]')) {
            $authority = $form->get('import_for_other_hospital[uploadAuthority]');
            self::assertInstanceOf(ChoiceFormField::class, $authority);
            $authority->tick();
        }
        $client->submit($form);

        $copy = $this->importsOf($sued)[0] ?? null;
        self::assertInstanceOf(Import::class, $copy);
        self::assertSame(ImportType::CLOSURE, $copy->getType());
        self::assertSame($import->getFilePath(), $copy->getFilePath());
    }

    public function testAnImportOfTheSameFileIsLinkedInsteadOfCreatingASecondOne(): void
    {
        $client = self::createClient();
        [$owner, $nord, $sued] = $this->arrangeHospitals();
        $import = $this->arrangeImport($owner, $nord, $sued);
        $existing = ImportFactory::createOne([
            'hospital' => $sued,
            'createdBy' => $owner,
            'type' => ImportType::ALLOCATION,
            'fileChecksum' => self::CHECKSUM,
        ]);
        $client->loginUser($owner);

        $client->request(Request::METHOD_GET, \sprintf('/import/%d', $import->getId()));
        self::assertSelectorExists(\sprintf('[data-test="import-other-hospital"] a[href="/import/%d"]', $existing->getId()));
        self::assertSelectorTextNotContains('[data-test="import-other-hospital"]', 'Create import');

        $client->request(Request::METHOD_GET, \sprintf('/import/%d/for-hospital/%d', $import->getId(), $sued->getId()));
        self::assertResponseRedirects(\sprintf('/import/%d', $existing->getId()));
    }

    public function testAnImportWithoutARowBecauseOfUnknownNamesSaysWhatToDo(): void
    {
        $client = self::createClient();
        [$owner, $nord, $sued] = $this->arrangeHospitals();
        $import = $this->arrangeImport($owner, $nord, $sued);
        $client->loginUser($owner);

        $client->request(Request::METHOD_GET, \sprintf('/import/%d', $import->getId()));
        self::assertSelectorNotExists('[data-test="import-nothing-imported"]', 'some rows were imported');

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->find(Import::class, $import->getId())?->setRowCount(0);
        $em->flush();
        $client->request(Request::METHOD_GET, \sprintf('/import/%d', $import->getId()));
        self::assertSelectorTextContains('[data-test="import-nothing-imported"]', 'This alias is still unknown, please assign it if it belongs to your hospital.');
    }

    public function testNamesAssignedSinceTheRunAreMarkedAsDone(): void
    {
        $client = self::createClient();
        [$owner, $nord, $sued] = $this->arrangeHospitals();
        $import = $this->arrangeImport($owner, $nord, $sued);
        $import->applyShortNameReport(new ImportShortNameReport(unknownNameRows: ['KH Nord' => 9, 'KKH Süd' => 5, 'Praxis Ost' => 3]));
        $open = new HospitalShortName('Praxis Ost', null);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist(new HospitalShortName('KH Nord', $nord));
        $em->persist(new HospitalShortName('KKH Süd', $sued));
        $em->persist($open);
        $em->flush();
        $openId = $open->getId();
        $client->loginUser($owner);

        $rows = $client->request(Request::METHOD_GET, \sprintf('/import/%d', $import->getId()))->filter('[data-test="import-unknown-short-name"]');
        self::assertStringContainsString('Assigned to this hospital', $rows->eq(0)->text());
        self::assertStringContainsString('Assigned to another hospital', $rows->eq(1)->text());
        self::assertStringContainsString('Unknown IVENA alias', $rows->eq(2)->text());
        self::assertCount(0, $rows->eq(0)->filter('a'));
        self::assertSelectorNotExists('[data-test="import-aliases-assigned"]', 'one name is still open');

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->find(HospitalShortName::class, $openId)?->setHospital($em->find(Hospital::class, $nord->getId()));
        $em->flush();
        $client->request(Request::METHOD_GET, \sprintf('/import/%d', $import->getId()));
        self::assertSelectorTextContains('[data-test="import-aliases-assigned"]', 'All aliases are assigned: Process the import again.');
    }

    public function testTheAssignedNameIsShownWithALinkToChangeIt(): void
    {
        $client = self::createClient();
        [$owner, $nord, $sued] = $this->arrangeHospitals();
        $import = $this->arrangeImport($owner, $nord, $sued);
        $import->applyShortNameReport(new ImportShortNameReport(assignedName: 'KH Nordstadt'));
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $client->loginUser($owner);

        $client->request(Request::METHOD_GET, \sprintf('/import/%d', $import->getId()));

        self::assertSelectorTextContains('[data-test="import-assigned-short-name"]', 'KH Nordstadt');
        self::assertSelectorExists(\sprintf('[data-test="import-assigned-short-name"] a[href="/hospitals/%d/edit/short-names"]', $nord->getId()));
        self::assertSelectorNotExists('[data-test="import-not-imported-rows"]');
    }

    public function testTheAssignedNameIsShownForSevenDays(): void
    {
        self::mockTime('2026-12-01 10:00:00');
        $client = self::createClient();
        [$owner, $nord, $sued] = $this->arrangeHospitals();
        $import = $this->arrangeImport($owner, $nord, $sued);
        $import->setCreatedAt(new \DateTimeImmutable('2026-12-01 10:00:00'));
        $import->applyShortNameReport(new ImportShortNameReport(assignedName: 'KH Nordstadt'));
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $client->loginUser($owner);
        $url = \sprintf('/import/%d', $import->getId());

        self::mockTime('2026-12-08 09:59:59');
        $client->request(Request::METHOD_GET, $url);
        self::assertSelectorExists('[data-test="import-assigned-short-name"]');

        self::mockTime('2026-12-08 10:00:00');
        $client->request(Request::METHOD_GET, $url);
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-test="import-assigned-short-name"]');
    }

    public function testClosingTheNoticeRemovesItAndKeepsTheRestOfTheReport(): void
    {
        $client = self::createClient();
        [$owner, $nord, $sued] = $this->arrangeHospitals();
        $import = $this->arrangeImport($owner, $nord, $sued);
        $import->applyShortNameReport(new ImportShortNameReport([(int) $sued->getId() => 240], assignedName: 'KH Nordstadt'));
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $client->loginUser($owner);

        $crawler = $client->request(Request::METHOD_GET, \sprintf('/import/%d', $import->getId()));
        $client->submit($crawler->filter('[data-test="import-assigned-short-name"] form')->form());

        self::assertResponseRedirects(\sprintf('/import/%d', $import->getId()));
        $client->followRedirect();
        self::assertSelectorNotExists('[data-test="import-assigned-short-name"]');
        self::assertSelectorTextContains('[data-test="import-other-hospital"]', '240');
    }

    public function testOnlyUsersWhoManageTheAliasesCloseTheNotice(): void
    {
        $client = self::createClient();
        [$owner, $nord, $sued] = $this->arrangeHospitals();
        $import = $this->arrangeImport($owner, $nord, $sued);
        $import->applyShortNameReport(new ImportShortNameReport(assignedName: 'KH Nordstadt'));
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $client->loginUser($this->participant());

        $client->request(Request::METHOD_POST, \sprintf('/import/%d/assigned-short-name/dismiss', $import->getId()));

        self::assertResponseStatusCodeSame(403);
        self::assertSame('KH Nordstadt', $import->getShortNameReport()?->assignedName);
    }

    public function testTheNoticeIsNotClosedWithoutAValidToken(): void
    {
        $client = self::createClient();
        [$owner, $nord, $sued] = $this->arrangeHospitals();
        $import = $this->arrangeImport($owner, $nord, $sued);
        $import->applyShortNameReport(new ImportShortNameReport(assignedName: 'KH Nordstadt'));
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $client->loginUser($owner);

        $client->request(Request::METHOD_POST, \sprintf('/import/%d/assigned-short-name/dismiss', $import->getId()), ['_token' => 'invalid']);

        self::assertResponseStatusCodeSame(403);
        $client->request(Request::METHOD_GET, \sprintf('/import/%d', $import->getId()));
        self::assertSelectorExists('[data-test="import-assigned-short-name"]');
    }

    public function testWithoutTheImportPermissionForTheOtherHospitalThereIsNoButton(): void
    {
        $client = self::createClient();
        [$owner, $nord] = $this->arrangeHospitals();
        $foreign = $this->hospital('Kreiskrankenhaus Süd', $this->participant());
        $import = $this->arrangeImport($owner, $nord, $foreign);
        $client->loginUser($owner);

        $client->request(Request::METHOD_GET, \sprintf('/import/%d', $import->getId()));
        self::assertSelectorTextContains('[data-test="import-other-hospital"]', 'Kreiskrankenhaus Süd');
        self::assertSelectorNotExists('[data-test="import-other-hospital"] a');

        $client->request(Request::METHOD_GET, \sprintf('/import/%d/for-hospital/%d', $import->getId(), $foreign->getId()));
        self::assertResponseStatusCodeSame(403);
    }

    /** #3448: Süd imported its rows from a file of its own. */
    public function testRowsTheOtherHospitalAlreadyHasNeedNoImport(): void
    {
        $client = self::createClient();
        [$owner, $nord, $sued] = $this->arrangeHospitals();
        $import = $this->arrangeImport($owner, $nord, $sued);
        $import->applyShortNameReport(new ImportShortNameReport([(int) $sued->getId() => 3], otherHospitalPeriods: [(int) $sued->getId() => ['2026-01-01', '2026-03-31']]));
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $first = ImportFactory::createOne(['hospital' => $sued, 'createdBy' => $owner, 'type' => ImportType::ALLOCATION]);
        // The first and the last minute count, the days before and after the period do not.
        $this->arrangeRecords($sued, $first, ['2025-12-31 23:59', '2026-01-01 00:00', '2026-02-10 12:00', '2026-04-01 00:00']);
        $url = \sprintf('/import/%d', $import->getId());
        $row = '[data-test="import-other-hospital"]';
        $client->loginUser($owner);

        // Two of three rows: an import is still offered.
        $client->request(Request::METHOD_GET, $url);
        self::assertSelectorTextContains($row, 'Create import');
        self::assertSelectorNotExists('[data-test="import-other-rows-imported"]');

        MciCaseFactory::createOne(['hospital' => $sued, 'import' => $first, 'createdAt' => new \DateTimeImmutable('2026-03-31 23:59')]);
        $client->request(Request::METHOD_GET, $url);
        self::assertSelectorTextContains($row, 'Allocations already imported');
        self::assertSelectorTextContains('[data-test="import-other-rows-imported"]', 'Nothing to do');
        self::assertSelectorTextNotContains($row, 'Create import');
        self::assertSelectorExists($row.\sprintf(' a[href="/import/%d"]', $first->getId()));
    }

    public function testRowsInSeveralImportsOfTheOtherHospitalLinkToItsImportList(): void
    {
        $client = self::createClient();
        [$owner, $nord, $sued] = $this->arrangeHospitals();
        $import = $this->arrangeImport($owner, $nord, $sued);
        $import->applyShortNameReport(new ImportShortNameReport([(int) $sued->getId() => 2], otherHospitalPeriods: [(int) $sued->getId() => ['2026-01-01', '2026-03-31']]));
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        foreach (['2026-01-05 10:00', '2026-02-05 10:00'] as $createdAt) {
            $this->arrangeRecords($sued, ImportFactory::createOne(['hospital' => $sued, 'createdBy' => $owner, 'type' => ImportType::ALLOCATION]), [$createdAt]);
        }
        $client->loginUser($owner);

        $crawler = $client->request(Request::METHOD_GET, \sprintf('/import/%d', $import->getId()));

        self::assertStringEndsWith(
            \sprintf('?hospitalId=%d&type=allocation&periodFrom=2026-01-01&periodUntil=2026-03-31', $sued->getId()),
            (string) $crawler->filter('[data-test="import-other-hospital"] a')->attr('href'),
        );
    }

    /** #3406: the link would reveal that the other hospital imported the same file. */
    public function testAnExistingImportOfTheOtherHospitalIsLinkedOnlyForUsersWhoMayOpenIt(): void
    {
        $client = self::createClient();
        [$owner, $nord] = $this->arrangeHospitals();
        $otherOwner = $this->participant();
        $foreign = $this->hospital('Klinik West', $otherOwner);
        $import = $this->arrangeImport($owner, $nord, $foreign);
        $existing = $this->arrangeImport($otherOwner, $foreign, $nord);
        // The same number of records in the period (#3448) must not be visible either.
        $import->applyShortNameReport(new ImportShortNameReport([(int) $foreign->getId() => 1], otherHospitalPeriods: [(int) $foreign->getId() => ['2026-01-01', '2026-03-31']]));
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $this->arrangeRecords($foreign, $existing, ['2026-01-05 10:00']);
        $url = \sprintf('/import/%d', $import->getId());

        $client->loginUser($owner);
        $client->request(Request::METHOD_GET, $url);
        self::assertSelectorTextContains('[data-test="import-other-hospital"]', 'Klinik West');
        self::assertSelectorTextNotContains('[data-test="import-other-hospital"]', 'Allocations already imported');
        self::assertSelectorNotExists('[data-test="import-other-hospital"] a');

        $client->loginUser(UserFactory::createOne(['roles' => ['ROLE_ADMIN']]));
        $client->request(Request::METHOD_GET, $url);
        self::assertSelectorExists(\sprintf('[data-test="import-other-hospital"] a[href="/import/%d"]', $existing->getId()));
    }

    /** #3403: the file of a colleague can hold rows that this user has not seen. */
    public function testOnlyTheUploaderCanImportTheFileForTheOtherHospital(): void
    {
        $client = self::createClient();
        [$owner, $nord, $sued] = $this->arrangeHospitals();
        $import = $this->arrangeImport($this->participant(), $nord, $sued);
        $client->loginUser($owner);

        $client->request(Request::METHOD_GET, \sprintf('/import/%d', $import->getId()));
        self::assertSelectorTextContains('[data-test="import-other-hospital"]', 'Kreiskrankenhaus Süd');
        self::assertSelectorNotExists('[data-test="import-other-hospital"] a');

        $client->request(Request::METHOD_GET, \sprintf('/import/%d/for-hospital/%d', $import->getId(), $sued->getId()));
        self::assertResponseStatusCodeSame(403);
    }

    public function testTheImportPermissionForTheOtherHospitalDoesNotOpenAForeignImport(): void
    {
        $client = self::createClient();
        [$owner, $nord] = $this->arrangeHospitals();
        $otherOwner = $this->participant();
        $other = $this->hospital('Klinik West', $otherOwner);
        $import = $this->arrangeImport($owner, $nord, $other);
        $client->loginUser($otherOwner);

        $client->request(Request::METHOD_GET, \sprintf('/import/%d/for-hospital/%d', $import->getId(), $other->getId()));

        self::assertResponseStatusCodeSame(403);
    }

    public function testWithoutTheStoredFileTheImportPageSaysSo(): void
    {
        $client = self::createClient();
        [$owner, $nord, $sued] = $this->arrangeHospitals();
        $import = $this->arrangeImport($owner, $nord, $sued);
        unlink(self::getContainer()->get(ImportFileStorage::class)->resolve((string) $import->getFilePath()));
        $client->loginUser($owner);

        $client->request(Request::METHOD_GET, \sprintf('/import/%d/for-hospital/%d', $import->getId(), $sued->getId()));

        self::assertResponseRedirects(\sprintf('/import/%d', $import->getId()));
        $client->followRedirect();
        self::assertSelectorTextContains('body', 'The stored file of this import is no longer there.');
        self::assertSame([], $this->importsOf($sued));
    }

    public function testOnlyAHospitalWhoseRowsTheFileHeldCanBeChosen(): void
    {
        $client = self::createClient();
        [$owner, $nord, $sued] = $this->arrangeHospitals();
        $import = $this->arrangeImport($owner, $nord, $sued);
        $other = $this->hospital('Klinik West', $owner);
        $client->loginUser($owner);

        $client->request(Request::METHOD_GET, \sprintf('/import/%d/for-hospital/%d', $import->getId(), $other->getId()));
        self::assertResponseStatusCodeSame(404);
    }

    /**
     * @return array{User, Hospital, Hospital}
     */
    private function arrangeHospitals(): array
    {
        $owner = $this->participant();

        return [$owner, $this->hospital('Klinikum Nord', $owner), $this->hospital('Kreiskrankenhaus Süd', $owner)];
    }

    /**
     * @param list<string> $createdAt
     */
    private function arrangeRecords(Hospital $hospital, Import $import, array $createdAt): void
    {
        foreach ($createdAt as $time) {
            AllocationFactory::createOne([
                'hospital' => $hospital,
                'import' => $import,
                'createdAt' => new \DateTimeImmutable($time),
                'speciality' => SpecialityFactory::randomOrCreate(),
                'department' => DepartmentFactory::randomOrCreate(),
                'assignment' => AssignmentFactory::randomOrCreate(),
                'indicationRaw' => IndicationRawFactory::randomOrCreate(),
            ]);
        }
    }

    private function arrangeImport(User $owner, Hospital $nord, Hospital $other, ImportType $type = ImportType::ALLOCATION): Import
    {
        $import = ImportFactory::createOne([
            'name' => 'Klinikum Nord 2026-11',
            'hospital' => $nord,
            'createdBy' => $owner,
            'type' => $type,
            'status' => ImportStatus::COMPLETED,
            'filePath' => $this->storedSourceFile(),
            'fileExtension' => 'csv',
            'fileMimeType' => 'text/csv',
            'fileChecksum' => self::CHECKSUM,
            'runCount' => 1,
        ]);
        $import->applyShortNameReport(new ImportShortNameReport([(int) $other->getId() => 240], ['Praxis Ost' => 3]));
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        return $import;
    }

    /** @return list<Import> */
    private function importsOf(Hospital $hospital): array
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();

        return $em->getRepository(Import::class)->findBy(['hospital' => $hospital->getId()]);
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

    private function hospital(string $name, User $owner): Hospital
    {
        $state = StateFactory::createOne();

        return HospitalFactory::createOne([
            'name' => $name,
            'owner' => $owner,
            'createdBy' => $owner,
            'state' => $state,
            'dispatchArea' => DispatchAreaFactory::createOne(['state' => $state]),
        ]);
    }

    private function participant(): User
    {
        return UserFactory::createOne([
            'username' => 'other-rows-'.bin2hex(random_bytes(4)),
            'roles' => ['ROLE_USER', 'ROLE_PARTICIPANT'],
        ]);
    }

    /**
     * Copies the allocation sample under the imports base directory and returns its stored path.
     */
    private function storedSourceFile(): string
    {
        $importsBaseDir = (string) self::getContainer()->getParameter('app.imports_base_dir');
        $projectDir = (string) self::getContainer()->getParameter('kernel.project_dir');
        $targetDir = $importsBaseDir.'/_tests/'.(getenv('TEST_TOKEN') ?: '0').'/'.bin2hex(random_bytes(4));
        if (!is_dir($targetDir) && !mkdir($targetDir, 0775, true) && !is_dir($targetDir)) {
            self::fail('Unable to create imports test directory: '.$targetDir);
        }

        $absolutePath = $targetDir.'/allocation_import_sample.csv';
        self::assertTrue(copy(\dirname(__DIR__, 2).'/Fixtures/allocation_import_sample.csv', $absolutePath));
        $this->storedFiles[] = $absolutePath;

        return ltrim(substr($absolutePath, \strlen($projectDir)), '/');
    }
}
