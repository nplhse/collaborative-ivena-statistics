<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\Application\ReferenceCatalog;

use App\Allocation\Application\ReferenceCatalog\ReferenceCatalogAliasConflictException;
use App\Allocation\Application\ReferenceCatalog\ReferenceCatalogRenameConflictException;
use App\Allocation\Application\ReferenceCatalog\ReferenceNameAliasSpec;
use App\Allocation\Application\ReferenceCatalog\ReferenceNameCatalogGuard;
use App\Allocation\Application\ReferenceCatalog\ReferenceNameEntry;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\TestCase;

final class ReferenceNameCatalogGuardTest extends TestCase
{
    public function testIsolationAliasCannotPointAtBaseDepartment(): void
    {
        $guard = new ReferenceNameCatalogGuard();

        $this->expectException(ReferenceCatalogAliasConflictException::class);
        $guard->assertNoConflicts([
            new ReferenceNameEntry('Plastische Chirurgie', [], [
                new ReferenceNameAliasSpec('Plastische Chirurgie - Isolierung', 'historical', 'local-catalog'),
            ]),
        ]);
    }

    public function testVentilationAliasCannotChangeSide(): void
    {
        $guard = new ReferenceNameCatalogGuard();

        $this->expectException(ReferenceCatalogAliasConflictException::class);
        $guard->assertNoConflicts([
            new ReferenceNameEntry('Innere IMC ohne Beatmung', [], [
                new ReferenceNameAliasSpec('Innere IMC mit Beatmung', 'historical', 'local-catalog'),
            ]),
        ]);
    }

    public function testRoundTripKeepsAliasMetadata(): void
    {
        $entry = ReferenceNameEntry::fromYaml([
            'name' => 'Allgemeine Innere Medizin',
            'previous_names' => ['Allgem. Innere Medizin', ''],
            'aliases' => [[
                'name' => '   ',
                'classification' => 'historical',
                'source' => 'local-catalog',
            ], [
                'name' => 'Allgem. Innere Medizin',
                'classification' => 'faulty_catalog',
                'source' => 'local-catalog',
                'note' => 'catalog typo',
                'valid_from' => ['not-a-date'],
                'valid_to' => '',
            ], 'skip-me'],
        ]);

        self::assertInstanceOf(ReferenceNameEntry::class, $entry);
        self::assertSame('Allgemeine Innere Medizin', $entry->name);
        self::assertSame(['Allgem. Innere Medizin'], $entry->previousNames);
        self::assertCount(1, $entry->aliases);
        self::assertSame('faulty_catalog', $entry->aliases[0]->classification);
        self::assertSame('catalog typo', $entry->aliases[0]->note);
        self::assertNull($entry->aliases[0]->validFrom);
        self::assertNull($entry->aliases[0]->validTo);
        self::assertSame([
            'name' => 'Allgemeine Innere Medizin',
            'previous_names' => ['Allgem. Innere Medizin'],
            'aliases' => [[
                'name' => 'Allgem. Innere Medizin',
                'classification' => 'faulty_catalog',
                'source' => 'local-catalog',
                'note' => 'catalog typo',
            ]],
        ], $entry->toYaml());
    }

    public function testBlankAndUnknownYamlItemsAreDropped(): void
    {
        self::assertNull(ReferenceNameEntry::fromYaml('   '));
        self::assertNull(ReferenceNameEntry::fromYaml(['name' => '']));
        self::assertNull(ReferenceNameEntry::fromYaml(1.5));
        self::assertSame('12', ReferenceNameEntry::fromYaml(12)?->name);
        self::assertSame('Kardiologie', ReferenceNameEntry::fromYaml('Kardiologie')?->toYaml());
    }

    public function testUnknownClassificationAndMissingSourceAreRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ReferenceNameEntry::fromYaml([
            'name' => 'Geburtshilfe',
            'aliases' => [[
                'name' => 'Geburtsabteilung',
                'classification' => 'guess',
                'source' => 'local-catalog',
            ]],
        ]);
    }

    public function testAliasWithoutSourceIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ReferenceNameEntry::fromYaml([
            'name' => 'Geburtshilfe',
            'aliases' => [[
                'name' => 'Geburtsabteilung',
                'classification' => 'historical',
            ]],
        ]);
    }

    public function testDuplicateCanonicalAndSharedAliasAreRejected(): void
    {
        $guard = new ReferenceNameCatalogGuard();

        $this->expectException(ReferenceCatalogAliasConflictException::class);
        $guard->assertNoConflicts([
            new ReferenceNameEntry('Neurologie'),
            new ReferenceNameEntry(' Neurologie '),
        ]);
    }

    public function testAliasCannotRepeatItsCanonicalName(): void
    {
        $guard = new ReferenceNameCatalogGuard();

        $this->expectException(ReferenceCatalogAliasConflictException::class);
        $guard->assertNoConflicts([
            new ReferenceNameEntry('Neurologie', [], [
                new ReferenceNameAliasSpec('Neurologie', 'historical', 'local-catalog'),
            ]),
        ]);
    }

    public function testSameAliasCannotPointAtTwoCanonicalNames(): void
    {
        $guard = new ReferenceNameCatalogGuard();

        $this->expectException(ReferenceCatalogAliasConflictException::class);
        $guard->assertNoConflicts([
            new ReferenceNameEntry('Neurologie', [], [
                new ReferenceNameAliasSpec('Neuro', 'historical', 'local-catalog'),
            ]),
            new ReferenceNameEntry('Allgemeine Neurologie', [], [
                new ReferenceNameAliasSpec('Neuro', 'historical', 'local-catalog'),
            ]),
        ]);
    }

    public function testAliasCannotCollideWithAnotherCanonicalName(): void
    {
        $guard = new ReferenceNameCatalogGuard();

        $this->expectException(ReferenceCatalogAliasConflictException::class);
        $guard->assertNoConflicts([
            new ReferenceNameEntry('Neurologie'),
            new ReferenceNameEntry('Allgemeine Neurologie', [], [
                new ReferenceNameAliasSpec('Neurologie', 'historical', 'local-catalog'),
            ]),
        ]);
    }

    #[DoesNotPerformAssertions]
    public function testPreviousNameThatMatchesTheCanonicalSpellingIsIgnored(): void
    {
        $guard = new ReferenceNameCatalogGuard();

        $guard->assertNoConflicts([
            new ReferenceNameEntry('Neurologie', [' neurologie '], [
                new ReferenceNameAliasSpec('Neuro', 'historical', 'local-catalog'),
            ]),
        ]);
    }

    public function testPreviousNameCannotAlsoStayCanonical(): void
    {
        $guard = new ReferenceNameCatalogGuard();

        $this->expectException(ReferenceCatalogRenameConflictException::class);
        $guard->assertNoConflicts([
            new ReferenceNameEntry('Allgem. Innere Medizin'),
            new ReferenceNameEntry('Allgemeine Innere Medizin', ['Allgem. Innere Medizin']),
        ]);
    }
}
