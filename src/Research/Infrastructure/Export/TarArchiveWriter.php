<?php

declare(strict_types=1);

namespace App\Research\Infrastructure\Export;

/**
 * Writes a ustar archive in plain PHP, for servers without the `phar` extension (#2652). Compressed with gzip when
 * `zlib` is there, otherwise a plain `.tar`. Only regular files, mode 0644, owner 0; file contents are streamed, so
 * large CSV files are not held in memory.
 */
final readonly class TarArchiveWriter
{
    private const int BLOCK = 512;

    /**
     * @param array<string, string> $files   entry name => absolute path of the file to add
     * @param array<string, string> $strings entry name => content
     */
    public function write(string $archivePath, array $files, array $strings, \DateTimeImmutable $modifiedAt, bool $gzip): void
    {
        $target = fopen(($gzip ? 'compress.zlib://' : '').$archivePath, 'wb');
        if (false === $target) {
            throw new \RuntimeException(sprintf('%s cannot be written.', basename($archivePath)));
        }

        try {
            $mtime = $modifiedAt->getTimestamp();
            foreach ($files as $name => $path) {
                $source = fopen($this->localFile($path), 'rb');
                if (false === $source) {
                    throw new \RuntimeException(sprintf('%s cannot be read.', basename($path)));
                }

                $size = (int) filesize($path);
                fwrite($target, $this->header($name, $size, $mtime));
                stream_copy_to_stream($source, $target);
                fclose($source);
                fwrite($target, $this->padding($size));
            }

            foreach ($strings as $name => $content) {
                fwrite($target, $this->header($name, \strlen($content), $mtime).$content.$this->padding(\strlen($content)));
            }

            fwrite($target, str_repeat("\0", 2 * self::BLOCK));
        } finally {
            fclose($target);
        }
    }

    /**
     * The files come from the run's working directory; the `file://` wrapper keeps any other stream wrapper out.
     *
     * @psalm-taint-escape ssrf
     */
    private function localFile(string $path): string
    {
        return 'file://'.$path;
    }

    private function header(string $name, int $size, int $mtime): string
    {
        [$prefix, $base] = $this->split($name);
        $header = str_pad($base, 100, "\0")
            .$this->octal(0o644, 8)
            .$this->octal(0, 8)
            .$this->octal(0, 8)
            .$this->octal($size, 12)
            .$this->octal($mtime, 12)
            .str_repeat(' ', 8)
            .'0'
            .str_repeat("\0", 100)
            ."ustar\x0000"
            .str_repeat("\0", 64)
            .$this->octal(0, 8)
            .$this->octal(0, 8)
            .str_pad($prefix, 155, "\0")
            .str_repeat("\0", 12);

        $checksum = array_sum((array) unpack('C*', $header));

        return substr_replace($header, sprintf('%06o', $checksum)."\0 ", 148, 8);
    }

    /**
     * Names over 100 bytes go into the ustar prefix, split at a slash.
     *
     * @return array{string, string}
     */
    private function split(string $name): array
    {
        if (\strlen($name) <= 100) {
            return ['', $name];
        }

        $slash = strrpos($name, '/');
        if (false === $slash || $slash > 155 || \strlen($name) - $slash - 1 > 100) {
            throw new \InvalidArgumentException(sprintf('The entry name "%s" is too long for a tar archive.', $name));
        }

        return [substr($name, 0, $slash), substr($name, $slash + 1)];
    }

    private function octal(int $value, int $length): string
    {
        return str_pad(decoct($value), $length - 1, '0', \STR_PAD_LEFT)."\0";
    }

    private function padding(int $size): string
    {
        return str_repeat("\0", (self::BLOCK - $size % self::BLOCK) % self::BLOCK);
    }
}
