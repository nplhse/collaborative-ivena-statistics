<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Integration\Infrastructure\Repository;

use App\Allocation\Domain\Entity\Hospital;
use App\Encounter\Domain\Entity\EncounterAccessGrant;
use App\Encounter\Domain\Enum\EncounterGrantAction;
use App\Encounter\Infrastructure\Repository\EncounterAccessGrantRepository;
use App\Tests\Support\Encounter\EncounterTestFixtures;
use App\User\Domain\Entity\User;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * The grants of a user for a hospital (#2900): the grant for all plugins and the grants for single plugins.
 */
#[ResetDatabase]
final class EncounterAccessGrantRepositoryTest extends KernelTestCase
{
    use EncounterTestFixtures;

    public function testFindsEveryGrantOfTheUserForTheHospitalOnly(): void
    {
        self::bootKernel();
        $hospital = $this->hospital($this->user());
        $otherHospital = $this->hospital($this->user());
        $member = $this->user();
        $this->encounterGrant($hospital, $member, [EncounterGrantAction::ViewCases]);
        $this->encounterGrant($hospital, $member, [EncounterGrantAction::Upload], 'ed_visit');
        $this->encounterGrant($otherHospital, $member, [EncounterGrantAction::Upload]);
        $this->encounterGrant($hospital, $this->user(), [EncounterGrantAction::Upload]);

        $grants = self::getContainer()->get(EncounterAccessGrantRepository::class)->findForUserAndHospital($member, $hospital);

        $pluginKeys = array_map(static fn (EncounterAccessGrant $grant): ?string => $grant->getPluginKey(), $grants);
        sort($pluginKeys);
        self::assertSame([null, 'ed_visit'], $pluginKeys);
    }

    public function testAnUnsavedUserOrHospitalHasNoGrants(): void
    {
        self::bootKernel();
        $repository = self::getContainer()->get(EncounterAccessGrantRepository::class);

        self::assertSame([], $repository->findForUserAndHospital(new User(), $this->hospital($this->user())));
        self::assertSame([], $repository->findForUserAndHospital($this->user(), new Hospital()));
    }
}
