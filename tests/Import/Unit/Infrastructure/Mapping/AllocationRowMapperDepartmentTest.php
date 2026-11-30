<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Infrastructure\Mapping;

use App\Import\Infrastructure\Mapping\AllocationRowMapper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * #127: a row without a department gets the most general department of its speciality, where there is one.
 */
final class AllocationRowMapperDepartmentTest extends TestCase
{
    #[DataProvider('departmentProvider')]
    public function testDepartmentFallsBackToTheGeneralDepartmentOfTheSpeciality(
        string $speciality,
        string $department,
        ?string $expected,
    ): void {
        $dto = new AllocationRowMapper()->mapAssoc(['fachgebiet' => $speciality, 'fachbereich' => $department]);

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
}
