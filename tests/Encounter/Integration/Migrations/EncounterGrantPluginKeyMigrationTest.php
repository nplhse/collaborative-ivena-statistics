<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Integration\Migrations;

use App\Encounter\Domain\Enum\EncounterGrantAction;
use App\Tests\Support\Encounter\EncounterTestFixtures;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\DependencyFactory;
use Doctrine\Migrations\Exception\AbortMigration;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * #2900: existing encounter grants apply to all plugins after the migration, with their actions unchanged
 * (a deliberate decision of ADR 059). Reverting refuses while grants for a single plugin exist.
 */
#[ResetDatabase]
final class EncounterGrantPluginKeyMigrationTest extends KernelTestCase
{
    use EncounterTestFixtures;

    private const string MIGRATION = 'DoctrineMigrations\\Version20261220212621';

    public function testExistingGrantsApplyToAllPluginsWithUnchangedActions(): void
    {
        self::bootKernel();
        $connection = self::getContainer()->get(Connection::class);
        $hospital = $this->hospital($this->user());
        $uploader = $this->user();
        $reviewer = $this->user();
        $this->encounterGrant($hospital, $uploader, [EncounterGrantAction::Upload]);
        $this->encounterGrant($hospital, $reviewer, [EncounterGrantAction::Review]);
        $before = $this->grants($connection);

        $this->migrate($connection, up: false);
        $this->migrate($connection, up: true);

        self::assertSame($before, $this->grants($connection));
        self::assertSame([null, null], array_column($this->grants($connection), 'plugin_key'));
    }

    public function testRevertingRefusesWhileAGrantForASinglePluginExists(): void
    {
        self::bootKernel();
        $connection = self::getContainer()->get(Connection::class);
        $hospital = $this->hospital($this->user());
        $this->encounterGrant($hospital, $this->user(), [EncounterGrantAction::Upload], 'ed_visit');

        $this->expectException(AbortMigration::class);

        $this->migrate($connection, up: false);
    }

    private function migrate(Connection $connection, bool $up): void
    {
        $factory = self::getContainer()->get('doctrine.migrations.dependency_factory');
        self::assertInstanceOf(DependencyFactory::class, $factory);
        // Loads the migration files; a fresh instance per direction, because planned SQL accumulates on it.
        self::assertTrue($factory->getMigrationRepository()->hasMigration(self::MIGRATION));
        $migration = $factory->getMigrationFactory()->createVersion(self::MIGRATION);

        if ($up) {
            $migration->up(new Schema());
        } else {
            $migration->down(new Schema());
        }

        foreach ($migration->getSql() as $query) {
            $connection->executeStatement($query->getStatement());
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function grants(Connection $connection): array
    {
        return $connection->fetchAllAssociative('SELECT user_id, hospital_id, plugin_key, can_upload, can_review, can_view_cases FROM encounter_access_grant ORDER BY id');
    }
}
