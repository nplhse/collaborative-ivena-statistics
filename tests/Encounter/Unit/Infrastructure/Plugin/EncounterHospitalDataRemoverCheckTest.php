<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Unit\Infrastructure\Plugin;

use App\Encounter\Infrastructure\Plugin\EncounterHospitalDataRemoverCheck;
use App\Tests\Fixtures\Plugin\HospitalNotes\HospitalNotesHospitalDataRemover;
use App\Tests\Fixtures\Plugin\HospitalNotes\HospitalNotesTestBundle;
use App\Tests\Fixtures\Plugin\InpatientStay\InpatientStayHospitalDataRemover;
use App\Tests\Fixtures\Plugin\InpatientStay\InpatientStayTestBundle;
use App\Tests\Fixtures\Plugin\MinimalPlugin\MinimalPluginTestBundle;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;

final class EncounterHospitalDataRemoverCheckTest extends TestCase
{
    public function testAnEncounterPluginWithARemoverInItsNamespaceIsNoProblem(): void
    {
        self::assertSame([], EncounterHospitalDataRemoverCheck::missing(
            ['FrameworkBundle' => FrameworkBundle::class, 'InpatientStayTestBundle' => InpatientStayTestBundle::class],
            [InpatientStayHospitalDataRemover::class],
            [],
        ));
    }

    public function testAnEncounterPluginWithoutRemoverIsAProblem(): void
    {
        // A remover of another namespace does not count; a bundle that is no encounter plugin needs none.
        self::assertSame(
            ['The encounter plugin InpatientStayTestBundle provides no App\Encounter\Contract\Plugin\EncounterHospitalDataRemoverInterface.'],
            EncounterHospitalDataRemoverCheck::missing(
                ['FrameworkBundle' => FrameworkBundle::class, 'InpatientStayTestBundle' => InpatientStayTestBundle::class],
                ['Acme\Other\AcmeHospitalDataRemover'],
                [],
            ),
        );
    }

    public function testAPluginWithoutEncounterSchemaAndWithDataTablesNeedsAParticipant(): void
    {
        $bundles = ['HospitalNotesTestBundle' => HospitalNotesTestBundle::class, 'MinimalPluginTestBundle' => MinimalPluginTestBundle::class];

        self::assertSame([], EncounterHospitalDataRemoverCheck::missing($bundles, [], [HospitalNotesHospitalDataRemover::class]));
        // The minimal plugin lists no tables and needs no participant.
        self::assertSame(
            ['The plugin HospitalNotesTestBundle lists data tables but provides no App\Shared\Application\HospitalDataRemoval\HospitalDataRemovalParticipantInterface.'],
            EncounterHospitalDataRemoverCheck::missing($bundles, [], ['Acme\Other\AcmeHospitalDataParticipant']),
        );
    }
}
