<?php

declare(strict_types=1);

namespace App\Tests\DataFixtures\Unit\Generator\Application\Scenario;

use App\Allocation\Domain\Entity\DispatchArea;
use App\Allocation\Domain\Entity\Hospital;
use App\DataFixtures\FixtureVolume;
use App\DataFixtures\Generator\Application\Scenario\PresetScenario;
use App\DataFixtures\Generator\Application\Scenario\PresetScenarioPlanner;
use App\DataFixtures\Generator\Infrastructure\Random\RandomStreams;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

/**
 * The placement of a preset's scenarios follows the seed (#865): six hospitals in three dispatch areas, one year
 * from March 2025 to February 2026.
 */
final class PresetScenarioPlannerTest extends TestCase
{
    public function testTheSameSeedGivesTheSamePlacementWhateverTheOrderOfTheHospitals(): void
    {
        $hospitals = $this->hospitals();

        self::assertEquals($this->plan($this->volume(740), $hospitals), $this->plan($this->volume(740), array_reverse($hospitals)));
    }

    public function testAnotherSeedGivesAnotherPlacement(): void
    {
        self::assertNotEquals($this->plan($this->volume(740), $this->hospitals()), $this->plan($this->volume(741), $this->hospitals()));
    }

    public function testAFluWaveTakesEveryHospital(): void
    {
        self::assertSame([1, 2, 3, 4, 5, 6], $this->sorted($this->hospitalsOf('flu-wave')));
    }

    public function testAMassCasualtyIncidentTakesTwoToFourHospitals(): void
    {
        $count = \count($this->hospitalsOf('mci'));

        self::assertGreaterThanOrEqual(2, $count);
        self::assertLessThanOrEqual(4, $count);
    }

    /**
     * @return list<int>
     */
    private function hospitalsOf(string $scenario): array
    {
        $placed = array_values(array_filter($this->plan($this->volume(740), $this->hospitals()), static fn (PresetScenario $preset): bool => $scenario === $preset->definition->name));
        self::assertCount(1, $placed);

        return $placed[0]->hospitalIds;
    }

    /**
     * @param list<Hospital> $hospitals
     *
     * @return list<PresetScenario>
     */
    private function plan(FixtureVolume $volume, array $hospitals): array
    {
        return new PresetScenarioPlanner(new RandomStreams())->plan($volume, $hospitals, new \DateTimeImmutable('2025-03-01'), new \DateTimeImmutable('2026-02-28'));
    }

    private function volume(int $seed): FixtureVolume
    {
        return new FixtureVolume('test', [], 12, [], 1.0, 0.0, $seed, false, scenarios: ['mci' => 1.0, 'flu-wave' => 1.0, 'heat' => 1.0]);
    }

    /**
     * Two hospitals in each of the dispatch areas A, B and C, with ids 1 to 6.
     *
     * @return list<Hospital>
     */
    private function hospitals(): array
    {
        $areas = [];
        foreach (['A', 'B', 'C'] as $name) {
            $areas[$name] = new DispatchArea()->setName($name);
        }
        $hospitals = [];
        foreach ([['A', 50.0, 8.0], ['A', 50.1, 8.1], ['B', 50.5, 8.5], ['B', 50.6, 8.6], ['C', 51.0, 9.0], ['C', 51.1, 9.1]] as $i => [$area, $latitude, $longitude]) {
            $hospital = new Hospital()
                ->setName('Hospital '.($i + 1))
                ->setDispatchArea($areas[$area])
                ->setLatitude($latitude)
                ->setLongitude($longitude)
                ->setPublicId(Uuid::v5(Uuid::fromString(Uuid::NAMESPACE_OID), 'preset-scenario-'.$i));
            new \ReflectionProperty(Hospital::class, 'id')->setValue($hospital, $i + 1);
            $hospitals[] = $hospital;
        }

        return $hospitals;
    }

    /**
     * @param list<int> $ids
     *
     * @return list<int>
     */
    private function sorted(array $ids): array
    {
        sort($ids);

        return $ids;
    }
}
