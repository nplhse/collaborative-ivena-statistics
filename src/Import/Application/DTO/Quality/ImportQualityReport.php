<?php

declare(strict_types=1);

namespace App\Import\Application\DTO\Quality;

/**
 * Everything the import quality page shows for one scope (#2113).
 */
final readonly class ImportQualityReport
{
    /**
     * @param array<int, ImportQualityImport> $imports imports in the period, by id, newest first
     * @param list<ImportQualityReason>       $reasons most rejected rows first
     */
    public function __construct(
        public ImportQualityScope $scope,
        public array $imports,
        public array $reasons,
    ) {
    }

    /**
     * @return list<ImportQualityImport>
     */
    public function latestImports(int $limit): array
    {
        return \array_slice(array_values($this->imports), 0, $limit);
    }

    public function importCount(): int
    {
        return \count($this->imports);
    }

    public function rowCount(): int
    {
        return array_sum(array_map(static fn (ImportQualityImport $import): int => $import->rowCount, $this->imports));
    }

    public function rowsPassed(): int
    {
        return array_sum(array_map(static fn (ImportQualityImport $import): int => $import->rowsPassed, $this->imports));
    }

    public function rowsRejected(): int
    {
        return array_sum(array_map(static fn (ImportQualityImport $import): int => $import->rowsRejected, $this->imports));
    }

    public function rejectionRate(): ?float
    {
        $rows = $this->rowCount();

        return $rows > 0 ? (float) $this->rowsRejected() / (float) $rows * 100.0 : null;
    }

    public function newReasonCount(): int
    {
        return \count(array_filter($this->reasons, static fn (ImportQualityReason $reason): bool => $reason->hasNews()));
    }
}
