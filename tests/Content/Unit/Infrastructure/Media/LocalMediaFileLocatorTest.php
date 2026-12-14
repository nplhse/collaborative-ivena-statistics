<?php

declare(strict_types=1);

namespace App\Tests\Content\Unit\Infrastructure\Media;

use App\Content\Infrastructure\Media\LocalMediaFileLocator;
use App\Content\Infrastructure\Media\MediaStorage;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class LocalMediaFileLocatorTest extends TestCase
{
    private const string STORAGE_DIR = '/var/project/var/media';
    private const string KEY = 'originals/2026/11/0193a8f2-7c1e-7000-8000-000000000001.png';

    public function testInvalidStorageKeysResolveToNull(): void
    {
        self::assertNull($this->locator()->resolveAbsolutePathFromStorageKey('originals/../../.env.local'));
        self::assertSame(self::STORAGE_DIR.'/'.self::KEY, $this->locator()->resolveAbsolutePathFromStorageKey(self::KEY));
    }

    private function locator(): LocalMediaFileLocator
    {
        return new LocalMediaFileLocator(new MediaStorage(self::STORAGE_DIR, new MockClock()));
    }
}
