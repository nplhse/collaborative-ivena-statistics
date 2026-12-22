<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Plugin\MinimalPlugin;

use App\Plugin\Contract\PluginBundleInterface;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

/**
 * The smallest plugin (#2891): a bundle that implements only PluginBundleInterface, without encounter schema, routes,
 * services, mapping or migrations. Registered in the test environment next to the InpatientStay test bundle.
 */
final class MinimalPluginTestBundle extends AbstractBundle implements PluginBundleInterface
{
    public const string KEY = 'minimal_test';

    #[\Override]
    public static function pluginKey(): string
    {
        return self::KEY;
    }

    /** A plugin without tables (#2888). */
    #[\Override]
    public static function dataTables(): array
    {
        return [];
    }

    #[\Override]
    public function getPath(): string
    {
        return __DIR__;
    }
}
