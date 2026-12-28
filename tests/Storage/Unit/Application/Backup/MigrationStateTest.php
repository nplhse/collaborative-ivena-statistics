<?php

declare(strict_types=1);

namespace App\Tests\Storage\Unit\Application\Backup;

use App\Storage\Application\Backup\MigrationState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MigrationStateTest extends TestCase
{
    private const array NAMESPACES = ['DoctrineMigrations', 'Cois\\Plugin\\Kept\\Migrations'];

    /**
     * @return iterable<string, array{list<string>, list<string>, list<string>, list<string>, bool, bool}>
     */
    public static function migrationStates(): iterable
    {
        yield 'same migrations' => [['DoctrineMigrations\\V1', 'DoctrineMigrations\\V2'], ['DoctrineMigrations\\V1', 'DoctrineMigrations\\V2'], [], [], false, false];
        yield 'older backup' => [['DoctrineMigrations\\V1'], ['DoctrineMigrations\\V1', 'DoctrineMigrations\\V2', 'DoctrineMigrations\\V3'], ['DoctrineMigrations\\V2', 'DoctrineMigrations\\V3'], [], true, false];
        // A backup of another branch can be both: it misses V2 and holds V9 the code does not know.
        yield 'older and newer backup' => [['DoctrineMigrations\\V1', 'DoctrineMigrations\\V9'], ['DoctrineMigrations\\V1', 'DoctrineMigrations\\V2'], ['DoctrineMigrations\\V2'], ['DoctrineMigrations\\V9'], true, true];
        // An installed plugin with a newer migration in the backup: the plugin code is older than the backup.
        yield 'newer migration of an installed plugin' => [['DoctrineMigrations\\V1', 'Cois\\Plugin\\Kept\\Migrations\\V2'], ['DoctrineMigrations\\V1'], [], ['Cois\\Plugin\\Kept\\Migrations\\V2'], false, true];
    }

    /**
     * @param list<string> $executed
     * @param list<string> $available
     * @param list<string> $pending
     * @param list<string> $unknown
     */
    #[DataProvider('migrationStates')]
    public function testTellsAnOlderFromANewerBackup(array $executed, array $available, array $pending, array $unknown, bool $older, bool $newer): void
    {
        $state = MigrationState::compare($executed, $available, self::NAMESPACES);

        self::assertSame($pending, $state->pending);
        self::assertSame($unknown, $state->unknown);
        self::assertSame([], $state->removedPlugin);
        self::assertSame($older, $state->isOlder());
        self::assertSame($newer, $state->isNewer());
    }

    public function testMigrationsOfARemovedPluginDoNotMakeTheBackupNewer(): void
    {
        $state = MigrationState::compare(
            ['DoctrineMigrations\\V1', 'Cois\\Plugin\\Gone\\Migrations\\V1', 'Cois\\Plugin\\Gone\\Migrations\\V2'],
            ['DoctrineMigrations\\V1'],
            self::NAMESPACES,
        );

        self::assertFalse($state->isNewer());
        self::assertSame(['Cois\\Plugin\\Gone\\Migrations\\V1', 'Cois\\Plugin\\Gone\\Migrations\\V2'], $state->removedPlugin);
        self::assertSame(['Cois\\Plugin\\Gone\\Migrations'], $state->removedPluginNamespaces());
    }
}
