<?php

declare(strict_types=1);

namespace App\Tests\DataFixtures\Unit\Generator\Application\Catalog;

use App\Allocation\Infrastructure\Faker\Provider\MedicalSpecialities;
use App\DataFixtures\Generator\Application\Catalog\CatalogLookupType;
use App\DataFixtures\Generator\Application\Catalog\GeneratorKeys;
use App\DataFixtures\Generator\Application\Catalog\GeneratorVocabulary;
use App\DataFixtures\Pattern\Application\PatternSet;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GeneratorVocabularyTest extends TestCase
{
    #[DataProvider('departmentSources')]
    public function testCollectsTheDepartmentsOfEverySource(string $department): void
    {
        self::assertContains($department, $this->vocabulary()->departments());
    }

    public function testListsEveryDepartmentOnce(): void
    {
        $departments = $this->vocabulary()->departments();

        self::assertSame(array_values(array_unique($departments)), $departments);
    }

    /**
     * Category 7 departments are fields of their own (#910).
     */
    #[DataProvider('specialitiesOfDepartments')]
    public function testKnowsTheSpecialityOfADepartment(string $department, string $speciality): void
    {
        self::assertSame($speciality, $this->vocabulary()->specialityOfDepartment()[$department]);
    }

    public function testCollectsTheSpecialities(): void
    {
        self::assertContains('paediatrics', $this->vocabulary()->specialities());
    }

    public function testCollectsTheAssignments(): void
    {
        self::assertSame(['Arzt/Arzt', 'Einweisung', 'Notzuweisung', 'Patient', 'RD', 'ZLST'], $this->vocabulary()->lookups(CatalogLookupType::Assignment));
    }

    public function testLeavesOutTheMarkerForPresentInfections(): void
    {
        self::assertNotContains('_present', $this->vocabulary()->lookups(CatalogLookupType::Infection));
    }

    /**
     * The default labels are the synthetic catalog; the speciality of a key is the field of its unit there.
     *
     * @param array{label: string, speciality: string} $department
     */
    #[DataProvider('departmentKeys')]
    public function testEveryDepartmentKeyMatchesTheSyntheticCatalog(string $key, array $department): void
    {
        self::assertMatchesRegularExpression('/^[a-z]+(-[a-z]+)*$/', $key);
        self::assertContains($department['label'], MedicalSpecialities::unitNames());
        self::assertSame(GeneratorKeys::SPECIALITIES[$department['speciality']], MedicalSpecialities::fieldOfUnit($department['label']));
    }

    #[DataProvider('specialityKeys')]
    public function testEverySpecialityKeyIsAFieldOfTheSyntheticCatalog(string $label): void
    {
        self::assertContains($label, MedicalSpecialities::fieldNames());
    }

    #[DataProvider('departmentNames')]
    public function testFindsTheKeyOfALabelOrAKey(string $name): void
    {
        self::assertSame('stroke-unit', GeneratorKeys::department($name));
    }

    public function testRefusesAnUnknownDepartment(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        GeneratorKeys::department('Herzchirurgie');
    }

    #[DataProvider('indicationSources')]
    public function testCollectsTheCodesOfPatternsAndScenarios(string $code): void
    {
        self::assertContains($code, $this->vocabulary()->indicationCodes());
    }

    public function testEveryCollectedCodeHasThreeDigits(): void
    {
        self::assertSame([], preg_grep('/^\d{3}$/', $this->vocabulary()->indicationCodes(), \PREG_GREP_INVERT));
    }

    /**
     * Core department, optional department, closure department, indication group, flu-wave closure.
     *
     * @return iterable<string, array{string}>
     */
    public static function departmentSources(): iterable
    {
        yield 'core department' => ['cardiology'];
        yield 'optional department' => ['neonatology'];
        yield 'closure department' => ['general-psychiatry'];
        yield 'indication group' => ['spine-surgery'];
        yield 'flu-wave closure' => ['infectious-diseases'];
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function specialitiesOfDepartments(): iterable
    {
        yield 'stroke unit' => ['stroke-unit', 'neurology'];
        yield 'urology' => ['urology', 'urology'];
        yield 'ophthalmology' => ['ophthalmology', 'ophthalmology'];
        yield 'ENT' => ['ent', 'ent'];
    }

    /**
     * @return iterable<string, array{string, array{label: string, speciality: string}}>
     */
    public static function departmentKeys(): iterable
    {
        foreach (GeneratorKeys::DEPARTMENTS as $key => $department) {
            yield $key => [$key, $department];
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function specialityKeys(): iterable
    {
        foreach (GeneratorKeys::SPECIALITIES as $key => $label) {
            yield $key => [$label];
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function departmentNames(): iterable
    {
        yield 'the label' => ['Schlaganfallmedizin'];
        yield 'the key' => ['stroke-unit'];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function indicationSources(): iterable
    {
        yield 'default pattern' => ['322'];
        yield 'full-care pattern only' => ['530'];
        yield 'scenarios' => ['224'];
    }

    private function vocabulary(): GeneratorVocabulary
    {
        return new GeneratorVocabulary(PatternSet::defaults());
    }
}
