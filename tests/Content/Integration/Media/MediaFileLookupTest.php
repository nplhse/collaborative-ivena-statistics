<?php

declare(strict_types=1);

namespace App\Tests\Content\Integration\Media;

use App\Content\Application\Media\DeliverableMediaFile;
use App\Content\Domain\Enum\MediaVisibility;
use App\Content\Infrastructure\Factory\MediaFactory;
use App\Content\Infrastructure\Media\LocalMediaFileLocator;
use App\Content\Infrastructure\Media\MediaFileLookup;
use App\Content\Infrastructure\Media\MediaStorage;
use App\Content\Infrastructure\Repository\MediaRepository;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use Symfony\Component\ErrorHandler\BufferingLogger;

/**
 * Which stored files the media delivery may send (ADR 039). That the route answers 404 for none, and how it sends a
 * file, is covered by the functional MediaFileControllerTest.
 */
final class MediaFileLookupTest extends DatabaseKernelTestCase
{
    private BufferingLogger $logger;

    public function testAPublicMediaItemIsDeliveredWithItsTypeAndName(): void
    {
        $media = MediaFactory::createOne(['originalFilename' => 'Übersicht.png']);
        $key = (string) $media->getStorageKey();

        $file = $this->lookup()->findStoredFile($key);

        self::assertEquals(new DeliverableMediaFile($this->storage()->absolutePath($key), 'image/png', 'Übersicht.png'), $file);
    }

    public function testAnUnknownKeyIsNotDelivered(): void
    {
        self::assertNull($this->lookup()->findStoredFile('originals/2026/11/0193a8f2-7c1e-7000-8000-000000000001.png'));
    }

    public function testRestrictedMediaIsNotDelivered(): void
    {
        $media = MediaFactory::createOne(['visibility' => MediaVisibility::Restricted]);

        self::assertNull($this->lookup()->findStoredFile((string) $media->getStorageKey()));
        self::assertSame([], $this->logger->cleanLogs(), 'a restricted item is not a missing file');
    }

    public function testAMissingFileIsNotDeliveredAndLogged(): void
    {
        $media = MediaFactory::createOne();
        $key = (string) $media->getStorageKey();
        unlink($this->storage()->absolutePath($key));

        $file = $this->lookup()->findStoredFile($key);

        self::assertNull($file);
        $logs = $this->logger->cleanLogs();
        self::assertCount(1, $logs);
        self::assertSame('warning', $logs[0][0]);
        self::assertSame(['id' => $media->getId(), 'file' => $media->getStoredName()], $logs[0][2]);
    }

    private function lookup(): MediaFileLookup
    {
        $this->logger = new BufferingLogger();
        $container = self::getContainer();

        return new MediaFileLookup($container->get(MediaRepository::class), $container->get(LocalMediaFileLocator::class), $this->logger);
    }

    private function storage(): MediaStorage
    {
        return self::getContainer()->get(MediaStorage::class);
    }
}
