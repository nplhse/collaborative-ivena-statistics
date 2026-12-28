<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Infrastructure\Analysis\Export;

use App\Import\Infrastructure\Analysis\Export\CsvRejectAnalysisExporter;
use App\Import\Infrastructure\Analysis\Export\JsonRejectAnalysisExporter;
use App\Import\Infrastructure\Analysis\Export\MarkdownRejectAnalysisExporter;
use App\Import\Infrastructure\Analysis\Export\RejectAnalysisExporterRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RejectAnalysisExporterRegistryTest extends TestCase
{
    /**
     * @param class-string $expectedClass
     */
    #[DataProvider('formatProvider')]
    public function testReturnsTheExporterThatSupportsTheFormat(string $format, string $expectedClass): void
    {
        $registry = new RejectAnalysisExporterRegistry([
            new CsvRejectAnalysisExporter(),
            new MarkdownRejectAnalysisExporter(),
            new JsonRejectAnalysisExporter(),
        ]);

        $exporter = $registry->get($format);

        self::assertInstanceOf($expectedClass, $exporter);
    }

    /**
     * @return iterable<string, array{string, class-string}>
     */
    public static function formatProvider(): iterable
    {
        yield 'csv' => ['csv', CsvRejectAnalysisExporter::class];
        yield 'md' => ['md', MarkdownRejectAnalysisExporter::class];
        yield 'json' => ['json', JsonRejectAnalysisExporter::class];
    }

    public function testReturnsTheFirstExporterWhenSeveralSupportTheFormat(): void
    {
        $first = new JsonRejectAnalysisExporter();
        $registry = new RejectAnalysisExporterRegistry([$first, new JsonRejectAnalysisExporter()]);

        $exporter = $registry->get('json');

        self::assertSame($first, $exporter);
    }

    public function testRejectsAFormatNoExporterSupports(): void
    {
        $registry = new RejectAnalysisExporterRegistry([new CsvRejectAnalysisExporter()]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('Unsupported export format: xlsx');

        $registry->get('xlsx');
    }
}
