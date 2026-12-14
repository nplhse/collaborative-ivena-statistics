<?php

declare(strict_types=1);

namespace App\Tests\Support\Import;

use Psr\Container\ContainerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface as SymfonyContainerInterface;
use Symfony\Component\Filesystem\Path;

/**
 * Stored paths of import files in tests (#2228). The test environment keeps import files in its own directory per
 * ParaTest worker (`app.imports_base_dir` in `config/services.yaml`), so tests build stored paths from that parameter
 * instead of writing `var/imports/…`. A stored path is relative to the project directory, as `ImportFileStorage`
 * stores it.
 */
final class TestImportStorage
{
    /**
     * @param string $pathInBase path below the imports base directory, e.g. "test-encounter/a.csv"
     */
    public static function storedPath(ContainerInterface $container, string $pathInBase): string
    {
        return Path::makeRelative(self::absolutePath($container, $pathInBase), self::parameter($container, 'kernel.project_dir'));
    }

    public static function absolutePath(ContainerInterface $container, string $pathInBase): string
    {
        return Path::join(self::parameter($container, 'app.imports_base_dir'), $pathInBase);
    }

    private static function parameter(ContainerInterface $container, string $name): string
    {
        if (!$container instanceof SymfonyContainerInterface) {
            throw new \LogicException('A Symfony container is needed to read parameters.');
        }

        $value = $container->getParameter($name);
        if (!\is_string($value)) {
            throw new \LogicException(\sprintf('Parameter "%s" is not a string.', $name));
        }

        return $value;
    }
}
