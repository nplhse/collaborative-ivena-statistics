<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Integration\Infrastructure\Query;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Encounter\Infrastructure\Query\EncounterCaseHospitalsQuery;
use App\Tests\Support\Encounter\EncounterDataFixtures;
use App\User\Domain\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

use function Zenstruck\Foundry\Persistence\flush_after;

/**
 * The hospital choice of the encounter pages: Beta and Alpha (created in this order) have one visit each,
 * Gamma has none.
 */
#[ResetDatabase]
final class EncounterCaseHospitalsQueryTest extends KernelTestCase
{
    use EncounterDataFixtures;
    use Factories;

    private Hospital $alpha;

    private Hospital $beta;

    private Hospital $gamma;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        [$this->beta, $this->alpha, $this->gamma] = flush_after(fn (): array => [
            $this->hospitalNamed('Beta'),
            $this->hospitalNamed('Alpha'),
            $this->hospitalNamed('Gamma'),
        ]);
        $this->insertTestVisitsOn($this->beta, $this->encounterImport($this->beta, 'beta visits'), ['2026-10-12']);
        $this->insertTestVisitsOn($this->alpha, $this->encounterImport($this->alpha, 'alpha visits'), ['2026-10-12']);
    }

    public function testWithoutIdsEveryHospitalWithEncountersIsListedByName(): void
    {
        $hospitals = $this->query()->hospitals(null);

        self::assertSame([$this->row($this->alpha), $this->row($this->beta)], $hospitals);
    }

    public function testGivenIdsAreListedByNameWithOrWithoutEncounters(): void
    {
        $hospitals = $this->query()->hospitals([(int) $this->gamma->getId(), (int) $this->beta->getId()]);

        self::assertSame([$this->row($this->beta), $this->row($this->gamma)], $hospitals);
    }

    public function testAnEmptyListOfIdsGivesNoHospital(): void
    {
        $hospitals = $this->query()->hospitals([]);

        self::assertSame([], $hospitals);
    }

    public function testAnUnknownIdIsLeftOut(): void
    {
        $hospitals = $this->query()->hospitals([2_000_000_000]);

        self::assertSame([], $hospitals);
    }

    /**
     * @return array{id: int, name: string}
     */
    private function row(Hospital $hospital): array
    {
        return ['id' => (int) $hospital->getId(), 'name' => (string) $hospital->getName()];
    }

    private function hospitalNamed(string $name): Hospital
    {
        $state = StateFactory::createOne();

        return HospitalFactory::createOne([
            'name' => $name,
            'owner' => UserFactory::createOne(),
            'createdBy' => UserFactory::createOne(),
            'state' => $state,
            'dispatchArea' => DispatchAreaFactory::createOne(['state' => $state]),
        ]);
    }

    private function query(): EncounterCaseHospitalsQuery
    {
        $query = self::getContainer()->get(EncounterCaseHospitalsQuery::class);
        self::assertInstanceOf(EncounterCaseHospitalsQuery::class, $query);

        return $query;
    }
}
