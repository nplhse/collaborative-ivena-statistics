<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Integration\Infrastructure\Query;

use App\Allocation\Domain\Entity\Hospital;
use App\Encounter\Domain\Enum\EncounterGrantAction;
use App\Encounter\Infrastructure\Query\EncounterUploadHospitalsQuery;
use App\Tests\Support\Encounter\EncounterTestFixtures;
use App\User\Domain\Entity\User;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Hospitals a user may upload encounter files for (ADR 028). The uploader holds UPLOAD for Beta, VIEW_CASES and
 * REVIEW for Alpha; Gamma has no grant of the uploader.
 */
#[ResetDatabase]
final class EncounterUploadHospitalsQueryTest extends KernelTestCase
{
    use EncounterTestFixtures;
    use Factories;

    private Hospital $alpha;

    private Hospital $beta;

    private Hospital $gamma;

    private User $uploader;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->beta = $this->hospitalNamed('Beta');
        $this->alpha = $this->hospitalNamed('Alpha');
        $this->gamma = $this->hospitalNamed('Gamma');
        $this->uploader = $this->user();
        $this->encounterGrant($this->beta, $this->uploader, [EncounterGrantAction::Upload]);
        $this->encounterGrant($this->alpha, $this->uploader, [EncounterGrantAction::ViewCases, EncounterGrantAction::Review]);
    }

    public function testAUserGetsTheHospitalsOfItsUploadGrants(): void
    {
        $hospitals = $this->query()->forUser($this->uploader, false);

        self::assertSame([(int) $this->beta->getId()], $this->ids($hospitals));
    }

    public function testAUserWithoutGrantGetsNoHospital(): void
    {
        $hospitals = $this->query()->forUser($this->user(), false);

        self::assertSame([], $hospitals);
    }

    public function testAnAdministratorGetsEveryHospitalByName(): void
    {
        $hospitals = $this->query()->forUser($this->admin(), true);

        self::assertSame([(int) $this->alpha->getId(), (int) $this->beta->getId(), (int) $this->gamma->getId()], $this->ids($hospitals));
    }

    /**
     * @param list<Hospital> $hospitals
     *
     * @return list<int>
     */
    private function ids(array $hospitals): array
    {
        return array_map(static fn (Hospital $hospital): int => (int) $hospital->getId(), $hospitals);
    }

    private function hospitalNamed(string $name): Hospital
    {
        $hospital = $this->hospital($this->user());
        $hospital->setName($name);
        $this->entityManager()->flush();

        return $hospital;
    }

    private function query(): EncounterUploadHospitalsQuery
    {
        $query = self::getContainer()->get(EncounterUploadHospitalsQuery::class);
        self::assertInstanceOf(EncounterUploadHospitalsQuery::class, $query);

        return $query;
    }
}
