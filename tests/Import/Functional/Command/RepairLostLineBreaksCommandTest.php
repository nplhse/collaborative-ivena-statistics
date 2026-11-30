<?php

declare(strict_types=1);

namespace App\Tests\Import\Functional\Command;

use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Import\Application\Repair\LostLineBreakRepairService;
use App\Import\Domain\Enum\ImportType;
use App\Import\Infrastructure\Factory\ImportFactory;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Path;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * #1006: remarks stored before #1003 lost the line breaks of their quoted CSV field.
 *
 * Source file of the closure import, four records:
 * 1. remark "Zeile eins⏎Zeile zwei", stored flattened as "Zeile einsZeile zwei" → restored
 * 2. remark "Schon⏎richtig", stored with its line break → intact
 * 3. remark "a⏎b c" and 4. remark "ab⏎ c": both flatten to "ab c" → ambiguous, left unchanged
 *
 * A second closure import stores "Zeile einsZeile zwei" too; it has no source file and stays unchanged.
 */
#[ResetDatabase]
final class RepairLostLineBreaksCommandTest extends KernelTestCase
{
    use Factories;

    private ?string $sourceFile = null;

    protected function tearDown(): void
    {
        if (null !== $this->sourceFile && is_file($this->sourceFile)) {
            unlink($this->sourceFile);
        }

        parent::tearDown();
    }

    public function testRestoresFlattenedRemarksOfTheImportAndReportsTheRest(): void
    {
        self::bootKernel();
        [$importId, $otherImportId] = $this->arrange();
        $tester = new CommandTester(new Application(self::$kernel)->find('app:import:repair-lost-line-breaks'));

        $tester->execute(['--dry-run' => true, '--type' => 'Closure']);
        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('1 stored row(s) can be restored', $tester->getDisplay());
        self::assertSame('Zeile einsZeile zwei', $this->remarks($importId)[0], 'a dry run writes nothing');

        $tester->execute(['--type' => 'Closure']);
        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('Repair finished: 1 stored row(s) restored.', $tester->getDisplay());
        self::assertSame(["Zeile eins\nZeile zwei", "Schon\nrichtig", 'ab c'], $this->remarks($importId));
        self::assertSame(['Zeile einsZeile zwei'], $this->remarks($otherImportId), 'other imports are not touched');
    }

    public function testReportCountsPerField(): void
    {
        self::bootKernel();
        [$importId] = $this->arrange();

        $reports = self::getContainer()->get(LostLineBreakRepairService::class)->run(ImportType::CLOSURE, $importId, true);

        self::assertCount(1, $reports);
        $remark = $reports[0]->fields[0];
        self::assertSame(
            ['values' => 4, 'intact' => 1, 'affected' => 1, 'repaired' => 0, 'ambiguous' => 1],
            [
                'values' => $remark->valuesWithBreaks,
                'intact' => $remark->intactRows,
                'affected' => $remark->affectedRows,
                'repaired' => $remark->repairedRows,
                'ambiguous' => $remark->ambiguousValues,
            ],
        );
        self::assertSame(0, $reports[0]->fields[1]->valuesWithBreaks, 'internal remarks have no line breaks');
    }

    public function testFlattenJoinsLinesWithoutSeparator(): void
    {
        self::assertSame('Zeile einsZeile zwei', LostLineBreakRepairService::flatten("Zeile eins\nZeile zwei\n"));
    }

    /**
     * @return array{int, int} the import with a source file and the one without
     */
    private function arrange(): array
    {
        $projectDir = (string) self::getContainer()->getParameter('kernel.project_dir');
        $stored = 'var/imports/repair-line-breaks-'.bin2hex(random_bytes(4)).'.csv';
        $this->sourceFile = Path::join($projectDir, $stored);
        @mkdir(\dirname($this->sourceFile), 0775, true);
        file_put_contents($this->sourceFile, implode("\n", [
            '"Bemerkung";"Krankenhausinterne Bemerkung"',
            "\"Zeile eins\nZeile zwei\";\"\"",
            "\"Schon\nrichtig\";\"\"",
            "\"a\nb c\";\"\"",
            "\"ab\n c\";\"intern\"",
            '',
        ]));

        $hospital = HospitalFactory::createOne();
        $import = ImportFactory::createOne(['type' => ImportType::CLOSURE, 'hospital' => $hospital, 'filePath' => $stored]);
        $other = ImportFactory::createOne(['type' => ImportType::CLOSURE, 'hospital' => $hospital, 'filePath' => 'var/imports/missing-line-breaks.csv']);
        $speciality = (int) SpecialityFactory::createOne()->getId();
        $department = (int) DepartmentFactory::createOne()->getId();

        foreach (['Zeile einsZeile zwei', "Schon\nrichtig", 'ab c'] as $remark) {
            $this->interval((int) $import->getId(), (int) $hospital->getId(), $speciality, $department, $remark);
        }
        $this->interval((int) $other->getId(), (int) $hospital->getId(), $speciality, $department, 'Zeile einsZeile zwei');

        return [(int) $import->getId(), (int) $other->getId()];
    }

    private function interval(int $importId, int $hospitalId, int $specialityId, int $departmentId, string $remark): void
    {
        self::getContainer()->get(Connection::class)->insert('closure_interval', [
            'import_id' => $importId,
            'hospital_id' => $hospitalId,
            'speciality_id' => $specialityId,
            'department_id' => $departmentId,
            'starts_at' => '2025-06-01 08:00:00',
            'ends_at' => '2025-06-01 10:00:00',
            'care_level' => 'emergency',
            'reason' => 'emergency_department_overload',
            'facility_kind' => 'clinic',
            'remark' => $remark,
            'source_recorded_at' => '2025-06-01 08:00:00',
            'source_changed_at' => '2025-06-01 08:00:00',
        ]);
    }

    /**
     * @return list<mixed>
     */
    private function remarks(int $importId): array
    {
        return self::getContainer()->get(Connection::class)->fetchFirstColumn(
            'SELECT remark FROM closure_interval WHERE import_id = :id ORDER BY id',
            ['id' => $importId],
        );
    }
}
