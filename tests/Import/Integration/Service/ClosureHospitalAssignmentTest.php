<?php

declare(strict_types=1);

namespace App\Tests\Import\Integration\Service;

use App\Allocation\Domain\Entity\ClosureInterval;
use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Entity\HospitalShortName;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Application\Message\ImportClosuresMessage;
use App\Import\Application\MessageHandler\ImportClosuresMessageHandler;
use App\Import\Application\Service\ImportRunLifecycle;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Entity\ImportReject;
use App\Import\Domain\Enum\ImportRunTrigger;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Domain\Enum\ImportType;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Filesystem\Filesystem;

final class ClosureHospitalAssignmentTest extends DatabaseKernelTestCase
{
    private EntityManagerInterface $em;

    private ImportClosuresMessageHandler $handler;

    /** @var list<string> directories with the CSV files of this test, removed afterwards */
    private array $csvDirs = [];

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->csvDirs);
        parent::tearDown();
    }

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->handler = self::getContainer()->get(ImportClosuresMessageHandler::class);
        UserFactory::createOne();
        SpecialityFactory::createOne(['name' => 'Innere Medizin']);
        DepartmentFactory::createOne(['name' => 'Kardiologie']);
    }

    public function testDifferentShortNameUsesTheSelectedHospital(): void
    {
        $owner = $this->betaOwner();
        $marburg = $this->hospitalOwnedBy($owner, 'Universitätsklinikum Nordstadt und Südstadt, Standort Südstadt');
        $kassel = $this->hospitalOwnedBy($this->betaOwner(), 'Klinikum Weststadt');
        $id = $this->storeImport($owner, $marburg, [
            $this->row('Universitätsklinikum Südstadt'),
        ]);

        $this->handler->__invoke($this->uploadMessage($id));

        $this->em->clear();
        $import = $this->em->find(Import::class, $id);
        self::assertInstanceOf(Import::class, $import);
        self::assertSame(ImportStatus::COMPLETED, $import->getStatus());
        self::assertSame(1, $import->getRowsPassed());
        self::assertSame(0, $import->getRowsRejected());
        self::assertSame('Universitätsklinikum Südstadt', $import->getShortNameReport()?->assignedName);

        $intervals = $this->em->getRepository(ClosureInterval::class)->findBy(['import' => $id]);
        self::assertCount(1, $intervals);
        self::assertSame($marburg->getId(), $intervals[0]->getHospital()?->getId());
        self::assertSame([], $this->em->getRepository(ClosureInterval::class)->findBy(['hospital' => $kassel->getId()]));
        self::assertSame(
            'Universitätsklinikum Nordstadt und Südstadt, Standort Südstadt',
            $this->em->find(Hospital::class, $marburg->getId())?->getName(),
        );
    }

    /** A short name stored for another hospital skips the row and reports it (#2669); nothing is rejected. */
    public function testShortNameOfAnotherHospitalIsSkippedAndReported(): void
    {
        $owner = $this->betaOwner();
        $marburg = $this->hospitalOwnedBy($owner, 'Universitätsklinikum Nordstadt und Südstadt, Standort Südstadt');
        $kassel = $this->hospitalOwnedBy($this->betaOwner(), 'Klinikum Weststadt');
        $this->alias('KH Weststadt', $kassel);
        $id = $this->storeImport($owner, $marburg, [
            $this->row('KH Weststadt'),
        ]);

        $this->handler->__invoke($this->uploadMessage($id));

        $import = $this->freshImport($id);
        // No row is left for the selected hospital, so the run fails like an empty file.
        self::assertSame(ImportStatus::FAILED, $import->getStatus());
        self::assertSame(0, $import->getRowCount());
        self::assertSame(0, $import->getRowsRejected());
        self::assertSame([$kassel->getId() => 1], $import->getShortNameReport()?->otherHospitalRows);
        self::assertSame([], $this->em->getRepository(ClosureInterval::class)->findBy(['import' => $id]));
        self::assertSame([], $this->em->getRepository(ImportReject::class)->findBy(['import' => $id]));
    }

    /**
     * Several short names (#2491, #2669): only rows with the selected hospital's short name are stored; the row
     * with another hospital's short name and the row with an unknown name (#3404) are skipped and reported.
     */
    public function testSeveralShortNamesKeepOnlyTheSelectedHospitalsRows(): void
    {
        $owner = $this->betaOwner();
        $marburg = $this->hospitalOwnedBy($owner, 'Universitätsklinikum Nordstadt und Südstadt, Standort Südstadt');
        $kassel = $this->hospitalOwnedBy($this->betaOwner(), 'Klinikum Weststadt');
        $this->alias('Universitätsklinikum Südstadt', $marburg);
        $this->alias('KH Weststadt', $kassel);
        $id = $this->storeImport($owner, $marburg, [
            $this->row('Universitätsklinikum Südstadt', '01.01.2026'),
            $this->row('Universitätsklinikum Südstadt', '02.01.2026'),
            $this->row('UKS Standort Süd', '03.01.2026'),
            $this->row('KH Weststadt', '04.01.2026'),
        ]);

        $this->handler->__invoke($this->uploadMessage($id));

        $import = $this->freshImport($id);
        self::assertSame(ImportStatus::COMPLETED, $import->getStatus());
        self::assertSame(2, $import->getRowCount(), 'the skipped rows are not counted');
        self::assertSame(2, $import->getRowsPassed());
        self::assertSame(0, $import->getRowsRejected());
        self::assertSame([$kassel->getId() => 1], $import->getShortNameReport()?->otherHospitalRows);
        self::assertSame(['UKS Standort Süd' => 1], $import->getShortNameReport()->unknownNameRows);

        $intervals = $this->em->getRepository(ClosureInterval::class)->findBy(['import' => $id]);
        self::assertCount(2, $intervals);
        foreach ($intervals as $interval) {
            self::assertSame($marburg->getId(), $interval->getHospital()?->getId());
        }
    }

    /**
     * The only name of the file is the catalog name of another hospital, so it is not assigned to the selected one: a
     * file uploaded for the wrong hospital is reported and not imported (#3404).
     */
    public function testTheOnlyNameOfAFileIsNotAssignedWhenItIsTheNameOfAnotherHospital(): void
    {
        $owner = $this->betaOwner();
        $marburg = $this->hospitalOwnedBy($owner, 'Universitätsklinikum Nordstadt und Südstadt, Standort Südstadt');
        $this->hospitalOwnedBy($this->betaOwner(), 'Klinikum Weststadt');
        $id = $this->storeImport($owner, $marburg, [
            $this->row('Klinikum Weststadt'),
        ]);

        $this->handler->__invoke($this->uploadMessage($id));

        $import = $this->freshImport($id);
        self::assertSame(ImportStatus::FAILED, $import->getStatus());
        self::assertSame(0, $import->getRowCount());
        self::assertNull($import->getShortNameReport()?->assignedName);
        self::assertSame(['Klinikum Weststadt' => 1], $import->getShortNameReport()->unknownNameRows);
    }

    private function alias(string $name, Hospital $hospital): void
    {
        $this->em->persist(new HospitalShortName($name, $this->em->getReference(Hospital::class, $hospital->getId())));
        $this->em->flush();
    }

    private function freshImport(int $id): Import
    {
        $this->em->clear();
        $import = $this->em->find(Import::class, $id);
        self::assertInstanceOf(Import::class, $import);

        return $import;
    }

    private function betaOwner(): User
    {
        return UserFactory::createOne([
            'username' => 'closure-hospital-'.bin2hex(random_bytes(4)),
            'roles' => ['ROLE_USER', 'ROLE_PARTICIPANT'],
        ]);
    }

    private function hospitalOwnedBy(User $owner, string $name): Hospital
    {
        $state = StateFactory::createOne();
        $dispatch = DispatchAreaFactory::createOne(['state' => $state]);

        return HospitalFactory::createOne([
            'name' => $name,
            'owner' => $owner,
            'state' => $state,
            'dispatchArea' => $dispatch,
        ]);
    }

    /**
     * @param list<string> $rows
     */
    private function storeImport(User $owner, Hospital $hospital, array $rows): int
    {
        $csv = "Krankenhaus-Kurzname;Fachgebiet;Fachbereich;Behandlungsdringlichkeit;Datum (Schließungs-Beginn);Uhrzeit (Schließungs-Beginn);Schließungs-Dauer (Minuten);Datum (Schließungs-Ende);Uhrzeit (Schließungs-Ende);Grund;Eingetragen am;Geändert am;Typ\n";
        $csv .= implode("\n", $rows)."\n";

        $importsBaseDir = (string) self::getContainer()->getParameter('app.imports_base_dir');
        $projectDir = (string) self::getContainer()->getParameter('kernel.project_dir');
        $csvDir = $importsBaseDir.'/_tests/closure-hospital/'.bin2hex(random_bytes(4));
        $this->csvDirs[] = $csvDir;
        $absolutePath = $csvDir.'/closure.csv';
        new Filesystem()->dumpFile($absolutePath, $csv);
        $storedPath = ltrim(str_replace('\\', '/', (string) preg_replace(
            '#^'.preg_quote($projectDir, '#').'/?#',
            '',
            $absolutePath,
        )), '/');

        $import = new Import()
            ->setName('Closure hospital assignment')
            ->setHospital($this->em->getReference(Hospital::class, $hospital->getId()))
            ->setCreatedBy($this->em->getReference(User::class, $owner->getId()))
            ->setType(ImportType::CLOSURE)
            ->setStatus(ImportStatus::PENDING)
            ->setFilePath($storedPath)
            ->setFileExtension('csv')
            ->setFileMimeType('text/csv')
            ->setFileSize(strlen($csv))
            ->setRunCount(0)
            ->setRunTime(0)
            ->setRowCount(0);
        $this->em->persist($import);
        $this->em->flush();

        return (int) $import->getId();
    }

    private function row(string $shortName, string $day = '01.01.2026'): string
    {
        return $shortName.';Innere Medizin;Kardiologie;Notfallversorgung;'.$day.';00:10:00;60;'.$day.';01:10:00;Überlastung der Notaufnahme;'.$day.' 00:20:22;'.$day.' 00:20:22;Klinik';
    }

    private function uploadMessage(int $importId): ImportClosuresMessage
    {
        $run = self::getContainer()->get(ImportRunLifecycle::class)->register($importId, ImportRunTrigger::Upload);

        return new ImportClosuresMessage($importId, $run->getId()->toRfc4122());
    }
}
