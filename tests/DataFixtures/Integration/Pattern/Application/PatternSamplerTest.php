<?php

declare(strict_types=1);

namespace App\Tests\DataFixtures\Integration\Pattern\Application;

use App\Allocation\Domain\Enum\AllocationGender;
use App\Allocation\Domain\Enum\AllocationUrgency;
use App\Allocation\Infrastructure\Faker\Provider\MedicalSpecialities;
use App\DataFixtures\Generator\Infrastructure\Random\RandomStreams;
use App\DataFixtures\Pattern\Application\CoherenceRules;
use App\DataFixtures\Pattern\Application\DefaultDistributionPatterns;
use App\DataFixtures\Pattern\Application\PatternCouplings;
use App\DataFixtures\Pattern\Application\PatternSampler;
use App\DataFixtures\Pattern\Dto\DistributionPattern;
use App\DataFixtures\Pattern\Dto\SampledAllocationAttributes;
use App\DataFixtures\Structure\Application\DepartmentStructure;
use App\Tests\Support\DataFixtures\LoadsFixtureGroups;
use DAMA\DoctrineTestBundle\PHPUnit\ShareSetUpBeforeClassChanges;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * The default patterns sampled against the synthetic reference catalog, which the class loads once. The patterns as
 * data are tested in {@see \App\Tests\DataFixtures\Unit\Pattern\Application\DefaultDistributionPatternsTest}, the
 * couplings by hand in {@see \App\Tests\DataFixtures\Unit\Pattern\Application\PatternCouplingsTest}.
 */
#[ResetDatabase]
#[ShareSetUpBeforeClassChanges]
final class PatternSamplerTest extends KernelTestCase
{
    use LoadsFixtureGroups;

    /** Departments a hospital without obstetrics, neurology and paediatrics lacks. */
    private const array WITHOUT_OBSTETRICS = ['Geburtshilfe', 'Pränatalmedizin', 'Schlaganfallmedizin', 'Allgemeine Neurologie', 'Neurochirurgie', 'Allgemeine Pädiatrie', 'Neonatologie', 'Kinderkardiologie', 'Kindergastroenterologie'];

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        self::loadFixtureGroupsForTheClass(['reference']);
    }

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
    }

    /**
     * Every sampled case has an indication its raw label maps to, arrives after its creation and has no impossible
     * combination (ADR 022); most cases are not emergencies.
     */
    #[DataProvider('patterns')]
    public function testEveryPatternSamplesCoherentCasesAgainstTheSyntheticCatalog(string $name): void
    {
        $cases = $this->sample(new DefaultDistributionPatterns()->get($name), 'patterns', 300, '2026-03-31');

        $urgent = 0;
        foreach ($cases as $sampled) {
            self::assertNotNull($sampled->indicationNormalized);
            self::assertSame($sampled->indicationNormalized->getId(), $sampled->indicationRaw->getTarget()?->getId(), 'the raw label maps to the sampled indication');
            self::assertGreaterThan($sampled->createdAt, $sampled->arrivalAt);
            $this->assertCoherent($sampled);
            $urgent += AllocationUrgency::EMERGENCY === $sampled->urgency ? 1 : 0;
        }
        self::assertLessThan(150, $urgent, 'urgency is not uniform, most cases are not emergencies');
    }

    /**
     * 521, 531 and 541 share the wording "<16 SSW"; the sampler keeps them apart (#864).
     */
    public function testCodesWithTheSameWordingStayApart(): void
    {
        $pattern = new DefaultDistributionPatterns()->get('urban-full')
            ->withDistribution('indication_normalized', ['_present' => 1.0, '521' => 0.5, '531' => 0.3, '541' => 0.2]);

        $codes = [];
        foreach ($this->sample($pattern, 'obstetrics', 200) as $sampled) {
            self::assertNotNull($sampled->indicationNormalized);
            self::assertSame('<16 SSW', $sampled->indicationNormalized->getName());
            self::assertSame($sampled->indicationNormalized->getId(), $sampled->indicationRaw->getTarget()?->getId(), 'the raw label maps to the sampled code');
            self::assertContains($sampled->department->getName(), ['Geburtshilfe', 'Pränatalmedizin', 'Gynäkologie']);
            self::assertSame(AllocationGender::FEMALE, $sampled->gender);
            self::assertTrue($sampled->isPregnant, 'obstetric cases are pregnant');
            $code = (int) $sampled->indicationNormalized->getCode();
            $codes[$code] = ($codes[$code] ?? 0) + 1;
        }

        ksort($codes);
        self::assertSame([521, 531, 541], array_keys($codes), 'all three codes are drawn');
        self::assertGreaterThan($codes[541], $codes[521], 'by their shares');
    }

    public function testAHospitalGetsOnlyDepartmentsItOffers(): void
    {
        $pattern = new DefaultDistributionPatterns()->get('urban-full')->withoutDepartments(self::WITHOUT_OBSTETRICS);

        $departments = array_map(static fn (SampledAllocationAttributes $sampled): ?string => $sampled->department->getName(), $this->sample($pattern, 'offered', 1000));

        self::assertSame([], array_values(array_intersect($departments, self::WITHOUT_OBSTETRICS)));
    }

    public function testWithoutObstetricsThePregnancyCodesAreDrawnAgain(): void
    {
        $pattern = new DefaultDistributionPatterns()->get('urban-full')->withoutDepartments(self::WITHOUT_OBSTETRICS);

        $codes = $this->codes($this->sample($pattern, 'offered', 1000));

        self::assertSame([], array_values(array_filter($codes, static fn (string $code): bool => \in_array(substr($code, 0, 2), ['52', '53', '54'], true))));
    }

    public function testWithOnlyCoreDepartmentsEveryCaseGetsOneOfThem(): void
    {
        $core = DepartmentStructure::labels(DepartmentStructure::CORE);
        $pattern = new DefaultDistributionPatterns()->get('urban-full')->withoutDepartments(array_values(array_diff(MedicalSpecialities::unitNames(), $core)));

        foreach ($this->sample($pattern, 'core', 300) as $sampled) {
            self::assertContains($sampled->department->getName(), $core);
        }
    }

    /**
     * A hospital without cath lab and trauma centre never gets STEMI, cardiogenic shock or polytrauma; the other
     * codes are still drawn.
     */
    #[DataProvider('gatedCodes')]
    public function testGatedCodesAreNotDrawn(string $name, string $other): void
    {
        $pattern = new DefaultDistributionPatterns()->get($name)->withoutIndications(['332', '346', '21']);

        $codes = $this->codes($this->sample($pattern, 'gated', 1000));

        self::assertSame([], array_values(array_filter($codes, static fn (string $code): bool => \in_array($code, ['332', '346'], true) || str_starts_with($code, '21'))));
        self::assertContains($other, $codes, 'the other codes are still drawn');
    }

    public function testACaseHasNoIndicationWhenEveryCodeOfTheMixIsBlocked(): void
    {
        $pattern = new DefaultDistributionPatterns()->get('urban-basic')->withDistribution('indication_normalized', ['_present' => 1.0, '332' => 1.0])->withoutIndications(['332']);

        [$sampled] = $this->sample($pattern, 'blocked', 1);

        self::assertNull($sampled->indicationNormalized);
    }

    /**
     * Accident occasions only for injuries, and a work accident occasion sets the flag (#909).
     */
    public function testAccidentOccasionsComeOnlyWithInjuries(): void
    {
        $accidents = 0;
        foreach ($this->sample(new DefaultDistributionPatterns()->get('urban-basic'), 'couplings', 1000) as $sampled) {
            $code = (string) $sampled->indicationNormalized?->getCode();
            if (\in_array($sampled->occasion->getName(), PatternCouplings::TRAUMA_OCCASIONS, true)) {
                ++$accidents;
                self::assertStringStartsWith('2', $code, 'accident occasion with code '.$code);
            }
            if (PatternCouplings::WORK_ACCIDENT_OCCASION === $sampled->occasion->getName()) {
                self::assertTrue($sampled->isWorkAccident, 'a work accident occasion sets the flag');
            }
        }

        self::assertGreaterThan(0, $accidents, 'injuries still have accidents');
    }

    /**
     * 80 % of the transport times are rounded to five minutes on purpose, a fifth of the rest happen to be
     * multiples of five: about 84 % (#909).
     */
    public function testTransportTimesAreMostlyInStepsOfFiveMinutes(): void
    {
        $cases = $this->sample(new DefaultDistributionPatterns()->get('urban-basic'), 'couplings', 1000);

        $rounded = array_filter($cases, static fn (SampledAllocationAttributes $sampled): bool => 0 === intdiv($sampled->arrivalAt->getTimestamp() - $sampled->createdAt->getTimestamp(), 60) % 5);

        self::assertEqualsWithDelta(0.84, \count($rounded) / 1000, 0.05);
    }

    public function testBasicCareWithACathLabGetsStemi(): void
    {
        self::assertContains('332', $this->codes($this->sample(new DefaultDistributionPatterns()->get('urban-basic'), 'couplings', 1000)));
    }

    /**
     * A hospital with urology but without eye and ENT department (gates 72 and 73, as the profile sets them) gets no
     * eye or ENT cases.
     */
    public function testCategorySevenGoesOnlyToHospitalsWithTheDepartment(): void
    {
        foreach ($this->sample($this->urologyWithoutEyeAndEnt(), 'category-7', 2000) as $sampled) {
            self::assertNotContains(substr((string) $sampled->indicationNormalized?->getCode(), 0, 2), ['72', '73'], 'no eye or ENT case without the department');
            self::assertNotContains($sampled->department->getName(), ['Allgemeine Augenheilkunde', 'Rhinologie']);
        }
    }

    /**
     * Urology cases go to the urology department, adults only and never as emergencies; 6.5 of 100.5 weight points
     * once eye and ENT are blocked, about 6.5 % of 2,000 cases.
     */
    public function testUrologyCasesGoToTheUrologyDepartment(): void
    {
        $urology = array_filter($this->sample($this->urologyWithoutEyeAndEnt(), 'category-7', 2000), static fn (SampledAllocationAttributes $sampled): bool => str_starts_with((string) $sampled->indicationNormalized?->getCode(), '71'));

        foreach ($urology as $sampled) {
            self::assertSame('Allgemeine Urologie', $sampled->department->getName());
            self::assertSame('Urologie', $sampled->speciality->getName());
            self::assertNotSame(AllocationUrgency::EMERGENCY, $sampled->urgency, 'urology is urgency 2 or 3');
            self::assertGreaterThanOrEqual(18, $sampled->age);
        }
        self::assertEqualsWithDelta(2000 * 6.5 / 100.5, \count($urology), 40);
    }

    public function testTheSameSeedGivesTheSameRows(): void
    {
        self::assertSame($this->rows(740), $this->rows(740));
    }

    public function testAnotherSeedGivesOtherRows(): void
    {
        self::assertNotSame($this->rows(740), $this->rows(741));
    }

    public function testEveryCaseLiesInThePeriod(): void
    {
        foreach ($this->rows(740) as [$createdAt]) {
            self::assertGreaterThanOrEqual('2026-01-01', $createdAt);
            self::assertLessThan('2026-04-01', $createdAt);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function patterns(): iterable
    {
        foreach (DefaultDistributionPatterns::names() as $name) {
            yield $name => [$name];
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function gatedCodes(): iterable
    {
        yield 'full care, another heart attack' => ['urban-full', '331'];
        yield 'basic care, another heart attack' => ['urban-basic', '331'];
    }

    /**
     * No impossible combinations, whatever the distributions say (ADR 022).
     */
    private function assertCoherent(SampledAllocationAttributes $sampled): void
    {
        $label = \sprintf('%s, %d, %s, %s', $sampled->indicationNormalized?->getName(), $sampled->age, $sampled->gender->value, $sampled->department->getName());
        self::assertSame(MedicalSpecialities::fieldOfUnit((string) $sampled->department->getName()), $sampled->speciality->getName(), 'the speciality is the field of the department: '.$label);
        if ($sampled->isPregnant) {
            self::assertSame(AllocationGender::FEMALE, $sampled->gender, 'pregnant: '.$label);
            self::assertGreaterThanOrEqual(15, $sampled->age, 'pregnant: '.$label);
            self::assertLessThanOrEqual(49, $sampled->age, 'pregnant: '.$label);
        }
        if (CoherenceRules::PAEDIATRICS === $sampled->speciality->getName()) {
            self::assertLessThan(18, $sampled->age, 'paediatrics: '.$label);
        }
        if ($sampled->isCpr) {
            self::assertSame(AllocationUrgency::EMERGENCY, $sampled->urgency, 'CPR: '.$label);
            self::assertTrue($sampled->requiresResus, 'CPR: '.$label);
        }
        if ($sampled->isShock) {
            self::assertSame(AllocationUrgency::EMERGENCY, $sampled->urgency, 'shock: '.$label);
        }
        if ('Schlaganfall / Blutung < 24 h oder unklar' === $sampled->indicationNormalized?->getName()) {
            self::assertContains($sampled->speciality->getName(), ['Neurologie', 'Chirurgie'], 'stroke: '.$label);
        }
    }

    private function urologyWithoutEyeAndEnt(): DistributionPattern
    {
        return new DefaultDistributionPatterns()->get('urban-basic')
            ->withoutDepartments(['Allgemeine Augenheilkunde', 'Rhinologie'])
            ->withoutIndications(['72', '73']);
    }

    /**
     * The first 50 cases of `urban-full` for a seed in the first quarter of 2026.
     *
     * @return list<array{string, string, int, string, int, ?int, ?int, bool}>
     */
    private function rows(int $seed): array
    {
        $random = new RandomStreams()->stream($seed, 'patterns', '2026-01', RandomStreams::ALLOCATIONS);
        $pattern = new DefaultDistributionPatterns()->get('urban-full');
        $rows = [];
        for ($i = 0; $i < 50; ++$i) {
            $sampled = $this->sampler()->sample($pattern, new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-03-31 23:59:59'), $random);
            $rows[] = [
                $sampled->createdAt->format(\DateTimeInterface::ATOM),
                $sampled->arrivalAt->format(\DateTimeInterface::ATOM),
                $sampled->age,
                $sampled->gender->value,
                $sampled->urgency->value,
                $sampled->department->getId(),
                $sampled->indicationRaw->getId(),
                $sampled->isCpr,
            ];
        }

        return $rows;
    }

    /**
     * Cases of one stream of seed 740, created between 2026-01-01 and the given last day.
     *
     * @return list<SampledAllocationAttributes>
     */
    private function sample(DistributionPattern $pattern, string $stream, int $count, string $lastDay = '2026-01-31'): array
    {
        $random = new RandomStreams()->stream(740, $stream, '2026-01', RandomStreams::ALLOCATIONS);
        $start = new \DateTimeImmutable('2026-01-01');
        $end = new \DateTimeImmutable($lastDay);

        $cases = [];
        for ($i = 0; $i < $count; ++$i) {
            $cases[] = $this->sampler()->sample($pattern, $start, $end, $random);
        }

        return $cases;
    }

    /**
     * @param list<SampledAllocationAttributes> $cases
     *
     * @return list<string>
     */
    private function codes(array $cases): array
    {
        return array_map(static fn (SampledAllocationAttributes $sampled): string => (string) $sampled->indicationNormalized?->getCode(), $cases);
    }

    private function sampler(): PatternSampler
    {
        /** @var PatternSampler $sampler */
        $sampler = self::getContainer()->get(PatternSampler::class);

        return $sampler;
    }
}
