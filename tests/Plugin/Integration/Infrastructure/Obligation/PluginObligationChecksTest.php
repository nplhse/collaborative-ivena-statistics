<?php

declare(strict_types=1);

namespace App\Tests\Plugin\Integration\Infrastructure\Obligation;

use App\Encounter\Infrastructure\Plugin\EncounterHospitalDataRemoverCheck;
use App\Plugin\Infrastructure\Obligation\PluginDataTableCheck;
use App\Plugin\Infrastructure\Obligation\RouteNameCheck;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Infrastructure\PersonalData\PersonalDataReferenceCheck;

/**
 * The core, the ED visit plugin and the test bundle keep every plugin obligation (#2893). Replaces the core tests that
 * compared removers with encounter plugins and foreign keys with the personal data catalog: the checks now run in
 * every installation through `app:plugin:status --strict`.
 */
final class PluginObligationChecksTest extends DatabaseKernelTestCase
{
    public function testTheApplicationKeepsEveryPluginObligation(): void
    {
        $container = self::getContainer();

        self::assertSame([], $container->get(EncounterHospitalDataRemoverCheck::class)->problems());
        self::assertSame([], $container->get(PersonalDataReferenceCheck::class)->problems(), 'Add the reference to PersonalDataCatalog::REFERENCES and the personal data inventory, or to the dataTables() of the plugin bundle.');
        self::assertSame([], $container->get(RouteNameCheck::class)->problems());
        self::assertSame([], $container->get(PluginDataTableCheck::class)->problems());
    }
}
