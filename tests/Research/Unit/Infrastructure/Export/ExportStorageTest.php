<?php

declare(strict_types=1);

namespace App\Tests\Research\Unit\Infrastructure\Export;

use App\Research\Application\Export\ExportFile;
use App\Research\Infrastructure\Export\ExportStorage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Only an archive name as the storage creates it (32 hex digits and .tar.gz, or .tar without zlib) leads to a file
 * (ADR 045), so a name from the database or a request cannot point elsewhere. Packing works without `phar` and
 * without `zlib` (#2652). Runs on a temporary directory of its own.
 */
final class ExportStorageTest extends TestCase
{
    private const string ARCHIVE = '0123456789abcdef0123456789abcdef.tar.gz';

    private string $directory;

    /**
     * Names refused although a file of that name exists in the directory (or, for the traversal, next to it).
     *
     * @return iterable<string, array{string}>
     */
    public static function refusedNames(): iterable
    {
        yield 'another name' => ['notes.tar.gz'];
        yield 'uppercase hex digits' => ['0123456789ABCDEF0123456789ABCDEF.tar.gz'];
        yield 'another extension' => ['0123456789abcdef0123456789abcdef.zip'];
        yield 'a path out of the directory' => ['../'.self::ARCHIVE];
    }

    #[\Override]
    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/export-storage-test-'.bin2hex(random_bytes(8));
        $filesystem = new Filesystem();
        $filesystem->mkdir($this->directory.'/exports');
        $filesystem->touch([
            $this->directory.'/'.self::ARCHIVE,
            $this->directory.'/exports/'.self::ARCHIVE,
            $this->directory.'/exports/notes.tar.gz',
            $this->directory.'/exports/0123456789ABCDEF0123456789ABCDEF.tar.gz',
            $this->directory.'/exports/0123456789abcdef0123456789abcdef.zip',
        ]);
    }

    #[\Override]
    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
    }

    public function testAnExistingArchiveIsFound(): void
    {
        $storage = $this->storage();

        $path = $storage->path(self::ARCHIVE);

        self::assertSame($this->directory.'/exports/'.self::ARCHIVE, $path);
    }

    public function testAMissingArchiveIsNotFound(): void
    {
        $storage = $this->storage();

        $path = $storage->path('ffffffffffffffffffffffffffffffff.tar.gz');

        self::assertNull($path);
    }

    #[DataProvider('refusedNames')]
    public function testANameTheStorageDoesNotCreateIsRefused(string $name): void
    {
        $storage = $this->storage();

        $path = $storage->path($name);

        self::assertNull($path);
    }

    public function testAnUncompressedArchiveIsFound(): void
    {
        new Filesystem()->touch($this->directory.'/exports/0123456789abcdef0123456789abcdef.tar');

        $path = $this->storage()->path('0123456789abcdef0123456789abcdef.tar');

        self::assertSame($this->directory.'/exports/0123456789abcdef0123456789abcdef.tar', $path);
    }

    /**
     * @return iterable<string, array{bool, bool, string}>
     */
    public static function extensions(): iterable
    {
        // phar, zlib => extension of the archive
        yield 'phar and zlib' => [true, true, '.tar.gz'];
        yield 'phar without zlib' => [true, false, '.tar'];
        yield 'zlib without phar' => [false, true, '.tar.gz'];
        yield 'neither' => [false, false, '.tar'];
    }

    #[DataProvider('extensions')]
    public function testPacksTheFilesWithOrWithoutTheOptionalExtensions(bool $phar, bool $zlib, string $extension): void
    {
        $storage = $this->storage($phar, $zlib);
        $work = $storage->workDirectory('run-1');
        file_put_contents($work.'/by_month.csv', "month,count\n");
        $file = new ExportFile('by_month', $work.'/by_month.csv', 1, 12, 'checksum', 1);

        $archive = $storage->pack('run-1', 'extract', [$file], ['README.txt' => 'read me']);

        self::assertStringEndsWith($extension, $archive);
        $tar = new \PharData((string) $storage->path($archive));
        self::assertSame("month,count\n", $tar['extract/by_month.csv']->getContent());
        self::assertSame('read me', $tar['extract/README.txt']->getContent());
        self::assertDirectoryDoesNotExist($this->directory.'/exports/work/run-1');
        // No uncompressed copy is left next to a .tar.gz.
        self::assertSame('.tar' === $extension, is_file($this->directory.'/exports/'.substr($archive, 0, 32).'.tar'));
    }

    private function storage(?bool $phar = null, ?bool $zlib = null): ExportStorage
    {
        return new ExportStorage($this->directory.'/exports', new MockClock('2026-12-16 12:00:00'), $phar, $zlib);
    }
}
