<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Tests\Integration\DataFixtures\Infrastructure;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Encounter\Domain\Enum\EncounterGrantAction;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Enum\ImportStatus;
use App\Tests\Support\Encounter\EncounterTestFixtures;
use App\User\Domain\Entity\User;
use Cois\Plugin\EdVisit\DataFixtures\Application\EdVisitExport;
use Cois\Plugin\EdVisit\DataFixtures\Application\EncounterShares;
use Cois\Plugin\EdVisit\DataFixtures\Application\GeneratedEncounters;
use Cois\Plugin\EdVisit\DataFixtures\Application\PersistedVisit;
use Cois\Plugin\EdVisit\DataFixtures\Application\SyntheticEncounterExports;
use Cois\Plugin\EdVisit\DataFixtures\Application\SyntheticEncounterGenerator;
use Cois\Plugin\EdVisit\DataFixtures\Application\SyntheticEncounterKey;
use Cois\Plugin\EdVisit\DataFixtures\Application\SyntheticVisit;
use Cois\Plugin\EdVisit\DataFixtures\Infrastructure\SyntheticEncounterWriter;
use Cois\Plugin\EdVisit\Tests\Support\EdVisitImportRunner;
use Cois\Plugin\EdVisit\Tests\Support\HandMadeAllocations;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Generated encounter data through the #1048 import and the direct writer (#1052).
 *
 * The visits come from the 100 hand-made allocations of HandMadeAllocations, with 10 % late
 * assessments so that both overlapping exports contain some. Expected counts follow from the visits:
 * part 2 repeats the visits of days 11–20; those without late assessment are known visits, those with
 * a late assessment are new (other fingerprint) and reported as suspected duplicates.
 */
#[ResetDatabase]
final class SyntheticEncounterImportTest extends KernelTestCase
{
    use EdVisitImportRunner;
    use EncounterTestFixtures;
    use Factories;

    private const int SEED = 740;

    private Hospital $hospital;

    private User $uploader;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->hospital = $this->hospital($this->user());
        $this->uploader = $this->user();
        $this->encounterGrant($this->hospital, $this->uploader, [EncounterGrantAction::Upload]);
        foreach (HandMadeAllocations::DEPARTMENTS as $name) {
            DepartmentFactory::createOne(['name' => $name, 'createdBy' => $this->uploader]);
        }
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->removeEncounterFiles();
        parent::tearDown();
    }

    public function testOverlappingExportsImportWithoutRejectsAndReportLateAssessmentsAsSuspectedDuplicates(): void
    {
        $generated = $this->generate();
        $key = SyntheticEncounterKey::forHospital(self::SEED, (string) $this->hospital->getPublicId());
        [$first, $second] = SyntheticEncounterExports::overlapping($generated, new \DateTimeImmutable('2026-10-01'));
        [$known, $refilled] = $this->repeated($first, $second);
        self::assertGreaterThan(0, $known, 'Some visits of days 11–20 are known in part 2.');
        self::assertGreaterThan(0, $refilled, 'Some late assessments lie on days 11–20.');

        $firstId = $this->upload($first->content($key, $this->toolVersion()), 'part 1');
        $secondId = $this->upload($second->content($key, $this->toolVersion()), 'part 2');

        self::assertSame(ImportStatus::COMPLETED, $this->import($firstId)->getStatus());
        self::assertSame(ImportStatus::COMPLETED, $this->import($secondId)->getStatus());
        $this->assertCounts($firstId, inserted: \count($first->rows), duplicates: 0, suspected: 0);
        $this->assertCounts($secondId, inserted: \count($second->rows) - $known, duplicates: $known, suspected: $refilled);
        self::assertSame(\count($generated->visits) + $refilled, $this->encounterCount($firstId) + $this->encounterCount($secondId));
    }

    /**
     * One synthetic import of the month. Arrival routes by group: linked visits and EMS arrivals without
     * allocation are EMS, self-presenters and repeat visits self. The truth maps stored encounters to
     * allocations: same age, sex and ED admission as generated.
     */
    public function testTheWriterStoresEveryVisitWithItsTruth(): void
    {
        $generated = $this->generate();

        $persisted = $this->write($generated);

        self::assertCount(\count($generated->visits), $persisted);
        $importId = (int) $this->connection()->fetchOne('SELECT import_id FROM ed_visit WHERE encounter_id = ?', [$persisted[0]->encounterId]);
        self::assertSame('synthetic/encounters/seed-740/'.$this->hospital->getPublicId().'/2026-10.csv', $this->import($importId)->getFilePath());
        self::assertSame(\count($generated->visits), $this->encounterImportOf($importId)->getInserted());
        self::assertSame('synthetic', $this->encounterImportOf($importId)->getProfile());

        $counts = $generated->countsByKind();
        $unknown = $generated->count(static fn (SyntheticVisit $visit): bool => !\in_array($visit->cells['arrival_mode'], ['ambulance', 'patient_transport', 'physician_vehicle', 'self'], true));
        self::assertSame(
            ['ems' => $counts['linked'] + $counts['ems_without_allocation'], 'self' => $counts['self_presenter'] + $counts['repeat_visit'], 'unknown' => $unknown],
            array_map(intval(...), $this->connection()->fetchAllKeyValue('SELECT arrival_route, COUNT(*) FROM ed_visit WHERE import_id = ? GROUP BY arrival_route ORDER BY arrival_route', [$importId])),
        );

        foreach ($persisted as $visit) {
            $row = $this->connection()->fetchAssociative('SELECT e.age, e.sex, v.ed_admission_at FROM encounter e JOIN ed_visit v ON v.encounter_id = e.id WHERE e.id = ?', [$visit->encounterId]);
            self::assertIsArray($row);
            self::assertSame((int) $visit->visit->cells['age'], (int) $row['age']);
            self::assertSame($visit->visit->cells['sex'], $row['sex']);
            self::assertSame($visit->visit->edAdmissionAt()?->format('Y-m-d H:i:s'), $row['ed_admission_at']);
        }
        self::assertCount(85, array_filter($persisted, static fn (PersistedVisit $visit): bool => null !== $visit->trueAllocationId()));
    }

    public function testTheWriterRefusesToStoreTheVisitsTwice(): void
    {
        $generated = $this->generate();
        $this->write($generated);

        $this->expectException(\LogicException::class);
        $this->writer()->write($this->hospital, self::SEED, '2026-10-again', $generated, $this->owner(), new \DateTimeImmutable('2026-11-02 10:00'));
    }

    public function testWriterRefusesAHospitalWithEncounterDataUnderAnotherKey(): void
    {
        $this->connection()->executeStatement(
            "INSERT INTO encounter_key_state (hospital_id, key_generation, active_check_value, created_at) VALUES (?, 1, ?, '2026-11-01 10:00:00')",
            [$this->hospital->getId(), str_repeat('d', 64)],
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('another key');
        $this->write($this->generate());
    }

    private function generate(): GeneratedEncounters
    {
        $generator = self::getContainer()->get(SyntheticEncounterGenerator::class);
        self::assertInstanceOf(SyntheticEncounterGenerator::class, $generator);

        return $generator->generate(
            self::SEED,
            (string) $this->hospital->getPublicId(),
            new \DateTimeImmutable('2026-10-01'),
            new \DateTimeImmutable('2026-10-31'),
            HandMadeAllocations::october2026(),
            new EncounterShares(lateAssessment: 0.10),
        );
    }

    /**
     * @return list<PersistedVisit>
     */
    private function write(GeneratedEncounters $generated): array
    {
        return $this->writer()->write($this->hospital, self::SEED, '2026-10', $generated, $this->owner(), new \DateTimeImmutable('2026-11-01 10:00'));
    }

    private function owner(): User
    {
        $owner = $this->hospital->getOwner();
        self::assertInstanceOf(User::class, $owner);

        return $owner;
    }

    /**
     * Visits of the first export that the second repeats: without and with a late assessment.
     *
     * @return array{int, int}
     */
    private function repeated(EdVisitExport $first, EdVisitExport $second): array
    {
        $inFirst = array_fill_keys(array_map(spl_object_id(...), $first->visits()), true);
        $repeated = array_filter($second->visits(), static fn (SyntheticVisit $visit): bool => isset($inFirst[spl_object_id($visit)]));
        $refilled = \count(array_filter($repeated, static fn (SyntheticVisit $visit): bool => $visit->lateAssessment));

        return [\count($repeated) - $refilled, $refilled];
    }

    private function upload(string $content, string $name): int
    {
        return $this->uploadEncounterFile($this->hospital, $this->uploader, $content, $name);
    }

    private function assertCounts(int $importId, int $inserted, int $duplicates, int $suspected): void
    {
        $encounterImport = $this->encounterImportOf($importId);
        self::assertSame(
            ['inserted' => $inserted, 'duplicates' => $duplicates, 'skipped' => 0, 'rejected' => 0, 'suspected' => $suspected],
            [
                'inserted' => $encounterImport->getInserted(),
                'duplicates' => $encounterImport->getDuplicates(),
                'skipped' => $encounterImport->getSkipped(),
                'rejected' => $encounterImport->getRejected(),
                'suspected' => $encounterImport->getSuspectedDuplicates(),
            ],
        );
        self::assertNull($encounterImport->getFileRejection());
    }

    private function import(int $importId): Import
    {
        $this->entityManager()->clear();
        $import = $this->entityManager()->find(Import::class, $importId);
        self::assertNotNull($import);

        return $import;
    }

    private function writer(): SyntheticEncounterWriter
    {
        $writer = self::getContainer()->get(SyntheticEncounterWriter::class);
        self::assertInstanceOf(SyntheticEncounterWriter::class, $writer);

        return $writer;
    }

    private function toolVersion(): string
    {
        $version = self::getContainer()->getParameter('app.encounter.data_prep.version');
        self::assertIsString($version);

        return $version;
    }
}
