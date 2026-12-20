<?php

declare(strict_types=1);

namespace App\Tests\Plugin\Integration\Infrastructure;

use App\Plugin\Infrastructure\PluginApiCheck;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Composer refuses a plugin whose plugin API range does not include the version the application provides, or whose
 * range of the application package does not include the application version (ADR 057, "Plugin API version", #2884).
 * The test project takes name, version and `provide` from the real root composer.json and installs a plugin from a
 * path repository, offline (Packagist off).
 */
final class PluginApiComposerTest extends TestCase
{
    private string $directory;

    #[\Override]
    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/plugin-api-composer-'.bin2hex(random_bytes(4));
    }

    #[\Override]
    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
    }

    #[DataProvider('ranges')]
    public function testComposerResolvesThePluginAgainstTheProvidedApi(string $range, bool $installable): void
    {
        $this->project([PluginApiCheck::PACKAGE => $range]);

        $process = new Process([$this->composer(), 'update', '--no-install', '--no-interaction', '--no-scripts', '--no-plugins', '--no-audit'], $this->directory, ['COMPOSER_HOME' => $this->directory.'/.composer']);
        $process->run();

        self::assertSame($installable, $process->isSuccessful(), $process->getErrorOutput());
        if (!$installable) {
            self::assertStringContainsString(PluginApiCheck::PACKAGE, $process->getErrorOutput());
        }
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function ranges(): iterable
    {
        yield 'the current major' => ['^1.0', true];
        yield 'the next major' => ['^2.0', false];
    }

    #[DataProvider('applicationRanges')]
    public function testComposerResolvesThePluginAgainstTheApplicationVersion(string $range, bool $installable): void
    {
        $this->project([PluginApiCheck::PACKAGE => '^1.0', self::root()['name'] => $range]);

        $process = new Process([$this->composer(), 'update', '--no-install', '--no-interaction', '--no-scripts', '--no-plugins', '--no-audit'], $this->directory, ['COMPOSER_HOME' => $this->directory.'/.composer']);
        $process->run();

        self::assertSame($installable, $process->isSuccessful(), $process->getErrorOutput());
        if (!$installable) {
            self::assertStringContainsString(self::root()['name'], $process->getErrorOutput());
        }
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function applicationRanges(): iterable
    {
        yield 'the exact version' => [self::root()['version'], true];
        yield 'any version from the current one' => ['>='.self::root()['version'], true];
        yield 'only later versions' => ['>'.self::root()['version'], false];
    }

    /**
     * @return array{name: string, version: string, provide: array<string, string>}
     */
    private static function root(): array
    {
        /** @var array{name: string, version: string, provide: array<string, string>} $composer */
        $composer = json_decode((string) file_get_contents(\dirname(__DIR__, 4).'/composer.json'), true, flags: \JSON_THROW_ON_ERROR);

        return $composer;
    }

    /**
     * @param array<string, string> $require
     */
    private function project(array $require): void
    {
        $root = self::root();

        $filesystem = new Filesystem();
        $filesystem->dumpFile($this->directory.'/plugin/composer.json', json_encode([
            'name' => 'acme/plugin',
            'version' => '1.0.0',
            'require' => $require,
        ], \JSON_THROW_ON_ERROR));
        $filesystem->dumpFile($this->directory.'/composer.json', json_encode([
            'name' => $root['name'],
            'version' => $root['version'],
            'provide' => $root['provide'],
            'require' => ['acme/plugin' => '1.0.0'],
            'repositories' => [['packagist.org' => false], ['type' => 'path', 'url' => 'plugin']],
        ], \JSON_THROW_ON_ERROR));
    }

    private function composer(): string
    {
        $composer = new ExecutableFinder()->find('composer');
        self::assertNotNull($composer, 'The test needs the composer executable.');

        return $composer;
    }
}
