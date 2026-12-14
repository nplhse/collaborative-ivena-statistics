<?php

declare(strict_types=1);

namespace App\Tests\DataFixtures\Unit\Structure\Application;

use App\DataFixtures\Generator\Application\Catalog\GeneratorKeys;
use App\DataFixtures\Structure\Application\DefaultStructurePatterns;
use App\DataFixtures\Structure\Application\DepartmentStructure;
use App\DataFixtures\Structure\Application\StructureRules;
use App\DataFixtures\Structure\Dto\Capability;
use App\DataFixtures\Structure\Dto\ClosureModel;
use App\DataFixtures\Structure\Dto\HospitalConfiguration;
use App\DataFixtures\Structure\Dto\HospitalResources;
use App\DataFixtures\Structure\Dto\ObstetricsLevel;
use App\DataFixtures\Structure\Dto\StrokeUnitLevel;
use App\DataFixtures\Structure\Dto\StructurePatternSet;
use App\DataFixtures\Structure\Dto\TraumaLevel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StructureRulesTest extends TestCase
{
    public function testTheCodeDefaultsAreCoherent(): void
    {
        self::assertSame([], StructureRules::setViolations(new DefaultStructurePatterns()->get()));
    }

    /**
     * The weights of one tier and size are shares in five percent steps that sum to 1.
     */
    #[DataProvider('tiersAndSizes')]
    public function testTheDefaultWeightsOfEveryTierAndSizeSumToOne(string $tier, string $size): void
    {
        self::assertEqualsWithDelta(1.0, array_sum(new DefaultStructurePatterns()->get()->weightsFor($tier, $size)), 0.0001);
    }

    public function testASmallBasicCareHospitalIsMostlyAGeneralHospital(): void
    {
        self::assertSame(['basic-general' => 0.55, 'basic-obstetrics' => 0.20, 'basic-cardio' => 0.10, 'basic-stroke' => 0.10, 'basic-neurosurgery' => 0.05], new DefaultStructurePatterns()->get()->weightsFor('Basic', 'Small'));
    }

    /**
     * The structure uses the department keys of the generator vocabulary (#875), and every generator department
     * has a place.
     */
    public function testEveryGeneratorDepartmentHasAPlaceInTheStructure(): void
    {
        self::assertEqualsCanonicalizing(array_keys(GeneratorKeys::DEPARTMENTS), DepartmentStructure::all());
    }

    /**
     * Every field is the speciality key its departments are written with.
     */
    #[DataProvider('fields')]
    public function testAFieldIsTheSpecialityOfItsDepartments(string $field): void
    {
        foreach (DepartmentStructure::FIELDS[$field] as $department) {
            self::assertSame($field, GeneratorKeys::DEPARTMENTS[$department]['speciality'], $department);
        }
    }

    public function testTheCoreDepartmentsAreLabelledLikeTheCatalog(): void
    {
        self::assertSame(['Kardiologie', 'Gastroenterologie', 'Pulmologie', 'Allgemeinchirurgie', 'Unfallchirurgie'], DepartmentStructure::labels(DepartmentStructure::CORE));
    }

    public function testResourcesImplyTheirDepartments(): void
    {
        self::assertSame(['neurosurgery', 'stroke-unit', 'general-neurology', 'obstetrics', 'prenatal-medicine', 'neonatology', 'general-paediatrics'], DepartmentStructure::impliedBy(new HospitalResources(
            neurosurgery: true,
            strokeUnit: StrokeUnitLevel::REGIONAL,
            obstetrics: ObstetricsLevel::PERINATAL,
            paediatrics: true,
        )));
    }

    public function testIncoherentConfigurationsAreReported(): void
    {
        $configuration = new HospitalConfiguration(
            key: 'broken',
            weights: ['Basic' => ['Tiny' => 1.0]],
            resources: new HospitalResources(traumaLevel: TraumaLevel::SUPRA, obstetrics: ObstetricsLevel::PERINATAL),
            departments: ['stroke-unit', 'dentistry'],
            fieldCounts: [
                'surgery' => [0 => 0.5, 2 => 0.4],
                'paediatrics' => [1 => 1.0],
                'dermatology' => [0 => 1.0],
            ],
        );

        self::assertSame([
            'broken: a supraregional trauma centre needs neurosurgery',
            'broken: a perinatal centre needs paediatrics',
            'broken: "stroke-unit" follows from a resource and cannot be listed on its own',
            'broken: unknown department "dentistry"',
            'broken: field "surgery": shares sum to 0.900, not 1',
            'broken: field "surgery": 2 departments, but the field has 1',
            'broken: field "paediatrics" needs paediatrics',
            'broken: unknown field "dermatology"',
            'broken: unknown tier or size "Basic/Tiny"',
        ], StructureRules::configurationViolations($configuration));
    }

    public function testAnIncoherentClosureModelIsReported(): void
    {
        $set = new StructurePatternSet(
            array_values(new DefaultStructurePatterns()->get()->configurations),
            gates: [],
            resusShares: [],
            closures: new ClosureModel(
                eventSizes: ['single' => ['share' => 0.5, 'min' => 0.0, 'max' => 0.0], 'odd' => ['share' => 0.5, 'min' => 0.8, 'max' => 0.2]],
                durations: ['week' => ['share' => 1.0, 'min' => 60, 'max' => 10080]],
                careLevels: ['icu' => 1.0],
                weekdays: [8 => 1.0],
                fieldWeights: [],
                groupShare: 1.5,
            ),
        );

        self::assertSame([
            'closure event size "odd": the range must lie within 0 to 1',
            'closure duration "week": minutes must lie within 1 to 1,440',
            'unknown closure care level "icu"',
            'closure weekday 8 needs a factor of at least 0',
            'the closure group share must lie within 0 to 1',
        ], StructureRules::setViolations($set));
    }

    public function testASetNeedsAConfigurationForEveryTierAndSize(): void
    {
        self::assertSame([
            'no configuration for Extended/Small', 'no configuration for Extended/Medium', 'no configuration for Extended/Large',
            'no configuration for Full/Small', 'no configuration for Full/Medium', 'no configuration for Full/Large',
        ], StructureRules::setViolations($this->onlyBasicCare()));
    }

    /**
     * @param list<string> $blocked
     */
    #[DataProvider('capabilityGates')]
    public function testACapabilityGateBlocksItsCodeWithoutTheCapability(HospitalResources $resources, array $blocked): void
    {
        self::assertSame($blocked, $this->onlyBasicCare()->blockedIndications($resources));
    }

    public function testADepartmentGateNeedsAKnownDepartment(): void
    {
        self::assertSame(['department gate "79": unknown department "dermatology"'], StructureRules::setViolations($this->withDepartmentGates()));
    }

    /**
     * @param list<string> $departments
     * @param list<string> $blocked
     */
    #[DataProvider('departmentGates')]
    public function testDepartmentGatesBlockCodesWhoseDepartmentIsMissing(array $departments, array $blocked): void
    {
        self::assertSame($blocked, $this->withDepartmentGates()->blockedByDepartments($departments));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function tiersAndSizes(): iterable
    {
        foreach (StructureRules::TIERS as $tier) {
            foreach (StructureRules::SIZES as $size) {
                yield $tier.'/'.$size => [$tier, $size];
            }
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function fields(): iterable
    {
        foreach (array_keys(DepartmentStructure::FIELDS) as $field) {
            yield $field => [$field];
        }
    }

    /**
     * @return iterable<string, array{HospitalResources, list<string>}>
     */
    public static function capabilityGates(): iterable
    {
        yield 'without a cath lab' => [new HospitalResources(), ['332']];
        yield 'with a cath lab' => [new HospitalResources(cathlab: true), []];
    }

    /**
     * @return iterable<string, array{list<string>, list<string>}>
     */
    public static function departmentGates(): iterable
    {
        yield 'with urology' => [['cardiology', 'urology'], ['72', '79']];
        yield 'without any department' => [[], ['71', '72', '79']];
    }

    private function onlyBasicCare(): StructurePatternSet
    {
        return new StructurePatternSet(
            [new HospitalConfiguration('only-basic', ['Basic' => ['Small' => 1.0, 'Medium' => 1.0, 'Large' => 1.0]], new HospitalResources())],
            gates: ['332' => Capability::CATHLAB],
            resusShares: ['basic' => 0.02],
        );
    }

    private function withDepartmentGates(): StructurePatternSet
    {
        return new StructurePatternSet(
            array_values(new DefaultStructurePatterns()->get()->configurations),
            gates: [],
            resusShares: ['basic' => 0.02],
            departmentGates: ['71' => 'urology', '72' => 'ophthalmology', '79' => 'dermatology'],
        );
    }
}
