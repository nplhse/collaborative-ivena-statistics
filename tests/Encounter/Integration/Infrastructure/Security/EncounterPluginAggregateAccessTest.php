<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Integration\Infrastructure\Security;

use App\Encounter\Domain\Enum\EncounterGrantAction;
use App\Statistics\Application\Contract\PluginAggregateAccessInterface;
use App\Tests\Support\Encounter\EncounterTestFixtures;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * The Statistics port answers with the encounter voter: aggregates of one plugin for every listed hospital (ADR 059).
 */
#[ResetDatabase]
final class EncounterPluginAggregateAccessTest extends KernelTestCase
{
    use EncounterTestFixtures;

    public function testEveryHospitalNeedsAGrantThatAppliesToThePlugin(): void
    {
        self::bootKernel();
        $owner = $this->user();
        $first = $this->hospital($owner);
        $second = $this->hospital($owner);
        $this->encounterGrant($first, $owner, [EncounterGrantAction::ViewCases], 'inpatient_stay');
        $this->encounterGrant($second, $owner, [EncounterGrantAction::ViewCases], 'ed_visit');
        $access = self::getContainer()->get(PluginAggregateAccessInterface::class);

        self::assertTrue($access->canViewAggregates($owner, 'inpatient_stay', [(int) $first->getId()]));
        self::assertFalse($access->canViewAggregates($owner, 'inpatient_stay', [(int) $first->getId(), (int) $second->getId()]));
        self::assertFalse($access->canViewAggregates($owner, 'ed_visit', [(int) $first->getId()]));
        self::assertFalse($access->canViewAggregates($owner, 'inpatient_stay', []));
    }
}
