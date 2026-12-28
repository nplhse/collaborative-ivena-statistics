<?php

declare(strict_types=1);

namespace App\Tests\Plugin\Unit\Application;

use App\Plugin\Application\InstalledPlugin;
use App\Plugin\Application\MigrationCounts;
use App\Plugin\Application\PluginKey;
use App\Plugin\Application\PluginStatus;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\TranslatableMessage;

final class PluginStatusTest extends TestCase
{
    public function testMigrationCountsCompareTheCodeWithTheMigrationTable(): void
    {
        $counts = MigrationCounts::of(['A\Version1', 'A\Version2', 'A\Version3'], ['A\Version1', 'A\Version2', 'A\Version0']);

        self::assertSame([2, 1, 1], [$counts->executed, $counts->new, $counts->executedUnavailable]);
    }

    public function testAMigratedCompatiblePluginIsNoProblem(): void
    {
        $status = new PluginStatus('1.0.0', [$this->plugin(compatible: true, migrations: new MigrationCounts(3, 0, 0))], [], []);

        self::assertSame([], $status->problems());
    }

    public function testStrictRefusesIncompatibleApiNewMigrationsAndMissingMigrationClasses(): void
    {
        $status = new PluginStatus('2.0.0', [$this->plugin(compatible: false, migrations: new MigrationCounts(1, 2, 1))], [], []);

        self::assertSame([
            'acme/cois-plugin requires the plugin API ^1.0, but the application provides 2.0.0.',
            'acme/cois-plugin has 2 new migration(s).',
            'acme/cois-plugin has 1 executed migration(s) whose class is not available.',
        ], $status->problems());
    }

    public function testAPackageWithoutRegisteredBundleIsAProblem(): void
    {
        // #2906: a plugin package whose bundle is not in config/bundles.php is an unfinished removal (ADR 057).
        $unregistered = new InstalledPlugin('acme/cois-plugin', '1.2.0', '^1.0', true, new MigrationCounts(0, 0, 0), [], null);
        $status = new PluginStatus('1.0.0', [$unregistered], [], []);

        self::assertFalse($unregistered->isRegistered());
        self::assertSame(['acme/cois-plugin is installed, but its bundle is not registered in config/bundles.php.'], $status->problems());
    }

    public function testAPluginWithoutAnApiRangeIsAProblem(): void
    {
        $undeclared = new InstalledPlugin('acme/cois-plugin', '1.2.0', null, false, new MigrationCounts(0, 0, 0), [], new PluginKey('acme', 'acme/cois-plugin', 'acme/cois-plugin'));
        $status = new PluginStatus('1.0.0', [$undeclared], [], []);

        self::assertSame(['acme/cois-plugin does not declare which plugin API it supports; its composer.json must require nplhse/cois-plugin-api.'], $status->problems());
    }

    public function testDataWithoutPluginIsCountedButIsNoProblem(): void
    {
        $status = new PluginStatus('1.0.0', [], [
            ['label' => new TranslatableMessage('schemas'), 'entries' => ['ed_visit' => new TranslatableMessage('3 imports'), 'other' => new TranslatableMessage('1 import')]],
            ['label' => new TranslatableMessage('migrations'), 'entries' => ['Acme\Migrations' => new TranslatableMessage('2 migrations')]],
        ], []);

        self::assertSame(3, $status->withoutPluginCount());
        self::assertSame([], $status->problems());
    }

    public function testAKeyRecordedForAnotherPackageIsAProblem(): void
    {
        $status = new PluginStatus('1.0.0', [], [], [
            new PluginKey('acme', 'acme/cois-plugin', 'acme/cois-plugin'),
            new PluginKey('old', 'evil/cois-plugin', 'old/cois-plugin'),
        ]);

        self::assertSame(['The plugin key "old" of evil/cois-plugin belongs to old/cois-plugin.'], $status->problems());
    }

    public function testADatabaseProblemOfAPluginIsAProblem(): void
    {
        $status = new PluginStatus('1.0.0', [], [], [], ['The table "stay" does not exist.']);

        self::assertSame(['The table "stay" does not exist.'], $status->problems());
    }

    private function plugin(bool $compatible, MigrationCounts $migrations): InstalledPlugin
    {
        return new InstalledPlugin('acme/cois-plugin', '1.2.0', '^1.0', $compatible, $migrations, [], new PluginKey('acme', 'acme/cois-plugin', 'acme/cois-plugin'));
    }
}
