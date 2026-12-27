<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Infrastructure\Mapping;

use App\Import\Infrastructure\Mapping\AllocationRowMapper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class AllocationRowMapperTest extends TestCase
{
    private AllocationRowMapper $mapper;

    protected function setUp(): void
    {
        $this->mapper = new AllocationRowMapper();
    }

    /**
     * @param array<string, string> $row
     */
    #[DataProvider('placeholderAssessmentRowProvider')]
    public function testPlaceholderAssessmentValuesMapToNull(array $row): void
    {
        $dto = $this->mapper->mapAssoc($row);

        self::assertNull($dto->assessmentAirway);
        self::assertNull($dto->assessmentBreathing);
        self::assertNull($dto->assessmentCirculation);
        self::assertNull($dto->assessmentDisability);
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function placeholderAssessmentRowProvider(): iterable
    {
        yield 'abcd prefix only' => [[
            'airway' => 'A-',
            'breathing' => 'B-',
            'circulation' => 'C-',
            'disability' => 'D-',
        ]];
        yield 'empty cells' => [[
            'airway' => '',
            'breathing' => '',
            'circulation' => '',
            'disability' => '',
        ]];
        yield 'whitespace only' => [[
            'airway' => '   ',
            'breathing' => '   ',
            'circulation' => '   ',
            'disability' => '   ',
        ]];
    }

    public function testValidGermanAssessmentValuesAreMapped(): void
    {
        $row = [
            'airway' => 'A-Frei',
            'breathing' => 'B-Spontan',
            'circulation' => 'C-Stabil',
            'disability' => 'D-Wach',
        ];

        $dto = $this->mapper->mapAssoc($row);

        self::assertSame('free', $dto->assessmentAirway);
        self::assertSame('spontaneous', $dto->assessmentBreathing);
        self::assertSame('stable', $dto->assessmentCirculation);
        self::assertSame('awake', $dto->assessmentDisability);
    }

    /**
     * @param array<string, string> $row
     */
    #[DataProvider('frequentLogCombinationProvider')]
    public function testFrequentLogCombinationValuesAreMapped(
        array $row,
        string $dtoProperty,
        string $expected,
    ): void {
        $dto = $this->mapper->mapAssoc($row);

        self::assertSame($expected, $dto->{$dtoProperty});
    }

    /**
     * @return iterable<string, array{array<string, string>, string, string}>
     */
    public static function frequentLogCombinationProvider(): iterable
    {
        yield 'disability GCS <15' => [['disability' => 'D-GCS <15'], 'assessmentDisability', 'gcs_below_15'];
        yield 'circulation Kritisch' => [['circulation' => 'C-Kritisch'], 'assessmentCirculation', 'unstable'];
        yield 'breathing Kritisch' => [['breathing' => 'B-Kritisch'], 'assessmentBreathing', 'insufficient'];
        yield 'circulation Katecholamin' => [['circulation' => 'C-Katecholamin'], 'assessmentCirculation', 'medication'];
        yield 'breathing Flow-CPAP' => [['breathing' => 'B-Flow-CPAP'], 'assessmentBreathing', 'cpap'];
        yield 'airway Kritisch' => [['airway' => 'A-Kritisch'], 'assessmentAirway', 'critical'];
        yield 'circulation Laufende Reanimation' => [['circulation' => 'C-Laufende Reanimation'], 'assessmentCirculation', 'cpr'];
    }

    /**
     * #127: a row without a department gets the most general department of its speciality, where there is one.
     */
    #[DataProvider('departmentProvider')]
    public function testDepartmentFallsBackToTheGeneralDepartmentOfTheSpeciality(
        string $speciality,
        string $department,
        ?string $expected,
    ): void {
        $row = ['fachgebiet' => $speciality, 'fachbereich' => $department];

        $dto = $this->mapper->mapAssoc($row);

        self::assertSame($expected, $dto->department);
    }

    /**
     * @return iterable<string, array{string, string, ?string}>
     */
    public static function departmentProvider(): iterable
    {
        yield 'a named department is kept' => ['Innere Medizin', 'Kardiologie', 'Kardiologie'];
        yield 'internal medicine' => ['Innere Medizin', '', 'Allgemeine Innere Medizin'];
        yield 'neurology' => ['Neurologie', '', 'Neurologie'];
        yield 'paediatrics' => ['Kinder- und Jugendmedizin', '', 'Kinderheilkunde'];
        yield 'urology' => ['Urologie', '', 'Urologie'];
        yield 'neurosurgery' => ['Neurochirurgie', '', 'Neurochirurgie'];
        yield 'ENT' => ['Hals-Nasen-Ohrenheilkunde', '', 'Hals-Nasen-Ohrenheilkunde'];
        yield 'psychiatry' => ['Psychiatrie und Psychotherapie', '', 'Psychiatrie'];
        yield 'surgery has too many sub-specialities' => ['Chirurgie', '', null];
        yield 'gynaecology and obstetrics have no general department' => ['Frauenheilkunde u. Geburtshilfe', '', null];
        yield 'no speciality' => ['', '', null];
    }

    /**
     * @param array<string, string> $dispatchColumns
     */
    #[DataProvider('dispatchAreaSourceProvider')]
    public function testDispatchAreaComesFromTheResolvedSourceColumn(array $dispatchColumns, string $expected): void
    {
        $row = [
            'krankenhaus_kurzname' => 'KH Test',
            'datum_erstellungsdatum' => '07.01.2025',
            'uhrzeit_erstellungsdatum' => '10:19',
            'datum_eintreffzeit' => '07.01.2025',
            'uhrzeit_eintreffzeit' => '13:14',
            'geschlecht' => 'M',
            'pzc' => '123001',
            ...$dispatchColumns,
        ];

        $dto = $this->mapper->mapAssoc($row);

        self::assertSame($expected, $dto->dispatchArea);
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function dispatchAreaSourceProvider(): iterable
    {
        yield 'zuweisung_durch overrides versorgungsbereich' => [[
            'zuweisung_durch' => 'Leitstelle Schwalm-Eder (Disponent)',
            'versorgungsbereich' => 'Leitstelle Waldeck-Frankenberg',
        ], 'Schwalm-Eder'];
        yield 'Koordinierungsstelle uses versorgungsbereich' => [[
            'zuweisung_durch' => 'Koordinierungsstelle für Sekundärtransporte - HE (Einsatzbearbeiter KST Hessen)',
            'versorgungsbereich' => 'Leitstelle Frankfurt',
        ], 'Frankfurt'];
        yield 'Berlin account normalizes to the dispatch area name' => [[
            'zuweisung_durch' => 'Berlin (Disponent)',
            'versorgungsbereich' => 'Leitstelle Waldeck-Frankenberg',
        ], 'Berlin'];
        // #2109: the district Leitstelle names itself in Zuweisung durch; Versorgungsbereich only says "Leitstelle
        // Offenbach", so rows that take the area from it go to the city.
        yield 'district of Offenbach from zuweisung_durch' => [[
            'zuweisung_durch' => 'Leitstelle Kreis Offenbach (Disponent)',
            'versorgungsbereich' => 'Leitstelle Offenbach',
        ], 'Kreis Offenbach'];
        yield 'city of Offenbach from zuweisung_durch' => [[
            'zuweisung_durch' => 'Leitstelle Offenbach (Disponent)',
            'versorgungsbereich' => 'Leitstelle Offenbach',
        ], 'Offenbach'];
        yield 'Offenbach from versorgungsbereich goes to the city' => [[
            'zuweisung_durch' => 'Koordinierungsstelle für Sekundärtransporte - HE (Einsatzbearbeiter KST Hessen)',
            'versorgungsbereich' => 'Leitstelle Offenbach',
        ], 'Offenbach'];
    }

    public function testMapsEnrAndFreitextToCaseIdAndNotes(): void
    {
        $row = [
            'enr' => '123456',
            'freitext' => 'Patient mit Begleitung',
        ];

        $dto = $this->mapper->mapAssoc($row);

        self::assertSame('123456', $dto->caseId);
        self::assertSame('Patient mit Begleitung', $dto->notes);
    }

    /**
     * @param array<string, string> $row
     */
    #[DataProvider('emptySupplementaryFieldProvider')]
    public function testEmptyOrMissingSupplementaryFieldsMapToNull(array $row): void
    {
        $dto = $this->mapper->mapAssoc($row);

        self::assertNull($dto->caseId);
        self::assertNull($dto->notes);
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function emptySupplementaryFieldProvider(): iterable
    {
        yield 'missing keys' => [[]];
        yield 'blank values' => [['enr' => '', 'freitext' => '   ']];
    }

    /**
     * @param array<string, string> $row
     */
    #[TestWith([['transportmittel' => 'NAW', 'arztbegleitet' => ''], true])]
    #[TestWith([['transportmittel' => 'RTW', 'arztbegleitet' => ''], false])]
    #[TestWith([['transportmittel' => 'NAW', 'arztbegleitet' => 'N-'], false])]
    #[TestWith([['transportmittel' => 'RTW', 'arztbegleitet' => 'N+'], true])]
    public function testAnEmptyPhysicianColumnIsDerivedFromTheVehicle(array $row, bool $expected): void
    {
        self::assertSame($expected, $this->mapper->mapAssoc($row)->isWithPhysician);
    }

    /**
     * @param array<string, string> $row
     */
    #[TestWith([['breathing' => 'B3-INV', 'beatmet' => ''], true])]
    #[TestWith([['breathing' => 'B3-NIV', 'beatmet' => ''], true])]
    #[TestWith([['breathing' => 'B1-Spontan', 'beatmet' => ''], false])]
    #[TestWith([['beatmet' => ''], false])]
    #[TestWith([['breathing' => 'B3-INV', 'beatmet' => 'B-'], false])]
    public function testAnEmptyVentilationColumnIsDerivedFromBreathing(array $row, bool $expected): void
    {
        self::assertSame($expected, $this->mapper->mapAssoc($row)->isVentilated);
    }

    /**
     * @param array<string, string> $row
     */
    #[TestWith([['transportmittel' => 'RTW', 'reanimation' => ''], true])]
    #[TestWith([['transportmittel' => 'KTW', 'reanimation' => ''], true])]
    #[TestWith([['transportmittel' => 'NAW', 'reanimation' => ''], true])]
    #[TestWith([['transportmittel' => 'Boden', 'reanimation' => ''], false])]
    #[TestWith([['reanimation' => ''], false])]
    #[TestWith([['transportmittel' => 'RTW', 'reanimation' => 'R-'], false])]
    public function testCprIsDerivableOnlyForVehicleTypesWithAnEmptyColumn(array $row, bool $expected): void
    {
        $dto = $this->mapper->mapAssoc($row);

        self::assertFalse($dto->isCPR);
        self::assertSame($expected, $dto->isCprDerivable);
    }
}
