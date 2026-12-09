<?php

declare(strict_types=1);

namespace App\Import\Application\DTO\Quality;

/**
 * A field + reason with its rejected rows in the selected period (#2113).
 *
 * `rows` counts rejected rows with at least one message of this reason; `rowsPerImport` holds the same count
 * per import id, for the drill-down.
 */
final readonly class ImportQualityReason
{
    /**
     * @param array<int, int>          $rowsPerImport
     * @param list<ImportQualityValue> $values
     */
    public function __construct(
        public string $field,
        public string $reason,
        public int $rows,
        public array $rowsPerImport,
        public int $hospitalCount,
        public bool $isNew,
        public array $values,
    ) {
    }

    public function importCount(): int
    {
        return \count($this->rowsPerImport);
    }

    /** Whether the reason or one of its values is new. */
    public function hasNews(): bool
    {
        return $this->isNew || array_any($this->values, static fn (ImportQualityValue $value): bool => $value->isNew);
    }
}
