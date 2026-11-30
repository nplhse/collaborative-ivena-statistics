<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Application\Mapping;

use App\Import\Application\Exception\ImportException;
use App\Import\Application\Mapping\ClosureHospitalGuard;
use PHPUnit\Framework\Attributes\DataProvider;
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

    public function testMultipleNamesRejectRowsOfAnotherHospital(): void
    {
        $profile = $this->guard->profile(1, [1 => 'Klinikum Beispiel', 9 => 'Klinikum Weststadt'], ['Klinikum Beispiel', 'Andere Klinik']);

        $this->expectException(ImportException::class);
        $this->expectExceptionMessageMatches('/"Andere Klinik".*Split the file/');
        try {
            $this->guard->assertRow($profile, 'Andere Klinik');
        } catch (ImportException $e) {
            self::assertSame('HOSPITAL_MISMATCH', $e->getCodeStr());
            throw $e;
        }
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

    #[DataProvider('shortNamesMissingTheSelectedCatalogNameProvider')]
    public function testMultipleNamesThatMissTheSelectedCatalogNameRejectEveryRow(string $shortName): void
    {
        $names = [
            7 => 'Universitätsklinikum Nordstadt und Südstadt, Standort Südstadt',
            9 => 'Klinikum Weststadt',
        ];
        $profile = $this->guard->profile(7, $names, ['Universitätsklinikum Südstadt', 'Klinikum Weststadt']);

        $this->expectException(ImportException::class);
        $this->expectExceptionMessage('Split the file');
        try {
            $this->guard->assertRow($profile, $shortName);
        } catch (ImportException $e) {
            self::assertSame('HOSPITAL_MISMATCH', $e->getCodeStr());
            throw $e;
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function shortNamesMissingTheSelectedCatalogNameProvider(): iterable
    {
        yield 'short name of the selected hospital' => ['Universitätsklinikum Südstadt'];
        yield 'name of another catalog hospital' => ['Klinikum Weststadt'];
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
