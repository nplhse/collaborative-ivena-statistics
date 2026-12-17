<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Integration\UI\DataPrep;

use App\Encounter\Domain\Enum\EncounterGrantAction;
use App\Encounter\UI\DataPrep\DataPrepToolRenderer;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Enum\ImportStatus;
use App\Tests\Fixtures\Plugin\InpatientStay\InpatientStayDimension;
use App\Tests\Fixtures\Plugin\InpatientStay\TestVisitDimension;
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
 * The shipped data preparation tool with two schema contributions of the test bundle (#1301, #2731): the HTML page
 * the download serves is run offline (tests/Encounter/DataPrep/run-shipped-tool.js: its own inline scripts, its
 * bundled catalogs, no network) once with the `test_visit` PoC and its local map and once with the `inpatient_stay`
 * PoC. The page is rendered once per class run and each source is run once; the tests share the results.
 *
 * Moved/covered:
 * - the download itself → DataPrepToolControllerTest::testBetaUserDownloadsTheSelfContainedTool; here the page comes
 *   from DataPrepToolRenderer, as the download serves it;
 * - the content security policy of the page → DataPrepToolRendererTest;
 * - the ORBIS MTS sample of the ed_visit contribution → EdVisitShippedDataPrepToolTest in the ED visit plugin.
 */
#[ResetDatabase]
final class ShippedDataPrepToolTest extends KernelTestCase
{
    use EncounterImportRunner;
    use EncounterTestFixtures;
    use Factories;

    private const string FIXTURES = __DIR__.'/../../../DataPrep/fixtures';

    private const string BUNDLE = __DIR__.'/../../../../Fixtures/Plugin/InpatientStay';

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
        $this->uploader = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT', 'ROLE_ENCOUNTER_BETA']]);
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

    public function testTheToolDetectsTheVisitProfileAndRunsOfflineWithItsBundledScriptsAndCatalogs(): void
    {
        $summary = $this->visits()['summary'];

        self::assertSame(['profile' => 'test-visit-poc', 'schema' => 'test_visit', 'rows' => 4, 'external' => false], array_intersect_key($summary, array_flip(['profile', 'schema', 'rows', 'external'])));
        self::assertIsArray($summary['catalogs']);
        self::assertSame(['test-visit-codes', 'test-visit-sex-names'], array_values(array_intersect($summary['catalogs'], ['test-visit-codes', 'test-visit-sex-names'])), 'the catalogs of the contribution are parsed by the tool');
    }

    public function testTheVisitFileStartsWithTheManifestAndTheHeaderOfItsSchema(): void
    {
        $lines = explode("\n", $this->visits()['file']);

        self::assertSame(
            '#encounter-exchange;schema=test_visit;schema_version=1;profile=test-visit-poc;profile_version=1;tool='.$this->toolVersion().';key_check='.$this->vectors()['keyCheck'].';fingerprint=test-visit:v1;rows=4',
            $lines[0],
        );
        self::assertSame('visit_fingerprint;case_key;arrived_at;age;sex', $lines[1]);
    }

    public function testTheVisitFileHasTheSexOfTheLocalMap(): void
    {
        $lines = explode("\n", $this->visits()['file']);

        // Row 2 of the sample says `w`, which only the local map knows.
        self::assertStringEndsWith(';2026-10-20T10:04;76;F', $lines[3]);
    }

    public function testTheImportAcceptsTheVisitFileWithoutRejects(): void
    {
        $hospital = $this->hospital($this->user());
        $this->encounterGrant($hospital, $this->uploader, [EncounterGrantAction::Upload]);
        $file = $this->visits()['file'];

        $importId = $this->uploadEncounterFile($hospital, $this->uploader, $file, 'shipped tool visits', schema: TestVisitDimension::SCHEMA);

        $encounterImport = $this->encounterImportOf($importId);
        self::assertNull($encounterImport->getFileRejection());
        self::assertSame([4, 0], [$encounterImport->getInserted(), $encounterImport->getRejected()]);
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

    public function testTheStayHasTheCaseKeyOfTheVisitWithTheSameCaseNumberAndKey(): void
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
    private function visits(): array
    {
        return self::$runs['visits'] ??= $this->runTool(self::BUNDLE.'/fixtures/test_visit_poc.source.csv', 'visits.csv', self::FIXTURES.'/test-visit-local-map.json');
    }

    /**
     * @return array{file: string, summary: array<string, mixed>}
     */
    private function stays(): array
    {
        return self::$runs['stays'] ??= $this->runTool(self::BUNDLE.'/fixtures/inpatient_stay_poc.source.csv', 'stays.csv');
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
