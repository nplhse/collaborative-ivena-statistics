<?php

declare(strict_types=1);

namespace App\Tests\DataFixtures\Integration\Generator\Application\Scenario;

use App\DataFixtures\Generator\Application\Scenario\ScenarioCatalog;
use App\DataFixtures\Generator\Application\Scenario\ScenarioGenerator;
use App\DataFixtures\Generator\Application\Scenario\ScenarioHospitalPlan;
use App\Tests\DataFixtures\Support\GeneratedDataQueries;
use App\Tests\Support\DataFixtures\LoadsFixtureGroups;
use DAMA\DoctrineTestBundle\PHPUnit\ShareSetUpBeforeClassChanges;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * The plan of a scenario follows its seed and intensity (ADR 022). Planning reads the hospital's profile, not its
 * data, so the participating hospitals are enough.
 */
#[ResetDatabase]
#[ShareSetUpBeforeClassChanges]
final class ScenarioPlanTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use GeneratedDataQueries;
    use LoadsFixtureGroups;

    private const string NOW = '2026-10-01 10:00:00';

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        self::mockTime(new \DateTimeImmutable(self::NOW));
        self::loadFixtureGroupsForTheClass(['participation']);
    }

    #[\Override]
    protected function setUp(): void
    {
        self::mockTime(new \DateTimeImmutable(self::NOW));
        self::bootKernel();
    }

    public function testTheSameSeedGivesTheSamePlan(): void
    {
        self::assertEquals($this->plan('icy-road'), $this->plan('icy-road'));
    }

    public function testTheIntensityScalesTheMciPatientsExactly(): void
    {
        $patients = static fn (array $plans): int => array_sum(array_map(static fn (ScenarioHospitalPlan $plan): int => $plan->mciPatients, $plans));

        self::assertSame(2 * $patients($this->plan('mci', 1.0)), $patients($this->plan('mci', 2.0)));
    }

    public function testTheIntensityScalesTheExtraCasesRoughly(): void
    {
        $extra = fn (float $intensity): int => $this->plan('flu-wave', $intensity)[0]->allocationCount();

        self::assertGreaterThan($extra(1.0), $extra(2.0));
        // Below one extra case per day, 0.5 and 1.0 draw from the same whole-number range and may give the same count.
        self::assertLessThanOrEqual($extra(1.0), $extra(0.5));
        self::assertLessThan($extra(2.0), $extra(0.5));
    }

    public function testAnIntensityOutsideHalfToTwoIsRefused(): void
    {
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessageIsOrContains('intensity');

        $this->plan('mci', 3.0);
    }

    /**
     * @return list<ScenarioHospitalPlan>
     */
    private function plan(string $scenario, float $intensity = 1.0): array
    {
        /** @var ScenarioGenerator $generator */
        $generator = self::getContainer()->get(ScenarioGenerator::class);
        [$hospital] = $this->hospitalsWithoutData(1);

        return $generator->plan(ScenarioCatalog::get($scenario), $this->volume(), [$this->hospital($hospital)], new \DateTimeImmutable('2026-04-02'), new \DateTimeImmutable('2026-09-30'), 'test', $intensity);
    }
}
