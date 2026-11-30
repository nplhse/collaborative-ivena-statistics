<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Application\Repair;

use App\Import\Application\Repair\LostLineBreakField;
use App\Import\Domain\Enum\ImportType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Pins where #1006 reads and writes each text field.
 */
final class LostLineBreakFieldTest extends TestCase
{
    /**
     * @param list<LostLineBreakField> $expected
     */
    #[DataProvider('importTypeProvider')]
    public function testListsTheFieldsOfAnImportType(ImportType $type, array $expected): void
    {
        $fields = LostLineBreakField::forImportType($type);

        self::assertSame($expected, $fields);
    }

    /**
     * @return iterable<string, array{ImportType, list<LostLineBreakField>}>
     */
    public static function importTypeProvider(): iterable
    {
        yield 'closure imports have both remarks' => [
            ImportType::CLOSURE,
            [LostLineBreakField::ClosureRemark, LostLineBreakField::ClosureInternalRemark],
        ];
        yield 'allocation imports have the notes' => [ImportType::ALLOCATION, [LostLineBreakField::AllocationNotes]];
        yield 'encounter imports have none' => [ImportType::ENCOUNTER, []];
    }

    #[DataProvider('fieldProvider')]
    public function testMapsTheFieldToItsSourceKeyTableColumnAndLength(
        LostLineBreakField $field,
        ImportType $importType,
        string $sourceKey,
        string $table,
        string $column,
        ?int $maxLength,
    ): void {
        $actual = [$field->importType(), $field->sourceKey(), $field->table(), $field->column(), $field->maxLength()];

        self::assertSame([$importType, $sourceKey, $table, $column, $maxLength], $actual);
    }

    /**
     * @return iterable<string, array{LostLineBreakField, ImportType, string, string, string, ?int}>
     */
    public static function fieldProvider(): iterable
    {
        yield 'closure remark' => [
            LostLineBreakField::ClosureRemark, ImportType::CLOSURE, 'bemerkung', 'closure_interval', 'remark', null,
        ];
        yield 'closure internal remark' => [
            LostLineBreakField::ClosureInternalRemark,
            ImportType::CLOSURE,
            'krankenhausinterne_bemerkung',
            'closure_interval',
            'internal_remark',
            null,
        ];
        yield 'allocation notes' => [
            LostLineBreakField::AllocationNotes, ImportType::ALLOCATION, 'freitext', 'allocation', 'notes', 255,
        ];
    }
}
