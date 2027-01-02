<?php

declare(strict_types=1);

namespace App\Tests\Storage\Integration\Infrastructure\Backup;

use App\Storage\Application\Contract\MigrationCatalogInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class DoctrineMigrationCatalogTest extends KernelTestCase
{
    public function testListsOneMigrationPerFileOfTheMigrationsDirectory(): void
    {
        self::bootKernel();
        $files = glob(\dirname(__DIR__, 5).'/migrations/Version*.php') ?: [];

        $available = self::getContainer()->get(MigrationCatalogInterface::class)->available();

        // Plugins add migrations in namespaces of their own (ADR 037). Every core file declares the class of its name
        // (#1898), so the catalog lists exactly the file names.
        $core = array_values(array_filter($available, static fn (string $version): bool => str_starts_with($version, 'DoctrineMigrations\\')));
        $expected = array_map(static fn (string $file): string => 'DoctrineMigrations\\'.basename($file, '.php'), $files);
        sort($core);
        sort($expected);
        self::assertSame($expected, $core);
    }

    public function testListsTheCoreNamespaceFirstAndThePluginNamespaces(): void
    {
        self::bootKernel();

        $namespaces = self::getContainer()->get(MigrationCatalogInterface::class)->namespaces();

        self::assertSame('DoctrineMigrations', $namespaces[0]);
        self::assertContains('App\\Tests\\Fixtures\\Plugin\\InpatientStay\\Migrations', $namespaces);
    }
}
