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
        public int $rowCount,
        public int $rowsPassed,
        public int $rowsRejected,
    ) {
    }
}
