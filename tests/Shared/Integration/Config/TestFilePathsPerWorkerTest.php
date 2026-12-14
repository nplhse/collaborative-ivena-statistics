<?php

declare(strict_types=1);

namespace App\Tests\Shared\Integration\Config;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The test environment keeps backups, the reference catalog and the geodata below its cache directory, one directory
 * per ParaTest worker (TEST_TOKEN, like its test database), never in the development storage under `var/` (#1889).
 * Media and import files: `MediaStoragePerWorkerTest`, `TestImportStorage`.
 */
final class TestFilePathsPerWorkerTest extends KernelTestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function paths(): iterable
    {
        // parameter, path below the cache directory; {token} is the worker's TEST_TOKEN
        yield 'backups' => ['app.backup.directory', '/backups{token}'];
        yield 'reference catalog' => ['app.backup.reference_dir', '/reference{token}'];
        yield 'hospital isochrones' => ['app.hospital_isochrones_dir', '/geo{token}/hospital-isochrones'];
        yield 'prepared locations' => ['app.prepared_locations_dir', '/geo{token}/prepared-locations'];
    }

    #[DataProvider('paths')]
    public function testThePathIsBelowTheCacheDirectoryOfTheWorker(string $parameter, string $path): void
    {
        self::bootKernel();
        $container = self::getContainer();
        // ParaTest sets TEST_TOKEN per worker; a plain PHPUnit run has none, which (string) turns into ''.
        $expected = $container->getParameter('kernel.cache_dir').str_replace('{token}', (string) getenv('TEST_TOKEN'), $path);

        $actual = $container->getParameter($parameter);

        self::assertSame($expected, $actual);
    }
}
