<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Unit\Application\Dimension;

use App\Encounter\Application\Dimension\EncounterDimensionRegistry;
use App\Tests\Fixtures\Plugin\InpatientStay\InpatientStayDimension;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Schemas by name, with the synthetic `inpatient_stay` test schema. ED visit dimension rules:
 * plugins/ed-visit/tests/Unit/Application/Dimension/EdVisitDimensionTest.php.
 */
final class EncounterDimensionRegistryTest extends TestCase
{
    public function testRegistryListsTheRegisteredSchemas(): void
    {
        $registry = new EncounterDimensionRegistry([new InpatientStayDimension()]);

        $schemas = $registry->schemas();

        self::assertSame(['inpatient_stay'], $schemas);
    }

    #[DataProvider('schemaNames')]
    public function testRegistryKnowsOnlyRegisteredSchemas(string $schema, bool $expected): void
    {
        $registry = new EncounterDimensionRegistry([new InpatientStayDimension()]);

        $has = $registry->has($schema);

        self::assertSame($expected, $has);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function schemaNames(): iterable
    {
        yield 'registered schema' => ['inpatient_stay', true];
        yield 'unregistered schema' => ['ed_visit', false];
    }

    public function testRegistryReturnsTheRegisteredDimension(): void
    {
        $dimension = new InpatientStayDimension();
        $registry = new EncounterDimensionRegistry([$dimension]);

        $found = $registry->get('inpatient_stay');

        self::assertSame($dimension, $found);
    }

    public function testUnknownSchemaIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new EncounterDimensionRegistry([])->get('inpatient_stay');
    }

    public function testSchemaCannotBeRegisteredTwice(): void
    {
        $this->expectException(\LogicException::class);

        new EncounterDimensionRegistry([new InpatientStayDimension(), new InpatientStayDimension()]);
    }
}
