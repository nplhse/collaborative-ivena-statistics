<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\Application\FreeText\Referring;

use App\Allocation\Application\FreeText\Referring\HospitalCatalog;

/**
 * An invented catalog: one hospital in Musterstadt, two in Doppelstadt, one in Bad Nordtal and one in Einzelort whose
 * name does not hold its place.
 */
final class ReferringCatalogFixture
{
    public const int MUSTERSTADT = 1;
    public const int DOPPELSTADT_ST_BEISPIEL = 2;
    public const int DOPPELSTADT_KLINIKUM = 3;
    public const int NORDTAL = 4;
    public const int SONNENHANG = 5;

    public static function catalog(): HospitalCatalog
    {
        return new HospitalCatalog([
            ['id' => self::MUSTERSTADT, 'name' => 'Klinikum Musterstadt', 'city' => 'Musterstadt'],
            ['id' => self::DOPPELSTADT_ST_BEISPIEL, 'name' => 'St. Beispiel-Krankenhaus Doppelstadt', 'city' => 'Doppelstadt'],
            ['id' => self::DOPPELSTADT_KLINIKUM, 'name' => 'Klinikum Doppelstadt', 'city' => 'Doppelstadt'],
            ['id' => self::NORDTAL, 'name' => 'Kreisklinik Nordtal', 'city' => 'Bad Nordtal am Fluss'],
            ['id' => self::SONNENHANG, 'name' => 'Waldklinik Sonnenhang', 'city' => 'Einzelort'],
        ]);
    }
}
