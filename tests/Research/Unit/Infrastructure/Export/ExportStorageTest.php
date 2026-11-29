<?php

declare(strict_types=1);

namespace App\Tests\Research\Unit\Infrastructure\Export;

use App\Research\Infrastructure\Export\ExportStorage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Only an archive name as the storage creates it (32 hex digits and .tar.gz) leads to a file (ADR 045), so a name from
 * the database or a request cannot point elsewhere. Runs on a temporary directory of its own.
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
        yield 'without compression' => ['0123456789abcdef0123456789abcdef.tar'];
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
            $this->directory.'/exports/0123456789abcdef0123456789abcdef.tar',
        ]);
    }

    #[\Override]
    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
    }

    public function testAnExistingArchiveIsFound(): void
    {
        $storage = new ExportStorage($this->directory.'/exports');

        $path = $storage->path(self::ARCHIVE);

        self::assertSame($this->directory.'/exports/'.self::ARCHIVE, $path);
    }

    public function testAMissingArchiveIsNotFound(): void
    {
        $storage = new ExportStorage($this->directory.'/exports');

        $path = $storage->path('ffffffffffffffffffffffffffffffff.tar.gz');

        self::assertNull($path);
    }

    #[DataProvider('refusedNames')]
    public function testANameTheStorageDoesNotCreateIsRefused(string $name): void
    {
        $storage = new ExportStorage($this->directory.'/exports');

        $path = $storage->path($name);

        self::assertNull($path);
    }
}
