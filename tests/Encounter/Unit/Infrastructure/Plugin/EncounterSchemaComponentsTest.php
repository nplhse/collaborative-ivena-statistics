<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Unit\Infrastructure\Plugin;

use App\Encounter\Application\Dimension\EncounterDimensionRegistry;
use App\Encounter\Infrastructure\Plugin\EncounterSchemaComponents;
use App\Tests\Support\Encounter\Probe\ProbeDimension;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * Encounter schemas on the page "Plugins" (ADR 057).
 */
final class EncounterSchemaComponentsTest extends TestCase
{
    public function testASchemaBelongsToThePluginWhoseFolderHoldsItsClass(): void
    {
        $components = new EncounterSchemaComponents(new EncounterDimensionRegistry([new ProbeDimension()]), $this->createStub(Connection::class));

        self::assertSame(['probe'], $components->componentsIn((string) realpath(\dirname(__DIR__, 4).'/Support/Encounter')));
        self::assertSame([], $components->componentsIn((string) realpath(\dirname(__DIR__, 4).'/Fixtures')));
    }

    public function testSchemasWithImportsButNoRegisteredSchemaAreDataWithoutPlugin(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchAllKeyValue')->willReturn(['ed_visit' => '3', 'probe' => '1']);
        $components = new EncounterSchemaComponents(new EncounterDimensionRegistry([new ProbeDimension()]), $connection);

        $entries = $components->withoutPlugin();

        self::assertSame(['ed_visit'], array_keys($entries));
        self::assertInstanceOf(TranslatableMessage::class, $entries['ed_visit']);
        self::assertSame(['count' => 3], $entries['ed_visit']->getParameters());
    }
}
