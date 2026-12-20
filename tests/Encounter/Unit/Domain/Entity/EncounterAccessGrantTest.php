<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Unit\Domain\Entity;

use App\Allocation\Domain\Entity\Hospital;
use App\Encounter\Domain\Entity\EncounterAccessGrant;
use App\Encounter\Domain\Enum\EncounterGrantAction;
use App\User\Domain\Entity\User;
use PHPUnit\Framework\TestCase;

/**
 * Actions of a per-hospital encounter grant: review implies viewing cases, upload does not. The plugins it applies
 * to: all, or the one of its plugin key (#2900).
 */
final class EncounterAccessGrantTest extends TestCase
{
    public function testReviewImpliesViewCases(): void
    {
        $grant = new EncounterAccessGrant(new Hospital(), new User(), [EncounterGrantAction::Review]);

        self::assertTrue($grant->allows(EncounterGrantAction::Review));
        self::assertTrue($grant->allows(EncounterGrantAction::ViewCases));
        self::assertFalse($grant->allows(EncounterGrantAction::Upload));
        self::assertSame([EncounterGrantAction::Review, EncounterGrantAction::ViewCases], $grant->getActions());
    }

    public function testUploadDoesNotImplyCaseAccess(): void
    {
        $grant = new EncounterAccessGrant(new Hospital(), new User(), [EncounterGrantAction::Upload]);

        self::assertSame([EncounterGrantAction::Upload], $grant->getActions());
    }

    public function testChangeActionsReplacesAllActions(): void
    {
        $grant = new EncounterAccessGrant(new Hospital(), new User(), [EncounterGrantAction::Upload, EncounterGrantAction::Review]);

        $grant->changeActions([EncounterGrantAction::ViewCases]);

        self::assertSame([EncounterGrantAction::ViewCases], $grant->getActions());
    }

    public function testGrantWithoutActionIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new EncounterAccessGrant(new Hospital(), new User(), []);
    }

    public function testAGrantWithoutPluginKeyAppliesToEveryPlugin(): void
    {
        $grant = new EncounterAccessGrant(new Hospital(), new User(), [EncounterGrantAction::Upload]);

        self::assertTrue($grant->coversAllPlugins());
        self::assertNull($grant->getPluginKey());
        self::assertTrue($grant->appliesTo('ed_visit'));
        self::assertTrue($grant->appliesTo('inpatient_stay'));
    }

    public function testAGrantWithPluginKeyAppliesToThatPluginOnly(): void
    {
        $grant = new EncounterAccessGrant(new Hospital(), new User(), [EncounterGrantAction::Upload], pluginKey: 'ed_visit');

        self::assertFalse($grant->coversAllPlugins());
        self::assertSame('ed_visit', $grant->getPluginKey());
        self::assertTrue($grant->appliesTo('ed_visit'));
        self::assertFalse($grant->appliesTo('inpatient_stay'));
    }
}
