<?php

declare(strict_types=1);

namespace App\Tests\Admin\Functional\Controller;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Entity\ImportReject;
use App\Import\Domain\Enum\ImportRunTrigger;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Domain\Enum\ImportType;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Import\Infrastructure\Repository\ImportRunRepository;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Admin import quality page (#2113): access, masking, links and "Reprocess all affected imports".
 * The counts themselves are covered by ImportQualityQueryTest.
 */
#[ResetDatabase]
final class ImportQualityControllerTest extends WebTestCase
{
    use ClockSensitiveTrait;
    use Factories;

    private const string URL = '/admin/operations/import-quality';

    private const string DEPARTMENT = 'REF_NOT_FOUND | Reference not found for "department" | field=department | value="%s"';

    private const string DEPARTMENT_REASON = 'REF_NOT_FOUND | Reference not found for "department"';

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

    public function testParticipantsCannotOpenThePageOrReprocess(): void
    {
        $client = self::createClient();
        self::mockTime('2026-12-08 12:00:00');
        $client->loginUser($this->participant());

        $client->request(Request::METHOD_GET, self::URL);
        self::assertResponseStatusCodeSame(403);

        $client->request(Request::METHOD_POST, self::URL.'/reprocess', ['field' => 'department', 'reason' => self::DEPARTMENT_REASON]);
        self::assertResponseStatusCodeSame(403);
    }

    public function testAdminSeesReasonsWithCatalogValuesAndMaskedFreeValues(): void
    {
        $client = $this->adminClient();
        $owner = $this->participant();
        $hospital = $this->hospital($owner, 'Klinikum Nord');
        $this->import($owner, $hospital, 'November export', [
            [\sprintf(self::DEPARTMENT, 'Geriatrie'), []],
            ['caseId: This value is too long. It should have 50 characters or less.', ['enr' => 'ENR-4711']],
            ['notes: This value is too long. It should have 2000 characters or less.', ['freitext' => 'Patient Max Mustermann']],
        ]);

        $crawler = $client->request(Request::METHOD_GET, self::URL);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-testid="import-quality-latest"]', 'November export');
        self::assertSelectorTextContains('[data-testid="import-quality-latest"]', 'Klinikum Nord');
        self::assertSame('3', $crawler->filter('[data-import-quality-kpi="rejected"]')->text());

        $reasons = $crawler->filter('[data-testid="import-quality-reasons"]');
        self::assertStringContainsString('Geriatrie', $reasons->text());
        self::assertStringContainsString('value present', $reasons->text());
        self::assertStringNotContainsString('ENR-4711', $crawler->text(), 'case numbers are never shown');
        self::assertStringNotContainsString('Mustermann', $crawler->text(), 'free text is never shown');

        $create = $crawler->filter('[data-import-quality-value="Geriatrie"] [data-import-quality-action="create"]');
        self::assertCount(1, $create);
        self::assertStringContainsString('prefillName=Geriatrie', (string) $create->attr('href'));
        self::assertCount(0, $crawler->filter('[data-import-quality-reason="caseId"] [data-import-quality-action="create"]'), 'no catalog for case numbers');

        $imports = (string) $crawler->filter('[data-import-quality-value="Geriatrie"] [data-import-quality-action="imports"]')->attr('href');
        parse_str((string) parse_url($imports, \PHP_URL_QUERY), $query);
        self::assertSame('/import', parse_url($imports, \PHP_URL_PATH));
        self::assertSame(['department', self::DEPARTMENT_REASON, 'Geriatrie', 'Allocation', '2026-11-09', '2026-12-08'], [
            $query['rejectField'] ?? null, $query['rejectReason'] ?? null, $query['rejectValue'] ?? null, $query['type'] ?? null, $query['periodFrom'] ?? null, $query['periodUntil'] ?? null,
        ]);
    }

    #[DataProvider('catalogs')]
    public function testCreateLinkPrefillsTheCatalogName(string $path, string $formName): void
    {
        $client = $this->adminClient();

        $crawler = $client->request(Request::METHOD_GET, $path.'?prefillName=Geriatrie');

        self::assertResponseIsSuccessful();
        self::assertSame('Geriatrie', $crawler->filter(\sprintf('input[name="%s[name]"]', $formName))->attr('value'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function catalogs(): iterable
    {
        yield 'department' => ['/admin/department/new', 'Department'];
        yield 'speciality' => ['/admin/speciality/new', 'Speciality'];
        yield 'dispatch area' => ['/admin/dispatch-area/new', 'DispatchArea'];
        yield 'assignment' => ['/admin/assignment/new', 'Assignment'];
        yield 'occasion' => ['/admin/occasion/new', 'Occasion'];
        yield 'secondary transport' => ['/admin/secondary-transport/new', 'SecondaryTransport'];
        yield 'infection' => ['/admin/infection/new', 'Infection'];
    }

    public function testNewCatalogFormWithoutPrefillStaysEmpty(): void
    {
        $crawler = $this->adminClient()->request(Request::METHOD_GET, '/admin/department/new');

        self::assertResponseIsSuccessful();
        self::assertEmpty($crawler->filter('input[name="Department[name]"]')->attr('value'));
    }

    public function testHospitalFilterAndPeriodLimitThePage(): void
    {
        $client = $this->adminClient();
        $owner = $this->participant();
        $north = $this->hospital($owner, 'Klinikum Nord');
        $south = $this->hospital($owner, 'Klinikum Süd');
        $this->import($owner, $north, 'North import', [[\sprintf(self::DEPARTMENT, 'Geriatrie'), []]]);
        $this->import($owner, $south, 'South import', [[\sprintf(self::DEPARTMENT, 'Palliativ'), []]]);

        $crawler = $client->request(Request::METHOD_GET, self::URL, ['hospital' => (string) $north->getId(), 'period' => '90']);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-testid="import-quality-latest"]', 'North import');
        self::assertSelectorTextNotContains('[data-testid="import-quality-latest"]', 'South import');
        self::assertSame((string) $north->getId(), $crawler->filter('#import-quality-hospital option[selected]')->attr('value'));
        self::assertSame('true', $crawler->filter('a[aria-current="true"]')->last()->attr('aria-current'));
        $form = $crawler->filter('[data-import-quality-value="Geriatrie"] form');
        self::assertSame('90', $form->filter('input[name="period"]')->attr('value'));
        self::assertSame((string) $north->getId(), $form->filter('input[name="hospital"]')->attr('value'));
    }

    public function testEmptyPeriodShowsHints(): void
    {
        $this->adminClient()->request(Request::METHOD_GET, self::URL);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-testid="import-quality-reasons"]', 'No rejected rows in this period.');
        self::assertSelectorTextContains('[data-testid="import-quality-latest"]', 'No imports in this period.');
    }

    public function testReprocessWithoutAffectedImportsReturnsToThePage(): void
    {
        $client = $this->adminClient();
        $owner = $this->participant();
        $this->import($owner, $this->hospital($owner, 'Klinikum Nord'), 'Only import', [[\sprintf(self::DEPARTMENT, 'Geriatrie'), []]]);
        $crawler = $client->request(Request::METHOD_GET, self::URL);
        $token = (string) $crawler->filter('[data-import-quality-value="Geriatrie"] form input[name="_token"]')->attr('value');

        $client->request(Request::METHOD_POST, self::URL.'/reprocess', ['_token' => $token, 'field' => 'department', 'reason' => self::DEPARTMENT_REASON, 'value' => 'Unknown', 'period' => '90', 'hospital' => '']);

        self::assertResponseRedirects();
        self::assertStringContainsString('period=90', (string) $client->getResponse()->headers->get('Location'));
        $client->followRedirect();
        self::assertSelectorTextContains('body', 'No import of this period has rejected rows with this reason any more.');
        self::assertSame(0, (int) self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM import_batch_run'));
    }

    public function testReprocessThatQueuesNothingReturnsToThePageWithTheSkipReason(): void
    {
        $client = $this->adminClient();
        $owner = $this->participant();
        $hospital = $this->hospital($owner, 'Klinikum Nord');
        $this->import($owner, $hospital, 'Without file', [[\sprintf(self::DEPARTMENT, 'Geriatrie'), []]], storeFile: false);
        $crawler = $client->request(Request::METHOD_GET, self::URL, ['hospital' => (string) $hospital->getId()]);

        $client->submit($crawler->filter('[data-import-quality-value="Geriatrie"] form')->form());

        self::assertResponseRedirects();
        self::assertStringContainsString('hospital='.$hospital->getId(), (string) $client->getResponse()->headers->get('Location'));
        $client->followRedirect();
        self::assertSelectorTextContains('body', '1 import was skipped: 1 without source file.');
    }

    public function testReprocessWithoutReasonIsABadRequest(): void
    {
        $client = $this->adminClient();
        $owner = $this->participant();
        $this->import($owner, $this->hospital($owner, 'Klinikum Nord'), 'Only import', [[\sprintf(self::DEPARTMENT, 'Geriatrie'), []]]);
        $crawler = $client->request(Request::METHOD_GET, self::URL);
        $token = (string) $crawler->filter('[data-import-quality-value="Geriatrie"] form input[name="_token"]')->attr('value');

        $client->request(Request::METHOD_POST, self::URL.'/reprocess', ['_token' => $token, 'field' => 'department']);

        self::assertResponseStatusCodeSame(400);
    }

    public function testDashboardChartLinksToThePage(): void
    {
        $crawler = $this->adminClient()->request(Request::METHOD_GET, '/admin?period=90');

        self::assertResponseIsSuccessful();
        self::assertStringContainsString(self::URL, (string) $crawler->filter('[data-testid="kpi-chart-link"]')->attr('href'));
        self::assertStringContainsString('period=90', (string) $crawler->filter('[data-controller="admin-kpi-chart"]')->attr('data-admin-kpi-chart-url-value'));
    }

    public function testReprocessAllQueuesEveryAffectedImportAsOneBatchAndReportsSkips(): void
    {
        $client = $this->adminClient();
        $owner = $this->participant();
        $hospital = $this->hospital($owner, 'Klinikum Nord');
        $first = $this->import($owner, $hospital, 'First', [[\sprintf(self::DEPARTMENT, 'Geriatrie'), []]]);
        $second = $this->import($owner, $hospital, 'Second', [[\sprintf(self::DEPARTMENT, 'Geriatrie'), []]]);
        $withoutFile = $this->import($owner, $hospital, 'Without file', [[\sprintf(self::DEPARTMENT, 'Geriatrie'), []]], storeFile: false);
        $other = $this->import($owner, $hospital, 'Other value', [[\sprintf(self::DEPARTMENT, 'Palliativ'), []]]);

        $crawler = $client->request(Request::METHOD_GET, self::URL);
        $form = $crawler->filter('[data-import-quality-value="Geriatrie"] form');
        self::assertStringContainsString('all 3 affected imports', (string) $form->attr('data-confirm-submit-message-value'));
        $client->submit($form->form());

        $batchId = (int) self::getContainer()->get(Connection::class)->fetchOne('SELECT MAX(id) FROM import_batch_run');
        self::assertResponseRedirects('/import?batch='.$batchId);
        $client->followRedirect();
        self::assertSelectorTextContains('body', '2 imports were queued for reprocessing.');
        self::assertSelectorTextContains('body', '1 import was skipped: 1 without source file.');

        $runs = self::getContainer()->get(ImportRunRepository::class);
        self::assertSame(ImportRunTrigger::BulkReprocess, $runs->findByImportId((int) $first->getId())[0]->getTrigger());
        self::assertSame(ImportRunTrigger::BulkReprocess, $runs->findByImportId((int) $second->getId())[0]->getTrigger());
        self::assertSame([], $runs->findByImportId((int) $withoutFile->getId()));
        self::assertSame([], $runs->findByImportId((int) $other->getId()), 'another value of the reason is not reprocessed');
    }

    public function testReprocessNeedsAValidToken(): void
    {
        $client = $this->adminClient();

        $client->request(Request::METHOD_POST, self::URL.'/reprocess', ['_token' => 'invalid', 'field' => 'department', 'reason' => self::DEPARTMENT_REASON]);

        self::assertResponseStatusCodeSame(403);
    }

    private function adminClient(): KernelBrowser
    {
        $client = self::createClient();
        self::mockTime('2026-12-08 12:00:00');
        $client->loginUser(UserFactory::new()->asAdmin()->create());

        return $client;
    }

    private function participant(): User
    {
        return UserFactory::createOne([
            'username' => 'quality-'.bin2hex(random_bytes(4)),
            'roles' => ['ROLE_USER', 'ROLE_PARTICIPANT'],
        ]);
    }

    private function hospital(User $owner, string $name): Hospital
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

    /**
     * @param list<array{0: string, 1: array<string, string>}> $rejects
     */
    private function import(User $creator, Hospital $hospital, string $name, array $rejects, bool $storeFile = true): Import
    {
        $import = ImportFactory::createOne([
            'createdAt' => new \DateTimeImmutable('2026-12-01 12:00:00'),
            'name' => $name,
            'hospital' => $hospital,
            'createdBy' => $creator,
            'type' => ImportType::ALLOCATION,
            'status' => ImportStatus::PARTIAL,
            'filePath' => $storeFile ? $this->storedSourceFile() : 'missing/allocation.csv',
            'runCount' => 1,
            'rowCount' => 10,
            'rowsPassed' => 10 - \count($rejects),
            'rowsRejected' => \count($rejects),
            'exportStartsAt' => new \DateTimeImmutable('2026-11-01 00:00:00'),
            'exportEndsAt' => new \DateTimeImmutable('2026-11-30 23:59:00'),
        ]);

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        foreach ($rejects as $line => [$message, $row]) {
            $reject = new ImportReject();
            $reject->setImport($import);
            $reject->setLineNumber($line + 2);
            $reject->setMessages([$message]);
            $reject->setRow($row);
            $entityManager->persist($reject);
        }
        $entityManager->flush();

        return $import;
    }

    private function storedSourceFile(): string
    {
        $importsBaseDir = (string) self::getContainer()->getParameter('app.imports_base_dir');
        $projectDir = (string) self::getContainer()->getParameter('kernel.project_dir');
        $targetDir = $importsBaseDir.'/_tests/'.(getenv('TEST_TOKEN') ?: '0').'/'.bin2hex(random_bytes(4));
        if (!is_dir($targetDir) && !mkdir($targetDir, 0775, true) && !is_dir($targetDir)) {
            self::fail('Unable to create imports test directory: '.$targetDir);
        }

        $absolutePath = $targetDir.'/allocation_import_sample.csv';
        self::assertTrue(copy(\dirname(__DIR__, 3).'/Import/Fixtures/allocation_import_sample.csv', $absolutePath));
        $this->storedFiles[] = $absolutePath;

        return ltrim(substr($absolutePath, \strlen($projectDir)), '/');
    }
}
