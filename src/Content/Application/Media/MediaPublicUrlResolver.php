<?php

declare(strict_types=1);

namespace App\Content\Application\Media;

use App\Content\Domain\Entity\Media;

/**
 * Public URL of a media file and the way back from a URL found in content (ADR 039).
 *
 * A stored file `originals/<YYYY>/<MM>/<name>` is served at `/media/<YYYY>/<MM>/<name>`.
 */
final readonly class MediaPublicUrlResolver
{
    public const string URI_PREFIX = '/media/';

    private const string ORIGINALS_PREFIX = 'originals/';
    private const string STORED_PATH_PATTERN = '#^(\d{4})/(\d{2})/([0-9a-f-]{36}\.[a-z0-9]{1,8})$#';

    public function resolve(Media $media): string
    {
        $storageKey = $media->getStorageKey();
        if (null !== $storageKey && str_starts_with($storageKey, self::ORIGINALS_PREFIX)) {
            return self::URI_PREFIX.substr($storageKey, \strlen(self::ORIGINALS_PREFIX));
        }

        return '';
    }

    /** Storage key of the part after `/media/`, for example `2026/11/<name>`. */
    public static function storageKeyFromPath(string $path): ?string
    {
        return 1 === preg_match(self::STORED_PATH_PATTERN, $path) ? self::ORIGINALS_PREFIX.$path : null;
    }
}
