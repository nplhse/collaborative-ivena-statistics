<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Unit\Application\Display;

use App\Encounter\Application\Display\EncounterListColumnRegistry;
use App\Tests\Encounter\Doubles\RecordingListColumnProvider;
use PHPUnit\Framework\TestCase;

/**
 * Encounter list columns of all schemas: each provider answers only for its own requested columns. Column key
 * format: tests/Encounter/Unit/Contract/Display/EncounterListColumnTest.php.
 */
final class EncounterListColumnRegistryTest extends TestCase
{
    public function testAProviderIsAskedOnceForItsOwnRequestedColumns(): void
    {
        $triage = $this->provider(['triage_category', 'triage_diagram']);
        $registry = new EncounterListColumnRegistry([$triage, $this->provider(['stay_ward'])]);

        $registry->cells([7, 8], ['triage_diagram', 'unknown', 'triage_category', 'triage_category']);

        self::assertSame(['triage_diagram', 'triage_category'], $triage->asked);
    }

    public function testAProviderWithoutARequestedColumnIsNotAsked(): void
    {
        $stay = $this->provider(['stay_ward']);
        $registry = new EncounterListColumnRegistry([$this->provider(['triage_category', 'triage_diagram']), $stay]);

        $registry->cells([7, 8], ['triage_diagram', 'unknown', 'triage_category', 'triage_category']);

        self::assertNull($stay->asked, 'A provider without a requested column is not asked.');
    }

    public function testCellsAreKeyedByTheKnownRequestedColumnsInRequestOrder(): void
    {
        $registry = new EncounterListColumnRegistry([$this->provider(['triage_category', 'triage_diagram']), $this->provider(['stay_ward'])]);

        $cells = $registry->cells([7, 8], ['triage_diagram', 'unknown', 'triage_category', 'triage_category']);

        self::assertSame(['triage_diagram', 'triage_category'], array_keys($cells));
    }

    public function testCellsOfAColumnAreKeyedByEncounter(): void
    {
        $registry = new EncounterListColumnRegistry([$this->provider(['triage_category', 'triage_diagram'])]);

        $cells = $registry->cells([7, 8], ['triage_category']);

        self::assertSame([7, 8], array_keys($cells['triage_category']));
    }

    public function testColumnsOfAllProvidersAreListedInProviderOrder(): void
    {
        $registry = new EncounterListColumnRegistry([$this->provider(['triage_category', 'triage_diagram']), $this->provider(['stay_ward'])]);

        $columns = $registry->columns();

        self::assertSame(['triage_category', 'triage_diagram', 'stay_ward'], array_keys($columns));
    }

    public function testNoEncountersGiveNoCells(): void
    {
        $registry = new EncounterListColumnRegistry([$this->provider(['triage_category'])]);

        $cells = $registry->cells([], ['triage_category']);

        self::assertSame([], $cells);
    }

    public function testNoEncountersAskNoProvider(): void
    {
        $provider = $this->provider(['triage_category']);
        $registry = new EncounterListColumnRegistry([$provider]);

        $registry->cells([], ['triage_category']);

        self::assertNull($provider->asked);
    }

    public function testColumnKeysMustBeUniqueAcrossSchemas(): void
    {
        $this->expectException(\LogicException::class);

        new EncounterListColumnRegistry([$this->provider(['triage_category']), $this->provider(['triage_category'])]);
    }

    /**
     * @param list<string> $keys
     */
    private function provider(array $keys): RecordingListColumnProvider
    {
        return new RecordingListColumnProvider($keys);
    }
}
