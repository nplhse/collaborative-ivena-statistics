<?php

declare(strict_types=1);

namespace App\Tests\Shared\Integration\Infrastructure\Doctrine;

use Doctrine\Migrations\DependencyFactory;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Without `--namespace`, `doctrine:migrations:diff` and `doctrine:migrations:generate` write into the first
 * migrations path. Plugin bundles prepend their paths, so they list the core path first; otherwise a core migration
 * lands in a plugin (#1725). The test kernel loads the test plugins InpatientStay and HospitalNotes.
 */
final class CoreMigrationsPathComesFirstTest extends KernelTestCase
{
    public function testCoreMigrationsAreTheDefaultNamespace(): void
    {
        self::bootKernel();
        $dependencyFactory = self::getContainer()->get('doctrine.migrations.dependency_factory');
        self::assertInstanceOf(DependencyFactory::class, $dependencyFactory);

        $directories = $dependencyFactory->getConfiguration()->getMigrationDirectories();

        self::assertSame('DoctrineMigrations', array_key_first($directories));
        self::assertSame(self::$kernel?->getProjectDir().'/migrations', $directories['DoctrineMigrations']);
        self::assertArrayHasKey('App\Tests\Fixtures\Plugin\InpatientStay\Migrations', $directories);
    }
}
