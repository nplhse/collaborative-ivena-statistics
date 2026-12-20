<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Integration\Application\Plugin;

use App\Encounter\Application\Plugin\EncounterPluginResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The plugin of an encounter schema (ADR 059, #2900), with the plugins registered in the test kernel.
 */
final class EncounterPluginResolverTest extends KernelTestCase
{
    /**
     * @return iterable<string, array{string, string|null}>
     */
    public static function schemas(): iterable
    {
        yield 'ED visit plugin' => ['ed_visit', 'ed_visit'];
        yield 'test bundle, first schema' => ['inpatient_stay', 'inpatient_stay'];
        yield 'test bundle, second schema' => ['test_visit', 'inpatient_stay'];
        yield 'schema outside every plugin bundle' => ['probe', null];
        yield 'schema that is not registered' => ['unknown', null];
    }

    #[DataProvider('schemas')]
    public function testASchemaBelongsToThePluginWhoseBundleHoldsIt(string $schema, ?string $pluginKey): void
    {
        self::bootKernel();

        self::assertSame($pluginKey, self::getContainer()->get(EncounterPluginResolver::class)->ofSchema($schema));
    }

    public function testAnObjectOutsideEveryPluginBundleHasNoPlugin(): void
    {
        self::bootKernel();

        self::assertNull(self::getContainer()->get(EncounterPluginResolver::class)->ofObject(new \ArrayObject()));
    }
}
