<?php

declare(strict_types=1);

namespace App\Tests\Import\Integration\Application\MessageHandler;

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
use App\Import\Application\Service\ImportHospitalOverride;
use App\Import\Application\Service\ImportRunLifecycle;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Enum\ImportRunTrigger;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Domain\Enum\ImportType;
use App\Import\Infrastructure\Repository\ImportRepository;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;

/**
 * Development-only target hospital override for closure imports (#878).
 *
 * The file names "Klinikum Weststadt", the IVENA short name of another hospital. Rows 1 to 3 are valid, row 4 names
 * an unknown department (1 of 4 rejected, so the import does not fail). With the override in `dev`, the valid rows
 * are stored on the selected demo hospital and row 4 is still rejected; outside `dev` all rows are skipped as rows of
 * the other hospital and reported (#2669).
 */
final class ImportClosuresHospitalOverrideTest extends DatabaseKernelTestCase
{
    private const string FILE_HOSPITAL = 'Klinikum Weststadt';

    private int $otherHospitalId = 0;

    public function testOverrideStoresRowsOnTheSelectedHospitalInDevelopment(): void
    {
        self::bootKernel();
        self::getContainer()->set(ImportHospitalOverride::class, new ImportHospitalOverride('dev'));
        ['id' => $id, 'hospital' => $hospitalId] = $this->arrangeImport(hospitalOverride: true);

        $this->runImport($id);

        $import = $this->freshImport($id);
        self::assertSame(4, $import->getRowCount());
        self::assertSame(3, $import->getRowsPassed());
        self::assertSame(1, $import->getRowsRejected(), 'The unknown department is still rejected.');
        self::assertTrue($import->isHospitalOverride());
        self::assertSame(self::FILE_HOSPITAL, $import->getHospitalOverrideSourceLabel());

        $intervals = $this->em()->getRepository(ClosureInterval::class)->findBy(['import' => $id]);
        self::assertSame(
            [$hospitalId, $hospitalId, $hospitalId],
            array_map(static fn (ClosureInterval $interval): ?int => $interval->getHospital()?->getId(), $intervals),
        );

        self::assertSame(['REF_NOT_FOUND' => 1], $this->rejectCodes($id));
    }

    public function testStoredOverrideIsIgnoredOutsideDevelopment(): void
    {
        self::bootKernel();
        self::assertFalse(self::getContainer()->get(ImportHospitalOverride::class)->isAvailable(), 'The test environment is not dev.');
        ['id' => $id] = $this->arrangeImport(hospitalOverride: true);

        $this->runImport($id);

        $this->assertRowsSkippedForTheOtherHospital($id);
    }

    public function testImportWithoutOverrideKeepsTheHospitalCheckInDevelopment(): void
    {
        self::bootKernel();
        self::getContainer()->set(ImportHospitalOverride::class, new ImportHospitalOverride('dev'));
        ['id' => $id] = $this->arrangeImport(hospitalOverride: false);

        $this->runImport($id);

        $this->assertRowsSkippedForTheOtherHospital($id);
    }

    private function assertRowsSkippedForTheOtherHospital(int $id): void
    {
        $import = $this->freshImport($id);
        self::assertSame(0, $import->getRowCount());
        self::assertSame(0, $import->getRowsPassed());
        self::assertSame(0, $import->getRowsRejected());
        self::assertSame(ImportStatus::FAILED, $import->getStatus(), 'no row is left for the selected hospital');
        self::assertNull($import->getHospitalOverrideSourceLabel());
        self::assertSame([$this->otherHospitalId => 4], $import->getShortNameReport()?->otherHospitalRows);
        self::assertSame([], $this->em()->getRepository(ClosureInterval::class)->findBy(['import' => $id]));
        self::assertSame([], $this->rejectCodes($id));
    }

    private function runImport(int $id): void
    {
        $run = self::getContainer()->get(ImportRunLifecycle::class)->register($id, ImportRunTrigger::Console);
        self::getContainer()->get(ImportClosuresMessageHandler::class)->__invoke(new ImportClosuresMessage($id, $run->getId()->toRfc4122()));
    }

    private function freshImport(int $id): Import
    {
        $this->em()->clear();
        $import = self::getContainer()->get(ImportRepository::class)->find($id);
        self::assertInstanceOf(Import::class, $import);

        return $import;
    }

    /**
     * @return array<string, int> reject code => rows whose messages name it
     */
    private function rejectCodes(int $importId): array
    {
        /** @var array<string, int|string> $counts */
        $counts = self::getContainer()->get(Connection::class)->fetchAllKeyValue(
            <<<'SQL'
                SELECT code, COUNT(*)
                FROM import_reject r
                CROSS JOIN unnest(ARRAY['REF_NOT_FOUND']) AS code
                WHERE r.import_id = ? AND r.messages::text LIKE '%' || code || '%'
                GROUP BY code
                ORDER BY code
                SQL,
            [$importId],
        );

        return array_map(intval(...), $counts);
    }

    /**
     * @return array{id: int, hospital: int}
     */
    private function arrangeImport(bool $hospitalOverride): array
    {
        $owner = UserFactory::createOne([
            'username' => 'closure-override-'.bin2hex(random_bytes(4)),
            'roles' => ['ROLE_USER', 'ROLE_PARTICIPANT'],
        ]);
        $state = StateFactory::createOne();
        $dispatch = DispatchAreaFactory::createOne(['state' => $state]);
        $target = HospitalFactory::createOne(['name' => 'Demo-Klinikum Talstadt', 'owner' => $owner, 'state' => $state, 'dispatchArea' => $dispatch]);
        $other = HospitalFactory::createOne(['name' => 'Klinikum Weststadt-Süd', 'state' => $state, 'dispatchArea' => $dispatch]);
        $this->otherHospitalId = (int) $other->getId();
        SpecialityFactory::createOne(['name' => 'Innere Medizin']);
        DepartmentFactory::createOne(['name' => 'Kardiologie']);

        $csv = "Krankenhaus-Kurzname;Fachgebiet;Fachbereich;Behandlungsdringlichkeit;Datum (Schließungs-Beginn);Uhrzeit (Schließungs-Beginn);Schließungs-Dauer (Minuten);Datum (Schließungs-Ende);Uhrzeit (Schließungs-Ende);Grund;Eingetragen am;Geändert am;Typ\n";
        $csv .= self::FILE_HOSPITAL.";Innere Medizin;Kardiologie;Notfallversorgung;01.01.2026;00:10:00;60;01.01.2026;01:10:00;Überlastung der Notaufnahme;01.01.2026 00:20:22;01.01.2026 00:20:22;Klinik\n";
        $csv .= self::FILE_HOSPITAL.";Innere Medizin;Kardiologie;Notfallversorgung;03.01.2026;00:10:00;60;03.01.2026;01:10:00;Überlastung der Notaufnahme;03.01.2026 00:20:22;03.01.2026 00:20:22;Klinik\n";
        $csv .= self::FILE_HOSPITAL.";Innere Medizin;Kardiologie;Notfallversorgung;04.01.2026;00:10:00;60;04.01.2026;01:10:00;Überlastung der Notaufnahme;04.01.2026 00:20:22;04.01.2026 00:20:22;Klinik\n";
        $csv .= self::FILE_HOSPITAL.";Innere Medizin;Unbekannter Fachbereich;Notfallversorgung;02.01.2026;08:00:00;30;02.01.2026;08:30:00;Überlastung der Notaufnahme;02.01.2026 08:05:00;02.01.2026 08:05:00;Klinik\n";

        $importsBaseDir = (string) self::getContainer()->getParameter('app.imports_base_dir');
        $projectDir = (string) self::getContainer()->getParameter('kernel.project_dir');
        $absolutePath = $importsBaseDir.'/_tests/closure-override/'.bin2hex(random_bytes(4)).'/closure.csv';
        new Filesystem()->dumpFile($absolutePath, $csv);
        $storedPath = Path::makeRelative($absolutePath, $projectDir);

        $em = $this->em();
        $em->persist(new HospitalShortName(self::FILE_HOSPITAL, $em->getReference(Hospital::class, $this->otherHospitalId)));
        $import = new Import()
            ->setName('Closure override')
            ->setHospital($em->getReference(Hospital::class, $target->getId()))
            ->setCreatedBy($em->getReference(User::class, $owner->getId()))
            ->setType(ImportType::CLOSURE)
            ->setStatus(ImportStatus::PENDING)
            ->setFilePath($storedPath)
            ->setFileExtension('csv')
            ->setFileMimeType('text/csv')
            ->setFileSize(10)
            ->setRunCount(0)
            ->setRunTime(0)
            ->setRowCount(0)
            ->setHospitalOverride($hospitalOverride);
        $em->persist($import);
        $em->flush();

        return ['id' => (int) $import->getId(), 'hospital' => (int) $target->getId()];
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
