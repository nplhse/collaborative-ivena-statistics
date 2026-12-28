<?php

declare(strict_types=1);

namespace App\Tests\DataFixtures\Unit\Generator\Application;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Enum\HospitalLocation;
use App\Allocation\Domain\Enum\HospitalSize;
use App\Allocation\Domain\Enum\HospitalTier;
use App\DataFixtures\FixtureVolume;
use App\DataFixtures\Generator\Application\HospitalProfile;
use App\DataFixtures\Generator\Application\HospitalProfileResolver;
use App\DataFixtures\Generator\Application\ProfileSelection;
use App\DataFixtures\Generator\Infrastructure\Random\RandomStreams;
use App\DataFixtures\Pattern\Application\DefaultDistributionPatterns;
use App\DataFixtures\Pattern\Dto\DistributionPattern;
use App\DataFixtures\Pattern\Infrastructure\Sampling\WeightedCategoricalSampler;
use App\DataFixtures\Structure\Application\DefaultStructurePatterns;
use App\DataFixtures\Structure\Application\DepartmentStructure;
use App\DataFixtures\Structure\Application\StructureRules;
use App\DataFixtures\Structure\Dto\HospitalResources;
use App\DataFixtures\Structure\Dto\ObstetricsLevel;
use App\DataFixtures\Structure\Dto\StrokeUnitLevel;
use App\DataFixtures\Structure\Dto\TraumaLevel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

final class HospitalProfileResolverTest extends TestCase
{
    public function testEveryFullCareHospitalHasACathLab(): void
    {
        foreach ($this->profiles(50, HospitalTier::FULL, HospitalSize::MEDIUM) as $profile) {
            self::assertTrue($profile->hasCathlab);
        }
    }

    /**
     * Basic/Small draws `basic-cardio` with weight 0.10 and Extended/Medium every configuration but
     * `extended-no-cathlab` (0.10), so about 10 % and 90 % have a cath lab.
     */
    #[DataProvider('cathLabShares')]
    public function testTheShareOfHospitalsWithACathLabFollowsTheConfigurations(HospitalTier $tier, HospitalSize $size, float $share): void
    {
        $profiles = $this->profiles(400, $tier, $size);

        self::assertEqualsWithDelta($share, \count(array_filter($profiles, static fn (HospitalProfile $profile): bool => $profile->hasCathlab)) / 400, 0.04);
    }

    public function testASmallHospitalCanGetASpecialisedCapability(): void
    {
        $configurations = array_map(static fn (HospitalProfile $profile): string => $profile->configuration, $this->profiles(400, HospitalTier::BASIC, HospitalSize::SMALL));

        self::assertContains('basic-neurosurgery', $configurations, 'uncommon, weight 0.05');
        self::assertContains('basic-stroke', $configurations);
        self::assertGreaterThan(\count(array_keys($configurations, 'basic-neurosurgery', true)), \count(array_keys($configurations, 'basic-general', true)), 'common configurations occur more often');
    }

    public function testTheSameSeedGivesTheSameProfiles(): void
    {
        self::assertEquals($this->profiles(100, HospitalTier::EXTENDED, HospitalSize::MEDIUM), $this->profiles(100, HospitalTier::EXTENDED, HospitalSize::MEDIUM));
    }

    public function testAnotherSeedGivesOtherProfiles(): void
    {
        self::assertNotEquals($this->profiles(100, HospitalTier::EXTENDED, HospitalSize::MEDIUM), $this->profiles(100, HospitalTier::EXTENDED, HospitalSize::MEDIUM, 741));
    }

    /**
     * Departments follow the resources: a stroke unit brings stroke medicine and neurology,
     * neurosurgery its department, obstetrics the delivery ward, a perinatal centre neonatology, and
     * without paediatrics there is no paediatric department.
     */
    #[DataProvider('segments')]
    public function testEveryDrawnStructureIsCoherent(HospitalTier $tier, HospitalSize $size): void
    {
        foreach ($this->profiles(100, $tier, $size) as $profile) {
            $resources = $profile->resources;
            $label = $profile->configuration;

            self::assertSame([], StructureRules::resourceViolations($resources), $label);
            self::assertSame([], $this->notOffered($profile, DepartmentStructure::labels(DepartmentStructure::CORE)), $label);
            self::assertSame(StrokeUnitLevel::NONE !== $resources->strokeUnit, $profile->offers('Schlaganfallmedizin'), $label);
            self::assertTrue(StrokeUnitLevel::NONE === $resources->strokeUnit || $profile->offers('Allgemeine Neurologie'), $label.': a stroke unit brings neurology');
            self::assertSame($resources->neurosurgery, $profile->offers('Neurochirurgie'), $label);
            self::assertSame(ObstetricsLevel::NONE !== $resources->obstetrics, $profile->offers('Geburtshilfe'), $label);
            self::assertSame(ObstetricsLevel::PERINATAL === $resources->obstetrics, $profile->offers('Neonatologie'), $label);
            $paediatrics = ['Allgemeine Pädiatrie', 'Kinderkardiologie', 'Kindergastroenterologie'];
            self::assertTrue($resources->paediatrics || $paediatrics === $this->notOffered($profile, $paediatrics), $label.': no paediatric department without paediatrics');
        }
    }

    /**
     * `full-maximum` has two further internal medicine departments and one further surgical one in
     * every draw, so it always offers nephrology, infectiology and visceral surgery.
     */
    #[DataProvider('maximumCareDepartments')]
    public function testFieldCountsPickTheMostCommonDepartmentsOfAField(string $department): void
    {
        foreach ($this->profiles(50, HospitalTier::FULL, HospitalSize::LARGE, selection: new ProfileSelection(configuration: 'full-maximum')) as $profile) {
            self::assertTrue($profile->offers($department));
        }
    }

    public function testFullCareOffersNearlyEveryDepartment(): void
    {
        self::assertLessThan(4.0, $this->meanMissingDepartments(HospitalTier::FULL, HospitalSize::LARGE));
    }

    #[DataProvider('tierOrder')]
    public function testAHigherTierOffersMoreDepartments(HospitalTier $higher, HospitalTier $lower): void
    {
        self::assertLessThan($this->meanMissingDepartments($lower, HospitalSize::MEDIUM), $this->meanMissingDepartments($higher, HospitalSize::MEDIUM));
    }

    public function testAnUncommonConfigurationCanBeSelectedExplicitly(): void
    {
        $profile = $this->resolve(HospitalTier::BASIC, HospitalSize::SMALL, new ProfileSelection(configuration: 'basic-neurosurgery'));

        self::assertSame('basic-neurosurgery', $profile->configuration);
        self::assertTrue($profile->resources->neurosurgery);
        self::assertTrue($profile->offers('Neurochirurgie'));
        self::assertSame(TraumaLevel::REGIONAL, $profile->resources->traumaLevel);
        self::assertSame(0.05, $profile->resusShare, 'resuscitation room share of a regional trauma centre');
        self::assertNotContains('211', $profile->blockedIndications, 'a regional trauma centre takes polytrauma');
    }

    public function testASingleResourceCanBeSwitchedOn(): void
    {
        $profile = $this->resolve(HospitalTier::BASIC, HospitalSize::SMALL, new ProfileSelection(configuration: 'basic-general', cathlab: true));

        self::assertTrue($profile->hasCathlab);
        self::assertSame(['211', '212'], array_values(array_intersect($profile->blockedIndications, ['211', '212', '332', '346'])), 'STEMI and cardiogenic shock are no longer blocked');
    }

    public function testCapabilityGatesBlockWhatABasicHospitalLacks(): void
    {
        $profile = $this->resolve(HospitalTier::BASIC, HospitalSize::MEDIUM, new ProfileSelection(configuration: 'basic-general'));

        self::assertSame(['211', '212', '332', '346'], \array_slice($profile->blockedIndications, 0, 4));
        self::assertSame(0.02, $profile->resusShare);
    }

    public function testCapabilityGatesBlockOnlyWhatAFullCareHospitalLacks(): void
    {
        $profile = $this->resolve(HospitalTier::FULL, HospitalSize::LARGE, new ProfileSelection(configuration: 'full-no-obstetrics'));

        self::assertNotContains('332', $profile->blockedIndications);
        self::assertContains('525', $profile->blockedIndications, 'no preterm births without a perinatal centre');
        self::assertSame(0.10, $profile->resusShare);
    }

    /**
     * Shares of hospitals with urology, ENT and ophthalmology (field counts of #910): basic care
     * 0.60 / 0 / 0, extended care 0.90 / 0.40 / 0.10, full care 1.0 / 0.50 / 0.50. Every extended
     * and full configuration uses the same field counts, so the shares hold for the tier.
     */
    #[DataProvider('categorySevenDepartmentShares')]
    public function testUrologyIsCommonAndEyeAndEntMostlyInLargerHospitals(HospitalTier $tier, string $department, float $share, float $delta): void
    {
        $profiles = $this->profiles(400, $tier, HospitalSize::MEDIUM);

        self::assertEqualsWithDelta($share, \count(array_filter($profiles, static fn (HospitalProfile $profile): bool => $profile->offers($department))) / 400, $delta);
    }

    /**
     * A hospital gets urology (71), eye (72) and ENT (73) codes exactly when it offers the department.
     */
    #[DataProvider('departmentGates')]
    public function testDepartmentGatesBlockCategorySevenWithoutTheDepartment(HospitalTier $tier, string $prefix, string $department): void
    {
        foreach ($this->profiles(100, $tier, HospitalSize::LARGE) as $profile) {
            self::assertSame(!$profile->offers($department), \in_array($prefix, $profile->blockedIndications, true), $profile->configuration);
        }
    }

    #[DataProvider('refusedSelections')]
    public function testAnIncoherentOrUnknownSelectionIsRefused(ProfileSelection $selection, string $message): void
    {
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessageIsOrContains($message);

        $this->resolve(HospitalTier::BASIC, HospitalSize::SMALL, $selection);
    }

    /**
     * Volume and tilt are drawn after the configuration and departments, so a hospital keeps the
     * structure it had before; only beds and an explicit volume change its rate.
     */
    public function testTwiceTheReferenceBedsGiveTwoToThePowerOfTheElasticityTimesTheCases(): void
    {
        $reference = $this->resolve(HospitalTier::EXTENDED, HospitalSize::MEDIUM, new ProfileSelection(beds: 450));
        $double = $this->resolve(HospitalTier::EXTENDED, HospitalSize::MEDIUM, new ProfileSelection(beds: 900));

        self::assertEqualsWithDelta(2 ** 0.8, $double->volumeFactor / $reference->volumeFactor, 1e-9, '2 ^ 0.8 = 1.74 times the cases');
        self::assertSame($reference->configuration, $double->configuration);
    }

    public function testTheDailyRateIsThePresetRateOfTheSizeTimesTheHospitalFactor(): void
    {
        $profile = $this->resolve(HospitalTier::EXTENDED, HospitalSize::MEDIUM, new ProfileSelection(beds: 450));

        self::assertEqualsWithDelta(15.0 * $profile->volumeFactor, $profile->dailyRate($this->volume()), 1e-9);
    }

    public function testAnExplicitAnnualVolumeReplacesBedsAndFactorButKeepsTheStructure(): void
    {
        $reference = $this->resolve(HospitalTier::EXTENDED, HospitalSize::MEDIUM, new ProfileSelection(beds: 450));
        $explicit = $this->resolve(HospitalTier::EXTENDED, HospitalSize::MEDIUM, new ProfileSelection(beds: 900, annualVolume: 7300));

        self::assertSame(20.0, $explicit->dailyRate($this->volume()), '7,300 a year are 20 a day, whatever beds and factor say');
        self::assertSame($reference->missingDepartments, $explicit->missingDepartments);
        self::assertEquals($reference->tilt, $explicit->tilt);
    }

    /**
     * The hospital factor is log-normal with mean 1 and spread 0.20: hospitals of one size and with
     * the same beds differ by about a fifth.
     */
    public function testHospitalsOfOneSizeDifferInVolume(): void
    {
        $factors = array_map(static fn (HospitalProfile $profile): float => $profile->volumeFactor, $this->profiles(400, HospitalTier::EXTENDED, HospitalSize::MEDIUM, selection: new ProfileSelection(beds: 450)));

        $mean = array_sum($factors) / \count($factors);
        self::assertEqualsWithDelta(1.0, $mean, 0.04);
        self::assertEqualsWithDelta(0.20, $this->deviation($factors) / $mean, 0.03);
    }

    /**
     * Every hospital tilts all eight categories; the log of a category factor spreads by 0.25.
     */
    public function testHospitalsOfOneSizeDifferInTheirMix(): void
    {
        $profiles = $this->profiles(400, HospitalTier::EXTENDED, HospitalSize::MEDIUM, selection: new ProfileSelection(beds: 450));

        self::assertSame([8], array_values(array_unique(array_map(static fn (HospitalProfile $profile): int => \count($profile->tilt->categories), $profiles))));
        self::assertEqualsWithDelta(0.25, $this->deviation(array_map(static fn (HospitalProfile $profile): float => log($profile->tilt->categories[2]), $profiles)), 0.03);
    }

    public function testTierAndSizeCanBeSelectedForANewHospital(): void
    {
        $profile = $this->resolve(HospitalTier::BASIC, HospitalSize::SMALL, new ProfileSelection(tier: HospitalTier::FULL, size: HospitalSize::LARGE));

        self::assertSame('urban-full', $profile->segment);
        self::assertStringStartsWith('full-', $profile->configuration);
        self::assertSame('Large', $profile->size);
        self::assertSame(0.10, $profile->closureShare, 'default share of closed department-hours of a large hospital');
    }

    /**
     * A preset share is a default: it replaces the share of the size, an explicit share replaces it.
     */
    #[DataProvider('closureShares')]
    public function testTheClosureShareFollowsTheSizeThePresetOrTheSelection(HospitalSize $size, ProfileSelection $selection, float $share): void
    {
        self::assertSame($share, $this->resolve(HospitalTier::BASIC, $size, $selection)->closureShare);
    }

    public function testFiguresOutOfRangeAreRefused(): void
    {
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessageIsOrContains('beds must be more than 0; the annual volume must be more than 0; the closure share must lie from 0 to below 1');

        $this->resolve(HospitalTier::BASIC, HospitalSize::SMALL, new ProfileSelection(beds: 0, annualVolume: -1, closureShare: 1.0));
    }

    public function testWithoutACathLabNoCaseRequiresOne(): void
    {
        self::assertSame(0.0, $this->adjustedFlags(new HospitalResources())['requires_cathlab']);
    }

    public function testACathLabKeepsTheCathLabShareOfThePattern(): void
    {
        self::assertSame($this->pattern()->flagProbabilities()['requires_cathlab'], $this->adjustedFlags(new HospitalResources(cathlab: true))['requires_cathlab']);
    }

    public function testTheProfileSetsTheResusShareAndKeepsTheOtherFlags(): void
    {
        $flags = $this->adjustedFlags(new HospitalResources());

        self::assertSame(0.01, $flags['requires_resus']);
        self::assertSame($this->pattern()->flagProbabilities()['is_cpr'], $flags['is_cpr']);
    }

    public function testTheProfileBlocksDepartmentsAndIndications(): void
    {
        $pattern = new HospitalProfile('urban-basic', new HospitalResources(), 0.01, ['Geburtshilfe'], blockedIndications: ['332'])->applyTo($this->pattern());

        self::assertSame(['Geburtshilfe'], $pattern->departmentsNotOffered());
        self::assertTrue($pattern->blocksIndication('332'));
        self::assertFalse($pattern->blocksIndication('331'));
    }

    /**
     * @return iterable<string, array{HospitalTier, HospitalSize, float}>
     */
    public static function cathLabShares(): iterable
    {
        yield 'basic, small' => [HospitalTier::BASIC, HospitalSize::SMALL, 0.10];
        yield 'extended, medium' => [HospitalTier::EXTENDED, HospitalSize::MEDIUM, 0.90];
    }

    /**
     * @return iterable<string, array{HospitalTier, HospitalSize}>
     */
    public static function segments(): iterable
    {
        foreach ([HospitalTier::BASIC, HospitalTier::EXTENDED, HospitalTier::FULL] as $tier) {
            foreach ([HospitalSize::SMALL, HospitalSize::MEDIUM, HospitalSize::LARGE] as $size) {
                yield $tier->value.', '.$size->value => [$tier, $size];
            }
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function maximumCareDepartments(): iterable
    {
        foreach (['Nephrologie', 'Infektiologie', 'Viszeralchirurgie', 'Neurochirurgie', 'Pränatalmedizin', 'Neonatologie'] as $department) {
            yield $department => [$department];
        }
    }

    /**
     * @return iterable<string, array{HospitalTier, HospitalTier}>
     */
    public static function tierOrder(): iterable
    {
        yield 'full over extended' => [HospitalTier::FULL, HospitalTier::EXTENDED];
        yield 'extended over basic' => [HospitalTier::EXTENDED, HospitalTier::BASIC];
    }

    /**
     * @return iterable<string, array{HospitalTier, string, float, float}>
     */
    public static function categorySevenDepartmentShares(): iterable
    {
        yield 'basic, urology' => [HospitalTier::BASIC, 'Allgemeine Urologie', 0.60, 0.06];
        yield 'basic, ENT' => [HospitalTier::BASIC, 'Rhinologie', 0.0, 0.0];
        yield 'basic, eye' => [HospitalTier::BASIC, 'Allgemeine Augenheilkunde', 0.0, 0.0];
        yield 'extended, urology' => [HospitalTier::EXTENDED, 'Allgemeine Urologie', 0.90, 0.04];
        yield 'extended, ENT' => [HospitalTier::EXTENDED, 'Rhinologie', 0.40, 0.06];
        yield 'extended, eye' => [HospitalTier::EXTENDED, 'Allgemeine Augenheilkunde', 0.10, 0.04];
        yield 'full, urology' => [HospitalTier::FULL, 'Allgemeine Urologie', 1.0, 0.0];
        yield 'full, ENT' => [HospitalTier::FULL, 'Rhinologie', 0.50, 0.06];
        yield 'full, eye' => [HospitalTier::FULL, 'Allgemeine Augenheilkunde', 0.50, 0.06];
    }

    /**
     * @return iterable<string, array{HospitalTier, string, string}>
     */
    public static function departmentGates(): iterable
    {
        foreach ([HospitalTier::BASIC, HospitalTier::EXTENDED, HospitalTier::FULL] as $tier) {
            foreach (['71' => 'Allgemeine Urologie', '72' => 'Allgemeine Augenheilkunde', '73' => 'Rhinologie'] as $prefix => $department) {
                yield $tier->value.', '.$prefix => [$tier, (string) $prefix, $department];
            }
        }
    }

    /**
     * @return iterable<string, array{ProfileSelection, string}>
     */
    public static function refusedSelections(): iterable
    {
        yield 'a supraregional trauma centre without neurosurgery' => [new ProfileSelection(configuration: 'basic-general', traumaLevel: TraumaLevel::SUPRA), 'needs neurosurgery'];
        yield 'an unknown configuration' => [new ProfileSelection(configuration: 'small-university'), 'Unknown hospital configuration "small-university"'];
    }

    /**
     * @return iterable<string, array{HospitalSize, ProfileSelection, float}>
     */
    public static function closureShares(): iterable
    {
        yield 'a small hospital' => [HospitalSize::SMALL, new ProfileSelection(), 0.05];
        yield 'a medium hospital' => [HospitalSize::MEDIUM, new ProfileSelection(), 0.08];
        yield 'a large hospital' => [HospitalSize::LARGE, new ProfileSelection(), 0.10];
        yield 'a selected share' => [HospitalSize::SMALL, new ProfileSelection(closureShare: 0.25), 0.25];
        yield 'the share of a preset' => [HospitalSize::MEDIUM, new ProfileSelection()->withDefaultClosureShare(0.01), 0.01];
        yield 'a selected share over the preset' => [HospitalSize::MEDIUM, new ProfileSelection(closureShare: 0.25)->withDefaultClosureShare(0.01), 0.25];
        yield 'no preset share' => [HospitalSize::MEDIUM, new ProfileSelection()->withDefaultClosureShare(null), 0.08];
    }

    /**
     * @return list<HospitalProfile>
     */
    private function profiles(int $count, HospitalTier $tier, HospitalSize $size, int $seed = 740, ?ProfileSelection $selection = null): array
    {
        return array_map(fn (Hospital $hospital): HospitalProfile => $this->resolver()->resolve($hospital, $seed, $selection), $this->hospitals($count, $tier, $size));
    }

    private function resolve(HospitalTier $tier, HospitalSize $size, ProfileSelection $selection): HospitalProfile
    {
        return $this->profiles(1, $tier, $size, selection: $selection)[0];
    }

    /**
     * @param list<string> $departments
     *
     * @return list<string>
     */
    private function notOffered(HospitalProfile $profile, array $departments): array
    {
        return array_values(array_filter($departments, static fn (string $department): bool => !$profile->offers($department)));
    }

    private function meanMissingDepartments(HospitalTier $tier, HospitalSize $size): float
    {
        return array_sum(array_map(static fn (HospitalProfile $profile): int => \count($profile->missingDepartments), $this->profiles(200, $tier, $size))) / 200;
    }

    /**
     * @param list<float> $values
     */
    private function deviation(array $values): float
    {
        $mean = array_sum($values) / \count($values);

        return sqrt(array_sum(array_map(static fn (float $value): float => ($value - $mean) ** 2, $values)) / \count($values));
    }

    private function pattern(): DistributionPattern
    {
        return new DefaultDistributionPatterns()->get('urban-basic');
    }

    /**
     * @return array<string, float>
     */
    private function adjustedFlags(HospitalResources $resources): array
    {
        return new HospitalProfile('urban-basic', $resources, 0.01)->applyTo($this->pattern())->flagProbabilities();
    }

    /**
     * @return list<Hospital>
     */
    private function hospitals(int $count, HospitalTier $tier, HospitalSize $size): array
    {
        return array_map(static fn (int $i): Hospital => new Hospital()
            ->setName(\sprintf('%s %s %d', $tier->value, $size->value, $i))
            ->setTier($tier)
            ->setSize($size)
            ->setLocation(HospitalLocation::URBAN)
            ->setPublicId(Uuid::v5(Uuid::fromString(Uuid::NAMESPACE_OID), \sprintf('%s-%s-%d', $tier->value, $size->value, $i))), range(0, $count - 1));
    }

    private function volume(): FixtureVolume
    {
        return new FixtureVolume('test', ['Medium' => 1], 12, ['Small' => 10.0, 'Medium' => 15.0, 'Large' => 40.0], 1.0, 0.0, 740, false);
    }

    private function resolver(): HospitalProfileResolver
    {
        return new HospitalProfileResolver(new RandomStreams(), new WeightedCategoricalSampler(), new DefaultStructurePatterns());
    }
}
