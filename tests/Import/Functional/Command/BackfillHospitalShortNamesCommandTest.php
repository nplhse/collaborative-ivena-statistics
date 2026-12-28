<?php

declare(strict_types=1);

namespace App\Tests\Import\Functional\Command;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Entity\HospitalShortName;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Import\Domain\Enum\ImportType;
use App\Import\Domain\ValueObject\ImportShortNameReport;
use App\Import\Infrastructure\Factory\ImportFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * The backfill command over stored files (#2646), with an invented catalog: "Klinikum Nord" and "Kreiskrankenhaus Süd".
 *
 * Nord's allocation file holds "Klinikum Nord" (assigned to Nord), "Unbekanntes Haus" (no similar catalog name) and
 * "Kreiskrankenhaus Süd" (Süd's catalog name, found only in Nord's files: a conflict). Süd's closure file holds
 * "KKH Süd" (assigned to Süd). A file whose raw data was removed and a file missing on disk are not read.
 */
#[ResetDatabase]
final class BackfillHospitalShortNamesCommandTest extends KernelTestCase
{
    private string $directory;
    private Hospital $nord;
    private Hospital $sued;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->directory = self::getContainer()->getParameter('app.imports_base_dir').'/short-names-command-test';
        new Filesystem()->mkdir($this->directory);

        $this->nord = HospitalFactory::createOne(['name' => 'Klinikum Nord']);
        $this->sued = HospitalFactory::createOne(['name' => 'Kreiskrankenhaus Süd']);
        $this->import($this->nord, ImportType::ALLOCATION, $this->csv('nord.csv', ['Klinikum Nord', 'Klinikum Nord', 'Unbekanntes Haus', 'Kreiskrankenhaus Süd']));
        $this->import($this->sued, ImportType::CLOSURE, $this->csv('sued.csv', ['KKH Süd']));
        $this->import($this->sued, ImportType::ALLOCATION, $this->directory.'/missing.csv');
        $this->import($this->sued, ImportType::ALLOCATION, $this->csv('removed.csv', ['Removed Name']))
            ->markRawDataRemoved(new \DateTimeImmutable('2026-12-01'), []);
        self::getContainer()->get(EntityManagerInterface::class)->flush();
    }

    #[\Override]
    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
        parent::tearDown();
    }

    public function testDryRunReportsTheDecisionsAndStoresNothing(): void
    {
        $tester = $this->backfill([]);

        // SymfonyStyle wraps long lines; compare with the whitespace collapsed.
        $display = (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
        self::assertStringContainsString('Files read: 2, missing: 1. Names: 4 (new: 4, of them assigned: 2, unassigned: 2). Conflicts with catalog names: 1.', $display);
        self::assertStringContainsString('unassigned: no similar catalog name', $display);
        self::assertStringContainsString('The short name "Kreiskrankenhaus Süd" is the catalog name of Kreiskrankenhaus Süd', $display);
        // One row each of the two names that stay unassigned; both are in the file of Klinikum Nord.
        self::assertStringContainsString('Unassigned names per hospital', $display);
        self::assertMatchesRegularExpression('/Klinikum Nord \[\d+\] Kreiskrankenhaus Süd \(1\), Unbekanntes Haus \(1\) 2 /', $display);
        self::assertStringNotContainsString('Removed Name', $display);
        self::assertStringContainsString('Dry run', $display);
        self::assertSame(0, $this->shortNames()->count([]));
    }

    public function testTheReportSaysWhenNoNameIsOpen(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->createQuery('DELETE FROM '.\App\Import\Domain\Entity\Import::class.' i WHERE i.hospital = :nord')->execute(['nord' => $this->nord]);
        $west = HospitalFactory::createOne(['name' => 'Haus West']);
        $this->import($west, ImportType::ALLOCATION, $this->csv('west.csv', ['Klinik am See', 'Klinik am See']));

        $display = (string) preg_replace('/\s+/', ' ', $this->backfill([])->getDisplay());

        self::assertStringContainsString('assigned: only name in the files of the hospital', $display);
        self::assertStringContainsString('Every short name in the stored files belongs to a hospital.', $display);
        self::assertStringNotContainsString('Unassigned names per hospital', $display);
    }

    public function testForceStoresTheNamesAndASecondRunKeepsThem(): void
    {
        $this->backfill(['--apply' => true]);

        $nord = $this->shortNames()->findOneBy(['normalizedName' => 'klinikum nord']);
        $sued = $this->shortNames()->findOneBy(['normalizedName' => 'kkh süd']);
        self::assertSame($this->nord->getId(), $nord?->getHospital()?->getId());
        self::assertSame($this->sued->getId(), $sued?->getHospital()?->getId());
        self::assertNull($this->shortNames()->findOneBy(['normalizedName' => 'unbekanntes haus'])?->getHospital());

        $display = (string) preg_replace('/\s+/', ' ', $this->backfill(['--apply' => true])->getDisplay());
        self::assertStringContainsString('Names: 4 (new: 0, of them assigned: 0, unassigned: 0)', $display);
        self::assertStringContainsString('kept', $display);
        self::assertSame(4, $this->shortNames()->count([]));
    }

    public function testImportsThatStillHoldRowsOfAnotherHospitalAreListedUntilTheyRunAgain(): void
    {
        $import = $this->import($this->nord, ImportType::ALLOCATION, $this->csv('mixed.csv', ['Klinikum Nord', 'KKH Süd', 'KKH Süd']));

        $display = (string) preg_replace('/\s+/', ' ', $this->backfill([])->getDisplay());
        self::assertMatchesRegularExpression(\sprintf('/ %d Allocation Klinikum Nord \[\d+\] Kreiskrankenhaus Süd \[\d+\] \(2\) /', $import->getId()), $display);
        self::assertStringContainsString('app:import:requeue-all --import='.$import->getId(), $display);

        // The next run skips the two rows and reports them.
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->find(\App\Import\Domain\Entity\Import::class, $import->getId())?->applyShortNameReport(new ImportShortNameReport([(int) $this->sued->getId() => 2]));
        $em->flush();

        self::assertStringNotContainsString('Imports with rows of other hospitals', $this->backfill([])->getDisplay());
    }

    /**
     * @param array<string, mixed> $input
     */
    private function backfill(array $input): CommandTester
    {
        $tester = new CommandTester(new Application(self::$kernel)->find('app:import:backfill-short-names'));
        $tester->execute($input);
        $tester->assertCommandIsSuccessful();
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        return $tester;
    }

    /**
     * @return \Doctrine\ORM\EntityRepository<HospitalShortName>
     */
    private function shortNames(): \Doctrine\ORM\EntityRepository
    {
        return self::getContainer()->get(EntityManagerInterface::class)->getRepository(HospitalShortName::class);
    }

    private function import(Hospital $hospital, ImportType $type, string $path): \App\Import\Domain\Entity\Import
    {
        return ImportFactory::createOne(['hospital' => $hospital, 'type' => $type, 'filePath' => $path]);
    }

    /**
     * @param list<string> $shortNames
     */
    private function csv(string $file, array $shortNames): string
    {
        $path = $this->directory.'/'.$file;
        $lines = ['"Krankenhaus-Kurzname";"Alter"'];
        foreach ($shortNames as $shortName) {
            $lines[] = \sprintf('"%s";"50"', $shortName);
        }
        file_put_contents($path, implode("\n", $lines)."\n");

        return $path;
    }
}
