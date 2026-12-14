<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Integration\Infrastructure\HospitalDataRemoval;

use App\Encounter\Contract\Plugin\EncounterHospitalDataRemoverInterface;
use App\Encounter\Contract\Plugin\EncounterPluginBundleInterface;
use App\Encounter\Infrastructure\HospitalDataRemoval\EncounterHospitalDataRemovers;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Every installed encounter plugin removes its data of a hospital when the hospital's data is removed (#1539, ADR 052
 * section 9): it provides an EncounterHospitalDataRemoverInterface, even one that removes nothing.
 */
final class HospitalDataRemovalPluginTest extends KernelTestCase
{
    public function testEveryPluginProvidesAHospitalDataRemover(): void
    {
        $kernel = self::bootKernel();
        $removerClasses = array_map(
            static fn (EncounterHospitalDataRemoverInterface $remover): string => $remover::class,
            self::getContainer()->get(EncounterHospitalDataRemovers::class)->all(),
        );

        $plugins = array_filter($kernel->getBundles(), static fn (object $bundle): bool => $bundle instanceof EncounterPluginBundleInterface);
        self::assertNotEmpty($plugins, 'the test kernel has plugins');

        foreach ($plugins as $plugin) {
            $namespace = new \ReflectionClass($plugin)->getNamespaceName().'\\';
            self::assertNotEmpty(
                array_filter($removerClasses, static fn (string $class): bool => str_starts_with($class, $namespace)),
                \sprintf('Plugin %s provides no %s.', $plugin->getName(), EncounterHospitalDataRemoverInterface::class),
            );
        }
    }
}
