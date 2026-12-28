<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Application\Service;

use App\Import\Application\Service\FileUploader;
use App\Import\Application\Service\ImportFileStorage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\HttpFoundation\File\Exception\FileException;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Uses real uploaded files in test mode (moved with rename) on temporary files.
 */
final class FileUploaderTest extends TestCase
{
    /**
     * Fixed non-text bytes, guessed as application/octet-stream ("bin"). Random bytes are sometimes
     * guessed as text/plain or another type, which made the test flaky (#2604).
     */
    private const string BINARY_CONTENT = "\x00\xff\x80\x7f\x00\xff\x80\x7f\x00\xff\x80\x7f\x00\xff\x80\x7f";

    private string $projectDir;
    private Filesystem $filesystem;
    private BufferingLogger $logger;
    private FileUploader $uploader;

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir().'/proj_'.bin2hex(random_bytes(4));
        $this->filesystem = new Filesystem();
        $this->filesystem->mkdir(Path::join($this->projectDir, 'upload'));
        $this->logger = new BufferingLogger();
        $baseDir = Path::join($this->projectDir, 'var', 'imports');
        $this->uploader = new FileUploader(
            $baseDir,
            new ImportFileStorage($this->projectDir, $baseDir, $this->filesystem, $this->logger),
            $this->logger,
            $this->filesystem,
            new MockClock('2026-03-07 08:09:10'),
        );
    }

    protected function tearDown(): void
    {
        // Tests that do not assert on the log leave it filled; BufferingLogger prints what is left.
        $this->logger->cleanLogs();
        // A test makes the month directory read-only; restore it so it can be removed.
        $this->filesystem->chmod($this->projectDir, 0775, 0000, true);
        $this->filesystem->remove($this->projectDir);

        parent::tearDown();
    }

    public function testUploadMovesTheFileIntoAYearMonthDirectory(): void
    {
        $file = $this->uploadedFile('data.csv', 'text/csv');

        $relative = $this->uploader->upload($file);

        self::assertMatchesRegularExpression('#^var/imports/2026/03/import_[0-9a-f.]+_20260307_080910\.csv$#', $relative);
        self::assertFileExists(Path::join($this->projectDir, $relative));
        self::assertFileDoesNotExist($file->getPathname());
    }

    public function testUploadLogsTheStoredFile(): void
    {
        $relative = $this->uploader->upload($this->uploadedFile('data.csv', 'text/csv', 'csv,content'));

        self::assertSame(
            [['info', 'upload.success', ['target_rel' => $relative, 'size' => 11, 'mime' => 'text/csv', 'orig' => 'data.csv']]],
            $this->logger->cleanLogs(),
        );
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function rejectedFiles(): iterable
    {
        // The binary content is guessed as application/octet-stream with the extension "bin".
        yield 'no extension, unknown type' => ['noext', 'application/octet-stream', 'Unsupported import file type. Allowed extensions: csv, txt.'];
        yield 'xlsx extension' => ['report.xlsx', 'text/csv', 'Excel files (.xls, .xlsx) are not supported'];
        yield 'xls extension' => ['report.xls', 'text/csv', 'Excel files (.xls, .xlsx) are not supported'];
    }

    #[DataProvider('rejectedFiles')]
    public function testUploadRejectsUnsupportedFiles(string $originalName, string $mimeType, string $expectedMessage): void
    {
        $file = $this->uploadedFile($originalName, $mimeType, self::BINARY_CONTENT);

        $error = $this->uploadCatchingError($file);

        self::assertInstanceOf(FileException::class, $error);
        self::assertStringStartsWith($expectedMessage, $error->getMessage());
        self::assertFileExists($file->getPathname(), 'A rejected file is not moved.');
        self::assertSame([], $this->logger->cleanLogs());
    }

    public function testUploadRejectsWhenGuessedExtensionIsExcel(): void
    {
        // The content guesser does not recognise a minimal workbook, so the guess is stubbed.
        $file = $this->createStub(UploadedFile::class);
        $file->method('getClientMimeType')->willReturn('application/octet-stream');
        $file->method('getClientOriginalName')->willReturn('upload');
        $file->method('guessExtension')->willReturn('xlsx');

        $error = $this->uploadCatchingError($file);

        self::assertInstanceOf(FileException::class, $error);
        self::assertStringStartsWith('Excel files (.xls, .xlsx) are not supported', $error->getMessage());
        self::assertSame([], $this->logger->cleanLogs());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function csvMimeTypes(): iterable
    {
        yield 'plain text mime' => ['text/plain'];
        yield 'csv mime' => ['text/csv'];
        yield 'windows csv mime' => ['application/vnd.ms-excel'];
    }

    #[DataProvider('csvMimeTypes')]
    public function testUploadResolvesExtensionFromMimeType(string $mimeType): void
    {
        $relative = $this->uploader->upload($this->uploadedFile('upload', $mimeType));

        self::assertStringEndsWith('.csv', $relative);
    }

    public function testUploadUsesGuessedExtensionWhenMimeTypeIsUnknown(): void
    {
        // Text content is guessed as text/plain with the extension "txt".
        $relative = $this->uploader->upload($this->uploadedFile('upload', 'application/octet-stream'));

        self::assertStringEndsWith('.txt', $relative);
    }

    public function testUploadIgnoresDisallowedOriginalExtensionAndUsesMimeType(): void
    {
        $relative = $this->uploader->upload($this->uploadedFile('payload.php', 'text/csv'));

        self::assertStringEndsWith('.csv', $relative);
    }

    public function testUploadLogsErrorAndRethrowsOnMoveFailure(): void
    {
        $file = $this->uploadedFile('bad.csv', 'text/csv');
        $this->makeMonthDirectoryReadOnly();

        $error = $this->uploadCatchingError($file);

        self::assertInstanceOf(FileException::class, $error);
        self::assertSame(['error', 'upload.failed'], \array_slice($this->logger->cleanLogs()[0] ?? [], 0, 2));
    }

    private function uploadedFile(string $originalName, string $mimeType, string $content = "a;b\n1;2\n"): UploadedFile
    {
        $path = Path::join($this->projectDir, 'upload', bin2hex(random_bytes(4)));
        file_put_contents($path, $content);

        return new UploadedFile($path, $originalName, $mimeType, null, true);
    }

    private function makeMonthDirectoryReadOnly(): void
    {
        $monthDir = Path::join($this->projectDir, 'var', 'imports', '2026', '03');
        $this->filesystem->mkdir($monthDir);
        $this->filesystem->chmod($monthDir, 0555);

        if (is_writable($monthDir)) {
            self::markTestSkipped('Process can still write to read-only directories.');
        }
    }

    private function uploadCatchingError(UploadedFile $file): ?\Throwable
    {
        try {
            $this->uploader->upload($file);
        } catch (\Throwable $error) {
            return $error;
        }

        return null;
    }
}
