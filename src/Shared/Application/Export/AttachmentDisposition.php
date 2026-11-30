<?php

declare(strict_types=1);

namespace App\Shared\Application\Export;

use Symfony\Component\HttpFoundation\HeaderUtils;

use function Symfony\Component\String\u;

/**
 * Content-Disposition for file downloads, built by HeaderUtils so quotes or line breaks in a filename cannot
 * break the header (#1815). Non-ASCII names keep their spelling in filename* with an ASCII fallback.
 */
final class AttachmentDisposition
{
    private const string DEFAULT_FALLBACK = 'download';

    public static function header(string $filename): string
    {
        // makeDisposition() refuses path separators in either name.
        $filename = str_replace(['/', '\\'], '_', $filename);

        return HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $filename, self::asciiFallback($filename));
    }

    private static function asciiFallback(string $filename): string
    {
        // makeDisposition() refuses fallbacks with non-ASCII characters or "%"; control characters and quotes
        // are replaced as well.
        $ascii = u($filename)->ascii()->toString();
        $fallback = trim((string) preg_replace('/[^\x20-\x7E]|["%]/', '_', $ascii));

        return '' !== $fallback ? $fallback : self::DEFAULT_FALLBACK;
    }
}
