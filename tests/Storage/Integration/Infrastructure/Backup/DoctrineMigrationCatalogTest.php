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

        // Plugins add migrations in namespaces of their own (ADR 037). File and class names can differ, so only the
        // newest file is checked by name.
        $core = array_filter($available, static fn (string $version): bool => str_starts_with($version, 'DoctrineMigrations\\'));
        self::assertCount(\count($files), $core);
        self::assertContains('DoctrineMigrations\\'.basename((string) end($files), '.php'), $core);
    }
}
