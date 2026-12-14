<?php

declare(strict_types=1);

namespace App\Tests\Import\Integration\Application\MessageHandler;

use App\Allocation\Domain\Entity\Allocation;
use App\Allocation\Domain\Entity\Assessment;
use App\Allocation\Domain\Entity\DispatchArea;
use App\Allocation\Domain\Enum\AllocationGender;
use App\Allocation\Domain\Enum\AllocationTransportType;
use App\Allocation\Domain\Enum\AllocationUrgency;
use App\Allocation\Infrastructure\Factory\AllocationFactory;
use App\Allocation\Infrastructure\Factory\AssignmentFactory;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Tests\Import\Doubles\InMemoryRejectWriter;
use App\Tests\Import\Doubles\InMemoryRowReader;

/**
 * run() imports the rows of a reader for an import that is already running, without the run lifecycle.
 */
final class ImportAllocationsMessageHandlerRunTest extends ImportAllocationsMessageHandlerTestCase
{
    /**
     * W3 #127: the row with age 100 is rejected, the other two rows are imported.
     */
    public function testRunImportsTheValidRowsAndTracksTheRejectedRowInMemory(): void
    {
        ['owner' => $owner, 'hospital' => $hospital] = $this->arrangeCatalog();
        $import = $this->createInMemoryImport($owner, $hospital);
        $reader = new InMemoryRowReader(array_keys(self::ROW), [
            array_values(self::ROW),
            $this->row([
                'Datum' => '02.03.2025', 'Uhrzeit' => '15:09', 'Datum (Eintreffzeit)' => '02.03.2025', 'Uhrzeit (Eintreffzeit)' => '16:43',
                'Geschlecht' => 'D', 'Alter' => '34', 'Schockraum' => 'S-', 'Herzkatheter' => '', 'Reanimation' => '',
                'Datum (Erstellungsdatum)' => '02.03.2025', 'Uhrzeit (Erstellungsdatum)' => '15:09', 'PZC' => '123341',
                'Anlass' => 'Öffentlicher Raum', 'Grund' => 'RD', 'Ansteckungsfähig' => 'Keine',
            ]),
            $this->row([
                'Datum' => '16.02.2025', 'Uhrzeit' => '12:00', 'Datum (Eintreffzeit)' => '16.02.2025', 'Uhrzeit (Eintreffzeit)' => '13:01',
                'Alter' => '100', 'Schockraum' => '', 'Herzkatheter' => '', 'Reanimation' => '',
                'Datum (Erstellungsdatum)' => '16.02.2025', 'Uhrzeit (Erstellungsdatum)' => '12:00', 'PZC' => '123001',
                'Anlass' => 'Häuslicher Einsatz', 'Ansteckungsfähig' => 'V.a. COVID',
            ]),
        ]);
        $rejectWriter = new InMemoryRejectWriter();
        $allocationAuditsBefore = $this->countAuditEntriesForEntityClass(Allocation::class);

        $summary = $this->handler()->run($import, $reader, $rejectWriter);

        self::assertSame([3, 2, 1], [$summary->total, $summary->ok, $summary->rejected]);
        self::assertGreaterThan($allocationAuditsBefore, $this->countAuditEntriesForEntityClass(Allocation::class), 'run() alone keeps the row audits.');
        $this->em->clear();
        $fresh = $this->imports->find($import->getId());
        self::assertNotNull($fresh);
        self::assertSame(ImportStatus::PARTIAL, $fresh->getStatus());
        self::assertSame(3, $fresh->getRowCount());
        self::assertSame(2, $fresh->getRowsPassed());
        self::assertSame(1, $fresh->getRowsRejected());
        self::assertSame(1, $rejectWriter->getCount());
        self::assertSame(4, $rejectWriter->all()[0]['line']);
        self::assertSame(['age: This value should be between 0 and 99.'], $rejectWriter->all()[0]['messages']);
        self::assertSame(2, $this->countAllocationsForImport((int) $import->getId()));
        $first = $this->em->getRepository(Allocation::class)->findOneBy(['import' => $import->getId()], ['id' => 'ASC']);
        self::assertInstanceOf(Allocation::class, $first);
        self::assertSame($hospital->getId(), $first->getHospital()?->getId());
        self::assertSame(AllocationGender::FEMALE, $first->getGender());
        self::assertSame('2025-01-07 10:19', $first->getCreatedAt()->format('Y-m-d H:i'));
        self::assertSame('2025-01-07 13:14', $first->getArrivalAt()->format('Y-m-d H:i'));
        $dispatchArea = $this->em->getRepository(DispatchArea::class)->findOneBy(['name' => 'Test Area']);
        self::assertNotNull($dispatchArea, 'The import leaves the dispatch area as it is.');
        self::assertNotNull($dispatchArea->getState());
    }

    public function testRunDeduplicatesOverlappingAllocationsAndRecordsStats(): void
    {
        ['owner' => $owner, 'hospital' => $hospital] = $this->arrangeCatalog();
        $olderImport = ImportFactory::createOne([
            'name' => 'Older overlapping import',
            'hospital' => $hospital,
            'createdBy' => $owner,
            'createdAt' => new \DateTimeImmutable('2024-01-01 10:00:00'),
        ]);
        AllocationFactory::createOne([
            'import' => $olderImport,
            'hospital' => $hospital,
            'state' => $hospital->getState(),
            'dispatchArea' => $hospital->getDispatchArea(),
            'speciality' => SpecialityFactory::find(['name' => 'Innere Medizin']),
            'department' => DepartmentFactory::find(['name' => 'Kardiologie']),
            'assignment' => AssignmentFactory::find(['name' => 'Patient']),
            'indicationRaw' => IndicationRawFactory::find(['code' => 123]),
            'caseIdHash' => null,
            'gender' => AllocationGender::FEMALE,
            'age' => 74,
            'urgency' => AllocationUrgency::EMERGENCY,
            'transportType' => AllocationTransportType::GROUND,
            'createdAt' => new \DateTimeImmutable('2025-01-07 10:19:00'),
            'arrivalAt' => new \DateTimeImmutable('2025-01-07 13:14:00'),
        ]);
        $import = $this->createInMemoryImport($owner, $hospital);

        $this->handler()->run($import, new InMemoryRowReader(array_keys(self::ROW), [array_values(self::ROW)]), new InMemoryRejectWriter());

        $fresh = $this->imports->find($import->getId());
        self::assertNotNull($fresh);
        self::assertSame(ImportStatus::COMPLETED, $fresh->getStatus());
        self::assertSame(1, $fresh->getRowsPassed());
        self::assertSame(0, $fresh->getRowsRejected());
        self::assertSame(1, $fresh->getRowsDeduplicated());
        self::assertSame(0, $fresh->getRowsDeduplicatedDiscarded());
        self::assertSame(1, $fresh->getRowsDeduplicatedReplaced());
        $coverage = $fresh->getDataCoverage();
        self::assertNotNull($coverage, 'Coverage is stored when the run finishes.');
        self::assertSame(1, $coverage->records);
        self::assertSame(['2025-01-07' => 1], $coverage->dailyCounts);
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM allocation WHERE hospital_id = :hospitalId',
            ['hospitalId' => $hospital->getId()],
        ));
    }

    public function testImportWithPlaceholderAbcdColumnsDoesNotPersistAssessmentOrAudit(): void
    {
        ['owner' => $owner, 'hospital' => $hospital] = $this->arrangeCatalog();
        $import = $this->createInMemoryImport($owner, $hospital);
        $placeholders = ['Airway' => 'A-', 'Breathing' => 'B-', 'Circulation' => 'C-', 'Disability' => 'D-'];
        $reader = new InMemoryRowReader([...array_keys(self::ROW), ...array_keys($placeholders)], [$this->row($placeholders)]);
        $assessmentsBefore = $this->countAssessments();
        $assessmentAuditsBefore = $this->countAuditEntriesForEntityClass(Assessment::class);

        $this->handler()->run($import, $reader, new InMemoryRejectWriter());

        self::assertSame($assessmentsBefore, $this->countAssessments());
        self::assertSame($assessmentAuditsBefore, $this->countAuditEntriesForEntityClass(Assessment::class));
    }

    public function testImportWithValidAbcdColumnsPersistsAssessment(): void
    {
        ['owner' => $owner, 'hospital' => $hospital] = $this->arrangeCatalog();
        $import = $this->createInMemoryImport($owner, $hospital);
        $reader = new InMemoryRowReader([...array_keys(self::ROW), ...array_keys(self::ASSESSMENT)], [$this->row(self::ASSESSMENT)]);
        $assessmentsBefore = $this->countAssessments();

        $this->handler()->run($import, $reader, new InMemoryRejectWriter());

        self::assertSame($assessmentsBefore + 1, $this->countAssessments());
        $this->em->clear();
        $allocation = $this->em->getRepository(Allocation::class)->findOneBy(['import' => $import->getId()]);
        self::assertNotNull($allocation);
        self::assertNotNull($allocation->getAssessment());
    }

    /**
     * @param array<string, string> $columns
     *
     * @return list<string>
     */
    private function row(array $columns): array
    {
        return array_values([...self::ROW, ...$columns]);
    }
}
