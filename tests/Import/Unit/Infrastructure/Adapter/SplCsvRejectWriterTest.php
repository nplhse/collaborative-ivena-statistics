<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Infrastructure\Adapter;

use App\Import\Domain\Entity\Import;
use App\Import\Infrastructure\Adapter\SplCsvRejectWriter;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;

final class SplCsvRejectWriterTest extends TestCase
{
    private string $rejectsBaseDir;
    private Filesystem $filesystem;
    private SplCsvRejectWriter $writer;

    protected function setUp(): void
    {
        $this->rejectsBaseDir = sys_get_temp_dir().'/'.uniqid('spl-csv-reject-writer-', true);
        $this->filesystem = new Filesystem();
        $this->writer = new SplCsvRejectWriter($this->filesystem, $this->rejectsBaseDir, new MockClock('2026-03-07 08:09:10'));
    }

    protected function tearDown(): void
    {
        $this->filesystem->remove($this->rejectsBaseDir);

        parent::tearDown();
    }

    private function createImport(): Import
    {
        $import = new Import();
        new \ReflectionProperty(Import::class, 'id')->setValue($import, 42);

        return $import;
    }

    public function testStartCreatesFileWithHeaderAndResetsCount(): void
    {
        $this->writer->start($this->createImport());

        self::assertNotNull($this->writer->getPath());
        self::assertFileExists($this->writer->getPath());
        self::assertSame(0, $this->writer->getCount());
        self::assertSame(
            $this->rejectsBaseDir.'/2026/03/alloc_import_42_rejects_20260307_080910.csv',
            $this->writer->getPath(),
        );

        $content = file_get_contents((string) $this->writer->getPath());
        self::assertNotFalse($content);
        self::assertStringContainsString('line;error_messages;row_json', $content);
    }

    public function testWriteAfterStartIncrementsCountAndAppendsLine(): void
    {
        $this->writer->start($this->createImport());

        $this->writer->write(['field' => 'value'], ['boom'], 7);

        self::assertSame(1, $this->writer->getCount());

        $content = file_get_contents((string) $this->writer->getPath());
        self::assertNotFalse($content);
        self::assertStringContainsString('7', $content);
        self::assertStringContainsString('boom', $content);
    }

    public function testWriteNeutralizesFormulaInjectionInMessages(): void
    {
        $this->writer->start($this->createImport());

        $this->writer->write(['field' => 'value'], ['=CMD|calc'], 3);

        $content = file_get_contents((string) $this->writer->getPath());
        self::assertNotFalse($content);
        self::assertStringContainsString("'=CMD|calc", $content);
    }

    public function testWriteBeforeStartThrowsLogicException(): void
    {
        $this->expectException(\LogicException::class);

        $this->writer->write(['field' => 'value'], ['boom'], 1);
    }

    public function testGetTypeReturnsCsv(): void
    {
        $type = $this->writer->getType();

        self::assertSame('csv', $type);
    }

    #[DoesNotPerformAssertions]
    public function testCloseAfterStartDoesNotThrow(): void
    {
        $this->writer->start($this->createImport());

        $this->writer->close();
    }
}
