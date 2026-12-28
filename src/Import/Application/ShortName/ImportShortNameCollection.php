<?php

declare(strict_types=1);

namespace App\Import\Application\ShortName;

use App\Allocation\Application\Hospital\ShortName\ShortNameObservation;

final readonly class ImportShortNameCollection
{
    /**
     * @param list<ShortNameObservation> $observations
     * @param list<StoredFileShortNames> $files
     */
    public function __construct(
        public array $observations,
        public int $filesRead,
        public int $filesMissing,
        public array $files,
    ) {
    }
}
