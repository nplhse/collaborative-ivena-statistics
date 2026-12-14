<?php

declare(strict_types=1);

namespace App\Tests\Content\Unit\Infrastructure\Media;

/**
 * A file that exists but cannot be read, whoever runs the tests (#2269).
 */
final class UnreadableFileStreamWrapper
{
    public const string SCHEME = 'unreadable-media-test';

    public static int $opened = 0;

    /** @var resource|null */
    public $context;

    /**
     * @return array{mode: int, size: int}
     */
    public function url_stat(string $path, int $flags): array
    {
        // S_IFREG without read, write or execute bits for owner, group and others.
        return ['mode' => 0o100000, 'size' => 64];
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        ++self::$opened;

        return false;
    }
}
