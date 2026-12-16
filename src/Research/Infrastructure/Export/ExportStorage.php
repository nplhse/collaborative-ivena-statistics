<?php

declare(strict_types=1);

namespace App\Research\Infrastructure\Export;

use App\Research\Application\Export\ExportStorageInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Files of export runs under `var/research/exports` (ADR 045): one working directory per run while it writes, then one
 * `.tar.gz` archive with an unguessable name until the cleanup removes it. Archives are served only through the
 * download controller.
 *
 * `phar` and `zlib` are optional (#2652): without `phar` the archive is written by {@see TarArchiveWriter}, without
 * `zlib` it stays an uncompressed `.tar`.
 *
 * @psalm-suppress UnusedClass Autowired through its interface.
 */
final readonly class ExportStorage implements ExportStorageInterface
{
    private Filesystem $filesystem;

    private bool $phar;

    private bool $zlib;

    /**
     * @param ?bool $pharLoaded only for tests; null asks PHP
     * @param ?bool $zlibLoaded only for tests; null asks PHP
     */
    public function __construct(
        #[Autowire(param: 'app.research.exports_dir')]
        private string $directory,
        private ClockInterface $clock,
        ?bool $pharLoaded = null,
        ?bool $zlibLoaded = null,
    ) {
        $this->filesystem = new Filesystem();
        $this->phar = $pharLoaded ?? \extension_loaded('phar');
        $this->zlib = $zlibLoaded ?? \extension_loaded('zlib');
    }

    #[\Override]
    public function workDirectory(string $key): string
    {
        $path = $this->workPath($key);
        $this->filesystem->remove($path);
        $this->filesystem->mkdir($path, 0o700);

        return $path;
    }

    #[\Override]
    public function pack(string $key, string $folder, array $files, array $extras): string
    {
        $archive = bin2hex(random_bytes(16)).($this->zlib ? '.tar.gz' : '.tar');
        $this->filesystem->mkdir($this->directory, 0o700);

        $paths = [];
        foreach ($files as $file) {
            $paths[$folder.'/'.$file->fileName()] = $file->path;
        }

        $strings = [];
        foreach ($extras as $fileName => $content) {
            $strings[$folder.'/'.$fileName] = $content;
        }

        if ($this->phar) {
            $this->packWithPhar($archive, $paths, $strings);
        } else {
            new TarArchiveWriter()->write($this->directory.'/'.$archive, $paths, $strings, $this->clock->now(), $this->zlib);
        }

        $this->discard($key);

        return $archive;
    }

    #[\Override]
    public function path(string $archiveFile): ?string
    {
        if (1 !== preg_match('/^[a-f0-9]{32}\.tar(\.gz)?$/', $archiveFile)) {
            return null;
        }

        $path = $this->directory.'/'.$archiveFile;

        return is_file($path) ? $path : null;
    }

    #[\Override]
    public function discard(string $key): void
    {
        $this->filesystem->remove($this->workPath($key));
    }

    #[\Override]
    public function remove(string $archiveFile): void
    {
        $path = $this->path($archiveFile);
        if (null !== $path) {
            $this->filesystem->remove($path);
        }
    }

    #[\Override]
    public function removeOrphans(array $archivesInUse, \DateTimeImmutable $before): int
    {
        $removed = 0;
        $compressed = glob($this->directory.'/*.tar.gz');
        $uncompressed = glob($this->directory.'/*.tar');
        foreach ([...false === $compressed ? [] : $compressed, ...false === $uncompressed ? [] : $uncompressed] as $path) {
            if (!\in_array(basename($path), $archivesInUse, true) && (int) filemtime($path) < $before->getTimestamp()) {
                $this->filesystem->remove($path);
                ++$removed;
            }
        }

        foreach (glob($this->directory.'/work/*', \GLOB_ONLYDIR) ?: [] as $path) {
            if ((int) filemtime($path) < $before->getTimestamp()) {
                $this->filesystem->remove($path);
                ++$removed;
            }
        }

        return $removed;
    }

    /**
     * @param array<string, string> $paths   entry name => file
     * @param array<string, string> $strings entry name => content
     */
    private function packWithPhar(string $archive, array $paths, array $strings): void
    {
        $tarPath = $this->directory.'/'.substr($archive, 0, 32).'.tar';
        $tar = new \PharData($tarPath);
        foreach ($paths as $name => $path) {
            $tar->addFile($path, $name);
        }

        foreach ($strings as $name => $content) {
            $tar->addFromString($name, $content);
        }

        if ($this->zlib) {
            $tar->compress(\Phar::GZ);
            unset($tar);
            $this->filesystem->remove($tarPath);
        }
    }

    private function workPath(string $key): string
    {
        return $this->directory.'/work/'.preg_replace('/[^a-z0-9_-]/i', '', $key);
    }
}
