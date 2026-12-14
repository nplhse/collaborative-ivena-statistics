<?php

declare(strict_types=1);

namespace App\Import\Infrastructure\Retention;

/**
 * Outcome of one raw data retention pass (#1574): either a skip reason or what was removed.
 */
final readonly class ImportRawDataRetentionResult
{
    /**
     * @param list<int> $importIds imports whose raw data was removed (or would be, in a preview)
     */
    private function __construct(
        public ?string $skipReason,
        public array $importIds = [],
        public int $filesDeleted = 0,
        public int $rejectRowsDeleted = 0,
    ) {
    }

    public static function skipped(string $reason): self
    {
        return new self($reason);
    }

    /**
     * @param list<int> $importIds
     */
    public static function removed(array $importIds, int $filesDeleted, int $rejectRowsDeleted): self
    {
        return new self(null, $importIds, $filesDeleted, $rejectRowsDeleted);
    }

    /**
     * @return array{imports: int, files_deleted: int, reject_rows_deleted: int}
     */
    public function metrics(): array
    {
        return ['imports' => \count($this->importIds), 'files_deleted' => $this->filesDeleted, 'reject_rows_deleted' => $this->rejectRowsDeleted];
    }
}
