<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Tests\Integration\Infrastructure\Import;

use App\Allocation\Domain\Entity\Hospital;
use App\Encounter\Domain\Enum\EncounterGrantAction;
use App\Tests\Support\Encounter\EncounterTestFixtures;
use App\User\Domain\Entity\User;
use Cois\Plugin\EdVisit\Tests\Support\EdVisitFileBuilder;
use Cois\Plugin\EdVisit\Tests\Support\EdVisitImportRunner;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Suspected duplicates of ED visits through the import run (ADR 029): a new visit of a known case within 15 minutes of
 * an earlier visit is reported, never merged. Moved from the core EncounterImportRunTest (#2714).
 */
#[ResetDatabase]
final class EdVisitSuspectedDuplicateImportTest extends KernelTestCase
{
    use EdVisitImportRunner;
    use EncounterTestFixtures;
    use Factories;

    private Hospital $hospital;

    private User $uploader;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->hospital = $this->hospital($this->user());
        $this->uploader = $this->user();
        $this->encounterGrant($this->hospital, $this->uploader, [EncounterGrantAction::Upload]);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->removeEncounterFiles();
        parent::tearDown();
    }

    public function testChangedAnchorWithinFifteenMinutesIsReportedAsSuspectedDuplicate(): void
    {
        $first = $this->upload(EdVisitFileBuilder::create()
            ->visit('case-1 at 08:15', '2026-10-01T08:15', case: 'case-1')
            ->visit('case-2 at 10:00', '2026-10-01T10:00', case: 'case-2'), 'first');

        // case-1: assessment entered later, so the anchor (and fingerprint) changed by 12 minutes.
        // case-2: a second visit of the same case 16 minutes later is no suspected duplicate.
        $second = $this->upload(EdVisitFileBuilder::create()
            ->visit('case-1 at 08:27', '2026-10-01T08:27', case: 'case-1')
            ->visit('case-2 at 10:16', '2026-10-01T10:16', case: 'case-2'), 'second');

        self::assertSame([2, 1], [$this->encounterImportOf($second)->getInserted(), $this->encounterImportOf($second)->getSuspectedDuplicates()]);
        $reports = $this->connection()->fetchAllAssociative(
            'SELECT sd.line_number, sd.anchor_difference_minutes, sd.encounter_id, sd.existing_encounter_id FROM encounter_suspected_duplicate sd WHERE sd.import_id = ?',
            [$second],
        );
        self::assertSame([[
            'line_number' => 3,
            'anchor_difference_minutes' => 12,
            'encounter_id' => $this->visitIdsOfImport($second, 'case-1 at 08:27')['case-1 at 08:27'],
            'existing_encounter_id' => $this->visitIdsOfImport($first, 'case-1 at 08:15')['case-1 at 08:15'],
        ]], $reports);
        // Never merged: both visits exist.
        self::assertSame(2, $this->encounterCount($first));
        self::assertSame(2, $this->encounterCount($second));
    }

    public function testReprocessReportsTheSuspectedDuplicatesOfTheImportOnce(): void
    {
        $this->upload(EdVisitFileBuilder::create()->visit('b', '2026-10-01T09:00', case: 'case-b'), 'first');
        $second = $this->upload(EdVisitFileBuilder::create()
            ->visit('b', '2026-10-01T09:00', case: 'case-b')
            ->visit('b later', '2026-10-01T09:10', case: 'case-b'), 'second');

        $this->runEncounterImport($second);

        self::assertSame(1, $this->encounterImportOf($second)->getSuspectedDuplicates());
        self::assertSame(1, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM encounter_suspected_duplicate WHERE import_id = ?', [$second]));
    }

    private function upload(EdVisitFileBuilder $file, string $name): int
    {
        return $this->uploadEncounterFile($this->hospital, $this->uploader, $file->build(), $name);
    }
}
