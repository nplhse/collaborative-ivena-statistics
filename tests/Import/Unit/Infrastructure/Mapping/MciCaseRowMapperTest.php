<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Infrastructure\Mapping;

use App\Import\Infrastructure\Mapping\MciCaseRowMapper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MciCaseRowMapperTest extends TestCase
{
    private MciCaseRowMapper $mapper;

    #[\Override]
    protected function setUp(): void
    {
        $this->mapper = new MciCaseRowMapper();
    }

    public function testMapsACompleteRow(): void
    {
        $row = [
            'krankenhaus_kurzname' => ' Klinikum Nord ',
            'zuweisung_durch' => 'Leitstelle Musterstadt',
            'versorgungsbereich' => 'Leitstelle Anderswo',
            'datum_erstellungsdatum' => '15.03.26',
            'uhrzeit_erstellungsdatum' => '10:05:30',
            'datum_eintreffzeit' => '15.03.2026',
            'uhrzeit_eintreffzeit' => '10:40',
            'manv' => 'MANV Autobahn',
            'manv_id' => 'M-17',
            'geschlecht' => 'W',
            'alter' => '0',
            'schockraum' => 'S+',
            'herzkatheter' => 'H-',
            'reanimation' => 'ja',
            'beatmet' => 'nein',
            'schock' => 'x',
            'schwanger' => '0',
            'arztbegleitet' => 'N+',
            'transportmittel' => 'RTW',
            'pzc' => '123452',
            'fachgebiet' => 'Innere Medizin',
            'fachbereich' => 'Kardiologie',
            'fachbereich_war_abgemeldet' => 'nein',
            'anlass' => 'Unfall',
            'ansteckungsfaehig' => 'Noro',
            'pzc_und_text' => '123452 Polytrauma',
        ];

        $dto = $this->mapper->mapAssoc($row);

        self::assertSame([
            'dispatchArea' => 'Musterstadt',
            'hospital' => 'Klinikum Nord',
            'createdAt' => '15.03.2026 10:05',
            'arrivalAt' => '15.03.2026 10:40',
            'mciId' => 'M-17',
            'mciTitle' => 'MANV Autobahn',
            'gender' => 'F',
            'age' => 0,
            'requiresResus' => true,
            'requiresCathlab' => false,
            'isCPR' => true,
            'isVentilated' => false,
            'isShock' => true,
            'isPregnant' => false,
            'isWithPhysician' => true,
            'transportType' => 'G',
            'urgency' => 2,
            'speciality' => 'Innere Medizin',
            'department' => 'Kardiologie',
            'departmentWasClosed' => false,
            'occasion' => 'Unfall',
            'infection' => 'Noro',
            'indicationCode' => 123,
            'indication' => 'Polytrauma',
        ], get_object_vars($dto));
    }

    public function testLeavesEveryFieldEmptyForAnEmptyRow(): void
    {
        $dto = $this->mapper->mapAssoc([]);

        self::assertSame([], array_filter(get_object_vars($dto), static fn (mixed $value): bool => null !== $value));
    }

    /**
     * #2035: like allocation rows (#127), a missing department falls back to the general department of the speciality.
     */
    #[DataProvider('departmentProvider')]
    public function testDerivesAMissingDepartmentFromTheSpecialityLikeAllocationRows(string $speciality, string $department, ?string $expected): void
    {
        $dto = $this->mapper->mapAssoc(['fachgebiet' => $speciality, 'fachbereich' => $department]);

        self::assertSame($expected, $dto->department);
    }

    /**
     * @return iterable<string, array{string, string, ?string}>
     */
    public static function departmentProvider(): iterable
    {
        yield 'a named department is kept' => ['Innere Medizin', 'Kardiologie', 'Kardiologie'];
        yield 'internal medicine' => ['Innere Medizin', '', 'Allgemeine Innere Medizin'];
        yield 'paediatrics' => ['Kinder- und Jugendmedizin', '', 'Kinderheilkunde'];
        yield 'surgery has too many sub-specialities' => ['Chirurgie', '', null];
        yield 'no speciality' => ['', '', null];
    }

    public function testTakesTheDispatchAreaFromTheServiceAreaWhenACoordinationCentreAssigned(): void
    {
        $row = [
            'zuweisung_durch' => 'Zentrale Koordinierungsstelle',
            'versorgungsbereich' => 'Integrierte Leitstelle Musterkreis',
        ];

        $dto = $this->mapper->mapAssoc($row);

        self::assertSame('Musterkreis', $dto->dispatchArea);
    }

    #[DataProvider('genderProvider')]
    public function testNormalizesTheGender(string $raw, ?string $expected): void
    {
        $dto = $this->mapper->mapAssoc(['geschlecht' => $raw]);

        self::assertSame($expected, $dto->gender);
    }

    /**
     * @return iterable<string, array{string, ?string}>
     */
    public static function genderProvider(): iterable
    {
        yield 'male' => ['m', 'M'];
        yield 'female' => ['W', 'F'];
        yield 'divers maps to unknown' => ['D', 'X'];
        yield 'empty stays empty' => ['  ', null];
    }

    #[DataProvider('indicationProvider')]
    public function testDerivesTheIndicationFromPzcAndText(string $pzc, string $text, ?int $code, ?int $urgency, ?string $indication): void
    {
        $dto = $this->mapper->mapAssoc(['pzc' => $pzc, 'pzc_und_text' => $text]);

        self::assertSame([$code, $urgency, $indication], [$dto->indicationCode, $dto->urgency, $dto->indication]);
    }

    /**
     * @return iterable<string, array{string, string, ?int, ?int, ?string}>
     */
    public static function indicationProvider(): iterable
    {
        yield 'six digit code with text' => ['321451', '321451 Sturz', 321, 1, 'Sturz'];
        yield 'three digit prefix in the text' => ['000003', '000 Sonstiges', 0, 3, 'Sonstiges'];
        yield 'urgency digit outside 1 to 3' => ['123450', 'Ohne Code', 123, null, 'Ohne Code'];
        yield 'pzc not six digits' => ['12345', '', null, null, null];
    }

    public function testNotInfectiousIsNoInfection(): void
    {
        self::assertNull($this->mapper->mapAssoc(['ansteckungsfaehig' => 'I-'])->infection);
    }

    public function testEmptyFlagsStayUnknownWhenOtherColumnsHintAtThem(): void
    {
        $dto = $this->mapper->mapAssoc(['transportmittel' => 'NAW', 'breathing' => 'B3-INV', 'arztbegleitet' => '', 'beatmet' => '']);

        self::assertNull($dto->isWithPhysician);
        self::assertNull($dto->isVentilated);
    }
}
