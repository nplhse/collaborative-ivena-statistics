<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Tests\Integration\Infrastructure\Import;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Encounter\Domain\Enum\EncounterGrantAction;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Enum\ImportStatus;
use App\Tests\Support\Encounter\EncounterTestFixtures;
use App\User\Domain\Entity\User;
use Cois\Plugin\EdVisit\Tests\Support\EdVisitImportRunner;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * End-to-end contract of the data preparation tool and the import (#1052): the file the tool core
 * writes for the synthetic ORBIS-like sample imports without file or row rejects.
 *
 * The file is produced by `tests/Encounter/DataPrep/exchange-fixture.test.js` (`npm run test:js`), which
 * regenerates it whenever the tool output changes; it is never edited by hand. The sample has eight
 * rows; the tool skips two (no case number, no time anchor) and writes six visits of five cases, one
 * case with two visits.
 */
#[ResetDatabase]
final class DataPrepToolOutputImportTest extends KernelTestCase
{
    use EdVisitImportRunner;
    use EncounterTestFixtures;
    use Factories;

    private const string FILE = __DIR__.'/../../../../../../tests/Encounter/DataPrep/fixtures/orbis-mts-sample.ed_visit.csv';

    private Hospital $hospital;

    private User $uploader;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->hospital = $this->hospital($this->user());
        $this->uploader = $this->user();
        $this->encounterGrant($this->hospital, $this->uploader, [EncounterGrantAction::Upload]);
        // The departments the sample's local map points to (local-map.sample.json).
        DepartmentFactory::createOne(['name' => 'Innere Medizin', 'createdBy' => $this->uploader]);
        DepartmentFactory::createOne(['name' => 'Unfallchirurgie', 'createdBy' => $this->uploader]);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->removeEncounterFiles();
        parent::tearDown();
    }

    public function testTheFixtureIsAnEdVisitExchangeFileOfTheOrbisProfile(): void
    {
        $content = $this->toolOutput();

        self::assertStringStartsWith('#encounter-exchange;schema=ed_visit;schema_version=1;profile=orbis-mts;', $content);
    }

    public function testToolOutputForTheSyntheticSampleImportsWithoutRejects(): void
    {
        $content = $this->toolOutput();

        $importId = $this->uploadEncounterFile($this->hospital, $this->uploader, $content, 'tool output');

        $encounterImport = $this->encounterImportOf($importId);
        self::assertNull($encounterImport->getFileRejection());
        self::assertSame(
            ['inserted' => 6, 'duplicates' => 0, 'skipped' => 0, 'rejected' => 0, 'suspected' => 0],
            [
                'inserted' => $encounterImport->getInserted(),
                'duplicates' => $encounterImport->getDuplicates(),
                'skipped' => $encounterImport->getSkipped(),
                'rejected' => $encounterImport->getRejected(),
                'suspected' => $encounterImport->getSuspectedDuplicates(),
            ],
        );
        $import = $this->entityManager()->find(Import::class, $importId);
        self::assertInstanceOf(Import::class, $import);
        self::assertSame(ImportStatus::COMPLETED, $import->getStatus());
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM import_reject WHERE import_id = ?', [$importId]));
        self::assertSame(
            ['Innere Medizin', 'Unfallchirurgie'],
            $this->connection()->fetchFirstColumn('SELECT d.name FROM ed_visit e JOIN department d ON d.id = e.admitting_department_id WHERE e.import_id = ? ORDER BY d.name', [$importId]),
        );

        // The invented diagram and the indicator the bundled catalog lacks become provisional entries (#1157).
        self::assertSame(['erfundenes_diagramm'], $this->connection()->fetchFirstColumn("SELECT code FROM encounter_mts_diagram WHERE status = 'provisional' ORDER BY code"));
        self::assertSame(['kuerzlich_aufgetretenes_problem'], $this->connection()->fetchFirstColumn("SELECT code FROM encounter_mts_indicator WHERE status = 'provisional' ORDER BY code"));
    }

    public function testUploadingTheSameOutputAgainOnlyFindsKnownVisits(): void
    {
        $this->uploadEncounterFile($this->hospital, $this->uploader, $this->toolOutput(), 'tool output');

        $again = $this->uploadEncounterFile($this->hospital, $this->uploader, $this->toolOutput(), 'tool output again');

        self::assertSame(6, $this->encounterImportOf($again)->getDuplicates());
        self::assertSame(0, $this->encounterImportOf($again)->getInserted());
    }

    private function toolOutput(): string
    {
        $content = file_get_contents(self::FILE);
        self::assertIsString($content);

        return $content;
    }
}
