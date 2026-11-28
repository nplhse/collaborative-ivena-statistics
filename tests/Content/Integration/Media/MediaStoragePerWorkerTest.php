<?php

declare(strict_types=1);

namespace App\Tests\Content\Integration\Media;

use App\Content\Infrastructure\Media\MediaStorage;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Each ParaTest worker has its own media storage (TEST_TOKEN, like its test database), because integrity check tests
 * empty the storage root.
 */
final class MediaStoragePerWorkerTest extends KernelTestCase
{
    public function testTheStorageRootCarriesTheTokenOfTheWorker(): void
    {
        self::bootKernel();
        // ParaTest sets TEST_TOKEN per worker; a plain PHPUnit run has none, which (string) turns into ''.
        $token = (string) getenv('TEST_TOKEN');

        $root = self::getContainer()->get(MediaStorage::class)->root();

        self::assertStringEndsWith('/media'.$token, $root);
    }
}
