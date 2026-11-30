<?php

declare(strict_types=1);

namespace App\Import\Application\Contracts;

use App\Import\Application\Repair\LostLineBreakField;
use App\Import\Domain\Enum\ImportType;

/**
 * Stored text fields of an import for the lost line break repair (#1006).
 */
interface LostLineBreakTextStoreInterface
{
    /**
     * Closure and allocation imports, or only those of $type / with $importId.
     *
     * @return list<array{id: int, type: string, file_path: ?string, hospital: ?string}>
     */
    public function imports(?ImportType $type, ?int $importId): array;

    /**
     * @param list<string> $values
     *
     * @return array<string, int> stored value => number of rows of the import with that value
     */
    public function countByValue(LostLineBreakField $field, int $importId, array $values): array;

    /** Replaces $from with $to in the rows of the import; returns the number of rows written. */
    public function replace(LostLineBreakField $field, int $importId, string $from, string $to): int;

    /**
     * @param \Closure(): void $work
     */
    public function transactional(\Closure $work): void;
}
