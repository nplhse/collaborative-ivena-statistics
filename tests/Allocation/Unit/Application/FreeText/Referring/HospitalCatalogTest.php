<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\Application\FreeText\Referring;

use App\Allocation\Application\FreeText\Referring\HospitalCatalog;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class HospitalCatalogTest extends TestCase
{
    #[DataProvider('cities')]
    public function testReducesACityToItsPlace(string $city, ?string $expected): void
    {
        self::assertSame($expected, HospitalCatalog::place($city));
    }

    /**
     * @return iterable<string, array{string, string|null}>
     */
    public static function cities(): iterable
    {
        yield 'plain' => ['Musterstadt', 'musterstadt'];
        yield 'am' => ['Musterstadt am Fluss', 'musterstadt'];
        yield 'an der' => ['Musterstadt an der Lahn', 'musterstadt'];
        yield 'brackets' => ['Musterstadt (Ost)', 'musterstadt'];
        yield 'bad stays' => ['Bad Nordtal am Fluss', 'bad nordtal'];
        yield 'empty' => ['  ', null];
    }

    #[DataProvider('names')]
    public function testFindsTheHospitalByAWordOfItsName(string $term, ?int $expected): void
    {
        self::assertSame($expected, ReferringCatalogFixture::catalog()->hospitalByName($term));
    }

    /**
     * @return iterable<string, array{string, int|null}>
     */
    public static function names(): iterable
    {
        yield 'unique word' => ['musterstadt', ReferringCatalogFixture::MUSTERSTADT];
        yield 'word inside a hyphenated name' => ['beispiel', ReferringCatalogFixture::DOPPELSTADT_ST_BEISPIEL];
        yield 'with generic words' => ['klinikum sonnenhang', ReferringCatalogFixture::SONNENHANG];
        yield 'word in two names' => ['doppelstadt', null];
        yield 'generic word only' => ['klinikum', null];
        yield 'short word' => ['st', null];
        yield 'words of two hospitals' => ['musterstadt sonnenhang', null];
        yield 'unknown' => ['irgendwo', null];
    }

    #[DataProvider('places')]
    public function testFindsThePlaceOfATerm(string $term, ?string $expected): void
    {
        self::assertSame($expected, ReferringCatalogFixture::catalog()->placeOf($term));
    }

    /**
     * @return iterable<string, array{string, string|null}>
     */
    public static function places(): iterable
    {
        yield 'place' => ['einzelort', 'einzelort'];
        yield 'word of the place without bad' => ['nordtal', 'bad nordtal'];
        yield 'with bad' => ['bad nordtal', 'bad nordtal'];
        yield 'two places' => ['einzelort musterstadt', null];
        yield 'unknown' => ['irgendwo', null];
    }

    public function testAHospitalWithoutCityHasNoPlace(): void
    {
        $catalog = new HospitalCatalog([['id' => 9, 'name' => 'Klinikum Ohneort', 'city' => null]]);

        self::assertSame(9, $catalog->hospitalByName('ohneort'));
        self::assertNull($catalog->placeOf('ohneort'));
    }

    public function testListsTheHospitalsOfAPlace(): void
    {
        $catalog = ReferringCatalogFixture::catalog();

        self::assertSame(
            [ReferringCatalogFixture::DOPPELSTADT_ST_BEISPIEL, ReferringCatalogFixture::DOPPELSTADT_KLINIKUM],
            $catalog->hospitalsAt('Doppelstadt'),
        );
        self::assertSame([], $catalog->hospitalsAt('Irgendwo'));
    }
}
