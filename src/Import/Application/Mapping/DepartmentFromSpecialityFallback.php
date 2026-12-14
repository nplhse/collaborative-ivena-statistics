<?php

declare(strict_types=1);

namespace App\Import\Application\Mapping;

/**
 * Department for allocation rows (#127) and MCI rows (#2035) whose export names a speciality but no department. Older
 * IVENA exports (mostly 2019–2021) carry such rows; the row is assigned the most general department of the speciality.
 *
 * Only specialities with one clearly general department are listed. Surgery and gynaecology/obstetrics are left out on
 * purpose: their sub-specialities differ too much, so those rows stay rejected.
 */
final class DepartmentFromSpecialityFallback
{
    /** @var array<string, string> speciality name => department name (as in the reference catalog) */
    private const array GENERAL_DEPARTMENT = [
        'Innere Medizin' => 'Allgemeine Innere Medizin',
        'Neurologie' => 'Neurologie',
        'Kinder- und Jugendmedizin' => 'Kinderheilkunde',
        'Urologie' => 'Urologie',
        'Neurochirurgie' => 'Neurochirurgie',
        'Hals-Nasen-Ohrenheilkunde' => 'Hals-Nasen-Ohrenheilkunde',
        'Psychiatrie und Psychotherapie' => 'Psychiatrie',
    ];

    public static function departmentFor(?string $speciality): ?string
    {
        if (null === $speciality) {
            return null;
        }

        return self::GENERAL_DEPARTMENT[trim($speciality)] ?? null;
    }
}
