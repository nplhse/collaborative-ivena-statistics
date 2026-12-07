<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Infrastructure\Analysis\Export;

use App\Import\Application\Analysis\DTO\RejectAnalysisGroup;
use App\Import\Application\Analysis\DTO\RejectAnalysisResult;
use App\Import\Infrastructure\Analysis\Export\MarkdownRejectAnalysisExporter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class MarkdownRejectAnalysisExporterTest extends TestCase
{
    private const string HEADER = "# Import Reject Analysis\n"
        ."\n"
        ."Total rejects: %d  \n"
        ."Distinct groups: %d\n"
        ."\n"
        ."| Count | Field | Rejected value | Reason | Example |\n"
        ."| ---: | --- | --- | --- | --- |\n";

    private string $path;

    #[\Override]
    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir().'/reject-analysis-'.bin2hex(random_bytes(4)).'.md';
    }

    #[\Override]
    protected function tearDown(): void
    {
        new Filesystem()->remove($this->path);
    }

    #[DataProvider('formatProvider')]
    public function testSupportsOnlyTheMarkdownFormat(string $format, bool $expected): void
    {
        $exporter = new MarkdownRejectAnalysisExporter();

        $supports = $exporter->supports($format);

        self::assertSame($expected, $supports);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function formatProvider(): iterable
    {
        yield 'md' => ['md', true];
        yield 'long name markdown' => ['markdown', false];
        yield 'csv' => ['csv', false];
        yield 'json' => ['json', false];
    }

    public function testExportWritesTheHeaderAndTableHeadWithoutGroups(): void
    {
        $exporter = new MarkdownRejectAnalysisExporter();

        $exporter->export(new RejectAnalysisResult(0, []), $this->path);

        self::assertSame(sprintf(self::HEADER, 0, 0), file_get_contents($this->path));
    }

    public function testExportWritesOneTableRowPerGroup(): void
    {
        $groups = [
            new RejectAnalysisGroup(3, 'speciality', 'Kardiologie', 'REF_NOT_FOUND', 'var/imports/file.csv', '42', 'hint'),
            new RejectAnalysisGroup(1, 'age', '100', 'OUT_OF_RANGE', 'other.csv', '7', ''),
        ];
        $exporter = new MarkdownRejectAnalysisExporter();

        $exporter->export(new RejectAnalysisResult(4, $groups), $this->path);

        self::assertSame(
            sprintf(self::HEADER, 4, 2)
            ."| 3 | speciality | Kardiologie | REF_NOT_FOUND | var/imports/file.csv line 42 |\n"
            ."| 1 | age | 100 | OUT_OF_RANGE | other.csv line 7 |\n",
            file_get_contents($this->path),
        );
    }

    public function testExportEscapesPipesInCells(): void
    {
        $group = new RejectAnalysisGroup(1, 'a|b', 'x | y', 'REF_NOT_FOUND | field=a', 'f|g.csv', '1', '');
        $exporter = new MarkdownRejectAnalysisExporter();

        $exporter->export(new RejectAnalysisResult(1, [$group]), $this->path);

        self::assertStringEndsWith(
            "| 1 | a\\|b | x \\| y | REF_NOT_FOUND \\| field=a | f\\|g.csv line 1 |\n",
            (string) file_get_contents($this->path),
        );
    }

    /**
     * #2039: an unknown file or line is left out instead of leaving a bare "line".
     */
    #[DataProvider('partialExampleProvider')]
    public function testExportShowsOnlyTheKnownPartsOfTheExample(string $file, string $line, string $example): void
    {
        $group = new RejectAnalysisGroup(1, 'age', '100', 'OUT_OF_RANGE', $file, $line, '');
        $exporter = new MarkdownRejectAnalysisExporter();

        $exporter->export(new RejectAnalysisResult(1, [$group]), $this->path);

        self::assertStringEndsWith('| 1 | age | 100 | OUT_OF_RANGE | '.$example." |\n", (string) file_get_contents($this->path));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function partialExampleProvider(): iterable
    {
        yield 'neither file nor line' => ['', '', ''];
        yield 'file without line' => ['other.csv', '', 'other.csv'];
        yield 'line without file' => ['', '7', 'line 7'];
    }
}
