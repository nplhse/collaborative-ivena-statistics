<?php

declare(strict_types=1);

namespace App\Tests\Import\Integration\Application\MessageHandler;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Entity\HospitalShortName;
use App\Allocation\Domain\Entity\HospitalShortNameSighting;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Repository\HospitalShortNameRepository;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Enum\ImportStatus;

/**
 * #2647: a run imports only the rows with an IVENA short name of its hospital; the others are counted on the import,
 * and unknown names are added to the short name list unassigned. The only name of a file is assigned (#3404).
 */
final class ImportAllocationsMessageHandlerShortNameTest extends ImportAllocationsMessageHandlerTestCase
{
    public function testRowsOfAnotherHospitalAreNotImportedAndAreReported(): void
    {
        // Five rows: two of the import's hospital ("KH Test"), two of Kreiskrankenhaus Süd ("KKH Süd"), one unknown.
        $rows = [];
        foreach ([['KH Test', '10:19'], ['KKH Süd', '10:20'], ['KH Test', '10:21'], ['Praxis Ost', '10:22'], ['KKH Süd', '10:23']] as [$name, $time]) {
            $rows[] = array_values([...self::ROW, 'Krankenhaus-Kurzname' => $name, 'Uhrzeit' => $time, 'Uhrzeit (Erstellungsdatum)' => $time]);
        }
        ['id' => $id] = $this->arrangeCsvImport($this->encodeCsvRows(array_keys(self::ROW), $rows));
        $import = $this->imports->find($id);
        self::assertInstanceOf(Import::class, $import);
        $own = $import->getHospital();
        $sued = HospitalFactory::createOne(['name' => 'Kreiskrankenhaus Süd']);
        $this->em->persist(new HospitalShortName('KH Test', $own));
        $this->em->persist(new HospitalShortName('KKH Süd', $sued));
        $this->em->flush();

        $this->processInNewRun($id);

        $this->em->clear();
        $import = $this->imports->find($id);
        self::assertInstanceOf(Import::class, $import);
        self::assertSame(ImportStatus::COMPLETED, $import->getStatus());
        self::assertSame(2, $this->countAllocationsForImport($id));
        self::assertSame(2, $import->getRowCount());
        self::assertSame(0, $import->getRowsRejected());
        self::assertSame([(int) $sued->getId() => 2], $import->getShortNameReport()?->otherHospitalRows);
        self::assertSame(['Praxis Ost' => 1], $import->getShortNameReport()->unknownNameRows);
        // Only the unknown name is stored, unassigned, with its rows in this import.
        $sightings = $this->sightingsOf((int) $own?->getId());
        self::assertSame(['Praxis Ost' => [null, 1]], $sightings);
    }

    public function testTheOnlyNameOfTheFirstFileIsAssignedAndItsRowsAreImported(): void
    {
        ['id' => $id] = $this->arrangeSingleRowSuccessfulCsvImport();
        $hospitalId = $this->imports->find($id)?->getHospital()?->getId();

        $this->processInNewRun($id);

        $this->em->clear();
        self::assertSame(1, $this->countAllocationsForImport($id));
        self::assertSame('KH Test', $this->imports->find($id)?->getShortNameReport()?->assignedName);
        self::assertSame($hospitalId, $this->em->getRepository(HospitalShortName::class)->findOneBy(['normalizedName' => 'kh test'])?->getHospital()?->getId());
        self::assertSame(1, $this->countAuditEntriesForEntityClass(HospitalShortName::class));
    }

    public function testANameFoundBeforeIsAssignedByALaterFileThatHoldsOnlyThisName(): void
    {
        ['id' => $id] = $this->arrangeSingleRowSuccessfulCsvImport();
        $hospital = $this->imports->find($id)?->getHospital();
        self::assertInstanceOf(Hospital::class, $hospital);
        $open = new HospitalShortName('KH Test');
        $this->em->persist($open);
        $this->em->persist(new HospitalShortNameSighting($open, $hospital, 1, 5));
        $this->em->flush();

        $this->processInNewRun($id);

        self::assertSame(1, $this->countAllocationsForImport($id));
        self::assertSame(['KH Test' => [$hospital->getId(), 5]], $this->sightingsOf((int) $hospital->getId()));
    }

    public function testAWronglyAssignedNameCanBeMovedAndTheImportLosesItsRows(): void
    {
        ['id' => $id] = $this->arrangeSingleRowSuccessfulCsvImport();
        $hospitalId = (int) $this->imports->find($id)?->getHospital()?->getId();
        $other = HospitalFactory::createOne(['name' => 'Haus am See']);
        $this->processInNewRun($id);
        self::assertSame(['KH Test' => [$hospitalId, 1]], $this->sightingsOf($hospitalId));

        $this->em->clear();
        $names = $this->em->getRepository(HospitalShortName::class);
        self::assertInstanceOf(HospitalShortNameRepository::class, $names);
        $names->findOneBy(['normalizedName' => 'kh test'])?->setHospital(null);
        $this->em->flush();
        $offered = $names->findUnassignedSightedIn([$hospitalId]);
        self::assertCount(1, $offered, 'a released name is offered in the hospital settings');
        $offered[0]->setHospital($this->em->getReference(Hospital::class, $other->getId()));
        $this->em->flush();
        $this->processInNewRun($id);

        $this->em->clear();
        self::assertSame(0, $this->countAllocationsForImport($id));
        $report = $this->imports->find($id)?->getShortNameReport();
        self::assertSame([(int) $other->getId() => 1], $report?->otherHospitalRows);
        self::assertNull($report->assignedName);
    }

    public function testUnknownRowsAreImportedAfterTheirNameWasAssigned(): void
    {
        // The hospital has a name already and "Praxis Ost" does not resemble it, so the name stays open.
        ['id' => $id] = $this->arrangeCsvImport($this->singleRowCsv(['Krankenhaus-Kurzname' => 'Praxis Ost']));
        $hospital = $this->imports->find($id)?->getHospital();
        $this->em->persist(new HospitalShortName('KH Test', $hospital));
        $this->em->flush();
        $hospitalId = (int) $hospital?->getId();

        $this->processInNewRun($id);
        $this->processInNewRun($id);

        self::assertSame(0, $this->countAllocationsForImport($id));
        // The second run does not count the name again.
        self::assertSame(['Praxis Ost' => [null, 1]], $this->sightingsOf($hospitalId));

        $this->em->clear();
        $this->em->getRepository(HospitalShortName::class)->findOneBy(['normalizedName' => 'praxis ost'])
            ?->setHospital($this->em->getReference(Hospital::class, $hospitalId));
        $this->em->flush();
        $this->processInNewRun($id);

        self::assertSame(1, $this->countAllocationsForImport($id));
    }

    public function testAFileWithOnlyOwnRowsLeavesAnEmptyReportAndStoresNoNames(): void
    {
        ['id' => $id] = $this->arrangeSingleRowSuccessfulCsvImport();
        $import = $this->imports->find($id);
        self::assertInstanceOf(Import::class, $import);
        $this->em->persist(new HospitalShortName('KH Test', $import->getHospital()));
        $this->em->flush();

        $this->processInNewRun($id);

        $this->em->clear();
        self::assertTrue($this->imports->find($id)?->getShortNameReport()?->isEmpty());
        self::assertSame([], $this->sightingsOf((int) $import->getHospital()?->getId()));
    }

    /**
     * Names found in imports of the hospital, with the hospital each name belongs to and its rows there.
     *
     * @return array<string, array{int|null, int}>
     */
    private function sightingsOf(int $hospitalId): array
    {
        /** @var list<array{name: string, owner: int|string|null, rows: int|string}> $rows */
        $rows = $this->em->getConnection()->fetchAllAssociative(
            'SELECT n.name, n.hospital_id AS owner, s.row_count AS rows FROM hospital_short_name_sighting s JOIN hospital_short_name n ON n.id = s.short_name_id WHERE s.hospital_id = ? ORDER BY n.name',
            [$hospitalId],
        );

        $sightings = [];
        foreach ($rows as $row) {
            $sightings[$row['name']] = [null === $row['owner'] ? null : (int) $row['owner'], (int) $row['rows']];
        }

        return $sightings;
    }
}
