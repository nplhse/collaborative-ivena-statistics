<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Unit\Application\Import;

use App\Encounter\Application\Import\EncounterSchemaHandlerRegistry;
use App\Tests\Support\Encounter\Probe\ProbeSchemaHandler;
use PHPUnit\Framework\TestCase;

/**
 * Import handlers by encounter schema, with the probe test schema.
 */
final class EncounterSchemaHandlerRegistryTest extends TestCase
{
    public function testKnowsARegisteredSchema(): void
    {
        $registry = new EncounterSchemaHandlerRegistry([new ProbeSchemaHandler()]);

        $has = $registry->has('probe');

        self::assertTrue($has);
    }

    public function testFindsTheHandlerOfARegisteredSchema(): void
    {
        $probe = new ProbeSchemaHandler();
        $registry = new EncounterSchemaHandlerRegistry([$probe]);

        $handler = $registry->find('probe');

        self::assertSame($probe, $handler);
    }

    public function testDoesNotKnowAnUnregisteredSchema(): void
    {
        $registry = new EncounterSchemaHandlerRegistry([new ProbeSchemaHandler()]);

        $has = $registry->has('inpatient_stay');

        self::assertFalse($has);
    }

    public function testFindsNoHandlerForAnUnregisteredSchema(): void
    {
        $registry = new EncounterSchemaHandlerRegistry([new ProbeSchemaHandler()]);

        $handler = $registry->find('inpatient_stay');

        self::assertNull($handler);
    }

    public function testListsAllHandlers(): void
    {
        $probe = new ProbeSchemaHandler();
        $registry = new EncounterSchemaHandlerRegistry([$probe]);

        $handlers = $registry->all();

        self::assertSame([$probe], $handlers);
    }

    public function testTwoHandlersForOneSchemaAreRefused(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageIsOrContains('Encounter schema "probe" has two handlers');

        new EncounterSchemaHandlerRegistry([new ProbeSchemaHandler(), new ProbeSchemaHandler()]);
    }
}
