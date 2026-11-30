<?php

declare(strict_types=1);

namespace App\Import\Application\Repair;

use App\Import\Domain\Enum\ImportSourceFileStatus;

final readonly class LostLineBreakImportReport
{
    /**
     * @param list<LostLineBreakFieldReport> $fields
     */
    public function __construct(
        public int $importId,
        public string $type,
        public ?string $hospital,
        public ImportSourceFileStatus $sourceStatus,
        public array $fields = [],
    ) {
    }

    public function affectedRows(): int
    {
        return array_sum(array_map(static fn (LostLineBreakFieldReport $field): int => $field->affectedRows, $this->fields));
    }

    public function repairedRows(): int
    {
        return array_sum(array_map(static fn (LostLineBreakFieldReport $field): int => $field->repairedRows, $this->fields));
    }
}
