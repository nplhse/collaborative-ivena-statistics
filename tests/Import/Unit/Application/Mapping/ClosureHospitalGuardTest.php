<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Application\Mapping;

use App\Import\Application\Mapping\ClosureHospitalGuard;
use App\Import\Application\ShortName\ShortNameRowCheck;
use PHPUnit\Framework\TestCase;

/**
 * The hospital profile of a closure file (#2669): the row check itself is ShortNameRowCheck; the profile only names a
 * differing label and switches the check off for the development-only override of a single-label file (#878).
 */
final class ClosureHospitalGuardTest extends TestCase
{
    private const array CATALOG = [1 => 'Klinikum Nord', 2 => 'Kreiskrankenhaus Süd'];

    private ClosureHospitalGuard $guard;

    private ShortNameRowCheck $shortNames;

    #[\Override]
    protected function setUp(): void
    {
        $this->guard = new ClosureHospitalGuard();
        // "KH Süd" is the IVENA short name of hospital 2; "Klinikum Nord" that of the selected hospital 1.
        $this->shortNames = new ShortNameRowCheck(1, ['klinikum nord' => 1, 'kh süd' => 2, 'praxis ost' => null]);
    }

    public function testACollapsedSpellingOfTheSelectedHospitalIsNoDifferingLabel(): void
    {
        $profile = $this->guard->profile(1, self::CATALOG, ['  klinikum   NORD '], $this->shortNames);

        self::assertSame('Klinikum Nord', $profile->selectedDisplayName);
        self::assertNull($profile->differingFileLabel);
        self::assertTrue($profile->checkRows);
    }

    public function testASingleOtherLabelIsNamedAndTheRowsAreChecked(): void
    {
        $profile = $this->guard->profile(1, self::CATALOG, ['KH Süd'], $this->shortNames);

        self::assertSame('KH Süd', $profile->differingFileLabel);
        self::assertTrue($profile->checkRows);
        self::assertNull($profile->overriddenFileLabel);
    }

    public function testSeveralLabelsAreNoDifferingLabelAndTheRowsAreChecked(): void
    {
        $profile = $this->guard->profile(1, self::CATALOG, ['Klinikum Nord', 'KH Süd'], $this->shortNames, hospitalOverride: true);

        self::assertNull($profile->differingFileLabel);
        self::assertTrue($profile->checkRows, 'the override does not spread one file across hospitals');
        self::assertNull($profile->overriddenFileLabel);
    }

    public function testTheOverrideStoresASingleLabelOfAnotherHospitalOnTheSelectedHospital(): void
    {
        $profile = $this->guard->profile(1, self::CATALOG, ['KH Süd'], $this->shortNames, hospitalOverride: true);

        self::assertFalse($profile->checkRows);
        self::assertTrue($profile->hospitalOverride);
        self::assertSame('KH Süd', $profile->overriddenFileLabel);
    }

    public function testTheOverrideRecordsNoLabelWhenTheSingleLabelIsNoOtherHospital(): void
    {
        foreach (['Klinikum Nord', 'Praxis Ost', 'Unbekannt'] as $label) {
            $profile = $this->guard->profile(1, self::CATALOG, [$label], $this->shortNames, hospitalOverride: true);

            self::assertFalse($profile->checkRows, $label);
            self::assertNull($profile->overriddenFileLabel, $label);
        }
    }

    public function testAFileWithoutAShortNameIsCheckedWithoutADifferingLabel(): void
    {
        $profile = $this->guard->profile(1, self::CATALOG, ['', '   '], $this->shortNames, hospitalOverride: true);

        self::assertNull($profile->differingFileLabel);
        self::assertTrue($profile->checkRows);
    }

    public function testAMissingSelectedHospitalIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->guard->profile(9, self::CATALOG, [], $this->shortNames);
    }

    public function testDistinctShortNamesIgnoreNonStringsAndRepeatedLabels(): void
    {
        $names = $this->guard->distinctShortNames([
            ['other' => 'ignored'],
            ['krankenhaus_kurzname' => 'Klinikum Nord'],
            ['krankenhaus_kurzname' => ' klinikum nord '],
            ['krankenhaus_kurzname' => 'KH Süd'],
        ]);

        self::assertSame(['Klinikum Nord', 'KH Süd'], $names);
    }
}
