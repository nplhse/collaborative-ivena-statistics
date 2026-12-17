<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Integration\Fixtures\Plugin\InpatientStay;

use App\Allocation\Domain\Entity\Hospital;
use App\Encounter\Domain\Enum\EncounterGrantAction;
use App\Import\Domain\Entity\Import;
use App\Tests\Fixtures\Plugin\InpatientStay\InpatientStayDimension;
use App\Tests\Fixtures\Plugin\InpatientStay\TestVisitDimension;
use App\Tests\Support\Encounter\EncounterFileBuilder;
use App\Tests\Support\Encounter\EncounterImportRunner;
use App\Tests\Support\Encounter\EncounterTestFixtures;
use App\Tests\Support\Encounter\TestVisitFileBuilder;
use App\User\Domain\Entity\User;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * The test-only schema `test_visit` (#2714) creates encounters through the real import, so core tests can cover the
 * encounter flow without a shipped plugin.
 */
#[ResetDatabase]
final class TestVisitSchemaTest extends KernelTestCase
{
    use EncounterImportRunner;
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

    public function testEveryNewVisitCreatesItsEncounter(): void
    {
        $importId = $this->upload(TestVisitFileBuilder::create()
            ->visit('a', '2026-10-12T08:15')
            ->visit('b', '2026-10-12T09:40', overrides: ['age' => '71', 'sex' => 'M']));

        $encounters = $this->encounters($importId);

        self::assertSame(['a', 'b'], array_keys($encounters));
        self::assertSame(
            ['case_key' => TestVisitFileBuilder::caseKey('b'), 'anchor_at' => '2026-10-12 09:40:00', 'age' => 71, 'sex' => 'M'],
            $this->connection()->fetchAssociative('SELECT case_key, anchor_at, age, sex FROM encounter WHERE id = ?', [$encounters['b']]),
        );
        self::assertSame(2, $this->encounterImportOf($importId)->getInserted());
    }

    public function testAKnownVisitInASecondFileCreatesNoSecondEncounter(): void
    {
        $this->upload(TestVisitFileBuilder::create()->visit('a', '2026-10-12T08:15'));

        $secondImportId = $this->upload(TestVisitFileBuilder::create()->visit('a', '2026-10-12T08:15')->visit('c', '2026-10-12T11:00'));

        self::assertSame(['c'], array_keys($this->encounters($secondImportId)));
        self::assertSame(2, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM encounter'));
    }

    public function testReprocessingKeepsTheEncounterOfAVisitStillInTheFile(): void
    {
        $importId = $this->upload(TestVisitFileBuilder::create()->visit('a', '2026-10-12T08:15')->visit('b', '2026-10-12T09:40'));
        $before = $this->encounters($importId);
        $this->replaceSourceFile($importId, TestVisitFileBuilder::create()->visit('a', '2026-10-12T08:15', overrides: ['age' => '55'])->visit('c', '2026-10-12T11:00')->build());

        $this->runEncounterImport($importId);

        $after = $this->encounters($importId);
        self::assertSame(['a', 'c'], array_keys($after));
        self::assertSame($before['a'], $after['a']);
        self::assertSame(55, $this->connection()->fetchOne('SELECT age FROM encounter WHERE id = ?', [$after['a']]));
        self::assertSame(1, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM encounter WHERE id = ?', [$before['b']]), 'The removed visit\'s encounter stays for the cleanup.');
    }

    public function testAStayOfTheSameCaseAttachesToTheVisitsEncounter(): void
    {
        $visitImportId = $this->upload(TestVisitFileBuilder::create()->visit('a', '2026-10-12T08:15'));
        $stayImportId = $this->uploadEncounterFile($this->hospital, $this->uploader, EncounterFileBuilder::for(InpatientStayDimension::SCHEMA, InpatientStayDimension::header(), InpatientStayDimension::FINGERPRINT_RULE)
            ->row(['stay_fingerprint' => hash('sha256', 'stay|1'), 'case_key' => TestVisitFileBuilder::caseKey('a'), 'admitted_at' => '2026-10-12T10:05'])
            ->build(), 'stays', schema: InpatientStayDimension::SCHEMA);

        self::assertSame(
            $this->encounters($visitImportId)['a'],
            (int) $this->connection()->fetchOne('SELECT encounter_id FROM test_inpatient_stay WHERE import_id = ?', [$stayImportId]),
        );
    }

    private function upload(TestVisitFileBuilder $file): int
    {
        return $this->uploadEncounterFile($this->hospital, $this->uploader, $file->build(), 'visits', schema: TestVisitDimension::SCHEMA);
    }

    /**
     * @return array<string, int> encounter id by visit label (labels a to d)
     */
    private function encounters(int $importId): array
    {
        $ids = [];
        foreach (['a', 'b', 'c', 'd'] as $label) {
            $id = $this->connection()->fetchOne('SELECT encounter_id FROM test_visit WHERE import_id = ? AND visit_fingerprint = ?', [$importId, TestVisitFileBuilder::fingerprint($label)]);
            if (false !== $id) {
                $ids[$label] = (int) $id;
            }
        }

        return $ids;
    }

    private function replaceSourceFile(int $importId, string $content): void
    {
        $this->entityManager()->clear();
        $import = $this->entityManager()->find(Import::class, $importId);
        self::assertInstanceOf(Import::class, $import);
        new Filesystem()->dumpFile($this->projectDir().'/'.$import->getFilePath(), $content);
    }
}
