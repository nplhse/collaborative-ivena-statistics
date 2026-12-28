<?php

declare(strict_types=1);

namespace App\Tests\Plugin\Unit\Infrastructure;

use App\Plugin\Application\PluginComponentProviderInterface;
use App\Plugin\Application\PluginKey;
use App\Plugin\Application\PluginStatus;
use App\Plugin\Infrastructure\PluginStatusReader;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * How the page "Plugins" assigns packages, migrations and components (ADR 057), with a fake vendor folder.
 */
final class PluginStatusReaderTest extends TestCase
{
    private string $vendor;

    protected function setUp(): void
    {
        $this->vendor = sys_get_temp_dir().'/plugin-status-'.bin2hex(random_bytes(4));
        new Filesystem()->mkdir([$this->vendor.'/composer', $this->vendor.'/acme/plugin/migrations', $this->vendor.'/acme/plugin/src', $this->vendor.'/acme/library']);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->vendor);
    }

    public function testOnlyPackagesThatRequireThePluginApiArePlugins(): void
    {
        $status = $this->assemble(packages: [
            ['name' => 'acme/plugin', 'version' => '1.2.0', 'install-path' => '../acme/plugin', 'require' => ['nplhse/cois-plugin-api' => '^1.0']],
            ['name' => 'acme/library', 'version' => '3.0.0', 'install-path' => '../acme/library', 'require' => ['php' => '>=8.5']],
        ]);

        self::assertCount(1, $status->plugins);
        $plugin = $status->plugins[0];
        self::assertSame(['acme/plugin', '1.2.0', '^1.0', true], [$plugin->name, $plugin->version, $plugin->apiRange, $plugin->compatible]);
    }

    public function testAPackageWithARegisteredBundleIsAPluginWithoutAnApiRange(): void
    {
        // #3278: the test plugins lie outside every package and belong to the application.
        $status = $this->assemble(
            packages: [
                ['name' => 'acme/plugin', 'version' => '1.2.0', 'install-path' => '../acme/plugin', 'require' => ['php' => '>=8.5']],
                ['name' => 'acme/library', 'version' => '3.0.0', 'install-path' => '../acme/library'],
            ],
            bundles: [['key' => 'acme', 'path' => $this->vendor.'/acme/plugin/src'], ['key' => 'probe', 'path' => '/project/tests/Fixtures/Probe']],
        );

        self::assertCount(1, $status->plugins);
        $plugin = $status->plugins[0];
        self::assertSame(['acme/plugin', null, false], [$plugin->name, $plugin->apiRange, $plugin->compatible]);
    }

    public function testAnIncompatibleRangeIsShownAsSuch(): void
    {
        $status = $this->assemble(packages: [$this->plugin('^2.0')]);

        self::assertFalse($status->plugins[0]->compatible);
    }

    public function testMigrationsBelongToThePluginWhoseFolderHoldsTheirPath(): void
    {
        $status = $this->assemble(
            packages: [$this->plugin()],
            available: ['DoctrineMigrations\Version1', 'Acme\Plugin\Migrations\Version2', 'Acme\Plugin\Migrations\Version3'],
            executed: ['DoctrineMigrations\Version1', 'Acme\Plugin\Migrations\Version2', 'Acme\Plugin\Migrations\Version0'],
        );

        $migrations = $status->plugins[0]->migrations;
        self::assertSame([1, 1, 1], [$migrations->executed, $migrations->new, $migrations->executedUnavailable]);
    }

    public function testExecutedMigrationsOfANamespaceWithoutPathAreDataWithoutPlugin(): void
    {
        $status = $this->assemble(
            packages: [],
            executed: ['DoctrineMigrations\Version1', 'Gone\Migrations\Version1', 'Gone\Migrations\Version2'],
        );

        $migrations = array_last($status->withoutPlugin);
        self::assertNotNull($migrations);
        self::assertSame(['Gone\Migrations'], array_keys($migrations['entries']));
        self::assertSame(['count' => 2], $this->parameters($migrations['entries']['Gone\Migrations']));
    }

    public function testComponentProvidersAreAskedForThePluginFolderAndForDataWithoutPlugin(): void
    {
        $provider = new class implements PluginComponentProviderInterface {
            public ?string $askedFor = null;

            public function label(): TranslatableInterface
            {
                return new TranslatableMessage('schemas');
            }

            public function componentsIn(string $installPath): array
            {
                $this->askedFor = $installPath;

                return ['acme_visit'];
            }

            public function withoutPlugin(): array
            {
                return ['old_visit' => new TranslatableMessage('2 imports')];
            }
        };

        $status = $this->assemble(packages: [$this->plugin()], providers: [$provider]);

        self::assertSame(realpath($this->vendor.'/acme/plugin'), $provider->askedFor);
        self::assertSame(['acme_visit'], $status->plugins[0]->components[$provider::class]['identifiers']);
        self::assertSame(['old_visit'], array_keys($status->withoutPlugin[0]['entries']));
        self::assertSame(1, $status->withoutPluginCount());
    }

    public function testABundleBelongsToThePackageWhoseFolderHoldsIt(): void
    {
        $status = $this->assemble(
            packages: [$this->plugin()],
            bundles: [['key' => 'acme', 'path' => $this->vendor.'/acme/plugin/src']],
            recordedPackages: ['acme' => 'acme/plugin'],
        );

        self::assertEquals([new PluginKey('acme', 'acme/plugin', 'acme/plugin')], $status->keys);
        self::assertEquals(new PluginKey('acme', 'acme/plugin', 'acme/plugin'), $status->plugins[0]->key);
    }

    public function testABundleOutsideEveryPackageBelongsToTheApplication(): void
    {
        $status = $this->assemble(packages: [$this->plugin()], bundles: [['key' => 'probe', 'path' => '/project/tests/Fixtures/Probe']]);

        self::assertEquals([new PluginKey('probe', 'acme/application', null)], $status->keys);
        self::assertNull($status->plugins[0]->key, 'no registered bundle lies in the package');
        self::assertFalse($status->plugins[0]->isRegistered(), 'a package without registered bundle counts as removed (#2906)');
    }

    public function testAKeyRecordedForAnotherPackageIsAProblem(): void
    {
        $status = $this->assemble(
            packages: [$this->plugin()],
            bundles: [['key' => 'acme', 'path' => $this->vendor.'/acme/plugin']],
            recordedPackages: ['acme' => 'old/plugin'],
        );

        self::assertTrue($status->keys[0]->isTakenByAnotherPackage());
        self::assertSame(['The plugin key "acme" of acme/plugin belongs to old/plugin.'], $status->problems());
    }

    /**
     * @return array{name: string, version: string, install-path: string, require: array<string, string>}
     */
    private function plugin(string $range = '^1.0'): array
    {
        return ['name' => 'acme/plugin', 'version' => '1.2.0', 'install-path' => '../acme/plugin', 'require' => ['nplhse/cois-plugin-api' => $range]];
    }

    /**
     * @param list<array{name: string, version?: string, install-path?: string, require?: array<string, string>}> $packages
     * @param list<string>                                                                                        $available
     * @param list<string>                                                                                        $executed
     * @param list<PluginComponentProviderInterface>                                                              $providers
     * @param list<array{key: string, path: string}>                                                              $bundles
     * @param array<string, string>                                                                               $recordedPackages
     */
    private function assemble(array $packages, array $available = [], array $executed = [], array $providers = [], array $bundles = [], array $recordedPackages = []): PluginStatus
    {
        return PluginStatusReader::assemble(
            $packages,
            $this->vendor.'/composer',
            ['DoctrineMigrations' => '/project/migrations', 'Acme\Plugin\Migrations' => $this->vendor.'/acme/plugin/migrations'],
            $available,
            $executed,
            $providers,
            '1.0.0',
            $bundles,
            'acme/application',
            $recordedPackages,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function parameters(TranslatableInterface $message): array
    {
        self::assertInstanceOf(TranslatableMessage::class, $message);

        return $message->getParameters();
    }
}
