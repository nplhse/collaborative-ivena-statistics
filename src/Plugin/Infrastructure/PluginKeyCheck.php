<?php

declare(strict_types=1);

namespace App\Plugin\Infrastructure;

use App\Plugin\Contract\PluginBundleInterface;

/**
 * Refuses plugin bundles whose key is malformed, reserved or declared by another registered bundle (ADR 059, "Plugin
 * keys are permanent and unique"). Kernel::build() runs it, so it costs nothing at runtime. Whether a key belonged to
 * another package before is checked by `app:plugin:status`, because only the database remembers removed plugins.
 */
final class PluginKeyCheck
{
    public const string PATTERN = '/^[a-z][a-z0-9_]{1,31}$/';

    /** Words that would be ambiguous as a key or as the prefix of statistics keys. */
    public const array RESERVED = ['all', 'app', 'core'];

    /**
     * @param array<string, class-string> $bundles the registered bundles, the parameter `kernel.bundles`: unlike
     *                                             Kernel::getBundles(), it names the class of a bundle that Symfony
     *                                             wraps in an adapter (#3085)
     *
     * @throws \RuntimeException when a plugin key is invalid
     */
    public static function assertValid(array $bundles): void
    {
        $keys = [];
        foreach ($bundles as $bundle) {
            if (is_a($bundle, PluginBundleInterface::class, true)) {
                $keys[$bundle] = $bundle::pluginKey();
            }
        }

        $problems = self::problems($keys);
        if ([] !== $problems) {
            throw new \RuntimeException(implode(' ', $problems));
        }
    }

    /**
     * @param array<class-string, string> $keys plugin key by bundle class
     *
     * @return list<string> one message per problem
     */
    public static function problems(array $keys): array
    {
        $problems = [];
        foreach ($keys as $bundle => $key) {
            if (1 !== preg_match(self::PATTERN, $key)) {
                $problems[] = \sprintf('The plugin key "%s" of %s is invalid: it must match %s.', $key, $bundle, self::PATTERN);
            } elseif (\in_array($key, self::RESERVED, true)) {
                $problems[] = \sprintf('The plugin key "%s" of %s is reserved.', $key, $bundle);
            }
        }

        $bundlesByKey = [];
        foreach ($keys as $bundle => $key) {
            $bundlesByKey[$key][] = $bundle;
        }
        foreach ($bundlesByKey as $key => $bundles) {
            if (\count($bundles) > 1) {
                $problems[] = \sprintf('The plugin key "%s" is declared by more than one bundle: %s.', $key, implode(', ', $bundles));
            }
        }

        return $problems;
    }
}
