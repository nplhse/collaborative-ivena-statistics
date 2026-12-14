<?php

declare(strict_types=1);

namespace App\Import\Application\DTO\Quality;

/**
 * One value of a rejection reason (#2113). With `masked`, `value` is the placeholder "present" or "empty".
 */
final readonly class ImportQualityValue
{
    /**
     * @param list<int> $importIds
     */
    public function __construct(
        public string $value,
        public bool $masked,
        public int $rows,
        public array $importIds,
        public bool $isNew,
    ) {
    }

    public function importCount(): int
    {
        return \count($this->importIds);
    }
}
