<?php

declare(strict_types=1);

namespace App\Plugin\Infrastructure;

use Composer\Semver\Semver;

/**
 * Refuses installed plugins whose required plugin API range does not include the API version of the application
 * (ADR 057, "Plugin API version"). A plugin is every installed package that requires the virtual package
 * `nplhse/cois-plugin-api`, which the application provides in its `composer.json`. Composer refuses such a combination
 * before it installs anything; this check covers installations that bypass Composer, such as a copied `vendor/`.
 * Kernel::build() runs it, so it costs nothing at runtime.
 */
final class PluginApiCheck
{
    public const string PACKAGE = 'nplhse/cois-plugin-api';

    /**
     * @throws \RuntimeException when the metadata cannot be read or a plugin is incompatible
     */
    public static function assertCompatible(string $installedJson, string $apiVersion): void
    {
        $incompatible = self::incompatible(self::packages($installedJson), $apiVersion);
        if ([] !== $incompatible) {
            throw new \RuntimeException(implode(' ', $incompatible));
        }
    }

    /**
     * @return list<array{name: string, version?: string, install-path?: string, require?: array<string, string>}>
     *
     * @throws \RuntimeException when the metadata cannot be read
     */
    public static function packages(string $installedJson): array
    {
        $content = is_file($installedJson) ? file_get_contents($installedJson) : false;
        if (false === $content) {
            throw new \RuntimeException(\sprintf('Composer\'s installed metadata "%s" cannot be read, so the plugin API cannot be checked.', $installedJson));
        }

        /** @var array{packages?: list<array{name: string, version?: string, install-path?: string, require?: array<string, string>}>} $installed */
        $installed = json_decode($content, true, flags: \JSON_THROW_ON_ERROR);

        return $installed['packages'] ?? [];
    }

    /**
     * @param list<array{name: string, version?: string, install-path?: string, require?: array<string, string>}> $packages installed packages as in
     *                                                                                                                      `vendor/composer/installed.json`
     *
     * @return list<string> one message per incompatible plugin
     */
    public static function incompatible(array $packages, string $apiVersion): array
    {
        $messages = [];
        foreach ($packages as $package) {
            $range = $package['require'][self::PACKAGE] ?? null;
            if (null !== $range && !Semver::satisfies($apiVersion, $range)) {
                $messages[] = \sprintf('The plugin %s requires the plugin API %s, but the application provides %s.', $package['name'], $range, $apiVersion);
            }
        }

        return $messages;
    }
}
