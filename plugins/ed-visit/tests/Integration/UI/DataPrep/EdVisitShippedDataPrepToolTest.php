<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Tests\Integration\UI\DataPrep;

use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Encounter\UI\DataPrep\DataPrepToolRenderer;
use App\User\Domain\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * The shipped data preparation tool with the ed_visit contribution (#1301): the HTML page the download serves is run
 * offline with the ORBIS MTS sample (run-shipped-tool.js of the application tests: its own inline scripts, its
 * bundled catalogs, no network). The import of the file it writes: DataPrepToolOutputImportTest, through the
 * reference file that ed-visit-exchange-fixture.test.js writes.
 */
#[ResetDatabase]
final class EdVisitShippedDataPrepToolTest extends KernelTestCase
{
    use Factories;

    private const string FIXTURES = __DIR__.'/../../../JavaScript/DataPrep/fixtures';

    private const string RUNNER = __DIR__.'/../../../../../../tests/Encounter/DataPrep/run-shipped-tool.js';

    /** @var array{file: string, summary: array<string, mixed>}|null */
    private static ?array $run = null;

    #[\Override]
    protected function setUp(): void
    {
        if (null === new ExecutableFinder()->find('node')) {
            self::markTestSkipped('Node.js is needed to run the shipped tool.');
        }

        self::bootKernel();
        // The departments the sample's local map points to (local-map.sample.json), bundled as department names.
        $createdBy = UserFactory::createOne();
        foreach (['Innere Medizin', 'Unfallchirurgie'] as $name) {
            DepartmentFactory::createOne(['name' => $name, 'createdBy' => $createdBy]);
        }
    }

    #[\Override]
    public static function tearDownAfterClass(): void
    {
        self::$run = null;
        parent::tearDownAfterClass();
    }

    public function testTheToolDetectsTheOrbisProfileAndRunsOfflineWithItsBundledScriptsAndCatalogs(): void
    {
        $summary = $this->orbis()['summary'];

        self::assertSame(['profile' => 'orbis-mts', 'schema' => 'ed_visit', 'rows' => 6, 'external' => false], array_intersect_key($summary, array_flip(['profile', 'schema', 'rows', 'external'])));
        self::assertIsArray($summary['catalogs']);
        self::assertSame(['mts-de', 'department-names'], array_values(array_intersect($summary['catalogs'], ['mts-de', 'department-names'])), 'the catalogs of the contribution are parsed by the tool');
    }

    public function testTheOrbisFileEqualsTheReferenceFile(): void
    {
        $file = $this->orbis()['file'];

        self::assertStringEqualsFile(self::FIXTURES.'/orbis-mts-sample.ed_visit.csv', $file, 'ORBIS rows, fingerprints and manifest equal the reference file');
    }

    /**
     * Renders the page, writes the key file of the fingerprint vectors and runs the tool once per class run.
     *
     * @return array{file: string, summary: array<string, mixed>}
     */
    private function orbis(): array
    {
        if (null !== self::$run) {
            return self::$run;
        }

        $renderer = self::getContainer()->get(DataPrepToolRenderer::class);
        self::assertInstanceOf(DataPrepToolRenderer::class, $renderer);
        $directory = sys_get_temp_dir().'/shipped-data-prep-ed-visit-'.bin2hex(random_bytes(4));
        $filesystem = new Filesystem();
        $filesystem->mkdir($directory);
        try {
            file_put_contents($directory.'/tool.html', $renderer->render());
            /** @var array{key: string, keyCheck: string} $vectors */
            $vectors = json_decode((string) file_get_contents(self::FIXTURES.'/fingerprint-vectors.json'), true, 512, \JSON_THROW_ON_ERROR);
            file_put_contents($directory.'/key.json', json_encode(['format' => 'encounter-key', 'version' => 1, 'label' => 'Test', 'created' => '2026-11-12', 'key' => $vectors['key'], 'check' => $vectors['keyCheck']], \JSON_THROW_ON_ERROR));

            $process = new Process([
                (string) new ExecutableFinder()->find('node'),
                self::RUNNER,
                $directory.'/tool.html',
                self::FIXTURES.'/orbis-mts-sample.csv',
                $directory.'/key.json',
                $directory.'/orbis.csv',
                self::FIXTURES.'/local-map.sample.json',
            ]);
            $process->mustRun();
            /** @var array<string, mixed> $summary */
            $summary = json_decode($process->getOutput(), true, 512, \JSON_THROW_ON_ERROR);

            return self::$run = ['file' => (string) file_get_contents($directory.'/orbis.csv'), 'summary' => $summary];
        } finally {
            $filesystem->remove($directory);
        }
    }
}
