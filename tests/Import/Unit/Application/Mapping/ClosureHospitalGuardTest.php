<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Application\Mapping;

use App\Import\Application\Exception\ImportException;
use App\Import\Application\Mapping\ClosureHospitalGuard;
use PHPUnit\Framework\TestCase;

final class ClosureHospitalGuardTest extends TestCase
{
    private ClosureHospitalGuard $guard;

    protected function setUp(): void
    {
        $this->guard = new ClosureHospitalGuard();
    }

    public function testCollapsedSpellingMatchesTheSelectedHospital(): void
    {
        $profile = $this->guard->profile(1, [1 => 'Klinikum Beispiel'], ['  klinikum   beispiel ']);

        self::assertFalse($profile->multiple);
        self::assertNull($profile->differingFileLabel);
        $this->guard->assertRow($profile, '  klinikum   beispiel ');
    }

    public function testSingleUnknownShortNameIsAcceptedForTheSelectedHospital(): void
    {
        $names = [
            7 => 'Universitätsklinikum Nordstadt und Südstadt, Standort Südstadt',
            8 => 'Universitätsklinikum Nordstadt und Südstadt, Standort Nordstadt',
            9 => 'Klinikum Weststadt',
        ];
        $profile = $this->guard->profile(7, $names, ['Universitätsklinikum Südstadt']);

        self::assertFalse($profile->multiple);
        self::assertSame('Universitätsklinikum Südstadt', $profile->differingFileLabel);
        $this->guard->assertRow($profile, 'Universitätsklinikum Südstadt');
    }

    public function testOverrideAcceptsASingleShortNameThatMatchesAnotherHospital(): void
    {
        $names = [
            7 => 'Demo-Klinikum Talstadt',
            9 => 'Klinikum Weststadt',
        ];
        $profile = $this->guard->profile(7, $names, ['Klinikum Weststadt'], hospitalOverride: true);

        self::assertTrue($profile->hospitalOverride);
        self::assertSame('Klinikum Weststadt', $profile->overriddenFileLabel);
        $this->guard->assertRow($profile, 'Klinikum Weststadt');
    }

    public function testOverrideRecordsNoLabelWhenNothingConflicts(): void
    {
        $names = [7 => 'Demo-Klinikum Talstadt', 9 => 'Klinikum Weststadt'];

        self::assertNull($this->guard->profile(7, $names, ['Demo-Klinikum Talstadt'], hospitalOverride: true)->overriddenFileLabel);
        self::assertNull($this->guard->profile(7, $names, ['Unbekanntes Haus'], hospitalOverride: true)->overriddenFileLabel);
        self::assertNull($this->guard->profile(7, $names, ['Klinikum Weststadt'])->overriddenFileLabel, 'Without the override the label is not recorded.');
    }

    public function testOverrideKeepsRejectingRowsOfAFileWithSeveralHospitals(): void
    {
        $names = [
            7 => 'Demo-Klinikum Talstadt',
            9 => 'Klinikum Weststadt',
        ];
        $profile = $this->guard->profile(7, $names, ['Klinikum Weststadt', 'Klinikum Oststadt'], hospitalOverride: true);

        self::assertTrue($profile->multiple);
        self::assertNull($profile->overriddenFileLabel);
        $this->expectException(ImportException::class);
        try {
            $this->guard->assertRow($profile, 'Klinikum Weststadt');
        } catch (ImportException $e) {
            self::assertSame('HOSPITAL_MISMATCH', $e->getCodeStr());
            throw $e;
        }
    }

    public function testSingleShortNameThatMatchesAnotherHospitalConflicts(): void
    {
        $names = [
            7 => 'Universitätsklinikum Nordstadt und Südstadt, Standort Südstadt',
            9 => 'Klinikum Weststadt',
        ];
        $profile = $this->guard->profile(7, $names, ['Klinikum Weststadt']);

        $this->expectException(ImportException::class);
        try {
            $this->guard->assertRow($profile, 'Klinikum Weststadt');
        } catch (ImportException $e) {
            self::assertSame('HOSPITAL_CONFLICT', $e->getCodeStr());
            self::assertStringContainsString('Klinikum Weststadt', $e->getMessage());
            self::assertStringContainsString('Standort Südstadt', $e->getMessage());
            self::assertStringContainsString('Start the import', $e->getMessage());
            throw $e;
        }
    }

    public function testDuplicateCatalogNameIsNotAUniqueConflict(): void
    {
        $names = [
            1 => 'Klinikum Beispiel',
            2 => 'Klinikum Beispiel',
            3 => 'Gewähltes Haus',
        ];
        $profile = $this->guard->profile(3, $names, ['Klinikum Beispiel']);

        self::assertSame('Klinikum Beispiel', $profile->differingFileLabel);
        $this->guard->assertRow($profile, 'Klinikum Beispiel');
    }

    public function testMultipleNamesInTheFileAreListedInTheProfile(): void
    {
        $names = [
            1 => 'Klinikum Beispiel',
            9 => 'Klinikum Weststadt',
        ];
        $rows = [
            ['krankenhaus_kurzname' => 'Klinikum Beispiel'],
            ['krankenhaus_kurzname' => '  klinikum   beispiel '],
            ['krankenhaus_kurzname' => 'Andere Klinik'],
            ['krankenhaus_kurzname' => ''],
        ];

        $profile = $this->guard->profile(1, $names, $this->guard->distinctShortNames($rows));

        self::assertTrue($profile->multiple);
        self::assertSame(['Klinikum Beispiel', 'Andere Klinik'], $profile->distinctDisplays);
    }

    public function testMultipleNamesKeepRowsOfTheExactSelectedHospital(): void
    {
        $profile = $this->guard->profile(1, [1 => 'Klinikum Beispiel', 9 => 'Klinikum Weststadt'], ['Klinikum Beispiel', 'Andere Klinik']);

        $this->expectNotToPerformAssertions();

        $this->guard->assertRow($profile, 'Klinikum Beispiel');
    }

    public function testMultipleNamesRejectRowsOfAnotherCatalogHospital(): void
    {
        $profile = $this->guard->profile(1, [1 => 'Klinikum Beispiel', 9 => 'Klinikum Weststadt'], ['Klinikum Beispiel', 'Klinikum Weststadt']);

        $this->expectException(ImportException::class);
        $this->expectExceptionMessageMatches('/"klinikum  weststadt", which matches "Klinikum Weststadt" rather than the selected hospital "Klinikum Beispiel".*Split the file/');
        try {
            $this->guard->assertRow($profile, 'klinikum  weststadt');
        } catch (ImportException $e) {
            self::assertSame('HOSPITAL_MISMATCH', $e->getCodeStr());
            throw $e;
        }
    }

    public function testMultipleNamesKeepRowsWhoseNameIsNoCatalogHospital(): void
    {
        $profile = $this->guard->profile(1, [1 => 'Klinikum Beispiel', 9 => 'Klinikum Weststadt'], ['Klinikum Beispiel', 'Andere Klinik']);

        $this->expectNotToPerformAssertions();

        $this->guard->assertRow($profile, 'Andere Klinik');
    }

    public function testMultipleNamesKeepRowsWhoseNameIsShared(): void
    {
        $profile = $this->guard->profile(3, [1 => 'Klinikum Beispiel', 2 => 'Klinikum Beispiel', 3 => 'Gewähltes Haus'], ['Gewähltes Haus', 'Klinikum Beispiel']);

        $this->expectNotToPerformAssertions();

        $this->guard->assertRow($profile, 'Klinikum Beispiel');
    }

    public function testMultipleNamesKeepRowsWithoutAName(): void
    {
        $profile = $this->guard->profile(1, [1 => 'Klinikum Beispiel', 9 => 'Klinikum Weststadt'], ['Klinikum Beispiel', 'Andere Klinik']);

        $this->expectNotToPerformAssertions();

        $this->guard->assertRow($profile, '  ');
        $this->guard->assertRow($profile, null);
    }

    public function testMultipleNamesThatMissTheSelectedCatalogNameAreListedInTheProfile(): void
    {
        $names = [
            7 => 'Universitätsklinikum Nordstadt und Südstadt, Standort Südstadt',
            9 => 'Klinikum Weststadt',
        ];

        $profile = $this->guard->profile(7, $names, ['Universitätsklinikum Südstadt', 'Klinikum Weststadt']);

        self::assertTrue($profile->multiple);
    }

    /**
     * IVENA export of GPR Klinikum Rüsselsheim (#2491): the short names differ from the catalog name, and the file has
     * more than one of them. Rows that name no other catalog hospital stay with the selected hospital.
     */
    public function testMultipleNamesThatMissTheSelectedCatalogNameKeepTheSelectedHospitalsRows(): void
    {
        $names = [
            7 => 'GPR Klinikum Rüsselsheim',
            9 => 'Klinikum Weststadt',
        ];
        $profile = $this->guard->profile(7, $names, ['GPR Rüsselsheim', 'GPR Klinikum Rüsselsheim am Main']);

        $this->expectNotToPerformAssertions();

        $this->guard->assertRow($profile, 'GPR Rüsselsheim');
        $this->guard->assertRow($profile, 'GPR Klinikum Rüsselsheim am Main');
    }

    public function testMultipleNamesThatMissTheSelectedCatalogNameStillRejectAnotherCatalogHospital(): void
    {
        $names = [
            7 => 'GPR Klinikum Rüsselsheim',
            9 => 'Klinikum Weststadt',
        ];
        $profile = $this->guard->profile(7, $names, ['GPR Rüsselsheim', 'Klinikum Weststadt']);

        $this->expectException(ImportException::class);
        $this->expectExceptionMessage('Split the file');
        try {
            $this->guard->assertRow($profile, 'Klinikum Weststadt');
        } catch (ImportException $e) {
            self::assertSame('HOSPITAL_MISMATCH', $e->getCodeStr());
            throw $e;
        }
    }

    public function testMissingSelectedHospitalIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->guard->profile(4, [1 => 'Klinikum Beispiel'], ['Klinikum Beispiel']);
    }

    public function testDistinctShortNamesIgnoreNonStringsAndRepeatedLabels(): void
    {
        $names = $this->guard->distinctShortNames([
            ['other' => 'ignored'],
            ['krankenhaus_kurzname' => 'Klinikum Beispiel'],
            ['krankenhaus_kurzname' => 'Klinikum Beispiel'],
        ]);

        self::assertSame(['Klinikum Beispiel'], $names);
    }

    public function testProfileSkipsBlankCatalogNamesAndBlankShortNames(): void
    {
        $profile = $this->guard->profile(1, [
            1 => 'Klinikum Beispiel',
            2 => '   ',
        ], ['', 'Klinikum Beispiel', '  klinikum beispiel  ']);

        self::assertFalse($profile->multiple);
        self::assertSame(['Klinikum Beispiel'], $profile->distinctDisplays);
        self::assertArrayNotHasKey('', $profile->hospitalIdsByNormalizedName);
    }

    public function testFileWithoutAShortNameStaysAssignedToTheSelectedHospital(): void
    {
        $profile = $this->guard->profile(1, [1 => 'Klinikum Beispiel'], []);

        self::assertFalse($profile->multiple);
        self::assertNull($profile->differingFileLabel);
        $this->guard->assertRow($profile, null);
    }
}
