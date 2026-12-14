<?php

declare(strict_types=1);

namespace App\Tests\Content\Unit\Infrastructure\Media;

use App\Content\Application\Media\MediaTypeResolver;
use App\Content\Domain\Entity\Media;
use App\Content\Domain\Enum\MediaType;
use App\Content\Infrastructure\Media\MediaDimensionsExtractor;
use App\Content\Infrastructure\Media\MediaStorage;
use App\Content\Infrastructure\Media\MediaUploadHandler;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/** Storing the file attached to a media item (ADR 039), with a real storage below the temporary directory. */
final class MediaUploadHandlerTest extends TestCase
{
    private const string NOW = '2026-11-21 10:00:00';

    private string $root;
    private string $sources;

    #[\Override]
    protected function setUp(): void
    {
        // One directory per process: ParaTest workers run in parallel, the tests of one process run one after another.
        $this->root = sys_get_temp_dir().'/media-upload-handler-test-'.getmypid();
        $this->sources = $this->root.'-sources';
        new Filesystem()->mkdir($this->sources);
    }

    #[\Override]
    protected function tearDown(): void
    {
        new Filesystem()->remove([$this->root, $this->sources]);
    }

    public function testStoresAnImageWithItsFileDataAndDimensions(): void
    {
        $media = new Media()->setFile(new File($this->png('photo.png', 120, 80)));

        $this->handler()->storeAttachedFile($media);

        self::assertMatchesRegularExpression('#^originals/2026/11/[0-9a-f-]{36}\.png$#', (string) $media->getStorageKey());
        self::assertFileExists($this->root.'/'.$media->getStorageKey());
        self::assertSame(filesize($this->sources.'/photo.png'), $media->getSize());
        self::assertSame(hash_file('sha256', $this->sources.'/photo.png'), $media->getChecksumSha256());
        self::assertSame('image/png', $media->getMimeType());
        self::assertSame('photo.png', $media->getOriginalFilename());
        self::assertSame(MediaType::IMAGE, $media->getType());
        self::assertSame(120, $media->getWidth());
        self::assertSame(80, $media->getHeight());
        self::assertEquals(new \DateTimeImmutable(self::NOW, new \DateTimeZone('UTC')), $media->getVerifiedAt());
        self::assertNull($media->getFile(), 'the attached file is consumed');
    }

    public function testAnUploadKeepsTheNameTheBrowserSent(): void
    {
        $path = $this->png('php-upload-tmp', 10, 10);
        $media = new Media()->setFile(new UploadedFile($path, 'Lageplan.png', 'image/png', null, true));

        $this->handler()->storeAttachedFile($media);

        self::assertSame('Lageplan.png', $media->getOriginalFilename());
    }

    public function testAPdfIsStoredWithoutDimensions(): void
    {
        $path = $this->sources.'/terms.pdf';
        file_put_contents($path, "%PDF-1.4\n1 0 obj << >> endobj\ntrailer << >>\n%%EOF\n");
        $media = new Media()->setFile(new File($path));

        $this->handler()->storeAttachedFile($media);

        self::assertStringEndsWith('.pdf', (string) $media->getStorageKey());
        self::assertSame('application/pdf', $media->getMimeType());
        self::assertSame(MediaType::PDF, $media->getType());
        self::assertNull($media->getWidth());
        self::assertNull($media->getHeight());
    }

    public function testAnotherFileKeepsTheExtensionOfItsMimeType(): void
    {
        $path = $this->sources.'/notes.txt';
        file_put_contents($path, 'Plain notes.');
        $media = new Media()->setFile(new File($path));

        $this->handler()->storeAttachedFile($media);

        self::assertStringEndsWith('.txt', (string) $media->getStorageKey());
        self::assertSame('text/plain', $media->getMimeType());
        self::assertSame(MediaType::DOCUMENT, $media->getType());
    }

    public function testAMediaItemWithoutAttachedFileStaysUnchanged(): void
    {
        $media = new Media();

        $this->handler()->storeAttachedFile($media);

        self::assertNull($media->getStorageKey());
        self::assertDirectoryDoesNotExist($this->root);
    }

    private function handler(): MediaUploadHandler
    {
        $clock = new MockClock(self::NOW, new \DateTimeZone('UTC'));

        return new MediaUploadHandler(new MediaStorage($this->root, $clock), new MediaTypeResolver(), new MediaDimensionsExtractor(), $clock);
    }

    private function png(string $name, int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        self::assertNotFalse($image);
        $path = $this->sources.'/'.$name;
        imagepng($image, $path);

        return $path;
    }
}
