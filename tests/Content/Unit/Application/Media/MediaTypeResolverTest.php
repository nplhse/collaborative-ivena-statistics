<?php

declare(strict_types=1);

namespace App\Tests\Content\Unit\Application\Media;

use App\Content\Application\Media\MediaTypeResolver;
use App\Content\Domain\Entity\Media;
use App\Content\Domain\Enum\MediaType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MediaTypeResolverTest extends TestCase
{
    /**
     * @return iterable<string, array{?string, MediaType}>
     */
    public static function mimeTypes(): iterable
    {
        yield 'png' => ['image/png', MediaType::IMAGE];
        yield 'image in upper case' => ['IMAGE/JPEG', MediaType::IMAGE];
        yield 'pdf' => ['application/pdf', MediaType::PDF];
        yield 'pdf in upper case' => ['Application/PDF', MediaType::PDF];
        yield 'other document' => ['text/plain', MediaType::DOCUMENT];
        yield 'no MIME type' => [null, MediaType::DOCUMENT];
    }

    #[DataProvider('mimeTypes')]
    public function testResolvesTheTypeFromTheMimeType(?string $mimeType, MediaType $expected): void
    {
        $resolver = new MediaTypeResolver();

        $type = $resolver->resolveFromMime($mimeType);

        self::assertSame($expected, $type);
    }

    public function testAppliesTheTypeOfTheMimeTypeToTheMediaItem(): void
    {
        $media = new Media()->setMimeType('application/pdf');

        new MediaTypeResolver()->applyTo($media);

        self::assertSame(MediaType::PDF, $media->getType());
    }
}
