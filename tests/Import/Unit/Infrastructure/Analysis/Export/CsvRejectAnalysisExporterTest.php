<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Infrastructure\Analysis\Export;

use App\Import\Application\Analysis\DTO\RejectAnalysisGroup;
use App\Import\Application\Analysis\DTO\RejectAnalysisResult;
use App\Import\Infrastructure\Analysis\Export\CsvRejectAnalysisExporter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class CsvRejectAnalysisExporterTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir().'/reject-analysis-'.bin2hex(random_bytes(4)).'.csv';
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->path);
    }

    public function testExportEscapesSpecialCharactersAndLongJson(): void
    {
        $longRow = str_repeat('äöü', 600);
        $group = new RejectAnalysisGroup(
            count: 2,
            field: 'speciality',
            rejectedValue: 'Value, with "quotes"',
            reason: 'REF_NOT_FOUND | field=speciality',
            exampleFile: 'var/imports/file.csv',
            exampleLine: '42',
            suggestedTransformerHint: "Add mapping/normalizer for field 'speciality'",
            exampleRawRow: '{"notes":"'.$longRow.'"}',
        );
        $exporter = new CsvRejectAnalysisExporter();

        $exporter->export(new RejectAnalysisResult(2, [$group]), $this->path);

        $content = file_get_contents($this->path);
        self::assertNotFalse($content);
        self::assertStringContainsString('count,field,rejected_value,reason', $content);
        self::assertStringContainsString('"Value, with ""quotes"""', $content);
        self::assertStringContainsString('example_raw_row', $content);
    }

    public function testExportWritesHeaderOnlyForEmptyGroups(): void
    {
        $exporter = new CsvRejectAnalysisExporter();

        $exporter->export(new RejectAnalysisResult(0, []), $this->path);

        $lines = file($this->path, FILE_IGNORE_NEW_LINES);
        self::assertCount(1, $lines);
        self::assertSame(
            'count,field,rejected_value,reason,example_file,example_line,suggested_transformer_hint,example_raw_row',
            $lines[0],
        );
    }

    public function testExportNeutralizesFormulaInjectionInStringFields(): void
    {
        $group = new RejectAnalysisGroup(
            count: 1,
            field: 'indication',
            rejectedValue: '=CMD|"/C calc"!A0',
            reason: '-bad',
            exampleFile: '@file.csv',
            exampleLine: '9',
            suggestedTransformerHint: '+hint',
            exampleRawRow: '{"x":1}',
        );
        $exporter = new CsvRejectAnalysisExporter();

        $exporter->export(new RejectAnalysisResult(1, [$group]), $this->path);

        $content = file_get_contents($this->path);
        self::assertNotFalse($content);
        self::assertStringContainsString("\"'=CMD|\"\"/C calc\"\"!A0\"", $content);
        self::assertStringContainsString("'-bad,", $content);
        self::assertStringContainsString("'@file.csv,", $content);
        self::assertStringContainsString("'+hint,", $content);
        self::assertStringContainsString('"{""x"":1}"', $content);
    }
}
