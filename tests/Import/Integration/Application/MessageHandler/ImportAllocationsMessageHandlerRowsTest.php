<?php

declare(strict_types=1);

namespace App\Tests\Import\Integration\Application\MessageHandler;

use App\Allocation\Domain\Entity\Allocation;
use App\Allocation\Domain\Entity\DispatchArea;
use App\Allocation\Domain\Enum\AllocationGender;
use App\Allocation\Domain\IndicationKey;
use App\Allocation\Infrastructure\Factory\IndicationNormalizedFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Import\Domain\Entity\ImportReject;
use App\Import\Domain\Enum\ImportStatus;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * What a run stores for the rows of the file.
 */
final class ImportAllocationsMessageHandlerRowsTest extends ImportAllocationsMessageHandlerTestCase
{
    /**
     * W3 #127: the row with age 100 is rejected, the other two rows are imported.
     */
    public function testImportsTheValidRowsAndStoresTheRejectedRow(): void
    {
        ['id' => $id] = $this->arrangeCsvImport($this->encodeCsvRows(array_keys(self::ROW), [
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
        ]));

        $this->processInNewRun($id);

        $this->em->clear();
        $import = $this->imports->find($id);
        self::assertNotNull($import);
        self::assertSame(ImportStatus::PARTIAL, $import->getStatus());
        self::assertSame(3, $import->getRowCount());
        self::assertSame(2, $import->getRowsPassed());
        self::assertSame(1, $import->getRowsRejected());
        self::assertSame(2, $this->countAllocationsForImport($id));
        $rejects = $this->em->getRepository(ImportReject::class)->findBy(['import' => $id]);
        self::assertCount(1, $rejects);
        self::assertSame(4, $rejects[0]->getLineNumber());
        self::assertSame(['age: This value should be between 0 and 99.'], $rejects[0]->getMessages());
        $first = $this->em->getRepository(Allocation::class)->findOneBy(['import' => $id], ['id' => 'ASC']);
        self::assertInstanceOf(Allocation::class, $first);
        self::assertSame($import->getHospital()?->getId(), $first->getHospital()?->getId());
        self::assertSame(AllocationGender::FEMALE, $first->getGender());
        self::assertSame('2025-01-07 10:19', $first->getCreatedAt()->format('Y-m-d H:i'));
        self::assertSame('2025-01-07 13:14', $first->getArrivalAt()->format('Y-m-d H:i'));
        $dispatchArea = $this->em->getRepository(DispatchArea::class)->findOneBy(['name' => 'Test Area']);
        self::assertNotNull($dispatchArea, 'The import leaves the dispatch area as it is.');
        self::assertNotNull($dispatchArea->getState());
    }

    public function testPlaceholdersInTheAbcdColumnsStoreNoAssessment(): void
    {
        ['id' => $id] = $this->arrangeCsvImport($this->singleRowCsv(['Airway' => 'A-', 'Breathing' => 'B-', 'Circulation' => 'C-', 'Disability' => 'D-']));

        $this->processInNewRun($id);

        self::assertSame(1, $this->countAllocationsForImport($id));
        self::assertSame(0, $this->countAssessmentsForImport($id));
    }

    /**
     * The export names the vehicle and leaves the CPR column empty. The code of the export is 124, the normalized
     * indication has code 131.
     *
     * @param array<string, string> $columns
     */
    #[TestWith([['Transportmittel' => 'RTW', 'Reanimation' => ''], true])]
    #[TestWith([['Transportmittel' => 'RTW', 'Reanimation' => 'R-'], false])]
    #[TestWith([['Transportmittel' => 'Boden', 'Reanimation' => ''], false])]
    #[TestWith([['Transportmittel' => 'RTW', 'Reanimation' => '', 'PZC und Text' => '124 Without normalized indication'], false])]
    public function testCprComesFromTheNormalizedIndicationWhenTheExportDoesNotRecordIt(array $columns, bool $expected): void
    {
        ['id' => $id] = $this->arrangeCsvImport($this->singleRowCsv(['PZC' => '124741', 'PZC und Text' => '124 Rea laufend', ...$columns]));
        IndicationRawFactory::createOne([
            'code' => 124,
            'name' => 'Rea laufend',
            'hash' => IndicationKey::hashFrom('124', 'Rea laufend'),
            'normalized' => IndicationNormalizedFactory::createOne(['code' => 131, 'name' => 'CPR in progress']),
        ]);

        $this->processInNewRun($id);

        $allocation = $this->em->getRepository(Allocation::class)->findOneBy(['import' => $id]);
        self::assertInstanceOf(Allocation::class, $allocation);
        self::assertSame($expected, $allocation->isCPR());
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
