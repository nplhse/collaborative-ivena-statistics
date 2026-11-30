<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Domain\Validation\Constraints;

use App\Import\Application\Service\ImportUploadGuard;
use App\Import\Domain\Validation\Constraints\ImportSourceFile;
use App\Import\Domain\Validation\Constraints\ImportSourceFileValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;
use Symfony\Component\Validator\Exception\UnexpectedValueException;
use Symfony\Component\Validator\Test\ConstraintValidatorTestCase;

/**
 * @extends ConstraintValidatorTestCase<ImportSourceFileValidator>
 */
final class ImportSourceFileValidatorTest extends ConstraintValidatorTestCase
{
    /** @var list<string> */
    private array $tempFiles = [];

    protected function tearDown(): void
    {
        array_map(unlink(...), array_filter($this->tempFiles, is_file(...)));

        parent::tearDown();
    }

    protected function createValidator(): ImportSourceFileValidator
    {
        return new ImportSourceFileValidator(new ImportUploadGuard());
    }

    #[DataProvider('rejectedFileProvider')]
    public function testRejectsDisallowedImportFiles(string $originalName, string $expectedMessage): void
    {
        $file = $this->uploadedFile($originalName, 'application/octet-stream', 'dummy');

        $this->validator->validate($file, new ImportSourceFile());

        $this
            ->buildViolation($expectedMessage)
            ->assertRaised();
    }

    public function testAcceptsPlainCsvFile(): void
    {
        $file = $this->uploadedFile('allocations.csv', 'text/plain', "a;b\n1;2");

        $this->validator->validate($file, new ImportSourceFile());

        $this->assertNoViolation();
    }

    public function testSkipsNullValue(): void
    {
        $this->validator->validate(null, new ImportSourceFile());

        $this->assertNoViolation();
    }

    public function testThrowsForInvalidConstraintType(): void
    {
        $this->expectException(UnexpectedTypeException::class);

        $this->validator->validate(null, new NotBlank());
    }

    public function testThrowsForNonUploadedFileValue(): void
    {
        $this->expectException(UnexpectedValueException::class);

        $this->validator->validate('not-a-file', new ImportSourceFile());
    }

    public function testRejectsInvalidMimeWithDedicatedMessage(): void
    {
        $file = $this->uploadedFile('notes.txt', 'application/pdf', '%PDF-1.4');

        $this->validator->validate($file, new ImportSourceFile());

        $this
            ->buildViolation('validation.import.file_mime_types')
            ->assertRaised();
    }

    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function rejectedFileProvider(): iterable
    {
        yield 'xlsx extension' => ['report.xlsx', 'validation.import.excel_rejected'];
        yield 'xls extension' => ['report.xls', 'validation.import.excel_rejected'];
        yield 'unsupported extension' => ['report.pdf', 'validation.import.file_extensions'];
    }

    private function uploadedFile(string $originalName, string $mimeType, string $content): UploadedFile
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'import_val_');
        file_put_contents($path, $content);
        $this->tempFiles[] = $path;

        return new UploadedFile($path, $originalName, $mimeType, null, true);
    }
}
