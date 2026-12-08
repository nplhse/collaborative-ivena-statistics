<?php

declare(strict_types=1);

namespace App\Import\Application\DTO\Quality;

/**
 * One import on the import quality page (#2113).
 */
final readonly class ImportQualityImport
{
    public function __construct(
        public int $id,
        public string $name,
        public int $hospitalId,
        public string $hospitalName,
        public string $status,
        public int $rowCount,
        public int $rowsPassed,
        public int $rowsRejected,
        public \DateTimeImmutable $createdAt,
        public ?\DateTimeImmutable $exportStartsAt,
        public ?\DateTimeImmutable $exportEndsAt,
    ) {
    }

    /** Rejected rows per row read, in percent; null when the import read no rows. */
    public function rejectionRate(): ?float
    {
        return $this->rowCount > 0 ? (float) $this->rowsRejected / (float) $this->rowCount * 100.0 : null;
    }
}
