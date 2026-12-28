<?php

declare(strict_types=1);

namespace App\Import\Infrastructure\Charset;

/**
 * Detects the encoding of a CSV file from its first 8 KB: UTF-8 (with or without byte order mark), or, for any other
 * file with bytes above 0x7F, CP850 or ISO-8859-1 by which of the two spells more German umlauts (#2653). Some IVENA
 * exports come in the DOS code page CP850, where ä is 0x84; read as ISO-8859-1, every umlaut is lost.
 */
final class EncodingDetector
{
    /** ä ö ü Ä Ö Ü ß in CP850. */
    private const string CP850_UMLAUTS = '/[\x84\x94\x81\x8E\x99\x9A\xE1]/';

    /** ä ö ü Ä Ö Ü ß in ISO-8859-1 (and Windows-1252). */
    private const string LATIN1_UMLAUTS = '/[\xE4\xF6\xFC\xC4\xD6\xDC\xDF]/';

    public function detectFromPath(string $path, string $hint = 'auto'): string
    {
        if ('auto' !== $hint) {
            return $hint;
        }

        $chunk = @file_get_contents($path, false, null, 0, 8192);

        if (false === $chunk) {
            throw new \RuntimeException("Cannot read file: $path");
        }

        if ('' === $chunk) {
            throw new \RuntimeException("File is empty: $path");
        }

        if (str_starts_with($chunk, "\xEF\xBB\xBF")) {
            return 'UTF-8';
        }

        if (1 === \preg_match('//u', $chunk)) {
            return 'UTF-8';
        }

        if (1 === \preg_match('/[\x80-\xFF]/', $chunk)) {
            return \preg_match_all(self::CP850_UMLAUTS, $chunk) > \preg_match_all(self::LATIN1_UMLAUTS, $chunk) ? 'CP850' : 'ISO-8859-1';
        }

        return 'UTF-8';
    }
}
