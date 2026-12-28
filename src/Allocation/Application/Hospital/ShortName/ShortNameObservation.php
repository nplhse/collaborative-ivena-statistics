<?php

declare(strict_types=1);

namespace App\Allocation\Application\Hospital\ShortName;

/**
 * A short name as found in the stored files of one hospital: in how many imports and how many rows (#2646).
 */
final readonly class ShortNameObservation
{
    public function __construct(
        public int $hospitalId,
        public string $name,
        public int $importCount,
        public int $rowCount,
    ) {
    }
}
