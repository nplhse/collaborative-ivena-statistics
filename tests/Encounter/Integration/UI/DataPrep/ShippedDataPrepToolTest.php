<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Integration\UI\DataPrep;

use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Encounter\Domain\Enum\EncounterGrantAction;
use App\Encounter\UI\DataPrep\DataPrepToolRenderer;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Enum\ImportStatus;
use App\Tests\Fixtures\Plugin\InpatientStay\InpatientStayDimension;
use App\Tests\Support\Encounter\EncounterImportRunner;
use App\Tests\Support\Encounter\EncounterTestFixtures;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * The shipped data preparation tool with two schema contributions (#1301): the HTML page the download serves is run
 * offline (tests/Encounter/DataPrep/run-shipped-tool.js: its own inline scripts, its bundled catalogs, no network)
 * once with the ORBIS MTS sample and once with the inpatient_stay PoC. The page is rendered once per class run and
 * each source is run once; the tests share the results.
 *
 * Moved/covered:
 * - the download itself → DataPrepToolControllerTest::testBetaUserDownloadsTheSelfContainedTool; here the page comes
 *   from DataPrepToolRenderer, as the download serves it;
 * - the content security policy of the page → DataPrepToolRendererTest::testTheContentSecurityPolicyAllowsOnlyTheUpdateCheckAndTheCatalog;
 * - the import of the ORBIS file: it equals the reference file (testTheOrbisFileEqualsTheReferenceFileOfTheToolCore),
 *   whose import is tested in tests/Encounter/Integration/Infrastructure/Import/DataPrepToolOutputImportTest
 *   ::testToolOutputForTheSyntheticSampleImportsWithoutRejects;
 * - the tool's version in the ORBIS manifest → testTheStayFileStartsWithTheManifestAndTheHeaderOfItsSchema (the same
 *   version in the stay manifest) and the reference file, which exchange-fixture.test.js writes with the released version.
 */
#[ResetDatabase]
final class ShippedDataPrepToolTest extends KernelTestCase
{
    use EncounterImportRunner;
    use EncounterTestFixtures;
    use Factories;

    private const string FIXTURES = __DIR__.'/../../../DataPrep/fixtures';

    private const string STAY_SOURCE = __DIR__.'/../../../../Fixtures/Plugin/InpatientStay/fixtures/inpatient_stay_poc.source.csv';

    private static ?string $directory = null;

    /** @var array<string, array{file: string, summary: array<string, mixed>}> */
    private static array $runs = [];

    private User $uploader;

    #[\Override]
    protected function setUp(): void
    {
        if (null === new ExecutableFinder()->find('node')) {
            self::markTestSkipped('Node.js is needed to run the shipped tool.');
        }

        self::bootKernel();
        // The departments the sample's local map points to (local-map.sample.json), bundled as department names.
        $this->uploader = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT', 'ROLE_ENCOUNTER_BETA']]);
        foreach (['Innere Medizin', 'Unfallchirurgie'] as $name) {
            DepartmentFactory::createOne(['name' => $name, 'createdBy' => $this->uploader]);
        }
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->removeEncounterFiles();
        parent::tearDown();
    }

    #[\Override]
    public static function tearDownAfterClass(): void
    {
        if (null !== self::$directory) {
            new Filesystem()->remove(self::$directory);
        }
        self::$directory = null;
        self::$runs = [];
        parent::tearDownAfterClass();
    }

    public function testTheToolDetectsTheOrbisProfileAndRunsOfflineWithItsBundledScriptsAndCatalogs(): void
    {
        $summary = $this->orbis()['summary'];

        self::assertSame(
            ['profile' => 'orbis-mts', 'schema' => 'ed_visit', 'rows' => 6, 'scripts' => 3, 'external' => false, 'catalogs' => ['mts-de', 'department-names']],
            array_intersect_key($summary, array_flip(['profile', 'schema', 'rows', 'scripts', 'external', 'catalogs'])),
        );
    }

    public function testTheOrbisFileEqualsTheReferenceFileOfTheToolCore(): void
    {
        $file = $this->orbis()['file'];

        self::assertStringEqualsFile(self::FIXTURES.'/orbis-mts-sample.ed_visit.csv', $file, 'ORBIS rows, fingerprints and manifest equal the reference file of the tool core');
    }

    public function testTheToolDetectsTheProfileOfTheStaySchema(): void
    {
        $summary = $this->stays()['summary'];

        self::assertSame(['profile' => 'inpatient-poc', 'schema' => 'inpatient_stay', 'rows' => 3], array_intersect_key($summary, array_flip(['profile', 'schema', 'rows'])));
    }

    public function testTheStayFileStartsWithTheManifestAndTheHeaderOfItsSchema(): void
    {
        $lines = explode("\n", $this->stays()['file']);

        self::assertSame(
            '#encounter-exchange;schema=inpatient_stay;schema_version=1;profile=inpatient-poc;profile_version=1;tool='.$this->toolVersion().';key_check='.$this->vectors()['keyCheck'].';fingerprint=inpatient-stay:v1;rows=3',
            $lines[0],
        );
        self::assertSame('stay_fingerprint;case_key;admitted_at;discharge_diagnosis;discharged_at', $lines[1]);
    }

    public function testTheStayFileLeavesOutTheNameAndTheBirthDate(): void
    {
        $file = $this->stays()['file'];

        self::assertStringNotContainsString('Testperson', $file);
        self::assertStringNotContainsString('01.02.1950', $file);
    }

    public function testTheStayHasTheCaseKeyOfTheEdVisitWithTheSameCaseNumberAndKey(): void
    {
        $file = $this->stays()['file'];

        // The case key of vector 1 of fingerprint-vectors.json.
        self::assertStringContainsString(';2bf3f27f2fc648f1fa7a509494a18f4d38bb2408aa15015865c5466f610d1ded;2026-10-05T10:05;I21.4;2026-10-12T11:00', $file);
    }

    public function testTheImportAcceptsTheStayFileWithoutRejects(): void
    {
        $hospital = $this->hospital($this->user());
        $this->encounterGrant($hospital, $this->uploader, [EncounterGrantAction::Upload]);
        $file = $this->stays()['file'];

        $importId = $this->uploadEncounterFile($hospital, $this->uploader, $file, 'shipped tool stays', schema: InpatientStayDimension::SCHEMA);

        $encounterImport = $this->encounterImportOf($importId);
        self::assertNull($encounterImport->getFileRejection());
        self::assertSame([3, 0], [$encounterImport->getInserted(), $encounterImport->getRejected()]);
        self::assertSame(ImportStatus::COMPLETED, $this->entityManager()->find(Import::class, $importId)?->getStatus());
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM import_reject WHERE import_id = ?', [$importId]));
    }

    /**
     * @return array{file: string, summary: array<string, mixed>}
     */
    private function orbis(): array
    {
        return self::$runs['orbis'] ??= $this->runTool(self::FIXTURES.'/orbis-mts-sample.csv', 'orbis.csv', self::FIXTURES.'/local-map.sample.json');
    }

    /**
     * @return array{file: string, summary: array<string, mixed>}
     */
    private function stays(): array
    {
        return self::$runs['stays'] ??= $this->runTool(self::STAY_SOURCE, 'stays.csv');
    }

    /**
     * @return array{file: string, summary: array<string, mixed>}
     */
    private function runTool(string $source, string $out, ?string $localMap = null): array
    {
        $directory = $this->directory();
        $process = new Process(array_values(array_filter([
            (string) new ExecutableFinder()->find('node'),
            \dirname(__DIR__, 3).'/DataPrep/run-shipped-tool.js',
            $directory.'/tool.html',
            $source,
            $directory.'/key.json',
            $directory.'/'.$out,
            $localMap,
        ])));
        $process->mustRun();
        /** @var array<string, mixed> $summary */
        $summary = json_decode($process->getOutput(), true, 512, \JSON_THROW_ON_ERROR);

        return ['file' => (string) file_get_contents($directory.'/'.$out), 'summary' => $summary];
    }

    /** The rendered page and the key file of the fingerprint vectors, written once per class run. */
    private function directory(): string
    {
        if (null === self::$directory) {
            $renderer = self::getContainer()->get(DataPrepToolRenderer::class);
            self::assertInstanceOf(DataPrepToolRenderer::class, $renderer);
            $directory = sys_get_temp_dir().'/shipped-data-prep-'.bin2hex(random_bytes(4));
            new Filesystem()->mkdir($directory);
            file_put_contents($directory.'/tool.html', $renderer->render());
            $vectors = $this->vectors();
            file_put_contents($directory.'/key.json', json_encode(['format' => 'encounter-key', 'version' => 1, 'label' => 'Test', 'created' => '2026-11-12', 'key' => $vectors['key'], 'check' => $vectors['keyCheck']], \JSON_THROW_ON_ERROR));
            self::$directory = $directory;
        }

        return self::$directory;
    }

    /**
     * @return array{key: string, keyCheck: string}
     */
    private function vectors(): array
    {
        /** @var array{key: string, keyCheck: string} $vectors */
        $vectors = json_decode((string) file_get_contents(self::FIXTURES.'/fingerprint-vectors.json'), true, 512, \JSON_THROW_ON_ERROR);

        return $vectors;
    }

    private function toolVersion(): string
    {
        $version = self::getContainer()->getParameter('app.encounter.data_prep.version');
        self::assertIsString($version);

        return $version;
    }
}
