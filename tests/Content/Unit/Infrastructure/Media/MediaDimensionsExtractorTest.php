<?php

declare(strict_types=1);

namespace App\Tests\Content\Unit\Infrastructure\Media;

use App\Content\Infrastructure\Media\MediaDimensionsExtractor;
use PHPUnit\Framework\TestCase;

final class MediaDimensionsExtractorTest extends TestCase
{
    public function testExtractsDimensionsFromValidPng(): void
    {
        $path = $this->createPng(120, 80);

        $dimensions = $this->extractor()->extract($path);

        self::assertNotNull($dimensions);
        self::assertSame(120, $dimensions->width);
        self::assertSame(80, $dimensions->height);
    }

    public function testReturnsNullForMissingFile(): void
    {
        self::assertNull($this->extractor()->extract('/tmp/does-not-exist-'.uniqid().'.png'));
    }

    public function testReturnsNullForInvalidFile(): void
    {
        $path = sys_get_temp_dir().'/invalid-image-'.uniqid().'.png';
        file_put_contents($path, 'not-an-image');

        self::assertNull($this->extractor()->extract($path));
    }

    public function testReturnsNullForUnreadableFile(): void
    {
        // A stream wrapper reports a regular file without any permission bits. PHP only treats root specially for
        // plain files, so is_readable() is false for every user, root in a container included (#2269).
        stream_wrapper_register(UnreadableFileStreamWrapper::SCHEME, UnreadableFileStreamWrapper::class);

        try {
            $path = UnreadableFileStreamWrapper::SCHEME.'://image.png';
            self::assertTrue(is_file($path));
            self::assertFalse(is_readable($path));

            self::assertNull($this->extractor()->extract($path));
            self::assertSame(0, UnreadableFileStreamWrapper::$opened);
        } finally {
            stream_wrapper_unregister(UnreadableFileStreamWrapper::SCHEME);
        }
    }

    private function extractor(): MediaDimensionsExtractor
    {
        return new MediaDimensionsExtractor();
    }

    private function createPng(int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        self::assertNotFalse($image);

        $path = sys_get_temp_dir().'/extractor-test-'.uniqid().'.png';
        imagepng($image, $path);
        imagedestroy($image);

        return $path;
    }
}
