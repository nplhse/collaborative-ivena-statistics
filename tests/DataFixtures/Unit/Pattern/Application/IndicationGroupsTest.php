<?php

declare(strict_types=1);

namespace App\Tests\DataFixtures\Unit\Pattern\Application;

use App\Allocation\Infrastructure\Faker\Provider\MedicalSpecialities;
use App\DataFixtures\Pattern\Application\IndicationGroups;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class IndicationGroupsTest extends TestCase
{
    #[DataProvider('indicationGroups')]
    public function testEveryGroupUsesCatalogDepartments(string $prefix): void
    {
        foreach (array_keys(IndicationGroups::all()[$prefix]['departments']) as $department) {
            self::assertContains($department, MedicalSpecialities::unitNames());
        }
    }

    #[DataProvider('shares')]
    public function testTheSharesOfEveryGroupSumToOne(string $prefix, string $key): void
    {
        self::assertEqualsWithDelta(1.0, array_sum(IndicationGroups::all()[$prefix][$key]), 0.001);
    }

    #[DataProvider('indicationGroups')]
    public function testTheFemaleShareIsAProbability(string $prefix): void
    {
        $female = IndicationGroups::all()[$prefix]['female'];

        self::assertGreaterThanOrEqual(0.0, $female);
        self::assertLessThanOrEqual(1.0, $female);
    }

    /**
     * Old patients in three bands, so the 90s do not get as many cases as the 70s; children are 1 to 17, no age 0
     * (#909).
     */
    #[DataProvider('indicationGroups')]
    public function testAgesComeInBands(string $prefix): void
    {
        $ages = IndicationGroups::all()[$prefix]['ages'];

        self::assertArrayNotHasKey('65-99', $ages);
        foreach (array_keys($ages) as $range) {
            self::assertMatchesRegularExpression('/^\d{1,2}-\d{2}$/', $range);
            self::assertStringStartsNotWith('0-', $range, 'children are 1 to 17');
        }
        if (isset($ages['90-99'])) {
            self::assertLessThan($ages['80-89'], $ages['90-99'], 'fewer patients over 90 than in their 80s');
        }
    }

    #[DataProvider('pregnantGroups')]
    public function testPregnantPatientsAreWomenFrom15To49(string $prefix): void
    {
        $group = IndicationGroups::all()[$prefix];

        self::assertSame(1.0, $group['female']);
        foreach (array_keys($group['ages']) as $range) {
            [$min, $max] = array_map(intval(...), explode('-', $range));
            self::assertTrue($min >= 15 && $max <= 49, \sprintf('pregnant patients are 15 to 49, not %s', $range));
        }
    }

    /**
     * The longest prefix wins: a code takes the field of the most specific group.
     */
    #[DataProvider('fields')]
    public function testACodeTakesTheFieldOfItsMostSpecificGroup(string $code, string $field, mixed $expected): void
    {
        self::assertSame($expected, IndicationGroups::forCode($code)[$field]);
    }

    #[DataProvider('departments')]
    public function testACodeGoesToTheDepartmentOfItsGroup(string $code, string $department): void
    {
        self::assertArrayHasKey($department, IndicationGroups::forCode($code)['departments']);
    }

    #[DataProvider('sameGroups')]
    public function testCodesShareTheirGroup(string $code, string $other): void
    {
        self::assertSame(IndicationGroups::forCode($code), IndicationGroups::forCode($other));
    }

    public function testAFaceInjuryHasAGroupOfItsOwn(): void
    {
        self::assertNotSame(IndicationGroups::forCode('22'), IndicationGroups::forCode('223'));
    }

    #[DataProvider('obstetricCodes')]
    public function testObstetricCasesArePregnant(string $code): void
    {
        self::assertSame(1.0, IndicationGroups::forCode($code)['flags']['is_pregnant']);
    }

    /**
     * Urgency 2 is the common case in internal medicine, with few urgency 3 cases (#909).
     */
    #[DataProvider('internalMedicineCodes')]
    public function testUrgencyTwoIsTheCommonCase(string $code): void
    {
        $urgency = IndicationGroups::forCode($code)['urgency'];

        self::assertGreaterThanOrEqual(0.85, $urgency['2']);
        self::assertLessThanOrEqual(0.10, $urgency['3'] ?? 0.0);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function indicationGroups(): iterable
    {
        foreach (array_keys(IndicationGroups::all()) as $prefix) {
            yield (string) $prefix => [(string) $prefix];
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function shares(): iterable
    {
        foreach (array_keys(IndicationGroups::all()) as $prefix) {
            foreach (['departments', 'urgency', 'ages'] as $key) {
                yield $prefix.' '.$key => [(string) $prefix, $key];
            }
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function pregnantGroups(): iterable
    {
        foreach (IndicationGroups::all() as $prefix => $group) {
            if (($group['flags']['is_pregnant'] ?? 0.0) >= 1.0) {
                yield (string) $prefix => [(string) $prefix];
            }
        }
    }

    /**
     * @return iterable<string, array{string, string, mixed}>
     */
    public static function fields(): iterable
    {
        yield 'STEMI' => ['332', 'departments', ['Kardiologie' => 1.0]];
        yield 'paediatrics' => ['511', 'ages', ['1-17' => 1.0]];
        yield 'gynaecology' => ['551', 'female', 1.0];
        yield 'hip fracture' => ['273', 'ages', ['40-64' => 0.10, '65-79' => 0.30, '80-89' => 0.40, '90-99' => 0.20]];
        yield 'urology' => ['711', 'departments', ['Allgemeine Urologie' => 1.0]];
        yield 'ophthalmology' => ['729', 'departments', ['Allgemeine Augenheilkunde' => 1.0]];
        yield 'ENT' => ['731', 'departments', ['Rhinologie' => 1.0]];
        yield 'internal medicine has a few children' => ['322', 'ages', ['1-17' => 0.05, '18-39' => 0.10, '40-64' => 0.25, '65-79' => 0.25, '80-89' => 0.25, '90-99' => 0.10]];
        yield 'stroke is mostly urgency 1' => ['421', 'urgency', ['1' => 0.90, '2' => 0.10]];
        yield 'STEMI is mostly urgency 1' => ['332', 'urgency', ['1' => 0.90, '2' => 0.10]];
        yield 'CPR is urgency 1' => ['132', 'urgency', ['1' => 1.0]];
        yield 'acute fetal danger' => ['530', 'urgency', ['1' => 0.90, '2' => 0.10]];
        yield 'polytrauma' => ['211', 'urgency', ['1' => 0.80, '2' => 0.20]];
        yield 'other multiple injuries are no polytrauma' => ['214', 'urgency', ['1' => 0.05, '2' => 0.70, '3' => 0.25]];
        yield 'catheter change' => ['716', 'urgency', ['2' => 0.15, '3' => 0.85]];
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function departments(): iterable
    {
        yield 'stroke' => ['421', 'Schlaganfallmedizin'];
        yield 'psychiatry' => ['432', 'Allgemeine Psychiatrie'];
        yield 'gynaecology, not obstetrics' => ['551', 'Gynäkologie'];
        yield 'spine' => ['252', 'Wirbelsäulenchirurgie'];
        foreach (['521', '526', '536', '546', '549'] as $code) {
            yield 'obstetrics: '.$code => [$code, 'Geburtshilfe'];
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function sameGroups(): iterable
    {
        yield 'acute fetal danger' => ['530', '540'];
        yield 'back pain' => ['25', '254'];
        yield 'polytrauma with and without head injury' => ['211', '212'];
        yield 'superficial injury' => ['214', '219'];
        yield 'urosepsis is a urology case' => ['71', '718'];
        yield 'catheter' => ['715', '717'];
        yield 'codes without a group behave like internal medicine' => ['3', '751'];
        yield 'no indication' => ['3', ''];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function obstetricCodes(): iterable
    {
        foreach (['521', '526', '536', '546', '549'] as $code) {
            yield $code => [$code];
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function internalMedicineCodes(): iterable
    {
        foreach (['322', '311', '353', '341', '361'] as $code) {
            yield $code => [$code];
        }
    }
}
