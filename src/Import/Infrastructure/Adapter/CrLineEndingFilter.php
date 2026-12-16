<?php

declare(strict_types=1);

namespace App\Import\Infrastructure\Adapter;

/**
 * Read stream filter that turns every lone CR into LF (#2338), for CSV files that end their lines with CR only.
 *
 * `SplFileObject::fgets()` splits on LF only, so such a file would be read as one single line. CRLF stays as it is:
 * a CR at the end of a bucket is held back until the next bucket shows whether an LF follows.
 *
 * The filter keeps state between buckets, so a stream that uses it must not be rewound after it was read from.
 */
final class CrLineEndingFilter extends \php_user_filter
{
    public const string NAME = 'app.cr_to_lf';

    private string $heldBack = '';

    public static function register(): void
    {
        if (!\in_array(self::NAME, stream_get_filters(), true) && !stream_filter_register(self::NAME, self::class)) {
            throw new \RuntimeException(\sprintf('Stream filter "%s" could not be registered.', self::NAME));
        }
    }

    /**
     * The conversion itself, for one chunk of text: lone CRs become LF, a CR at the very end is returned separately
     * because the next chunk may start with its LF.
     *
     * @return array{0: string, 1: string} converted text and the held back CR ('' or "\r")
     */
    public static function convert(string $text, bool $final): array
    {
        $heldBack = '';
        if (!$final && str_ends_with($text, "\r")) {
            $heldBack = "\r";
            $text = substr($text, 0, -1);
        }

        return [(string) preg_replace('/\r(?!\n)/', "\n", $text), $heldBack];
    }

    /**
     * @param resource $in
     * @param resource $out
     * @param int      $consumed
     *
     * @psalm-suppress InaccessibleProperty Psalm's PHP 8.4 stub marks StreamBucket::$data as readonly; PHP does not,
     *                 and replacing the data of a bucket is how a stream filter works (php_user_filter::filter()).
     */
    #[\Override]
    public function filter($in, $out, &$consumed, bool $closing): int
    {
        while ($bucket = stream_bucket_make_writeable($in)) {
            $consumed += $bucket->datalen;
            [$bucket->data, $this->heldBack] = self::convert($this->heldBack.$bucket->data, $closing);
            stream_bucket_append($out, $bucket);
        }

        // A CR held back from the last chunk, when the stream ends without another one.
        if ($closing && '' !== $this->heldBack && \is_resource($this->stream)) {
            $this->heldBack = '';
            stream_bucket_append($out, stream_bucket_new($this->stream, "\n"));
        }

        return \PSFS_PASS_ON;
    }
}
