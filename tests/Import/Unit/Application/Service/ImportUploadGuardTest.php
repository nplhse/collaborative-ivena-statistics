<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Application\Service;

use App\Import\Application\Service\ImportUploadGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class ImportUploadGuardTest extends TestCase
{
    private ImportUploadGuard $guard;

    /** @var list<string> */
    private array $tempFiles = [];

    protected function setUp(): void
    {
        $this->guard = new ImportUploadGuard();
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), array_filter($this->tempFiles, is_file(...)));
    }

    #[DataProvider('rejectedFileProvider')]
    public function testResolveRejectionMessageKeyForDisallowedFiles(string $originalName, ?string $expectedKey): void
    {
        $file = $this->uploadedFile($originalName, 'application/octet-stream', 'dummy');

        $key = $this->guard->resolveRejectionMessageKey($file);

        self::assertSame($expectedKey, $key);
    }

    public function testAcceptsPlainCsvFile(): void
    {
        $file = $this->uploadedFile('allocations.csv', 'text/plain', "a;b\n1;2");

        $key = $this->guard->resolveRejectionMessageKey($file);

        self::assertNull($key);
    }

    public function testRejectsNonTextContentForCsvExtension(): void
    {
        $file = $this->uploadedFile('report.csv', 'application/octet-stream', base64_decode('UEsDBBQAAAAIAAAAIQAAAAAAABAAAAAAdGVzdC1kYXRh'));

        $key = $this->guard->resolveRejectionMessageKey($file);

        self::assertSame('validation.import.file_mime_types', $key);
    }

    public function testRejectsUnsupportedMimeForTxtExtension(): void
    {
        $file = $this->uploadedFile('notes.txt', 'application/pdf', '%PDF-1.4');

        $key = $this->guard->resolveRejectionMessageKey($file);

        self::assertSame('validation.import.file_mime_types', $key);
    }

    public function testReturnsNullForInvalidUpload(): void
    {
        $file = $this->uploadedFile('broken.csv', 'text/csv', 'broken', \UPLOAD_ERR_CANT_WRITE);

        $key = $this->guard->resolveRejectionMessageKey($file);

        self::assertNull($key);
    }

    public function testRejectsSpreadsheetMimeForCsvExtension(): void
    {
        $tmp = $this->tempFile('spreadsheet-content');
        $file = new class($tmp, 'report.csv', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true) extends UploadedFile {
            public function getMimeType(): string
            {
                return 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
            }
        };

        $key = $this->guard->resolveRejectionMessageKey($file);

        self::assertSame('validation.import.excel_rejected', $key);
    }

    /**
     * @return iterable<string, array{0: string, 1: ?string}>
     */
    public static function rejectedFileProvider(): iterable
    {
        yield 'xlsx extension' => ['report.xlsx', 'validation.import.excel_rejected'];
        yield 'xls extension' => ['report.xls', 'validation.import.excel_rejected'];
        yield 'unsupported extension' => ['report.pdf', 'validation.import.file_extensions'];
    }

    private function uploadedFile(string $originalName, string $mimeType, string $content, int $error = \UPLOAD_ERR_OK): UploadedFile
    {
        return new UploadedFile($this->tempFile($content), $originalName, $mimeType, $error, true);
    }

    private function tempFile(string $content): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'import_guard_');
        file_put_contents($path, $content);
        $this->tempFiles[] = $path;

        return $path;
    }
}
