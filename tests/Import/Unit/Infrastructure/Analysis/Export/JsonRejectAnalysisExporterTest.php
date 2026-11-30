<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Infrastructure\Analysis\Export;

use App\Import\Application\Analysis\DTO\RejectAnalysisGroup;
use App\Import\Application\Analysis\DTO\RejectAnalysisResult;
use App\Import\Infrastructure\Analysis\Export\JsonRejectAnalysisExporter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class JsonRejectAnalysisExporterTest extends TestCase
{
    private string $path;

    #[\Override]
    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir().'/reject-analysis-'.bin2hex(random_bytes(4)).'.json';
    }

    #[\Override]
    protected function tearDown(): void
    {
        new Filesystem()->remove($this->path);
    }

    #[DataProvider('formatProvider')]
    public function testSupportsOnlyTheJsonFormat(string $format, bool $expected): void
    {
        $exporter = new JsonRejectAnalysisExporter();

        $supports = $exporter->supports($format);

        self::assertSame($expected, $supports);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function formatProvider(): iterable
    {
        yield 'json' => ['json', true];
        yield 'csv' => ['csv', false];
        yield 'markdown' => ['md', false];
        yield 'upper case json' => ['JSON', false];
    }

    public function testExportWritesTotalsAndOneEntryPerGroup(): void
    {
        $groups = [
            new RejectAnalysisGroup(
                count: 3,
                field: 'speciality',
                rejectedValue: 'Kardiologie',
                reason: 'REF_NOT_FOUND',
                exampleFile: 'var/imports/file.csv',
                exampleLine: '42',
                suggestedTransformerHint: "Add mapping/normalizer for field 'speciality'",
                exampleRawRow: '{"fachgebiet":"Kardiologie"}',
            ),
            new RejectAnalysisGroup(
                count: 1,
                field: 'age',
                rejectedValue: '100',
                reason: 'OUT_OF_RANGE',
                exampleFile: '',
                exampleLine: '',
                suggestedTransformerHint: '',
            ),
        ];
        $exporter = new JsonRejectAnalysisExporter();

        $exporter->export(new RejectAnalysisResult(4, $groups), $this->path);

        self::assertSame([
            'totalRejects' => 4,
            'distinctGroups' => 2,
            'groups' => [
                [
                    'count' => 3,
                    'field' => 'speciality',
                    'rejected_value' => 'Kardiologie',
                    'reason' => 'REF_NOT_FOUND',
                    'example_file' => 'var/imports/file.csv',
                    'example_line' => '42',
                    'suggested_transformer_hint' => "Add mapping/normalizer for field 'speciality'",
                    'example_raw_row' => '{"fachgebiet":"Kardiologie"}',
                ],
                [
                    'count' => 1,
                    'field' => 'age',
                    'rejected_value' => '100',
                    'reason' => 'OUT_OF_RANGE',
                    'example_file' => '',
                    'example_line' => '',
                    'suggested_transformer_hint' => '',
                    'example_raw_row' => '',
                ],
            ],
        ], $this->decodedExport());
    }

    public function testExportWritesAnEmptyGroupListWithoutRejects(): void
    {
        $exporter = new JsonRejectAnalysisExporter();

        $exporter->export(new RejectAnalysisResult(0, []), $this->path);

        self::assertSame(['totalRejects' => 0, 'distinctGroups' => 0, 'groups' => []], $this->decodedExport());
    }

    public function testExportKeepsUmlautsUnescapedAndPrettyPrints(): void
    {
        $group = new RejectAnalysisGroup(1, 'department', 'Kinderheilkunde Süd', 'REF_NOT_FOUND', 'a.csv', '2', '');
        $exporter = new JsonRejectAnalysisExporter();

        $exporter->export(new RejectAnalysisResult(1, [$group]), $this->path);

        $content = (string) file_get_contents($this->path);
        self::assertStringContainsString('"rejected_value": "Kinderheilkunde Süd"', $content);
        self::assertStringStartsWith("{\n    \"totalRejects\": 1,", $content);
    }

    /**
     * @return array<mixed>
     */
    private function decodedExport(): array
    {
        $decoded = json_decode((string) file_get_contents($this->path), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }
}
