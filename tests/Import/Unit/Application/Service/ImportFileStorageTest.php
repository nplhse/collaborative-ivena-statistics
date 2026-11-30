<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Application\Service;

use App\Import\Application\Exception\ImportFilePathOutsideBaseException;
use App\Import\Application\Service\ImportFileStorage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;

final class ImportFileStorageTest extends TestCase
{
    private string $projectDir;
    private string $importsBaseDir;
    private Filesystem $filesystem;
    private BufferingLogger $logger;
    private ImportFileStorage $storage;

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir().'/import-storage-'.bin2hex(random_bytes(4));
        $this->importsBaseDir = Path::join($this->projectDir, 'var', 'imports');
        $this->filesystem = new Filesystem();
        $this->filesystem->mkdir($this->importsBaseDir, 0775);
        $this->logger = new BufferingLogger();
        $this->storage = new ImportFileStorage($this->projectDir, $this->importsBaseDir, $this->filesystem, $this->logger);
    }

    protected function tearDown(): void
    {
        if ($this->filesystem->exists($this->projectDir)) {
            $this->filesystem->remove($this->projectDir);
        }

        parent::tearDown();
    }

    public function testResolveJoinsRelativePathUnderImportsBase(): void
    {
        $base = realpath($this->importsBaseDir);
        self::assertNotFalse($base);

        self::assertSame(
            Path::canonicalize(Path::join($base, 'file.csv')),
            $this->storage->resolve('var/imports/file.csv'),
        );
    }

    #[DataProvider('existsCases')]
    public function testExistsOnlyForStoredFilesInsideBase(?string $storedPath, bool $expected): void
    {
        $this->filesystem->dumpFile(Path::join($this->importsBaseDir, 'stored.csv'), "a;b\n");

        $exists = $this->storage->exists($storedPath);

        self::assertSame($expected, $exists);
    }

    /**
     * @return iterable<string, array{?string, bool}>
     */
    public static function existsCases(): iterable
    {
        yield 'stored file inside base' => ['var/imports/stored.csv', true];
        yield 'missing file inside base' => ['var/imports/missing.csv', false];
        yield 'path outside base' => ['../outside.csv', false];
        yield 'no path' => [null, false];
    }

    public function testResolveAcceptsAbsolutePathInsideBase(): void
    {
        $abs = Path::join($this->importsBaseDir, 'absolute.csv');
        file_put_contents($abs, 'data');

        self::assertSame(realpath($abs), $this->storage->resolve($abs));
    }

    public function testResolveRejectsAbsolutePathOutsideBase(): void
    {
        $this->expectException(ImportFilePathOutsideBaseException::class);

        $this->storage->resolve('/etc/passwd');
    }

    public function testResolveRejectsRelativeEscapeViaDotDot(): void
    {
        $this->expectException(ImportFilePathOutsideBaseException::class);

        $this->storage->resolve('var/imports/../../.env');
    }

    public function testResolveRejectsEmptyPath(): void
    {
        $this->expectException(ImportFilePathOutsideBaseException::class);

        $this->storage->resolve('');
    }

    public function testResolveRejectsNullByte(): void
    {
        $this->expectException(ImportFilePathOutsideBaseException::class);

        $this->storage->resolve("var/imports/file.csv\0.txt");
    }

    public function testToRelativeReturnsForwardSlashes(): void
    {
        $abs = Path::join($this->projectDir, 'var', 'imports', 'file.csv');
        self::assertSame('var/imports/file.csv', $this->storage->toRelative($abs));
    }

    public function testDeleteRemovesExistingFileAndLogsSuccess(): void
    {
        $abs = Path::join($this->importsBaseDir, 'delete-me.csv');
        file_put_contents($abs, 'data');
        $resolved = realpath($abs);

        $this->storage->delete('var/imports/delete-me.csv', 'import.source_file.deleted', 42);

        self::assertFileDoesNotExist($abs);
        self::assertSame(
            [['info', 'import.source_file.deleted', ['import_id' => 42, 'path' => $resolved]]],
            $this->logger->cleanLogs(),
        );
    }

    public function testDeleteIgnoresMissingFile(): void
    {
        $this->storage->delete('var/imports/missing.csv', 'import.source_file.deleted', 1);

        self::assertSame([], $this->logger->cleanLogs());
    }

    #[DataProvider('emptyPaths')]
    public function testDeleteIgnoresEmptyPath(?string $storedPath): void
    {
        $this->storage->delete($storedPath, 'import.source_file.deleted', 1);

        self::assertSame([], $this->logger->cleanLogs());
    }

    /**
     * @return iterable<string, array{?string}>
     */
    public static function emptyPaths(): iterable
    {
        yield 'null' => [null];
        yield 'empty string' => [''];
    }

    public function testDeleteIgnoresPathOutsideBase(): void
    {
        $outside = Path::join($this->projectDir, 'outside.csv');
        file_put_contents($outside, 'secret');

        $this->storage->delete($outside, 'import.source_file.deleted', 1);

        self::assertFileExists($outside);
        self::assertSame([], $this->logger->cleanLogs());
    }

    public function testDeleteLogsWarningWhenRemovalFails(): void
    {
        $filesystem = $this->createStub(Filesystem::class);
        $filesystem->method('exists')->willReturn(true);
        $filesystem->method('remove')->willThrowException(new IOException('permission denied'));
        $storage = new ImportFileStorage($this->projectDir, $this->importsBaseDir, $filesystem, $this->logger);

        $storage->delete('var/imports/locked.csv', 'import.reject_file.deleted', 7);

        self::assertSame(
            [['warning', 'import.file.delete_failed', [
                'import_id' => 7,
                'path' => Path::join((string) realpath($this->importsBaseDir), 'locked.csv'),
                'event' => 'import.reject_file.deleted',
                'error' => 'permission denied',
            ]]],
            $this->logger->cleanLogs(),
        );
    }
}
