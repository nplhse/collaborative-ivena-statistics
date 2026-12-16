<?php

declare(strict_types=1);

namespace App\Import\Infrastructure\Adapter;

use Psr\Log\LoggerInterface;

final readonly class SplCsvStreamFactory
{
    /** Bytes read to tell whether a file ends its lines with CR only (#2338). */
    private const int LINE_ENDING_PROBE_BYTES = 8192;

    public function __construct(
        private LoggerInterface $logger,
    ) {
    }

    public function openUtf8(
        string $path,
        string $sourceEncoding,
        string $delimiter = ';',
        string $enclosure = '"',
        string $escape = '',
        bool $readCsv = true,
    ): \SplFileObject {
        // Without READ_CSV the caller joins physical lines of a quoted field itself and needs
        // the line breaks; the record terminator is stripped by the parser.
        $flags = \SplFileObject::SKIP_EMPTY;
        if ($readCsv) {
            $flags |= \SplFileObject::READ_CSV | \SplFileObject::DROP_NEW_LINE;
        }

        if ($this->usesCrLineEndings($path)) {
            return $this->openWithCrConversion($path, $sourceEncoding, $flags, $delimiter, $enclosure, $escape);
        }

        if ('UTF-8' === $sourceEncoding) {
            $f = new \SplFileObject($path, 'r');
            $f->setFlags($flags);
            $f->setCsvControl($delimiter, $enclosure, $escape);
            $this->stripBomAtStreamStart($f);

            $this->logger->info('CSV opened as UTF-8 (no conversion).', [
                'path' => $path,
                'detected_encoding' => $sourceEncoding,
                'used_filter' => false,
            ]);

            return $f;
        }

        $from = rawurlencode($sourceEncoding);
        $to = rawurlencode('UTF-8');
        $uri = sprintf('php://filter/read=convert.iconv.%s.%s/resource=%s', $from, $to, $path);

        $f = new \SplFileObject($uri, 'r');
        $f->setFlags($flags);
        $f->setCsvControl($delimiter, $enclosure, $escape);

        $this->stripBomAtStreamStart($f);

        $this->logger->info(\sprintf('CSV opened with iconv filter (%s → UTF-8).', $sourceEncoding), [
            'path' => $path,
            'detected_encoding' => $sourceEncoding,
            'used_filter' => true,
        ]);

        return $f;
    }

    /**
     * Whether the file ends its lines with CR only (classic Mac, some macOS tools; #2338): the first line break in its
     * first bytes is a CR that no LF follows. CR and LF are the same bytes in UTF-8, ISO-8859-1 and CP850.
     */
    public function usesCrLineEndings(string $path): bool
    {
        $probe = @file_get_contents($path, false, null, 0, self::LINE_ENDING_PROBE_BYTES + 1);
        if (false === $probe) {
            return false;
        }

        $break = strcspn($probe, "\r\n");
        if ($break >= min(\strlen($probe), self::LINE_ENDING_PROBE_BYTES)) {
            return false;
        }

        return "\r" === $probe[$break] && "\n" !== ($probe[$break + 1] ?? '');
    }

    /**
     * Opens a CR file through {@see CrLineEndingFilter}, after the conversion to UTF-8. The filter keeps state, so the
     * stream is never rewound: a byte order mark is detected on the raw file and skipped by reading it.
     */
    private function openWithCrConversion(string $path, string $sourceEncoding, int $flags, string $delimiter, string $enclosure, string $escape): \SplFileObject
    {
        CrLineEndingFilter::register();
        $filters = 'UTF-8' === $sourceEncoding
            ? CrLineEndingFilter::NAME
            : \sprintf('convert.iconv.%s.%s|%s', rawurlencode($sourceEncoding), rawurlencode('UTF-8'), CrLineEndingFilter::NAME);

        $f = new \SplFileObject(\sprintf('php://filter/read=%s/resource=%s', $filters, $path), 'r');
        $f->setFlags($flags);
        $f->setCsvControl($delimiter, $enclosure, $escape);
        if ('UTF-8' === $sourceEncoding && "\xEF\xBB\xBF" === @file_get_contents($path, false, null, 0, 3)) {
            $f->fread(3);
        }

        $this->logger->info('CSV opened with CR line endings converted to LF.', [
            'path' => $path,
            'detected_encoding' => $sourceEncoding,
            'used_filter' => true,
        ]);

        return $f;
    }

    private function stripBomAtStreamStart(\SplFileObject $file): void
    {
        $file->rewind();
        $prefix = $file->fread(3);

        if ("\xEF\xBB\xBF" !== $prefix) {
            $file->rewind();
        }
    }
}
