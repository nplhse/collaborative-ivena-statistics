<?php

declare(strict_types=1);

namespace App\Import\Application\Repair;

use App\Import\Domain\Enum\ImportType;

/**
 * Stored text fields that come from a quoted CSV field and may span several lines (#1006). Before the reader fix of
 * #1003 the line breaks of such a field were dropped and its lines joined without a separator.
 */
enum LostLineBreakField: string
{
    case ClosureRemark = 'closure_remark';
    case ClosureInternalRemark = 'closure_internal_remark';
    case AllocationNotes = 'allocation_notes';

    /**
     * @return list<self>
     */
    public static function forImportType(ImportType $type): array
    {
        return array_values(array_filter(self::cases(), static fn (self $field): bool => $field->importType() === $type));
    }

    public function importType(): ImportType
    {
        return match ($this) {
            self::ClosureRemark, self::ClosureInternalRemark => ImportType::CLOSURE,
            self::AllocationNotes => ImportType::ALLOCATION,
        };
    }

    /** Normalized CSV header the import mappers read the value from. */
    public function sourceKey(): string
    {
        return match ($this) {
            self::ClosureRemark => 'bemerkung',
            self::ClosureInternalRemark => 'krankenhausinterne_bemerkung',
            self::AllocationNotes => 'freitext',
        };
    }

    public function table(): string
    {
        return match ($this) {
            self::ClosureRemark, self::ClosureInternalRemark => 'closure_interval',
            self::AllocationNotes => 'allocation',
        };
    }

    public function column(): string
    {
        return match ($this) {
            self::ClosureRemark => 'remark',
            self::ClosureInternalRemark => 'internal_remark',
            self::AllocationNotes => 'notes',
        };
    }

    /** Column length, or null for unbounded text. */
    public function maxLength(): ?int
    {
        return match ($this) {
            self::ClosureRemark, self::ClosureInternalRemark => null,
            self::AllocationNotes => 255,
        };
    }
}
