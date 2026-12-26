<?php

declare(strict_types=1);

namespace App\Import\Application\Service;

use App\Import\Application\Exception\ImportFilePathOutsideBaseException;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Filesystem\Exception\FileNotFoundException;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;

final readonly class ImportFileStorage
{
    public function __construct(
        #[Autowire(param: 'kernel.project_dir')]
        private string $projectDir,
        #[Autowire(param: 'app.imports_base_dir')]
        private string $importsBaseDir,
        private Filesystem $filesystem,
        #[Target('import')]
        private LoggerInterface $importLogger,
    ) {
    }

    public function resolve(string $storedPath): string
    {
        $normalized = str_replace('\\', '/', $storedPath);

        if ('' === $normalized || str_contains($normalized, "\0")) {
            throw new ImportFilePathOutsideBaseException($storedPath);
        }

        if ($this->isAbsolutePath($normalized)) {
            $candidate = Path::canonicalize($normalized);
        } else {
            $candidate = Path::canonicalize(Path::join($this->toRealPath($this->projectDir), $normalized));
        }

        $candidate = $this->toRealPath($candidate);
        $base = $this->toRealPath($this->importsBaseDir);
        $this->assertPathIsUnderBase($candidate, $base);

        return $candidate;
    }

    /**
     * Whether the stored file still exists inside the imports base directory.
     */
    public function exists(?string $storedPath): bool
    {
        if (null === $storedPath) {
            return false;
        }

        try {
            return \is_file($this->resolve($storedPath));
        } catch (ImportFilePathOutsideBaseException) {
            return false;
        }
    }

    public function toRelative(string $absolutePath): string
    {
        $relative = Path::makeRelative($absolutePath, $this->projectDir);

        return str_replace('\\', '/', $relative);
    }

    /**
     * Copies a stored file under a new name into the same folder.
     *
     * @return string the stored path of the copy
     *
     * @throws FileNotFoundException when the stored file is gone
     */
    public function copy(string $storedPath): string
    {
        $source = $this->resolve($storedPath);
        $target = Path::join(\dirname($source), \sprintf('import_%s.%s', bin2hex(random_bytes(16)), pathinfo($source, PATHINFO_EXTENSION)));
        $this->filesystem->copy($source, $target);

        return $this->toRelative($target);
    }

    public function delete(?string $storedPath, string $logEvent, int $importId): void
    {
        if (null === $storedPath || '' === $storedPath) {
            return;
        }

        try {
            $absPath = $this->resolve($storedPath);
        } catch (ImportFilePathOutsideBaseException) {
            return;
        }

        if (!$this->filesystem->exists($absPath)) {
            return;
        }

        try {
            $this->filesystem->remove($absPath);
        } catch (IOException $e) {
            $this->importLogger->warning('import.file.delete_failed', [
                'import_id' => $importId,
                'path' => $absPath,
                'event' => $logEvent,
                'error' => $e->getMessage(),
            ]);

            return;
        }

        $this->importLogger->info($logEvent, [
            'import_id' => $importId,
            'path' => $absPath,
        ]);
    }

    /**
     * Resolve symlinks for existing path prefixes (e.g. /var → /private/var on macOS).
     */
    private function toRealPath(string $path): string
    {
        $canonical = Path::canonicalize($path);
        $real = realpath($canonical);
        if (false !== $real) {
            return $real;
        }

        $parts = [];
        $current = $canonical;
        while (!\is_dir($current) && !\is_file($current)) {
            $parent = \dirname($current);
            if ($parent === $current) {
                return $canonical;
            }
            array_unshift($parts, \basename($current));
            $current = $parent;
        }

        $realParent = realpath($current);
        if (false === $realParent) {
            return $canonical;
        }

        return [] === $parts
            ? $realParent
            : Path::canonicalize(Path::join($realParent, ...$parts));
    }

    private function assertPathIsUnderBase(string $path, string $base): void
    {
        $normalizedPath = rtrim(str_replace('\\', '/', $path), '/');
        $normalizedBase = rtrim(str_replace('\\', '/', $base), '/');

        if ($normalizedPath === $normalizedBase) {
            return;
        }

        if (!str_starts_with($normalizedPath, $normalizedBase.'/')) {
            throw new ImportFilePathOutsideBaseException($path);
        }
    }

    private function isAbsolutePath(string $path): bool
    {
        if ('' === $path) {
            return false;
        }

        if ('/' === $path[0] || DIRECTORY_SEPARATOR === $path[0]) {
            return true;
        }

        return (bool) \preg_match('#^[A-Za-z]:[\\\\/]#', $path);
    }
}
